<?php
/**
 * PHPUnit bootstrap: minimal WordPress and FluentCart stand-ins, no database.
 *
 * @package Cryptonly\FluentCart
 */

// phpcs:disable

namespace {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'CRYPTONLY_FCT_VERSION', 'test' );
	define( 'CRYPTONLY_FCT_PLUGIN_URL', 'https://shop.example/wp-content/plugins/cryptonly-crypto-payments-for-fluentcart/' );
	define( 'CRYPTONLY_FCT_API_LIVE', 'https://api.live.example' );
	define( 'CRYPTONLY_FCT_API_TEST', 'https://api.test.example' );

	class WP_Error {
		private $code;
		private $message;
		private $data;

		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}

	/** Test-controlled WordPress state. */
	class WPStub {
		public static $filters    = array();
		public static $transients = array();
		public static $http       = array();
		public static $requests   = array();
		public static $logs       = array();

		public static function reset() {
			self::$filters    = array();
			self::$transients = array();
			self::$http       = array();
			self::$requests   = array();
			self::$logs       = array();
		}
	}

	function __( $text ) {
		return $text;
	}

	function esc_html__( $text ) {
		return $text;
	}

	function esc_url_raw( $url ) {
		return $url;
	}

	function esc_url( $url ) {
		return $url;
	}

	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}

	function wp_json_encode( $value ) {
		return json_encode( $value );
	}

	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function apply_filters( $hook, $value, ...$args ) {
		return isset( WPStub::$filters[ $hook ] ) ? call_user_func( WPStub::$filters[ $hook ], $value, ...$args ) : $value;
	}

	function add_query_arg( array $args, $url ) {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
	}

	function untrailingslashit( $value ) {
		return rtrim( $value, '/\\' );
	}

	function home_url( $path = '' ) {
		return 'https://shop.example' . $path;
	}

	function get_bloginfo( $show ) {
		return 'Example Shop';
	}

	function wp_specialchars_decode( $value ) {
		return $value;
	}

	function get_transient( $key ) {
		return WPStub::$transients[ $key ] ?? false;
	}

	function set_transient( $key, $value ) {
		WPStub::$transients[ $key ] = $value;
		return true;
	}

	/** Responses are queued as [status, body] per "METHOD path". */
	function wp_remote_request( $url, $args ) {
		$path                 = parse_url( $url, PHP_URL_PATH );
		WPStub::$requests[]   = array(
			'method' => $args['method'],
			'url'    => $url,
			'path'   => $path,
			'body'   => $args['body'] ?? null,
			'key'    => $args['headers']['x-tenant-api-key'] ?? null,
		);
		$queue_key            = $args['method'] . ' ' . $path;
		if ( empty( WPStub::$http[ $queue_key ] ) ) {
			return new WP_Error( 'http_request_failed', 'no stubbed response for ' . $queue_key );
		}
		$response = array_shift( WPStub::$http[ $queue_key ] );
		return $response instanceof WP_Error ? $response : array(
			'code' => $response[0],
			'body' => is_string( $response[1] ) ? $response[1] : json_encode( $response[1] ),
		);
	}

	function wp_remote_retrieve_response_code( $response ) {
		return $response['code'];
	}

	function wp_remote_retrieve_body( $response ) {
		return $response['body'];
	}

	function fluent_cart_add_log( $title, $content, $level, $context ) {
		WPStub::$logs[] = compact( 'title', 'content', 'level', 'context' );
	}
}

namespace FluentCart\Api {
	class StoreSettings {
		public static $mode = 'test';

		public function get( $key ) {
			return 'order_mode' === $key ? self::$mode : null;
		}
	}

	class CurrencySettings {
		public static $currency = 'USD';

		public static function get( $key ) {
			return self::$currency;
		}
	}
}

namespace FluentCart\App\Helpers {
	class Helper {
		public static function encryptKey( $value ) {
			return $value && 0 !== strpos( $value, 'enc:' ) ? 'enc:' . $value : $value;
		}

		public static function isValueEncrypted( $value ) {
			return is_string( $value ) && 0 === strpos( $value, 'enc:' );
		}

		public static function decryptKey( $value ) {
			return self::isValueEncrypted( $value ) ? substr( $value, 4 ) : $value;
		}
	}

	class Status {
		const TRANSACTION_SUCCEEDED  = 'succeeded';
		const TRANSACTION_PENDING    = 'pending';
		const TRANSACTION_FAILED     = 'failed';
		const PAYMENT_PENDING        = 'pending';
		const PAYMENT_PAID           = 'paid';
		const PAYMENT_PARTIALLY_PAID = 'partially_paid';
		const PAYMENT_FAILED         = 'failed';
	}

	/** Mirrors the part of FluentCart's sync that matters here: paid when succeeded totals cover the order. */
	class StatusHelper {
		public static $calls = 0;
		private $order;

		public function __construct( $order ) {
			$this->order = $order;
		}

		public function syncOrderStatuses( $transaction = null ) {
			self::$calls++;
			$paid = 0;
			foreach ( \FluentCart\App\Models\OrderTransaction::$rows as $row ) {
				if ( $row->order_id === $this->order->id && 'succeeded' === $row->status ) {
					$paid += $row->total;
				}
			}
			$this->order->total_paid = $paid;
			if ( $paid >= $this->order->total_amount ) {
				$this->order->payment_status = 'paid';
				$this->order->status         = 'processing';
			}
			$this->order->save();
			return $this->order;
		}
	}
}

namespace FluentCart\App\Models {
	/** In-memory query: where()/first()/get()/find()/update() over static rows. */
	class FakeQuery {
		private $rows;
		private $wheres = array();

		public function __construct( array &$rows ) {
			$this->rows = &$rows;
		}

		public function where( $column, $value ) {
			$this->wheres[] = array( $column, $value );
			return $this;
		}

		private function matches() {
			return array_values(
				array_filter(
					$this->rows,
					function ( $row ) {
						foreach ( $this->wheres as $where ) {
							if ( $row->{$where[0]} != $where[1] ) {
								return false;
							}
						}
						return true;
					}
				)
			);
		}

		public function first() {
			return $this->matches()[0] ?? null;
		}

		public function get() {
			return $this->matches();
		}

		public function find( $id ) {
			return $this->where( 'id', $id )->first();
		}

		public function update( array $values ) {
			$rows = $this->matches();
			foreach ( $rows as $row ) {
				foreach ( $values as $key => $value ) {
					$row->{$key} = $value;
				}
			}
			return count( $rows );
		}
	}

	class FakeModel {
		public function __construct( array $attributes = array() ) {
			foreach ( $attributes as $key => $value ) {
				$this->{$key} = $value;
			}
		}

		public function fill( array $attributes ) {
			foreach ( $attributes as $key => $value ) {
				$this->{$key} = $value;
			}
			return $this;
		}

		public function save() {
			return true;
		}
	}

	class OrderTransaction extends FakeModel {
		public static $rows = array();
		public $id;
		public $order_id;
		public $uuid;
		public $status           = 'pending';
		public $total            = 0;
		public $currency         = 'USD';
		public $payment_method   = 'cryptonly';
		public $vendor_charge_id = '';
		public $payment_method_type = '';
		public $meta             = array();

		public static function query() {
			return new FakeQuery( self::$rows );
		}
	}

	class Order extends FakeModel {
		public static $rows = array();
		public $id;
		public $status         = 'on-hold';
		public $payment_status = 'pending';
		public $payment_method = 'cryptonly';
		public $total_amount   = 0;
		public $total_paid     = 0;
		public $currency       = 'USD';
		public $customer_id;
		public $order_items    = array();

		public static function query() {
			return new FakeQuery( self::$rows );
		}
	}
}

namespace FluentCart\App\Services\Payments {
	class PaymentInstance {
		public $order;
		public $transaction;
		public $subscription;
	}
}

namespace FluentCart\App\Modules\PaymentMethods\Core {
	abstract class BaseGatewaySettings {
		public static $stored = array();
		public $settings;
		public $methodHandler;

		public function __construct() {
			$this->settings = array_merge( static::getDefaults(), self::$stored );
		}
	}

	abstract class AbstractPaymentGateway {
		public array $supportedFeatures = array();
		public $settings;

		public function __construct( BaseGatewaySettings $settings ) {
			$this->settings = $settings;
		}

		protected function getListenerUrl( $args = null ) {
			return array( 'listener_url' => 'https://shop.example/?fluent-cart=fct_payment_listener_ipn&method=cryptonly' );
		}

		public function getSuccessUrl( $transaction, $args = array() ) {
			return 'https://shop.example/receipt/?trx_hash=' . $transaction->uuid;
		}

		public static function getCancelUrl(): string {
			return 'https://shop.example/checkout/';
		}

		public function renderStoreModeNotice(): string {
			return '';
		}
	}
}

namespace {
	foreach ( array( 'Invoice', 'Security', 'ApiClient', 'Settings', 'Gateway', 'PaymentProcessor', 'Webhook' ) as $class ) {
		require_once dirname( __DIR__ ) . '/includes/' . $class . '.php';
	}
}
