<?php
// phpcs:ignoreFile

namespace Cryptonly\FluentCart\Tests;

use Cryptonly\FluentCart\PaymentProcessor;
use FluentCart\App\Services\Payments\PaymentInstance;

class PaymentProcessorTest extends GatewayTestCase {

	private function pay( $order, $transaction ) {
		$instance              = new PaymentInstance();
		$instance->order       = $order;
		$instance->transaction = $transaction;

		return ( new PaymentProcessor( $this->gateway() ) )->pay( $instance );
	}

	public function test_creates_an_invoice_and_redirects() {
		$this->stub( 'POST /invoice', 201, array( 'data' => $this->invoice() ) );
		$transaction = $this->transaction();

		$result = $this->pay( $this->order(), $transaction );

		$this->assertSame( array( 'status' => 'success', 'message' => $result['message'], 'redirect_to' => self::PAY_URL ), $result );
		$body = json_decode( \WPStub::$requests[0]['body'], true );
		$this->assertSame( 'FC-12', $body['orderId'] );
		$this->assertEquals( 25, $body['amount'] );
		$this->assertSame( 'https://shop.example/?fluent-cart=fct_payment_listener_ipn&method=cryptonly', $body['webhookUrl'] );
		$this->assertSame( 'https://shop.example/receipt/?trx_hash=trx-uuid', $body['successUrl'] );
		$this->assertSame( 'https://shop.example/checkout/', $body['failedUrl'] );
		$this->assertCount( 1, $body['items'] );
		$this->assertSame( 'inv-1', $transaction->vendor_charge_id );
		$this->assertSame( 'FC-12', PaymentProcessor::state( $transaction )['reference'] );
		$this->assertSame( 'test', PaymentProcessor::state( $transaction )['mode'] );
	}

	public function test_reuses_the_open_invoice_when_the_charge_is_unchanged() {
		$transaction = $this->transaction();
		PaymentProcessor::saveState( $transaction, array( 'invoice_id' => 'inv-1', 'attempt' => 1, 'total' => 2500, 'currency' => 'USD', 'url' => self::PAY_URL ) );
		$this->stub( 'GET /invoice', 200, $this->invoice() );

		$result = $this->pay( $this->order(), $transaction );

		$this->assertSame( self::PAY_URL, $result['redirect_to'] );
		$this->assertCount( 0, $this->requests( 'POST /invoice' ) );
	}

	public function test_changed_cart_cancels_the_old_invoice_and_uses_the_next_reference() {
		$transaction = $this->transaction( array( 'total' => 3000 ) );
		PaymentProcessor::saveState( $transaction, array( 'invoice_id' => 'inv-1', 'attempt' => 1, 'total' => 2500, 'currency' => 'USD' ) );
		$this->stub( 'GET /invoice', 200, $this->invoice() );
		$this->stub( 'POST /invoice/cancel', 200, '' );
		$this->stub( 'POST /invoice', 201, $this->invoice( array( 'id' => 'inv-2', 'amount' => 30.0 ) ) );

		$this->pay( $this->order( array( 'total_amount' => 3000 ) ), $transaction );

		$this->assertStringContainsString( 'id=inv-1', $this->requests( 'POST /invoice/cancel' )[0]['url'] );
		$this->assertSame( 'FC-12-2', json_decode( $this->requests( 'POST /invoice' )[0]['body'], true )['orderId'] );
		$this->assertSame( 2, PaymentProcessor::state( $transaction )['attempt'] );
		$this->assertSame( 'inv-2', $transaction->vendor_charge_id );
	}

	public function test_expired_invoice_gets_a_new_reference_without_cancel() {
		$transaction = $this->transaction();
		PaymentProcessor::saveState( $transaction, array( 'invoice_id' => 'inv-1', 'attempt' => 2, 'total' => 2500, 'currency' => 'USD' ) );
		$this->stub( 'GET /invoice', 200, $this->invoice( array( 'status' => 'expired' ) ) );
		$this->stub( 'POST /invoice', 201, $this->invoice( array( 'id' => 'inv-3' ) ) );

		$this->pay( $this->order(), $transaction );

		$this->assertCount( 0, $this->requests( 'POST /invoice/cancel' ) );
		$this->assertSame( 'FC-12-3', json_decode( $this->requests( 'POST /invoice' )[0]['body'], true )['orderId'] );
	}

	public function test_taken_reference_moves_on_unless_it_is_this_transactions_invoice() {
		$this->stub( 'POST /invoice', 409, array( 'message' => 'exists' ) );
		$this->stub( 'GET /invoice', 200, $this->invoice( array( 'customPayload' => json_encode( array( 'fluentcart_transaction' => 'other-shop' ) ) ) ) );
		$this->stub( 'POST /invoice', 409, array( 'message' => 'exists' ) );
		$this->stub( 'GET /invoice', 200, $this->invoice( array( 'id' => 'inv-9', 'orderId' => 'FC-12-2' ) ) );
		$transaction = $this->transaction();

		$result = $this->pay( $this->order(), $transaction );

		$this->assertSame( self::PAY_URL, $result['redirect_to'] );
		$this->assertSame( 'inv-9', $transaction->vendor_charge_id );
		$this->assertSame( 'FC-12-2', PaymentProcessor::state( $transaction )['reference'] );
	}

	public function test_paid_invoice_blocks_a_second_payment() {
		$transaction = $this->transaction();
		PaymentProcessor::saveState( $transaction, array( 'invoice_id' => 'inv-1', 'total' => 2500, 'currency' => 'USD' ) );
		$this->stub( 'GET /invoice', 200, $this->invoice( array( 'status' => 'paid' ) ) );

		$this->assertSame( 'cryptonly_already_paid', $this->pay( $this->order(), $transaction )->get_error_code() );
	}

	public function test_api_error_is_logged_and_the_customer_sees_a_generic_message() {
		$this->stub( 'POST /invoice', 400, array( 'message' => 'fiatCurrencyCode is not supported' ) );

		$result = $this->pay( $this->order(), $this->transaction() );

		$this->assertSame( 'cryptonly_unavailable', $result->get_error_code() );
		$this->assertSame( 'fiatCurrencyCode is not supported', \WPStub::$logs[0]['content'] );
		$this->assertSame( 'error', \WPStub::$logs[0]['level'] );
	}

	public function test_payment_page_outside_cryptonly_is_refused() {
		$this->stub( 'POST /invoice', 201, $this->invoice( array( 'paymentPageUrl' => 'https://phish.example/invoice/tok' ) ) );

		$this->assertSame( 'cryptonly_unavailable', $this->pay( $this->order(), $this->transaction() )->get_error_code() );
	}

	public function test_cancel_open_invoice_on_order_cancel() {
		$transaction = $this->transaction();
		PaymentProcessor::saveState( $transaction, array( 'invoice_id' => 'inv-1', 'mode' => 'test' ) );
		$this->stub( 'POST /invoice/cancel', 204, '' );

		( new PaymentProcessor( $this->gateway() ) )->cancelOpenInvoice( $this->order() );

		$this->assertCount( 1, $this->requests( 'POST /invoice/cancel' ) );
		$this->assertSame( 'Cryptonly invoice cancelled', \WPStub::$logs[0]['title'] );
	}
}
