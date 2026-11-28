<?php
/**
 * Tests the authorization: the token read first, one request, the answer by its codes
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\PaymentRequest;
use SEOCart\Contracts\TransportFailure;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetCodes;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Answers;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\FakeAuthorizeNet;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\GatewayTestCase;

/**
 * An authorization reads its token before it sends anything, sends one `authOnlyTransaction`, and
 * reads the answer by its response and reason codes, and only when it echoes the intent's key:
 * approved with an id, the authorization named by it; approved with the id `0`, an account in Test
 * Mode, no answer and an error; held for review, pending with no object; a listed reason, declined
 * with the gateway's word; a duplicate and every other reason, no answer, nothing sent again. An
 * approval of another amount is voided under its own key and declined `amount_changed`.
 *
 * Planted violations, each shown red and removed: `transId` `0` approved fails
 * test_an_account_in_test_mode_is_no_answer; code 4 approved fails
 * test_a_payment_held_for_review_is_pending; reason 11 answered as a decline fails
 * test_a_duplicate_is_never_a_decline; a reason outside the list answered as a decline fails
 * test_every_other_reason_is_no_answer; a partial approval accepted fails
 * test_a_partial_approval_is_voided_and_declined; the descriptor taken from the token fails
 * test_the_descriptor_is_never_the_tokens.
 *
 * @since 0.2.0
 */
final class AuthorizeTest extends GatewayTestCase {

	/**
	 * Tests an approval.
	 *
	 * @since 0.2.0
	 */
	public function test_an_approval_is_the_authorization(): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT ) );

		$result = $this->gateway->authorize( $this->payment() );

		$this->assertResult( array( 'authorize', 'approved', 2000, Answers::TRANS_ID, Answers::TRANS_ID, null ), $result );
		$this->assertSame( array( FakeAuthorizeNet::AUTHORIZE ), $this->context->anet->sent() );
		$this->assertSame(
			array(
				'dataDescriptor' => AuthorizeNetCodes::ACCEPT_DESCRIPTOR,
				'dataValue'      => self::NONCE,
			),
			$this->context->anet->body()['transactionRequest']['payment']['opaqueData']
		);
	}

	/**
	 * Tests an approval with the id `0`.
	 *
	 * @since 0.2.0
	 */
	public function test_an_account_in_test_mode_is_no_answer(): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '1', '1', '0', self::INTENT ) );

		$this->unavailable( fn() => $this->gateway->authorize( $this->payment() ) );

		$this->assertSame( 'error', $this->context->log->levelOf( 'authorize_net.account_in_test_mode' ) );
		$this->assertCount( 1, $this->context->anet->requests );
	}

	/**
	 * Tests a payment the Fraud Detection Suite holds.
	 *
	 * @since 0.2.0
	 */
	public function test_a_payment_held_for_review_is_pending(): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '4', '252', Answers::TRANS_ID, self::INTENT ) );

		$this->assertResult( array( 'authorize', 'pending', 2000, null, Answers::TRANS_ID, null ), $this->gateway->authorize( $this->payment() ) );
	}

	/**
	 * Returns every reason the gateway declines on, with its word.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, string}> The reason and the word.
	 */
	public function declines(): array {
		$cases = array();

		foreach ( AuthorizeNetCodes::DECLINES as $reason => $word ) {
			$cases[ 'reason ' . $reason ] = array( (string) $reason, $word );
		}

		return $cases;
	}

	/**
	 * Tests each listed reason.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider declines
	 *
	 * @param string $reason The reason.
	 * @param string $word   The gateway's word for it.
	 */
	public function test_each_listed_reason_declines_with_its_word( string $reason, string $word ): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '2', $reason, Answers::TRANS_ID, self::INTENT ) );

		$this->assertResult( array( 'authorize', 'declined', 2000, Answers::TRANS_ID, null, $word ), $this->gateway->authorize( $this->payment() ) );
		$this->assertCount( 1, $this->context->anet->requests );
	}

	/**
	 * Tests the sandbox's decline by the billing postcode 46282, as it answered it: declined, reason 2, a transaction made.
	 *
	 * @since 0.2.0
	 */
	public function test_the_sandboxs_postcode_decline(): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '2', '2', Answers::TRANS_ID, self::INTENT ) );

		$result = $this->gateway->authorize( $this->payment( 'accept:' . self::NONCE . ';zip=46282' ) );

		$this->assertResult( array( 'authorize', 'declined', 2000, Answers::TRANS_ID, null, 'declined' ), $result );
		$this->assertSame( '46282', $this->context->anet->body()['transactionRequest']['billTo']['zip'] );
	}

	/**
	 * Tests a duplicate.
	 *
	 * @since 0.2.0
	 */
	public function test_a_duplicate_is_never_a_decline(): void {
		foreach ( array( self::INTENT, null ) as $echo ) {
			$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '3', AuthorizeNetCodes::DUPLICATE, '0', $echo ) );

			$this->unavailable( fn() => $this->gateway->authorize( $this->payment() ) );
		}

		$this->assertSame( array( 'authorize_net.duplicate', 'authorize_net.duplicate' ), array_values( array_intersect( $this->context->log->codes(), array( 'authorize_net.duplicate', 'authorize_net.foreign_answer' ) ) ) );
		$this->assertCount( 2, $this->context->anet->requests );
	}

	/**
	 * Tests a decline that echoes another request's key, or none: it is not this request's, so it is no answer.
	 *
	 * @since 0.2.0
	 */
	public function test_a_decline_of_another_request_is_no_answer(): void {
		foreach ( array( self::REFUND, null ) as $echo ) {
			$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '2', '2', Answers::TRANS_ID, $echo ) );

			$this->unavailable( fn() => $this->gateway->authorize( $this->payment() ) );
		}

		$this->assertSame( 'error', $this->context->log->levelOf( 'authorize_net.foreign_answer' ) );
		$this->assertNotContains( 'authorize_net.declined', $this->context->log->codes() );
	}

	/**
	 * Returns reasons that are not a shopper's decline, with whether each is the merchant's to fix.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, string, bool}> The response code, the reason, and whether it is logged as an error.
	 */
	public function others(): array {
		return array(
			'the account (13)'           => array( '3', '13', true ),
			'the currency (39)'          => array( '3', '39', true ),
			'a processor error (19)'     => array( '3', '19', false ),
			'a try-again error (57)'     => array( '3', '57', false ),
			'a decline of no list (205)' => array( '2', '205', false ),
			'an unknown reason (9999)'   => array( '3', '9999', false ),
			'approved, held, unknown'    => array( '4', '999', false ),
		);
	}

	/**
	 * Tests every other reason.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider others
	 *
	 * @param string $code   The response code.
	 * @param string $reason The reason.
	 * @param bool   $error  Whether it is the merchant's to fix.
	 */
	public function test_every_other_reason_is_no_answer( string $code, string $reason, bool $error ): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( $code, $reason, '4' === $code ? '0' : Answers::TRANS_ID, self::INTENT ) );

		$this->unavailable( fn() => $this->gateway->authorize( $this->payment() ) );

		$this->assertSame( $error ? 'error' : 'warning', $this->context->log->levelOf( 'authorize_net.not_approved' ) );
		$this->assertCount( 1, $this->context->anet->requests );
	}

	/**
	 * Tests a token Accept no longer honours.
	 *
	 * @since 0.2.0
	 */
	public function test_a_spent_token_is_declined(): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::refused( 'E00114' ) );

		$this->assertResult( array( 'authorize', 'declined', 2000, null, null, 'invalid_payment_token' ), $this->gateway->authorize( $this->payment() ) );
	}

	/**
	 * Tests another refusal before a transaction was made.
	 *
	 * @since 0.2.0
	 */
	public function test_a_refusal_before_any_transaction_is_no_answer(): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::refused( 'E00003' ) );

		$this->unavailable( fn() => $this->gateway->authorize( $this->payment() ) );

		$this->assertSame( 'warning', $this->context->log->levelOf( 'authorize_net.not_approved' ) );
		$this->assertNotContains( 'authorize_net.declined', $this->context->log->codes() );
	}

	/**
	 * Returns tokens the gateway does not accept, with the mode each is sent in.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string|null, Mode}> The token and the mode.
	 */
	public function refusedTokens(): array {
		return array(
			'none'                    => array( null, Mode::Test ),
			'a word'                  => array( 'card', Mode::Test ),
			'digits alone'            => array( 'accept:' . str_repeat( '4', 40 ), Mode::Test ),
			'a postcode in live mode' => array( 'accept:' . self::NONCE . ';zip=46282', Mode::Live ),
			'another prefix'          => array( 'apple:' . self::NONCE, Mode::Test ),
			'a descriptor of its own' => array( 'accept:COMMON.VCO.ONLINE.PAYMENT:' . self::NONCE, Mode::Test ),
		);
	}

	/**
	 * Tests a token the gateway does not accept.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider refusedTokens
	 *
	 * @param string|null $token The token.
	 * @param Mode        $mode  The mode.
	 */
	public function test_a_token_the_gateway_does_not_accept_is_declined_with_nothing_sent( ?string $token, Mode $mode ): void {
		$result = $this->gateway->authorize( $this->payment( $token, 2000, $mode ) );

		$this->assertSame( array( 'declined', 'invalid_payment_token', null ), array( $result->outcome->value, $result->errorCode, $result->providerObjectId ) );
		$this->assertSame( array(), $this->context->anet->requests );
	}

	/**
	 * Tests that the descriptor is the prefix's, whatever the token holds.
	 *
	 * @since 0.2.0
	 */
	public function test_the_descriptor_is_never_the_tokens(): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT ) );

		$this->gateway->authorize( $this->payment( 'accept:' . self::NONCE ) );
		$this->gateway->authorize( $this->payment( 'google:' . self::NONCE ) );

		$this->assertCount( 1, $this->context->anet->requests );
		$this->assertSame( AuthorizeNetCodes::ACCEPT_DESCRIPTOR, $this->context->anet->body( 0 )['transactionRequest']['payment']['opaqueData']['dataDescriptor'] );
	}

	/**
	 * Returns the marks of a partial approval.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, array<string, mixed>}> The reason and the transaction's other fields.
	 */
	public function partialApprovals(): array {
		return array(
			'the reason 295'               => array( AuthorizeNetCodes::PARTIALLY_APPROVED, array() ),
			'a split tender'               => array( '1', array( 'splitTenderId' => '123456' ) ),
			'a prepaid card of less'       => array(
				'1',
				array(
					'prePaidCard' => array(
						'requestedAmount' => '20.00',
						'approvedAmount'  => '12.50',
						'balanceOnCard'   => '0.00',
					),
				),
			),
			'a prepaid card of an unknown' => array( '1', array( 'prePaidCard' => array( 'approvedAmount' => 'many' ) ) ),
		);
	}

	/**
	 * Tests a partial approval.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider partialApprovals
	 *
	 * @param string               $reason The reason.
	 * @param array<string, mixed> $extra  The transaction's other fields.
	 */
	public function test_a_partial_approval_is_voided_and_declined( string $reason, array $extra ): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '1', $reason, Answers::TRANS_ID, self::INTENT, $extra ) );
		$this->context->anet->answer( FakeAuthorizeNet::VOID, Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT . ':amount-void' ) );

		$result = $this->gateway->authorize( $this->payment() );

		$this->assertResult( array( 'authorize', 'declined', 2000, Answers::TRANS_ID, null, 'amount_changed' ), $result );
		$this->assertSame( array( FakeAuthorizeNet::AUTHORIZE, FakeAuthorizeNet::VOID ), $this->context->anet->sent() );
		$this->assertSame( Answers::TRANS_ID, $this->context->anet->body()['transactionRequest']['refTransId'] );
		$this->assertSame( self::INTENT . ':amount-void', $this->context->anet->body()['transactionRequest']['userFields']['userField'][0]['value'] );
	}

	/**
	 * Tests a prepaid card approved for the whole amount, which is no partial approval.
	 *
	 * @since 0.2.0
	 */
	public function test_a_prepaid_card_approved_whole_is_the_authorization(): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT, array( 'prePaidCard' => array( 'approvedAmount' => '20.00' ) ) ) );

		$this->assertResult( array( 'authorize', 'approved', 2000, Answers::TRANS_ID, Answers::TRANS_ID, null ), $this->gateway->authorize( $this->payment() ) );
	}

	/**
	 * Tests a partial approval whose void Authorize.Net does not approve.
	 *
	 * @since 0.2.0
	 */
	public function test_a_partial_approval_left_unvoided_is_no_answer(): void {
		$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '1', AuthorizeNetCodes::PARTIALLY_APPROVED, Answers::TRANS_ID, self::INTENT ) );
		$this->context->anet->fail( FakeAuthorizeNet::VOID );

		$this->unavailable( fn() => $this->gateway->authorize( $this->payment() ) );

		$this->assertSame( array( FakeAuthorizeNet::AUTHORIZE, FakeAuthorizeNet::VOID ), $this->context->anet->sent() );
	}

	/**
	 * Tests an answer that echoes another key, or none.
	 *
	 * @since 0.2.0
	 */
	public function test_an_answer_of_another_request_is_no_answer(): void {
		foreach ( array( self::REFUND, null ) as $echo ) {
			$this->context->anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '1', '1', Answers::TRANS_ID, $echo ) );

			$this->unavailable( fn() => $this->gateway->authorize( $this->payment() ) );
		}

		$this->assertSame( 'error', $this->context->log->levelOf( 'authorize_net.foreign_answer' ) );
	}

	/**
	 * Tests an authorization that gets no answer.
	 *
	 * @since 0.2.0
	 */
	public function test_an_authorization_with_no_answer_is_never_sent_again(): void {
		$this->context->anet->fail( FakeAuthorizeNet::AUTHORIZE, TransportFailure::TIMEOUT );

		$this->unavailable( fn() => $this->gateway->authorize( $this->payment() ) );

		$this->assertCount( 1, $this->context->anet->requests );
	}

	/**
	 * Tests an amount in a currency the gateway does not take.
	 *
	 * @since 0.2.0
	 */
	public function test_another_currency_is_refused_before_anything_is_sent(): void {
		$this->unavailable( fn() => $this->gateway->authorize( new PaymentRequest( self::INTENT, self::money( 2000, 'EUR' ), 'accept:' . self::NONCE, Mode::Test, self::REFUND, '1001' ) ) );

		$this->assertSame( array(), $this->context->anet->requests );
	}
}
