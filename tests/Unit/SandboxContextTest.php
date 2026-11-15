<?php
/**
 * Tests the context the sandbox commands build the gateway's classes with
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\Contracts\OutboundRequest;
use SEOCart\Contracts\Payment\CredentialUnavailable;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\SandboxContext;

/**
 * A command reads its settings from a file no one but its owner can read, holds settings for test
 * mode alone, and sends to the sandbox's host alone: a request for the live host is refused before
 * anything is sent.
 *
 * Planted violation, shown red and removed: the address check removed from the client, the host's
 * id still checked, fails test_the_client_sends_to_the_sandbox_alone; the address that request names
 * is of no real host (`.invalid`), so the plant calls nothing.
 *
 * @since 0.2.0
 */
final class SandboxContextTest extends TestCase {

	/**
	 * Tests the settings file's checks.
	 *
	 * @since 0.2.0
	 */
	public function test_the_settings_file_is_its_owners_alone(): void {
		$file = (string) tempnam( sys_get_temp_dir(), 'anet' );

		try {
			file_put_contents( $file, '{"api_login_id":"UnitTestLogin","transaction_key":"UnitTestKey00000"}' );
			chmod( $file, 0644 );

			try {
				SandboxContext::settingsOf( $file );
				$this->fail( 'A settings file others can read was read.' );
			} catch ( \RuntimeException $refused ) {
				$this->assertStringContainsString( 'chmod 600', $refused->getMessage() );
			}

			chmod( $file, 0600 );
			$this->assertSame( 'UnitTestLogin', SandboxContext::settingsOf( $file )['api_login_id'] );

			file_put_contents( $file, '{"api_login_id":12}' );
			$this->expectException( \RuntimeException::class );
			SandboxContext::settingsOf( $file );
		} finally {
			unlink( $file );
		}
	}

	/**
	 * Tests that live mode has no settings.
	 *
	 * @since 0.2.0
	 */
	public function test_live_mode_has_no_settings(): void {
		$context = new SandboxContext(
			array(
				'api_login_id'    => 'UnitTestLogin',
				'transaction_key' => 'UnitTestKey00000',
			)
		);

		$this->assertSame( 'UnitTestLogin', $context->settings( Mode::Test )->value( 'api_login_id' ) );
		$this->assertNull( $context->settings( Mode::Live )->value( 'api_login_id' ) );
		$this->expectException( CredentialUnavailable::class );
		$context->settings( Mode::Live )->secret( 'transaction_key' );
	}

	/**
	 * Tests that the client refuses the live host, before sending anything.
	 *
	 * @since 0.2.0
	 */
	public function test_the_client_sends_to_the_sandbox_alone(): void {
		$context = new SandboxContext( array() );

		foreach (
			array(
				new OutboundRequest( 'authorize-net-api-live', 'POST', 'https://api.authorize.net/xml/v1/request.api', array(), '{}' ),
				new OutboundRequest( 'authorize-net-api-sandbox', 'POST', 'https://api.authorize.net.invalid/xml/v1/request.api', array(), '{}' ),
				new OutboundRequest( 'authorize-net-api-live', 'POST', 'https://apitest.authorize.net/xml/v1/request.api', array(), '{}' ),
			) as $request
		) {
			try {
				$context->http()->send( $request );
				$this->fail( 'A request for ' . $request->url . ' was sent.' );
			} catch ( \LogicException $refused ) {
				$this->assertSame( 'A command calls Authorize.Net\'s sandbox alone.', $refused->getMessage() );
			}
		}

		$this->assertSame( array(), $context->answers );
	}
}
