<?php
/**
 * Tests that no card data, contact, credential or answer of Authorize.Net's reaches a log line or an exception
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use SEOCart\GatewayForAuthorizeNet\Tests\Support\Answers;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\FakeAuthorizeNet;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\FakeContext;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\GatewayTestCase;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\LogScan;

/**
 * Every test of the gateway ends with the scan of what it logged and threw (GatewayTestCase): this
 * one proves the scan finds each thing it looks for when it is planted in a line, the masked card
 * number, the shopper's contact, the transaction key, the Signature Key, the payment token, a card
 * number, a field of a card and a text Authorize.Net wrote; and walks a payment through every
 * operation, the settled refund that handles the masked number included, with nothing found.
 *
 * Planted violations, each shown red and removed: the transaction key logged fails
 * test_a_request_that_gets_no_answer_is_never_sent_again of AuthorizeNetApiTest, by the scan; the
 * last four logged fails test_a_settled_payment_is_refunded_by_a_refund_transaction of RefundTest.
 *
 * @since 0.2.0
 */
final class CardDataAndSecretsTest extends GatewayTestCase {

	/**
	 * Returns lines that hold what no line may, each with what the scan names.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, string}> The line and the finding.
	 */
	public function planted(): array {
		return array(
			'the masked card number' => array( 'Refunding card ' . Answers::MASKED_CARD . '.', 'a masked card number' ),
			'the four digits alone'  => array( '{"last_four":"XXXX4242"}', 'a masked card number' ),
			'the shopper\'s name'    => array( 'Billing Augusta Byron.', 'a value of the run no line may hold' ),
			'the transaction key'    => array( 'Key ' . FakeContext::TEST_KEY, 'a value of the run no line may hold' ),
			'the key base64-encoded' => array( 'Key ' . base64_encode( FakeContext::LIVE_KEY ), 'a value of the run no line may hold' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the scan looks for a credential in this form too.
			'the Signature Key'      => array( 'Signed with ' . FakeContext::TEST_SIGNATURE_KEY, 'a value of the run no line may hold' ),
			'the payment token'      => array( 'Token accept:' . self::NONCE, 'a value of the run no line may hold' ),
			'a card number'          => array( 'Card 4111 1111 1111 1111.', 'a card-shaped number' ),
			'a card field'           => array( '{"cardNumber":"ok"}', 'the word cardNumber' ),
			'Authorize.Net\'s text'  => array( 'Declined: This transaction has been declined.', 'a text Authorize.Net wrote' ),
		);
	}

	/**
	 * Tests that the scan finds each thing planted in a line.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider planted
	 *
	 * @param string $line    The line.
	 * @param string $finding What the scan names.
	 */
	public function test_the_scan_finds_each_planted_value( string $line, string $finding ): void {
		$this->contact();

		$findings = LogScan::findings( $line, array_merge( $this->context->credentials(), $this->unwritable ), array( "\xEF\xBB\xBF" . Answers::transaction( '2', '2', Answers::TRANS_ID, self::INTENT ) ) );

		$this->assertContains( $finding, $findings );
	}

	/**
	 * Tests that a payment's every operation, the settled refund that sends the masked number back included, logs and throws nothing the scan finds.
	 *
	 * @since 0.2.0
	 */
	public function test_every_operation_writes_nothing_the_scan_finds(): void {
		$anet = $this->context->anet;
		$anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT ) );
		$anet->answer( FakeAuthorizeNet::CAPTURE, Answers::transaction( '1', '1', Answers::TRANS_ID, self::INTENT . ':capture' ) );
		$anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$anet->answer( FakeAuthorizeNet::REFUND, Answers::transaction( '1', '1', Answers::OTHER_ID, self::REFUND ) );
		$anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$anet->answer( FakeAuthorizeNet::DETAILS, Answers::details( 'settledSuccessfully', self::INTENT ) );
		$anet->answer( FakeAuthorizeNet::UNSETTLED, Answers::unsettled( array() ) );
		$anet->answer( FakeAuthorizeNet::AUTHORIZE, Answers::transaction( '2', '27', Answers::OTHER_ID, self::INTENT ) );

		$this->gateway->authorize( $this->payment() );
		$this->gateway->capture( self::captureOf() );
		$this->gateway->refund( self::refundOf() );
		$this->gateway->query( self::queryOf( Answers::TRANS_ID ) );
		$this->gateway->queryRefund( self::refundOf() );
		$this->gateway->authorize( $this->payment() );

		$this->assertTrue( $anet->isDrained() );
		$this->assertStringContainsString( Answers::MASKED_CARD, $anet->raw( 3 ) );
		$this->assertSame( array(), LogScan::findings( $this->written(), array_merge( $this->context->credentials(), $this->unwritable ), $anet->served ) );
		$this->assertNotSame( array(), $this->context->log->codes() );
	}
}
