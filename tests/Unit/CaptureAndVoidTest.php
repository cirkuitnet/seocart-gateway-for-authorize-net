<?php
/**
 * Tests the capture and the void: one request, and after any answer but their approval, one read
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use SEOCart\Contracts\TransportFailure;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Answers;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\FakeAuthorizeNet;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\GatewayTestCase;

/**
 * A capture always names its amount and the payment's transaction, and a void the transaction,
 * each with its key in the user field and no read first. An approval that names the payment's own
 * transaction and echoes the key is the operation done, of the request's amount. Any other answer,
 * such as the approval with the id `0` and the reason 311 or 310 the sandbox gives a capture or a
 * void asked again, or the error it gives a capture of a voided authorization, is followed by one
 * read, and the transaction's state decides: a capture of the amount asked, or a void, answers as
 * done; a voided or expired authorization declines the capture; a void of a payment settled at
 * Authorize.Net is no answer logged as an error under `authorize_net.captured_elsewhere`; anything
 * else is no answer. A request that gets no answer is not followed by anything: nothing is sent
 * again.
 *
 * Planted violations, each shown red and removed: a capture's error answered done without the read
 * fails test_a_capture_answered_otherwise_is_decided_by_one_read; a void refused on a settled
 * payment logged as unreadable fails test_a_void_answered_otherwise_is_decided_by_one_read.
 *
 * @since 0.2.0
 */
final class CaptureAndVoidTest extends GatewayTestCase {

	/**
	 * Tests a capture Authorize.Net approves, of part of the authorization.
	 *
	 * @since 0.2.0
	 */
	public function test_an_approved_capture_is_the_capture_of_the_amount_asked(): void {
		$this->context->anet->answer( FakeAuthorizeNet::CAPTURE, Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT . ':capture' ) );

		$this->assertResult( array( 'capture', 'approved', 1999, Answers::TRANS_ID, Answers::TRANS_ID, null ), $this->gateway->capture( self::captureOf( 1999 ) ) );
		$this->assertSame( array( FakeAuthorizeNet::CAPTURE ), $this->context->anet->sent() );
		$this->assertSame(
			array(
				'transactionType' => 'priorAuthCaptureTransaction',
				'amount'          => '19.99',
				'refTransId'      => Answers::TRANS_ID,
				'userFields'      => array(
					'userField' => array(
						array(
							'name'  => 'seocart_key',
							'value' => self::INTENT . ':capture',
						),
					),
				),
			),
			$this->context->anet->body()['transactionRequest']
		);
	}

	/**
	 * Returns answers to a capture other than its approval, the state read after, and what the capture answers.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, string, array<string, string>, array{string, string, int, string|null, string|null, string|null}|null}> The answer, the status read, its fields, and the result; null for no answer.
	 */
	public function captureAnswers(): array {
		$again   = Answers::transaction( '1', '311', '0', self::INTENT . ':capture' );
		$refused = Answers::transaction( '3', '16', '0', self::INTENT . ':capture' );
		$done    = array( 'capture', 'approved', 1999, Answers::TRANS_ID, Answers::TRANS_ID, null );

		return array(
			'asked again, captured'                   => array( $again, 'capturedPendingSettlement', array( 'settleAmount' => '19.99' ), $done ),
			'asked again, settled'                    => array( $again, 'settledSuccessfully', array( 'settleAmount' => '19.99' ), $done ),
			'asked again, captured another amount'    => array( $again, 'capturedPendingSettlement', array( 'settleAmount' => '20.00' ), null ),
			'refused, the authorization voided'       => array( $refused, 'voided', array(), array( 'capture', 'declined', 1999, null, null, 'authorization_voided' ) ),
			'refused, the authorization expired'      => array( $refused, 'expired', array(), array( 'capture', 'declined', 1999, null, null, 'authorization_expired' ) ),
			'refused, still authorized'               => array( $refused, 'authorizedPendingCapture', array(), null ),
			'approved another transaction'            => array( Answers::transaction( '1', '1', Answers::OTHER_ID, self::INTENT . ':capture' ), 'authorizedPendingCapture', array(), null ),
			'approved, echoing another key, captured' => array( Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT ), 'capturedPendingSettlement', array( 'settleAmount' => '19.99' ), $done ),
			'held for review'                         => array( Answers::transaction( '4', '252', Answers::TRANS_ID, self::INTENT . ':capture' ), 'FDSAuthorizedPendingReview', array(), null ),
		);
	}

	/**
	 * Tests a capture answered otherwise than by its approval.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider captureAnswers
	 *
	 * @param string                                                                 $answer   The capture's answer.
	 * @param string                                                                 $status   The payment's status read after.
	 * @param array<string, string>                                                  $fields   Its other fields.
	 * @param array{string, string, int, string|null, string|null, string|null}|null $expected The result; null for no answer.
	 */
	public function test_a_capture_answered_otherwise_is_decided_by_one_read( string $answer, string $status, array $fields, ?array $expected ): void {
		$this->context->anet->answer( FakeAuthorizeNet::CAPTURE, $answer );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( $status, self::INTENT, $fields ) );

		if ( null === $expected ) {
			$this->unavailable( fn() => $this->gateway->capture( self::captureOf( 1999 ) ) );
		} else {
			$this->assertResult( $expected, $this->gateway->capture( self::captureOf( 1999 ) ) );
		}

		$this->assertSame( array( FakeAuthorizeNet::CAPTURE, FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
	}

	/**
	 * Tests a capture whose read finds a transaction not the intent's.
	 *
	 * @since 0.2.0
	 */
	public function test_a_capture_whose_transaction_is_another_intents_is_no_answer(): void {
		$this->context->anet->answer( FakeAuthorizeNet::CAPTURE, Answers::transaction( '1', '311', '0', self::INTENT . ':capture' ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'capturedPendingSettlement', '0199c0de-0000-7000-8000-00000000a002' ) );

		$this->unavailable( fn() => $this->gateway->capture( self::captureOf() ) );

		$this->assertContains( 'authorize_net.foreign_transaction', $this->context->log->codes() );
	}

	/**
	 * Tests a capture or a void with no transaction, and one that gets no answer.
	 *
	 * @since 0.2.0
	 */
	public function test_no_transaction_and_no_answer_send_nothing_more(): void {
		$this->unavailable( fn() => $this->gateway->capture( self::captureOf( 2000, null ) ) );
		$this->unavailable( fn() => $this->gateway->void( self::voidOf( null ) ) );
		$this->assertSame( array(), $this->context->anet->requests );

		$this->context->anet->fail( FakeAuthorizeNet::CAPTURE, TransportFailure::TIMEOUT );
		$this->context->anet->fail( FakeAuthorizeNet::VOID, TransportFailure::TIMEOUT );

		$this->unavailable( fn() => $this->gateway->capture( self::captureOf() ) );
		$this->unavailable( fn() => $this->gateway->void( self::voidOf() ) );

		$this->assertSame( array( FakeAuthorizeNet::CAPTURE, FakeAuthorizeNet::VOID ), $this->context->anet->sent() );
	}

	/**
	 * Tests a void Authorize.Net approves: the request's amount, released.
	 *
	 * @since 0.2.0
	 */
	public function test_an_approved_void_reports_the_amount_it_released(): void {
		$this->context->anet->answer( FakeAuthorizeNet::VOID, Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT . ':void' ) );

		$this->assertResult( array( 'void', 'approved', 2000, Answers::TRANS_ID, Answers::TRANS_ID, null ), $this->gateway->void( self::voidOf() ) );
		$this->assertSame(
			array(
				'transactionType' => 'voidTransaction',
				'refTransId'      => Answers::TRANS_ID,
				'userFields'      => array(
					'userField' => array(
						array(
							'name'  => 'seocart_key',
							'value' => self::INTENT . ':void',
						),
					),
				),
			),
			$this->context->anet->body()['transactionRequest']
		);
	}

	/**
	 * Returns states a void's read finds, with how the void's lack of an answer is logged; none for a void done.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, array{string, string}|null}> The status, and the log line's code and level; null when the void is done.
	 */
	public function voidStates(): array {
		return array(
			'voided'                    => array( 'voided', null ),
			'expired'                   => array( 'expired', null ),
			'settledSuccessfully'       => array( 'settledSuccessfully', array( 'authorize_net.captured_elsewhere', 'error' ) ),
			'capturedPendingSettlement' => array( 'capturedPendingSettlement', array( 'authorize_net.unreadable', 'warning' ) ),
			'authorizedPendingCapture'  => array( 'authorizedPendingCapture', array( 'authorize_net.unreadable', 'warning' ) ),
		);
	}

	/**
	 * Tests a void asked again, answered as the sandbox answers it: approved with the id `0` and the reason 310; then one read.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider voidStates
	 *
	 * @param string                     $status The payment's status read after.
	 * @param array{string, string}|null $logged The code and level the void's lack of an answer is logged under; null when the void is done.
	 */
	public function test_a_void_answered_otherwise_is_decided_by_one_read( string $status, ?array $logged ): void {
		$this->context->anet->answer( FakeAuthorizeNet::VOID, Answers::transaction( '1', '310', '0', self::INTENT . ':void' ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( $status, self::INTENT ) );

		if ( null === $logged ) {
			$this->assertResult( array( 'void', 'approved', 2000, Answers::TRANS_ID, Answers::TRANS_ID, null ), $this->gateway->void( self::voidOf() ) );
		} else {
			$this->unavailable( fn() => $this->gateway->void( self::voidOf() ) );
			$this->assertSame( $logged[1], $this->context->log->levelOf( $logged[0] ), $status );
		}

		$this->assertSame( array( FakeAuthorizeNet::VOID, FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
	}
}
