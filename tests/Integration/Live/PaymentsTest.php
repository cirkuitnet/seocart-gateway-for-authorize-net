<?php
/**
 * Tests the gateway's payments against Authorize.Net's sandbox: the account, a decline, a duplicate, the search, the amount, the currency
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Integration\Live;

use SEOCart\Contracts\Payment\GatewayUnavailable;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\Operation;
use SEOCart\Contracts\Payment\Outcome;
use SEOCart\Contracts\Payment\PaymentQuery;
use SEOCart\Contracts\Payment\PaymentRequest;
use SEOCart\GatewayForAuthorizeNet\Fields;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\PaymentTokens;
use SEOCart\GatewayForAuthorizeNet\RequestBodies;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\RunTransactions;
use SEOCart\Tests\Conformance\Payment\Live\LiveRun;

require_once __DIR__ . '/LiveAuthorizeNetCase.php';

/**
 * Against Authorize.Net's sandbox, through the gateway: the account is not in Test Mode, processes US
 * dollars and its public client key is the one configured; a card is declined by its billing
 * postcode; the same authorization sent twice is refused as a duplicate, found by the search, and a
 * new authorization of the same card and amount is approved, so the invoice number is part of
 * Authorize.Net's duplicate comparison; a payment never sent is `not_found` once the listing is
 * complete; the authorized amount reads back; a currency the account does not process is refused by
 * Authorize.Net, and by the gateway before any request. Every transaction made is on the run list,
 * for the clean-up to void.
 *
 * @since 0.2.0
 *
 * @group authorize-net-live
 */
final class PaymentsTest extends LiveAuthorizeNetCase {

	/**
	 * Tests the account.
	 *
	 * @since 0.2.0
	 */
	public function test_the_account_takes_dollars_outside_test_mode_with_the_configured_client_key(): void {
		$answer = $this->anet->merchantDetails();

		$this->assertTrue( $answer->isOk(), 'Authorize.Net did not answer the account\'s details.' );
		$this->assertFalse( $answer->body['isTestMode'] ?? null, 'The sandbox account is in Test Mode, where every payment is approved and nothing is held.' );
		$this->assertContains( 'USD', (array) ( $answer->body['currencies'] ?? array() ), 'The sandbox account does not process US dollars.' );
		$this->assertSame( (string) ( $this->sandboxSettings()[ Gateway::CLIENT_KEY ] ?? '' ), (string) Fields::text( $answer->body, 'publicClientKey' ), 'The public client key configured is not the account\'s.' );
	}

	/**
	 * Tests a decline by the billing postcode.
	 *
	 * @since 0.2.0
	 */
	public function test_a_card_is_declined_by_its_billing_postcode(): void {
		$placed = $this->placeLive( $this->freshToken( self::DECLINE_POSTCODE ) );

		$this->assertSame( 'declined', $placed['outcome'] );
		$this->assertSame( array( array( 'authorize', 'declined' ) ), array_map( static fn( array $row ): array => array( $row[0], $row[1] ), $this->ledgerShape( $placed['order_id'] ) ) );
	}

	/**
	 * Tests the same authorization sent twice, a new one of the same card and amount, and the search for the first.
	 *
	 * @since 0.2.0
	 */
	public function test_the_same_authorization_twice_is_one_payment_found_by_the_search(): void {
		$first  = self::authorization( 2345, $this->freshToken() );
		$result = $this->authorizeLive( $first );

		$this->assertSame( array( Operation::Authorize, Outcome::Approved ), array( $result->operation, $result->outcome ) );

		$again = new PaymentRequest( $first->intentUuid, $first->amount, $this->freshToken(), Mode::Test, $first->orderUuid, $first->orderNumber );

		try {
			$this->authorizeLive( $again );
			self::fail( 'The same authorization sent again inside Authorize.Net\'s duplicate window was approved.' );
		} catch ( GatewayUnavailable $duplicate ) {
			$this->assertStringContainsString( 'duplicate', $duplicate->getMessage() );
		}

		$other = $this->authorizeLive( self::authorization( 2345, $this->freshToken(), $first->orderNumber ) );
		$this->assertSame( Outcome::Approved, $other->outcome, 'A new authorization of the same card, amount and order was refused: the invoice number is not part of Authorize.Net\'s duplicate comparison.' );

		list( $found, $waited ) = $this->queryUntilListed( new PaymentQuery( $first->intentUuid, null, $first->amount, Mode::Test ) );

		LiveRun::report( self::declaration(), 'listed-after', $waited . ' s' );

		$this->assertNotNull( $found, 'The search for the first authorization found more than the unsettled list could list.' );
		$this->assertSame( array( Operation::Authorize, Outcome::Approved, $result->providerIntentId ), array( $found->operation, $found->outcome, $found->providerIntentId ), 'The search did not find the first authorization.' );
	}

	/**
	 * Tests a payment never sent.
	 *
	 * @since 0.2.0
	 */
	public function test_a_payment_never_sent_is_not_found(): void {
		$never  = self::authorization( 1000, PaymentTokens::PREFIX . self::STAND_IN_NONCE );
		$answer = $this->gateway()->query( new PaymentQuery( $never->intentUuid, null, $never->amount, Mode::Test ) );

		$this->assertNotNull( $answer, 'The unsettled list was too long to be listed whole.' );
		$this->assertSame( array( Operation::Authorize, Outcome::Declined, 'not_found' ), array( $answer->operation, $answer->outcome, $answer->errorCode ) );
	}

	/**
	 * Tests the authorized amount, read back by the transaction's id.
	 *
	 * @since 0.2.0
	 */
	public function test_the_authorized_amount_reads_back(): void {
		$request = self::authorization( 1234, $this->freshToken() );
		$result  = $this->authorizeLive( $request );
		$read    = $this->gateway()->query( new PaymentQuery( $request->intentUuid, $result->providerIntentId, $request->amount, Mode::Test ) );

		$this->assertNotNull( $read );
		$this->assertSame( array( Operation::Authorize, Outcome::Approved, 1234, $result->providerIntentId ), array( $read->operation, $read->outcome, $read->amount->minorUnits(), $read->providerIntentId ) );
	}

	/**
	 * Tests a currency the account does not process: refused by the gateway before any request, and by Authorize.Net when sent.
	 *
	 * @since 0.2.0
	 */
	public function test_another_currency_is_refused(): void {
		$euros = self::authorization( 2000, $this->freshToken(), RunTransactions::LIVE, 'EUR' );
		$sent  = count( $this->transport->exchanges() );

		try {
			$this->gateway()->authorize( $euros );
			self::fail( 'The gateway authorized euros.' );
		} catch ( GatewayUnavailable $refused ) {
			$this->assertSame( $sent, count( $this->transport->exchanges() ), 'The gateway sent a request in euros.' );
		}

		$token = PaymentTokens::read( (string) $euros->paymentToken, Mode::Test );
		$this->assertNotNull( $token );

		$answer = $this->anet->send( 'createTransactionRequest', RequestBodies::authorize( $euros, $token ) );

		// Should Authorize.Net take the euros after all, the clean-up voids what it made.
		if ( null !== $answer->transId() ) {
			LiveRun::append( LiveRun::RUN_LIST, LiveRun::line( $answer->transId(), $euros->intentUuid ) );
		}

		$this->assertSame( array( 'Error', '3', '39' ), array( $answer->resultCode(), $answer->responseCode(), $answer->reasonCode() ), 'Authorize.Net did not refuse a currency the account does not process.' );
	}
}
