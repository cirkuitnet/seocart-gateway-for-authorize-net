<?php
/**
 * Tests the readme's disclosure of the external services the gateway calls, and of the webhook's events
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use SEOCart\GatewayForAuthorizeNet\Island;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\GatewayTestCase;
use SEOCart\GatewayForAuthorizeNet\WebhookReader;
use SEOCart\Tools\Docs\ExternalServicesSection;

/**
 * The readme's External services section is SEOCart's generator's output over the hosts the gateway
 * declares, Authorize.Net's API live and in the sandbox, and over the checkout's Authorize.Net form's
 * one service, Authorize.Net's hosted payment form in each mode (Island::acceptScripts()), so what
 * WordPress.org's directory shows is what the gateway calls and what the shopper's browser reaches;
 * and the readme asks the merchant's webhook for every event the gateway reads, and no other.
 *
 * Planted violation, shown red and removed: the form's declarations left out of the section: the
 * test fails.
 *
 * @since 0.2.0
 */
final class ExternalServicesTest extends GatewayTestCase {

	/**
	 * Tests that the readme's section is the generator's output over the gateway's hosts and the Authorize.Net form's service.
	 *
	 * @since 0.2.0
	 */
	public function test_the_readme_discloses_the_declared_hosts(): void {
		$readme    = self::readme();
		$generator = new ExternalServicesSection( array( ...$this->gateway->describe()->hosts, ...Island::acceptScripts() ) );

		$this->assertSame( $generator->generate( $readme )->content, $readme, "readme.txt's External services section must read:\n\n" . $generator->render() );
	}

	/**
	 * Tests that the readme names every event the gateway reads, and no other.
	 *
	 * @since 0.2.0
	 */
	public function test_the_readme_asks_for_the_events_the_gateway_reads(): void {
		preg_match_all( '/net\.authorize\.[A-Za-z.]+[A-Za-z]/', self::readme(), $named );

		$this->assertEqualsCanonicalizing( array_keys( WebhookReader::EVENTS ), array_values( array_unique( $named[0] ) ) );
	}

	/**
	 * Returns the readme.
	 *
	 * @since 0.2.0
	 *
	 * @return string The readme.
	 */
	private static function readme(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
	}
}
