<?php
/**
 * Gateway: the Authorize.Net payment gateway
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Contracts\ExtensionContext;
use SEOCart\Contracts\OutboundHost;
use SEOCart\Contracts\Payment\AvailabilityContext;
use SEOCart\Contracts\Payment\CapabilityMatrix;
use SEOCart\Contracts\Payment\CaptureRequest;
use SEOCart\Contracts\Payment\GatewayDescriptor;
use SEOCart\Contracts\Payment\GatewayRefund;
use SEOCart\Contracts\Payment\GatewayResult;
use SEOCart\Contracts\Payment\GatewayUnavailable;
use SEOCart\Contracts\Payment\IdempotencyProfile;
use SEOCart\Contracts\Payment\MatrixRow;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\Operation;
use SEOCart\Contracts\Payment\Operations;
use SEOCart\Contracts\Payment\Outcome;
use SEOCart\Contracts\Payment\PaymentGateway;
use SEOCart\Contracts\Payment\PaymentQuery;
use SEOCart\Contracts\Payment\PaymentRequest;
use SEOCart\Contracts\Payment\VoidRequest;
use SEOCart\Contracts\Payment\WebhookEnvelope;
use SEOCart\Contracts\Payment\WebhookReading;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;
use SEOCart\Support\Schema\FieldSpec;
use SEOCart\Support\Schema\FieldType;
use SEOCart\Support\Schema\Privacy;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report a failed call to SEOCart's payment service; they are never HTML.

/**
 * The Authorize.Net payment gateway: cards through Authorize.Net with Accept, authorized first and captured later.
 *
 * Owns one fact: what the gateway is and does, as SEOCart asks it. describe() is its one
 * declaration. A payment is one transaction at Authorize.Net, named by its `transId`: an
 * authorization the shopper's Accept token pays for, which a capture or a void changes and answers
 * by the same id; a refund of a settled payment is a transaction of its own, and a refund of one not
 * yet settled is a void of the whole. Every request goes through AuthorizeNetApi, once: nothing is
 * ever sent again, on any answer or failure. An answer that is not the approval asked for is
 * followed by one read of the payment, whose state decides, never its reason; a transaction is the
 * store's only when the description Authorize.Net keeps with it names the intent
 * (References::ownTransaction()), and one whose id was lost is found by its invoice number
 * (TransactionSearch). Results maps every answer; WebhookReader reads the deliveries.
 *
 * Its log lines name the operation, the mode, the payment's uuid, the HTTP status, the `transId`
 * and Authorize.Net's codes and statuses as AuthorizeNetCodes allows them: never a body, a message's
 * text, a card's masked number, the shopper's contact, the token or a credential.
 *
 * @since 0.1.0
 * @since 0.2.0 Became the Authorize.Net adapter: it declares what Authorize.Net can do and does it.
 */
final class Gateway implements PaymentGateway {

	/**
	 * The gateway's id, which an intent and the ledger record, and which the registration names.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ID = 'authorize_net';

	/**
	 * The version of SEOCart's payment contract this gateway is written against.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CONTRACT = '0.2.0';

	/**
	 * The name of the setting that holds a mode's API login id, which Authorize.Net's script in the shopper's browser uses too.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const API_LOGIN_ID = 'api_login_id';

	/**
	 * The name of the setting that holds a mode's transaction key.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const TRANSACTION_KEY = 'transaction_key';

	/**
	 * How many characters a transaction key has: Authorize.Net issues them of 16.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const TRANSACTION_KEY_LENGTH = 16;

	/**
	 * The name of the setting that holds a mode's public client key, for Authorize.Net's script in the shopper's browser alone.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CLIENT_KEY = 'client_key';

	/**
	 * The countries of the Authorize.Net accounts the gateway is certified for: the capability matrix's rows, and the values the account country setting allows.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const ACCOUNT_COUNTRIES = array( 'US' );

	/**
	 * The currencies the gateway takes: the one an account of each certified country processes.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const CURRENCIES = array( 'USD' );

	/**
	 * What the gateway does in each cell of its matrix.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const OPERATIONS = array(
		Operations::AUTHORIZE,
		Operations::CAPTURE,
		Operations::PARTIAL_CAPTURE,
		Operations::VOID,
		Operations::REFUND,
		Operations::PARTIAL_REFUND,
		Operations::QUERY,
		Operations::QUERY_REFUND,
		Operations::WEBHOOKS,
	);

	/**
	 * How long after a call its transaction can be found on Authorize.Net's list of unsettled transactions, in seconds.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const SEARCH_DELAY_SECONDS = 300;

	/**
	 * The smallest amount the gateway takes, in minor units: one cent.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const MINIMUM_MINOR = 1;

	/**
	 * The largest amount the gateway takes, in minor units: 99,999.99.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const MAXIMUM_MINOR = 9999999;

	/**
	 * The ids of the hosts of Authorize.Net's API, by mode.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, string>
	 */
	public const API_HOSTS = array(
		'test' => 'authorize-net-api-sandbox',
		'live' => 'authorize-net-api-live',
	);

	/**
	 * Where the one path of Authorize.Net's API is resolved, by mode.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, string>
	 */
	public const API_BASES = array(
		'test' => 'https://apitest.authorize.net/',
		'live' => 'https://api.authorize.net/',
	);

	/**
	 * What SEOCart gives this gateway: its logger, clock, HTTP client and settings.
	 *
	 * @since 0.1.0
	 *
	 * @var ExtensionContext
	 */
	private ExtensionContext $context;

	/**
	 * The client of Authorize.Net's API, built on first use.
	 *
	 * @since 0.2.0
	 *
	 * @var AuthorizeNetApi|null
	 */
	private ?AuthorizeNetApi $api = null;

	/**
	 * Builds the gateway with its context. Reads nothing and sends nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param ExtensionContext $context What SEOCart gives this gateway: `SEOCart\Contracts\Payment\GatewayRegistry::context()`.
	 */
	public function __construct( ExtensionContext $context ) {
		$this->context = $context;
	}

	/**
	 * Returns the gateway's one declaration, built from constants: no read, no request, no WordPress call.
	 *
	 * The idempotency profile says Authorize.Net keeps no request key, and can be searched by the
	 * store's references: an authorization or a refund is listed with its invoice number, which ends
	 * with the store's suffix of its key (References), until its day's batch settles.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Declares the modes, the settings, the matrix, the idempotency profile and the hosts.
	 *
	 * @return GatewayDescriptor The descriptor.
	 */
	public function describe(): GatewayDescriptor {
		return new GatewayDescriptor(
			self::ID,
			static fn(): string => __( 'Authorize.Net', 'seocart-gateway-for-authorize-net' ),
			GatewayDescriptor::TYPE_PAYMENTS,
			self::CONTRACT,
			array( Mode::Test, Mode::Live ),
			self::settings(),
			self::matrix(),
			new IdempotencyProfile( null, true, self::SEARCH_DELAY_SECONDS ),
			self::hosts()
		);
	}

	/**
	 * Returns the id of the host of Authorize.Net's API in a mode.
	 *
	 * @since 0.2.0
	 *
	 * @param Mode $mode The mode.
	 * @return string The host's id.
	 */
	public static function apiHostId( Mode $mode ): string {
		return self::API_HOSTS[ $mode->value ];
	}

	/**
	 * Returns where the path of Authorize.Net's API is resolved in a mode.
	 *
	 * @since 0.2.0
	 *
	 * @param Mode $mode The mode.
	 * @return string The base address, ending with `/`.
	 */
	public static function apiBase( Mode $mode ): string {
		return self::API_BASES[ $mode->value ];
	}

	/**
	 * Tells whether the gateway can take a payment: the mode's API login id and client key are set, and the amount is one the gateway takes.
	 *
	 * SEOCart asks only once the mode is configured and the matrix allows the currency for the
	 * account's country; this only narrows that. Pure: it reads the context and nothing else.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Narrows by the two public settings and the gateway's smallest and largest amounts.
	 *
	 * @param AvailabilityContext $context The payment.
	 * @return bool True when the gateway can take it.
	 */
	public function isAvailable( AvailabilityContext $context ): bool {
		$login = $context->account[ self::API_LOGIN_ID ] ?? null;
		$key   = $context->account[ self::CLIENT_KEY ] ?? null;
		$minor = $context->amount->minorUnits();

		return is_string( $login ) && '' !== $login
			&& is_string( $key ) && '' !== $key
			&& $context->amount->currency()->equals( $context->currency )
			&& in_array( $context->currency->code(), self::CURRENCIES, true )
			&& $minor >= self::MINIMUM_MINOR
			&& $minor <= self::MAXIMUM_MINOR;
	}

	/**
	 * Asks Authorize.Net to authorize an intent's amount with the shopper's Accept token, once.
	 *
	 * The token is read before anything is sent (PaymentTokens): one the gateway does not accept is
	 * declined `invalid_payment_token`. The answer is read by its response and reason codes, never its
	 * HTTP status, and only when it echoes the intent's key: approved with a transaction's id, the
	 * authorization; approved with the id `0`, an account in Test Mode that holds nothing, which is
	 * no answer and is logged as an error; held for review, pending; a reason the gateway lists as a
	 * shopper's decline, declined with the gateway's word; a duplicate of a request Authorize.Net took
	 * already, or anything else, no answer, and nothing is sent again. An approval of another amount
	 * than the one asked is voided and declined `amount_changed`.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Asks Authorize.Net.
	 *
	 * @throws GatewayUnavailable When Authorize.Net gave no answer the gateway can act on.
	 *
	 * @param PaymentRequest $request The intent and the customer's payment token.
	 * @return GatewayResult Authorize.Net's answer, not yet applied.
	 */
	public function authorize( PaymentRequest $request ): GatewayResult {
		$this->requireCurrency( 'authorize', $request->amount );

		$token = PaymentTokens::read( $request->paymentToken, $request->mode );

		if ( null === $token ) {
			return $this->declined( 'authorize', Results::declined( Operation::Authorize, $request->intentUuid, $request->amount, null, Results::INVALID_TOKEN ) );
		}

		$answer = $this->api()->send( $request->mode, 'authorize', 'createTransactionRequest', RequestBodies::authorize( $request, $token ) );
		$this->noteAnswer( 'authorize', $request->mode, $request->intentUuid, $answer );

		if ( null === $answer->responseCode() && in_array( $answer->messageCode(), AuthorizeNetCodes::TOKEN_REFUSALS, true ) ) {
			return $this->declined( 'authorize', Results::declined( Operation::Authorize, $request->intentUuid, $request->amount, null, Results::INVALID_TOKEN ) );
		}

		if ( AuthorizeNetCodes::APPROVED === $answer->responseCode() && '0' === $answer->rawTransId() ) {
			$this->unavailable( 'authorize', $request->mode, $request->intentUuid, 'authorize_net.account_in_test_mode', 'The Authorize.Net account is in Test Mode: it approves every payment and holds nothing, so no order is accepted on it.', true );
		}

		$transId = $answer->transId();

		if ( null === $transId || ! in_array( $answer->responseCode(), array( AuthorizeNetCodes::APPROVED, AuthorizeNetCodes::HELD_FOR_REVIEW ), true ) ) {
			return $this->refusal( Operation::Authorize, 'authorize', $request->mode, $request->intentUuid, $request->amount, $answer, $request->idempotencyKey(), AuthorizeNetCodes::DECLINES );
		}

		$this->requireOwnAnswer( 'authorize', $request->mode, $request->intentUuid, $answer, $request->idempotencyKey() );

		if ( AuthorizeNetCodes::HELD_FOR_REVIEW === $answer->responseCode() ) {
			return $this->mapped( 'authorize', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::pending( $request->intentUuid, $request->amount, $transId ) );
		}

		if ( Results::partiallyApproved( $answer, $request->amount ) ) {
			return $this->amountChanged( $request, $transId );
		}

		return $this->mapped( 'authorize', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::approved( Operation::Authorize, $request->intentUuid, $request->amount, $transId ) );
	}

	/**
	 * Captures the authorized amount asked for, all of it or less: Authorize.Net takes one capture of a transaction, and releases the rest.
	 *
	 * The amount is always sent. Nothing is read first, as the id is the store's own. An approval
	 * that names the payment's own transaction and echoes the capture's key is the capture; any other
	 * answer, such as Authorize.Net's answer to a capture asked again, which approves with no
	 * transaction, is followed by one read of the payment, whose state decides (Results::afterCapture()).
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Asks Authorize.Net.
	 *
	 * @throws GatewayUnavailable When Authorize.Net gave no answer the gateway can act on, or the intent has no transaction.
	 *
	 * @param CaptureRequest $request The intent and the amount.
	 * @return GatewayResult Authorize.Net's answer, not yet applied.
	 */
	public function capture( CaptureRequest $request ): GatewayResult {
		$this->requireCurrency( 'capture', $request->amount );

		$transId = $this->knownTransId( 'capture', $request->mode, $request->intentUuid, $request->providerIntentId );
		$answer  = $this->api()->send( $request->mode, 'capture', 'createTransactionRequest', RequestBodies::capture( $request, $transId ) );
		$this->noteAnswer( 'capture', $request->mode, $request->intentUuid, $answer );

		if ( self::approvedOn( $answer, $transId, $request->idempotencyKey() ) ) {
			return $this->mapped( 'capture', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::approved( Operation::Capture, $request->intentUuid, $request->amount, $transId ) );
		}

		$payment = $this->ownTransaction( 'capture', $request->mode, $transId, $request->intentUuid );

		return $this->mapped( 'capture', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::afterCapture( $payment, $request, $transId ) );
	}

	/**
	 * Voids the payment's transaction, releasing what it holds.
	 *
	 * An approved void reports the request's amount: what the void released. An approval that names
	 * the payment's own transaction and echoes the void's key is the void; any other answer, such as
	 * Authorize.Net's answer to a void asked again, is followed by one read of the payment: voided or
	 * expired is the void (Results::afterVoid()). Settled, it was captured at Authorize.Net, which
	 * voids no settled payment: no answer, logged as an error for the merchant, as a person must give
	 * the money back (`authorize_net.captured_elsewhere`). Anything else is no answer.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Asks Authorize.Net.
	 *
	 * @throws GatewayUnavailable When Authorize.Net gave no answer the gateway can act on, or the intent has no transaction.
	 *
	 * @param VoidRequest $request The intent and why it is voided.
	 * @return GatewayResult Authorize.Net's answer, not yet applied.
	 */
	public function void( VoidRequest $request ): GatewayResult {
		$transId = $this->knownTransId( 'void', $request->mode, $request->intentUuid, $request->providerIntentId );
		$answer  = $this->api()->send( $request->mode, 'void', 'createTransactionRequest', RequestBodies::void( $transId, $request->idempotencyKey() ) );
		$this->noteAnswer( 'void', $request->mode, $request->intentUuid, $answer );

		if ( self::approvedOn( $answer, $transId, $request->idempotencyKey() ) ) {
			return $this->mapped( 'void', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::approved( Operation::Void, $request->intentUuid, $request->amount, $transId ) );
		}

		$payment = $this->ownTransaction( 'void', $request->mode, $transId, $request->intentUuid );

		if ( AuthorizeNetCodes::SETTLED === Fields::text( $payment, 'transactionStatus' ) ) {
			$this->unavailable( 'void', $request->mode, $request->intentUuid, 'authorize_net.captured_elsewhere', 'The payment was captured at Authorize.Net and has settled, and Authorize.Net voids no settled payment: a person gives the money back.', true );
		}

		return $this->mapped( 'void', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::afterVoid( $payment, $request, $transId ) );
	}

	/**
	 * Gives back part or all of what an intent captured, as the payment's state allows: Authorize.Net refunds nothing before the day's settlement, and voids only whole.
	 *
	 * The payment is read first: it holds whether it has settled, the card's masked number a refund
	 * names, and the invoice number whose order part the refund's takes. Settled: a refund
	 * transaction, its card named by the masked number exactly as read (refundSettled()). Captured,
	 * not yet settled: the whole amount is given back by voiding the payment (refundByVoid()); a part
	 * is declined `refund_not_settled` with nothing sent, so the merchant asks again once it has
	 * settled. Voided, the whole amount asked: given back already, nothing sent. Anything else is no
	 * answer.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Asks Authorize.Net.
	 *
	 * @throws GatewayUnavailable When Authorize.Net gave no answer the gateway can act on, or the intent has no transaction.
	 *
	 * @param GatewayRefund $request The intent, the amount and the refund's uuid.
	 * @return GatewayResult Authorize.Net's answer, not yet applied: an approval names the refund's transaction, or the payment's when it was voided.
	 */
	public function refund( GatewayRefund $request ): GatewayResult {
		$this->requireCurrency( 'refund', $request->amount );

		$transId = $this->knownTransId( 'refund', $request->mode, $request->intentUuid, $request->providerIntentId );

		return $this->refundOf( $request, $transId, $this->ownTransaction( 'refund', $request->mode, $transId, $request->intentUuid ), true );
	}

	/**
	 * Finds what became of a refund whose answer was lost: the payment voided whole, or the refund's own transaction on the unsettled list.
	 *
	 * The payment is read: voided, and the refund was of the whole amount it took, the money is back,
	 * whether this refund's void or a person's did it. Otherwise the unsettled list is searched for
	 * the refund's invoice suffix, and a transaction found is the refund only when it refers to the
	 * payment and its description names the refund (References::ownRefund()). A refund found nowhere
	 * is no answer, never `not_found`: a settled refund has left the list, and nothing says how long
	 * ago it was made.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Asks Authorize.Net.
	 *
	 * @throws GatewayUnavailable When Authorize.Net gave no answer the gateway can act on, the intent's transaction is not its own, or two refunds are found.
	 *
	 * @param GatewayRefund $request The refund, as it was asked.
	 * @return GatewayResult|null The refund's result; null when the intent has no transaction or the refund is found nowhere.
	 */
	public function queryRefund( GatewayRefund $request ): ?GatewayResult {
		if ( null === $request->providerIntentId ) {
			return null;
		}

		$transId = $this->knownTransId( 'query_refund', $request->mode, $request->intentUuid, $request->providerIntentId );
		$payment = $this->ownTransaction( 'query_refund', $request->mode, $transId, $request->intentUuid );

		if ( AuthorizeNetCodes::VOIDED === Fields::text( $payment, 'transactionStatus' ) && Amounts::matches( Fields::text( $payment, 'authAmount' ), $request->amount ) ) {
			return $this->mapped( 'query_refund', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::approved( Operation::Refund, $request->intentUuid, $request->amount, $transId ) );
		}

		$search = $this->search()->find( $request->mode, 'query_refund', References::suffix( References::REFUND, $request->refundUuid ), static fn( array $transaction ): bool => References::ownRefund( $transaction, $request, $transId ) );
		$refund = $this->onlyOne( 'query_refund', $request->mode, $request->intentUuid, $search['found'] );

		return null === $refund ? null : $this->mapped( 'query_refund', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::refundFound( $refund, $request, $transId ) );
	}

	/**
	 * Asks where a payment stands: by its transaction when SEOCart holds its id, else by the search for its invoice suffix.
	 *
	 * A transaction read is the intent's only when its description names it; its status then answers
	 * as Results::payment() maps it, a review being no answer yet. Without the id, a transaction found
	 * on the unsettled list answers the same way; two are refused; none on a complete listing is
	 * declined `not_found`, which SEOCart believes only past the search delay describe() declares, and
	 * none on an incomplete listing is no answer. A declined authorization is not listed, so its query
	 * answers `not_found`, a decline too.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Asks Authorize.Net.
	 *
	 * @throws GatewayUnavailable When Authorize.Net gave no answer the gateway can act on, the transaction is not the intent's, two are found, or its state is one the gateway does not act on.
	 *
	 * @param PaymentQuery $query The intent.
	 * @return GatewayResult|null The latest answer; null while Authorize.Net is still deciding, or when a search could not list every unsettled transaction.
	 */
	public function query( PaymentQuery $query ): ?GatewayResult {
		$this->requireCurrency( 'query', $query->amount );

		if ( null !== $query->providerIntentId ) {
			$transId = $this->knownTransId( 'query', $query->mode, $query->intentUuid, $query->providerIntentId );
			$payment = $this->ownTransaction( 'query', $query->mode, $transId, $query->intentUuid );
		} else {
			$search  = $this->search()->find( $query->mode, 'query', References::suffix( References::AUTHORIZATION, $query->intentUuid ), static fn( array $transaction ): bool => References::ownTransaction( $transaction, $query->intentUuid ) );
			$payment = $this->onlyOne( 'query', $query->mode, $query->intentUuid, $search['found'] );

			if ( null === $payment ) {
				return $search['complete'] ? $this->declined( 'query', Results::notFound( $query->intentUuid, $query->amount ) ) : null;
			}

			$transId = AuthorizeNetCodes::transId( Fields::text( $payment, 'transId' ) ) ?? $this->unavailable( 'query', $query->mode, $query->intentUuid, 'authorize_net.unreadable', 'Authorize.Net answered a transaction with an id the gateway cannot read.' );
		}

		return $this->mapped( 'query', $query->mode, $query->intentUuid, static fn(): ?GatewayResult => Results::payment( $payment, $query->intentUuid, $query->amount->currency(), $transId ) );
	}

	/**
	 * Reads a delivery Authorize.Net sent to SEOCart's webhook: verified first, then parsed.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Reads it (WebhookReader).
	 *
	 * @param WebhookEnvelope $envelope The delivery.
	 * @return WebhookReading What it says, or why it was rejected or ignored.
	 */
	public function readWebhook( WebhookEnvelope $envelope ): WebhookReading {
		return ( new WebhookReader( $this->context ) )->read( $envelope );
	}

	/**
	 * Returns the client of Authorize.Net's API, built on first use.
	 *
	 * @since 0.2.0
	 *
	 * @return AuthorizeNetApi The client.
	 */
	private function api(): AuthorizeNetApi {
		return $this->api ??= new AuthorizeNetApi( $this->context );
	}

	/**
	 * Returns the search of the unsettled transactions, on the gateway's client.
	 *
	 * @since 0.2.0
	 *
	 * @return TransactionSearch The search.
	 */
	private function search(): TransactionSearch {
		return new TransactionSearch( $this->api() );
	}

	/**
	 * Gives back a refund as the payment's state allows (refund()), from the payment as it was just read.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the state allows no refund the gateway can make, or Authorize.Net gave no answer it can act on.
	 *
	 * @param GatewayRefund $request The refund.
	 * @param string        $transId The payment's transaction.
	 * @param array<mixed>  $payment The payment, as read.
	 * @param bool          $mayVoid Whether an unsettled payment may be voided: false once a void was refused, so it is sent once.
	 * @return GatewayResult The refund's result.
	 */
	private function refundOf( GatewayRefund $request, string $transId, array $payment, bool $mayVoid ): GatewayResult {
		$status = Fields::text( $payment, 'transactionStatus' );
		$whole  = static fn( string $field ): bool => Amounts::matches( Fields::text( $payment, $field ), $request->amount );

		if ( AuthorizeNetCodes::SETTLED === $status ) {
			return $this->refundSettled( $request, $transId, $payment );
		}

		if ( AuthorizeNetCodes::CAPTURED === $status && ! $whole( 'settleAmount' ) ) {
			return $this->declined( 'refund', Results::declined( Operation::Refund, $request->intentUuid, $request->amount, null, Results::REFUND_NOT_SETTLED ) );
		}

		if ( AuthorizeNetCodes::CAPTURED === $status && $mayVoid ) {
			return $this->refundByVoid( $request, $transId );
		}

		if ( AuthorizeNetCodes::VOIDED === $status && $whole( 'authAmount' ) ) {
			return $this->mapped( 'refund', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::approved( Operation::Refund, $request->intentUuid, $request->amount, $transId ) );
		}

		$this->unavailable( 'refund', $request->mode, $request->intentUuid, 'authorize_net.unexpected_state', 'The payment stands in a state the Authorize.Net refund cannot act on.', false, array( 'status' => AuthorizeNetCodes::status( $status ) ) );
	}

	/**
	 * Refunds a settled payment by a refund transaction, which names the card by the masked number Authorize.Net holds for it, exactly as read.
	 *
	 * The masked number is read from the payment and sent back in the same call, never kept or
	 * logged, and refused unless it is `XXXX` and four digits, or the four digits (AuthorizeNetCodes::
	 * lastFour()). An approval that names a transaction of its own and echoes the refund's key is the
	 * refund; a refund Authorize.Net refuses for good (AuthorizeNetCodes::REFUND_DECLINES) is
	 * declined; anything else, a duplicate included, is no answer, and queryRefund() finds the refund.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the payment holds no masked number, or Authorize.Net gave no answer the gateway can act on.
	 *
	 * @param GatewayRefund $request The refund.
	 * @param string        $transId The payment's transaction.
	 * @param array<mixed>  $payment The payment, as read.
	 * @return GatewayResult The refund's result.
	 */
	private function refundSettled( GatewayRefund $request, string $transId, array $payment ): GatewayResult {
		$lastFour = AuthorizeNetCodes::lastFour( Fields::text( $payment, 'payment', 'creditCard', 'cardNumber' ) ) ?? $this->unavailable( 'refund', $request->mode, $request->intentUuid, 'authorize_net.no_masked_card', 'The settled payment holds no masked card number Authorize.Net\'s refund could name, so nothing was sent.' );
		$answer   = $this->api()->send( $request->mode, 'refund', 'createTransactionRequest', RequestBodies::refund( $request, $transId, $lastFour, Fields::text( $payment, 'order', 'invoiceNumber' ) ) );
		$this->noteAnswer( 'refund', $request->mode, $request->intentUuid, $answer );

		$refundId = $answer->transId();

		if ( AuthorizeNetCodes::APPROVED === $answer->responseCode() && null !== $refundId && $transId !== $refundId && References::ownAnswer( $answer, $request->idempotencyKey() ) ) {
			return $this->mapped( 'refund', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::refunded( $request, $request->amount, $refundId, $transId ) );
		}

		return $this->refusal( Operation::Refund, 'refund', $request->mode, $request->intentUuid, $request->amount, $answer, $request->idempotencyKey(), AuthorizeNetCodes::REFUND_DECLINES );
	}

	/**
	 * Refunds a payment captured and not yet settled, whole, by voiding it under the refund's key: an approved refund that names the payment's transaction.
	 *
	 * A void Authorize.Net does not approve is followed by one read of the payment: the batch may have
	 * settled it in between, and the refund is then sent as a settled payment's, once; voided, the
	 * money is back; anything else is no answer. The void is never sent again.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When Authorize.Net gave no answer the gateway can act on.
	 *
	 * @param GatewayRefund $request The refund, of the whole captured amount.
	 * @param string        $transId The payment's transaction.
	 * @return GatewayResult The refund's result.
	 */
	private function refundByVoid( GatewayRefund $request, string $transId ): GatewayResult {
		$answer = $this->api()->send( $request->mode, 'refund', 'createTransactionRequest', RequestBodies::void( $transId, $request->idempotencyKey() ) );
		$this->noteAnswer( 'refund', $request->mode, $request->intentUuid, $answer );

		if ( self::approvedOn( $answer, $transId, $request->idempotencyKey() ) ) {
			return $this->mapped( 'refund', $request->mode, $request->intentUuid, static fn(): GatewayResult => Results::approved( Operation::Refund, $request->intentUuid, $request->amount, $transId ) );
		}

		return $this->refundOf( $request, $transId, $this->ownTransaction( 'refund', $request->mode, $transId, $request->intentUuid ), false );
	}

	/**
	 * Voids an authorization Authorize.Net approved for another amount than the one asked, and declines it `amount_changed`.
	 *
	 * The void is keyed `{uuid}:amount-void`. When it is not approved, the money may still be held:
	 * that is no answer, and SEOCart's query finds the authorization and its amount.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the void was not approved.
	 *
	 * @param PaymentRequest $request The authorization.
	 * @param string         $transId Its transaction.
	 * @return GatewayResult The decline.
	 */
	private function amountChanged( PaymentRequest $request, string $transId ): GatewayResult {
		$key    = $request->intentUuid . ':amount-void';
		$answer = $this->api()->send( $request->mode, 'authorize', 'createTransactionRequest', RequestBodies::void( $transId, $key ) );
		$this->noteAnswer( 'authorize', $request->mode, $request->intentUuid, $answer );

		if ( ! self::approvedOn( $answer, $transId, $key ) ) {
			$this->unavailable( 'authorize', $request->mode, $request->intentUuid, 'authorize_net.amount_changed_unvoided', 'Authorize.Net approved another amount than the one asked, and did not approve its void.', true );
		}

		return $this->declined( 'authorize', Results::declined( Operation::Authorize, $request->intentUuid, $request->amount, $transId, Results::AMOUNT_CHANGED ) );
	}

	/**
	 * Answers a transaction Authorize.Net did not approve, by its reason: a reason the operation lists as a decline is declined with the gateway's word; anything else is no answer.
	 *
	 * A decline is taken only from an answer that echoes the request's key (requireOwnAnswer()). A
	 * duplicate says Authorize.Net holds the same request already, never a decline. A reason of the
	 * merchant's own configuration is logged as an error, so SEOCart's doctor shows it. Neither acts
	 * on the answer, so neither needs its echo.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable For every reason that is not a decline, and for a decline that is not this request's.
	 *
	 * @param Operation          $kind       The operation answered.
	 * @param string             $operation  The operation, for the log.
	 * @param Mode               $mode       The mode.
	 * @param string             $intentUuid The intent.
	 * @param Money              $amount     The amount asked.
	 * @param ApiAnswer          $answer     The answer.
	 * @param string             $key        The request's key.
	 * @param array<int, string> $declines   The reasons that are declines of the operation, with their words.
	 * @return GatewayResult The decline.
	 */
	private function refusal( Operation $kind, string $operation, Mode $mode, string $intentUuid, Money $amount, ApiAnswer $answer, string $key, array $declines ): GatewayResult {
		$reason = $answer->reasonCode();
		$word   = in_array( $answer->responseCode(), array( '2', '3' ), true ) ? AuthorizeNetCodes::declineWord( $reason, $declines ) : null;

		if ( null !== $word ) {
			$this->requireOwnAnswer( $operation, $mode, $intentUuid, $answer, $key );

			return $this->declined( $operation, Results::declined( $kind, $intentUuid, $amount, $answer->transId(), $word ) );
		}

		if ( AuthorizeNetCodes::DUPLICATE === $reason ) {
			$this->unavailable( $operation, $mode, $intentUuid, 'authorize_net.duplicate', 'Authorize.Net refused the request as a duplicate of one it holds already: nothing is sent again, and the query finds the first.' );
		}

		$this->unavailable( $operation, $mode, $intentUuid, 'authorize_net.not_approved', 'Authorize.Net did not approve the request, for a reason that is not a shopper\'s decline.', in_array( $reason, AuthorizeNetCodes::CONFIGURATION, true ), array( 'reason_code' => $reason ) );
	}

	/**
	 * Tells whether an answer approves the request on the payment's own transaction: approved, naming that transaction, and echoing the request's key.
	 *
	 * Authorize.Net answers a capture or a void it made already as approved with the id `0`, which is
	 * not this.
	 *
	 * @since 0.2.0
	 *
	 * @param ApiAnswer $answer  The answer.
	 * @param string    $transId The payment's transaction.
	 * @param string    $key     The request's key.
	 * @return bool True when it does.
	 */
	private static function approvedOn( ApiAnswer $answer, string $transId, string $key ): bool {
		return AuthorizeNetCodes::APPROVED === $answer->responseCode() && $transId === $answer->transId() && References::ownAnswer( $answer, $key );
	}

	/**
	 * Returns the payment's transaction, read once, when it is the intent's: its description names the intent.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the read failed or was refused, or the transaction is not the intent's.
	 *
	 * @param string $operation  The operation, for the log.
	 * @param Mode   $mode       The mode.
	 * @param string $transId    The transaction.
	 * @param string $intentUuid The intent.
	 * @return array<mixed> The transaction.
	 */
	private function ownTransaction( string $operation, Mode $mode, string $transId, string $intentUuid ): array {
		$transaction = $this->api()->transaction( $mode, $operation, $transId );

		$this->context->logger()->info(
			'authorize_net.read',
			'The gateway read the payment\'s transaction at Authorize.Net.',
			array(
				'operation'   => $operation,
				'mode'        => $mode->value,
				'intent_uuid' => $intentUuid,
				'trans_id'    => $transId,
				'status'      => AuthorizeNetCodes::status( Fields::text( $transaction, 'transactionStatus' ) ),
			)
		);

		if ( ! References::ownTransaction( $transaction, $intentUuid ) ) {
			$this->unavailable( $operation, $mode, $intentUuid, 'authorize_net.foreign_transaction', 'The transaction SEOCart holds for the payment was not made for it.', true );
		}

		return $transaction;
	}

	/**
	 * Refuses an answer about a transaction that is not this request's: it has no transaction's response, or echoes another key.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the answer is not the request's.
	 *
	 * @param string    $operation  The operation, for the log.
	 * @param Mode      $mode       The mode.
	 * @param string    $intentUuid The intent.
	 * @param ApiAnswer $answer     The answer.
	 * @param string    $key        The request's key.
	 */
	private function requireOwnAnswer( string $operation, Mode $mode, string $intentUuid, ApiAnswer $answer, string $key ): void {
		if ( null === $answer->responseCode() ) {
			$this->unavailable( $operation, $mode, $intentUuid, 'authorize_net.no_transaction', 'Authorize.Net refused the request before it made a transaction.' );
		}

		if ( ! References::ownAnswer( $answer, $key ) ) {
			$this->unavailable( $operation, $mode, $intentUuid, 'authorize_net.foreign_answer', 'Authorize.Net answered with a transaction that does not echo this request\'s key.', true );
		}
	}

	/**
	 * Returns the transaction id SEOCart holds for the payment, when it has the shape of one.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When SEOCart holds none, or one of another shape.
	 *
	 * @param string      $operation  The operation, for the log.
	 * @param Mode        $mode       The mode.
	 * @param string      $intentUuid The intent.
	 * @param string|null $transId    What SEOCart holds.
	 * @return string The id.
	 */
	private function knownTransId( string $operation, Mode $mode, string $intentUuid, ?string $transId ): string {
		return AuthorizeNetCodes::transId( $transId ) ?? $this->unavailable( $operation, $mode, $intentUuid, 'authorize_net.no_transaction_id', 'SEOCart holds no Authorize.Net transaction for the payment.' );
	}

	/**
	 * Refuses an amount in a currency the gateway does not take, before anything is sent.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the currency is not one of CURRENCIES.
	 *
	 * @param string $operation The operation, for the message.
	 * @param Money  $amount    The amount.
	 */
	private function requireCurrency( string $operation, Money $amount ): void {
		$code = $amount->currency()->code();

		if ( ! in_array( $code, self::CURRENCIES, true ) ) {
			throw new GatewayUnavailable( sprintf( 'The Authorize.Net %1$s takes %2$s, not %3$s, so nothing was sent.', $operation, implode( ', ', self::CURRENCIES ), $code ) );
		}
	}

	/**
	 * Returns the one transaction of the store's a search found, or none; two are never chosen between.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the search found more than one.
	 *
	 * @param string             $operation  The operation, for the log.
	 * @param Mode               $mode       The mode.
	 * @param string             $intentUuid The intent.
	 * @param list<array<mixed>> $found      The transactions found.
	 * @return array<mixed>|null The transaction; null when none was found.
	 */
	private function onlyOne( string $operation, Mode $mode, string $intentUuid, array $found ): ?array {
		if ( count( $found ) > 1 ) {
			$this->unavailable( $operation, $mode, $intentUuid, 'authorize_net.ambiguous', 'Authorize.Net lists more than one transaction of the store\'s under one reference, and the gateway never chooses between them.', true, array( 'found' => count( $found ) ) );
		}

		return $found[0] ?? null;
	}

	/**
	 * Builds a result, logging a decline, and turns an answer Results cannot read into no answer.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When Results cannot read what Authorize.Net said.
	 *
	 * @param string   $operation  The operation, for the log.
	 * @param Mode     $mode       The mode.
	 * @param string   $intentUuid The intent.
	 * @param \Closure $map        Builds the result: (): ?GatewayResult.
	 * @return GatewayResult|null The result.
	 *
	 * @phpstan-template TResult of GatewayResult|null
	 * @phpstan-param \Closure(): TResult $map
	 * @phpstan-return TResult
	 */
	private function mapped( string $operation, Mode $mode, string $intentUuid, \Closure $map ): ?GatewayResult {
		try {
			$result = $map();
		} catch ( \UnexpectedValueException ) {
			$this->unavailable( $operation, $mode, $intentUuid, 'authorize_net.unreadable', 'Authorize.Net answered in a shape or a state the gateway does not act on.' );
		}

		return null !== $result && Outcome::Declined === $result->outcome ? $this->declined( $operation, $result ) : $result;
	}

	/**
	 * Logs a decline by its code and returns it.
	 *
	 * @since 0.2.0
	 *
	 * @param string        $operation The operation, for the log.
	 * @param GatewayResult $result    The decline.
	 * @return GatewayResult The decline.
	 */
	private function declined( string $operation, GatewayResult $result ): GatewayResult {
		$this->context->logger()->info(
			'authorize_net.declined',
			'Authorize.Net, or the gateway, declined the request.',
			array(
				'operation'   => $operation,
				'intent_uuid' => $result->intentUuid,
				'trans_id'    => $result->providerObjectId,
				'error_code'  => $result->errorCode,
			)
		);

		return $result;
	}

	/**
	 * Logs what Authorize.Net answered a request that moves money: its status and codes, and the transaction's id, nothing else.
	 *
	 * @since 0.2.0
	 *
	 * @param string    $operation  The operation.
	 * @param Mode      $mode       The mode.
	 * @param string    $intentUuid The intent.
	 * @param ApiAnswer $answer     The answer.
	 */
	private function noteAnswer( string $operation, Mode $mode, string $intentUuid, ApiAnswer $answer ): void {
		$this->context->logger()->info(
			'authorize_net.answered',
			'Authorize.Net answered the gateway\'s request.',
			array(
				'operation'     => $operation,
				'mode'          => $mode->value,
				'intent_uuid'   => $intentUuid,
				'http_status'   => $answer->status,
				'result_code'   => $answer->resultCode(),
				'message_code'  => $answer->messageCode(),
				'response_code' => $answer->responseCode(),
				'reason_code'   => $answer->reasonCode(),
				'trans_id'      => $answer->transId(),
			)
		);
	}

	/**
	 * Logs why the gateway has no answer, and says so to SEOCart.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable Always.
	 *
	 * @param string                         $operation  The operation.
	 * @param Mode                           $mode       The mode.
	 * @param string                         $intentUuid The intent.
	 * @param string                         $code       The log line's code.
	 * @param string                         $message    What happened, in the gateway's words.
	 * @param bool                           $error      Optional. Whether it is the merchant's to fix, logged as an error for the doctor. Default false.
	 * @param array<string, int|string|null> $context    Optional. Authorize.Net's codes or counts about it. Default none.
	 * @return never
	 */
	private function unavailable( string $operation, Mode $mode, string $intentUuid, string $code, string $message, bool $error = false, array $context = array() ): never {
		$line = array(
			'operation'   => $operation,
			'mode'        => $mode->value,
			'intent_uuid' => $intentUuid,
		) + $context;

		if ( $error ) {
			$this->context->logger()->error( $code, $message, $line );
		} else {
			$this->context->logger()->warning( $code, $message, $line );
		}

		throw new GatewayUnavailable( $message );
	}

	/**
	 * Declares the settings each mode keeps.
	 *
	 * @since 0.2.0
	 *
	 * @return list<FieldSpec> The settings.
	 */
	private static function settings(): array {
		return array(
			new FieldSpec(
				name: self::API_LOGIN_ID,
				type: FieldType::String,
				description: 'The API login ID of the Authorize.Net account for this mode, which Authorize.Net\'s script in the shopper\'s browser uses too.',
				label: static fn(): string => __( 'API login ID', 'seocart-gateway-for-authorize-net' ),
				example: 'ExampleLogin',
				max_length: 25
			),
			new FieldSpec(
				name: self::TRANSACTION_KEY,
				type: FieldType::String,
				description: 'The transaction key of the Authorize.Net account for this mode, which every request to Authorize.Net carries with the API login ID.',
				label: static fn(): string => __( 'Transaction key', 'seocart-gateway-for-authorize-net' ),
				example: 'Example16CharKey',
				max_length: self::TRANSACTION_KEY_LENGTH,
				privacy: Privacy::Secret
			),
			new FieldSpec(
				name: self::CLIENT_KEY,
				type: FieldType::String,
				description: 'The public client key of the Authorize.Net account for this mode, which Authorize.Net\'s script in the shopper\'s browser alone uses.',
				label: static fn(): string => __( 'Public client key', 'seocart-gateway-for-authorize-net' ),
				example: 'ExamplePublicClientKey',
				max_length: 255
			),
			new FieldSpec(
				name: GatewayDescriptor::WEBHOOK_SECRET,
				type: FieldType::String,
				description: 'The Signature Key of the Authorize.Net account for this mode, with which Authorize.Net signs every webhook delivery.',
				label: static fn(): string => __( 'Signature Key', 'seocart-gateway-for-authorize-net' ),
				example: 'ExampleSignatureKey',
				max_length: 255,
				privacy: Privacy::Secret
			),
			new FieldSpec(
				name: GatewayDescriptor::ACCOUNT_COUNTRY,
				type: FieldType::String,
				description: 'The country of the Authorize.Net account, which selects what the gateway can do.',
				label: static fn(): string => __( 'Authorize.Net account country', 'seocart-gateway-for-authorize-net' ),
				example: self::ACCOUNT_COUNTRIES[0],
				allowed: self::ACCOUNT_COUNTRIES,
				max_length: 2
			),
		);
	}

	/**
	 * Declares the capability matrix: every operation, in the currency an account of each certified country processes.
	 *
	 * @since 0.2.0
	 *
	 * @return CapabilityMatrix The matrix.
	 */
	private static function matrix(): CapabilityMatrix {
		$rows = array();

		foreach ( self::ACCOUNT_COUNTRIES as $country ) {
			foreach ( self::CURRENCIES as $currency ) {
				$rows[] = new MatrixRow( Currency::of( $currency ), $country, self::OPERATIONS );
			}
		}

		return new CapabilityMatrix( $rows );
	}

	/**
	 * Declares the two services the gateway calls, as the plugin's readme discloses them: Authorize.Net's API, live and in the sandbox.
	 *
	 * @since 0.2.0
	 *
	 * @return list<OutboundHost> The hosts.
	 */
	private static function hosts(): array {
		$texts = array(
			'purpose'  => 'Authorize.Net is a payment gateway. SEOCart Gateway for Authorize.Net uses its API to authorize the store\'s card payments, to capture, void and refund them, and to look up a payment or a refund whose answer was lost.',
			'dataSent' => 'The account\'s API login ID and transaction key; the payment\'s amount and currency; the one-time payment token Authorize.Net\'s own script made in the shopper\'s browser, which holds the card and is never a card number; the order\'s number and SEOCart\'s references for the payment and its refunds; the billing name, company and address the shopper gave; and, for a refund of a settled payment, the card\'s last four digits as Authorize.Net masked them. No email address, phone number or IP address.',
			'sentWhen' => 'When a customer places an order paid by card through Authorize.Net; when SEOCart checks a payment or a refund whose answer it did not receive; and when an order\'s payment is captured, voided or refunded. Nothing is sent before Authorize.Net is configured.',
		);

		return array(
			self::host( self::API_HOSTS['live'], 'Authorize.Net', 'https://api.authorize.net/*', $texts ),
			self::host( self::API_HOSTS['test'], 'Authorize.Net (sandbox)', 'https://apitest.authorize.net/*', $texts ),
		);
	}

	/**
	 * Builds one declared host.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $id       The host's id.
	 * @param string                $service  The service's name.
	 * @param string                $endpoint The address pattern.
	 * @param array<string, string> $texts    What it is for, what it is sent and when.
	 * @return OutboundHost The host.
	 */
	private static function host( string $id, string $service, string $endpoint, array $texts ): OutboundHost {
		return new OutboundHost(
			id: $id,
			service: $service,
			purpose: $texts['purpose'],
			endpoint: $endpoint,
			dataSent: $texts['dataSent'],
			sentWhen: $texts['sentWhen'],
			termsUrl: 'https://www.authorize.net/about-us/terms.html',
			privacyUrl: 'https://www.visa.com/privacy',
			timeoutSeconds: 30
		);
	}
}
