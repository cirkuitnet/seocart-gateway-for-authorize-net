<?php
/**
 * Tests SEOCart's money as Authorize.Net writes it
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\GatewayForAuthorizeNet\Amounts;
use SEOCart\GatewayForAuthorizeNet\ApiAnswer;
use SEOCart\GatewayForAuthorizeNet\Fields;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;

/**
 * An amount goes out as the currency's decimal text and comes back from a JSON number by its text,
 * never through a float: 0.29 dollars is 29 cents, which a float makes 28.
 *
 * Planted violation, shown red and removed: ApiAnswer decoding an answer's numbers as floats, without
 * numbersAsText(), fails test_an_answered_number_is_read_by_its_text.
 *
 * @since 0.2.0
 */
final class AmountsTest extends TestCase {

	/**
	 * Tests the text a request sends.
	 *
	 * @since 0.2.0
	 */
	public function test_an_amount_is_sent_as_a_decimal_of_its_currency(): void {
		$usd = Currency::of( 'USD' );

		$this->assertSame( '20.00', Amounts::toDecimal( Money::of( 2000, $usd ) ) );
		$this->assertSame( '0.01', Amounts::toDecimal( Money::of( 1, $usd ) ) );
		$this->assertSame( '0.29', Amounts::toDecimal( Money::of( 29, $usd ) ) );
		$this->assertSame( '99999.99', Amounts::toDecimal( Money::of( 9999999, $usd ) ) );
		$this->assertSame( '0.00', Amounts::toDecimal( Money::of( 0, $usd ) ) );
	}

	/**
	 * Tests the text an answer is read from.
	 *
	 * @since 0.2.0
	 */
	public function test_an_answered_amount_is_read_by_its_digits(): void {
		$usd = Currency::of( 'USD' );

		foreach ( array(
			'20.00' => 2000,
			'20.0'  => 2000,
			'20'    => 2000,
			'0.29'  => 29,
			'19.99' => 1999,
			'0'     => 0,
		) as $text => $minor ) {
			$this->assertTrue( Money::of( $minor, $usd )->equals( Amounts::money( (string) $text, $usd ) ), (string) $text );
		}

		foreach ( array( '20.001', '-1.00', '1e3', '20,00', '', ' 20.00' ) as $text ) {
			$this->assertFalse( Amounts::matches( $text, Money::of( 2000, $usd ) ), $text );
		}
	}

	/**
	 * Tests that a JSON number of an answer reaches Amounts as the text it was written in.
	 *
	 * @since 0.2.0
	 */
	public function test_an_answered_number_is_read_by_its_text(): void {
		$answer = ApiAnswer::read( 200, ApiAnswer::BYTE_ORDER_MARK . '{"transaction":{"settleAmount":0.29,"authAmount":4.35,"other":[1,2.50]}}' );
		$usd    = Currency::of( 'USD' );

		$this->assertSame( '0.29', Fields::text( $answer->body, 'transaction', 'settleAmount' ) );
		$this->assertSame( 29, Amounts::money( Fields::text( $answer->body, 'transaction', 'settleAmount' ), $usd )->minorUnits() );
		$this->assertSame( 435, Amounts::money( Fields::text( $answer->body, 'transaction', 'authAmount' ), $usd )->minorUnits() );
		$this->assertSame( 28, (int) ( 0.29 * 100 ), 'A float bends 0.29 dollars to 28 cents, which is why no amount is read through one.' );
	}

	/**
	 * Tests that an amount is read only in a currency the gateway takes.
	 *
	 * @since 0.2.0
	 */
	public function test_an_amount_in_another_currency_is_not_read(): void {
		$this->expectException( \UnexpectedValueException::class );

		Amounts::money( '20.00', Currency::of( 'EUR' ) );
	}
}
