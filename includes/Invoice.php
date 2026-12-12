<?php
/**
 * Cryptonly invoice rules that do not depend on FluentCart.
 *
 * @package Cryptonly\FluentCart
 */

namespace Cryptonly\FluentCart;

defined( 'ABSPATH' ) || exit;

/**
 * Invoice statuses, amounts, order references and the create payload.
 */
class Invoice {

	const EVENT_STATUS_CHANGED = 'invoice.statusChanged';

	const UNDERPAYMENT_HOLD   = 'hold';
	const UNDERPAYMENT_RECORD = 'record';

	const MAX_ATTEMPTS = 20;

	/**
	 * Statuses that settle the order in full.
	 *
	 * @return string[]
	 */
	public static function settledStatuses() {
		return array( 'paid', 'overpaid' );
	}

	/**
	 * Statuses that close the invoice without money (the customer may retry).
	 *
	 * @return string[]
	 */
	public static function failedStatuses() {
		return array( 'expired', 'failed', 'cancelled' );
	}

	/**
	 * Statuses after which the invoice can no longer be paid.
	 *
	 * @return string[]
	 */
	public static function terminalStatuses() {
		return array_merge( self::settledStatuses(), array( 'partially_paid' ), self::failedStatuses() );
	}

	/**
	 * Whether the customer can still pay this invoice.
	 *
	 * @param string $status Invoice status.
	 * @return bool
	 */
	public static function isOpen( $status ) {
		return ! in_array( (string) $status, self::terminalStatuses(), true ) && 'suspended' !== $status;
	}

	/**
	 * Merchant order reference sent to Cryptonly: FC-12, then FC-12-2, FC-12-3 for later attempts.
	 *
	 * @param string     $prefix   Order ID prefix.
	 * @param int|string $order_id FluentCart order ID.
	 * @param int        $attempt  1-based attempt number.
	 * @return string
	 */
	public static function orderReference( $prefix, $order_id, $attempt = 1 ) {
		$reference = $prefix . $order_id;

		return $attempt > 1 ? $reference . '-' . (int) $attempt : $reference;
	}

	/**
	 * Valid order ID prefix: letters, digits, dash, underscore; up to 32 characters; not ending in a digit.
	 *
	 * @param string $prefix Prefix.
	 * @return bool
	 */
	public static function isValidPrefix( $prefix ) {
		return '' === $prefix || ( 1 === preg_match( '/^[A-Za-z0-9_-]{1,32}$/', $prefix ) && ! ctype_digit( substr( $prefix, -1 ) ) );
	}

	/**
	 * FluentCart stores every amount in hundredths of the currency unit.
	 *
	 * @param int $cents Amount in hundredths.
	 * @return float
	 */
	public static function fromCents( $cents ) {
		return round( ( (int) $cents ) / 100, 2 );
	}

	/**
	 * Convert a decimal amount to FluentCart hundredths, rounding down so a payment is never overstated.
	 *
	 * @param float $amount Decimal amount.
	 * @return int
	 */
	public static function toCentsFloor( $amount ) {
		return (int) floor( round( (float) $amount * 100, 6 ) );
	}

	/**
	 * Fiat value of what the customer actually sent, at the rate locked on the invoice.
	 *
	 * Settlement amounts are crypto units, so they cannot be compared with the order total directly.
	 * cryptoAmountExpected includes the network fee the payer covers; that fee is withheld whatever
	 * was sent, so it comes off both sides: (received - fee) / (expected - fee) * amount. The fee is
	 * read from the settlement breakdown: amountPaid - netAmount - commissionAmount.
	 *
	 * @param array $invoice Invoice data.
	 * @return float|null Null when the invoice carries no usable amounts.
	 */
	public static function fiatAmountReceived( array $invoice ) {
		$settlement = isset( $invoice['settlement'] ) && is_array( $invoice['settlement'] ) ? $invoice['settlement'] : array();
		$numbers    = array(
			'expected'   => $invoice['cryptoAmountExpected'] ?? null,
			'received'   => $invoice['cryptoAmountReceived'] ?? null,
			'amount'     => $invoice['amount'] ?? null,
			'paid'       => $settlement['amountPaid'] ?? null,
			'net'        => $settlement['netAmount'] ?? null,
			'commission' => $settlement['commissionAmount'] ?? null,
		);

		foreach ( $numbers as $key => $value ) {
			if ( ! is_numeric( $value ) ) {
				return null;
			}
			$numbers[ $key ] = (float) $value;
		}

		$fee = max( 0.0, round( $numbers['paid'] - $numbers['net'] - $numbers['commission'], 12 ) );

		if ( $numbers['amount'] <= 0 || $numbers['expected'] - $fee <= 0 || $numbers['received'] <= $fee ) {
			return null;
		}

		$value = ( $numbers['received'] - $fee ) / ( $numbers['expected'] - $fee ) * $numbers['amount'];

		return min( $numbers['amount'], self::toCentsFloor( $value ) / 100.0 );
	}

	/**
	 * Whether a settled invoice covers the expected charge in the expected currency.
	 *
	 * @param array  $invoice  Invoice data.
	 * @param string $currency Expected ISO currency.
	 * @param int    $cents    Expected amount in hundredths.
	 * @return bool
	 */
	public static function covers( array $invoice, $currency, $cents ) {
		if ( strtoupper( (string) ( $invoice['fiatCurrencyCode'] ?? '' ) ) !== strtoupper( (string) $currency ) ) {
			return false;
		}

		return isset( $invoice['amount'] ) && (float) $invoice['amount'] + 0.0001 >= self::fromCents( $cents );
	}

	/**
	 * Build the POST /invoice body.
	 *
	 * @param array $args {
	 *     @type string $currency     ISO currency.
	 *     @type int    $total        Charge in hundredths.
	 *     @type string $reference    Merchant order reference.
	 *     @type string $number       Number shown to the customer.
	 *     @type string $description  Payment page description.
	 *     @type array  $items        Line items: name, quantity, unit cost in hundredths.
	 *     @type string $return_url   Return / success URL.
	 *     @type string $failed_url   URL for a failed or cancelled payment.
	 *     @type string $webhook_url  Webhook URL.
	 *     @type int    $order_id     FluentCart order ID.
	 *     @type string $transaction  FluentCart transaction UUID.
	 *     @type string $customer_id  Customer ID.
	 * }
	 * @return array
	 */
	public static function createPayload( array $args ) {
		$payload = array(
			'fiatCurrencyCode' => strtoupper( (string) $args['currency'] ),
			'amount'           => self::fromCents( $args['total'] ),
			'orderId'          => (string) $args['reference'],
			'number'           => substr( (string) $args['number'], 0, 256 ),
			'returnUrl'        => (string) $args['return_url'],
			'successUrl'       => (string) $args['return_url'],
			'failedUrl'        => (string) $args['failed_url'],
			'webhookUrl'       => (string) $args['webhook_url'],
			'customPayload'    => wp_json_encode(
				array(
					'fluentcart_order_id'    => (int) $args['order_id'],
					'fluentcart_transaction' => (string) $args['transaction'],
				)
			),
		);

		if ( ! empty( $args['description'] ) ) {
			$payload['description'] = self::truncate( (string) $args['description'], 512 );
		}

		if ( ! empty( $args['customer_id'] ) ) {
			$payload['customerId'] = substr( (string) $args['customer_id'], 0, 52 );
		}

		// Items are display-only (a positive amount stays the invoice total), so they are
		// sent only when they add up to the charge; discounts, shipping or tax would not.
		$items = array();
		$sum   = 0;
		foreach ( (array) ( $args['items'] ?? array() ) as $item ) {
			$quantity = (int) ( $item['quantity'] ?? 0 );
			if ( $quantity <= 0 || '' === trim( (string) ( $item['name'] ?? '' ) ) ) {
				continue;
			}
			$sum    += $quantity * (int) ( $item['cost'] ?? 0 );
			$items[] = array(
				'name'     => self::truncate( (string) $item['name'], 255 ),
				'quantity' => $quantity,
				'cost'     => self::fromCents( $item['cost'] ?? 0 ),
			);
		}
		if ( $items && (int) $args['total'] === $sum ) {
			$payload['items'] = $items;
		}

		return $payload;
	}

	/**
	 * Decode the customPayload this plugin attached to the invoice.
	 *
	 * @param array $invoice Invoice data.
	 * @return array{order_id: int, transaction: string}
	 */
	public static function customPayload( array $invoice ) {
		$raw     = $invoice['customPayload'] ?? '';
		$decoded = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		return array(
			'order_id'    => (int) ( $decoded['fluentcart_order_id'] ?? 0 ),
			'transaction' => (string) ( $decoded['fluentcart_transaction'] ?? '' ),
		);
	}

	/**
	 * Multibyte-safe truncation.
	 *
	 * @param string $value  Value.
	 * @param int    $length Max characters.
	 * @return string
	 */
	private static function truncate( $value, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}
}
