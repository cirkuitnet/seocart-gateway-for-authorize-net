<?php
/**
 * Tests that the checkout's Authorize.Net form script agrees with the gateway and with SEOCart's island contract
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use SEOCart\Contracts\OutboundHost;
use SEOCart\Support\Schema\FieldSpec;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetCodes;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\Island;
use SEOCart\GatewayForAuthorizeNet\PaymentTokens;
use SEOCart\GatewayForAuthorizeNet\Tests\Integration\AuthorizeNetSuiteDeclarations;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\GatewayTestCase;

/**
 * The island script, assets/island.js, says in the browser whether Authorize.Net takes a payment, as the gateway's
 * isAvailable() says it on the server; the two cannot share a declaration across languages, so this test reads the
 * script's currencies, bounds and setting names and holds them to the PHP constants, and its token's prefix and
 * descriptor, and its nonce's pattern and fewest characters, to the grammar the gateway reads. It also holds the
 * script to what it may do: register with the one statement SEOCart documents, for the contract version SEOCart
 * implements, taking no step itself; name no address but Authorize.Net's form script in each mode, as the readme
 * discloses it; send no request of its own, keep nothing in the browser, write nothing to the console, never create a
 * card field or reach into Authorize.Net's frame, never append a postcode to the token, and never name a setting the
 * gateway declares secret.
 *
 * The script's constants are literals of plain names, strings and numbers, each on its one line, read as JSON once its
 * names are quoted: a literal that cannot be read so fails the test.
 *
 * Planted violations, each shown red and removed: an `<input>` created by the script; the nonce written to
 * sessionStorage; a console line; a fetch() to the store's cart lines from mount(); Accept.js loaded from
 * https://js.authorize.net/v1/Accept.js; `ctx.settings.transaction_key` read; `;zip=46282` appended to the token;
 * `GBP` added to the script's currencies; the script's nonce pattern, or its fewest characters, changed; the gateway's
 * PaymentTokens::TOKEN, or its VALUE_LENGTH, changed without the script.
 *
 * @since 0.2.0
 */
final class IslandTest extends GatewayTestCase {

	/**
	 * Returns the script's source.
	 *
	 * @since 0.2.0
	 *
	 * @return string The source.
	 */
	private static function script(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . Island::SCRIPT );
	}

	/**
	 * Returns the source with its comments removed, so that only code is read.
	 *
	 * @since 0.2.0
	 *
	 * @return string The code.
	 */
	private static function code(): string {
		return (string) preg_replace( '#^\s*//.*$#m', '', (string) preg_replace( '#/\*.*?\*/#s', '', self::script() ) );
	}

	/**
	 * Reads one of the script's constants: `const NAME = <literal>;` on one line, as JSON once its names are quoted.
	 *
	 * @since 0.2.0
	 *
	 * @param string $name The constant's name.
	 * @return mixed The value.
	 */
	private static function constant( string $name ): mixed {
		$found = preg_match( '/^\t*const ' . $name . ' = (.+);$/m', self::code(), $match );

		self::assertSame( 1, $found, "The script declares no constant {$name} on one line." );

		$json  = (string) preg_replace( '/([{,]\s*)([A-Za-z_][A-Za-z0-9_]*)\s*:/', '$1"$2":', str_replace( "'", '"', $match[1] ) );
		$value = json_decode( $json, true );

		self::assertNotNull( $value, "The script's {$name} cannot be read: {$match[1]}" );

		return $value;
	}

	/**
	 * Tests that the currencies the script takes are the gateway's.
	 *
	 * @since 0.2.0
	 */
	public function test_the_currencies_are_the_gateways(): void {
		$this->assertSame( Gateway::CURRENCIES, self::constant( 'CURRENCIES' ) );
	}

	/**
	 * Tests that the smallest and the largest amounts are the gateway's.
	 *
	 * @since 0.2.0
	 */
	public function test_the_bounds_are_the_gateways(): void {
		$this->assertSame( Gateway::MINIMUM_MINOR, self::constant( 'MINIMUM_MINOR' ) );
		$this->assertSame( Gateway::MAXIMUM_MINOR, self::constant( 'MAXIMUM_MINOR' ) );
	}

	/**
	 * Tests that the two settings the script reads are the gateway's API login ID and public client key.
	 *
	 * @since 0.2.0
	 */
	public function test_the_settings_read_are_the_two_public_ones(): void {
		$this->assertSame( Gateway::API_LOGIN_ID, self::constant( 'LOGIN_SETTING' ) );
		$this->assertSame( Gateway::CLIENT_KEY, self::constant( 'KEY_SETTING' ) );
	}

	/**
	 * Tests that the token the script answers begins as the gateway reads one, for the descriptor the gateway sends.
	 *
	 * @since 0.2.0
	 */
	public function test_the_token_is_the_gateways_grammar(): void {
		$this->assertSame( PaymentTokens::PREFIX, self::constant( 'PREFIX' ) );
		$this->assertSame( AuthorizeNetCodes::ACCEPT_DESCRIPTOR, self::constant( 'DESCRIPTOR' ) );
		$this->assertSame( 'seocartAuthorizeNetResponse', self::constant( 'HANDLER' ) );
		$this->assertSame( 30000, self::constant( 'READY_MS' ) );
	}

	/**
	 * Tests that the nonce the script takes is the one the gateway reads: the script's value pattern is the value's group
	 * of PaymentTokens::TOKEN, and its fewest characters the first of PaymentTokens::VALUE_LENGTH. Both are the gateway's
	 * own, private, so they are read through reflection.
	 *
	 * @since 0.2.0
	 */
	public function test_the_nonce_is_the_gateways_grammar(): void {
		$tokens = new \ReflectionClass( PaymentTokens::class );
		$token  = $tokens->getConstant( 'TOKEN' );
		$length = $tokens->getConstant( 'VALUE_LENGTH' );

		$this->assertIsString( $token );
		$this->assertIsArray( $length );
		$this->assertSame( 1, preg_match( '#^/\^' . preg_quote( PaymentTokens::PREFIX, '#' ) . '\(([^()]+)\)#', $token, $value ), 'The gateway\'s token is its prefix, then its value in a group of its own.' );
		$this->assertSame( 1, preg_match( '#^\t*const VALUE = /(.+)/;$#m', self::code(), $script ), 'The script declares its value pattern on one line.' );
		$this->assertSame( '^' . $value[1] . '$', $script[1], 'The script\'s value pattern is the gateway\'s.' );
		$this->assertSame( $length[0], self::constant( 'VALUE_MINIMUM' ), 'The script\'s fewest characters are the gateway\'s.' );
	}

	/**
	 * Tests that the island registers with the statement SEOCart's documentation gives, for the gateway's id, taking no step itself.
	 *
	 * @since 0.2.0
	 */
	public function test_the_island_registers_with_the_documented_statement(): void {
		$idiom = '( ( window.seocart = window.seocart || {} ).payments = window.seocart.payments || { queue: [], register( island ) { this.queue.push( island ); }, } ).register( { id: \'' . Gateway::ID . '\',';

		// Its words as written, whatever the line breaks: a member access may begin a line.
		$code = str_replace( ' .', '.', (string) preg_replace( '/\s+/', ' ', self::code() ) );

		$this->assertStringContainsString( $idiom, $code );
		$this->assertSame( 1, substr_count( self::code(), '.register(' ), 'The island registers once.' );
		$this->assertStringContainsString( 'supports: { action: false }, canMakePayment, mount, } );', $code, 'The island takes no step, and has no action().' );
		$this->assertStringNotContainsString( 'action(', self::code() );
	}

	/**
	 * Tests that the island is written against the contract version the SEOCart it is pinned to implements.
	 *
	 * @since 0.2.0
	 */
	public function test_the_contract_version_is_the_one_seocart_implements(): void {
		$registry = (string) file_get_contents( dirname( __DIR__, 3 ) . '/seocart/assets/storefront/payments/registry.js' );

		$this->assertSame( 1, preg_match( "/^export const CONTRACT_VERSION = '([0-9.]+)';$/m", $registry, $core ), 'SEOCart\'s registry declares its contract version.' );
		$this->assertSame( 1, preg_match_all( "/contractVersion: '([0-9.]+)',/", self::code(), $island ) );
		$this->assertSame( array( $core[1] ), $island[1] );
	}

	/**
	 * Tests that the only addresses the script names, in its code or its comments, are Authorize.Net's form script in each mode, as the readme discloses it.
	 *
	 * @since 0.2.0
	 */
	public function test_authorize_nets_form_script_is_the_only_address_named(): void {
		preg_match_all( '#[a-z]+://[^\s\'"`)]*#i', self::script(), $addresses );

		$declared = array();

		foreach ( Island::acceptScripts() as $host ) {
			$declared[ $host->id ] = $host->endpoint;
		}

		$this->assertSame(
			array(
				'test' => $declared['authorize-net-acceptui-sandbox'],
				'live' => $declared['authorize-net-acceptui-live'],
			),
			self::constant( 'SCRIPTS' )
		);

		$named = array_values( array_unique( $addresses[0] ) );

		sort( $named );
		$expected = array_values( $declared );
		sort( $expected );
		$this->assertSame( $expected, $named );
	}

	/**
	 * Tests that each declaration of Authorize.Net's form script is the disclosure alone: never one of the gateway's hosts, which the store's own requests may reach.
	 *
	 * @since 0.2.0
	 */
	public function test_the_form_scripts_are_no_host_of_the_gateways(): void {
		$hosts = array_map( static fn( OutboundHost $host ): string => $host->id, $this->gateway->describe()->hosts );

		$this->assertCount( 2, Island::acceptScripts() );

		foreach ( Island::acceptScripts() as $host ) {
			$this->assertNotContains( $host->id, $hosts );
		}
	}

	/**
	 * Tests that the script sends no request, keeps nothing, writes nothing to the console, makes no card field and never reaches into Authorize.Net's frame.
	 *
	 * @since 0.2.0
	 */
	public function test_the_script_sends_keeps_and_touches_nothing(): void {
		$forbidden = array( 'fetch(', 'XMLHttpRequest', 'sendBeacon', 'WebSocket', 'EventSource', 'import(', 'localStorage', 'sessionStorage', 'indexedDB', 'document.cookie', 'window.open', 'eval(', 'new Function', 'console', 'contentWindow', 'contentDocument', 'postMessage', "'message'", "createElement( 'input'", "createElement( 'iframe'", "createElement( 'select'", "createElement( 'textarea'", ';zip=' );

		foreach ( $forbidden as $word ) {
			$this->assertStringNotContainsString( $word, self::code(), "The script uses {$word}." );
		}
	}

	/**
	 * Tests that the script never names a setting the gateway declares secret: the page's configuration holds none, and the script asks for none.
	 *
	 * @since 0.2.0
	 */
	public function test_no_secret_setting_is_named(): void {
		$secrets = array_map( static fn( FieldSpec $field ): string => $field->name(), $this->gateway->describe()->secrets() );

		$this->assertContains( Gateway::TRANSACTION_KEY, $secrets );

		foreach ( $secrets as $name ) {
			$this->assertStringNotContainsString( $name, self::script(), "The script names the secret setting {$name}." );
		}
	}

	/**
	 * Tests that the browser spec declines by the postcode the conformance suite declines by.
	 *
	 * @since 0.2.0
	 */
	public function test_the_specs_decline_postcode_is_the_suites(): void {
		$spec = (string) file_get_contents( dirname( __DIR__ ) . '/browser/specs/checkout.spec.mjs' );

		$this->assertSame( 1, preg_match( "/^const DECLINE_POSTCODE = '(\d{5})';$/m", $spec, $match ), 'The spec declares its decline postcode on one line.' );
		// A trait's constant is read through reflection: PHP refuses to read it from the trait's name.
		$this->assertSame( ( new \ReflectionClass( AuthorizeNetSuiteDeclarations::class ) )->getConstant( 'DECLINE_POSTCODE' ), $match[1] );
	}
}
