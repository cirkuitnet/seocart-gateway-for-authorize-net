<?php
/**
 * WebhookReader: reads a delivery Authorize.Net sent to SEOCart's webhook
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Contracts\ExtensionContext;
use SEOCart\Contracts\Payment\GatewayDescriptor;
use SEOCart\Contracts\Payment\GatewayResult;
use SEOCart\Contracts\Payment\GatewayUnavailable;
use SEOCart\Contracts\Payment\Operation;
use SEOCart\Contracts\Payment\Outcome;
use SEOCart\Contracts\Payment\WebhookEnvelope;
use SEOCart\Contracts\Payment\WebhookReading;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;

/**
 * Verifies a delivery, then reads it: a payment's result, an event SEOCart does not act on, or a rejection.
 *
 * Owns one fact: what each Authorize.Net event the merchant's webhook subscribes to means (EVENTS,
 * the list the readme asks the merchant to subscribe to). In order, and nothing of the body is read
 * before the signature holds: WebhookSignature, under the Signature Key of the mode the delivery was
 * addressed to, so a sandbox delivery sent to the live address fails it; then the body is decoded and
 * must be an event (`notificationId` a uuid, `eventType` one of Authorize.Net's, and for a payment's
 * event `payload.id` a transaction's id). A delivery that fails either is rejected with a reason word
 * and nothing else of it.
 *
 * An event's payload names one transaction and no uuid of the store's, no currency and, for a
 * refund, nothing of its payment. So a result names its payment by the transaction's id alone, with
 * an empty intent uuid, which SEOCart resolves; its currency is the account's, the one the gateway
 * takes. An authorization's event answers by its response code, and the Fraud Detection Suite's
 * approve, decline or hold a payment it held, each for the amount the event names, which SEOCart
 * takes for an approved authorization only when it is the payment's whole. A capture's event is
 * ignored, naming its payment: the amount it carries is not shown to be the amount captured, as
 * Authorize.Net's own record of a payment captured in part keeps the authorized amount as its
 * `authAmount`, and SEOCart takes a capture of any amount up to the authorization. So a capture is
 * learned from the answer to the store's own request, or from the read after an error, and one made
 * at Authorize.Net is not seen. A void's event is ignored, naming its payment: it cannot tell a
 * person's void from the gateway's own refund of an unsettled payment by a void, and read as a void
 * every such refund would look like money the ledger did not expect; a void made at Authorize.Net
 * is learned at the next capture, which Authorize.Net declines. A refund's event is ignored with no
 * ids, as it names only the refund: the store's own refund is recorded from its answer, and one
 * made at Authorize.Net is not seen. A sale, which the gateway never makes, is ignored. Any other
 * event is ignored as `unhandled_type`, the type Authorize.Net wrote never passed on.
 *
 * @since 0.2.0
 */
final class WebhookReader {

	/**
	 * Why an event is ignored, and the type it is passed on under: its type is not one the gateway reads.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const UNHANDLED_TYPE = 'unhandled_type';

	/**
	 * Why a void's event is ignored: it cannot tell a person's void from the gateway's own refund by a void.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const VOID_EVENT = 'void_event';

	/**
	 * Why a capture's event is ignored: the amount it carries is not shown to be the amount captured.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CAPTURE_EVENT = 'capture_event';

	/**
	 * Why a refund's event is ignored: it names the refund alone, not the payment it gave back.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND_EVENT = 'refund_event';

	/**
	 * Why a sale's or a capture-only's event is ignored: the gateway makes neither.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const SALE_UNSUPPORTED = 'sale_unsupported';

	/**
	 * Why an authorization's event of an error is ignored: no payment came of it.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ERROR_RESPONSE = 'error_response';

	/**
	 * The authorization reading of an event: by its response code.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const AUTHORIZATION = 'authorization';

	/**
	 * The reading of a capture's event: ignored, naming its payment.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const CAPTURE = 'capture';

	/**
	 * The reading of a held payment the Fraud Detection Suite or the merchant approved.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const FRAUD_APPROVED = 'fraud_approved';

	/**
	 * The reading of a held payment the Fraud Detection Suite or the merchant declined.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const FRAUD_DECLINED = 'fraud_declined';

	/**
	 * The reading of a payment the Fraud Detection Suite holds for review.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const FRAUD_HELD = 'fraud_held';

	/**
	 * The reading of a void's event: ignored, naming its payment.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const VOID = 'void';

	/**
	 * The reading of a refund's event: ignored, naming nothing.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const REFUND = 'refund';

	/**
	 * The reading of a sale's event: ignored.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const SALE = 'sale';

	/**
	 * Why an event that names its payment is ignored, by its reading: a capture's and a void's.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, string>
	 */
	private const IGNORED_NAMING_ITS_PAYMENT = array(
		self::CAPTURE => self::CAPTURE_EVENT,
		self::VOID    => self::VOID_EVENT,
	);

	/**
	 * Every event type the gateway reads, and how: the one list of the events the merchant's webhook subscribes to.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, string>
	 */
	public const EVENTS = array(
		'net.authorize.payment.authorization.created'    => self::AUTHORIZATION,
		'net.authorize.payment.priorAuthCapture.created' => self::CAPTURE,
		'net.authorize.payment.fraud.approved'           => self::FRAUD_APPROVED,
		'net.authorize.payment.fraud.declined'           => self::FRAUD_DECLINED,
		'net.authorize.payment.fraud.held'               => self::FRAUD_HELD,
		'net.authorize.payment.void.created'             => self::VOID,
		'net.authorize.payment.refund.created'           => self::REFUND,
		'net.authorize.payment.authcapture.created'      => self::SALE,
		'net.authorize.payment.capture.created'          => self::SALE,
	);

	/**
	 * The shape of an event's id, `notificationId`: a uuid.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const EVENT_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

	/**
	 * The shape of an event's type: Authorize.Net's namespace and words.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const EVENT_TYPE = '/^net\.authorize\.[A-Za-z]+(?:\.[A-Za-z]+){1,4}\z/';

	/**
	 * What SEOCart gives the gateway: its settings and logger.
	 *
	 * @since 0.2.0
	 *
	 * @var ExtensionContext
	 */
	private ExtensionContext $context;

	/**
	 * Builds the reader. Reads nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param ExtensionContext $context What SEOCart gives the gateway.
	 */
	public function __construct( ExtensionContext $context ) {
		$this->context = $context;
	}

	/**
	 * Reads one delivery: verified first, then decoded, then mapped.
	 *
	 * @since 0.2.0
	 *
	 * @param WebhookEnvelope $envelope The delivery, as SEOCart received it.
	 * @return WebhookReading What it says, or why it was rejected or ignored.
	 */
	public function read( WebhookEnvelope $envelope ): WebhookReading {
		$rejection = WebhookSignature::check( $envelope->headers, $envelope->rawBody, $this->signatureKey( $envelope ) );

		if ( null !== $rejection ) {
			return WebhookReading::rejected( $rejection );
		}

		$event = self::event( $envelope->rawBody );

		if ( null === $event ) {
			return WebhookReading::rejected( WebhookReading::MALFORMED );
		}

		try {
			return self::reading( $event );
		} catch ( \UnexpectedValueException ) {
			return WebhookReading::rejected( WebhookReading::MALFORMED );
		}
	}

	/**
	 * Returns the Signature Key of the delivery's mode, opened for this check alone; empty when it is not set or does not open.
	 *
	 * @since 0.2.0
	 *
	 * @param WebhookEnvelope $envelope The delivery.
	 * @return string The key; empty for none, which no signature verifies under.
	 */
	private function signatureKey( WebhookEnvelope $envelope ): string {
		try {
			return $this->context->settings( $envelope->mode )->secret( GatewayDescriptor::WEBHOOK_SECRET );
		} catch ( GatewayUnavailable ) {
			return '';
		}
	}

	/**
	 * Maps a verified event.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When its payload is not what its type says.
	 *
	 * @param array{id: string, type: string, at: \DateTimeImmutable|null, payload: array<mixed>} $event The event.
	 * @return WebhookReading The reading.
	 */
	private static function reading( array $event ): WebhookReading {
		$id   = $event['id'];
		$type = $event['type'];
		$at   = $event['at'];
		$kind = self::EVENTS[ $type ] ?? null;

		if ( null === $kind ) {
			return WebhookReading::ignored( $id, self::UNHANDLED_TYPE, self::UNHANDLED_TYPE, $at );
		}

		if ( self::REFUND === $kind ) {
			return WebhookReading::ignored( $id, $type, self::REFUND_EVENT, $at );
		}

		if ( self::SALE === $kind ) {
			return WebhookReading::ignored( $id, $type, self::SALE_UNSUPPORTED, $at );
		}

		$transId = AuthorizeNetCodes::transId( Fields::text( $event['payload'], 'id' ) ) ?? throw new \UnexpectedValueException( 'A payment\'s event that names no transaction.' );

		if ( isset( self::IGNORED_NAMING_ITS_PAYMENT[ $kind ] ) ) {
			return WebhookReading::ignored( $id, $type, self::IGNORED_NAMING_ITS_PAYMENT[ $kind ], $at, null, $transId );
		}

		if ( self::AUTHORIZATION === $kind && '3' === Fields::text( $event['payload'], 'responseCode' ) ) {
			return WebhookReading::ignored( $id, $type, self::ERROR_RESPONSE, $at, null, $transId );
		}

		$amount = Amounts::money( Fields::text( $event['payload'], 'authAmount' ), Currency::of( Gateway::CURRENCIES[0] ) );

		$result = match ( $kind ) {
			self::FRAUD_APPROVED => Results::result( Operation::Authorize, Outcome::Approved, '', $amount, $transId, $transId ),
			self::FRAUD_DECLINED => Results::result( Operation::Authorize, Outcome::Declined, '', $amount, $transId, $transId, Results::FRAUD_REVIEW_DECLINED ),
			self::FRAUD_HELD     => Results::result( Operation::Authorize, Outcome::Pending, '', $amount, null, $transId ),
			default              => self::authorization( $event['payload'], $amount, $transId ),
		};

		return WebhookReading::result( $id, $type, $at, $result );
	}

	/**
	 * Maps an authorization's event by its response code: approved, declined or held for review.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the response code is none Authorize.Net documents for it.
	 *
	 * @param array<mixed> $payload The event's payload.
	 * @param Money        $amount  The amount it names.
	 * @param string       $transId The transaction.
	 * @return GatewayResult The result.
	 */
	private static function authorization( array $payload, Money $amount, string $transId ): GatewayResult {
		return match ( Fields::text( $payload, 'responseCode' ) ) {
			AuthorizeNetCodes::APPROVED        => Results::result( Operation::Authorize, Outcome::Approved, '', $amount, $transId, $transId ),
			'2'                                => Results::result( Operation::Authorize, Outcome::Declined, '', $amount, $transId, $transId, Results::DECLINED ),
			AuthorizeNetCodes::HELD_FOR_REVIEW => Results::result( Operation::Authorize, Outcome::Pending, '', $amount, null, $transId ),
			default                            => throw new \UnexpectedValueException( 'An authorization\'s event with a response code the gateway does not read.' ),
		};
	}

	/**
	 * Decodes a verified body into an event, or null when it is not one.
	 *
	 * Every number is kept as its text (ApiAnswer::numbersAsText()), so an amount is never bent by a
	 * float. The time the body states is when the event happened, information only: no age is refused.
	 *
	 * @since 0.2.0
	 *
	 * @param string $rawBody The body.
	 * @return array{id: string, type: string, at: \DateTimeImmutable|null, payload: array<mixed>}|null The event.
	 */
	private static function event( string $rawBody ): ?array {
		try {
			$event = json_decode( ApiAnswer::numbersAsText( $rawBody ), true, 32, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			return null;
		}

		if ( ! is_array( $event ) ) {
			return null;
		}

		$id   = Fields::text( $event, 'notificationId' );
		$type = Fields::text( $event, 'eventType' );

		if ( null === $id || 1 !== preg_match( self::EVENT_ID, $id ) || null === $type || 1 !== preg_match( self::EVENT_TYPE, $type ) ) {
			return null;
		}

		return array(
			'id'      => strtolower( $id ),
			'type'    => $type,
			'at'      => self::time( Fields::text( $event, 'eventDate' ) ),
			'payload' => Fields::map( $event, 'payload' ),
		);
	}

	/**
	 * Reads the time an event states, UTC, when it can be read.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value The `eventDate`.
	 * @return \DateTimeImmutable|null The time; null when there is none that can be read.
	 */
	private static function time( ?string $value ): ?\DateTimeImmutable {
		if ( null === $value || 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?Z\z/', $value, $parts ) ) {
			return null;
		}

		$at = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s', $parts[1], new \DateTimeZone( 'UTC' ) );

		return false === $at ? null : $at;
	}
}
