<?php
/**
 * GatewayTestCase: a unit test of the gateway against the fake Authorize.Net
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use SEOCart\Contracts\Payment\BillingContact;
use SEOCart\Contracts\Payment\CaptureRequest;
use SEOCart\Contracts\Payment\GatewayRefund;
use SEOCart\Contracts\Payment\GatewayResult;
use SEOCart\Contracts\Payment\GatewayUnavailable;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\PaymentQuery;
use SEOCart\Contracts\Payment\PaymentRequest;
use SEOCart\Contracts\Payment\VoidRequest;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;

/**
 * Builds the gateway on a fake context for each test and, after each, scans everything it logged and every message it threw.
 *
 * The scan is the card-data and secrets rule applied to every test: a test of any operation fails
 * when the gateway handed its logger card details, the shopper's contact, a credential, the
 * payment token, or a piece of a body Authorize.Net sent. WordPress's functions the gateway calls
 * are stood in for: the translation functions return their text, and the JSON helper is PHP's own.
 *
 * @since 0.2.0
 */
abstract class GatewayTestCase extends TestCase {

	/**
	 * The intent the operation tests pay for.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const INTENT = '0199c0de-0000-7000-8000-00000000a001';

	/**
	 * The refund the refund tests give back.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND = '0199c0de-0000-7000-8000-00000000f001';

	/**
	 * Accept's opaque value the operation tests pay with: made up, of the shape Accept answers.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const NONCE = 'eyJjb2RlIjoidW5pdF90ZXN0X3N0YW5kX2luIiwidG9rZW4iOiJzdGFuZC1pbiJ9';

	/**
	 * What the gateway is given.
	 *
	 * @since 0.2.0
	 *
	 * @var FakeContext
	 */
	protected FakeContext $context;

	/**
	 * The gateway.
	 *
	 * @since 0.2.0
	 *
	 * @var Gateway
	 */
	protected Gateway $gateway;

	/**
	 * The messages of the exceptions the gateway threw in this test.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	protected array $thrown = array();

	/**
	 * Values of this test no line may hold beside the credentials, such as a payment token or a contact's name.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	protected array $unwritable = array();

	/**
	 * Builds the context and the gateway, and stands in for WordPress's functions.
	 *
	 * @since 0.2.0
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data, int $flags = 0 ): string|false => json_encode( $data, $flags ) );

		$this->context = new FakeContext();
		$this->gateway = new Gateway( $this->context );
	}

	/**
	 * Scans what the gateway wrote and threw, then tears Brain Monkey down.
	 *
	 * @since 0.2.0
	 */
	protected function tearDown(): void {
		$findings = LogScan::findings( $this->written(), array_merge( $this->context->credentials(), $this->unwritable ), $this->context->anet->served );

		Monkey\tearDown();
		parent::tearDown();

		$this->assertSame( array(), $findings, 'The gateway logged or threw what it must never write.' );
	}

	/**
	 * Runs a call that must throw GatewayUnavailable, and returns the exception.
	 *
	 * @since 0.2.0
	 *
	 * @param \Closure $call The call.
	 * @return GatewayUnavailable The exception.
	 */
	protected function unavailable( \Closure $call ): GatewayUnavailable {
		try {
			$call();
		} catch ( GatewayUnavailable $unavailable ) {
			$this->thrown[] = $unavailable->getMessage();

			return $unavailable;
		}

		$this->fail( 'The gateway answered where it had no answer to give.' );
	}

	/**
	 * Returns an amount in a currency.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $minor    The amount in minor units.
	 * @param string $currency Optional. The currency. Default USD.
	 * @return Money The amount.
	 */
	protected static function money( int $minor, string $currency = 'USD' ): Money {
		return Money::of( $minor, Currency::of( $currency ) );
	}

	/**
	 * Returns the shopper's billing contact the operation tests send, whose every value no line may hold.
	 *
	 * @since 0.2.0
	 *
	 * @return BillingContact The contact.
	 */
	protected function contact(): BillingContact {
		$contact          = new BillingContact( 'US', 'Augusta', 'Byron', 'Analytical Engines', '12 Babbage Row', 'Suite 4', 'Bellevue', 'WA', '98004' );
		$this->unwritable = array_values( array_unique( array_merge( $this->unwritable, array( 'Augusta', 'Byron', 'Analytical Engines', '12 Babbage Row', 'Bellevue', '98004', self::NONCE ) ) ) );

		return $contact;
	}

	/**
	 * Returns an authorization of the test intent.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $token Optional. The payment token. Default the test nonce's.
	 * @param int         $minor Optional. The amount in cents. Default 2000.
	 * @param Mode        $mode  Optional. The mode. Default test.
	 * @return PaymentRequest The request.
	 */
	protected function payment( ?string $token = 'accept:' . self::NONCE, int $minor = 2000, Mode $mode = Mode::Test ): PaymentRequest {
		return new PaymentRequest( self::INTENT, self::money( $minor ), $token, $mode, '0199c0de-0000-7000-8000-00000000b001', '1001', null, $this->contact() );
	}

	/**
	 * Returns a capture of the test intent.
	 *
	 * @since 0.2.0
	 *
	 * @param int         $minor   Optional. The amount in cents. Default 2000.
	 * @param string|null $transId Optional. The transaction SEOCart holds. Default Answers::TRANS_ID.
	 * @return CaptureRequest The request.
	 */
	protected static function captureOf( int $minor = 2000, ?string $transId = Answers::TRANS_ID ): CaptureRequest {
		return new CaptureRequest( self::INTENT, $transId, self::money( $minor ), Mode::Test );
	}

	/**
	 * Returns a void of the test intent.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $transId Optional. The transaction SEOCart holds. Default Answers::TRANS_ID.
	 * @return VoidRequest The request.
	 */
	protected static function voidOf( ?string $transId = Answers::TRANS_ID ): VoidRequest {
		return new VoidRequest( self::INTENT, $transId, self::money( 2000 ), Mode::Test, 'customer_request' );
	}

	/**
	 * Returns a refund of the test intent.
	 *
	 * @since 0.2.0
	 *
	 * @param int         $minor   Optional. The amount in cents. Default 2000, the whole.
	 * @param string|null $transId Optional. The transaction SEOCart holds. Default Answers::TRANS_ID.
	 * @return GatewayRefund The request.
	 */
	protected static function refundOf( int $minor = 2000, ?string $transId = Answers::TRANS_ID ): GatewayRefund {
		return new GatewayRefund( self::INTENT, $transId, self::money( $minor ), self::REFUND, Mode::Test );
	}

	/**
	 * Returns a status query of the test intent.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $transId The transaction SEOCart holds; null for none.
	 * @return PaymentQuery The query.
	 */
	protected static function queryOf( ?string $transId ): PaymentQuery {
		return new PaymentQuery( self::INTENT, $transId, self::money( 2000 ), Mode::Test );
	}

	/**
	 * Asserts a result's operation, outcome, amount, objects and code.
	 *
	 * @since 0.2.0
	 *
	 * @param array{string, string, int, string|null, string|null, string|null} $expected The operation, the outcome, the amount in cents, the object, the intent and the code.
	 * @param GatewayResult|null                                                $result   The result.
	 */
	protected function assertResult( array $expected, ?GatewayResult $result ): void {
		$this->assertNotNull( $result );
		$this->assertSame( $expected, array( $result->operation->value, $result->outcome->value, $result->amount->minorUnits(), $result->providerObjectId, $result->providerIntentId, $result->errorCode ) );
		$this->assertSame( array( 'authorize_net', self::INTENT, 'USD' ), array( $result->provider, $result->intentUuid, $result->amount->currency()->code() ) );
	}

	/**
	 * Returns everything the gateway wrote in this test: every log line and every message it threw, encoded.
	 *
	 * @since 0.2.0
	 *
	 * @return string The text.
	 */
	protected function written(): string {
		return (string) json_encode( array( $this->context->log->lines, $this->thrown ), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	/**
	 * Returns the mode the tests use.
	 *
	 * @since 0.2.0
	 *
	 * @return Mode Test.
	 */
	protected static function test(): Mode {
		return Mode::Test;
	}
}
