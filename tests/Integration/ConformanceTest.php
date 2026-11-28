<?php
/**
 * Tests the gateway against SEOCart's payment gateway conformance suite
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Integration;

use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\Tests\Conformance\Payment\GatewayConformanceCase;

// SEOCart's integration bootstrap autoloads this plugin's src/ alone: the suite's declarations of Authorize.Net are loaded by their path.
require_once __DIR__ . '/AuthorizeNetSuiteDeclarations.php';

/**
 * Holds the gateway this plugin registers to every rule of SEOCart's payment gateway conformance suite, replaying Authorize.Net's answers from tests/tapes.
 *
 * `sh ../seocart/bin/ci/extension.sh conformance . payments` runs it; a plain run of the
 * integration suite leaves it out. The tapes are Authorize.Net's sandbox, recorded with
 * SEOCART_TAPE=record, SEOCART_TAPE_SETTINGS naming a file of the test mode's settings readable by
 * its owner alone, and a fresh SEOCART_TAPE_NONCE each time, as Authorize.Net refuses a second
 * authorization or refund of the same invoice number inside its duplicate window. While recording,
 * each placement is paid with a nonce Accept.js makes in a browser (Node and a Chromium,
 * SEOCART_LIVE_BROWSER naming one where Playwright has none of its own). The webhook deliveries are
 * the fixtures in tests/fixtures/authorize-net/webhooks.
 *
 * What the suite is told of Authorize.Net is AuthorizeNetSuiteDeclarations, which the live tests
 * use too.
 *
 * @since 0.1.0
 * @since 0.2.0 Pays with Accept's nonces, and reads the delivery fixtures.
 */
final class ConformanceTest extends GatewayConformanceCase {

	use AuthorizeNetSuiteDeclarations;

	/**
	 * Returns the id the plugin registers the gateway under.
	 *
	 * @since 0.1.0
	 *
	 * @return string The gateway's id.
	 */
	protected function gatewayId(): string {
		return Gateway::ID;
	}

	/**
	 * Returns the directory of the provider's recorded answers.
	 *
	 * @since 0.1.0
	 *
	 * @return string The directory.
	 */
	protected function tapes(): string {
		return dirname( __DIR__ ) . '/tapes';
	}
}
