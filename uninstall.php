<?php
/**
 * Remove the plugin's data on uninstall. Orders and transactions stay.
 *
 * @package Cryptonly\FluentCart
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$cryptonly_fct_meta_table = $wpdb->prefix . 'fct_meta';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup of FluentCart's settings row.
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cryptonly_fct_meta_table ) ) === $cryptonly_fct_meta_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
	$wpdb->delete( $cryptonly_fct_meta_table, array( 'meta_key' => 'fluent_cart_payment_settings_cryptonly' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
}

delete_transient( 'cryptonly_fct_fiat_live' );
delete_transient( 'cryptonly_fct_fiat_test' );
