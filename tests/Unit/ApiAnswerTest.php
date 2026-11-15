<?php
/**
 * Tests how an Authorize.Net answer is read
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\GatewayForAuthorizeNet\ApiAnswer;

/**
 * An answer begins with a byte-order mark and must then be one JSON object; its outcome is read
 * from its body, never its HTTP status; every number is kept as its text, and a number inside a
 * string is never touched.
 *
 * Planted violation, shown red and removed: the byte-order mark left on the body fails
 * test_the_byte_order_mark_is_taken_off.
 *
 * @since 0.2.0
 */
final class ApiAnswerTest extends TestCase {

	/**
	 * Tests that the mark is taken off.
	 *
	 * @since 0.2.0
	 */
	public function test_the_byte_order_mark_is_taken_off(): void {
		$answer = ApiAnswer::read( 200, ApiAnswer::BYTE_ORDER_MARK . '{"messages":{"resultCode":"Ok","message":[{"code":"I00001","text":"Successful."}]}}' );

		$this->assertTrue( $answer->isOk() );
		$this->assertSame( 'I00001', $answer->messageCode() );
	}

	/**
	 * Tests that only one JSON object is an answer.
	 *
	 * @since 0.2.0
	 */
	public function test_anything_but_one_json_object_is_refused(): void {
		foreach ( array( '', ApiAnswer::BYTE_ORDER_MARK, '[1,2]', '"text"', '<html>Bad gateway</html>', '{"truncated":', '12', 'null' ) as $body ) {
			try {
				ApiAnswer::read( 200, $body );
				$this->fail( 'An answer was read from ' . $body );
			} catch ( \UnexpectedValueException $refused ) {
				$this->assertNotSame( '', $refused->getMessage() );
			}
		}
	}

	/**
	 * Tests that the outcome is the body's whatever the status.
	 *
	 * @since 0.2.0
	 */
	public function test_the_outcome_is_the_bodys_not_the_status(): void {
		$answer = ApiAnswer::read( 500, '{"messages":{"resultCode":"Ok"}}' );

		$this->assertTrue( $answer->isOk() );
		$this->assertSame( 500, $answer->status );
		$this->assertFalse( ApiAnswer::read( 200, '{"messages":{"resultCode":"Error"}}' )->isOk() );
		$this->assertFalse( ApiAnswer::read( 200, '{"messages":{"resultCode":"OK"}}' )->isOk() );
	}

	/**
	 * Tests that numbers are kept as their text, and strings are left alone.
	 *
	 * @since 0.2.0
	 */
	public function test_numbers_are_text_and_strings_untouched(): void {
		$json = '{"a":20.10,"b":-3,"c":"x 1.5 \"7\" y","d":[0,1e3],"e":true,"f":null,"g":{"h":120012345678}}';

		$this->assertSame( '{"a":"20.10","b":"-3","c":"x 1.5 \"7\" y","d":["0","1e3"],"e":true,"f":null,"g":{"h":"120012345678"}}', ApiAnswer::numbersAsText( $json ) );
	}

	/**
	 * Tests a transaction's codes and its id, `0` included.
	 *
	 * @since 0.2.0
	 */
	public function test_a_transactions_codes_and_id(): void {
		$approved = ApiAnswer::read( 200, '{"transactionResponse":{"responseCode":"1","transId":"120012345678","messages":[{"code":"1","description":"This transaction has been approved."}]},"messages":{"resultCode":"Ok"}}' );
		$declined = ApiAnswer::read( 200, '{"transactionResponse":{"responseCode":"2","transId":"120012345679","errors":[{"errorCode":"27","errorText":"The transaction has been declined because of an AVS mismatch."}]},"messages":{"resultCode":"Error"}}' );
		$testMode = ApiAnswer::read( 200, '{"transactionResponse":{"responseCode":1,"transId":0},"messages":{"resultCode":"Ok"}}' );

		$this->assertSame( array( '1', '1', '120012345678' ), array( $approved->responseCode(), $approved->reasonCode(), $approved->transId() ) );
		$this->assertSame( array( '2', '27', '120012345679' ), array( $declined->responseCode(), $declined->reasonCode(), $declined->transId() ) );
		$this->assertSame( array( '1', '0', null ), array( $testMode->responseCode(), $testMode->rawTransId(), $testMode->transId() ) );
	}

	/**
	 * Tests the echo of a user field, in either shape Authorize.Net writes it.
	 *
	 * @since 0.2.0
	 */
	public function test_a_user_field_is_read_once_or_not_at_all(): void {
		$listed  = ApiAnswer::read( 200, '{"transactionResponse":{"userFields":[{"name":"seocart_key","value":"k1"}]}}' );
		$wrapped = ApiAnswer::read( 200, '{"transactionResponse":{"userFields":{"userField":[{"name":"seocart_key","value":"k1"}]}}}' );
		$twice   = ApiAnswer::read( 200, '{"transactionResponse":{"userFields":[{"name":"seocart_key","value":"k1"},{"name":"seocart_key","value":"k2"}]}}' );

		$this->assertSame( 'k1', $listed->userField( 'seocart_key' ) );
		$this->assertSame( 'k1', $wrapped->userField( 'seocart_key' ) );
		$this->assertNull( $twice->userField( 'seocart_key' ) );
		$this->assertNull( $listed->userField( 'other' ) );
	}
}
