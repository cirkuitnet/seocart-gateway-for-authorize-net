<?php
/**
 * Tests the check of a delivery's signature
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\Contracts\Payment\WebhookReading;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\FakeContext;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\TestDeliveries;
use SEOCart\GatewayForAuthorizeNet\WebhookSignature;

/**
 * A delivery is Authorize.Net's when its `x-anet-signature` is `sha512=` and the 128 hexadecimal
 * digits of the HMAC-SHA512 of its raw body under the Signature Key as text, compared in constant
 * time: a byte of the body changed, another key, a missing prefix, a digest of 64 digits, a body
 * encoded again and an unset key all fail. Digits in lower case verify, as the comparison is of the
 * digits' value.
 *
 * Planted violation, shown red and removed: `==` in place of hash_equals() fails
 * test_the_digest_is_compared_in_constant_time.
 *
 * @since 0.2.0
 */
final class WebhookSignatureTest extends TestCase {

	/**
	 * Tests a delivery signed as Authorize.Net signs it.
	 *
	 * @since 0.2.0
	 */
	public function test_a_delivery_signed_with_the_key_verifies(): void {
		$body    = TestDeliveries::body( TestDeliveries::AUTHORIZATION );
		$headers = TestDeliveries::headers( $body, FakeContext::TEST_SIGNATURE_KEY );

		$this->assertNull( WebhookSignature::check( $headers, $body, FakeContext::TEST_SIGNATURE_KEY ) );
		$this->assertMatchesRegularExpression( '/^sha512=[0-9A-F]{128}\z/', $headers['x-anet-signature'] );
		$this->assertNull( WebhookSignature::check( array( 'x-anet-signature' => strtolower( $headers['x-anet-signature'] ) ), $body, FakeContext::TEST_SIGNATURE_KEY ) );
		$this->assertSame( strtoupper( hash_hmac( 'sha512', $body, FakeContext::TEST_SIGNATURE_KEY ) ), substr( $headers['x-anet-signature'], 7 ), 'The key is used as the text it is, not the bytes its digits stand for.' );
	}

	/**
	 * Tests every change that must fail.
	 *
	 * @since 0.2.0
	 */
	public function test_anything_else_is_a_bad_signature(): void {
		$body    = TestDeliveries::body( TestDeliveries::AUTHORIZATION );
		$headers = TestDeliveries::headers( $body, FakeContext::TEST_SIGNATURE_KEY );
		$digest  = substr( $headers['x-anet-signature'], 7 );
		$flipped = $body;

		$flipped[10] = 'A' === $flipped[10] ? 'B' : 'A';

		$cases = array(
			'a byte of the body changed' => array( $headers, $flipped, FakeContext::TEST_SIGNATURE_KEY ),
			'another key'                => array( $headers, $body, strtolower( FakeContext::TEST_SIGNATURE_KEY ) ),
			'the key as bytes'           => array( array( 'x-anet-signature' => 'sha512=' . strtoupper( hash_hmac( 'sha512', $body, (string) hex2bin( FakeContext::TEST_SIGNATURE_KEY ) ) ) ), $body, FakeContext::TEST_SIGNATURE_KEY ),
			'no prefix'                  => array( array( 'x-anet-signature' => $digest ), $body, FakeContext::TEST_SIGNATURE_KEY ),
			'another prefix'             => array( array( 'x-anet-signature' => 'SHA512=' . $digest ), $body, FakeContext::TEST_SIGNATURE_KEY ),
			'a digest of 64 digits'      => array( array( 'x-anet-signature' => 'sha512=' . substr( $digest, 0, 64 ) ), $body, FakeContext::TEST_SIGNATURE_KEY ),
			'a digest of SHA-256'        => array( array( 'x-anet-signature' => 'sha256=' . strtoupper( hash_hmac( 'sha256', $body, FakeContext::TEST_SIGNATURE_KEY ) ) ), $body, FakeContext::TEST_SIGNATURE_KEY ),
			'the body encoded again'     => array( $headers, (string) json_encode( json_decode( $body, true ), JSON_PRETTY_PRINT ), FakeContext::TEST_SIGNATURE_KEY ),
			'no key set'                 => array( $headers, $body, '' ),
			'no header'                  => array( array(), $body, FakeContext::TEST_SIGNATURE_KEY ),
			'the header in another case' => array( array( 'X-ANET-Signature' => $headers['x-anet-signature'] ), $body, FakeContext::TEST_SIGNATURE_KEY ),
			'text after the digest'      => array( array( 'x-anet-signature' => $headers['x-anet-signature'] . ' ' ), $body, FakeContext::TEST_SIGNATURE_KEY ),
		);

		foreach ( $cases as $case => list( $caseHeaders, $caseBody, $key ) ) {
			$this->assertSame( WebhookReading::BAD_SIGNATURE, WebhookSignature::check( $caseHeaders, $caseBody, $key ), $case );
		}
	}

	/**
	 * Tests that the digest is compared by hash_equals() alone, which takes the same time whatever differs.
	 *
	 * @since 0.2.0
	 */
	public function test_the_digest_is_compared_in_constant_time(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/WebhookSignature.php' );
		$body   = substr( $source, (int) strpos( $source, 'public static function check(' ) );
		$body   = substr( $body, 0, (int) strpos( $body, 'public static function digest(' ) );

		$this->assertStringContainsString( 'return hash_equals( self::digest( $rawBody, $key ), strtoupper( $parts[1] ) )', $body );
		$this->assertSame( 0, preg_match( '/self::digest\([^;]*(?:==|!=|strcmp|<=>)/', $body ), 'The digest is compared by hash_equals() alone.' );
	}
}
