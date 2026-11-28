<?php
/**
 * Plugin Name:       Cryptonly – Crypto Payments for FluentCart
 * Plugin URI:        https://docs.cryptonly.net/integration/plugins/fluentcart/
 * Description:       Accept Bitcoin, Ethereum, USDT, USDC and other cryptocurrencies in FluentCart through Cryptonly's hosted checkout.
 * Version:           1.0.0
 * Requires at least: 6.7
 * Requires PHP:      7.4
 * Requires Plugins:  fluent-cart
 * Author:            Cryptonly
 * Author URI:        https://cryptonly.net
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cryptonly-crypto-payments-for-fluentcart
 * Domain Path:       /languages
 *
 * @package Cryptonly\FluentCart
 */

defined( 'ABSPATH' ) || exit;

define( 'CRYPTONLY_FCT_VERSION', '1.0.0' );
define( 'CRYPTONLY_FCT_PLUGIN_FILE', __FILE__ );
define( 'CRYPTONLY_FCT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CRYPTONLY_FCT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'CRYPTONLY_FCT_MIN_FLUENTCART', '1.2.5' );
define( 'CRYPTONLY_FCT_API_LIVE', 'https://api-merchant.cryptonly.net' );
define( 'CRYPTONLY_FCT_API_TEST', 'https://sandbox-api-merchant.cryptonly.net' );

/**
 * Autoload Cryptonly\FluentCart\* from includes/.
 *
 * @param string $class_name Fully qualified class name.
 */
function cryptonly_fct_autoload( $class_name ) {
	$prefix = 'Cryptonly\\FluentCart\\';

	if ( 0 !== strncmp( $prefix, $class_name, strlen( $prefix ) ) ) {
		return;
	}

	$file = CRYPTONLY_FCT_PLUGIN_DIR . 'includes/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

	if ( is_readable( $file ) ) {
		require $file;
	}
}

/**
 * Whether a compatible FluentCart is active. Shows an admin notice when it is not.
 *
 * @return bool
 */
function cryptonly_fct_dependencies_met() {
	if ( defined( 'FLUENTCART_VERSION' ) && version_compare( FLUENTCART_VERSION, CRYPTONLY_FCT_MIN_FLUENTCART, '>=' ) ) {
		return true;
	}

	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: minimum FluentCart version */
						__( 'Cryptonly – Crypto Payments for FluentCart needs FluentCart %s or newer. Install or update FluentCart to accept crypto payments.', 'cryptonly-crypto-payments-for-fluentcart' ),
						CRYPTONLY_FCT_MIN_FLUENTCART
					)
				)
			);
		}
	);

	return false;
}

add_action(
	'plugins_loaded',
	function () {
		if ( ! cryptonly_fct_dependencies_met() ) {
			return;
		}

		spl_autoload_register( 'cryptonly_fct_autoload' );

		add_action(
			'fluent_cart/register_payment_methods',
			function () {
				fluent_cart_api()->registerCustomPaymentMethod( \Cryptonly\FluentCart\Gateway::SLUG, new \Cryptonly\FluentCart\Gateway() );
			}
		);

		add_filter(
			'plugin_action_links_' . plugin_basename( CRYPTONLY_FCT_PLUGIN_FILE ),
			function ( $links ) {
				$url = admin_url( 'admin.php?page=fluent-cart#/settings/payments/' . \Cryptonly\FluentCart\Gateway::SLUG );
				array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'cryptonly-crypto-payments-for-fluentcart' ) . '</a>' );
				return $links;
			}
		);
	},
	20
);
