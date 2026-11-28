<?php
/**
 * Handles invoice.statusChanged webhooks.
 *
 * @package Cryptonly\FluentCart
 */

namespace Cryptonly\FluentCart;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Helpers\StatusHelper;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the signature, confirms the invoice with the API, then updates the transaction and order.
 *
 * Responses: 200 handled or ignored, 401 bad signature, 404 unknown transaction,
 * 503 temporary failure (Cryptonly retries).
 */
class Webhook {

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
	 * Entry point. Always ends the request.
	 */
	public function handle() {
		$raw_body  = (string) file_get_contents( 'php://input' );
		$signature = isset( $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ) ) : '';

		// Try the current mode first; invoices issued before a mode switch still report back.
		$settings = $this->gateway->cryptonlySettings();
		$current  = $settings->getMode();
		$verified = null;
		$mode     = $current;

		foreach ( array_unique( array( $current, 'live' === $current ? 'test' : 'live' ) ) as $candidate ) {
			$result = Security::verifyWebhook( $raw_body, $signature, $settings->webhookSecret( $candidate ) );
			if ( $result['ok'] ) {
				$verified = $result;
				$mode     = $candidate;
				break;
			}
		}

		if ( ! $verified ) {
			self::respond( 401, 'invalid_signature' );
		}

		$data        = $verified['envelope']['data'];
		$transaction = self::findTransaction( $data );

		if ( ! $transaction ) {
			self::respond( 404, 'unknown_transaction' );
		}

		$outcome = $this->sync( $transaction, (string) $data['id'], $mode );
		$codes   = array(
			'invoice_unavailable' => 503,
			'busy'                => 503,
			'unknown_order'       => 404,
		);

		self::respond( $codes[ $outcome ] ?? 200, $outcome );
	}

	/**
	 * When the customer lands on the receipt while the charge is still pending, ask the API
	 * for the invoice status, in case the webhook is late or could not reach the store.
	 *
	 * @param array $data Receipt request: trx_hash, method.
	 */
	public function syncOnReturn( $data ) {
		if ( Gateway::SLUG !== ( $data['method'] ?? '' ) || empty( $data['trx_hash'] ) ) {
			return;
		}

		$transaction = OrderTransaction::query()
			->where( 'payment_method', Gateway::SLUG )
			->where( 'uuid', (string) $data['trx_hash'] )
			->first();

		if ( ! $transaction || Status::TRANSACTION_PENDING !== $transaction->status ) {
			return;
		}

		$state = PaymentProcessor::state( $transaction );
		if ( ! empty( $state['invoice_id'] ) ) {
			$this->sync( $transaction, $state['invoice_id'], $state['mode'] ?? null );
		}
	}

	/**
	 * Read the invoice from the API and apply it under the transaction lock.
	 * Never act on a webhook body alone: the API is the source of truth.
	 *
	 * @param OrderTransaction $transaction Transaction.
	 * @param string           $invoice_id  Invoice ID.
	 * @param string|null      $mode        Mode the invoice was issued in.
	 * @return string Outcome code.
	 */
	public function sync( $transaction, $invoice_id, $mode = null ) {
		$invoice = $this->gateway->client( $mode )->getInvoice( $invoice_id );

		if ( is_wp_error( $invoice ) ) {
			return 'invoice_unavailable';
		}

		$payload = Invoice::customPayload( $invoice );
		if ( (string) ( $invoice['id'] ?? '' ) !== (string) $invoice_id
			|| ( '' !== $payload['transaction'] && $payload['transaction'] !== $transaction->uuid ) ) {
			return 'ignored_mismatch';
		}

		if ( ! self::lock( $transaction->id ) ) {
			return 'busy';
		}

		$transaction = OrderTransaction::query()->find( $transaction->id );
		$order       = $transaction ? Order::query()->find( $transaction->order_id ) : null;

		if ( ! $order ) {
			return 'unknown_order';
		}

		return $this->apply( $order, $transaction, $invoice );
	}

	/**
	 * Apply a confirmed invoice status.
	 *
	 * @param Order            $order       Order.
	 * @param OrderTransaction $transaction Transaction.
	 * @param array            $invoice     Invoice from the API.
	 * @return string Outcome code.
	 */
	public function apply( $order, $transaction, array $invoice ) {
		$status     = (string) ( $invoice['status'] ?? '' );
		$state      = PaymentProcessor::state( $transaction );
		$is_current = empty( $state['invoice_id'] ) || $state['invoice_id'] === $invoice['id'];

		PaymentProcessor::saveState(
			$transaction,
			array_filter(
				array(
					'last_status'     => $status,
					'last_invoice_id' => (string) $invoice['id'],
					'crypto_currency' => (string) ( $invoice['cryptoCurrencyCode'] ?? '' ),
					'crypto_received' => isset( $invoice['cryptoAmountReceived'] ) ? (string) $invoice['cryptoAmountReceived'] : '',
					'tx_hash'         => (string) ( $invoice['txHash'] ?? ( $invoice['settlement']['txHash'] ?? '' ) ),
				),
				'strlen'
			)
		);

		if ( in_array( $status, Invoice::settledStatuses(), true ) ) {
			$expected = (int) ( $state['total'] ?? $transaction->total );

			if ( Invoice::covers( $invoice, $transaction->currency, $expected ) ) {
				return $this->settle( $order, $transaction, $invoice, $state );
			}

			// Paid in full, but an invoice smaller than the charge (the cart grew after it was issued).
			$received = strtoupper( (string) ( $invoice['fiatCurrencyCode'] ?? '' ) ) === strtoupper( (string) $transaction->currency )
				? (float) ( $invoice['amount'] ?? 0 )
				: null;

			return $this->underpaid( $order, $transaction, $invoice, $received );
		}

		if ( 'partially_paid' === $status ) {
			return $this->underpaid( $order, $transaction, $invoice, Invoice::fiatAmountReceived( $invoice ) );
		}

		if ( in_array( $status, Invoice::failedStatuses(), true ) ) {
			return $is_current ? $this->fail( $order, $transaction, $invoice ) : 'ignored_stale';
		}

		if ( 'processing' === $status && $is_current && ( $state['logged_processing'] ?? '' ) !== $invoice['id'] ) {
			PaymentProcessor::saveState( $transaction, array( 'logged_processing' => (string) $invoice['id'] ) );
			PaymentProcessor::log(
				$order->id,
				__( 'Crypto payment detected', 'cryptonly-crypto-payments-for-fluentcart' ),
				sprintf(
					/* translators: %s: crypto currency */
					__( 'A %s transfer reached the invoice and is waiting for network confirmations.', 'cryptonly-crypto-payments-for-fluentcart' ),
					(string) ( $invoice['cryptoCurrencyCode'] ?? '' )
				)
			);
		}

		return 'noted';
	}

	/**
	 * Mark the charge paid in full.
	 *
	 * @param Order            $order       Order.
	 * @param OrderTransaction $transaction Transaction.
	 * @param array            $invoice     Invoice.
	 * @param array            $state       State before this webhook.
	 * @return string
	 */
	private function settle( $order, $transaction, array $invoice, array $state ) {
		if ( Status::TRANSACTION_SUCCEEDED === $transaction->status ) {
			return 'duplicate';
		}

		$transaction->fill(
			array(
				'status'              => Status::TRANSACTION_SUCCEEDED,
				'vendor_charge_id'    => (string) $invoice['id'],
				'payment_method_type' => 'crypto',
			)
		);
		$transaction->save();

		( new StatusHelper( $order ) )->syncOrderStatuses( $transaction );

		PaymentProcessor::log(
			$order->id,
			'overpaid' === $invoice['status'] ? __( 'Crypto payment received (overpaid)', 'cryptonly-crypto-payments-for-fluentcart' ) : __( 'Crypto payment received', 'cryptonly-crypto-payments-for-fluentcart' ),
			self::paymentSummary( $invoice )
				. ( 'overpaid' === $invoice['status'] ? ' ' . __( 'The customer sent more than the invoice amount; refund the extra from your Cryptonly dashboard if needed.', 'cryptonly-crypto-payments-for-fluentcart' ) : '' )
		);

		// The customer paid an older invoice: close the newer one so it cannot be paid twice.
		if ( ! empty( $state['invoice_id'] ) && $state['invoice_id'] !== $invoice['id'] ) {
			$this->gateway->client( $state['mode'] ?? null )->cancelInvoice( $state['invoice_id'] );
		}

		return 'settled';
	}

	/**
	 * Handle less money than the charge, per the Underpayments setting.
	 *
	 * @param Order            $order       Order.
	 * @param OrderTransaction $transaction Transaction.
	 * @param array            $invoice     Invoice.
	 * @param float|null       $received    Fiat value received, null when unknown.
	 * @return string
	 */
	private function underpaid( $order, $transaction, array $invoice, $received ) {
		$state = PaymentProcessor::state( $transaction );

		if ( Status::TRANSACTION_SUCCEEDED === $transaction->status || ( $state['underpaid_invoice'] ?? '' ) === $invoice['id'] ) {
			return 'duplicate';
		}

		$expected = (int) ( $state['total'] ?? $transaction->total );
		$cents    = null === $received ? 0 : min( $expected, Invoice::toCentsFloor( $received ) );
		$mode     = $this->gateway->cryptonlySettings()->underpayment();
		$summary  = self::paymentSummary( $invoice ) . ' ' . sprintf(
			/* translators: 1: amount received, 2: amount expected, 3: currency */
			__( 'Received about %1$s of %2$s %3$s.', 'cryptonly-crypto-payments-for-fluentcart' ),
			null === $received ? '?' : number_format( Invoice::fromCents( $cents ), 2, '.', '' ),
			number_format( Invoice::fromCents( $expected ), 2, '.', '' ),
			strtoupper( (string) $transaction->currency )
		);

		PaymentProcessor::saveState( $transaction, array( 'underpaid_invoice' => (string) $invoice['id'] ) );

		if ( Invoice::UNDERPAYMENT_RECORD === $mode && $cents > 0 ) {
			$transaction->fill(
				array(
					'status'              => Status::TRANSACTION_SUCCEEDED,
					'total'               => $cents,
					'vendor_charge_id'    => (string) $invoice['id'],
					'payment_method_type' => 'crypto',
				)
			);
			$transaction->save();

			$order = ( new StatusHelper( $order ) )->syncOrderStatuses( $transaction );
			$order = Order::query()->find( $transaction->order_id );

			if ( $order && Status::PAYMENT_PAID !== $order->payment_status ) {
				$order->payment_status = Status::PAYMENT_PARTIALLY_PAID;
				$order->save();
			}

			PaymentProcessor::log(
				$transaction->order_id,
				__( 'Crypto payment partially received', 'cryptonly-crypto-payments-for-fluentcart' ),
				$summary . ' ' . __( 'The amount received is recorded and the order is Partially Paid. Collect the rest or refund the customer.', 'cryptonly-crypto-payments-for-fluentcart' ),
				'warning'
			);

			return 'recorded_partial';
		}

		PaymentProcessor::log(
			$order->id,
			__( 'Crypto payment partially received: review needed', 'cryptonly-crypto-payments-for-fluentcart' ),
			$summary . ' ' . __( 'Nothing was marked paid and the order stays On Hold. Ship it, collect the rest or refund the customer.', 'cryptonly-crypto-payments-for-fluentcart' ),
			'warning'
		);

		return 'held_partial';
	}

	/**
	 * The invoice closed without money: the customer can pay again.
	 *
	 * @param Order            $order       Order.
	 * @param OrderTransaction $transaction Transaction.
	 * @param array            $invoice     Invoice.
	 * @return string
	 */
	private function fail( $order, $transaction, array $invoice ) {
		// Compare-and-set so a settled payment is never flipped back.
		$updated = OrderTransaction::query()
			->where( 'id', $transaction->id )
			->where( 'status', Status::TRANSACTION_PENDING )
			->update( array( 'status' => Status::TRANSACTION_FAILED ) );

		if ( ! $updated ) {
			return 'duplicate';
		}

		if ( Status::PAYMENT_PENDING === $order->payment_status ) {
			$order->payment_status = Status::PAYMENT_FAILED;
			$order->save();
		}

		$reasons = array(
			'expired'   => __( 'The invoice expired before the customer paid.', 'cryptonly-crypto-payments-for-fluentcart' ),
			'cancelled' => __( 'The invoice was cancelled.', 'cryptonly-crypto-payments-for-fluentcart' ),
			'failed'    => __( 'The payment failed.', 'cryptonly-crypto-payments-for-fluentcart' ),
		);

		PaymentProcessor::log(
			$order->id,
			__( 'Crypto payment not completed', 'cryptonly-crypto-payments-for-fluentcart' ),
			( $reasons[ $invoice['status'] ] ?? '' ) . ' ' . __( 'The customer can try again from the checkout.', 'cryptonly-crypto-payments-for-fluentcart' ),
			'warning'
		);

		return 'failed';
	}

	/**
	 * Find the charge transaction an invoice belongs to.
	 *
	 * @param array $invoice Invoice data from the webhook.
	 * @return OrderTransaction|null
	 */
	private static function findTransaction( array $invoice ) {
		$transaction = OrderTransaction::query()
			->where( 'payment_method', Gateway::SLUG )
			->where( 'vendor_charge_id', (string) $invoice['id'] )
			->first();

		if ( $transaction ) {
			return $transaction;
		}

		// An older invoice of the transaction, or a webhook that beat the redirect.
		$uuid = Invoice::customPayload( $invoice )['transaction'];

		return '' === $uuid ? null : OrderTransaction::query()
			->where( 'payment_method', Gateway::SLUG )
			->where( 'uuid', $uuid )
			->first();
	}

	/**
	 * "USDT_TRC20 50 received, tx abc…" line for the activity log.
	 *
	 * @param array $invoice Invoice.
	 * @return string
	 */
	private static function paymentSummary( array $invoice ) {
		$parts = array(
			sprintf(
				/* translators: %s: invoice ID */
				__( 'Invoice %s.', 'cryptonly-crypto-payments-for-fluentcart' ),
				$invoice['id']
			),
		);

		if ( isset( $invoice['cryptoAmountReceived'] ) && ! empty( $invoice['cryptoCurrencyCode'] ) ) {
			$parts[] = sprintf(
				/* translators: 1: crypto amount, 2: crypto currency */
				__( 'Received %1$s %2$s.', 'cryptonly-crypto-payments-for-fluentcart' ),
				$invoice['cryptoAmountReceived'],
				$invoice['cryptoCurrencyCode']
			);
		}

		$tx_hash = $invoice['txHash'] ?? ( $invoice['settlement']['txHash'] ?? '' );
		if ( $tx_hash ) {
			/* translators: %s: transaction hash */
			$parts[] = sprintf( __( 'Transaction %s.', 'cryptonly-crypto-payments-for-fluentcart' ), $tx_hash );
		}

		return implode( ' ', $parts );
	}

	/**
	 * Per-transaction MySQL lock, released at shutdown, so parallel deliveries apply once.
	 *
	 * @param int $transaction_id Transaction ID.
	 * @return bool
	 */
	private static function lock( $transaction_id ) {
		global $wpdb;

		$name = 'cryptonly_fct_' . md5( $wpdb->prefix . $transaction_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- advisory lock, not data.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 10 ) ) ) {
			return false;
		}

		register_shutdown_function(
			function () use ( $name ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- advisory lock, not data.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		);

		return true;
	}

	/**
	 * Send a JSON response and stop.
	 *
	 * @param int    $code    HTTP status.
	 * @param string $outcome Outcome code.
	 */
	private static function respond( $code, $outcome ) {
		wp_send_json( array( 'result' => $outcome ), $code );
	}
}
