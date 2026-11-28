<?php
/**
 * Gateway settings stored by FluentCart.
 *
 * @package Cryptonly\FluentCart
 */

namespace Cryptonly\FluentCart;

use FluentCart\Api\StoreSettings;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings;

defined( 'ABSPATH' ) || exit;

/**
 * Live and test credentials follow the store-wide FluentCart order mode.
 */
class Settings extends BaseGatewaySettings {

	/**
	 * Settings.
	 *
	 * @var array
	 */
	public $settings;

	/**
	 * FluentCart meta key.
	 *
	 * @var string
	 */
	public $methodHandler = 'fluent_cart_payment_settings_cryptonly'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Secret fields, stored encrypted.
	 */
	const SECRET_FIELDS = array( 'live_api_key', 'live_webhook_secret', 'test_api_key', 'test_webhook_secret' );

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function getDefaults() {
		return array(
			'is_active'           => 'no',
			'payment_mode'        => 'test',
			'live_api_key'        => '',
			'live_webhook_secret' => '',
			'test_api_key'        => '',
			'test_webhook_secret' => '',
			'order_id_prefix'     => 'FC-',
			'underpayment'        => Invoice::UNDERPAYMENT_HOLD,
		);
	}

	/**
	 * Load the stored settings. The credentials tab follows the store mode, so the
	 * admin opens on the pair that is in use.
	 */
	public function __construct() {
		parent::__construct();
		$this->settings['payment_mode'] = $this->getMode();
	}

	/**
	 * Setting value, or all settings when no key is given.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function get( $key = '' ) {
		if ( '' === $key ) {
			return $this->settings;
		}

		return $this->settings[ $key ] ?? null;
	}

	/**
	 * Store-wide order mode: 'live' or 'test'.
	 *
	 * @return string
	 */
	public function getMode() {
		return 'live' === ( new StoreSettings() )->get( 'order_mode' ) ? 'live' : 'test';
	}

	/**
	 * Whether the gateway is switched on.
	 *
	 * @return bool
	 */
	public function isActive() {
		return 'yes' === ( $this->settings['is_active'] ?? 'no' );
	}

	/**
	 * Decrypted API key for a mode.
	 *
	 * @param string|null $mode Mode, defaults to the store mode.
	 * @return string
	 */
	public function apiKey( $mode = null ) {
		return $this->secret( ( $mode ? $mode : $this->getMode() ) . '_api_key' );
	}

	/**
	 * Decrypted webhook signing key for a mode.
	 *
	 * @param string|null $mode Mode, defaults to the store mode.
	 * @return string
	 */
	public function webhookSecret( $mode = null ) {
		return $this->secret( ( $mode ? $mode : $this->getMode() ) . '_webhook_secret' );
	}

	/**
	 * Order ID prefix.
	 *
	 * @return string
	 */
	public function orderIdPrefix() {
		$prefix = (string) ( $this->settings['order_id_prefix'] ?? 'FC-' );

		return Invoice::isValidPrefix( $prefix ) ? $prefix : 'FC-';
	}

	/**
	 * Underpayment handling: hold or record.
	 *
	 * @return string
	 */
	public function underpayment() {
		return Invoice::UNDERPAYMENT_RECORD === ( $this->settings['underpayment'] ?? '' ) ? Invoice::UNDERPAYMENT_RECORD : Invoice::UNDERPAYMENT_HOLD;
	}

	/**
	 * Decrypt a stored secret.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	private function secret( $key ) {
		$value = (string) ( $this->settings[ $key ] ?? '' );

		if ( '' === $value ) {
			return '';
		}

		// A value saved before encryption (or without OpenSSL) is used as is.
		if ( method_exists( Helper::class, 'isValueEncrypted' ) && ! Helper::isValueEncrypted( $value ) ) {
			return trim( $value );
		}

		$decrypted = Helper::decryptKey( $value );

		return is_string( $decrypted ) ? trim( $decrypted ) : '';
	}
}
