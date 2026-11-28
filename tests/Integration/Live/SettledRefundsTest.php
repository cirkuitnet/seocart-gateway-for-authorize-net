<?php
/**
 * Tests refunds of settled payments against Authorize.Net's sandbox, on payments an earlier run left to settle
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Integration\Live;

use SEOCart\Contracts\Payment\CaptureRequest;
use SEOCart\Contracts\Payment\GatewayRefund;
use SEOCart\Contracts\Payment\GatewayResult;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\Outcome;
use SEOCart\GatewayForAuthorizeNet\Amounts;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetCodes;
use SEOCart\GatewayForAuthorizeNet\Fields;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;
use SEOCart\Tests\Conformance\Payment\Live\LiveRun;

require_once __DIR__ . '/LiveAuthorizeNetCase.php';

/**
 * Authorize.Net refunds a part of a payment only once its day's batch has settled it, which no run
 * waits for: each run leaves two captured payments to settle, under the order number PLANTED and on
 * no run list, and the next run refunds the newest of those the settled batches of the last 30 days
 * hold, through the gateway: a quarter, then another quarter, each a refund transaction of its own,
 * each found again by queryRefund(), and then more than is left, which Authorize.Net declines. A
 * run that finds none, as a first run does, refunds nothing and says so plainly in its report: the
 * verdict shows that fact beside the proof of refunds after settlement, which holds only when one
 * was found (tests/live.php). The refunds go on the run list, so the clean-up voids them before
 * they settle and the payment stays whole for the runs after.
 *
 * @since 0.2.0
 *
 * @group authorize-net-live
 */
final class SettledRefundsTest extends LiveAuthorizeNetCase {

	/**
	 * The order number of the payments a run leaves to settle: its invoice numbers begin with it.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const PLANTED = 'settle-me';

	/**
	 * How many settled batches, the newest first, are looked through.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const BATCHES = 10;

	/**
	 * Tests refunds in parts of a payment an earlier run left to settle.
	 *
	 * @since 0.2.0
	 */
	public function test_a_settled_payment_is_refunded_in_parts_each_found_again(): void {
		$payment = $this->newestPlanted();

		if ( null === $payment ) {
			LiveRun::report( self::declaration(), 'settled', 'none: no payment an earlier run left has settled yet, so this run made no refund after settlement and proved none' );

			return;
		}

		LiveRun::report( self::declaration(), 'settled', '1 found' );

		$transId = (string) Fields::text( $payment, 'transId' );
		$intent  = substr( (string) Fields::text( $payment, 'order', 'description' ), -36 );
		$settled = Amounts::money( Fields::text( $payment, 'settleAmount' ), Currency::of( 'USD' ) );
		$part    = Money::of( intdiv( $settled->minorUnits(), 4 ), $settled->currency() );
		$refunds = array();

		foreach ( array( 'first', 'second' ) as $which ) {
			$refund = new GatewayRefund( $intent, $transId, $part, self::uuid(), Mode::Test );
			$result = $this->refundLive( $refund );

			$this->assertSame( Outcome::Approved, $result->outcome, "The {$which} part's refund was not approved." );
			$this->assertNotSame( $transId, $result->providerObjectId, "The {$which} part's refund names the payment, not a refund of its own." );

			$refunds[] = array( $refund, (string) $result->providerObjectId );
		}

		$this->assertNotSame( $refunds[0][1], $refunds[1][1], 'The two refunds name one transaction.' );

		foreach ( $refunds as list( $refund, $refundId ) ) {
			$this->assertSame( $refundId, $this->queryRefundUntilFound( $refund )?->providerObjectId, 'queryRefund() did not find a refund made.' );
		}

		$tooMuch = $this->refundLive( new GatewayRefund( $intent, $transId, Money::of( $settled->minorUnits() - 2 * $part->minorUnits() + 1, $settled->currency() ), self::uuid(), Mode::Test ) );

		$this->assertSame( array( Outcome::Declined, 'refund_exceeds_capture' ), array( $tooMuch->outcome, $tooMuch->errorCode ) );

		LiveRun::report( self::declaration(), 'settled', '1 found: refunded in two parts, each found again, and more than was left declined' );
	}

	/**
	 * Tests that two captured payments are left to settle for the next run.
	 *
	 * @since 0.2.0
	 */
	public function test_two_captured_payments_are_left_to_settle(): void {
		for ( $planted = 1; $planted <= 2; $planted++ ) {
			$request = self::authorization( 2000, $this->freshToken(), self::PLANTED );
			$result  = $this->authorizeLive( $request, false );

			$this->assertSame( Outcome::Approved, $result->outcome );

			$captured = $this->gateway()->capture( new CaptureRequest( $request->intentUuid, $result->providerIntentId, $request->amount, Mode::Test ) );

			$this->assertSame( Outcome::Approved, $captured->outcome );
		}

		LiveRun::report( self::declaration(), 'planted', 2 );
	}

	/**
	 * Returns the newest payment a run planted that a batch of the last 30 days settled, as a read answers it.
	 *
	 * @since 0.2.0
	 *
	 * @return array<mixed>|null The transaction; null when there is none.
	 */
	private function newestPlanted(): ?array {
		$now     = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$answer  = $this->anet->settledBatches( $now->modify( '-30 days' ), $now );
		$batches = Fields::objects( $answer->body, 'batchList' );

		$this->assertTrue( $answer->isOk(), 'Authorize.Net did not list the settled batches.' );

		usort( $batches, static fn( array $one, array $other ): int => strcmp( (string) Fields::text( $other, 'settlementTimeUTC' ), (string) Fields::text( $one, 'settlementTimeUTC' ) ) );

		foreach ( array_slice( $batches, 0, self::BATCHES ) as $batch ) {
			foreach ( Fields::objects( $this->anet->batchTransactions( (string) Fields::text( $batch, 'batchId' ), 1 )->body, 'transactions' ) as $entry ) {
				$transId = AuthorizeNetCodes::transId( Fields::text( $entry, 'transId' ) );

				if ( null !== $transId && str_starts_with( (string) Fields::text( $entry, 'invoiceNumber' ), self::PLANTED . '-a' ) && AuthorizeNetCodes::SETTLED === Fields::text( $entry, 'transactionStatus' ) ) {
					return $this->anet->details( $transId )->transaction();
				}
			}
		}

		return null;
	}

	/**
	 * Asks the gateway what became of a refund until it is found, as a refund is listed among the unsettled transactions some seconds after it is made.
	 *
	 * @since 0.2.0
	 *
	 * @param GatewayRefund $refund The refund.
	 * @return GatewayResult|null The answer; null when none came in the time waited.
	 */
	private function queryRefundUntilFound( GatewayRefund $refund ): ?GatewayResult {
		$started = time();

		do {
			$answer = $this->gateway()->queryRefund( $refund );

			if ( null !== $answer ) {
				return $answer;
			}

			sleep( 5 );
		} while ( time() - $started < self::LISTING_WAIT );

		return null;
	}
}
