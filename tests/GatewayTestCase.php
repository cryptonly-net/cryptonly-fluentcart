<?php
// phpcs:ignoreFile

namespace Cryptonly\FluentCart\Tests;

use Cryptonly\FluentCart\Gateway;
use FluentCart\Api\CurrencySettings;
use FluentCart\Api\StoreSettings;
use FluentCart\App\Helpers\StatusHelper;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings;
use PHPUnit\Framework\TestCase;

abstract class GatewayTestCase extends TestCase {

	const PAY_URL = 'https://sandbox-payments.cryptonly.net/invoice/tok';

	protected function setUp(): void {
		\WPStub::reset();
		StoreSettings::$mode              = 'test';
		CurrencySettings::$currency       = 'USD';
		StatusHelper::$calls              = 0;
		Order::$rows                      = array();
		OrderTransaction::$rows           = array();
		BaseGatewaySettings::$stored      = array(
			'is_active'           => 'yes',
			'test_api_key'        => 'enc:key_test',
			'test_webhook_secret' => 'enc:whsec_test',
			'live_api_key'        => 'enc:key_live',
			'live_webhook_secret' => 'enc:whsec_live',
		);
	}

	protected function gateway( array $settings = array() ) {
		BaseGatewaySettings::$stored = array_merge( BaseGatewaySettings::$stored, $settings );
		return new Gateway();
	}

	protected function order( array $attributes = array() ) {
		$order = new Order(
			array_merge(
				array(
					'id'           => 12,
					'total_amount' => 2500,
					'customer_id'  => 3,
					'order_items'  => array(
						(object) array( 'post_title' => 'Mug', 'title' => 'Mug', 'quantity' => 1, 'unit_price' => 2500 ),
					),
				),
				$attributes
			)
		);
		Order::$rows[] = $order;
		return $order;
	}

	protected function transaction( array $attributes = array() ) {
		$transaction = new OrderTransaction(
			array_merge(
				array(
					'id'       => 40,
					'order_id' => 12,
					'uuid'     => 'trx-uuid',
					'total'    => 2500,
				),
				$attributes
			)
		);
		OrderTransaction::$rows[] = $transaction;
		return $transaction;
	}

	protected function invoice( array $overrides = array() ) {
		return array_merge(
			array(
				'id'                   => 'inv-1',
				'orderId'              => 'FC-12',
				'status'               => 'created',
				'amount'               => 25.0,
				'fiatCurrencyCode'     => 'USD',
				'cryptoCurrencyCode'   => 'USDT_TRC20',
				'cryptoAmountExpected' => 25.0,
				'paymentPageUrl'       => self::PAY_URL,
				'customPayload'        => json_encode( array( 'fluentcart_order_id' => 12, 'fluentcart_transaction' => 'trx-uuid' ) ),
			),
			$overrides
		);
	}

	protected function stub( $method_path, $status, $body ) {
		\WPStub::$http[ $method_path ][] = array( $status, $body );
	}

	protected function requests( $method_path ) {
		return array_values(
			array_filter(
				\WPStub::$requests,
				function ( $request ) use ( $method_path ) {
					return $request['method'] . ' ' . $request['path'] === $method_path;
				}
			)
		);
	}

	protected function logTitles() {
		return array_column( \WPStub::$logs, 'title' );
	}
}
