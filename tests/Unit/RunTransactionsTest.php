<?php
/**
 * Tests which transactions a run made, and which of them its clean-up voids
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\GatewayForAuthorizeNet\ApiAnswer;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetCodes;
use SEOCart\GatewayForAuthorizeNet\References;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Answers;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\RunTransactions;

/**
 * A run made the authorizations and refunds Authorize.Net approved or held for it, each named with
 * the uuid of the key it echoed; a decline, a capture and a void made nothing new. The clean-up voids
 * the run's transactions still unsettled, and only those whose description Authorize.Net keeps names
 * the run's uuid: another's transaction listed by mistake under the run's id is never touched.
 *
 * Planted violation, shown red and removed: a transaction voided whatever its description fails
 * test_the_clean_up_voids_the_runs_unsettled_transactions_alone; a sweep that takes a payment left
 * to settle, or a payment the payments part made, fails
 * test_the_sweep_takes_what_the_job_may_have_made_and_never_the_other_parts_payments.
 *
 * @since 0.2.0
 */
final class RunTransactionsTest extends TestCase {

	/**
	 * An intent of the run.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const INTENT = '0199c0de-0000-7000-8000-00000000a001';

	/**
	 * A refund of the run.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const REFUND = '0199c0de-0000-7000-8000-00000000f001';

	/**
	 * Tests what recorded exchanges made.
	 *
	 * @since 0.2.0
	 */
	public function test_the_authorizations_and_refunds_approved_are_what_a_run_made(): void {
		$exchanges = array(
			self::exchange( 'authOnlyTransaction', Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT ) ),
			self::exchange( 'authOnlyTransaction', Answers::transaction( '2', '2', '120011111111', '0199c0de-0000-7000-8000-00000000a002' ) ),
			self::exchange( 'authOnlyTransaction', Answers::transaction( '4', '252', '120022222222', '0199c0de-0000-7000-8000-00000000a003' ) ),
			self::exchange( 'priorAuthCaptureTransaction', Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT . ':capture' ) ),
			self::exchange( 'voidTransaction', Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT . ':void' ) ),
			self::exchange( 'refundTransaction', Answers::transaction( '1', '1', Answers::OTHER_ID, self::REFUND ) ),
			self::exchange( 'authOnlyTransaction', Answers::transaction( '1', '1', '0', self::INTENT ) ),
			self::exchange( 'authOnlyTransaction', 'not json' ),
		);

		$this->assertSame(
			array(
				Answers::TRANS_ID => self::INTENT,
				'120022222222'    => '0199c0de-0000-7000-8000-00000000a003',
				Answers::OTHER_ID => self::REFUND,
			),
			RunTransactions::createdBy( $exchanges )
		);
	}

	/**
	 * Tests what the clean-up voids.
	 *
	 * @since 0.2.0
	 */
	public function test_the_clean_up_voids_the_runs_unsettled_transactions_alone(): void {
		$runList = array(
			'120000000001' => self::INTENT,
			'120000000002' => self::INTENT,
			'120000000003' => self::INTENT,
			'120000000004' => self::REFUND,
			'120000000005' => self::INTENT,
		);
		$read    = static fn( string $status, string $uuid ): array => ( new ApiAnswer( 200, (array) json_decode( Answers::details( $status, $uuid ), true ) ) )->transaction();

		$transactions = array(
			'120000000001' => $read( 'authorizedPendingCapture', self::INTENT ),
			'120000000002' => $read( 'capturedPendingSettlement', self::INTENT ),
			'120000000003' => $read( 'voided', self::INTENT ),
			'120000000004' => Answers::refundRead( 'refundPendingSettlement', self::REFUND, self::INTENT, Answers::TRANS_ID ),
			'120000000005' => $read( 'authorizedPendingCapture', '0199c0de-0000-7000-8000-00000000a009' ),
			'120000000006' => $read( 'authorizedPendingCapture', self::INTENT ),
		);

		$this->assertSame( array( '120000000001', '120000000002', '120000000004' ), RunTransactions::toVoid( $runList, $transactions ) );
	}

	/**
	 * Tests what a clean-up's sweep of the unsettled list reads: a transaction submitted since the job began and on no run list yet, never a payment the payments part makes, nor one the settled-refunds part leaves to settle or a refund of one.
	 *
	 * @since 0.2.0
	 */
	public function test_the_sweep_takes_what_the_job_may_have_made_and_never_the_other_parts_payments(): void {
		$since   = new \DateTimeImmutable( '2026-11-28T04:24:00Z' );
		$runList = array( '120000000002' => self::INTENT );
		$entry   = static fn( string $transId, string $submitted, string $invoice ): array => array(
			'transId'       => $transId,
			'submitTimeUTC' => $submitted,
			'invoiceNumber' => $invoice,
		);

		$this->assertSame( array( 'settle-me', 'live' ), array( RunTransactions::PLANTED, RunTransactions::LIVE ) );
		$this->assertSame( '120000000001', RunTransactions::swept( $entry( '120000000001', '2026-11-28T04:24:00.307Z', '1001-a0199c0de' ), $since, $runList ) );

		$left = array(
			'submitted before the job began'  => $entry( '120000000003', '2026-11-28T04:23:59Z', '1001-a0199c0de' ),
			'on the run list already'         => $entry( '120000000002', '2026-11-28T04:25:00Z', '1001-a0199c0de' ),
			'a payment left to settle'        => $entry( '120000000004', '2026-11-28T04:25:00Z', 'settle-me-a0199c0de' ),
			'a refund of one'                 => $entry( '120000000005', '2026-11-28T04:25:00Z', 'settle-me-r0199c0de' ),
			'a payment the payments job made' => $entry( '120000000007', '2026-11-28T04:25:00Z', 'live-a0199c0de' ),
			'no transaction'                  => $entry( '0', '2026-11-28T04:25:00Z', '1001-a0199c0de' ),
			'no time'                         => $entry( '120000000006', '', '1001-a0199c0de' ),
		);

		foreach ( $left as $case => $listed ) {
			$this->assertNull( RunTransactions::swept( $listed, $since, $runList ), $case );
		}
	}

	/**
	 * Tests the store uuid read from a transaction's description: an authorization's intent, a refund's own uuid, and none for a description the store does not write.
	 *
	 * @since 0.2.0
	 */
	public function test_the_store_uuid_is_read_from_a_description_the_store_writes(): void {
		$this->assertSame( self::INTENT, RunTransactions::storeUuid( Answers::transactionRead( 'authorizedPendingCapture', 'Order 1001 ' . self::INTENT, '1001-a0199c0de' ) ) );
		$this->assertSame( self::REFUND, RunTransactions::storeUuid( Answers::refundRead( 'refundPendingSettlement', self::REFUND, self::INTENT, Answers::TRANS_ID ) ) );
		$this->assertNull( RunTransactions::storeUuid( Answers::transactionRead( 'authorizedPendingCapture', 'Invoice 1001 ' . self::INTENT, '1001' ) ) );
		$this->assertNull( RunTransactions::storeUuid( Answers::transactionRead( 'authorizedPendingCapture', 'Order 1001', '1001' ) ) );
	}

	/**
	 * Tests that what the run's reading of an answer writes for itself is what the gateway's classes write: it is read outside WordPress, where they cannot be loaded.
	 *
	 * @since 0.2.0
	 */
	public function test_the_runs_reading_of_an_answer_is_the_gateways(): void {
		$this->assertSame( ApiAnswer::BYTE_ORDER_MARK, RunTransactions::BYTE_ORDER_MARK );
		$this->assertSame( References::KEY_FIELD, RunTransactions::KEY_FIELD );
		$this->assertSame( array( AuthorizeNetCodes::APPROVED, AuthorizeNetCodes::HELD_FOR_REVIEW ), RunTransactions::MADE );
		$this->assertSame( array(), array_diff( RunTransactions::UNSETTLED, AuthorizeNetCodes::TRANSACTION_STATUSES ) );

		foreach ( array( '0', '12345', '123456', '120012345678', '1200123456789', '012345678901', '4111111111111111', '12001234567a' ) as $value ) {
			$this->assertSame( null !== AuthorizeNetCodes::transId( $value ), 1 === preg_match( RunTransactions::TRANS_ID, $value ), $value );
		}
	}

	/**
	 * Returns an exchange as a tape keeps it.
	 *
	 * @since 0.2.0
	 *
	 * @param string $type   The request's transaction type.
	 * @param string $answer The answer's body.
	 * @return array<string, array<string, mixed>> The exchange.
	 */
	private static function exchange( string $type, string $answer ): array {
		return array(
			'request'  => array( 'body' => (string) json_encode( array( 'createTransactionRequest' => array( 'transactionRequest' => array( 'transactionType' => $type ) ) ) ) ),
			'response' => array(
				'status' => 200,
				'body'   => ApiAnswer::BYTE_ORDER_MARK . $answer,
			),
		);
	}
}
