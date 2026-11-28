<?php
/**
 * What the payment conformance suite is told of Authorize.Net, shared by the suite's test and the live tests
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Integration;

use SEOCart\Contracts\Payment\Mode;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetApi;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetCodes;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\PaymentTokens;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\AcceptTokens;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\StandIns;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\TestDeliveries;
use SEOCart\GatewayForAuthorizeNet\WebhookSignature;
use SEOCart\Tests\Conformance\Payment\NotProducible;
use SEOCart\Tests\Conformance\Payment\Rule;
use SEOCart\Tests\Conformance\Payment\Scenario;
use SEOCart\Tests\Conformance\Payment\Tape;

// SEOCart's integration bootstrap autoloads this plugin's src/ alone: what the declarations need of the plugin's tests is loaded by its path.
require_once dirname( __DIR__ ) . '/Support/AcceptTokens.php';
require_once dirname( __DIR__ ) . '/Support/StandIns.php';
require_once dirname( __DIR__ ) . '/Support/TestDeliveries.php';

/**
 * Tells SEOCart's conformance harness what it needs to know of Authorize.Net: the payment token of each scenario, how its API reads and names a payment, how a delivery is signed, and what of its answers is public.
 *
 * The suite's test (ConformanceTest), which replays tests/tapes, and the live tests, which send
 * every request to Authorize.Net's sandbox, both use it, so the two read Authorize.Net by the same
 * declarations. Each declaration rests on Authorize.Net's API reference
 * (https://developer.authorize.net/api/reference/) and on the exchanges the sandbox answered, which
 * the tapes keep: its docblock says which.
 *
 * A card is typed only into Authorize.Net's own script in a browser, which hands back a nonce that
 * is valid once and for minutes, so no constant can be a token: while recording, each placement is
 * paid with a nonce Accept.js makes of Authorize.Net's published test card just before it
 * (tests/browser/tokenize-card.mjs); a replay pays with the stand-ins of tokens(), and the tape keeps
 * neither, as the request's opaque value is a placeholder (providerSecrets()).
 *
 * @since 0.2.0
 */
trait AuthorizeNetSuiteDeclarations {

	/**
	 * The opaque value of the replay's payment tokens: of Accept's shape, and none Authorize.Net ever issued.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const STAND_IN_NONCE = 'Q29uZm9ybWFuY2VTdGFuZEluTm9uY2VPZkF1dGhvcml6ZU5ldEFjY2VwdA==';

	/**
	 * The billing postcode the sandbox declines a payment for.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const DECLINE_POSTCODE = '46282';

	/**
	 * The delivery fixtures the suite reads, by delivery name: one the gateway reads as a result, one it ignores.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, string>
	 */
	private const DELIVERIES = array(
		'authorized' => TestDeliveries::AUTHORIZATION,
		'ignored'    => TestDeliveries::CUSTOMER,
	);

	/**
	 * Returns the payment token of each scenario, or why Authorize.Net's sandbox cannot produce it.
	 *
	 * The tokens are the replay's stand-ins; while recording, token() pays each placement with a
	 * fresh nonce instead. The decline is the sandbox's: a billing postcode of 46282 declines a card
	 * (the probe and the recorded decline answer response code 2, reason 2).
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string|NotProducible> By scenario.
	 */
	protected function tokens(): array {
		$shopper = new NotProducible( 'Authorize.Net asks nothing of a shopper: a card is authorized or declined at once, with no step for the shopper to take, as the gateway runs no 3-D Secure.' );

		return array(
			Scenario::Approve->value                 => PaymentTokens::PREFIX . self::STAND_IN_NONCE,
			Scenario::Decline->value                 => PaymentTokens::PREFIX . self::STAND_IN_NONCE . ';zip=' . self::DECLINE_POSTCODE,
			Scenario::RequiresAction->value          => $shopper,
			Scenario::RequiresActionCompleted->value => $shopper,
			Scenario::Expires->value                 => new NotProducible( 'An authorization is decided at once, and one Authorize.Net holds for review ends by a person or after days, so none expires in a run.' ),
			Scenario::Pending->value                 => new NotProducible( 'A payment is held for review only by a fraud filter the merchant sets in the Merchant Interface, which the sandbox account the tapes were recorded with has none of.' ),
		);
	}

	/**
	 * Returns the payment token of a scenario: while recording, a fresh nonce of Authorize.Net's test card for each placement; otherwise the stand-in of tokens().
	 *
	 * A nonce is spent by the authorization it pays for and lives minutes, so each placement of a
	 * recording asks Accept.js for one (AcceptTokens), with the recording's public API login ID and
	 * client key; the card number never reaches PHP.
	 *
	 * @since 0.2.0
	 *
	 * @param Rule     $rule     The rule.
	 * @param Scenario $scenario The scenario.
	 * @return string The token.
	 */
	protected function token( Rule $rule, Scenario $scenario ): string {
		$token = parent::token( $rule, $scenario );

		if ( ! $this->transport->records() || ! str_starts_with( $token, PaymentTokens::PREFIX . self::STAND_IN_NONCE ) ) {
			return $token;
		}

		$settings = $this->sandboxSettings();
		$nonce    = AcceptTokens::mint( (string) ( $settings[ Gateway::API_LOGIN_ID ] ?? '' ), (string) ( $settings[ Gateway::CLIENT_KEY ] ?? '' ) );

		return str_replace( self::STAND_IN_NONCE, $nonce, $token );
	}

	/**
	 * Returns the settings a recording configures the gateway with: the settings file's, the public client key aside, whose stand-in it takes (StandIns::CLIENT_KEY).
	 *
	 * No request the gateway sends carries the client key, which only Accept.js in the browser is
	 * given, and SEOCart's tape scanner refuses the account's key in a tape's settings, as a field
	 * named `client_key` reads as a credential's to it.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, int|string> The settings by name.
	 */
	protected function recordingSettings(): array {
		return array( Gateway::CLIENT_KEY => StandIns::CLIENT_KEY ) + $this->sandboxSettings();
	}

	/**
	 * Returns the sandbox account's settings as the settings file holds them, its public client key included, for Accept.js and the live tests' checks of the account.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, int|string> The settings by name.
	 */
	protected function sandboxSettings(): array {
		return parent::recordingSettings();
	}

	/**
	 * Returns the two requests with which the gateway only reads, though Authorize.Net takes every request as a POST to one path.
	 *
	 * Authorize.Net's API reference names each request by the one key of its JSON body, all sent as
	 * `POST /xml/v1/request.api`: `getTransactionDetailsRequest` returns one transaction and
	 * `getUnsettledTransactionListRequest` a page of the unsettled ones (the Transaction Reporting
	 * calls), and neither changes a transaction. The gateway's reads carry the transaction's id, or
	 * the page's sorting and paging, and no key and no amount (RequestBodies::details(),
	 * RequestBodies::unsettled()); the recorded reads show it.
	 *
	 * @since 0.2.0
	 *
	 * @return array<int, array<string, string>> The reads.
	 *
	 * @phpstan-return list<array{method: string, path: string, body_key: string}>
	 */
	protected function readRequests(): array {
		return array_map(
			static fn( string $request ): array => array(
				'method'   => 'POST',
				'path'     => '/' . AuthorizeNetApi::PATH,
				'body_key' => $request,
			),
			array( 'getTransactionDetailsRequest', 'getUnsettledTransactionListRequest' )
		);
	}

	/**
	 * Tells the suite that a payment is one transaction at Authorize.Net, which its capture and its void change and answer by its own id.
	 *
	 * Authorize.Net's `priorAuthCaptureTransaction` and `voidTransaction` take the authorization's
	 * `refTransId` and change that transaction; the sandbox answered the probe's capture and void,
	 * and the recorded ones, with the authorization's own `transactionResponse.transId`, and a void
	 * of a captured payment, the refund of a payment not yet settled, likewise. The matrix declares
	 * no multi_capture: Authorize.Net takes one capture of a transaction.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True.
	 */
	protected function paymentIsOneObject(): bool {
		return true;
	}

	/**
	 * Returns the field of Authorize.Net's answers that names the transaction each is about: `transactionResponse.transId`, as every createTransactionRequest is answered.
	 *
	 * @since 0.2.0
	 *
	 * @return string The field.
	 */
	protected function objectIdField(): string {
		return 'transactionResponse.transId';
	}

	/**
	 * Tells the suite that Authorize.Net signs a delivery's body alone, with no time.
	 *
	 * Authorize.Net's Webhooks reference signs a notification with the HMAC-SHA512 of its body under
	 * the account's Signature Key, in the `X-ANET-Signature` header, and nothing else: the body's
	 * `eventDate` is when the event happened, and Authorize.Net sends a failed notification again
	 * for days. So the gateway refuses no delivery for its age (WebhookSignature), and the store's
	 * receipt refuses a replay. The fixtures' headers hold no time.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True.
	 */
	protected function deliveriesCarryNoSignedTime(): bool {
		return true;
	}

	/**
	 * Returns the transaction the authorization's delivery is about, which its payload names as `payload.id` and no uuid of the store's.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> The transaction's id, by the delivery's name.
	 */
	protected function deliveryPayments(): array {
		return array( 'authorized' => TestDeliveries::AUTHORIZATION_TRANS_ID );
	}

	/**
	 * Tells the suite that Authorize.Net refunds a part of a payment only once it has settled.
	 *
	 * Authorize.Net's `refundTransaction` refunds a settled transaction only, and `voidTransaction`
	 * cancels an unsettled one whole: the gateway gives back the whole of an unsettled capture by a
	 * void, and declines a part `refund_not_settled` with nothing sent (Gateway::refund()). No
	 * sandbox settles in the minutes a recording takes; the live workflow's `settled-refunds` part
	 * refunds parts of payments an earlier run left to settle.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True.
	 */
	protected function partialRefundsNeedSettlement(): bool {
		return true;
	}

	/**
	 * Signs a delivery as Authorize.Net does: `sha512=` and the upper-case hexadecimal HMAC-SHA512 of the raw body, under the secret as text.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, string> $headers The delivery's headers.
	 * @param string                $body    The raw body.
	 * @param string                $secret  The signing secret.
	 * @param \DateTimeImmutable    $at      When it is signed, which the signature does not cover.
	 * @return array<string, string> The headers, with the signature.
	 */
	protected function signDelivery( array $headers, string $body, #[\SensitiveParameter] string $secret, \DateTimeImmutable $at ): array {
		unset( $at );

		return TestDeliveries::headers( $body, $secret ) + $headers;
	}

	/**
	 * Returns the deliveries a recording writes to the tape: the two fixtures of tests/fixtures/authorize-net/webhooks, which the suite signs with its published secret.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array<string, mixed>> Each delivery (mode, signed_at, headers, body) by name.
	 */
	protected function freshDeliveries(): array {
		$deliveries = array();

		foreach ( self::DELIVERIES as $name => $fixture ) {
			$deliveries[ $name ] = array(
				'mode'      => Mode::Test->value,
				'signed_at' => TestDeliveries::SIGNED_AT,
				'headers'   => array( 'content-type' => 'application/json' ),
				'body'      => TestDeliveries::body( $fixture ),
			);
		}

		return $deliveries;
	}

	/**
	 * Returns a stand-in for a secret setting no recording holds: a transaction key's of the 16 characters Authorize.Net issues, which the settings refuse a longer one than.
	 *
	 * @since 0.2.0
	 *
	 * @param string $field The setting's name.
	 * @param Mode   $mode  The mode.
	 * @return string The stand-in.
	 */
	protected function placeholder( string $field, Mode $mode ): string {
		return 'conformance-' . $mode->value . ( Gateway::TRANSACTION_KEY === $field ? '' : '-' . str_replace( '_', '-', $field ) );
	}

	/**
	 * Returns what Authorize.Net's requests and answers carry that a tape keeps only as its placeholder.
	 *
	 * None of them is a secret a tape could leak twice, but each is a run the scrubber would take for
	 * an opaque token, or digits it would take for a card number: Accept's opaque value in an
	 * authorization (`opaqueData.dataValue`, spent and hundreds of characters); the API login ID in
	 * `merchantAuthentication.name`, so no tape holds the account's and a replay compares equal
	 * whatever stand-in the settings hold; an answer's transaction hashes (`transHash`,
	 * `transHashSha2`) and the card network's reference (`networkTransId`), none of which the gateway
	 * reads. The transaction key is a secret setting, scrubbed as one.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Each one's regular expression, by its placeholder's name.
	 */
	protected function providerSecrets(): array {
		return array(
			'opaque_data'       => '/"dataValue"\s*:\s*"\K[^"]+(?=")/',
			'api_login'         => '/"merchantAuthentication"\s*:\s*\{\s*"name"\s*:\s*"\K[^"]+(?=")/',
			'transaction_hash'  => '/"transHash(?:Sha2)?"\s*:\s*"\K[^"]+(?=")/',
			'network_reference' => '/"networkTransId"\s*:\s*"\K[^"]+(?=")/',
		);
	}

	/**
	 * Returns the field whose whole value is a public digest: a delivery's signature header, `sha512=` and 128 hexadecimal digits.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The fields' names.
	 */
	protected function publicDigestFields(): array {
		return array( WebhookSignature::HEADER );
	}

	/**
	 * Returns Authorize.Net's words a tape may hold and a log line may carry: every documented word the adapter knows (AuthorizeNetCodes::words()), and the run's public client key.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The words.
	 */
	protected function publicCodes(): array {
		return array_values( array_unique( array_merge( AuthorizeNetCodes::words(), $this->clientKeyOfRun() ) ) );
	}

	/**
	 * Returns the client key of the run, which a tape's settings keep: public by design, as Authorize.Net's script in the shopper's browser is given it.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The client key; none before the transport exists, or when no run names one.
	 */
	private function clientKeyOfRun(): array {
		if ( ! isset( $this->transport ) ) {
			return array();
		}

		$settings  = $this->transport->records() ? $this->recordingSettings() : ( new Tape( (string) $this->tapes() ) )->settings();
		$clientKey = $settings[ Gateway::CLIENT_KEY ] ?? null;

		return is_string( $clientKey ) && '' !== $clientKey ? array( $clientKey ) : array();
	}
}
