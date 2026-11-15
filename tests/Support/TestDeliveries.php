<?php
/**
 * TestDeliveries: webhook deliveries of the fixtures, signed as Authorize.Net signs them
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support;

use SEOCart\GatewayForAuthorizeNet\WebhookSignature;

/**
 * Builds deliveries from the bodies kept in tests/fixtures/authorize-net/webhooks, signed with a key as Authorize.Net signs with the account's Signature Key.
 *
 * The bodies are written from the payloads Authorize.Net documents for its webhooks, with made-up
 * ids, not captured from a delivery: the dev site has no address Authorize.Net can reach.
 * tests/fixtures/authorize-net/webhooks/README.md says how they are replaced by real ones.
 *
 * @since 0.2.0
 */
final class TestDeliveries {

	/**
	 * The fixture of an authorization's event, which the gateway reads as a result.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const AUTHORIZATION = 'authorization-created';

	/**
	 * The fixture of a customer profile's event, which the gateway ignores.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CUSTOMER = 'customer-created';

	/**
	 * The transaction the authorization's fixture names.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const AUTHORIZATION_TRANS_ID = '120012345678';

	/**
	 * When the fixtures are signed, UTC.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const SIGNED_AT = '2026-11-15T12:00:01+00:00';

	/**
	 * Returns a fixture's body, as Authorize.Net sends it.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException When the fixture is missing.
	 *
	 * @param string $name The fixture's name.
	 * @return string The body.
	 */
	public static function body( string $name ): string {
		$body = file_get_contents( self::directory() . '/' . $name . '.json' );

		if ( false === $body ) {
			throw new \LogicException( "The delivery fixture {$name} is missing." );
		}

		return trim( $body );
	}

	/**
	 * Returns a body changed: a field of its payload, or of the event, set to a value.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $name    The fixture's name.
	 * @param array<string, mixed> $event   Changes to the event's fields.
	 * @param array<string, mixed> $payload Optional. Changes to the payload's fields. Default none.
	 * @return string The body.
	 */
	public static function changed( string $name, array $event, array $payload = array() ): string {
		$decoded            = (array) json_decode( self::body( $name ), true );
		$decoded            = array_replace( $decoded, $event );
		$decoded['payload'] = array_replace( (array) ( $decoded['payload'] ?? array() ), $payload );

		return (string) json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
	}

	/**
	 * Returns the headers of a body signed with a key, as Authorize.Net signs a delivery.
	 *
	 * @since 0.2.0
	 *
	 * @param string $body The body.
	 * @param string $key  The Signature Key.
	 * @return array<string, string> The headers, keyed by lower-case name.
	 */
	public static function headers( string $body, #[\SensitiveParameter] string $key ): array {
		return array(
			'content-type'           => 'application/json',
			WebhookSignature::HEADER => WebhookSignature::PREFIX . WebhookSignature::digest( $body, $key ),
		);
	}

	/**
	 * Returns the directory of the fixtures.
	 *
	 * @since 0.2.0
	 *
	 * @return string The directory.
	 */
	public static function directory(): string {
		return dirname( __DIR__ ) . '/fixtures/authorize-net/webhooks';
	}
}
