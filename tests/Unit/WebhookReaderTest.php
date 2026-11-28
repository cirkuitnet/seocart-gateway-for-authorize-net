<?php
/**
 * Tests how a webhook delivery is read
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\Operation;
use SEOCart\Contracts\Payment\Outcome;
use SEOCart\Contracts\Payment\WebhookEnvelope;
use SEOCart\Contracts\Payment\WebhookReading;
use SEOCart\Contracts\Payment\WebhookReadingKind;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\FakeContext;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\GatewayTestCase;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\TestDeliveries;
use SEOCart\GatewayForAuthorizeNet\WebhookReader;

/**
 * A delivery is verified before it is decoded, then read by its type: an authorization's event by
 * its response code and the Fraud Detection Suite's as its decision, each naming its payment by the
 * transaction's id with an empty intent uuid, in dollars. A capture's event and a void's are
 * ignored naming their payment, a capture's whatever amount it carries, or none; a refund's with no
 * ids, a sale's as unsupported, and any other as `unhandled_type`. No request is sent and no clock
 * is read, so a delivery reads the same whenever it comes.
 *
 * Planted violations, each shown red and removed: the body decoded before the signature is checked
 * fails test_the_signature_is_checked_before_the_body_is_read; a window on `eventDate` fails
 * test_a_delivery_reads_the_same_whenever_it_comes; the void's event read as an approved void fails
 * test_events_that_are_not_applied; the capture's event read as an approved capture of its
 * `authAmount` fails test_events_that_are_not_applied and
 * test_a_capture_event_records_no_capture_whatever_amount_it_carries.
 *
 * @since 0.2.0
 */
final class WebhookReaderTest extends GatewayTestCase {

	/**
	 * Tests an authorization's event, approved.
	 *
	 * @since 0.2.0
	 */
	public function test_an_approved_authorization_names_its_payment_by_the_transaction(): void {
		$reading = $this->read( TestDeliveries::body( TestDeliveries::AUTHORIZATION ) );

		$this->assertSame( WebhookReadingKind::Result, $reading->kind );
		$this->assertSame( '5c3f7e00-1265-4e8e-abd0-a7d734163881', $reading->eventId );
		$this->assertSame( 'net.authorize.payment.authorization.created', $reading->eventType );
		$this->assertSame( '2026-11-15T12:00:00+00:00', $reading->occurredAt?->format( 'c' ) );
		$this->assertNotNull( $reading->result );
		$this->assertSame(
			array( 'authorize_net', Operation::Authorize, Outcome::Approved, '', 2000, 'USD', TestDeliveries::AUTHORIZATION_TRANS_ID, TestDeliveries::AUTHORIZATION_TRANS_ID, null ),
			array( $reading->result->provider, $reading->result->operation, $reading->result->outcome, $reading->result->intentUuid, $reading->result->amount->minorUnits(), $reading->result->amount->currency()->code(), $reading->result->providerObjectId, $reading->result->providerIntentId, $reading->result->errorCode )
		);
		$this->assertSame( array(), $this->context->anet->requests );
	}

	/**
	 * Tests the events that are results.
	 *
	 * @since 0.2.0
	 */
	public function test_each_event_read_as_a_result(): void {
		$cases = array(
			array( 'net.authorize.payment.authorization.created', '2', array( Operation::Authorize, Outcome::Declined, '120012345678', 'declined' ) ),
			array( 'net.authorize.payment.authorization.created', '4', array( Operation::Authorize, Outcome::Pending, null, null ) ),
			array( 'net.authorize.payment.fraud.approved', '1', array( Operation::Authorize, Outcome::Approved, '120012345678', null ) ),
			array( 'net.authorize.payment.fraud.declined', '2', array( Operation::Authorize, Outcome::Declined, '120012345678', 'fraud_review_declined' ) ),
			array( 'net.authorize.payment.fraud.held', '4', array( Operation::Authorize, Outcome::Pending, null, null ) ),
		);

		foreach ( $cases as list( $type, $code, $expected ) ) {
			$reading = $this->read( TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array( 'eventType' => $type ), array( 'responseCode' => (int) $code ) ) );

			$this->assertSame( WebhookReadingKind::Result, $reading->kind, $type );
			$this->assertNotNull( $reading->result );
			$this->assertSame( $expected, array( $reading->result->operation, $reading->result->outcome, $reading->result->providerObjectId, $reading->result->errorCode ), $type . ' ' . $code );
			$this->assertSame( array( '', '120012345678', 2000 ), array( $reading->result->intentUuid, $reading->result->providerIntentId, $reading->result->amount->minorUnits() ), $type );
		}
	}

	/**
	 * Tests the events that are not applied.
	 *
	 * @since 0.2.0
	 */
	public function test_events_that_are_not_applied(): void {
		$cases = array(
			'net.authorize.payment.priorAuthCapture.created' => array( 'net.authorize.payment.priorAuthCapture.created', WebhookReader::CAPTURE_EVENT, '120012345678' ),
			'net.authorize.payment.void.created'        => array( 'net.authorize.payment.void.created', WebhookReader::VOID_EVENT, '120012345678' ),
			'net.authorize.payment.refund.created'      => array( 'net.authorize.payment.refund.created', WebhookReader::REFUND_EVENT, null ),
			'net.authorize.payment.authcapture.created' => array( 'net.authorize.payment.authcapture.created', WebhookReader::SALE_UNSUPPORTED, null ),
			'net.authorize.payment.capture.created'     => array( 'net.authorize.payment.capture.created', WebhookReader::SALE_UNSUPPORTED, null ),
			'net.authorize.customer.updated'            => array( 'unhandled_type', 'unhandled_type', null ),
			'net.authorize.payment.made.up'             => array( 'unhandled_type', 'unhandled_type', null ),
		);

		foreach ( $cases as $type => list( $passedOn, $reason, $names ) ) {
			$reading = $this->read( TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array( 'eventType' => $type ) ) );

			$this->assertSame( array( WebhookReadingKind::Ignored, $passedOn, $reason, $names, null, null ), array( $reading->kind, $reading->eventType, $reading->reason, $reading->providerIntentId, $reading->intentUuid, $reading->result ), $type );
		}

		$error = $this->read( TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array(), array( 'responseCode' => 3 ) ) );
		$this->assertSame( array( WebhookReadingKind::Ignored, WebhookReader::ERROR_RESPONSE ), array( $error->kind, $error->reason ) );

		$customer = $this->read( TestDeliveries::body( TestDeliveries::CUSTOMER ) );
		$this->assertSame( array( WebhookReadingKind::Ignored, 'unhandled_type', '9e1b2c44-7a0f-4d6e-8f21-3c5d6e7f8a90' ), array( $customer->kind, $customer->reason, $customer->eventId ) );
	}

	/**
	 * Tests that a capture's event records no capture, whatever amount it carries or none: the store learns a capture from the answer to its own request.
	 *
	 * @since 0.2.0
	 */
	public function test_a_capture_event_records_no_capture_whatever_amount_it_carries(): void {
		$capture = array( 'eventType' => 'net.authorize.payment.priorAuthCapture.created' );
		$bodies  = array(
			'the authorized amount' => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, $capture ),
			'a part of it'          => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, $capture, array( 'authAmount' => 19.99 ) ),
			'an amount of no shape' => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, $capture, array( 'authAmount' => 'twenty' ) ),
			'no amount'             => self::withoutPayloadField( TestDeliveries::changed( TestDeliveries::AUTHORIZATION, $capture ), 'authAmount' ),
		);

		foreach ( $bodies as $case => $body ) {
			$reading = $this->read( $body );

			$this->assertSame(
				array( WebhookReadingKind::Ignored, 'net.authorize.payment.priorAuthCapture.created', WebhookReader::CAPTURE_EVENT, TestDeliveries::AUTHORIZATION_TRANS_ID, null, null ),
				array( $reading->kind, $reading->eventType, $reading->reason, $reading->providerIntentId, $reading->intentUuid, $reading->result ),
				$case
			);
		}

		$this->assertSame( array(), $this->context->anet->requests );
	}

	/**
	 * Tests that nothing of the body is read before its signature holds.
	 *
	 * @since 0.2.0
	 */
	public function test_the_signature_is_checked_before_the_body_is_read(): void {
		$malformed = '{"truncated":';

		$this->assertSame( WebhookReading::BAD_SIGNATURE, $this->read( $malformed, 'not the key' )->reason );
		$this->assertSame( WebhookReading::MALFORMED, $this->read( $malformed )->reason );

		$body = TestDeliveries::body( TestDeliveries::AUTHORIZATION );

		$this->assertSame( WebhookReading::BAD_SIGNATURE, $this->read( $body, strtolower( FakeContext::TEST_SIGNATURE_KEY ) )->reason );
		$this->assertSame( WebhookReading::BAD_SIGNATURE, $this->read( $body, FakeContext::TEST_SIGNATURE_KEY, Mode::Live )->reason, 'A sandbox delivery sent to the live address fails the live key.' );

		$this->context->settings['test']['webhook_secret'] = '';
		unset( $this->context->settings['test']['webhook_secret'] );
		$this->assertSame( WebhookReading::BAD_SIGNATURE, $this->read( $body, FakeContext::TEST_SIGNATURE_KEY )->reason, 'An unset key verifies nothing.' );
	}

	/**
	 * Tests the shapes a verified event must have.
	 *
	 * @since 0.2.0
	 */
	public function test_a_verified_body_that_is_not_an_event_is_malformed(): void {
		$cases = array(
			'no notificationId'         => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array( 'notificationId' => null ) ),
			'a notificationId not uuid' => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array( 'notificationId' => 'WH-1234' ) ),
			'an eventType of no shape'  => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array( 'eventType' => 'payment authorized' ) ),
			'an id that is no transId'  => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array(), array( 'id' => '4111111111111111' ) ),
			'the transId 0'             => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array(), array( 'id' => '0' ) ),
			'an amount that is no sum'  => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array(), array( 'authAmount' => 'twenty' ) ),
			'an unknown response code'  => TestDeliveries::changed( TestDeliveries::AUTHORIZATION, array(), array( 'responseCode' => 7 ) ),
			'a list'                    => '[1,2]',
		);

		foreach ( $cases as $case => $body ) {
			$this->assertSame( array( WebhookReadingKind::Rejected, WebhookReading::MALFORMED ), array( $this->read( $body )->kind, $this->read( $body )->reason ), $case );
		}
	}

	/**
	 * Tests that a delivery reads the same an hour or twenty-nine days after it was sent, or before: no clock is read.
	 *
	 * @since 0.2.0
	 */
	public function test_a_delivery_reads_the_same_whenever_it_comes(): void {
		$body  = TestDeliveries::body( TestDeliveries::AUTHORIZATION );
		$first = $this->read( $body );

		foreach ( array( '+1 hour', '-1 hour', '+29 days', '+3 years' ) as $later ) {
			$this->context->clock->setTo( ( new \DateTimeImmutable( '2026-11-15T12:00:00Z' ) )->modify( $later ) );

			$again = $this->read( $body );

			$this->assertSame( array( $first->kind, $first->eventId, $first->result?->outcome ), array( $again->kind, $again->eventId, $again->result?->outcome ), $later );
		}
	}

	/**
	 * Returns a delivery's body without one field of its payload.
	 *
	 * @since 0.2.0
	 *
	 * @param string $body  The body.
	 * @param string $field The payload's field.
	 * @return string The body without it.
	 */
	private static function withoutPayloadField( string $body, string $field ): string {
		$decoded = (array) json_decode( $body, true );
		$payload = (array) ( $decoded['payload'] ?? array() );

		unset( $payload[ $field ] );
		$decoded['payload'] = $payload;

		return (string) json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
	}

	/**
	 * Reads a body signed with a key, in a mode, through the gateway.
	 *
	 * @since 0.2.0
	 *
	 * @param string $body Optional. The body.
	 * @param string $key  Optional. The key it is signed with. Default the test mode's.
	 * @param Mode   $mode Optional. The mode of the address it was sent to. Default test.
	 * @return WebhookReading The reading.
	 */
	private function read( string $body, string $key = FakeContext::TEST_SIGNATURE_KEY, Mode $mode = Mode::Test ): WebhookReading {
		return $this->gateway->readWebhook( new WebhookEnvelope( 'authorize_net', $mode, TestDeliveries::headers( $body, $key ), $body, new \DateTimeImmutable( '2026-11-15T12:00:02Z' ) ) );
	}
}
