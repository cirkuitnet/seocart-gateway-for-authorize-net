<?php
/**
 * Tests the grammar of a payment token
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\GatewayForAuthorizeNet\PaymentTokens;

/**
 * A token is `accept:` and Accept's opaque value, base64 text of 32 to 1000 characters, with
 * `;zip=` and five digits after it in test mode only. No token, a value of digits alone, one that
 * holds a card number, a postcode in live mode, a data descriptor of the browser's own, and anything
 * else is no token.
 *
 * Planted violations, each shown red and removed: the postcode read in live mode fails
 * test_a_postcode_is_read_in_test_mode_only; the value read without the card-number check fails
 * test_digits_and_card_numbers_are_no_value.
 *
 * @since 0.2.0
 */
final class PaymentTokensTest extends TestCase {

	/**
	 * A stand-in for Accept's opaque value.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const VALUE = 'eyJjb2RlIjoidW5pdF90ZXN0X3N0YW5kX2luIiwidG9rZW4iOiJzdGFuZC1pbiJ9';

	/**
	 * Tests a token and its value.
	 *
	 * @since 0.2.0
	 */
	public function test_a_token_reads_as_its_value(): void {
		$token = PaymentTokens::read( 'accept:' . self::VALUE, Mode::Test );

		$this->assertNotNull( $token );
		$this->assertSame( array( self::VALUE, null ), array( $token->dataValue, $token->zip ) );
		$this->assertSame( self::VALUE, PaymentTokens::read( 'accept:' . self::VALUE, Mode::Live )?->dataValue );
		$this->assertNotNull( PaymentTokens::read( 'accept:' . str_repeat( 'Ab+/', 250 ), Mode::Test ) );
		$this->assertNotNull( PaymentTokens::read( 'accept:' . str_repeat( 'A', 30 ) . '==', Mode::Test ) );
	}

	/**
	 * Tests the postcode.
	 *
	 * @since 0.2.0
	 */
	public function test_a_postcode_is_read_in_test_mode_only(): void {
		$this->assertSame( '46282', PaymentTokens::read( 'accept:' . self::VALUE . ';zip=46282', Mode::Test )?->zip );
		$this->assertNull( PaymentTokens::read( 'accept:' . self::VALUE . ';zip=46282', Mode::Live ) );
		$this->assertNull( PaymentTokens::read( 'accept:' . self::VALUE . ';zip=4628', Mode::Test ) );
		$this->assertNull( PaymentTokens::read( 'accept:' . self::VALUE . ';zip=46282-1234', Mode::Test ) );
	}

	/**
	 * Tests that digits alone, or a card number among them, are no value.
	 *
	 * @since 0.2.0
	 */
	public function test_digits_and_card_numbers_are_no_value(): void {
		$this->assertNull( PaymentTokens::read( 'accept:' . str_repeat( '1234567890', 4 ), Mode::Test ) );
		$this->assertNull( PaymentTokens::read( 'accept:abcdefghijklmnop4111111111111111qrstuv', Mode::Test ) );
		$this->assertNull( PaymentTokens::read( 'accept:4111111111111111', Mode::Test ) );
	}

	/**
	 * Tests everything else.
	 *
	 * @since 0.2.0
	 */
	public function test_anything_else_is_no_token(): void {
		foreach (
			array(
				null,
				'',
				'accept:',
				'accept:short',
				'accept:' . str_repeat( 'A', 1001 ),
				'ACCEPT:' . self::VALUE,
				self::VALUE,
				'accept:' . self::VALUE . ';descriptor=COMMON.APPLE.INAPP.PAYMENT',
				'apple:' . self::VALUE,
				'google:' . self::VALUE,
				'profile:12345678',
				'accept:' . self::VALUE . ' ',
				'accept:' . self::VALUE . ';zip=46282;zip=46282',
				'accept:' . str_replace( 'J', '-', self::VALUE ),
				'COMMON.ACCEPT.INAPP.PAYMENT:' . self::VALUE,
			) as $token
		) {
			$this->assertNull( PaymentTokens::read( $token, Mode::Test ), (string) $token );
		}
	}
}
