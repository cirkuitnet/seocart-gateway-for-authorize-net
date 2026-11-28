<?php
/**
 * LogScan: what the gateway must never write
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support;

use SEOCart\GatewayForAuthorizeNet\ApiAnswer;

/**
 * Scans text for what the gateway must never write: card details, the shopper's contact, a credential, a payment token, or a piece of a body Authorize.Net sent.
 *
 * What is scanned is everything the gateway handed its logger and every message of an exception it
 * threw. Card numbers are found as Luhn-valid runs of 13 to 19 digits, spaces allowed between them
 * and dashes not, so a uuid never reads as one; a masked card number as `XXXX` and four digits.
 *
 * @since 0.2.0
 */
final class LogScan {

	/**
	 * Words that only card data, the shopper's contact, a credential or a request's body would bring into a line.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private const WORDS = array( 'cardNumber', 'accountNumber', 'expirationDate', 'cardCode', 'merchantAuthentication', 'transactionKey', 'opaqueData', 'dataValue', 'billTo', 'firstName', 'lastName', 'x-anet-signature', 'sha512=', 'Authorization' );

	/**
	 * The shortest piece of a body that counts as quoting it.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const QUOTE_LENGTH = 40;

	/**
	 * Returns what a text holds that it must not.
	 *
	 * @since 0.2.0
	 *
	 * @param string   $text    The text: log lines and exception messages, encoded.
	 * @param string[] $secrets The values of the run no line may hold: credentials, payment tokens, the contact's values.
	 * @param string[] $bodies  The bodies Authorize.Net sent in the run.
	 * @return list<string> What was found; empty when the text is clean.
	 *
	 * @phpstan-param list<string> $secrets
	 * @phpstan-param list<string> $bodies
	 */
	public static function findings( string $text, array $secrets, array $bodies ): array {
		$found = array();

		foreach ( self::WORDS as $word ) {
			if ( str_contains( $text, $word ) ) {
				$found[] = "the word {$word}";
			}
		}

		foreach ( $secrets as $secret ) {
			if ( '' !== $secret && ( str_contains( $text, $secret ) || str_contains( $text, base64_encode( $secret ) ) ) ) {
				$found[] = 'a value of the run no line may hold';
			}
		}

		foreach ( $bodies as $body ) {
			$length = strlen( $body );

			for ( $start = 0; $start + self::QUOTE_LENGTH <= $length; $start += self::QUOTE_LENGTH ) {
				if ( str_contains( $text, substr( $body, $start, self::QUOTE_LENGTH ) ) ) {
					$found[] = 'a piece of a body Authorize.Net sent';
					break;
				}
			}

			foreach ( self::textsOf( $body ) as $words ) {
				if ( str_contains( $text, $words ) ) {
					$found[] = 'a text Authorize.Net wrote';
				}
			}
		}

		if ( 1 === preg_match( '/X{4}\d{4}/', $text ) ) {
			$found[] = 'a masked card number';
		}

		if ( preg_match_all( '/\d(?:[ ]?\d){12,18}/', $text, $runs ) ) {
			foreach ( $runs[0] as $run ) {
				if ( self::isLuhn( str_replace( ' ', '', $run ) ) ) {
					$found[] = 'a card-shaped number';
				}
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Returns the texts of a body Authorize.Net sent: each string value with a space in it, such as a message's text, its byte-order mark taken off first.
	 *
	 * SEOCart's own log rule decodes an answer as it arrived, which Authorize.Net's byte-order mark
	 * makes no JSON; this reads the texts as the gateway's own decoder does.
	 *
	 * @since 0.2.0
	 *
	 * @param string $body The body, as it arrived.
	 * @return list<string> The texts.
	 */
	private static function textsOf( string $body ): array {
		$decoded = json_decode( str_starts_with( $body, ApiAnswer::BYTE_ORDER_MARK ) ? substr( $body, strlen( ApiAnswer::BYTE_ORDER_MARK ) ) : $body, true );
		$texts   = array();

		if ( ! is_array( $decoded ) ) {
			return $texts;
		}

		array_walk_recursive(
			$decoded,
			static function ( mixed $value ) use ( &$texts ): void {
				if ( is_string( $value ) && str_contains( $value, ' ' ) ) {
					$texts[] = $value;
				}
			}
		);

		return $texts;
	}

	/**
	 * Tells whether digits pass the Luhn check.
	 *
	 * @since 0.2.0
	 *
	 * @param string $digits The digits.
	 * @return bool True when they do.
	 */
	private static function isLuhn( string $digits ): bool {
		$sum    = 0;
		$double = false;

		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$digit = (int) $digits[ $i ];

			if ( $double ) {
				$digit *= 2;
				$digit  = $digit > 9 ? $digit - 9 : $digit;
			}

			$sum   += $digit;
			$double = ! $double;
		}

		return 0 === $sum % 10;
	}
}
