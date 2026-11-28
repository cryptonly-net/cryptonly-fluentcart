<?php
// phpcs:ignoreFile

namespace Cryptonly\FluentCart\Tests;

use Cryptonly\FluentCart\Security;
use PHPUnit\Framework\TestCase;

class SecurityTest extends TestCase {

	const SECRET = 'whsec_test';

	protected function setUp(): void {
		\WPStub::reset();
	}

	private function body( array $overrides = array() ) {
		return json_encode(
			array_merge(
				array(
					'event'     => 'invoice.statusChanged',
					'data'      => array( 'id' => 'inv-1', 'status' => 'paid' ),
					'timestamp' => '2026-11-28T10:00:00.000Z',
				),
				$overrides
			)
		);
	}

	public function test_valid_signature_passes() {
		$body   = $this->body();
		$result = Security::verifyWebhook( $body, hash_hmac( 'sha256', $body, self::SECRET ), self::SECRET );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'inv-1', $result['envelope']['data']['id'] );
	}

	public function test_signature_is_case_insensitive_hex() {
		$body = $this->body();

		$this->assertTrue( Security::verifyWebhook( $body, strtoupper( hash_hmac( 'sha256', $body, self::SECRET ) ), self::SECRET )['ok'] );
	}

	public function test_rejections() {
		$body = $this->body();
		$sig  = hash_hmac( 'sha256', $body, self::SECRET );

		$this->assertSame( 'bad_signature', Security::verifyWebhook( $body . ' ', $sig, self::SECRET )['reason'], 'body changed after signing' );
		$this->assertSame( 'bad_signature', Security::verifyWebhook( $body, $sig, 'other' )['reason'] );
		$this->assertSame( 'missing_signature', Security::verifyWebhook( $body, '', self::SECRET )['reason'] );
		$this->assertSame( 'missing_secret', Security::verifyWebhook( $body, $sig, '' )['reason'] );
		$this->assertSame( 'empty_body', Security::verifyWebhook( '', $sig, self::SECRET )['reason'] );

		$other = $this->body( array( 'event' => 'deposit.created' ) );
		$this->assertSame( 'unsupported_event', Security::verifyWebhook( $other, hash_hmac( 'sha256', $other, self::SECRET ), self::SECRET )['reason'] );

		$no_id = $this->body( array( 'data' => array( 'status' => 'paid' ) ) );
		$this->assertSame( 'missing_invoice', Security::verifyWebhook( $no_id, hash_hmac( 'sha256', $no_id, self::SECRET ), self::SECRET )['reason'] );

		$this->assertSame( 'invalid_json', Security::verifyWebhook( 'nope', hash_hmac( 'sha256', 'nope', self::SECRET ), self::SECRET )['reason'] );
	}

	public function test_public_https_url() {
		foreach ( array( 'https://shop.example/', 'https://shop.example.co.uk:8443/?a=b' ) as $url ) {
			$this->assertTrue( Security::isPublicHttpsUrl( $url ), $url );
		}
		foreach ( array( 'http://shop.example/', 'https://localhost/', 'https://127.0.0.1/', 'https://[::1]/', 'https://intranet/', 'https://shop.123/', '' ) as $url ) {
			$this->assertFalse( Security::isPublicHttpsUrl( $url ), $url );
		}
	}

	public function test_payment_page_must_be_https_on_cryptonly() {
		$this->assertTrue( Security::isAllowedPaymentPageUrl( 'https://payments.cryptonly.net/invoice/abc' ) );
		$this->assertTrue( Security::isAllowedPaymentPageUrl( 'https://cryptonly.net/invoice/abc' ) );
		$this->assertFalse( Security::isAllowedPaymentPageUrl( 'http://payments.cryptonly.net/invoice/abc' ) );
		$this->assertFalse( Security::isAllowedPaymentPageUrl( 'https://evilcryptonly.net/invoice/abc' ) );
		$this->assertFalse( Security::isAllowedPaymentPageUrl( 'https://cryptonly.net.evil.example/invoice/abc' ) );
	}

	public function test_payment_page_filter() {
		\WPStub::$filters['cryptonly_fluentcart_payment_page_allowed'] = function ( $allowed, $url ) {
			return $allowed || 0 === strpos( $url, 'https://pay.partner.example/' );
		};

		$this->assertTrue( Security::isAllowedPaymentPageUrl( 'https://pay.partner.example/invoice/abc' ) );
	}
}
