<?php
/**
 * Amounts: SEOCart's money as Authorize.Net writes it, and back
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Support\Currency;
use SEOCart\Support\Money;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report an answer the gateway cannot read, which it turns into GatewayUnavailable; they are never HTML.

/**
 * Writes an amount as Authorize.Net's decimal text, and reads one Authorize.Net answered.
 *
 * Owns one fact: Authorize.Net counts money as a decimal with as many decimals as the currency has
 * at most (`20.00` for USD), where SEOCart counts whole minor units. A request sends the amount as
 * text; an answer writes it as a JSON number, which ApiAnswer keeps as the text it was written in,
 * so `20.00`, `20.0` and `20` all read as 2000. The conversion is exact, by digits, never through a
 * float. Authorize.Net's answers carry no currency: an amount it answered is read in the currency of
 * the request it answered, one the gateway declares (Gateway::CURRENCIES).
 *
 * @since 0.2.0
 */
final class Amounts {

	/**
	 * Returns an amount as the decimal text a request sends: 2000 cents as `20.00`.
	 *
	 * @since 0.2.0
	 *
	 * @param Money $amount The amount.
	 * @return string The decimal text.
	 */
	public static function toDecimal( Money $amount ): string {
		$exponent = $amount->currency()->exponent();
		$digits   = str_pad( (string) $amount->minorUnits(), $exponent + 1, '0', STR_PAD_LEFT );

		return 0 === $exponent ? $digits : substr( $digits, 0, -$exponent ) . '.' . substr( $digits, -$exponent );
	}

	/**
	 * Reads an amount Authorize.Net answered, in the currency of the request it answered.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the currency is not one the gateway declares, or the text is not a non-negative decimal of that currency's decimals at most.
	 *
	 * @param string|null $value    The amount's text, such as a transaction's `settleAmount`.
	 * @param Currency    $currency The request's currency.
	 * @return Money The amount.
	 */
	public static function money( ?string $value, Currency $currency ): Money {
		if ( ! in_array( $currency->code(), Gateway::CURRENCIES, true ) ) {
			throw new \UnexpectedValueException( 'An Authorize.Net amount in a currency the gateway does not take.' );
		}

		return Money::of( self::toMinor( (string) $value, $currency->exponent() ), $currency );
	}

	/**
	 * Tells whether an amount Authorize.Net answered is exactly an amount, compared by digits in that amount's currency.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value  The amount's text.
	 * @param Money       $amount The amount it must be.
	 * @return bool True when it is; false for another amount, or text the gateway cannot read.
	 */
	public static function matches( ?string $value, Money $amount ): bool {
		try {
			return self::money( $value, $amount->currency() )->equals( $amount );
		} catch ( \UnexpectedValueException ) {
			return false;
		}
	}

	/**
	 * Reads a decimal's text as minor units: `20.00`, `20.0` and `20` as 2000 for a currency of two decimals.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the text is not a non-negative decimal of the currency's decimals at most, or is too large.
	 *
	 * @param string $value    The decimal's text.
	 * @param int    $exponent The currency's number of decimals.
	 * @return int The amount in minor units.
	 */
	public static function toMinor( string $value, int $exponent ): int {
		$pattern = 0 === $exponent ? '/^(\d{1,15})\z/' : '/^(\d{1,15})(?:\.(\d{1,' . $exponent . '}))?\z/';

		if ( 1 !== preg_match( $pattern, $value, $parts ) ) {
			throw new \UnexpectedValueException( 'An Authorize.Net amount that is not a decimal of its currency.' );
		}

		return (int) ( $parts[1] . str_pad( $parts[2] ?? '', $exponent, '0' ) );
	}
}
