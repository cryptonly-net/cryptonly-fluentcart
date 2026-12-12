<?php
// phpcs:ignoreFile

namespace Cryptonly\FluentCart\Tests;

use Cryptonly\FluentCart\Invoice;
use PHPUnit\Framework\TestCase;

class InvoiceTest extends TestCase {

	public function test_open_and_terminal_statuses() {
		foreach ( array( '', 'created', 'processing' ) as $status ) {
			$this->assertTrue( Invoice::isOpen( $status ), $status );
		}
		foreach ( array( 'paid', 'overpaid', 'partially_paid', 'expired', 'failed', 'cancelled', 'suspended' ) as $status ) {
			$this->assertFalse( Invoice::isOpen( $status ), $status );
		}
	}

	public function test_order_reference_adds_attempt_suffix() {
		$this->assertSame( 'FC-12', Invoice::orderReference( 'FC-', 12 ) );
		$this->assertSame( 'FC-12', Invoice::orderReference( 'FC-', 12, 1 ) );
		$this->assertSame( 'FC-12-3', Invoice::orderReference( 'FC-', 12, 3 ) );
		$this->assertSame( '12-2', Invoice::orderReference( '', 12, 2 ) );
	}

	public function test_prefix_validation() {
		foreach ( array( '', 'FC-', 'shop_a-', 'X' ) as $prefix ) {
			$this->assertTrue( Invoice::isValidPrefix( $prefix ), $prefix );
		}
		foreach ( array( 'FC1', 'F C-', 'FC/', str_repeat( 'a', 33 ) ) as $prefix ) {
			$this->assertFalse( Invoice::isValidPrefix( $prefix ), $prefix );
		}
	}

	public function test_amount_conversion() {
		$this->assertSame( 10.5, Invoice::fromCents( 1050 ) );
		$this->assertSame( 1049, Invoice::toCentsFloor( 10.499 ) );
		$this->assertSame( 1050, Invoice::toCentsFloor( 10.50 ) );
		$this->assertSame( 115, Invoice::toCentsFloor( 1.15 ) );
	}

	public function test_fiat_amount_received_uses_the_crypto_ratio_not_the_settlement_amount() {
		$invoice = array(
			'amount'               => 100,
			'cryptoAmountExpected' => 0.002,
			'cryptoAmountReceived' => 0.0015,
			'settlement'           => array(
				'amountPaid'       => 0.0015,
				'commissionAmount' => 0.00002,
				'netAmount'        => 0.00148,
			),
		);
		$this->assertSame( 75.0, Invoice::fiatAmountReceived( $invoice ) );

		$invoice['cryptoAmountReceived'] = 0.003;
		$invoice['settlement']           = array(
			'amountPaid'       => 0.003,
			'commissionAmount' => 0.00004,
			'netAmount'        => 0.00296,
		);
		$this->assertSame( 100.0, Invoice::fiatAmountReceived( $invoice ), 'never more than the invoice amount' );

		$this->assertNull( Invoice::fiatAmountReceived( array( 'amount' => 10 ) ) );
		$this->assertNull( Invoice::fiatAmountReceived( array( 'amount' => 100, 'settlement' => array( 'amountPaid' => 50 ) ) ) );
	}

	public function test_fiat_amount_received_leaves_out_the_network_fee() {
		// USDT Tron, 10.00 USD: 10.00 base + 1.62 fee asked, 5.81 sent.
		$invoice = array(
			'amount'               => 10,
			'cryptoAmountExpected' => 11.62,
			'cryptoAmountReceived' => 5.81,
			'settlement'           => array(
				'amountPaid'       => 5.81,
				'commissionAmount' => 0.05,
				'netAmount'        => 4.14,
			),
		);
		$this->assertSame( 4.19, Invoice::fiatAmountReceived( $invoice ) );

		// Only the fee arrived: nothing pays the order.
		$invoice['cryptoAmountReceived'] = 1.62;
		$invoice['settlement']           = array(
			'amountPaid'       => 1.62,
			'commissionAmount' => 0,
			'netAmount'        => 0,
		);
		$this->assertNull( Invoice::fiatAmountReceived( $invoice ) );
	}

	public function test_covers_checks_currency_and_amount() {
		$invoice = array(
			'fiatCurrencyCode' => 'usd',
			'amount'           => 10.0,
		);
		$this->assertTrue( Invoice::covers( $invoice, 'USD', 1000 ) );
		$this->assertFalse( Invoice::covers( $invoice, 'USD', 1001 ) );
		$this->assertFalse( Invoice::covers( $invoice, 'EUR', 1000 ) );
	}

	private function payloadArgs( array $overrides = array() ) {
		return array_merge(
			array(
				'currency'    => 'usd',
				'total'       => 2500,
				'reference'   => 'FC-7',
				'number'      => '7',
				'description' => 'Order #7 – Example Shop',
				'items'       => array(
					array( 'name' => 'Mug', 'quantity' => 2, 'cost' => 1000 ),
					array( 'name' => 'Sticker', 'quantity' => 1, 'cost' => 500 ),
				),
				'return_url'  => 'https://shop.example/receipt/',
				'failed_url'  => 'https://shop.example/checkout/',
				'webhook_url' => 'https://shop.example/?fluent-cart=fct_payment_listener_ipn&method=cryptonly',
				'order_id'    => 7,
				'transaction' => 'trx-uuid',
				'customer_id' => '3',
			),
			$overrides
		);
	}

	public function test_create_payload() {
		$payload = Invoice::createPayload( $this->payloadArgs() );

		$this->assertSame( 'USD', $payload['fiatCurrencyCode'] );
		$this->assertSame( 25.0, $payload['amount'] );
		$this->assertSame( 'FC-7', $payload['orderId'] );
		$this->assertSame( '7', $payload['number'] );
		$this->assertSame( $payload['returnUrl'], $payload['successUrl'] );
		$this->assertSame( '3', $payload['customerId'] );
		$this->assertSame( array( 'name' => 'Mug', 'quantity' => 2, 'cost' => 10.0 ), $payload['items'][0] );
		$this->assertSame(
			array( 'order_id' => 7, 'transaction' => 'trx-uuid' ),
			Invoice::customPayload( array( 'customPayload' => $payload['customPayload'] ) )
		);
	}

	public function test_items_are_dropped_when_they_do_not_add_up_to_the_charge() {
		$payload = Invoice::createPayload( $this->payloadArgs( array( 'total' => 2999 ) ) );

		$this->assertArrayNotHasKey( 'items', $payload );
		$this->assertSame( 29.99, $payload['amount'] );
	}

	public function test_long_values_are_truncated() {
		$payload = Invoice::createPayload(
			$this->payloadArgs(
				array(
					'description' => str_repeat( 'é', 600 ),
					'customer_id' => str_repeat( '9', 80 ),
				)
			)
		);

		$this->assertSame( 512, mb_strlen( $payload['description'] ) );
		$this->assertSame( 52, strlen( $payload['customerId'] ) );
	}

	public function test_custom_payload_tolerates_garbage() {
		$this->assertSame( array( 'order_id' => 0, 'transaction' => '' ), Invoice::customPayload( array( 'customPayload' => 'not json' ) ) );
		$this->assertSame( array( 'order_id' => 0, 'transaction' => '' ), Invoice::customPayload( array() ) );
	}
}
