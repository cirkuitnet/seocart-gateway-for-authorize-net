<?php
/**
 * Tests where the store's references travel
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\Contracts\Payment\GatewayRefund;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\PaymentRequest;
use SEOCart\GatewayForAuthorizeNet\ApiAnswer;
use SEOCart\GatewayForAuthorizeNet\References;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;

/**
 * The invoice number is the order's number, at most its last 10 characters, `-`, a letter and the
 * last 8 hexadecimal digits of the key's uuid, its random end: at most 20 characters, unique per key
 * even for two keys made in the same minute, whose version 7 uuids begin alike, the letter
 * keeping digits from running into a card number. A refund's copies the payment's order part. The
 * description names the uuid, and only a transaction whose description is the store's own for the
 * intent is the store's.
 *
 * Planted violations, each shown red and removed: the invoice number without its suffix fails
 * test_the_invoice_number_is_unique_per_key; ownTransaction() accepting a description that holds the
 * uuid anywhere (a refund's) fails test_a_transaction_is_the_stores_by_its_description.
 *
 * @since 0.2.0
 */
final class ReferencesTest extends TestCase {

	/**
	 * The intent of the tests.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const INTENT = '0199c0de-4d7b-7a3c-9e2b-3c4d5e6fa001';

	/**
	 * Tests the invoice number of two attempts of one order, and its length.
	 *
	 * @since 0.2.0
	 */
	public function test_the_invoice_number_is_unique_per_key(): void {
		$first  = References::paymentOrder( self::request( self::INTENT, '000001' ) );
		$second = References::paymentOrder( self::request( '0199c0de-4d7b-7f00-8a11-0b1c2d3e7a3b', '000001' ) );
		$long   = References::paymentOrder( self::request( self::INTENT, 'SC-2026-0000123456' ) );

		$this->assertSame( '000001-a5e6fa001', $first['invoiceNumber'] );
		$this->assertSame( '000001-a2d3e7a3b', $second['invoiceNumber'] );
		$this->assertSame( '0000123456-a5e6fa001', $long['invoiceNumber'] );
		$this->assertSame( 20, strlen( $long['invoiceNumber'] ) );
		$this->assertSame( '-a5e6fa001', References::paymentOrder( self::request( self::INTENT, '' ) )['invoiceNumber'] );
		$this->assertSame( 'Order 000001 ' . self::INTENT, $first['description'] );
	}

	/**
	 * Tests a refund's invoice number and description.
	 *
	 * @since 0.2.0
	 */
	public function test_a_refunds_invoice_number_copies_the_payments_order_part(): void {
		$refund = new GatewayRefund( self::INTENT, '120012345678', Money::of( 100, Currency::of( 'USD' ) ), '0199c0de-4d7b-7b00-9c00-0000f00db001', Mode::Test );

		$this->assertSame( '000001-rf00db001', References::refundOrder( $refund, '000001-a5e6fa001' )['invoiceNumber'] );
		$this->assertSame( '-rf00db001', References::refundOrder( $refund, 'made-by-a-person' )['invoiceNumber'] );
		$this->assertSame( '-rf00db001', References::refundOrder( $refund, null )['invoiceNumber'] );
		$this->assertSame( 'Refund 0199c0de-4d7b-7b00-9c00-0000f00db001 of ' . self::INTENT, References::refundOrder( $refund, null )['description'] );
	}

	/**
	 * Tests the store's transactions by their descriptions.
	 *
	 * @since 0.2.0
	 */
	public function test_a_transaction_is_the_stores_by_its_description(): void {
		$refund = new GatewayRefund( self::INTENT, '120012345678', Money::of( 100, Currency::of( 'USD' ) ), '9f00ab12-0000-7000-8000-00000000b001', Mode::Test );

		$this->assertTrue( References::ownTransaction( self::described( 'Order 000001 ' . self::INTENT ), self::INTENT ) );
		$this->assertFalse( References::ownTransaction( self::described( 'Order 000001 7a3be9f0-0000-7000-8000-00000000a002' ), self::INTENT ) );
		$this->assertFalse( References::ownTransaction( self::described( 'Refund 9f00ab12-0000-7000-8000-00000000b001 of ' . self::INTENT ), self::INTENT ) );
		$this->assertFalse( References::ownTransaction( self::described( 'Order 000001 ' . self::INTENT . ' extra' ), self::INTENT ) );
		$this->assertFalse( References::ownTransaction( array(), self::INTENT ) );

		$this->assertTrue( References::ownRefund( self::described( 'Refund 9f00ab12-0000-7000-8000-00000000b001 of ' . self::INTENT ) + array( 'refTransId' => '120012345678' ), $refund, '120012345678' ) );
		$this->assertFalse( References::ownRefund( self::described( 'Refund 9f00ab12-0000-7000-8000-00000000b001 of ' . self::INTENT ) + array( 'refTransId' => '120012345679' ), $refund, '120012345678' ) );
		$this->assertFalse( References::ownRefund( self::described( 'Refund 00000000-0000-7000-8000-00000000b001 of ' . self::INTENT ) + array( 'refTransId' => '120012345678' ), $refund, '120012345678' ) );
	}

	/**
	 * Tests that an answer is the request's by the echo of its key.
	 *
	 * @since 0.2.0
	 */
	public function test_an_answer_is_the_requests_by_its_echo(): void {
		$answer = ApiAnswer::read( 200, '{"transactionResponse":{"userFields":[{"name":"seocart_key","value":"' . self::INTENT . ':capture"}]}}' );

		$this->assertTrue( References::ownAnswer( $answer, self::INTENT . ':capture' ) );
		$this->assertFalse( References::ownAnswer( $answer, self::INTENT . ':void' ) );
		$this->assertFalse( References::ownAnswer( ApiAnswer::read( 200, '{"transactionResponse":{}}' ), self::INTENT ) );
	}

	/**
	 * Returns an authorization request.
	 *
	 * @since 0.2.0
	 *
	 * @param string $intent The intent.
	 * @param string $number The order's number.
	 * @return PaymentRequest The request.
	 */
	private static function request( string $intent, string $number ): PaymentRequest {
		return new PaymentRequest( $intent, Money::of( 2000, Currency::of( 'USD' ) ), null, Mode::Test, '0199c0de-0000-7000-8000-0000000000c1', $number );
	}

	/**
	 * Returns a transaction with a description.
	 *
	 * @since 0.2.0
	 *
	 * @param string $description The description.
	 * @return array<string, mixed> The transaction.
	 */
	private static function described( string $description ): array {
		return array( 'order' => array( 'description' => $description ) );
	}
}
