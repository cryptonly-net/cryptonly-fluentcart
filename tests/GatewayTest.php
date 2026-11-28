<?php
// phpcs:ignoreFile

namespace Cryptonly\FluentCart\Tests;

use Cryptonly\FluentCart\ApiClient;
use Cryptonly\FluentCart\Gateway;
use FluentCart\Api\CurrencySettings;
use FluentCart\Api\StoreSettings;

class GatewayTest extends GatewayTestCase {

	public function test_api_client_sends_key_and_unwraps_data() {
		$this->stub( 'GET /currencies/fiat', 200, array( 'data' => array( array( 'code' => 'USD' ) ) ) );

		$rows = ( new ApiClient( 'key_test', 'test' ) )->listFiatCurrencies();

		$this->assertSame( array( array( 'code' => 'USD' ) ), $rows );
		$this->assertSame( 'key_test', \WPStub::$requests[0]['key'] );
		$this->assertStringStartsWith( CRYPTONLY_FCT_API_TEST, \WPStub::$requests[0]['url'] );
	}

	public function test_api_base_url_follows_mode_and_filter() {
		$this->stub( 'GET /currencies/fiat', 200, array() );
		( new ApiClient( 'k', 'live' ) )->listFiatCurrencies();
		$this->assertStringStartsWith( CRYPTONLY_FCT_API_LIVE, \WPStub::$requests[0]['url'] );

		\WPStub::$filters['cryptonly_fluentcart_api_base_url'] = function () {
			return 'https://custom.example/merchant/';
		};
		$this->stub( 'GET /merchant/currencies/fiat', 200, array() );
		( new ApiClient( 'k', 'live' ) )->listFiatCurrencies();
		$this->assertSame( 'https://custom.example/merchant/currencies/fiat', \WPStub::$requests[1]['url'] );
	}

	public function test_api_errors_keep_status_and_message() {
		$this->stub( 'POST /invoice', 409, array( 'message' => 'Invoice with this orderId already exists' ) );
		$this->stub( 'POST /invoice/cancel', 204, '' );

		$client = new ApiClient( 'k', 'test' );
		$error  = $client->createInvoice( array() );

		$this->assertTrue( is_wp_error( $error ) );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertSame( 'Invoice with this orderId already exists', $error->get_error_message() );
		$this->assertTrue( $client->cancelInvoice( 'inv-1' ) );
		$this->assertSame( 0, ( new ApiClient( 'k', 'test' ) )->getInvoice( 'x' )->get_error_data()['status'], 'network error' );
		$this->assertSame( 'cryptonly_missing_api_key', ( new ApiClient( '', 'test' ) )->getInvoice( 'x' )->get_error_code() );
	}

	public function test_validate_settings_requires_keys_for_the_store_mode() {
		$result = Gateway::validateSettings( array( 'is_active' => 'yes', 'test_api_key' => '', 'test_webhook_secret' => '' ) );

		$this->assertSame( 'failed', $result['status'] );
		$this->assertStringContainsString( 'test mode', $result['message'] );
	}

	public function test_validate_settings_rejects_a_bad_key() {
		$this->stub( 'GET /currencies/fiat', 401, array( 'message' => 'Invalid API key' ) );

		$result = Gateway::validateSettings( array( 'test_api_key' => 'nope', 'test_webhook_secret' => 'whsec' ) );

		$this->assertSame( 'failed', $result['status'] );
		$this->assertStringContainsString( 'rejected the test API key', $result['message'] );
	}

	public function test_validate_settings_checks_each_entered_key_and_caches_currencies() {
		$this->stub( 'GET /currencies/fiat', 200, array( array( 'code' => 'usd' ), array( 'code' => 'EUR' ) ) );
		$this->stub( 'GET /currencies/fiat', 200, array( array( 'code' => 'USD' ) ) );

		$data   = array(
			'order_id_prefix'     => 'FC-',
			'live_api_key'        => 'enc:key_live',
			'live_webhook_secret' => '',
			'test_api_key'        => 'key_test',
			'test_webhook_secret' => 'whsec',
		);
		$result = Gateway::validateSettings( $data );

		$this->assertSame( $data, $result );
		$this->assertSame( array( 'key_live', 'key_test' ), array_column( \WPStub::$requests, 'key' ), 'stored values are decrypted' );
		$this->assertSame( array( 'USD', 'EUR' ), get_transient( 'cryptonly_fct_fiat_live' ) );
		$this->assertSame( array( 'USD' ), get_transient( 'cryptonly_fct_fiat_test' ) );
	}

	public function test_validate_settings_rejects_a_bad_prefix() {
		$this->assertSame( 'failed', Gateway::validateSettings( array( 'order_id_prefix' => 'FC1' ) )['status'] );
	}

	public function test_before_update_encrypts_secrets_once_and_normalises_choices() {
		$data = Gateway::beforeSettingsUpdate(
			array(
				'test_api_key'        => ' key_test ',
				'test_webhook_secret' => 'enc:whsec_test',
				'live_api_key'        => '',
				'underpayment'        => 'bogus',
				'order_id_prefix'     => '<b>FC-</b>',
			),
			array()
		);

		$this->assertSame( 'enc:key_test', $data['test_api_key'] );
		$this->assertSame( 'enc:whsec_test', $data['test_webhook_secret'] );
		$this->assertSame( '', $data['live_api_key'] );
		$this->assertSame( 'hold', $data['underpayment'] );
		$this->assertSame( 'FC-', $data['order_id_prefix'] );
	}

	public function test_settings_follow_the_store_mode() {
		$gateway = $this->gateway();
		$this->assertSame( 'key_test', $gateway->cryptonlySettings()->apiKey() );

		StoreSettings::$mode = 'live';
		$this->assertSame( 'key_live', $gateway->cryptonlySettings()->apiKey() );
		$this->assertSame( 'whsec_live', $gateway->cryptonlySettings()->webhookSecret() );
	}

	public function test_method_is_hidden_without_keys_for_the_mode_or_with_an_unsupported_currency() {
		$this->assertTrue( $this->gateway()->isCurrencySupported() );

		set_transient( 'cryptonly_fct_fiat_test', array( 'EUR' ) );
		$this->assertFalse( $this->gateway()->isCurrencySupported() );
		CurrencySettings::$currency = 'EUR';
		$this->assertTrue( $this->gateway()->isCurrencySupported() );

		$this->assertFalse( $this->gateway( array( 'test_webhook_secret' => '' ) )->isCurrencySupported() );
		$this->assertFalse( $this->gateway( array( 'is_active' => 'no' ) )->isEnabled() );
	}

	public function test_connection_reports_unsupported_store_currency() {
		CurrencySettings::$currency = 'JPY';
		$this->stub( 'GET /currencies/fiat', 200, array( array( 'code' => 'USD' ) ) );

		$result = $this->gateway()->testConnection( 'test' );

		$this->assertSame( 'cryptonly_currency_unsupported', $result->get_error_code() );
	}

	public function test_invalid_stored_prefix_falls_back() {
		$this->assertSame( 'FC-', $this->gateway( array( 'order_id_prefix' => '12' ) )->cryptonlySettings()->orderIdPrefix() );
		$this->assertSame( 'shop-', $this->gateway( array( 'order_id_prefix' => 'shop-' ) )->cryptonlySettings()->orderIdPrefix() );
	}
}
