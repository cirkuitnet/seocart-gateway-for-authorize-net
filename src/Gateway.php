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
use SEOCart\Contracts\Payment\IdempotencyProfile;
use SEOCart\Contracts\Payment\MatrixRow;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\Operations;
use SEOCart\Contracts\Payment\PaymentGateway;
use SEOCart\Contracts\Payment\PaymentQuery;
use SEOCart\Contracts\Payment\PaymentRequest;
use SEOCart\Contracts\Payment\VoidRequest;
use SEOCart\Contracts\Payment\WebhookEnvelope;
use SEOCart\Contracts\Payment\WebhookReading;
use SEOCart\Support\Currency;
use SEOCart\Support\Schema\FieldSpec;
use SEOCart\Support\Schema\FieldType;
use SEOCart\Support\Schema\Privacy;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report a failed call to SEOCart's payment service; they are never HTML.

/**
 * The Authorize.Net payment gateway: cards through Authorize.Net with Accept, authorized first and captured later.
 *
 * @since 0.1.0
 * @since 0.2.0 Became the Authorize.Net adapter: it declares what Authorize.Net can do.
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
	 * Asks Authorize.Net to authorize an intent's amount.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException Always, until the operation is built.
	 *
	 * @param PaymentRequest $request The intent and the customer's payment token.
	 * @return GatewayResult Never returned.
	 */
	public function authorize( PaymentRequest $request ): GatewayResult {
		unset( $request );

		return $this->notBuilt( 'authorize' );
	}

	/**
	 * Asks Authorize.Net to capture an authorized intent.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException Always, until the operation is built.
	 *
	 * @param CaptureRequest $request The intent and the amount.
	 * @return GatewayResult Never returned.
	 */
	public function capture( CaptureRequest $request ): GatewayResult {
		unset( $request );

		return $this->notBuilt( 'capture' );
	}

	/**
	 * Asks Authorize.Net to cancel an authorization.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException Always, until the operation is built.
	 *
	 * @param VoidRequest $request The intent and why it is voided.
	 * @return GatewayResult Never returned.
	 */
	public function void( VoidRequest $request ): GatewayResult {
		unset( $request );

		return $this->notBuilt( 'void' );
	}

	/**
	 * Asks Authorize.Net to give back part or all of what an intent captured.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException Always, until the operation is built.
	 *
	 * @param GatewayRefund $request The refund.
	 * @return GatewayResult Never returned.
	 */
	public function refund( GatewayRefund $request ): GatewayResult {
		unset( $request );

		return $this->notBuilt( 'refund' );
	}

	/**
	 * Asks Authorize.Net what became of a refund.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException Always, until the operation is built.
	 *
	 * @param GatewayRefund $request The refund.
	 * @return GatewayResult|null Never returned.
	 */
	public function queryRefund( GatewayRefund $request ): ?GatewayResult {
		unset( $request );

		return $this->notBuilt( 'queryRefund' );
	}

	/**
	 * Asks Authorize.Net where an intent stands.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException Always, until the operation is built.
	 *
	 * @param PaymentQuery $query The intent.
	 * @return GatewayResult|null Never returned.
	 */
	public function query( PaymentQuery $query ): ?GatewayResult {
		unset( $query );

		return $this->notBuilt( 'query' );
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
	 * Refuses an operation the adapter has not built yet, and says so in SEOCart's log.
	 *
	 * @since 0.1.0
	 *
	 * @throws \LogicException Always.
	 *
	 * @param string $operation The operation's method.
	 * @return never
	 */
	private function notBuilt( string $operation ): never {
		$message = sprintf( 'The Authorize.Net adapter has not built %s() yet.', $operation );

		$this->context->logger()->error( 'adapter.not_built', $message );

		throw new \LogicException( $message );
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
				example: 'ExampleTransactionKey',
				max_length: 64,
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
