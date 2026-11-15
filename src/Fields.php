<?php
/**
 * Fields: typed reads of a decoded Authorize.Net answer
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

/**
 * Reads one value out of an Authorize.Net answer decoded from JSON, by its path, with the type the adapter expects.
 *
 * Owns one fact: how a field the adapter needs is read from an answer it does not trust to be
 * well formed. A field that is missing, or of another type, reads as null (or an empty list), so
 * each caller decides what an absent value means instead of PHP raising a warning. A list's item is
 * reached by its position written as a string, such as `messages`, `message`, `0`, `code`. Every
 * number of an answer is text by the time it is read (ApiAnswer), so a number reads as text too.
 *
 * @since 0.2.0
 */
final class Fields {

	/**
	 * Returns a text field: a non-empty string, or null.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $data    The decoded object.
	 * @param string       ...$path The keys from the object down to the field.
	 * @return string|null The text; null when it is missing, empty or not text.
	 */
	public static function text( array $data, string ...$path ): ?string {
		$value = self::at( $data, $path );

		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Returns an object field, such as a transaction's order.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $data    The decoded object.
	 * @param string       ...$path The keys from the object down to the field.
	 * @return array<mixed> The object; empty when it is missing, null or not an object.
	 */
	public static function map( array $data, string ...$path ): array {
		$value = self::at( $data, $path );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Tells whether a field is present, whatever its value.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $data    The decoded object.
	 * @param string       ...$path The keys from the object down to the field.
	 * @return bool True when every key along the path is there.
	 */
	public static function has( array $data, string ...$path ): bool {
		$value = $data;

		foreach ( $path as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return false;
			}

			$value = $value[ $key ];
		}

		return true;
	}

	/**
	 * Returns a list of objects, such as a list's transactions or an answer's messages.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $data    The decoded object.
	 * @param string       ...$path The keys from the object down to the field.
	 * @return list<array<mixed>> The objects, in order; anything in the list that is not an object is left out.
	 */
	public static function objects( array $data, string ...$path ): array {
		$value = self::at( $data, $path );

		return is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : array();
	}

	/**
	 * Follows a path of keys into a decoded object.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $data The decoded object.
	 * @param string[]     $path The keys.
	 * @return mixed The value; null when a key along the path is missing.
	 *
	 * @phpstan-param list<string> $path
	 */
	private static function at( array $data, array $path ): mixed {
		$value = $data;

		foreach ( $path as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return null;
			}

			$value = $value[ $key ];
		}

		return $value;
	}
}
