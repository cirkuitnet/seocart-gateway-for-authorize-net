<?php
/**
 * Tests the words and shapes the gateway repeats
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetCodes;

/**
 * A transaction's id is 6 to 12 digits, never `0` and never 13 or more; a masked card number is
 * `XXXX` and four digits, or the four digits; the declines are a closed list of the reasons
 * Authorize.Net documents as the card's, the bank's or the merchant's filters' refusal, and every
 * other reason, the merchant's configuration and "try again" above all, is no decline.
 *
 * Planted violations, each shown red and removed: a reason outside the list (11, the duplicate)
 * added to DECLINES fails test_only_the_listed_reasons_decline; lastFour() accepting any digits
 * fails test_a_full_card_number_is_no_last_four.
 *
 * @since 0.2.0
 */
final class AuthorizeNetCodesTest extends TestCase {

	/**
	 * Tests the shape of a transaction's id.
	 *
	 * @since 0.2.0
	 */
	public function test_a_transaction_id_is_six_to_twelve_digits(): void {
		$this->assertSame( '60123456789', AuthorizeNetCodes::transId( '60123456789' ) );
		$this->assertSame( '120012345678', AuthorizeNetCodes::transId( '120012345678' ) );
		$this->assertSame( '123456', AuthorizeNetCodes::transId( '123456' ) );

		foreach ( array( null, '', '0', '12345', '0123456789', '1234567890123', '4111111111111111', '6012345678a', ' 60123456789', '60123456789 ' ) as $value ) {
			$this->assertNull( AuthorizeNetCodes::transId( $value ), (string) $value );
		}
	}

	/**
	 * Tests the masked card number a refund sends back.
	 *
	 * @since 0.2.0
	 */
	public function test_a_masked_number_is_xxxx_and_four_digits(): void {
		$this->assertSame( 'XXXX1111', AuthorizeNetCodes::lastFour( 'XXXX1111' ) );
		$this->assertSame( '1111', AuthorizeNetCodes::lastFour( '1111' ) );
	}

	/**
	 * Tests that a full card number, or anything but the mask, is refused.
	 *
	 * @since 0.2.0
	 */
	public function test_a_full_card_number_is_no_last_four(): void {
		foreach ( array( null, '', '4111111111111111', 'XXXX111', 'XXXX11111', 'xxxx1111', 'XXX1111', '411111XXXXXX1111', 'XXXX-1111' ) as $value ) {
			$this->assertNull( AuthorizeNetCodes::lastFour( $value ), (string) $value );
		}
	}

	/**
	 * Tests the closed list of declines and its words.
	 *
	 * @since 0.2.0
	 */
	public function test_only_the_listed_reasons_decline(): void {
		$expected = array(
			'2'   => 'declined',
			'3'   => 'declined',
			'4'   => 'declined',
			'27'  => 'avs_mismatch',
			'44'  => 'card_code_mismatch',
			'65'  => 'card_code_mismatch',
			'78'  => 'card_code_mismatch',
			'45'  => 'card_check_failed',
			'41'  => 'declined',
			'250' => 'declined',
			'251' => 'declined',
			'254' => 'declined',
			'6'   => 'invalid_card',
			'7'   => 'invalid_card',
			'8'   => 'invalid_card',
			'315' => 'invalid_card',
			'316' => 'invalid_card',
			'317' => 'invalid_card',
			'17'  => 'card_type_not_accepted',
			'28'  => 'card_type_not_accepted',
		);

		$this->assertSame( $expected, AuthorizeNetCodes::DECLINES );

		// The duplicate, the merchant's configuration, every "try again", a review and an unknown reason: none is a decline.
		foreach ( array( '11', '318', '13', '30', '31', '33', '36', '39', '43', '103', '123', '19', '20', '25', '57', '63', '120', '121', '122', '261', '252', '253', '295', '310', '311', '16', '999', null ) as $reason ) {
			$this->assertNull( AuthorizeNetCodes::declineWord( $reason ), (string) $reason );
		}
	}

	/**
	 * Tests the shapes of codes and the documented words.
	 *
	 * @since 0.2.0
	 */
	public function test_codes_are_repeated_only_in_their_shape(): void {
		$this->assertSame( 'E00027', AuthorizeNetCodes::messageCode( 'E00027' ) );
		$this->assertSame( 'I00001', AuthorizeNetCodes::messageCode( 'I00001' ) );
		$this->assertNull( AuthorizeNetCodes::messageCode( 'E0027' ) );
		$this->assertNull( AuthorizeNetCodes::messageCode( 'The transaction was unsuccessful.' ) );
		$this->assertSame( '254', AuthorizeNetCodes::reasonCode( '254' ) );
		$this->assertNull( AuthorizeNetCodes::reasonCode( '4111111111111111' ) );
		$this->assertSame( '4', AuthorizeNetCodes::responseCode( '4' ) );
		$this->assertNull( AuthorizeNetCodes::responseCode( '5' ) );
		$this->assertSame( 'voided', AuthorizeNetCodes::status( 'voided' ) );
		$this->assertNull( AuthorizeNetCodes::status( 'Voided' ) );
		$this->assertSame( 'net.authorize.payment.void.created', AuthorizeNetCodes::eventType( 'net.authorize.payment.void.created' ) );
		$this->assertNull( AuthorizeNetCodes::eventType( 'net.authorize.payment.made.up' ) );
	}

	/**
	 * Tests the words a test declares public.
	 *
	 * @since 0.2.0
	 */
	public function test_the_words_hold_every_list_once(): void {
		$words = AuthorizeNetCodes::words();

		$this->assertSame( array_values( array_unique( $words ) ), $words );

		foreach ( array_merge( AuthorizeNetCodes::TRANSACTION_STATUSES, AuthorizeNetCodes::EVENT_TYPES, AuthorizeNetCodes::REQUEST_NAMES, array( AuthorizeNetCodes::ACCEPT_DESCRIPTOR ) ) as $word ) {
			$this->assertContains( $word, $words );
		}
	}
}
