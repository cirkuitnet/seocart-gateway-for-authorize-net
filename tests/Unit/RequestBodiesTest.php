<?php
/**
 * Tests the body of each request, in its schema's order
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\Contracts\Payment\BillingContact;
use SEOCart\Contracts\Payment\CaptureRequest;
use SEOCart\Contracts\Payment\GatewayRefund;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\PaymentRequest;
use SEOCart\GatewayForAuthorizeNet\PaymentTokens;
use SEOCart\GatewayForAuthorizeNet\RequestBodies;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;

/**
 * Authorize.Net reads a JSON request as XML, so each request's fields are in its schema's order:
 * an authorization's type, amount, currency, Accept's opaque data, order, billing address,
 * settings (the duplicate window and no partial approval) and the key's user field; a capture's
 * type, amount, transaction and user field; a void's type, transaction and user field; a refund's
 * type, amount, masked card, transaction, order, window and user field. No request carries a
 * `refId` or any card field but the refund's masked number.
 *
 * Planted violations, each shown red and removed: `allowPartialAuth` sent `true` fails
 * test_an_authorization_in_the_schemas_order; the user field left out of a capture fails
 * test_a_capture_a_void_and_a_refund_in_the_schemas_order.
 *
 * @since 0.2.0
 */
final class RequestBodiesTest extends TestCase {

	/**
	 * The intent of the tests.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const INTENT = '0199c0de-0000-7000-8000-00000000a001';

	/**
	 * Tests an authorization's fields and their order.
	 *
	 * @since 0.2.0
	 */
	public function test_an_authorization_in_the_schemas_order(): void {
		$request = self::authorization( new BillingContact( 'US', 'Ada', 'Lovelace', 'Analytical Engines', '12 Main St', 'Suite 4', 'Bellevue', 'WA', '98004' ) );
		$fields  = RequestBodies::authorize( $request, self::token( null ) )['transactionRequest'];

		$this->assertSame( array( 'transactionType', 'amount', 'currencyCode', 'payment', 'order', 'billTo', 'transactionSettings', 'userFields' ), array_keys( $fields ) );
		$this->assertSame( 'authOnlyTransaction', $fields['transactionType'] );
		$this->assertSame( '20.00', $fields['amount'] );
		$this->assertSame( 'USD', $fields['currencyCode'] );
		$this->assertSame(
			array(
				'opaqueData' => array(
					'dataDescriptor' => 'COMMON.ACCEPT.INAPP.PAYMENT',
					'dataValue'      => self::value(),
				),
			),
			$fields['payment']
		);
		$this->assertSame( array( 'invoiceNumber', 'description' ), array_keys( $fields['order'] ) );
		$this->assertSame(
			array(
				'firstName' => 'Ada',
				'lastName'  => 'Lovelace',
				'company'   => 'Analytical Engines',
				'address'   => '12 Main St, Suite 4',
				'city'      => 'Bellevue',
				'state'     => 'WA',
				'zip'       => '98004',
				'country'   => 'US',
			),
			$fields['billTo']
		);
		$this->assertSame(
			array(
				'setting' => array(
					array(
						'settingName'  => 'duplicateWindow',
						'settingValue' => '28800',
					),
					array(
						'settingName'  => 'allowPartialAuth',
						'settingValue' => 'false',
					),
				),
			),
			$fields['transactionSettings']
		);
		$this->assertSame(
			array(
				'userField' => array(
					array(
						'name'  => 'seocart_key',
						'value' => self::INTENT,
					),
				),
			),
			$fields['userFields']
		);
	}

	/**
	 * Tests that the token's postcode replaces the contact's, and that no contact and no postcode sends no address.
	 *
	 * @since 0.2.0
	 */
	public function test_the_billing_address_and_the_sandboxs_postcode(): void {
		$withZip = RequestBodies::authorize( self::authorization( new BillingContact( 'US', 'Ada', postcode: '98004' ) ), self::token( '46282' ) )['transactionRequest'];
		$bare    = RequestBodies::authorize( self::authorization( null ), self::token( null ) )['transactionRequest'];
		$long    = RequestBodies::authorize( self::authorization( new BillingContact( 'US', str_repeat( 'é', 70 ), line1: str_repeat( 'a', 70 ) ) ), self::token( null ) )['transactionRequest'];

		$this->assertSame(
			array(
				'firstName' => 'Ada',
				'zip'       => '46282',
				'country'   => 'US',
			),
			$withZip['billTo']
		);
		$this->assertArrayNotHasKey( 'billTo', $bare );
		$this->assertSame( array( 'transactionType', 'amount', 'currencyCode', 'payment', 'order', 'transactionSettings', 'userFields' ), array_keys( $bare ) );
		$this->assertSame( 50, mb_strlen( $long['billTo']['firstName'] ) );
		$this->assertSame( 60, mb_strlen( $long['billTo']['address'] ) );
	}

	/**
	 * Tests the capture, the void and the refund.
	 *
	 * @since 0.2.0
	 */
	public function test_a_capture_a_void_and_a_refund_in_the_schemas_order(): void {
		$usd     = Currency::of( 'USD' );
		$capture = RequestBodies::capture( new CaptureRequest( self::INTENT, '120012345678', Money::of( 1999, $usd ), Mode::Test ), '120012345678' )['transactionRequest'];
		$void    = RequestBodies::void( '120012345678', self::INTENT . ':void' )['transactionRequest'];
		$refund  = RequestBodies::refund( new GatewayRefund( self::INTENT, '120012345678', Money::of( 500, $usd ), '0199c0de-0000-7000-8000-00000000b001', Mode::Test ), '120012345678', 'XXXX1111', '000001-a0199c0de' )['transactionRequest'];

		$this->assertSame(
			array(
				'transactionType' => 'priorAuthCaptureTransaction',
				'amount'          => '19.99',
				'refTransId'      => '120012345678',
				'userFields'      => array(
					'userField' => array(
						array(
							'name'  => 'seocart_key',
							'value' => self::INTENT . ':capture',
						),
					),
				),
			),
			$capture
		);
		$this->assertSame(
			array(
				'transactionType' => 'voidTransaction',
				'refTransId'      => '120012345678',
				'userFields'      => array(
					'userField' => array(
						array(
							'name'  => 'seocart_key',
							'value' => self::INTENT . ':void',
						),
					),
				),
			),
			$void
		);
		$this->assertSame( array( 'transactionType', 'amount', 'payment', 'refTransId', 'order', 'transactionSettings', 'userFields' ), array_keys( $refund ) );
		$this->assertSame(
			array(
				'creditCard' => array(
					'cardNumber'     => 'XXXX1111',
					'expirationDate' => 'XXXX',
				),
			),
			$refund['payment']
		);
		$this->assertSame( '000001-r0000b001', $refund['order']['invoiceNumber'] );
		$this->assertSame( 'Refund 0199c0de-0000-7000-8000-00000000b001 of ' . self::INTENT, $refund['order']['description'] );
		$this->assertSame(
			array(
				'setting' => array(
					array(
						'settingName'  => 'duplicateWindow',
						'settingValue' => '28800',
					),
				),
			),
			$refund['transactionSettings']
		);
	}

	/**
	 * Tests the two reads.
	 *
	 * @since 0.2.0
	 */
	public function test_the_reads_name_no_payment_but_the_one_read(): void {
		$this->assertSame( array( 'transId' => '120012345678' ), RequestBodies::details( '120012345678' ) );
		$this->assertSame(
			array(
				'sorting' => array(
					'orderBy'         => 'submitTimeUTC',
					'orderDescending' => 'true',
				),
				'paging'  => array(
					'limit'  => '1000',
					'offset' => '2',
				),
			),
			RequestBodies::unsettled( 2, 1000 )
		);
	}

	/**
	 * Returns an authorization of 20.00 dollars for order 000001, with a contact.
	 *
	 * @since 0.2.0
	 *
	 * @param BillingContact|null $billing The contact.
	 * @return PaymentRequest The request.
	 */
	private static function authorization( ?BillingContact $billing ): PaymentRequest {
		return new PaymentRequest( self::INTENT, Money::of( 2000, Currency::of( 'USD' ) ), 'accept:' . self::value(), Mode::Test, '0199c0de-0000-7000-8000-0000000000c1', '000001', null, $billing );
	}

	/**
	 * Returns a token read in test mode, with or without a postcode.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $zip The postcode.
	 * @return PaymentTokens The token.
	 */
	private static function token( ?string $zip ): PaymentTokens {
		$token = PaymentTokens::read( 'accept:' . self::value() . ( null === $zip ? '' : ';zip=' . $zip ), Mode::Test );

		self::assertNotNull( $token );

		return $token;
	}

	/**
	 * Returns a stand-in for Accept's opaque value.
	 *
	 * @since 0.2.0
	 *
	 * @return string The value.
	 */
	private static function value(): string {
		return 'eyJjb2RlIjoidW5pdF90ZXN0X3N0YW5kX2luIiwidG9rZW4iOiJzdGFuZC1pbiJ9';
	}
}
