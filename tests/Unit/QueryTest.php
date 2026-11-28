<?php
/**
 * Tests the status query: by the transaction's id, or by the search of the unsettled list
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
use SEOCart\GatewayForAuthorizeNet\TransactionSearch;

/**
 * With the id SEOCart holds: one read, the transaction the intent's only when its description names
 * it, then the status table: an authorization or a capture, of the amount Authorize.Net holds; a
 * review, no answer yet; voided or expired, declined `expired`, never an approved void; declined,
 * the reason's word; anything else, no answer. Without it: the unsettled list, 3 pages of 1000 at
 * most, the entries under the intent's invoice suffix read (3 at most) and kept when the
 * description names the intent: one is answered as by its id, two are refused, none on a complete
 * listing is declined `not_found` and none on an incomplete one is no answer.
 *
 * Planted violations, each shown red and removed: `voided` answered as an approved void fails
 * test_the_status_table; a review state answered approved fails test_the_status_table; the search
 * taking the first of two fails test_two_found_are_refused; `not_found` after an incomplete listing
 * fails test_none_found_on_an_incomplete_listing_is_no_answer.
 *
 * @since 0.2.0
 */
final class QueryTest extends GatewayTestCase {

	/**
	 * Returns each status with the answer it gives: the operation, the outcome, the amount and the code; null for no answer yet; `unavailable` for none at all.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, array{string, string, int, string|null, string|null, string|null}|string|null}> The status and the answer.
	 */
	public function statuses(): array {
		$approved = static fn( string $operation, int $amount ): array => array( $operation, 'approved', $amount, Answers::TRANS_ID, Answers::TRANS_ID, null );
		$declined = static fn( string $code ): array => array( 'authorize', 'declined', 2000, Answers::TRANS_ID, Answers::TRANS_ID, $code );

		return array(
			'authorizedPendingCapture'   => array( 'authorizedPendingCapture', $approved( 'authorize', 2000 ) ),
			'capturedPendingSettlement'  => array( 'capturedPendingSettlement', $approved( 'capture', 1999 ) ),
			'settledSuccessfully'        => array( 'settledSuccessfully', $approved( 'capture', 1999 ) ),
			'FDSPendingReview'           => array( 'FDSPendingReview', null ),
			'FDSAuthorizedPendingReview' => array( 'FDSAuthorizedPendingReview', null ),
			'underReview'                => array( 'underReview', null ),
			'voided'                     => array( 'voided', $declined( 'expired' ) ),
			'expired'                    => array( 'expired', $declined( 'expired' ) ),
			'declined'                   => array( 'declined', $declined( 'avs_mismatch' ) ),
			'failedReview'               => array( 'failedReview', $declined( 'avs_mismatch' ) ),
			'approvedReview'             => array( 'approvedReview', 'unavailable' ),
			'communicationError'         => array( 'communicationError', 'unavailable' ),
			'couldNotVoid'               => array( 'couldNotVoid', 'unavailable' ),
			'refundPendingSettlement'    => array( 'refundPendingSettlement', 'unavailable' ),
			'a status of no list'        => array( 'heldSomewhere', 'unavailable' ),
		);
	}

	/**
	 * Tests the status table, by the id SEOCart holds.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider statuses
	 *
	 * @param string                                                                        $status   The status.
	 * @param array{string, string, int, string|null, string|null, string|null}|string|null $expected The answer.
	 */
	public function test_the_status_table( string $status, array|string|null $expected ): void {
		$this->context->anet->answer(
			FakeAuthorizeNet::DETAILS,
			Answers::details(
				$status,
				self::INTENT,
				array(
					'settleAmount'       => '19.99',
					'responseReasonCode' => '27',
				)
			)
		);

		if ( 'unavailable' === $expected ) {
			$this->unavailable( fn() => $this->gateway->query( self::queryOf( Answers::TRANS_ID ) ) );
		} elseif ( null === $expected ) {
			$this->assertNull( $this->gateway->query( self::queryOf( Answers::TRANS_ID ) ) );
		} else {
			$this->assertResult( $expected, $this->gateway->query( self::queryOf( Answers::TRANS_ID ) ) );
		}

		$this->assertSame( array( FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
		$this->assertSame( array( 'transId' => Answers::TRANS_ID ), array_diff_key( $this->context->anet->body(), array( 'merchantAuthentication' => true ) ) );
	}

	/**
	 * Tests a transaction whose description names another intent, or none.
	 *
	 * @since 0.2.0
	 */
	public function test_a_transaction_not_the_intents_is_no_answer(): void {
		foreach ( array( 'Order 1001 0199c0de-0000-7000-8000-00000000a002', 'Order 1001' ) as $description ) {
			$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'authorizedPendingCapture', self::INTENT, array( 'order' => array( 'description' => $description ) ) ) );

			$this->unavailable( fn() => $this->gateway->query( self::queryOf( Answers::TRANS_ID ) ) );
		}

		$this->assertSame( 'error', $this->context->log->levelOf( 'authorize_net.foreign_transaction' ) );
	}

	/**
	 * Tests an id Authorize.Net does not know, and one of another shape.
	 *
	 * @since 0.2.0
	 */
	public function test_an_id_authorize_net_denies_is_no_answer(): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::readRefused() );

		$this->unavailable( fn() => $this->gateway->query( self::queryOf( Answers::TRANS_ID ) ) );
		$this->unavailable( fn() => $this->gateway->query( self::queryOf( '4111111111111111' ) ) );

		$this->assertCount( 1, $this->context->anet->requests );
		$this->assertSame( 'E00040', $this->context->log->contextOf( 'authorize_net.read_refused' )['message_code'] ?? null );
	}

	/**
	 * Tests the search finding one transaction of the intent's among others.
	 *
	 * @since 0.2.0
	 */
	public function test_one_found_is_answered_as_by_its_id(): void {
		$this->context->anet->answer(
			FakeAuthorizeNet::UNSETTLED,
			Answers::unsettled(
				array(
					Answers::OTHER_ID => '1002-a1234abcd',
					Answers::TRANS_ID => '1001' . self::suffix(),
				)
			)
		);
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'authorizedPendingCapture', self::INTENT ) );

		$this->assertResult( array( 'authorize', 'approved', 2000, Answers::TRANS_ID, Answers::TRANS_ID, null ), $this->gateway->query( self::queryOf( null ) ) );
		$this->assertSame( array( FakeAuthorizeNet::UNSETTLED, FakeAuthorizeNet::DETAILS ), $this->context->anet->sent() );
		$this->assertSame( array( 'transId' => Answers::TRANS_ID ), array_diff_key( $this->context->anet->body(), array( 'merchantAuthentication' => true ) ) );
		$this->assertSame(
			array(
				'sorting' => array(
					'orderBy'         => 'submitTimeUTC',
					'orderDescending' => 'true',
				),
				'paging'  => array(
					'limit'  => '1000',
					'offset' => '1',
				),
			),
			array_diff_key( $this->context->anet->body( 0 ), array( 'merchantAuthentication' => true ) )
		);
	}

	/**
	 * Tests two transactions of the intent's on the list.
	 *
	 * @since 0.2.0
	 */
	public function test_two_found_are_refused(): void {
		$this->context->anet->answer(
			FakeAuthorizeNet::UNSETTLED,
			Answers::unsettled(
				array(
					Answers::TRANS_ID => '1001' . self::suffix(),
					Answers::OTHER_ID => '1001' . self::suffix(),
				)
			)
		);
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'authorizedPendingCapture', self::INTENT ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'voided', self::INTENT, array( 'transId' => Answers::OTHER_ID ) ) );

		$this->unavailable( fn() => $this->gateway->query( self::queryOf( null ) ) );

		$this->assertSame( 'error', $this->context->log->levelOf( 'authorize_net.ambiguous' ) );
	}

	/**
	 * Tests an entry under the intent's suffix whose description names another intent: not the intent's, so none is found.
	 *
	 * @since 0.2.0
	 */
	public function test_an_entry_of_another_intent_is_not_found(): void {
		$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::unsettled( array( Answers::TRANS_ID => '1001' . self::suffix() ) ) );
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'authorizedPendingCapture', '0199c0de-0000-7000-8000-00000000a002' ) );

		$this->assertResult( array( 'authorize', 'declined', 2000, null, null, 'not_found' ), $this->gateway->query( self::queryOf( null ) ) );
	}

	/**
	 * Tests a complete listing with nothing of the intent's: an empty list, as the sandbox answers it, and a short page.
	 *
	 * @since 0.2.0
	 */
	public function test_none_found_on_a_complete_listing_is_not_found(): void {
		foreach ( array( Answers::unsettled( array() ), Answers::unsettled( array( Answers::OTHER_ID => '1002-a1234abcd' ) ) ) as $page ) {
			$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, $page );

			$this->assertResult( array( 'authorize', 'declined', 2000, null, null, 'not_found' ), $this->gateway->query( self::queryOf( null ) ) );
		}

		$this->assertSame( array( FakeAuthorizeNet::UNSETTLED, FakeAuthorizeNet::UNSETTLED ), $this->context->anet->sent() );
	}

	/**
	 * Tests a listing cut at its three pages: nothing of the intent's found is no answer.
	 *
	 * @since 0.2.0
	 */
	public function test_none_found_on_an_incomplete_listing_is_no_answer(): void {
		for ( $page = 1; $page <= TransactionSearch::PAGES; $page++ ) {
			$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::unsettled( self::fullPage( $page ), 3001 ) );
		}

		$this->assertNull( $this->gateway->query( self::queryOf( null ) ) );
		$this->assertSame( array_fill( 0, TransactionSearch::PAGES, FakeAuthorizeNet::UNSETTLED ), $this->context->anet->sent() );
		$this->assertSame( '3', $this->context->anet->body()['paging']['offset'] );
	}

	/**
	 * Tests a listing of exactly three full pages, which Authorize.Net's count says is the whole.
	 *
	 * @since 0.2.0
	 */
	public function test_three_full_pages_that_reach_the_total_are_complete(): void {
		for ( $page = 1; $page <= TransactionSearch::PAGES; $page++ ) {
			$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::unsettled( self::fullPage( $page ), 3000 ) );
		}

		$this->assertResult( array( 'authorize', 'declined', 2000, null, null, 'not_found' ), $this->gateway->query( self::queryOf( null ) ) );
	}

	/**
	 * Tests more entries under the intent's suffix than the search reads.
	 *
	 * @since 0.2.0
	 */
	public function test_more_listed_than_the_search_reads_is_no_answer(): void {
		$entries = array();

		foreach ( array( '120000000001', '120000000002', '120000000003', '120000000004' ) as $transId ) {
			$entries[ $transId ] = '1001' . self::suffix();
		}

		$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::unsettled( $entries ) );

		$this->unavailable( fn() => $this->gateway->query( self::queryOf( null ) ) );

		$this->assertSame( array( FakeAuthorizeNet::UNSETTLED ), $this->context->anet->sent() );
	}

	/**
	 * Tests a list Authorize.Net refused.
	 *
	 * @since 0.2.0
	 */
	public function test_a_refused_list_is_no_answer(): void {
		$this->context->anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::readRefused() );

		$this->unavailable( fn() => $this->gateway->query( self::queryOf( null ) ) );
	}

	/**
	 * Returns the intent's invoice suffix.
	 *
	 * @since 0.2.0
	 *
	 * @return string The suffix.
	 */
	private static function suffix(): string {
		return References::suffix( References::AUTHORIZATION, self::INTENT );
	}

	/**
	 * Returns a full page of entries of other payments.
	 *
	 * @since 0.2.0
	 *
	 * @param int $page The page.
	 * @return array<int|string, string> The entries, invoice number by id.
	 */
	private static function fullPage( int $page ): array {
		$entries = array();

		for ( $index = 0; $index < TransactionSearch::PAGE_SIZE; $index++ ) {
			$entries[ (string) ( 130000000000 + $page * 10000 + $index ) ] = 'other-a0000beef';
		}

		return $entries;
	}
}
