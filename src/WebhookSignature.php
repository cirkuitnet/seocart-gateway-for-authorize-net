<?php
/**
 * WebhookSignature: checks that Authorize.Net signed a webhook delivery, before anything of it is read
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Contracts\Payment\WebhookReading;

/**
 * Verifies a delivery's signature: Authorize.Net's HMAC-SHA512 of the raw body under the account's Signature Key.
 *
 * Owns one fact: whether a delivery is Authorize.Net's. Authorize.Net signs the body alone and puts
 * `sha512=` and the digest's 128 hexadecimal digits, upper-case, in the `X-ANET-Signature` header.
 * The check reads the header's shape, then compares the digest, in constant time, with the HMAC of
 * the raw body as it arrived under the Signature Key as the merchant pasted it (text, not the bytes
 * its digits stand for); nothing of the body is decoded before the comparison holds, no provider is
 * asked and no clock is read. The signature covers no time, and Authorize.Net sends a failed
 * delivery again for days, so no age is refused: the store's receipt of the event refuses a replay.
 *
 * @since 0.2.0
 */
final class WebhookSignature {

	/**
	 * The header that carries the signature, as SEOCart keys a delivery's headers: lower-case.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const HEADER = 'x-anet-signature';

	/**
	 * What precedes the digest in the header.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const PREFIX = 'sha512=';

	/**
	 * Checks a delivery's signature.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, string> $headers The delivery's headers, keyed by lower-case name.
	 * @param string                $rawBody The body, byte for byte as it arrived.
	 * @param string                $key     The mode's Signature Key; empty when it is not set.
	 * @return string|null Null when the signature holds; otherwise WebhookReading::BAD_SIGNATURE.
	 */
	public static function check( array $headers, string $rawBody, #[\SensitiveParameter] string $key ): ?string {
		$header = $headers[ self::HEADER ] ?? '';

		if ( 1 !== preg_match( '/^' . preg_quote( self::PREFIX, '/' ) . '([0-9A-Fa-f]{128})\z/', $header, $parts ) || '' === $key ) {
			return WebhookReading::BAD_SIGNATURE;
		}

		return hash_equals( self::digest( $rawBody, $key ), strtoupper( $parts[1] ) ) ? null : WebhookReading::BAD_SIGNATURE;
	}

	/**
	 * Returns the digest Authorize.Net puts in the header for a body: the HMAC-SHA512 of it under the key, in upper-case hexadecimal.
	 *
	 * @since 0.2.0
	 *
	 * @param string $rawBody The body.
	 * @param string $key     The Signature Key, as text.
	 * @return string The 128 digits.
	 */
	public static function digest( string $rawBody, #[\SensitiveParameter] string $key ): string {
		return strtoupper( hash_hmac( 'sha512', $rawBody, $key ) );
	}
}
