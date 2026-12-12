<?php
// phpcs:ignoreFile

namespace Cryptonly\FluentCart\Tests;

use Cryptonly\FluentCart\PaymentProcessor;
use Cryptonly\FluentCart\Webhook;
use FluentCart\App\Helpers\StatusHelper;

class WebhookTest extends GatewayTestCase {

	private $order;
	private $transaction;

	protected function setUp(): void {
		parent::setUp();
		$this->order       = $this->order();
		$this->transaction = $this->transaction( array( 'vendor_charge_id' => 'inv-1' ) );
		PaymentProcessor::saveState( $this->transaction, array( 'invoice_id' => 'inv-1', 'attempt' => 1, 'total' => 2500, 'currency' => 'USD', 'mode' => 'test' ) );
	}

	private function apply( array $invoice, array $settings = array() ) {
		return ( new Webhook( $this->gateway( $settings ) ) )->apply( $this->order, $this->transaction, $this->invoice( $invoice ) );
	}

	public function test_paid_settles_once() {
		$this->assertSame( 'settled', $this->apply( array( 'status' => 'paid', 'cryptoAmountReceived' => 25, 'txHash' => '0xabc' ) ) );
		$this->assertSame( 'succeeded', $this->transaction->status );
		$this->assertSame( 'paid', $this->order->payment_status );
		$this->assertSame( '0xabc', PaymentProcessor::state( $this->transaction )['tx_hash'] );
		$this->assertStringContainsString( 'Transaction 0xabc.', \WPStub::$logs[0]['content'] );

		$this->assertSame( 'duplicate', $this->apply( array( 'status' => 'paid' ) ) );
		$this->assertSame( 1, StatusHelper::$calls );
	}

	public function test_overpaid_settles_with_a_note() {
		$this->assertSame( 'settled', $this->apply( array( 'status' => 'overpaid', 'cryptoAmountReceived' => 30 ) ) );
		$this->assertSame( 'Crypto payment received (overpaid)', \WPStub::$logs[0]['title'] );
	}

	public function test_paid_after_expiry_still_settles() {
		$this->assertSame( 'failed', $this->apply( array( 'status' => 'expired' ) ) );
		$this->assertSame( 'failed', $this->order->payment_status );

		$this->assertSame( 'settled', $this->apply( array( 'status' => 'paid' ) ) );
		$this->assertSame( 'paid', $this->order->payment_status );
	}

	public function test_partial_payment_held_for_review_by_default() {
		$invoice = $this->partial( 10 );

		$this->assertSame( 'held_partial', $this->apply( $invoice ) );
		$this->assertSame( 'pending', $this->transaction->status );
		$this->assertSame( 'pending', $this->order->payment_status );
		$this->assertSame( 'on-hold', $this->order->status );
		$this->assertStringContainsString( 'Received about 10.00 of 25.00 USD', \WPStub::$logs[0]['content'] );

		$this->assertSame( 'duplicate', $this->apply( $invoice ) );
		$this->assertCount( 1, \WPStub::$logs );
	}

	public function test_partial_payment_recorded_when_configured() {
		$this->assertSame( 'recorded_partial', $this->apply( $this->partial( 10 ), array( 'underpayment' => 'record' ) ) );
		$this->assertSame( 'succeeded', $this->transaction->status );
		$this->assertSame( 1000, $this->transaction->total );
		$this->assertSame( 'partially_paid', $this->order->payment_status );
		$this->assertSame( 1000, $this->order->total_paid );
	}

	public function test_record_without_usable_amounts_falls_back_to_hold() {
		$this->assertSame( 'held_partial', $this->apply( array( 'status' => 'partially_paid', 'cryptoAmountExpected' => 0 ), array( 'underpayment' => 'record' ) ) );
		$this->assertSame( 'pending', $this->transaction->status );
	}

	public function test_paid_invoice_smaller_than_the_charge_is_an_underpayment() {
		$this->assertSame( 'held_partial', $this->apply( array( 'status' => 'paid', 'amount' => 20.0 ) ) );
		$this->assertSame( 'pending', $this->transaction->status );
	}

	public function test_failure_marks_transaction_failed_once() {
		$this->assertSame( 'failed', $this->apply( array( 'status' => 'cancelled' ) ) );
		$this->assertSame( 'failed', $this->transaction->status );
		$this->assertSame( 'duplicate', $this->apply( array( 'status' => 'cancelled' ) ) );
	}

	public function test_failure_never_downgrades_a_paid_transaction() {
		$this->apply( array( 'status' => 'paid' ) );

		$this->assertSame( 'duplicate', $this->apply( array( 'status' => 'expired' ) ) );
		$this->assertSame( 'succeeded', $this->transaction->status );
		$this->assertSame( 'paid', $this->order->payment_status );
	}

	public function test_stale_invoice_failure_is_ignored() {
		PaymentProcessor::saveState( $this->transaction, array( 'invoice_id' => 'inv-2' ) );

		$this->assertSame( 'ignored_stale', $this->apply( array( 'status' => 'expired' ) ) );
		$this->assertSame( 'pending', $this->transaction->status );
	}

	public function test_paying_an_older_invoice_settles_and_cancels_the_newer_one() {
		PaymentProcessor::saveState( $this->transaction, array( 'invoice_id' => 'inv-2' ) );
		$this->stub( 'POST /invoice/cancel', 204, '' );

		$this->assertSame( 'settled', $this->apply( array( 'status' => 'paid' ) ) );
		$this->assertStringContainsString( 'id=inv-2', $this->requests( 'POST /invoice/cancel' )[0]['url'] );
		$this->assertSame( 'inv-1', $this->transaction->vendor_charge_id );
	}

	public function test_processing_is_logged_once() {
		$this->assertSame( 'noted', $this->apply( array( 'status' => 'processing' ) ) );
		$this->assertSame( 'noted', $this->apply( array( 'status' => 'processing' ) ) );
		$this->assertSame( array( 'Crypto payment detected' ), $this->logTitles() );
		$this->assertSame( 'noted', $this->apply( array( 'status' => 'created' ) ) );
	}

	public function test_sync_reads_the_invoice_from_the_api() {
		$this->stub( 'GET /invoice', 200, $this->invoice( array( 'status' => 'paid' ) ) );
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public function prepare( $query, ...$args ) {
				return $query;
			}
			public function get_var( $query ) {
				return '1';
			}
		};

		$this->assertSame( 'settled', ( new Webhook( $this->gateway() ) )->sync( $this->transaction, 'inv-1', 'test' ) );
		$this->assertSame( 'succeeded', \FluentCart\App\Models\OrderTransaction::query()->find( 40 )->status );
	}

	public function test_sync_ignores_an_invoice_of_another_transaction() {
		$this->stub( 'GET /invoice', 200, $this->invoice( array( 'customPayload' => json_encode( array( 'fluentcart_transaction' => 'someone-else' ) ) ) ) );

		$this->assertSame( 'ignored_mismatch', ( new Webhook( $this->gateway() ) )->sync( $this->transaction, 'inv-1' ) );
	}

	public function test_sync_reports_an_unreachable_api() {
		$this->assertSame( 'invoice_unavailable', ( new Webhook( $this->gateway() ) )->sync( $this->transaction, 'inv-1' ) );
	}

	/**
	 * A partially paid invoice as the API sends it: no network fee here, so 10 of 25 crypto is worth 10.00.
	 *
	 * @param float $received Crypto received.
	 * @return array
	 */
	private function partial( $received ) {
		return array(
			'status'               => 'partially_paid',
			'cryptoAmountReceived' => $received,
			'settlement'           => array(
				'amountPaid'       => $received,
				'commissionAmount' => 0.13,
				'netAmount'        => $received - 0.13,
			),
		);
	}
}
