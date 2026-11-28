<?php
/**
 * Replaces the sandbox account's public settings a recording wrote beside its tapes with fixed stand-ins
 *
 * Usage: php tests/Support/write-stand-ins.php tests/tapes
 *
 * A recording writes the test mode's non-secret settings to the tape directory's settings.json:
 * among them the sandbox account's API login ID, and the public client key the recording was
 * configured with, already a stand-in (AuthorizeNetSuiteDeclarations::recordingSettings()). Neither
 * account value is a secret, but neither is the repository's to publish, and no tape needs them: no
 * recorded body holds the login ID (merchantAuthentication.name is a placeholder) and no request
 * sends the client key. So both are written as the stand-ins of StandIns, and the replay configures
 * the gateway with those. Prints the settings' names it replaced, never a value.
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\SandboxContext;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\StandIns;
use SEOCart\Tests\Conformance\Payment\Tape;

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- a command-line script's report: the settings' names.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

// The unit tests' bootstrap: SEOCart's development autoloader and this plugin's src/ and tests/.
require dirname( __DIR__ ) . '/bootstrap.php';

// The tape writes its JSON with WordPress's encoder, which a command outside WordPress stands in for.
SandboxContext::withoutWordPress();

$seocart_gateway_for_authorize_net_stand_ins = array(
	Gateway::API_LOGIN_ID => StandIns::API_LOGIN_ID,
	Gateway::CLIENT_KEY   => StandIns::CLIENT_KEY,
);

$seocart_gateway_for_authorize_net_directory = (string) ( $argv[1] ?? '' );

if ( ! is_file( $seocart_gateway_for_authorize_net_directory . '/' . Tape::SETTINGS ) ) {
	fwrite( STDERR, "write-stand-ins: name a tape directory that holds a recording's settings.\n" );
	exit( 2 );
}

$seocart_gateway_for_authorize_net_tape     = new Tape( $seocart_gateway_for_authorize_net_directory );
$seocart_gateway_for_authorize_net_settings = $seocart_gateway_for_authorize_net_tape->settings();
$seocart_gateway_for_authorize_net_replaced = array_keys( array_intersect_key( $seocart_gateway_for_authorize_net_stand_ins, $seocart_gateway_for_authorize_net_settings ) );

$seocart_gateway_for_authorize_net_tape->writeSettings( $seocart_gateway_for_authorize_net_stand_ins + $seocart_gateway_for_authorize_net_settings );

printf( "write-stand-ins: %s written as stand-ins (%s replaced).\n", implode( ', ', array_keys( $seocart_gateway_for_authorize_net_stand_ins ) ), array() === $seocart_gateway_for_authorize_net_replaced ? 'none' : implode( ', ', $seocart_gateway_for_authorize_net_replaced ) );
