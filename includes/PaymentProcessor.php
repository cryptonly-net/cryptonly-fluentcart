<?php
/**
 * Creates or reuses the Cryptonly invoice for a FluentCart charge.
 *
 * @package Cryptonly\FluentCart
 */

namespace Cryptonly\FluentCart;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Services\Payments\PaymentInstance;

defined( 'ABSPATH' ) || exit;

/**
 * One FluentCart charge transaction maps to one open Cryptonly invoice at a time.
 * Its state lives in the transaction meta under "cryptonly".
 */
class PaymentProcessor {

	const META_KEY = 'cryptonly';

	/**
	 * Gateway.
	 *
	 * @var Gateway
	 */
	private $gateway;

	/**
	 * Constructor.
	 *
	 * @param Gateway $gateway Gateway.
	 */
	public function __construct( Gateway $gateway ) {
		$this->gateway = $gateway;
	}

	/**
	 * Return a redirect to the hosted payment page.
	 *
	 * @param PaymentInstance $payment_instance Payment instance.
	 * @return array|\WP_Error
	 */
	public function pay( PaymentInstance $payment_instance ) {
		$order       = $payment_instance->order;
		$transaction = $payment_instance->transaction;
		$unavailable = new \WP_Error( 'cryptonly_unavailable', __( 'Crypto payment is not available right now. Please choose another payment method or try again later.', 'cryptonly-crypto-payments-for-fluentcart' ) );

		if ( ! $transaction || (int) $transaction->total <= 0 ) {
			return $unavailable;
		}

		$webhook_url = $this->gateway->webhookUrl();
		if ( ! Security::isPublicHttpsUrl( $webhook_url ) ) {
			self::log( $order->id, __( 'Cryptonly payment not started', 'cryptonly-crypto-payments-for-fluentcart' ), __( 'Cryptonly can only send payment confirmations to a public https:// address. Serve the site over HTTPS on a public domain.', 'cryptonly-crypto-payments-for-fluentcart' ), 'error' );
			return $unavailable;
		}

		$client   = $this->gateway->client();
		$currency = strtoupper( (string) ( $transaction->currency ? $transaction->currency : $order->currency ) );
		$total    = (int) $transaction->total;
		$state    = self::state( $transaction );
		$attempt  = 1;

		if ( ! empty( $state['invoice_id'] ) ) {
			$reuse = $this->reuse( $client, $state, $currency, $total );
			if ( is_wp_error( $reuse ) ) {
				return $reuse;
			}
			if ( is_string( $reuse ) ) {
				return self::redirect( $reuse );
			}
			$attempt = (int) ( $state['attempt'] ?? 1 ) + 1;
		}

		$settings = $this->gateway->cryptonlySettings();
		$invoice  = null;

		for ( $tries = 0; $tries < Invoice::MAX_ATTEMPTS; $tries++, $attempt++ ) {
			$reference = Invoice::orderReference( $settings->orderIdPrefix(), $order->id, $attempt );
			$created   = $client->createInvoice(
				Invoice::createPayload(
					array(
						'currency'    => $currency,
						'total'       => $total,
						'reference'   => $reference,
						'number'      => (string) $order->id,
						'description' => self::description( $order ),
						'items'       => self::items( $order ),
						'return_url'  => $this->gateway->getSuccessUrl( $transaction ),
						'failed_url'  => Gateway::getCancelUrl(),
						'webhook_url' => $webhook_url,
						'order_id'    => $order->id,
						'transaction' => $transaction->uuid,
						'customer_id' => $order->customer_id ? (string) $order->customer_id : '',
					)
				)
			);

			if ( ! is_wp_error( $created ) ) {
				$invoice = $created;
				break;
			}

			if ( 409 !== (int) ( $created->get_error_data()['status'] ?? 0 ) ) {
				self::log( $order->id, __( 'Cryptonly invoice not created', 'cryptonly-crypto-payments-for-fluentcart' ), $created->get_error_message(), 'error' );
				return $unavailable;
			}

			// The reference is taken. Reuse it only if it is this transaction's open invoice for the same amount.
			$existing = $client->getInvoiceByReference( $reference );
			if ( ! is_wp_error( $existing ) && Invoice::isOpen( $existing['status'] ?? '' )
				&& Invoice::customPayload( $existing )['transaction'] === $transaction->uuid
				&& Invoice::covers( $existing, $currency, $total ) ) {
				$invoice = $existing;
				break;
			}
		}

		if ( ! $invoice || empty( $invoice['id'] ) ) {
			self::log( $order->id, __( 'Cryptonly invoice not created', 'cryptonly-crypto-payments-for-fluentcart' ), __( 'Every order reference for this order is already used in Cryptonly. Change the order ID prefix.', 'cryptonly-crypto-payments-for-fluentcart' ), 'error' );
			return $unavailable;
		}

		$url = (string) ( $invoice['paymentPageUrl'] ?? '' );
		if ( ! Security::isAllowedPaymentPageUrl( $url ) ) {
			self::log( $order->id, __( 'Cryptonly invoice not used', 'cryptonly-crypto-payments-for-fluentcart' ), __( 'The payment page address returned by the API is not on cryptonly.net.', 'cryptonly-crypto-payments-for-fluentcart' ), 'error' );
			return $unavailable;
		}

		self::saveState(
			$transaction,
			array(
				'invoice_id' => (string) $invoice['id'],
				'reference'  => $reference,
				'attempt'    => $attempt,
				'url'        => $url,
				'total'      => $total,
				'currency'   => $currency,
				'mode'       => $settings->getMode(),
			),
			array( 'vendor_charge_id' => (string) $invoice['id'] )
		);

		self::log(
			$order->id,
			__( 'Cryptonly invoice created', 'cryptonly-crypto-payments-for-fluentcart' ),
			sprintf(
				/* translators: 1: order reference, 2: amount, 3: currency, 4: invoice ID */
				__( 'Order %1$s: %2$s %3$s, invoice %4$s. Waiting for the customer to pay.', 'cryptonly-crypto-payments-for-fluentcart' ),
				$reference,
				number_format( Invoice::fromCents( $total ), 2, '.', '' ),
				$currency,
				$invoice['id']
			)
		);

		return self::redirect( $url );
	}

	/**
	 * Cancel the open invoice of a cancelled order.
	 *
	 * @param Order $order Order.
	 */
	public function cancelOpenInvoice( $order ) {
		$transactions = OrderTransaction::query()
			->where( 'order_id', $order->id )
			->where( 'payment_method', Gateway::SLUG )
			->where( 'status', Status::TRANSACTION_PENDING )
			->get();

		foreach ( $transactions as $transaction ) {
			$state = self::state( $transaction );
			if ( empty( $state['invoice_id'] ) ) {
				continue;
			}

			$client = $this->gateway->client( $state['mode'] ?? null );
			$result = $client->cancelInvoice( $state['invoice_id'] );

			self::log(
				$order->id,
				__( 'Cryptonly invoice cancelled', 'cryptonly-crypto-payments-for-fluentcart' ),
				is_wp_error( $result )
					/* translators: %s: error message */
					? sprintf( __( 'The order was cancelled, but the invoice could not be cancelled: %s', 'cryptonly-crypto-payments-for-fluentcart' ), $result->get_error_message() )
					/* translators: %s: invoice ID */
					: sprintf( __( 'Invoice %s was cancelled because the order was cancelled.', 'cryptonly-crypto-payments-for-fluentcart' ), $state['invoice_id'] ),
				is_wp_error( $result ) ? 'warning' : 'info'
			);
		}
	}

	/**
	 * Decide what to do with the transaction's previous invoice.
	 *
	 * @param ApiClient $client   Client.
	 * @param array     $state    Stored state.
	 * @param string    $currency Charge currency.
	 * @param int       $total    Charge in hundredths.
	 * @return string|true|\WP_Error Payment URL to reuse, true to create a new invoice, or an error.
	 */
	private function reuse( ApiClient $client, array $state, $currency, $total ) {
		$invoice = $client->getInvoice( $state['invoice_id'] );

		if ( is_wp_error( $invoice ) ) {
			$status = (int) ( $invoice->get_error_data()['status'] ?? 0 );
			if ( 0 === $status || $status >= 500 ) {
				return new \WP_Error( 'cryptonly_unavailable', __( 'Crypto payment is not available right now. Please try again in a minute.', 'cryptonly-crypto-payments-for-fluentcart' ) );
			}
			return true;
		}

		$status = (string) ( $invoice['status'] ?? '' );

		if ( in_array( $status, Invoice::settledStatuses(), true ) || 'partially_paid' === $status ) {
			return new \WP_Error( 'cryptonly_already_paid', __( 'A payment for this order has already been received. Please wait for the confirmation or contact the store.', 'cryptonly-crypto-payments-for-fluentcart' ) );
		}

		if ( ! Invoice::isOpen( $status ) ) {
			return true;
		}

		$unchanged = (int) ( $state['total'] ?? 0 ) === $total && ( $state['currency'] ?? '' ) === $currency;
		$url       = (string) ( $invoice['paymentPageUrl'] ?? ( $state['url'] ?? '' ) );

		if ( $unchanged && 'processing' !== $status && Security::isAllowedPaymentPageUrl( $url ) ) {
			return $url;
		}

		if ( 'processing' === $status ) {
			// A transfer is on its way to the old invoice: never replace it.
			return $unchanged && Security::isAllowedPaymentPageUrl( $url )
				? $url
				: new \WP_Error( 'cryptonly_payment_processing', __( 'A crypto payment for this order is being confirmed. Please wait a few minutes before changing the order.', 'cryptonly-crypto-payments-for-fluentcart' ) );
		}

		// The cart changed since the invoice was issued: close the old invoice and issue a new one.
		$client->cancelInvoice( $state['invoice_id'] );

		return true;
	}

	/**
	 * Stored Cryptonly state of a transaction.
	 *
	 * @param OrderTransaction $transaction Transaction.
	 * @return array
	 */
	public static function state( $transaction ) {
		$meta = $transaction->meta;

		return is_array( $meta ) && isset( $meta[ self::META_KEY ] ) && is_array( $meta[ self::META_KEY ] ) ? $meta[ self::META_KEY ] : array();
	}

	/**
	 * Merge Cryptonly state into the transaction meta and save other columns.
	 *
	 * @param OrderTransaction $transaction Transaction.
	 * @param array            $state       State to merge.
	 * @param array            $columns     Other columns to update.
	 */
	public static function saveState( $transaction, array $state, array $columns = array() ) {
		$meta                   = is_array( $transaction->meta ) ? $transaction->meta : array();
		$meta[ self::META_KEY ] = array_merge( self::state( $transaction ), $state );

		$transaction->fill( array_merge( $columns, array( 'meta' => $meta ) ) );
		$transaction->save();
	}

	/**
	 * Add an entry to the order activity log.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $title    Title.
	 * @param string $content  Content.
	 * @param string $level    info, warning or error.
	 */
	public static function log( $order_id, $title, $content, $level = 'info' ) {
		if ( function_exists( 'fluent_cart_add_log' ) ) {
			fluent_cart_add_log(
				$title,
				$content,
				$level,
				array(
					'module_name' => 'order',
					'module_id'   => (int) $order_id,
				)
			);
		}
	}

	/**
	 * Checkout response that sends the customer to the payment page.
	 *
	 * @param string $url Payment page URL.
	 * @return array
	 */
	private static function redirect( $url ) {
		return array(
			'status'      => 'success',
			'message'     => __( 'Redirecting to the Cryptonly payment page…', 'cryptonly-crypto-payments-for-fluentcart' ),
			'redirect_to' => $url,
		);
	}

	/**
	 * Payment page description: "Order #12 – Store name".
	 *
	 * @param Order $order Order.
	 * @return string
	 */
	private static function description( $order ) {
		return sprintf(
			/* translators: 1: order ID, 2: site name */
			__( 'Order #%1$s – %2$s', 'cryptonly-crypto-payments-for-fluentcart' ),
			$order->id,
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
	}

	/**
	 * Display line items in hundredths.
	 *
	 * @param Order $order Order.
	 * @return array
	 */
	private static function items( $order ) {
		$items = array();

		foreach ( $order->order_items ?? array() as $item ) {
			$name = trim( (string) $item->post_title );
			if ( '' !== trim( (string) $item->title ) && $item->title !== $item->post_title ) {
				$name = trim( $name . ' – ' . $item->title, ' –' );
			}

			$items[] = array(
				'name'     => $name,
				'quantity' => (int) $item->quantity,
				'cost'     => (int) $item->unit_price,
			);
		}

		return $items;
	}
}
