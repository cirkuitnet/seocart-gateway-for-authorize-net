<?php
/**
 * AcceptTokens: a fresh one-time payment token from Accept.js, for the recording and the live tests
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support;

/**
 * Runs tests/browser/tokenize-card.mjs, which has Accept.js in a browser make a one-time token of Authorize.Net's published test card, and returns the token's opaque value.
 *
 * Owns one fact: how PHP gets a nonce without a card number ever reaching it. The script is given
 * the sandbox account's two public settings on its standard input, never as an argument a process
 * list would show, and the card is its own; it prints the opaque value or one word. The value is
 * returned and never printed; a word is thrown as the reason, and nothing else of the script's
 * output is read. The browser is SEOCART_LIVE_BROWSER, or Playwright's own when it is empty.
 *
 * @since 0.2.0
 */
final class AcceptTokens {

	/**
	 * The environment variable naming the browser the script launches; empty for Playwright's own.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const BROWSER = 'SEOCART_LIVE_BROWSER';

	/**
	 * Has Accept.js make a fresh token of the test card, and returns its opaque value.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException When the script printed no value: the message is its one word and the codes Accept named.
	 *
	 * @param string $apiLoginId The sandbox account's API login ID.
	 * @param string $clientKey  The sandbox account's public client key.
	 * @param string $origin     Optional. Where the page is served: `https` (an address of no real host) or `http` (127.0.0.1). Default `https`.
	 * @return string The opaque value.
	 */
	public static function mint( string $apiLoginId, string $clientKey, string $origin = 'https' ): string {
		$line = self::run(
			(string) json_encode(
				array(
					'apiLoginId' => $apiLoginId,
					'clientKey'  => $clientKey,
					'browser'    => (string) getenv( self::BROWSER ),
					'origin'     => $origin,
				)
			)
		);

		if ( 1 === preg_match( '/^[A-Za-z0-9+\/]{30,1000}={0,2}\z/', $line ) && strlen( $line ) >= 32 ) {
			return $line;
		}

		throw new \RuntimeException( 'Accept.js made no token: ' . ( 1 === preg_match( '/^[A-Za-z][A-Za-z0-9 _\-?]{0,120}\z/', $line ) ? $line : 'an answer of another shape' ) . '.' );
	}

	/**
	 * Runs the script with its input, and returns the one line it printed.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException When the script could not be started.
	 *
	 * @param string $input The input line.
	 * @return string The line, trimmed.
	 */
	private static function run( #[\SensitiveParameter] string $input ): string {
		$pipes   = array();
		$process = proc_open(
			array( 'node', dirname( __DIR__ ) . '/browser/tokenize-card.mjs' ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes
		);

		if ( ! is_resource( $process ) ) {
			throw new \RuntimeException( 'Accept.js made no token: node could not be started.' );
		}

		fwrite( $pipes[0], $input . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the script's standard input.
		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the script's standard input.

		$output = (string) stream_get_contents( $pipes[1] );

		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the script's standard output.
		proc_close( $process );

		return trim( explode( "\n", $output )[0] );
	}
}
