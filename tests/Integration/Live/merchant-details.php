<?php
/**
 * Says what the sandbox account is: its currencies, whether it is in Test Mode, and whether it has a public client key
 *
 * Usage: php merchant-details.php <settings file> [--write-client-key]
 *
 * Asks Authorize.Net's sandbox for the account's details with the settings file's API login ID and
 * transaction key, and prints the request's codes, the account's currencies, whether it is in Test
 * Mode, and the length of its public client key and whether the file's is the same: never a value of
 * the file or of the key. With --write-client-key, a file whose client key is empty takes the
 * account's, written in its place; nothing else of the file changes, it stays readable by its owner
 * alone, and only the key's length is printed. Exits 1 when the request failed, the account is in
 * Test Mode or does not process US dollars, or it has no public client key.
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

use SEOCart\GatewayForAuthorizeNet\Fields;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\Tests\Integration\Live\AuthorizeNetTestApi;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\SandboxContext;

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

// The unit tests' bootstrap: SEOCart's development autoloader and this plugin's src/ and tests/.
require dirname( __DIR__, 2 ) . '/bootstrap.php';

$seocart_gateway_for_authorize_net_file  = (string) ( $argv[1] ?? '' );
$seocart_gateway_for_authorize_net_write = in_array( '--write-client-key', $argv, true );

try {
	$seocart_gateway_for_authorize_net_settings = SandboxContext::settingsOf( $seocart_gateway_for_authorize_net_file );
} catch ( \RuntimeException $seocart_gateway_for_authorize_net_refused ) {
	echo 'merchant-details: ' . $seocart_gateway_for_authorize_net_refused->getMessage() . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a command-line script's message, written by SandboxContext, never a value.
	exit( 1 );
}

SandboxContext::withoutWordPress();

$seocart_gateway_for_authorize_net_context = new SandboxContext( $seocart_gateway_for_authorize_net_settings );

try {
	$seocart_gateway_for_authorize_net_answer = ( new AuthorizeNetTestApi( $seocart_gateway_for_authorize_net_context ) )->merchantDetails();
} catch ( \Throwable $seocart_gateway_for_authorize_net_failed ) {
	$seocart_gateway_for_authorize_net_lines = array_map( static fn( array $line ): string => $line['code'] . ' ' . (string) json_encode( array_intersect_key( $line['context'], array_flip( array( 'http_status', 'message_code', 'failure' ) ) ) ), $seocart_gateway_for_authorize_net_context->log->lines );

	printf( "merchant-details: no answer (%1\$s); the gateway logged: %2\$s.\n", get_class( $seocart_gateway_for_authorize_net_failed ), implode( '; ', $seocart_gateway_for_authorize_net_lines ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a command-line script's message: a class name, the gateway's log codes, statuses and Authorize.Net's message codes.
	exit( 1 );
}

$seocart_gateway_for_authorize_net_body       = $seocart_gateway_for_authorize_net_answer->body;
$seocart_gateway_for_authorize_net_currencies = array_values( array_filter( (array) ( $seocart_gateway_for_authorize_net_body['currencies'] ?? array() ), static fn( mixed $code ): bool => is_string( $code ) && 1 === preg_match( '/^[A-Z]{3}\z/', $code ) ) );
$seocart_gateway_for_authorize_net_test_mode  = $seocart_gateway_for_authorize_net_body['isTestMode'] ?? null;
$seocart_gateway_for_authorize_net_key        = (string) Fields::text( $seocart_gateway_for_authorize_net_body, 'publicClientKey' );
$seocart_gateway_for_authorize_net_held       = (string) ( $seocart_gateway_for_authorize_net_settings[ Gateway::CLIENT_KEY ] ?? '' );

printf(
	"merchant-details: HTTP %1\$d, result %2\$s, message %3\$s; currencies %4\$s; Test Mode %5\$s; public client key %6\$d characters; the file's client key %7\$s.\n",
	$seocart_gateway_for_authorize_net_answer->status, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a command-line script's message: a number.
	$seocart_gateway_for_authorize_net_answer->resultCode() ?? 'none', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a documented word.
	$seocart_gateway_for_authorize_net_answer->messageCode() ?? 'none', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a code of a documented shape.
	array() === $seocart_gateway_for_authorize_net_currencies ? 'none' : implode( ' ', $seocart_gateway_for_authorize_net_currencies ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- currency codes.
	is_bool( $seocart_gateway_for_authorize_net_test_mode ) || is_string( $seocart_gateway_for_authorize_net_test_mode ) ? var_export( $seocart_gateway_for_authorize_net_test_mode, true ) : 'not stated', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DevelopmentFunctions.error_log_var_export -- true, false, or the text Authorize.Net wrote for it.
	strlen( $seocart_gateway_for_authorize_net_key ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a number.
	'' === $seocart_gateway_for_authorize_net_held ? 'is empty' : ( $seocart_gateway_for_authorize_net_held === $seocart_gateway_for_authorize_net_key ? 'is the account\'s' : 'is not the account\'s' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the script's own words.
);

// A request Authorize.Net could not read (E00003): which element and which limit its text names, from closed lists, as the text may quote a value sent.
if ( 'E00003' === $seocart_gateway_for_authorize_net_answer->messageCode() ) {
	$seocart_gateway_for_authorize_net_text  = (string) Fields::text( $seocart_gateway_for_authorize_net_body, 'messages', 'message', '0', 'text' );
	$seocart_gateway_for_authorize_net_named = array_values(
		array_filter(
			array( 'merchantAuthentication', "'name'", ':name', 'transactionKey', 'refId', 'getMerchantDetailsRequest', 'MaxLength', 'MinLength', 'Pattern', 'invalid child element', 'incomplete content', 'Data at the root level', 'root element' ),
			static fn( string $word ): bool => str_contains( $seocart_gateway_for_authorize_net_text, $word )
		)
	);

	printf( "merchant-details: Authorize.Net could not read the request; its message (%1\$d characters) names: %2\$s.\n", strlen( $seocart_gateway_for_authorize_net_text ), array() === $seocart_gateway_for_authorize_net_named ? 'none of the words looked for' : implode( ', ', $seocart_gateway_for_authorize_net_named ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a number and words of the script's own list.
}

if ( $seocart_gateway_for_authorize_net_write && '' === $seocart_gateway_for_authorize_net_held && '' !== $seocart_gateway_for_authorize_net_key ) {
	$seocart_gateway_for_authorize_net_settings[ Gateway::CLIENT_KEY ] = $seocart_gateway_for_authorize_net_key;

	$seocart_gateway_for_authorize_net_temporary = $seocart_gateway_for_authorize_net_file . '.writing';
	$seocart_gateway_for_authorize_net_previous  = umask( 0077 );
	$seocart_gateway_for_authorize_net_written   = file_put_contents( $seocart_gateway_for_authorize_net_temporary, (string) json_encode( $seocart_gateway_for_authorize_net_settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a command-line script's own file.

	umask( $seocart_gateway_for_authorize_net_previous );

	if ( false === $seocart_gateway_for_authorize_net_written || ! chmod( $seocart_gateway_for_authorize_net_temporary, 0600 ) || ! rename( $seocart_gateway_for_authorize_net_temporary, $seocart_gateway_for_authorize_net_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.rename_rename -- a command-line script's own file.
		echo "merchant-details: the client key could not be written; the settings file is as it was.\n";
		exit( 1 );
	}

	printf( "merchant-details: wrote the account's public client key (%d characters) into the settings file; nothing else changed.\n", strlen( $seocart_gateway_for_authorize_net_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a number.
	$seocart_gateway_for_authorize_net_held = $seocart_gateway_for_authorize_net_key;
}

$seocart_gateway_for_authorize_net_usable = $seocart_gateway_for_authorize_net_answer->isOk()
	&& false === $seocart_gateway_for_authorize_net_test_mode
	&& in_array( 'USD', $seocart_gateway_for_authorize_net_currencies, true )
	&& '' !== $seocart_gateway_for_authorize_net_key
	&& $seocart_gateway_for_authorize_net_held === $seocart_gateway_for_authorize_net_key;

exit( $seocart_gateway_for_authorize_net_usable ? 0 : 1 );
