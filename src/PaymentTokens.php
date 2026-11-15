<?php
/**
 * PaymentTokens: what a payment token asks the gateway to send
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Contracts\Payment\Mode;

/**
 * The grammar of the payment token an authorization carries, read before any request is built.
 *
 * Owns one fact: the one way a payment is made through Authorize.Net, Accept's opaque data. A card
 * is typed only into Authorize.Net's own form or script in the shopper's browser, which hands back
 * a nonce, `opaqueData.dataValue`, valid once and for a few minutes; the token is `accept:` and that
 * value, the prefix standing for Accept's data descriptor for a card (AuthorizeNetCodes::
 * ACCEPT_DESCRIPTOR), which is never taken from the browser. In test mode alone `;zip=` and five
 * digits may follow, the billing postcode the sandbox reads to decline a payment or to answer an
 * address check; in live mode it makes the token invalid. The value is base64 text of 32 to 1000
 * characters; one of digits alone, or that holds a card number, is refused. Anything else is no
 * token the gateway accepts, and nothing is sent.
 *
 * @since 0.2.0
 */
final readonly class PaymentTokens {

	/**
	 * What begins a token of Accept's opaque data.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const PREFIX = 'accept:';

	/**
	 * The shape of a token: the prefix, the value, and an optional `;zip=` and five digits.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const TOKEN = '/^accept:([A-Za-z0-9+\/]{30,1000}={0,2})(?:;zip=(\d{5}))?\z/';

	/**
	 * The fewest and the most characters of a value.
	 *
	 * @since 0.2.0
	 *
	 * @var array{int, int}
	 */
	private const VALUE_LENGTH = array( 32, 1000 );

	/**
	 * Records what the token asks for.
	 *
	 * @since 0.2.0
	 *
	 * @param string      $dataValue Accept's opaque value.
	 * @param string|null $zip       The postcode the sandbox is given in place of the billing contact's; test mode only.
	 */
	private function __construct(
		public string $dataValue,
		public ?string $zip
	) {
	}

	/**
	 * Reads a payment token.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $token The authorization's payment token; null for none.
	 * @param Mode        $mode  The payment's mode: a postcode is read in test mode only.
	 * @return self|null What the token asks for; null when it is no token the gateway accepts.
	 */
	public static function read( ?string $token, Mode $mode ): ?self {
		if ( null === $token || 1 !== preg_match( self::TOKEN, $token, $parts ) ) {
			return null;
		}

		$value = $parts[1];
		$zip   = $parts[2] ?? null;

		if ( strlen( $value ) < self::VALUE_LENGTH[0] || strlen( $value ) > self::VALUE_LENGTH[1] || ctype_digit( $value ) || self::holdsCardRun( $value ) ) {
			return null;
		}

		if ( null !== $zip && Mode::Test !== $mode ) {
			return null;
		}

		return new self( $value, $zip );
	}

	/**
	 * Tells whether a value holds a run of 13 to 19 digits that passes the Luhn check, anywhere in it.
	 *
	 * @since 0.2.0
	 *
	 * @param string $value The value.
	 * @return bool True when it does.
	 */
	private static function holdsCardRun( string $value ): bool {
		preg_match_all( '/\d{13,}/', $value, $runs );

		foreach ( $runs[0] as $run ) {
			$digits = strlen( $run );

			for ( $start = 0; $start + 13 <= $digits; $start++ ) {
				for ( $length = 13; $length <= 19 && $start + $length <= $digits; $length++ ) {
					if ( self::passesLuhn( substr( $run, $start, $length ) ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Tells whether digits pass the Luhn check.
	 *
	 * @since 0.2.0
	 *
	 * @param string $digits The digits.
	 * @return bool True when they do.
	 */
	private static function passesLuhn( string $digits ): bool {
		$sum    = 0;
		$double = false;

		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$digit = (int) $digits[ $i ];

			if ( $double ) {
				$digit = $digit * 2 > 9 ? $digit * 2 - 9 : $digit * 2;
			}

			$sum   += $digit;
			$double = ! $double;
		}

		return 0 === $sum % 10;
	}
}
