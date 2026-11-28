<?php
/**
 * SandboxContext: what SEOCart gives the gateway, for the commands that call Authorize.Net's sandbox
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support\Live;

use SEOCart\Contracts\ExtensionContext;
use SEOCart\Contracts\HttpClient;
use SEOCart\Contracts\Logger;
use SEOCart\Contracts\OutboundRequest;
use SEOCart\Contracts\OutboundResponse;
use SEOCart\Contracts\Payment\CredentialUnavailable;
use SEOCart\Contracts\Payment\GatewaySettings;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\PaymentGateway;
use SEOCart\Contracts\TransportFailure;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\RecordingLogger;
use SEOCart\Support\Clock;
use SEOCart\Support\SystemClock;

/**
 * The context the probe, the merchant details and the clean-up build the gateway's own classes with, outside WordPress.
 *
 * Owns one fact: how a command reaches Authorize.Net's sandbox, and nothing else. Its settings are
 * the test mode's, read from a settings file that no one but its owner can read (fromSettingsFile());
 * live mode has none, so nothing built on it can send a live request. Its HTTP client sends to the
 * sandbox's host alone, with PHP's curl, and refuses any other; its logger keeps every line, for a
 * command to print the codes of. The settings file is read once and its values are never printed.
 *
 * @since 0.2.0
 */
final class SandboxContext implements ExtensionContext {

	/**
	 * The logger.
	 *
	 * @since 0.2.0
	 *
	 * @var RecordingLogger
	 */
	public RecordingLogger $log;

	/**
	 * Every answer's body the sandbox sent, as it arrived, in order: for the probe, which reads what precedes the JSON.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public array $answers = array();

	/**
	 * The test mode's settings, by name.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, string>
	 */
	private array $settings;

	/**
	 * Builds the context on the test mode's settings.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, string> $settings The test mode's settings, by name.
	 */
	public function __construct( #[\SensitiveParameter] array $settings ) {
		$this->settings = $settings;
		$this->log      = new RecordingLogger();
	}

	/**
	 * Reads a settings file of the test mode: a JSON object, a regular file no one but its owner can read.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException When the file is missing, readable by others, or not a JSON object of text values.
	 *
	 * @param string $file The file.
	 * @return self The context.
	 */
	public static function fromSettingsFile( string $file ): self {
		return new self( self::settingsOf( $file ) );
	}

	/**
	 * Stands in for the two WordPress functions the gateway's classes call, for a command that runs without WordPress: its JSON encoder, PHP's own, and its translation, the text as it is.
	 *
	 * Inside WordPress, as in the live tests, WordPress's own are used and nothing is stood in for.
	 *
	 * @since 0.2.0
	 */
	public static function withoutWordPress(): void {
		if ( function_exists( 'wp_json_encode' ) ) {
			return;
		}

		\Brain\Monkey\setUp();
		\Brain\Monkey\Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data, int $flags = 0 ): string|false => json_encode( $data, $flags ) );
		\Brain\Monkey\Functions\when( '__' )->returnArg();
	}

	/**
	 * Reads a settings file of the test mode, checked as fromSettingsFile() checks it.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException When the file is missing, readable by others, or not a JSON object of text values.
	 *
	 * @param string $file The file.
	 * @return array<string, string> The settings, by name.
	 */
	public static function settingsOf( string $file ): array {
		if ( ! is_file( $file ) || is_link( $file ) || ! is_readable( $file ) ) {
			throw new \RuntimeException( 'The settings file is not a regular file this user can read.' );
		}

		if ( 0 !== ( fileperms( $file ) & 0077 ) ) {
			throw new \RuntimeException( 'The settings file is readable by others: make it readable by its owner alone (chmod 600).' );
		}

		$settings = json_decode( (string) file_get_contents( $file ), true );

		if ( ! is_array( $settings ) || array_filter( $settings, 'is_string' ) !== $settings ) {
			throw new \RuntimeException( 'The settings file is not a JSON object of the test mode\'s settings.' );
		}

		return $settings;
	}

	/**
	 * Returns the extension's id.
	 *
	 * @since 0.2.0
	 *
	 * @return string The gateway's id.
	 */
	public function extensionId(): string {
		return Gateway::ID;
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
	 * Returns the logger, which keeps every line.
	 *
	 * @since 0.2.0
	 *
	 * @return Logger The logger.
	 */
	public function logger(): Logger {
		return $this->log;
	}

	/**
	 * Returns the system's clock.
	 *
	 * @since 0.2.0
	 *
	 * @return Clock The clock.
	 */
	public function clock(): Clock {
		return new SystemClock();
	}

	/**
	 * Returns the client that sends to the sandbox's host alone.
	 *
	 * @since 0.2.0
	 *
	 * @return HttpClient The client.
	 */
	public function http(): HttpClient {
		return new class( $this ) implements HttpClient {

			/**
			 * Records the context the answers are kept in.
			 *
			 * @param SandboxContext $context The context.
			 */
			public function __construct( private SandboxContext $context ) {
			}

			/**
			 * Sends a request to the sandbox's API with curl; refuses any other address.
			 *
			 * @throws \LogicException  When the request is not for the sandbox's API.
			 * @throws TransportFailure When the sandbox could not be reached.
			 *
			 * @param OutboundRequest $request The request.
			 * @return OutboundResponse The answer.
			 */
			public function send( OutboundRequest $request ): OutboundResponse {
				if ( Gateway::apiHostId( Mode::Test ) !== $request->hostId || ! str_starts_with( $request->url, Gateway::apiBase( Mode::Test ) ) ) {
					throw new \LogicException( 'A command calls Authorize.Net\'s sandbox alone.' );
				}

				$headers = array();

				foreach ( $request->headers as $name => $value ) {
					$headers[] = $name . ': ' . $value;
				}

				// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_errno -- a command's own requests, outside WordPress, which is not loaded.
				$curl = curl_init( $request->url );

				if ( false === $curl ) {
					throw new TransportFailure( TransportFailure::CONNECT, 'apitest.authorize.net' );
				}

				curl_setopt_array(
					$curl,
					array(
						CURLOPT_CUSTOMREQUEST  => $request->method,
						CURLOPT_HTTPHEADER     => $headers,
						CURLOPT_RETURNTRANSFER => true,
						CURLOPT_FOLLOWLOCATION => false,
						CURLOPT_TIMEOUT        => 30,
						CURLOPT_SSL_VERIFYPEER => true,
						CURLOPT_SSL_VERIFYHOST => 2,
					)
				);

				// A body only for a request that has one: the Webhooks API's reads are GETs with none.
				if ( null !== $request->body ) {
					curl_setopt( $curl, CURLOPT_POSTFIELDS, $request->body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- as above.
				}

				$body   = curl_exec( $curl );
				$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
				$failed = curl_errno( $curl );
				// phpcs:enable

				if ( 0 !== $failed || ! is_string( $body ) ) {
					throw new TransportFailure( CURLE_OPERATION_TIMEDOUT === $failed ? TransportFailure::TIMEOUT : TransportFailure::CONNECT, 'apitest.authorize.net' );
				}

				$this->context->answers[] = $body;

				return new OutboundResponse( $status, array(), $body );
			}
		};
	}

	/**
	 * Returns the test mode's settings; live mode has none.
	 *
	 * @since 0.2.0
	 *
	 * @param Mode $mode The mode.
	 * @return GatewaySettings The settings.
	 */
	public function settings( Mode $mode ): GatewaySettings {
		$settings = Mode::Test === $mode ? $this->settings : array();

		return new class( $settings ) implements GatewaySettings {

			/**
			 * Records the settings.
			 *
			 * @param array<string, string> $settings The settings, by name.
			 */
			public function __construct( #[\SensitiveParameter] private array $settings ) {
			}

			/**
			 * Returns a setting.
			 *
			 * @param string $name The name.
			 * @return string|null The value.
			 */
			public function value( string $name ): ?string {
				return $this->settings[ $name ] ?? null;
			}

			/**
			 * Returns a credential.
			 *
			 * @throws CredentialUnavailable When it is not set.
			 *
			 * @param string $name The name.
			 * @return string The credential.
			 */
			public function secret( string $name ): string {
				$value = $this->settings[ $name ] ?? '';

				return '' !== $value ? $value : throw new CredentialUnavailable( CredentialUnavailable::MISSING, $name );
			}
		};
	}
}
