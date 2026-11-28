<?php
/**
 * Tests the gateway as SEOCart configures it and offers it, through SEOCart's own services
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Integration;

use SEOCart\Contracts\Payment\GatewayDescriptor;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\Payment\Application\Gateways;
use SEOCart\Payment\Infrastructure\Cli\GatewayCommand;
use SEOCart\Platform\Kernel\BootOption;
use SEOCart\Platform\Kernel\BootRecord;
use SEOCart\Platform\Kernel\Container;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;
use SEOCart\Tests\Support\KernelTestCase;
use SEOCart\Tests\Support\Payment\GatewayCommandRecorder;
use SEOCart\Tests\Support\Payment\GatewayKernel;
use SEOCart\Tests\Support\Payment\PaymentTestCase;

/**
 * Runs on SEOCart's integration bootstrap with this extension loaded, as WordPress loads it: SEOCart's
 * own registry registers the gateway through the main file's hook, and SEOCart's own
 * `wp seocart gateway configure` writes the settings from a file only its owner can read, with fake
 * values. Nothing reaches Authorize.Net: any request through WordPress's HTTP API fails the test.
 *
 * Before configure SEOCart does not offer the gateway; after it, it offers it in test mode in US
 * dollars for a United States account, up to the largest amount the gateway takes, and in no other
 * currency, and configure sent nothing. A transaction key longer than the 16 characters
 * Authorize.Net issues, and an account country the gateway is not certified for, are refused by
 * configure, with nothing written.
 *
 * @since 0.2.0
 */
final class ConfigureAndOfferTest extends PaymentTestCase {

	/**
	 * The production wiring, with the test's data keys.
	 *
	 * @since 0.2.0
	 *
	 * @var Container
	 */
	private Container $kernel;

	/**
	 * The settings files the test wrote.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * Every address a request was sent to.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private array $requested = array();

	/**
	 * Plants the boot record, builds the kernel and refuses every outbound request.
	 *
	 * @since 0.2.0
	 */
	public function set_up(): void {
		parent::set_up();

		GatewayKernel::deleteOptions();

		( new BootOption( $this->db, $this->reporter() ) )->mutate( static fn(): BootRecord => KernelTestCase::installedRecord() );

		$this->kernel = GatewayKernel::over( $this->db, $this->reporter(), $this->publisherOver( $this->db ) );

		add_filter( 'pre_http_request', array( $this, 'refuse' ), 5, 3 );
	}

	/**
	 * Deletes the files, the boot record and the gateway's document.
	 *
	 * @since 0.2.0
	 */
	public function tear_down(): void {
		global $wpdb;

		remove_filter( 'pre_http_request', array( $this, 'refuse' ), 5 );

		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}

		$wpdb->delete( $wpdb->options, array( 'option_name' => BootOption::NAME ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removes the record the test planted.
		GatewayKernel::deleteOptions();

		parent::tear_down();
	}

	/**
	 * Refuses an outbound request, and notes its address.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed  $pre  What the filter was given.
	 * @param mixed  $args The request's arguments.
	 * @param string $url  The address.
	 * @return \WP_Error The refusal.
	 */
	public function refuse( mixed $pre, mixed $args, string $url ): \WP_Error {
		unset( $pre, $args );

		$this->requested[] = $url;

		return new \WP_Error( 'http_request_failed', 'The test sends nothing.' );
	}

	/**
	 * Tests the offer before and after configure, and that configure sent nothing.
	 *
	 * @since 0.2.0
	 */
	public function test_the_gateway_is_offered_in_dollars_once_configured_and_not_before(): void {
		$gateways = $this->kernel->get( Gateways::class );

		$this->assertSame( array(), $gateways->refused(), 'SEOCart accepted the gateway.' );
		$this->assertContains( Gateway::ID, $gateways->ids() );
		$this->assertNull( $gateways->availableMode( Gateway::ID, Money::of( 1000, Currency::of( 'USD' ) ), 'US', 'storefront' ), 'Not offered before configure.' );

		$command = new GatewayCommandRecorder( $this->kernel );

		$this->assertSame( GatewayCommand::EXIT_OK, $this->configure( $command ), implode( "\n", $command->lines ) );
		$this->assertSame( array(), $this->requested, 'Configure sends Authorize.Net nothing: the merchant creates the webhook and pastes its Signature Key.' );
		$this->assertSame( 'IntegrationKey16', $gateways->context( Gateway::ID )->settings( Mode::Test )->secret( Gateway::TRANSACTION_KEY ) );

		$this->assertSame( Mode::Test, $gateways->availableMode( Gateway::ID, Money::of( 1000, Currency::of( 'USD' ) ), 'US', 'storefront' ), 'Offered in dollars after configure.' );
		$this->assertNull( $gateways->availableMode( Gateway::ID, Money::of( Gateway::MAXIMUM_MINOR + 1, Currency::of( 'USD' ) ), 'US', 'storefront' ), 'Not for more than the gateway takes.' );

		foreach ( array( 'GBP', 'EUR', 'JPY' ) as $code ) {
			$this->assertNull( $gateways->availableMode( Gateway::ID, Money::of( 1000, Currency::of( $code ) ), 'US', 'storefront' ), "Not offered in {$code}, which the matrix does not declare." );
		}
	}

	/**
	 * Returns settings configure refuses, by what is wrong with them.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{array<string, string>}> The settings given beside the usual ones.
	 */
	public function refusedSettings(): array {
		return array(
			'a transaction key of 17 characters' => array( array( Gateway::TRANSACTION_KEY => 'IntegrationKey17x' ) ),
			'an account country not certified'   => array( array( GatewayDescriptor::ACCOUNT_COUNTRY => 'GB' ) ),
			'an API login ID of 26 characters'   => array( array( Gateway::API_LOGIN_ID => str_repeat( 'L', 26 ) ) ),
		);
	}

	/**
	 * Tests settings configure refuses: nothing written, nothing sent.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider refusedSettings
	 *
	 * @param array<string, string> $values The settings given beside the usual ones.
	 */
	public function test_settings_authorize_net_never_issues_are_refused( array $values ): void {
		$command = new GatewayCommandRecorder( $this->kernel );

		$this->assertSame( GatewayCommand::EXIT_FAILED, $this->configure( $command, $values ), implode( "\n", $command->lines ) );
		$this->assertSame( array(), $this->requested );
		$this->assertSame( array(), GatewayKernel::storedDocument( Gateway::ID ) );
	}

	/**
	 * Runs configure for test mode as an administrator, from a file only its owner can read.
	 *
	 * @since 0.2.0
	 *
	 * @param GatewayCommandRecorder $command The command.
	 * @param array<string, string>  $values  Optional. Settings to give besides, or instead of, the usual ones. Default none.
	 * @return int The exit code.
	 */
	private function configure( GatewayCommandRecorder $command, array $values = array() ): int {
		$file = (string) wp_tempnam( 'seocart-authorize-net' );

		$this->files[] = $file;

		file_put_contents(
			$file,
			(string) wp_json_encode(
				$values + array(
					Gateway::API_LOGIN_ID              => 'IntegrationLogin',
					Gateway::TRANSACTION_KEY           => 'IntegrationKey16',
					Gateway::CLIENT_KEY                => 'IntegrationPublicClientKey',
					GatewayDescriptor::WEBHOOK_SECRET  => str_repeat( 'AB', 64 ),
					GatewayDescriptor::ACCOUNT_COUNTRY => 'US',
				)
			)
		);
		chmod( $file, 0600 );

		return $command->run(
			array( 'configure', Gateway::ID ),
			array(
				'mode'      => Mode::Test->value,
				'from-file' => $file,
			),
			$this->userWithRole( 'administrator' )->userId()
		);
	}
}
