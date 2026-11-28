<?php
/**
 * Cryptonly payment method for FluentCart.
 *
 * @package Cryptonly\FluentCart
 */

namespace Cryptonly\FluentCart;

use FluentCart\Api\CurrencySettings;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\App\Services\Payments\PaymentInstance;

defined( 'ABSPATH' ) || exit;

/**
 * Hosted crypto checkout: the customer pays on a Cryptonly page; a signed webhook settles the order.
 */
class Gateway extends AbstractPaymentGateway {

	const SLUG = 'cryptonly';

	/**
	 * Features FluentCart checks.
	 *
	 * @var string[]
	 */
	public array $supportedFeatures = array( 'payment', 'webhook' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct( new Settings() );
	}

	/**
	 * Typed settings accessor.
	 *
	 * @return Settings
	 */
	public function cryptonlySettings() {
		return $this->settings;
	}

	/**
	 * API client for the store's current mode.
	 *
	 * @param string|null $mode Mode, defaults to the store mode.
	 * @return ApiClient
	 */
	public function client( $mode = null ) {
		$mode = $mode ? $mode : $this->settings->getMode();

		return new ApiClient( $this->settings->apiKey( $mode ), $mode );
	}

	/**
	 * Webhook URL sent with every invoice.
	 *
	 * @return string
	 */
	public function webhookUrl() {
		return (string) ( $this->getListenerUrl()['listener_url'] ?? '' );
	}

	/**
	 * Method metadata.
	 *
	 * @return array
	 */
	public function meta(): array {
		$logo = CRYPTONLY_FCT_PLUGIN_URL . 'assets/img/cryptonly.svg';

		return array(
			'title'              => __( 'Crypto', 'cryptonly-crypto-payments-for-fluentcart' ),
			'route'              => self::SLUG,
			'slug'               => self::SLUG,
			'label'              => 'Cryptonly',
			'admin_title'        => 'Cryptonly',
			'description'        => __( 'Accept Bitcoin, Ethereum, USDT, USDC and other cryptocurrencies through Cryptonly\'s hosted checkout.', 'cryptonly-crypto-payments-for-fluentcart' ),
			// Default checkout text; the merchant's "Checkout instructions" in FluentCart replace it.
			'instructions'       => '<p>' . esc_html__( 'After you place the order, you will pay on a secure Cryptonly page with the cryptocurrency of your choice.', 'cryptonly-crypto-payments-for-fluentcart' ) . '</p>',
			'logo'               => $logo,
			'icon'               => $logo,
			'brand_color'        => '#000000',
			'status'             => 'yes' === $this->settings->get( 'is_active' ),
			'upcoming'           => false,
			'supported_features' => $this->supportedFeatures,
		);
	}

	/**
	 * Register hooks once the gateway is in FluentCart's registry.
	 */
	public function boot() {
		add_action( 'fluent_cart/order_status_changed_to_canceled', array( $this, 'onOrderCanceled' ) );
		add_action( 'fluent_cart/before_render_redirect_page', array( new Webhook( $this ), 'syncOnReturn' ) );
	}

	/**
	 * Admin "sync" for a transaction: read its invoice from the API and apply it.
	 *
	 * @param \FluentCart\App\Models\OrderTransaction $transaction Transaction.
	 * @return array|\WP_Error
	 */
	public function syncRemoteTransaction( \FluentCart\App\Models\OrderTransaction $transaction ) {
		$state = PaymentProcessor::state( $transaction );

		if ( empty( $state['invoice_id'] ) ) {
			return new \WP_Error( 'cryptonly_no_invoice', __( 'This transaction has no Cryptonly invoice.', 'cryptonly-crypto-payments-for-fluentcart' ) );
		}

		$outcome = ( new Webhook( $this ) )->sync( $transaction, $state['invoice_id'], $state['mode'] ?? null );

		if ( in_array( $outcome, array( 'invoice_unavailable', 'busy', 'unknown_order' ), true ) ) {
			return new \WP_Error( 'cryptonly_sync_failed', __( 'Could not read the invoice from Cryptonly. Try again in a minute.', 'cryptonly-crypto-payments-for-fluentcart' ) );
		}

		if ( 'noted' === $outcome ) {
			return new \WP_Error( 'cryptonly_not_paid', __( 'The Cryptonly invoice is not paid yet.', 'cryptonly-crypto-payments-for-fluentcart' ) );
		}

		return array( 'message' => __( 'The transaction now matches the Cryptonly invoice.', 'cryptonly-crypto-payments-for-fluentcart' ) );
	}

	/**
	 * Start a payment.
	 *
	 * @param PaymentInstance $paymentInstance Payment instance.
	 * @return array|\WP_Error
	 */
	public function makePaymentFromPaymentInstance( PaymentInstance $paymentInstance ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		return ( new PaymentProcessor( $this ) )->pay( $paymentInstance ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	}

	/**
	 * Checkout data request; the redirect flow needs none.
	 *
	 * @param array $data Request data.
	 */
	public function getOrderInfo( array $data ) {
		wp_send_json(
			array(
				'status'       => 'success',
				'message'      => __( 'Order info retrieved.', 'cryptonly-crypto-payments-for-fluentcart' ),
				'payment_args' => array(),
			),
			200
		);
	}

	/**
	 * Webhook entry point (?fluent-cart=fct_payment_listener_ipn&method=cryptonly).
	 */
	public function handleIPN() {
		( new Webhook( $this ) )->handle();
	}

	/**
	 * Cancel the open Cryptonly invoice when the order is cancelled.
	 *
	 * @param array $data Event data.
	 */
	public function onOrderCanceled( $data ) {
		$order = $data['order'] ?? null;

		if ( $order && self::SLUG === $order->payment_method ) {
			( new PaymentProcessor( $this ) )->cancelOpenInvoice( $order );
		}
	}

	/**
	 * Active and configured for the store's current mode.
	 *
	 * @return bool
	 */
	public function isEnabled(): bool {
		return $this->settings->isActive()
			&& '' !== $this->settings->apiKey()
			&& '' !== $this->settings->webhookSecret();
	}

	/**
	 * Hide the method when keys for the store mode are missing, or the cached Cryptonly
	 * currency list does not include the store currency. FluentCart builds the checkout
	 * list from this check, not from isEnabled().
	 *
	 * @return bool
	 */
	public function isCurrencySupported(): bool {
		if ( ! $this->isEnabled() ) {
			return false;
		}

		$codes = get_transient( self::currencyCacheKey( $this->settings->getMode() ) );

		if ( ! is_array( $codes ) || ! $codes ) {
			return true;
		}

		return in_array( strtoupper( (string) CurrencySettings::get( 'currency' ) ), $codes, true );
	}

	/**
	 * Enables the Place Order button for this method.
	 *
	 * @param mixed $hasSubscription Unused.
	 * @return array
	 */
	public function getEnqueueScriptSrc( $hasSubscription = 'no' ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		return array(
			array(
				'handle'  => 'cryptonly-fluentcart-checkout',
				'src'     => CRYPTONLY_FCT_PLUGIN_URL . 'assets/js/checkout.js',
				'version' => CRYPTONLY_FCT_VERSION,
			),
		);
	}

	/**
	 * No loading placeholder: there is nothing to mount.
	 *
	 * @return string
	 */
	public function getCheckoutSkeleton(): string {
		return '';
	}

	/**
	 * Settings form.
	 *
	 * @return array
	 */
	public function fields() {
		$credentials = function ( $mode, $label ) {
			return array(
				'type'   => 'tab',
				'label'  => $label,
				'value'  => $mode,
				'schema' => array(
					$mode . '_api_key'        => array(
						'value'       => '',
						'label'       => __( 'API key', 'cryptonly-crypto-payments-for-fluentcart' ),
						'type'        => 'password',
						'placeholder' => __( 'Paste the API key', 'cryptonly-crypto-payments-for-fluentcart' ),
						'tooltip'     => __( 'In the Cryptonly dashboard: Accounts → your account → Security → API keys. It needs the scopes invoices.create, invoices.list, invoices.cancel and currencies.list. The key decides which account receives the payments.', 'cryptonly-crypto-payments-for-fluentcart' ),
					),
					$mode . '_webhook_secret' => array(
						'value'       => '',
						'label'       => __( 'Webhook signing key', 'cryptonly-crypto-payments-for-fluentcart' ),
						'type'        => 'password',
						'placeholder' => __( 'Paste the webhook signing key', 'cryptonly-crypto-payments-for-fluentcart' ),
						'tooltip'     => __( 'In the Cryptonly dashboard: the same account\'s Security settings.', 'cryptonly-crypto-payments-for-fluentcart' ),
					),
				),
			);
		};

		return array(
			'notice'          => array(
				'value' => $this->renderStoreModeNotice(),
				'label' => __( 'Store mode', 'cryptonly-crypto-payments-for-fluentcart' ),
				'type'  => 'notice',
			),
			'payment_mode'    => array(
				'type'   => 'tabs',
				'schema' => array(
					$credentials( 'live', __( 'Live credentials', 'cryptonly-crypto-payments-for-fluentcart' ) ),
					$credentials( 'test', __( 'Test credentials (sandbox)', 'cryptonly-crypto-payments-for-fluentcart' ) ),
				),
			),
			'webhook_info'    => array(
				'value' => array(
					'title'       => __( 'Webhook URL', 'cryptonly-crypto-payments-for-fluentcart' ),
					'webhook_url' => esc_url_raw( $this->webhookUrl() ), // FluentCart escapes it when rendering.
					'description' => __( 'Nothing to configure in Cryptonly: the plugin sends this URL with every invoice. It must be reachable from the internet over HTTPS.', 'cryptonly-crypto-payments-for-fluentcart' ),
					'steps'       => array(
						'title' => __( 'Where to get the keys', 'cryptonly-crypto-payments-for-fluentcart' ),
						'list'  => array(
							__( 'Live keys come from merchant.cryptonly.net, test keys from the sandbox at sandbox-merchant.cryptonly.net.', 'cryptonly-crypto-payments-for-fluentcart' ),
							__( 'The FluentCart order mode (Settings → Store → Order mode) decides which pair is used.', 'cryptonly-crypto-payments-for-fluentcart' ),
						),
					),
				),
				'label' => __( 'Webhook', 'cryptonly-crypto-payments-for-fluentcart' ),
				'type'  => 'html_attr',
			),
			'underpayment'    => array(
				'value'       => Invoice::UNDERPAYMENT_HOLD,
				'label'       => __( 'Underpayments', 'cryptonly-crypto-payments-for-fluentcart' ),
				'type'        => 'select',
				'filterable'  => false,
				'options'     => array(
					array(
						'value' => Invoice::UNDERPAYMENT_HOLD,
						'label' => __( 'Hold the order for review', 'cryptonly-crypto-payments-for-fluentcart' ),
					),
					array(
						'value' => Invoice::UNDERPAYMENT_RECORD,
						'label' => __( 'Record the amount received (order becomes Partially Paid)', 'cryptonly-crypto-payments-for-fluentcart' ),
					),
				),
				'tooltip'     => __( 'What happens when a customer sends less than the invoice amount.', 'cryptonly-crypto-payments-for-fluentcart' ),
				'description' => __( 'Hold: the order goes On Hold with a note of what arrived, and nothing is marked paid. Record: the amount received is recorded as a payment and the order becomes Partially Paid. Either way, collect or refund the difference yourself.', 'cryptonly-crypto-payments-for-fluentcart' ),
			),
			'order_id_prefix' => array(
				'value'       => 'FC-',
				'label'       => __( 'Order ID prefix', 'cryptonly-crypto-payments-for-fluentcart' ),
				'type'        => 'text',
				'placeholder' => 'FC-',
				'tooltip'     => __( 'Prefix of the order ID you see in Cryptonly, for example FC-12. Use a different prefix for each store that shares a Cryptonly account.', 'cryptonly-crypto-payments-for-fluentcart' ),
			),
		);
	}

	/**
	 * Check the keys before the method is switched on.
	 *
	 * @param array $data Settings being saved, merged with the stored ones.
	 * @return array
	 */
	public static function validateSettings( $data ): array {
		$prefix = (string) ( $data['order_id_prefix'] ?? 'FC-' );
		if ( ! Invoice::isValidPrefix( $prefix ) ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'The order ID prefix may use letters, digits, "-" and "_" (up to 32), and must not end with a digit.', 'cryptonly-crypto-payments-for-fluentcart' ),
			);
		}

		$mode = ( new Settings() )->getMode();

		foreach ( array( 'live', 'test' ) as $check_mode ) {
			$api_key = self::plain( $data[ $check_mode . '_api_key' ] ?? '' );
			$secret  = self::plain( $data[ $check_mode . '_webhook_secret' ] ?? '' );

			if ( $check_mode === $mode && ( '' === $api_key || '' === $secret ) ) {
				return array(
					'status'  => 'failed',
					'message' => 'live' === $mode
						? __( 'Your store is in live mode: enter the live API key and webhook signing key.', 'cryptonly-crypto-payments-for-fluentcart' )
						: __( 'Your store is in test mode: enter the test (sandbox) API key and webhook signing key.', 'cryptonly-crypto-payments-for-fluentcart' ),
				);
			}

			if ( '' === $api_key ) {
				continue;
			}

			$codes = self::refreshCurrencies( new ApiClient( $api_key, $check_mode ), $check_mode );
			if ( is_wp_error( $codes ) ) {
				return array(
					'status'  => 'failed',
					'message' => self::connectionError( $codes, $check_mode ),
				);
			}
		}

		return $data;
	}

	/**
	 * Clean and encrypt credentials before FluentCart stores them.
	 *
	 * @param array $data        New settings.
	 * @param array $oldSettings Stored settings.
	 * @return array
	 */
	public static function beforeSettingsUpdate( $data, $oldSettings ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		foreach ( Settings::SECRET_FIELDS as $key ) {
			$value        = trim( sanitize_text_field( (string) ( $data[ $key ] ?? '' ) ) );
			$data[ $key ] = '' === $value ? '' : Helper::encryptKey( $value );
		}

		$data['order_id_prefix'] = sanitize_text_field( (string) ( $data['order_id_prefix'] ?? 'FC-' ) );
		$data['underpayment']    = Invoice::UNDERPAYMENT_RECORD === ( $data['underpayment'] ?? '' ) ? Invoice::UNDERPAYMENT_RECORD : Invoice::UNDERPAYMENT_HOLD;

		return $data;
	}

	/**
	 * "Test connection" button in the FluentCart admin.
	 *
	 * @param string $mode 'live' or 'test'.
	 * @return array|\WP_Error
	 */
	public function testConnection( string $mode ) {
		$mode = 'live' === $mode ? 'live' : 'test';

		if ( '' === $this->settings->apiKey( $mode ) ) {
			return new \WP_Error(
				'cryptonly_missing_api_key',
				'live' === $mode ? __( 'No live API key is saved.', 'cryptonly-crypto-payments-for-fluentcart' ) : __( 'No test API key is saved.', 'cryptonly-crypto-payments-for-fluentcart' )
			);
		}

		$codes = self::refreshCurrencies( $this->client( $mode ), $mode );
		if ( is_wp_error( $codes ) ) {
			return new \WP_Error( 'cryptonly_connection_failed', self::connectionError( $codes, $mode ) );
		}

		$currency = strtoupper( (string) CurrencySettings::get( 'currency' ) );
		if ( $codes && ! in_array( $currency, $codes, true ) ) {
			return new \WP_Error(
				'cryptonly_currency_unsupported',
				sprintf(
					/* translators: %s: store currency code */
					__( 'The key works, but Cryptonly does not invoice in your store currency (%s). The payment method stays hidden at checkout.', 'cryptonly-crypto-payments-for-fluentcart' ),
					$currency
				)
			);
		}

		return array(
			'message' => 'live' === $mode
				? __( 'Cryptonly accepted the live API key.', 'cryptonly-crypto-payments-for-fluentcart' )
				: __( 'Cryptonly accepted the test API key.', 'cryptonly-crypto-payments-for-fluentcart' ),
		);
	}

	/**
	 * Transient key of the fiat currency list for a mode.
	 *
	 * @param string $mode Mode.
	 * @return string
	 */
	public static function currencyCacheKey( $mode ) {
		return 'cryptonly_fct_fiat_' . ( 'live' === $mode ? 'live' : 'test' );
	}

	/**
	 * Load the fiat currency list and cache it for the checkout.
	 *
	 * @param ApiClient $client Client.
	 * @param string    $mode   Mode.
	 * @return string[]|\WP_Error
	 */
	public static function refreshCurrencies( ApiClient $client, $mode ) {
		$rows = $client->listFiatCurrencies();

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$codes = array();
		foreach ( $rows as $row ) {
			$code = is_array( $row ) ? ( $row['code'] ?? '' ) : $row;
			if ( is_string( $code ) && '' !== $code ) {
				$codes[] = strtoupper( $code );
			}
		}

		set_transient( self::currencyCacheKey( $mode ), $codes, DAY_IN_SECONDS );

		return $codes;
	}

	/**
	 * Plain value of a possibly encrypted stored secret.
	 *
	 * @param string $value Stored value.
	 * @return string
	 */
	private static function plain( $value ) {
		$value = trim( (string) $value );

		if ( '' !== $value && method_exists( Helper::class, 'isValueEncrypted' ) && Helper::isValueEncrypted( $value ) ) {
			$value = (string) Helper::decryptKey( $value );
		}

		return trim( $value );
	}

	/**
	 * Admin-facing message for a failed key check.
	 *
	 * @param \WP_Error $error Error.
	 * @param string    $mode  Mode.
	 * @return string
	 */
	private static function connectionError( \WP_Error $error, $mode ) {
		$status = (int) ( $error->get_error_data()['status'] ?? 0 );

		if ( in_array( $status, array( 401, 403 ), true ) ) {
			return 'live' === $mode
				? __( 'Cryptonly rejected the live API key. Check that it is a live key (not a sandbox one) with the required scopes.', 'cryptonly-crypto-payments-for-fluentcart' )
				: __( 'Cryptonly rejected the test API key. Check that it is a sandbox key with the required scopes.', 'cryptonly-crypto-payments-for-fluentcart' );
		}

		return sprintf(
			/* translators: %s: error message */
			__( 'Could not reach Cryptonly: %s', 'cryptonly-crypto-payments-for-fluentcart' ),
			$error->get_error_message()
		);
	}
}
