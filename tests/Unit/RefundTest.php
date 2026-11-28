<?php
/**
 * Tests the refund, read first and made as the payment's state allows, and the query of a refund whose answer was lost
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use SEOCart\GatewayForAuthorizeNet\References;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Answers;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\FakeAuthorizeNet;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\GatewayTestCase;

/**
 * A refund reads the payment first. Settled: a refund transaction naming the card by the masked
 * number exactly as read, `XXXX` for its expiry, the payment's transaction, the payment's order part
 * with the refund's suffix, the window and the refund's key; approved with an id of its own, that
 * refund; reasons 54 and 55 declined; anything else no answer. Captured and not settled: the whole
 * is a void under the refund's key, an approved refund naming the payment; a part is declined
 * `refund_not_settled` with nothing sent; a void refused is followed by one read, and a payment the
 * batch settled in between is refunded then, once (four requests, the most a refund sends). Voided,
 * the whole asked: approved, nothing sent. queryRefund() finds a refund by the voided payment or by
 * the refund's suffix, and never answers `not_found`.
 *
 * Planted violations, each shown red and removed: a part refunded by a void fails
 * test_a_part_of_an_unsettled_payment_is_declined_with_nothing_sent; `refund_not_settled` answered
 * unavailable fails the same; a full card number forwarded as the last four fails
 * test_a_settled_payment_with_no_masked_number_is_no_answer; the last four logged fails
 * test_a_settled_payment_is_refunded_by_a_refund_transaction; queryRefund() answering a refund never
 * made fails test_a_refund_found_nowhere_is_no_answer.
 *
 * @since 0.2.0
 */
final class RefundTest extends GatewayTestCase {

	/**
	 * Tests a refund of a settled payment.
	 *
	 * @since 0.2.0
	 */
	public function test_a_settled_payment_is_refunded_by_a_refund_transaction(): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::REFUND, Answers::transaction( '1', '1', Answers::OTHER_ID, self::REFUND ) );

		$this->assertResult( array( 'refund', 'approved', 500, Answers::OTHER_ID, Answers::TRANS_ID, null ), $this->gateway->refund( self::refundOf( 500 ) ) );
		$this->assertSame( array( FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::REFUND ), $this->context->anet->sent() );
		$this->assertSame(
			array(
				'transactionType'     => 'refundTransaction',
				'amount'              => '5.00',
				'payment'             => array(
					'creditCard' => array(
						'cardNumber'     => Answers::MASKED_CARD,
						'expirationDate' => 'XXXX',
					),
				),
				'refTransId'          => Answers::TRANS_ID,
				'order'               => array(
					'invoiceNumber' => '1001' . References::suffix( References::REFUND, self::REFUND ),
					'description'   => 'Refund ' . self::REFUND . ' of ' . self::INTENT,
				),
				'transactionSettings' => array(
					'setting' => array(
						array(
							'settingName'  => 'duplicateWindow',
							'settingValue' => '28800',
						),
					),
				),
				'userFields'          => array(
					'userField' => array(
						array(
							'name'  => 'seocart_key',
							'value' => self::REFUND,
						),
					),
				),
			),
			$this->context->anet->body()['transactionRequest']
		);
	}

	/**
	 * Returns answers to a settled payment's refund other than its approval, and the decline each is, or null for no answer.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, string|null}> The answer and the decline's code.
	 */
	public function refundRefusals(): array {
		return array(
			'not refundable (54)'      => array( Answers::transaction( '3', '54', '0', self::REFUND ), 'refund_not_allowed' ),
			'more than captured (55)'  => array( Answers::transaction( '3', '55', '0', self::REFUND ), 'refund_exceeds_capture' ),
			'a duplicate (11)'         => array( Answers::transaction( '3', '11', '0', self::REFUND ), null ),
			'a shopper\'s decline (2)' => array( Answers::transaction( '2', '2', Answers::OTHER_ID, self::REFUND ), null ),
			'approved with no id'      => array( Answers::transaction( '1', '1', '0', self::REFUND ), null ),
			'approved, the payment'    => array( Answers::transaction( '1', '1', Answers::TRANS_ID, self::REFUND ), null ),
			'approved, another key'    => array( Answers::transaction( '1', '1', Answers::OTHER_ID, self::INTENT ), null ),
			'54, another key'          => array( Answers::transaction( '3', '54', '0', self::INTENT ), null ),
		);
	}

	/**
	 * Tests a settled payment's refund answered otherwise than by its approval.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider refundRefusals
	 *
	 * @param string      $answer The refund's answer.
	 * @param string|null $code   The decline's code; null for no answer.
	 */
	public function test_a_settled_refund_refused_is_declined_only_for_good( string $answer, ?string $code ): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::REFUND, $answer );

		if ( null === $code ) {
			$this->unavailable( fn() => $this->gateway->refund( self::refundOf() ) );
		} else {
			$this->assertResult( array( 'refund', 'declined', 2000, null, null, $code ), $this->gateway->refund( self::refundOf() ) );
		}

		$this->assertSame( array( FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::REFUND ), $this->context->anet->sent() );
	}

	/**
	 * Tests a settled payment whose card number is not masked as Authorize.Net masks it, or missing: nothing is sent.
	 *
	 * @since 0.2.0
	 */
	public function test_a_settled_payment_with_no_masked_number_is_no_answer(): void {
		foreach ( array( '4111111111111111', 'XXXX11', '' ) as $number ) {
			$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT, array( 'payment' => array( 'creditCard' => array( 'cardNumber' => $number ) ) ) ) );

			$this->unavailable( fn() => $this->gateway->refund( self::refundOf() ) );
		}

		$this->assertSame( array( FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
	}

	/**
	 * Tests a whole refund of a payment captured and not settled: a void under the refund's key.
	 *
	 * @since 0.2.0
	 */
	public function test_the_whole_of_an_unsettled_payment_is_refunded_by_a_void(): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'capturedPendingSettlement', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::VOID, Answers::transaction( '1', '1', Answers::TRANS_ID, self::REFUND ) );

		$this->assertResult( array( 'refund', 'approved', 2000, Answers::TRANS_ID, Answers::TRANS_ID, null ), $this->gateway->refund( self::refundOf() ) );
		$this->assertSame( array( FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::VOID ), $this->context->anet->sent() );
		$this->assertSame( self::REFUND, $this->context->anet->body()['transactionRequest']['userFields']['userField'][0]['value'] );
	}

	/**
	 * Tests a part of a payment captured and not settled.
	 *
	 * @since 0.2.0
	 */
	public function test_a_part_of_an_unsettled_payment_is_declined_with_nothing_sent(): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'capturedPendingSettlement', self::INTENT ) );

		$this->assertResult( array( 'refund', 'declined', 1000, null, null, 'refund_not_settled' ), $this->gateway->refund( self::refundOf( 1000 ) ) );
		$this->assertSame( array( FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
	}

	/**
	 * Tests the batch settling between the read and the void: the void is refused, the payment read once more, and refunded once.
	 *
	 * This is the most requests a refund sends: four.
	 *
	 * @since 0.2.0
	 */
	public function test_a_payment_settled_before_its_void_is_refunded_once(): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'capturedPendingSettlement', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::VOID, Answers::transaction( '3', '8', '0', self::REFUND ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::REFUND, Answers::transaction( '1', '1', Answers::OTHER_ID, self::REFUND ) );

		$this->assertResult( array( 'refund', 'approved', 2000, Answers::OTHER_ID, Answers::TRANS_ID, null ), $this->gateway->refund( self::refundOf() ) );
		$this->assertSame( array( FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::VOID, FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::REFUND ), $this->context->anet->sent() );
	}

	/**
	 * Tests a void refused while the payment, read again, is still unsettled, or voided after all.
	 *
	 * @since 0.2.0
	 */
	public function test_a_refused_void_is_never_sent_again(): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'capturedPendingSettlement', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::VOID, Answers::transaction( '3', '8', '0', self::REFUND ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'capturedPendingSettlement', self::INTENT ) );

		$this->unavailable( fn() => $this->gateway->refund( self::refundOf() ) );

		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'capturedPendingSettlement', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::VOID, Answers::transaction( '1', '310', '0', self::REFUND ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'voided', self::INTENT ) );

		$this->assertResult( array( 'refund', 'approved', 2000, Answers::TRANS_ID, Answers::TRANS_ID, null ), $this->gateway->refund( self::refundOf() ) );
		$this->assertSame( array( FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::VOID, FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::VOID, FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
	}

	/**
	 * Returns other states of the payment, with whether a whole refund of it is approved with nothing sent.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, string, bool}> The status, its authorized amount, and whether the refund is approved.
	 */
	public function otherStates(): array {
		return array(
			'voided, the whole'        => array( 'voided', '20.00', true ),
			'voided, of another whole' => array( 'voided', '25.00', false ),
			'authorized'               => array( 'authorizedPendingCapture', '20.00', false ),
			'declined'                 => array( 'declined', '20.00', false ),
			'under review'             => array( 'FDSPendingReview', '20.00', false ),
		);
	}

	/**
	 * Tests a refund of a payment in another state: nothing is sent.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider otherStates
	 *
	 * @param string $status     The payment's status.
	 * @param string $authorized Its authorized amount.
	 * @param bool   $approved   Whether the refund is approved.
	 */
	public function test_a_payment_in_another_state_sends_nothing( string $status, string $authorized, bool $approved ): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( $status, self::INTENT, array( 'authAmount' => $authorized ) ) );

		if ( $approved ) {
			$this->assertResult( array( 'refund', 'approved', 2000, Answers::TRANS_ID, Answers::TRANS_ID, null ), $this->gateway->refund( self::refundOf() ) );
		} else {
			$this->unavailable( fn() => $this->gateway->refund( self::refundOf() ) );
		}

		$this->assertSame( array( FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
	}

	/**
	 * Tests a refund of a payment whose transaction is another intent's, or that has none.
	 *
	 * @since 0.2.0
	 */
	public function test_a_refund_of_no_payment_of_the_intents_sends_nothing(): void {
		$this->unavailable( fn() => $this->gateway->refund( self::refundOf( 2000, null ) ) );

		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', '0199c0de-0000-7000-8000-00000000a002' ) );

		$this->unavailable( fn() => $this->gateway->refund( self::refundOf() ) );

		$this->assertSame( array( FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
	}

	/**
	 * Tests the query of a refund made by voiding the payment: the payment is voided, and was of the refund's amount.
	 *
	 * @since 0.2.0
	 */
	public function test_a_refund_made_by_a_void_is_found_by_the_voided_payment(): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'voided', self::INTENT ) );

		$this->assertResult( array( 'refund', 'approved', 2000, Answers::TRANS_ID, Answers::TRANS_ID, null ), $this->gateway->queryRefund( self::refundOf() ) );
		$this->assertSame( array( FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
	}

	/**
	 * Returns the refund's own transaction as the search finds it, with what queryRefund() answers.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, array{string, string, int, string|null, string|null, string|null}|null}> The refund's status, and the result; null for no answer.
	 */
	public function refundsFound(): array {
		return array(
			'pending settlement' => array( 'refundPendingSettlement', array( 'refund', 'approved', 500, Answers::OTHER_ID, Answers::TRANS_ID, null ) ),
			'settled'            => array( 'refundSettledSuccessfully', array( 'refund', 'approved', 500, Answers::OTHER_ID, Answers::TRANS_ID, null ) ),
			'voided'             => array( 'voided', array( 'refund', 'declined', 500, Answers::OTHER_ID, Answers::TRANS_ID, 'refund_voided' ) ),
			'in another state'   => array( 'communicationError', null ),
		);
	}

	/**
	 * Tests the query of a refund found on the unsettled list by its suffix.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider refundsFound
	 *
	 * @param string                                                                 $status   The refund's status.
	 * @param array{string, string, int, string|null, string|null, string|null}|null $expected The result; null for no answer.
	 */
	public function test_a_refund_is_found_by_its_suffix( string $status, ?array $expected ): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::unsettled( array( Answers::OTHER_ID => '1001' . References::suffix( References::REFUND, self::REFUND ) ) ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::read( array( 'settleAmount' => '5.00' ) + Answers::refundRead( $status, self::REFUND, self::INTENT, Answers::TRANS_ID ) ) );

		if ( null === $expected ) {
			$this->unavailable( fn() => $this->gateway->queryRefund( self::refundOf( 500 ) ) );
		} else {
			$this->assertResult( $expected, $this->gateway->queryRefund( self::refundOf( 500 ) ) );
		}

		$this->assertSame( array( FakeAuthorizeNet::DETAILS, FakeAuthorizeNet::UNSETTLED, FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
	}

	/**
	 * Tests the query of a refund found nowhere, or found under its suffix as another payment's or another refund's: no answer, never `not_found`.
	 *
	 * @since 0.2.0
	 */
	public function test_a_refund_found_nowhere_is_no_answer(): void {
		$suffix = '1001' . References::suffix( References::REFUND, self::REFUND );

		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'capturedPendingSettlement', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::unsettled( array() ) );

		$this->assertNull( $this->gateway->queryRefund( self::refundOf() ) );

		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::unsettled( array( Answers::OTHER_ID => $suffix ) ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::read( Answers::refundRead( 'refundPendingSettlement', self::REFUND, self::INTENT, '120099999999' ) ) );

		$this->assertNull( $this->gateway->queryRefund( self::refundOf() ) );

		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::unsettled( array( Answers::OTHER_ID => $suffix ) ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::read( Answers::refundRead( 'refundPendingSettlement', '0199c0de-0000-7000-8000-00000000f002', self::INTENT, Answers::TRANS_ID ) ) );

		$this->assertNull( $this->gateway->queryRefund( self::refundOf() ) );
	}

	/**
	 * Tests the query of a refund of an intent SEOCart holds no transaction for: no answer, nothing sent.
	 *
	 * @since 0.2.0
	 */
	public function test_a_refund_of_no_transaction_is_no_answer_with_nothing_sent(): void {
		$this->assertNull( $this->gateway->queryRefund( self::refundOf( 2000, null ) ) );
		$this->assertSame( array(), $this->context->anet->requests );
	}

	/**
	 * Tests the query finding two of the refund's transactions.
	 *
	 * @since 0.2.0
	 */
	public function test_two_refunds_found_are_refused(): void {
		$suffix = '1001' . References::suffix( References::REFUND, self::REFUND );

		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$this->context->anet->answer(
			FakeAuthorizeNet::UNSETTLED,
			Answers::unsettled(
				array(
					Answers::OTHER_ID => $suffix,
					'120055555555'    => $suffix,
				)
			)
		);
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::read( Answers::refundRead( 'refundPendingSettlement', self::REFUND, self::INTENT, Answers::TRANS_ID ) ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::read( array( 'transId' => '120055555555' ) + Answers::refundRead( 'refundPendingSettlement', self::REFUND, self::INTENT, Answers::TRANS_ID ) ) );

		$this->unavailable( fn() => $this->gateway->queryRefund( self::refundOf() ) );

		$this->assertSame( 'error', $this->context->log->levelOf( 'authorize_net.ambiguous' ) );
	}
}
