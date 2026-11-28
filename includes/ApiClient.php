<?php
/**
 * Cryptonly merchant API client.
 *
 * @package Cryptonly\FluentCart
 */

namespace Cryptonly\FluentCart;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over the WordPress HTTP API.
 */
class ApiClient {

	/**
	 * API key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * API base URL.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * Constructor.
	 *
	 * @param string $api_key API key.
	 * @param string $mode    'live' or 'test'.
	 */
	public function __construct( $api_key, $mode ) {
		$this->api_key = (string) $api_key;

		/**
		 * Filter the Cryptonly merchant API base URL, for example to point at a custom endpoint.
		 *
		 * @param string $base_url Default host for the mode.
		 * @param string $mode     'live' or 'test'.
		 */
		$this->base_url = (string) apply_filters(
			'cryptonly_fluentcart_api_base_url',
			'live' === $mode ? CRYPTONLY_FCT_API_LIVE : CRYPTONLY_FCT_API_TEST,
			$mode
		);
	}

	/**
	 * Create an invoice.
	 *
	 * @param array $payload Body.
	 * @return array|\WP_Error
	 */
	public function createInvoice( array $payload ) {
		return $this->request( 'POST', '/invoice', $payload );
	}

	/**
	 * Fetch an invoice by ID.
	 *
	 * @param string $invoice_id Invoice ID.
	 * @return array|\WP_Error
	 */
	public function getInvoice( $invoice_id ) {
		return $this->request( 'GET', '/invoice', null, array( 'id' => $invoice_id ) );
	}

	/**
	 * Fetch an invoice by merchant order reference.
	 *
	 * @param string $reference Order reference.
	 * @return array|\WP_Error
	 */
	public function getInvoiceByReference( $reference ) {
		return $this->request( 'GET', '/invoice', null, array( 'orderId' => $reference ) );
	}

	/**
	 * Cancel an open invoice.
	 *
	 * @param string $invoice_id Invoice ID.
	 * @return true|\WP_Error
	 */
	public function cancelInvoice( $invoice_id ) {
		$result = $this->request( 'POST', '/invoice/cancel', null, array( 'id' => $invoice_id ), true );

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Fiat currencies the account can invoice in.
	 *
	 * @return array|\WP_Error
	 */
	public function listFiatCurrencies() {
		return $this->request( 'GET', '/currencies/fiat' );
	}

	/**
	 * Perform a request.
	 *
	 * @param string     $method      HTTP method.
	 * @param string     $path        Path.
	 * @param array|null $body        JSON body.
	 * @param array      $query       Query string.
	 * @param bool       $allow_empty Whether an empty 2xx body is a success.
	 * @return array|\WP_Error
	 */
	private function request( $method, $path, $body = null, array $query = array(), $allow_empty = false ) {
		if ( '' === $this->api_key ) {
			return new \WP_Error( 'cryptonly_missing_api_key', __( 'The Cryptonly API key is not set.', 'cryptonly-crypto-payments-for-fluentcart' ) );
		}

		$url = untrailingslashit( $this->base_url ) . $path;
		if ( $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Accept'           => 'application/json',
				'Content-Type'     => 'application/json',
				'x-tenant-api-key' => $this->api_key,
				'User-Agent'       => 'cryptonly-fluentcart/' . CRYPTONLY_FCT_VERSION . '; ' . home_url( '/' ),
			),
		);

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'cryptonly_unreachable', $response->get_error_message(), array( 'status' => 0 ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );

		if ( $allow_empty && $status >= 200 && $status < 300 && '' === trim( $raw ) ) {
			return array();
		}

		$decoded = json_decode( $raw, true );

		if ( $status >= 400 ) {
			return new \WP_Error(
				'cryptonly_api_error',
				self::errorMessage( $decoded, $status ),
				array(
					'status'   => $status,
					'response' => $decoded,
				)
			);
		}

		if ( ! is_array( $decoded ) ) {
			return new \WP_Error( 'cryptonly_invalid_response', __( 'Cryptonly returned an unreadable response.', 'cryptonly-crypto-payments-for-fluentcart' ), array( 'status' => $status ) );
		}

		return isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : $decoded;
	}

	/**
	 * Readable message from an error body.
	 *
	 * @param mixed $decoded Decoded body.
	 * @param int   $status  HTTP status.
	 * @return string
	 */
	private static function errorMessage( $decoded, $status ) {
		if ( is_array( $decoded ) ) {
			foreach ( array( $decoded['message'] ?? null, $decoded['error']['message'] ?? null ) as $message ) {
				if ( is_string( $message ) && '' !== $message ) {
					return $message;
				}
				if ( is_array( $message ) && $message ) {
					return implode( ' ', array_map( 'strval', $message ) );
				}
			}
		}

		return sprintf(
			/* translators: %d: HTTP status code */
			__( 'Cryptonly API request failed (HTTP %d).', 'cryptonly-crypto-payments-for-fluentcart' ),
			$status
		);
	}
}
