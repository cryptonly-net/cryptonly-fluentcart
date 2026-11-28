<?php
/**
 * Webhook signature and URL checks.
 *
 * @package Cryptonly\FluentCart
 */

namespace Cryptonly\FluentCart;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless security helpers.
 */
class Security {

	/**
	 * Verify a webhook: HMAC-SHA256 of the raw body (lowercase hex) and the event name.
	 *
	 * @param string $raw_body  Raw request body.
	 * @param string $signature Value of the x-webhook-signature header.
	 * @param string $secret    Webhook signing key.
	 * @return array{ok: bool, reason: string, envelope: array}
	 */
	public static function verifyWebhook( $raw_body, $signature, $secret ) {
		$fail = function ( $reason ) {
			return array(
				'ok'       => false,
				'reason'   => $reason,
				'envelope' => array(),
			);
		};

		if ( '' === (string) $secret ) {
			return $fail( 'missing_secret' );
		}

		if ( '' === (string) $raw_body ) {
			return $fail( 'empty_body' );
		}

		$signature = strtolower( trim( (string) $signature ) );
		if ( '' === $signature ) {
			return $fail( 'missing_signature' );
		}

		if ( ! hash_equals( hash_hmac( 'sha256', (string) $raw_body, (string) $secret ), $signature ) ) {
			return $fail( 'bad_signature' );
		}

		$envelope = json_decode( (string) $raw_body, true );
		if ( ! is_array( $envelope ) ) {
			return $fail( 'invalid_json' );
		}

		if ( Invoice::EVENT_STATUS_CHANGED !== ( $envelope['event'] ?? '' ) ) {
			return $fail( 'unsupported_event' );
		}

		if ( empty( $envelope['data'] ) || ! is_array( $envelope['data'] ) || empty( $envelope['data']['id'] ) ) {
			return $fail( 'missing_invoice' );
		}

		return array(
			'ok'       => true,
			'reason'   => '',
			'envelope' => $envelope,
		);
	}

	/**
	 * Public HTTPS URL Cryptonly can call back: https, a dotted host name, not an IP or localhost.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function isPublicHttpsUrl( $url ) {
		$parts = wp_parse_url( (string) $url );

		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		$host = strtolower( $parts['host'] );

		if ( 'localhost' === $host || false === strpos( $host, '.' ) || filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ) {
			return false;
		}

		return 1 === preg_match( '/\.[a-z][a-z0-9-]*[a-z0-9]$/', $host );
	}

	/**
	 * Whether a payment page URL returned by the API may be used for a redirect.
	 *
	 * @param string $url Payment page URL.
	 * @return bool
	 */
	public static function isAllowedPaymentPageUrl( $url ) {
		$parts   = wp_parse_url( (string) $url );
		$host    = strtolower( (string) ( $parts['host'] ?? '' ) );
		$allowed = 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& ( 'cryptonly.net' === $host || '.cryptonly.net' === substr( $host, -14 ) );

		/**
		 * Filter whether a payment page URL may receive the customer.
		 *
		 * @param bool   $allowed Default decision (HTTPS on cryptonly.net).
		 * @param string $url     Payment page URL.
		 */
		return (bool) apply_filters( 'cryptonly_fluentcart_payment_page_allowed', $allowed, (string) $url );
	}
}
