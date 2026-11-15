<?php
/**
 * FakeContext: what SEOCart gives the gateway, for unit tests
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support;

use SEOCart\Contracts\ExtensionContext;
use SEOCart\Contracts\HttpClient;
use SEOCart\Contracts\Logger;
use SEOCart\Contracts\Payment\CredentialUnavailable;
use SEOCart\Contracts\Payment\GatewaySettings;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\PaymentGateway;
use SEOCart\Support\Clock;
use SEOCart\Tests\Support\Doubles\FrozenClock;

/**
 * The context a unit test builds the gateway with: the fake Authorize.Net, a recording logger, a frozen clock and settings per mode.
 *
 * The settings hold a fake login id, transaction key, client key and Signature Key for each mode,
 * which a test may replace; every credential read is counted by mode and name, and so is every
 * read of a setting.
 *
 * @since 0.2.0
 */
final class FakeContext implements ExtensionContext {

	/**
	 * The fake transaction key of the test mode.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const TEST_KEY = 'UnitTestKeyOfTestMode';

	/**
	 * The fake transaction key of the live mode.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const LIVE_KEY = 'UnitTestKeyOfLiveMode';

	/**
	 * The fake Signature Key of the test mode, 128 hexadecimal digits as Authorize.Net's are.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const TEST_SIGNATURE_KEY = '7E3C1F0A9B8D6E5F4A3B2C1D0E9F8A7B6C5D4E3F2A1B0C9D8E7F6A5B4C3D2E1F0A9B8C7D6E5F4A3B2C1D0E9F8A7B6C5D4E3F2A1B0C9D8E7F6A5B4C3D2E1F0A9B';

	/**
	 * The fake Authorize.Net.
	 *
	 * @since 0.2.0
	 *
	 * @var FakeAuthorizeNet
	 */
	public FakeAuthorizeNet $anet;

	/**
	 * The logger.
	 *
	 * @since 0.2.0
	 *
	 * @var RecordingLogger
	 */
	public RecordingLogger $log;

	/**
	 * The clock.
	 *
	 * @since 0.2.0
	 *
	 * @var FrozenClock
	 */
	public FrozenClock $clock;

	/**
	 * The settings of each mode, by mode and then name: values and credentials alike.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, array<string, string>>
	 */
	public array $settings;

	/**
	 * Every setting read, values and credentials alike, as `mode/name`, in order.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public array $reads = array();

	/**
	 * Every credential read, as `mode/name`, in order.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public array $secretReads = array();

	/**
	 * Builds the context, with the clock at a fixed instant.
	 *
	 * @since 0.2.0
	 */
	public function __construct() {
		$this->anet     = new FakeAuthorizeNet();
		$this->log      = new RecordingLogger();
		$this->clock    = new FrozenClock( new \DateTimeImmutable( '2026-11-15 12:00:00', new \DateTimeZone( 'UTC' ) ) );
		$this->settings = array(
			'test' => array(
				'api_login_id'    => 'UnitTestLogin',
				'transaction_key' => self::TEST_KEY,
				'client_key'      => 'UnitTestPublicClientKeyOfTheTestMode',
				'webhook_secret'  => self::TEST_SIGNATURE_KEY,
				'account_country' => 'US',
			),
			'live' => array(
				'api_login_id'    => 'UnitLiveLogin',
				'transaction_key' => self::LIVE_KEY,
				'client_key'      => 'UnitTestPublicClientKeyOfTheLiveMode',
				'webhook_secret'  => strtolower( self::TEST_SIGNATURE_KEY ) . 'live',
				'account_country' => 'US',
			),
		);
	}

	/**
	 * Returns the extension's id.
	 *
	 * @since 0.2.0
	 *
	 * @return string `authorize_net`.
	 */
	public function extensionId(): string {
		return 'authorize_net';
	}

	/**
	 * Returns the contract version.
	 *
	 * @since 0.2.0
	 *
	 * @return string PaymentGateway::CONTRACT_VERSION.
	 */
	public function contractVersion(): string {
		return PaymentGateway::CONTRACT_VERSION;
	}

	/**
	 * Returns the recording logger.
	 *
	 * @since 0.2.0
	 *
	 * @return Logger The logger.
	 */
	public function logger(): Logger {
		return $this->log;
	}

	/**
	 * Returns the frozen clock.
	 *
	 * @since 0.2.0
	 *
	 * @return Clock The clock.
	 */
	public function clock(): Clock {
		return $this->clock;
	}

	/**
	 * Returns the fake Authorize.Net.
	 *
	 * @since 0.2.0
	 *
	 * @return HttpClient The client.
	 */
	public function http(): HttpClient {
		return $this->anet;
	}

	/**
	 * Returns a mode's settings, read from this context when asked.
	 *
	 * @since 0.2.0
	 *
	 * @param Mode $mode The mode.
	 * @return GatewaySettings The settings.
	 */
	public function settings( Mode $mode ): GatewaySettings {
		$context = $this;

		return new class( $context, $mode ) implements GatewaySettings {

			/**
			 * Records which context and mode to read.
			 *
			 * @param FakeContext $context The context.
			 * @param Mode        $mode    The mode.
			 */
			public function __construct( private FakeContext $context, private Mode $mode ) {
			}

			/**
			 * Returns a setting, counting the read.
			 *
			 * @param string $name The name.
			 * @return string|null The value.
			 */
			public function value( string $name ): ?string {
				$this->context->reads[] = $this->mode->value . '/' . $name;

				return $this->context->settings[ $this->mode->value ][ $name ] ?? null;
			}

			/**
			 * Returns a credential, counting the read.
			 *
			 * @throws CredentialUnavailable When it is not set.
			 *
			 * @param string $name The name.
			 * @return string The credential.
			 */
			public function secret( string $name ): string {
				$this->context->reads[]       = $this->mode->value . '/' . $name;
				$this->context->secretReads[] = $this->mode->value . '/' . $name;

				return $this->context->settings[ $this->mode->value ][ $name ] ?? throw new CredentialUnavailable( CredentialUnavailable::MISSING, $name );
			}
		};
	}

	/**
	 * Returns the credential values of both modes, which no log line may hold.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The values.
	 */
	public function credentials(): array {
		$values = array();

		foreach ( $this->settings as $settings ) {
			$values[] = $settings['transaction_key'] ?? '';
			$values[] = $settings['webhook_secret'] ?? '';
		}

		return array_values( array_filter( $values ) );
	}
}
