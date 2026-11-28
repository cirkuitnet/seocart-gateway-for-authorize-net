<?php
/**
 * Tests the account's webhook and the run's notification against Authorize.Net's sandbox
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Integration\Live;

use SEOCart\Contracts\Payment\GatewayDescriptor;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\Operation;
use SEOCart\Contracts\Payment\Outcome;
use SEOCart\Contracts\Payment\WebhookEnvelope;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\TestDeliveries;
use SEOCart\GatewayForAuthorizeNet\WebhookReader;
use SEOCart\Tests\Conformance\Payment\Live\LiveRun;

require_once __DIR__ . '/LiveAuthorizeNetCase.php';

/**
 * With the account's Signature Key and the webhook the merchant created (readme): Authorize.Net's
 * Webhooks API lists an active webhook that subscribes to every event the gateway reads
 * (WebhookReader::EVENTS); and the notification of an authorization the run made, read back from
 * that API, is read by the gateway as that payment's approved authorization once signed with the
 * Signature Key as Authorize.Net signs a delivery. Both are reads: no webhook is created, changed
 * or removed. Only the workflow's webhooks part runs them, and only when the repository holds the
 * Signature Key.
 *
 * @since 0.2.0
 *
 * @group authorize-net-live
 */
final class WebhooksTest extends LiveAuthorizeNetCase {

	/**
	 * How many of the newest notifications are read back at most.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const NOTIFICATIONS = 20;

	/**
	 * Tests the account's webhook and its events.
	 *
	 * @since 0.2.0
	 */
	public function test_the_accounts_webhook_listens_to_the_events_the_gateway_reads(): void {
		$events = array();

		foreach ( $this->anet->rest( 'webhooks' ) as $webhook ) {
			if ( is_array( $webhook ) && 'active' === ( $webhook['status'] ?? null ) ) {
				$events = array_merge( $events, (array) ( $webhook['eventTypes'] ?? array() ) );
			}
		}

		LiveRun::report( self::declaration(), 'events', count( array_unique( $events ) ) );

		$this->assertSame( array(), array_values( array_diff( array_keys( WebhookReader::EVENTS ), $events ) ), 'No active webhook of the account subscribes to these events the gateway reads.' );
	}

	/**
	 * Tests the notification of an authorization the run made, read back and read by the gateway.
	 *
	 * @since 0.2.0
	 */
	public function test_the_runs_notification_reads_as_its_payment(): void {
		$placed  = $this->placeLive( $this->freshToken() );
		$intent  = $this->intentRow( $placed['intent_uuid'] );
		$transId = (string) $intent['provider_intent_id'];
		$event   = $this->notificationOf( $transId );

		$this->assertNotNull( $event, 'Authorize.Net\'s Webhooks API holds no notification of the run\'s authorization.' );

		$body    = (string) wp_json_encode( array_intersect_key( $event, array_flip( array( 'notificationId', 'eventType', 'eventDate', 'webhookId', 'payload' ) ) ), JSON_UNESCAPED_SLASHES );
		$key     = (string) ( $this->recordingSettings()[ GatewayDescriptor::WEBHOOK_SECRET ] ?? '' );
		$reading = $this->gateway()->readWebhook( new WebhookEnvelope( Gateway::ID, Mode::Test, TestDeliveries::headers( $body, $key ), $body, new \DateTimeImmutable() ) );

		$this->assertNotNull( $reading->result, 'The gateway did not read the notification as a payment: ' . (string) $reading->reason );
		$this->assertSame( array( Operation::Authorize, Outcome::Approved, $transId, (int) $intent['amount_minor'] ), array( $reading->result->operation, $reading->result->outcome, $reading->result->providerIntentId, $reading->result->amount->minorUnits() ) );
	}

	/**
	 * Returns the notification of an authorization's transaction, read back from Authorize.Net's Webhooks API: it is made some seconds after the transaction.
	 *
	 * @since 0.2.0
	 *
	 * @param string $transId The transaction.
	 * @return array<mixed>|null The notification; null when none came in the time waited.
	 */
	private function notificationOf( string $transId ): ?array {
		$started = time();

		do {
			$listed = (array) ( $this->anet->rest( 'notifications?offset=0&limit=' . self::NOTIFICATIONS )['notifications'] ?? array() );

			foreach ( $listed as $entry ) {
				if ( ! is_array( $entry ) || 'net.authorize.payment.authorization.created' !== ( $entry['eventType'] ?? null ) || ! is_string( $entry['notificationId'] ?? null ) ) {
					continue;
				}

				$event = $this->anet->rest( 'notifications/' . rawurlencode( $entry['notificationId'] ) );

				if ( (string) ( $event['payload']['id'] ?? '' ) === $transId ) {
					return $event;
				}
			}

			sleep( 5 );
		} while ( time() - $started < self::LISTING_WAIT );

		return null;
	}
}
