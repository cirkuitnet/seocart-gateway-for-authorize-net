<?php
/**
 * LiveAuthorizeNetCase: the plugin, built as the conformance suite builds it, with every request of the gateway sent to Authorize.Net's sandbox
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Integration\Live;

use SEOCart\Checkout\Domain\CheckoutError;
use SEOCart\Contracts\Payment\GatewayRefund;
use SEOCart\Contracts\Payment\GatewayResult;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\PaymentQuery;
use SEOCart\Contracts\Payment\PaymentRequest;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\PaymentTokens;
use SEOCart\GatewayForAuthorizeNet\Tests\Integration\AuthorizeNetSuiteDeclarations;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\AcceptTokens;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\RunTransactions;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Payment\Infrastructure\PaymentTables;
use SEOCart\Support\Currency;
use SEOCart\Support\Error\CodedException;
use SEOCart\Support\Money;
use SEOCart\Tests\Conformance\Payment\ConformanceHarness;
use SEOCart\Tests\Conformance\Payment\Exchange;
use SEOCart\Tests\Conformance\Payment\Live\LiveDeclaration;
use SEOCart\Tests\Conformance\Payment\Live\LiveRun;
use SEOCart\Tests\Conformance\Payment\RecordingTransport;

// SEOCart's integration bootstrap autoloads this plugin's src/ alone: the suite's declarations, the live tests' support and their own client are loaded by their path.
require_once dirname( __DIR__ ) . '/AuthorizeNetSuiteDeclarations.php';
require_once dirname( __DIR__, 2 ) . '/Support/Live/RunTransactions.php';
require_once dirname( __DIR__, 2 ) . '/Support/Live/SandboxContext.php';
require_once dirname( __DIR__, 2 ) . '/Support/RecordingLogger.php';
require_once __DIR__ . '/AuthorizeNetTestApi.php';

/**
 * The live tests' base: SEOCart's conformance harness recording against Authorize.Net's sandbox, a client of the tests' own for what they check at Authorize.Net, and Accept.js for each payment's token.
 *
 * Every request the gateway sends goes to the sandbox through SEOCart's own client and the
 * recording transport, which writes its tapes to a directory of the run's own, never kept. Each
 * test begins a scenario of its own, so the store's ids are seeded by the test and the run's nonce,
 * which SEOCart's live step makes fresh for every run: a placement's intent, and with it its
 * invoice number, is new in every run, so Authorize.Net never refuses it as a duplicate of an
 * earlier run's, whose card, amount and address are the same. Every transaction a test makes goes
 * on the run list, so the job's clean-up voids what it left unsettled, unless the test leaves it to
 * settle on purpose. A live test never skips: without the recording's settings or a nonce it
 * fails, saying how it runs.
 *
 * @since 0.2.0
 */
abstract class LiveAuthorizeNetCase extends ConformanceHarness {

	use AuthorizeNetSuiteDeclarations;

	/**
	 * How long a test waits, at most, for a transaction to be listed among the unsettled ones, in seconds.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	protected const LISTING_WAIT = 120;

	/**
	 * The run's tape directory.
	 *
	 * @since 0.2.0
	 *
	 * @var string|null
	 */
	private static ?string $tapes = null;

	/**
	 * The test's own requests to Authorize.Net.
	 *
	 * @since 0.2.0
	 *
	 * @var AuthorizeNetTestApi
	 */
	protected AuthorizeNetTestApi $anet;

	/**
	 * Returns the id the plugin registers the gateway under.
	 *
	 * @since 0.2.0
	 *
	 * @return string The gateway's id.
	 */
	protected function gatewayId(): string {
		return Gateway::ID;
	}

	/**
	 * Returns this run's tape directory: a fresh one under the system's temporary directory, readable by its owner alone, never kept.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException When the directory cannot be made.
	 *
	 * @return string The directory.
	 */
	protected function tapes(): string {
		if ( null === self::$tapes ) {
			$directory = sys_get_temp_dir() . '/authorize-net-live-' . bin2hex( random_bytes( 8 ) );

			if ( ! mkdir( $directory, 0700 ) ) {
				throw new \RuntimeException( 'The live tests could not make their tape directory.' );
			}

			self::$tapes = $directory;
		}

		return self::$tapes;
	}

	/**
	 * Refuses to run without the recording's settings and a nonce, then builds the plugin with every request of the gateway sent to Authorize.Net's sandbox, and begins the test's scenario.
	 *
	 * The scenario's ids are seeded by the test and the run's nonce (begin()). Seeded by the
	 * class's name alone, as the harness seeds them until a scenario begins, every run would
	 * place its order under the same intent, and so the same invoice number, and Authorize.Net
	 * refuses a payment of the same card, amount, address and invoice number as a duplicate for
	 * up to the eight hours of its window, after a declined one too (reason 11).
	 *
	 * @since 0.2.0
	 */
	public function set_up(): void {
		if ( RecordingTransport::RECORD !== getenv( RecordingTransport::ENVIRONMENT ) ) {
			self::fail( sprintf( 'The live tests send every request to Authorize.Net\'s sandbox: run them with %1$s=%2$s and the sandbox\'s settings in a file %3$s names, as bin/ci/authorize-net-sandbox.sh does.', RecordingTransport::ENVIRONMENT, RecordingTransport::RECORD, ConformanceHarness::SETTINGS_FILE ) );
		}

		if ( '' === $this->recordingNonce() ) {
			self::fail( sprintf( 'The live tests seed the store\'s ids with the run\'s nonce, so that no run sends Authorize.Net a payment an earlier run sent, which it would refuse as a duplicate: run them with a nonce never used before in %s, as SEOCart\'s live step does.', ConformanceHarness::NONCE ) );
		}

		$this->anet = AuthorizeNetTestApi::fromSettingsFile( (string) getenv( ConformanceHarness::SETTINGS_FILE ) );

		LiveRun::file( LiveRun::RUN_LIST );
		LiveRun::file( LiveRun::REPORT );

		parent::set_up();

		$this->begin( static::class . '::' . $this->getName( false ) );
	}

	/**
	 * Returns the plugin's declaration of its live workflow.
	 *
	 * @since 0.2.0
	 *
	 * @return LiveDeclaration The declaration.
	 */
	protected static function declaration(): LiveDeclaration {
		return LiveDeclaration::load( dirname( __DIR__, 3 ) );
	}

	/**
	 * Returns a fresh payment token of Authorize.Net's test card, made by Accept.js in a browser.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $postcode Optional. The billing postcode the sandbox is given; null for the contact's. Default null.
	 * @return string The token.
	 */
	protected function freshToken( ?string $postcode = null ): string {
		$settings = $this->sandboxSettings();
		$nonce    = AcceptTokens::mint( (string) ( $settings[ Gateway::API_LOGIN_ID ] ?? '' ), (string) ( $settings[ Gateway::CLIENT_KEY ] ?? '' ) );

		return PaymentTokens::PREFIX . $nonce . ( null === $postcode ? '' : ';zip=' . $postcode );
	}

	/**
	 * Returns an authorization request of a fresh intent, in dollars, for an order number.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $cents       The amount.
	 * @param string $token       The payment token.
	 * @param string $orderNumber Optional. The order's number. Default RunTransactions::LIVE.
	 * @param string $currency    Optional. The currency. Default USD.
	 * @return PaymentRequest The request.
	 */
	protected static function authorization( int $cents, string $token, string $orderNumber = RunTransactions::LIVE, string $currency = 'USD' ): PaymentRequest {
		return new PaymentRequest( self::uuid(), Money::of( $cents, Currency::of( $currency ) ), $token, Mode::Test, self::uuid(), $orderNumber );
	}

	/**
	 * Asks the gateway for an authorization, and puts the transaction it made, if any, on the run list.
	 *
	 * @since 0.2.0
	 *
	 * @param PaymentRequest $request The authorization.
	 * @param bool           $listed  Optional. Whether the transaction goes on the run list, for the clean-up to void. Default true.
	 * @return GatewayResult The result.
	 */
	protected function authorizeLive( PaymentRequest $request, bool $listed = true ): GatewayResult {
		$sentBefore = count( $this->transport->exchanges() );

		try {
			return $this->gateway()->authorize( $request );
		} finally {
			if ( $listed ) {
				$this->listMade( $sentBefore );
			}
		}
	}

	/**
	 * Asks the gateway for a refund, and puts the refund transaction it made, if any, on the run list.
	 *
	 * @since 0.2.0
	 *
	 * @param GatewayRefund $refund The refund.
	 * @return GatewayResult The result.
	 */
	protected function refundLive( GatewayRefund $refund ): GatewayResult {
		$sentBefore = count( $this->transport->exchanges() );

		try {
			return $this->gateway()->refund( $refund );
		} finally {
			$this->listMade( $sentBefore );
		}
	}

	/**
	 * Places an order of one unit paid through Authorize.Net, as a shopper places it, and puts the transaction Authorize.Net made on the run list.
	 *
	 * @since 0.2.0
	 *
	 * @param string $token The payment token.
	 * @return array{order_uuid: string, order_id: int, intent_uuid: string, outcome: string} The placement.
	 *
	 * @throws CodedException When the placement is refused for another reason than a decline.
	 */
	protected function placeLive( string $token ): array {
		$variant = $this->sellable( 10, self::PRICE );
		$cart    = $this->startCart( array( $variant => 1 ) );

		$this->writeCheckout( $cart->version, Gateway::ID );

		$sentBefore = count( $this->transport->exchanges() );

		try {
			$answer = $this->freshPlacement()->place( $this->placeInput( 'live-' . $variant, $token ), self::guest() );
		} catch ( CodedException $declined ) {
			if ( CheckoutError::PaymentDeclined !== $declined->errorCode() ) {
				throw $declined;
			}

			$answer = array(
				'order_uuid' => (string) ( $declined->details()['order_uuid'] ?? '' ),
				'outcome'    => 'declined',
			);
		} finally {
			$this->listMade( $sentBefore );
		}

		$orderId = (int) $this->db->fetchValue( 'SELECT id FROM %i WHERE uuid = %s', $this->table( OrderTables::ORDERS ), (string) $answer['order_uuid'] );

		return array(
			'order_uuid'  => (string) $answer['order_uuid'],
			'order_id'    => $orderId,
			'intent_uuid' => (string) $this->db->fetchValue( 'SELECT uuid FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT 1', $this->table( PaymentTables::INTENTS ), $orderId ),
			'outcome'     => (string) $answer['outcome'],
		);
	}

	/**
	 * Asks the gateway where a payment stands until the answer is no longer `not_found`, as a transaction is listed among the unsettled ones some seconds after it is made.
	 *
	 * @since 0.2.0
	 *
	 * @param PaymentQuery $query The query.
	 * @return array{GatewayResult|null, int} The last answer, and the seconds waited.
	 */
	protected function queryUntilListed( PaymentQuery $query ): array {
		$started = time();

		do {
			$answer = $this->gateway()->query( $query );

			if ( null === $answer || 'not_found' !== $answer->errorCode ) {
				break;
			}

			sleep( 5 );
		} while ( time() - $started < self::LISTING_WAIT );

		return array( $answer, time() - $started );
	}

	/**
	 * Says a value in a failure message, withheld when it is shaped like a credential or a card number.
	 *
	 * @since 0.2.0
	 *
	 * @param string $value The value.
	 * @return string The value as a message may show it.
	 */
	protected static function shown( string $value ): string {
		return self::declaration()->guard()->shown( $value );
	}

	/**
	 * Returns a version 4 uuid, for a store reference the live tests make themselves.
	 *
	 * @since 0.2.0
	 *
	 * @return string The uuid.
	 */
	protected static function uuid(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ord( $bytes[6] ) & 0x0f | 0x40 );
		$bytes[8] = chr( ord( $bytes[8] ) & 0x3f | 0x80 );

		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

	/**
	 * Puts on the run list the transactions the requests sent since a point made.
	 *
	 * @since 0.2.0
	 *
	 * @param int $sentBefore How many exchanges the transport held before.
	 */
	private function listMade( int $sentBefore ): void {
		$made = RunTransactions::createdBy( array_map( static fn( Exchange $exchange ): array => $exchange->toTape(), array_slice( $this->transport->exchanges(), $sentBefore ) ) );

		foreach ( $made as $transId => $uuid ) {
			LiveRun::append( LiveRun::RUN_LIST, LiveRun::line( (string) $transId, $uuid ) );
		}
	}
}
