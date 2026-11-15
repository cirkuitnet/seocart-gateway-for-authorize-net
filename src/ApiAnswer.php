<?php
/**
 * ApiAnswer: one answer from Authorize.Net's API, decoded
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report an answer the gateway cannot read, which it turns into GatewayUnavailable; they are never HTML.

/**
 * An answer Authorize.Net gave to one request: its outcome, its codes and the objects it holds, read from the body alone.
 *
 * Owns one fact: what Authorize.Net said, as data. Authorize.Net answers HTTP 200 whatever happened,
 * and begins its JSON with a byte-order mark, so the body is read once that mark is taken off, and
 * must be one JSON object; the outcome is in it (`messages.resultCode`, the message codes, the
 * transaction's response and reason codes), never in the HTTP status. Every number of the answer is
 * kept as the text it was written in, so an amount is never bent by a float (Amounts) and an id of
 * digits stays the id it is. The decoded body may carry the shopper's name, address and masked card
 * number, so it is read field by field and never logged or kept.
 *
 * @since 0.2.0
 */
final readonly class ApiAnswer {

	/**
	 * The byte-order mark Authorize.Net's answers begin with.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const BYTE_ORDER_MARK = "\xEF\xBB\xBF";

	/**
	 * A JSON string, or a JSON number, as they are written: the string first, so a number inside one is never touched.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const STRING_OR_NUMBER = '/"(?:[^"\\\\]++|\\\\.)*+"|-?\d+(?:\.\d+)?(?:[eE][+\-]?\d+)?/s';

	/**
	 * Records the answer.
	 *
	 * @since 0.2.0
	 *
	 * @param int          $status The HTTP status, which the gateway logs and never reads an outcome from.
	 * @param array<mixed> $body   The decoded body, every number as its text.
	 */
	public function __construct(
		public int $status,
		public array $body
	) {
	}

	/**
	 * Reads an answer's body: the byte-order mark taken off, every number kept as its text, and nothing but one JSON object accepted.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the body is not one JSON object.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $raw    The body, as it arrived.
	 * @return self The answer.
	 */
	public static function read( int $status, string $raw ): self {
		$text = ltrim( str_starts_with( $raw, self::BYTE_ORDER_MARK ) ? substr( $raw, strlen( self::BYTE_ORDER_MARK ) ) : $raw );

		if ( ! str_starts_with( $text, '{' ) ) {
			throw new \UnexpectedValueException( 'An Authorize.Net answer that is not a JSON object.' );
		}

		try {
			$body = json_decode( self::numbersAsText( $text ), true, 64, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $unreadable ) {
			throw new \UnexpectedValueException( 'An Authorize.Net answer that is not JSON.', 0, $unreadable );
		}

		if ( ! is_array( $body ) ) {
			throw new \UnexpectedValueException( 'An Authorize.Net answer that is not a JSON object.' );
		}

		return new self( $status, $body );
	}

	/**
	 * Returns JSON with every number written as a string of its own text, so that `20.10` decodes as `"20.10"`.
	 *
	 * @since 0.2.0
	 *
	 * @param string $json The JSON.
	 * @return string The JSON, every number quoted.
	 */
	public static function numbersAsText( string $json ): string {
		return (string) preg_replace_callback(
			self::STRING_OR_NUMBER,
			static fn( array $token ): string => str_starts_with( $token[0], '"' ) ? $token[0] : '"' . $token[0] . '"',
			$json
		);
	}

	/**
	 * Returns the request's result code, `Ok` or `Error`.
	 *
	 * @since 0.2.0
	 *
	 * @return string|null The code; null when the answer has none Authorize.Net documents.
	 */
	public function resultCode(): ?string {
		return AuthorizeNetCodes::resultCode( Fields::text( $this->body, 'messages', 'resultCode' ) );
	}

	/**
	 * Tells whether Authorize.Net took the request as a whole (`messages.resultCode` is `Ok`).
	 *
	 * @since 0.2.0
	 *
	 * @return bool True when it did.
	 */
	public function isOk(): bool {
		return 'Ok' === $this->resultCode();
	}

	/**
	 * Returns the code of the request's first message, such as `I00001` or `E00027`, when it has the documented shape.
	 *
	 * @since 0.2.0
	 *
	 * @return string|null The code; null for none.
	 */
	public function messageCode(): ?string {
		return AuthorizeNetCodes::messageCode( Fields::text( $this->body, 'messages', 'message', '0', 'code' ) );
	}

	/**
	 * Returns the transaction's answer of a createTransactionRequest.
	 *
	 * @since 0.2.0
	 *
	 * @return array<mixed> The `transactionResponse`; empty when there is none.
	 */
	public function transactionResponse(): array {
		return Fields::map( $this->body, 'transactionResponse' );
	}

	/**
	 * Returns the transaction's response code: approved, declined, error or held for review.
	 *
	 * @since 0.2.0
	 *
	 * @return string|null The code; null when there is none Authorize.Net documents.
	 */
	public function responseCode(): ?string {
		return AuthorizeNetCodes::responseCode( Fields::text( $this->transactionResponse(), 'responseCode' ) );
	}

	/**
	 * Returns the transaction's response reason code: its first error's, or else its first message's.
	 *
	 * @since 0.2.0
	 *
	 * @return string|null The code; null when there is none of the documented shape.
	 */
	public function reasonCode(): ?string {
		$response = $this->transactionResponse();

		return AuthorizeNetCodes::reasonCode( Fields::text( $response, 'errors', '0', 'errorCode' ) ?? Fields::text( $response, 'messages', '0', 'code' ) );
	}

	/**
	 * Returns the transaction's id as Authorize.Net wrote it, `0` included, or null when it wrote none.
	 *
	 * @since 0.2.0
	 *
	 * @return string|null The id's text.
	 */
	public function rawTransId(): ?string {
		return Fields::text( $this->transactionResponse(), 'transId' );
	}

	/**
	 * Returns the transaction's id, when it has the shape of one (AuthorizeNetCodes::transId()).
	 *
	 * @since 0.2.0
	 *
	 * @return string|null The id; null for none, for `0`, and for anything else.
	 */
	public function transId(): ?string {
		return AuthorizeNetCodes::transId( $this->rawTransId() );
	}

	/**
	 * Returns the value of a user field the transaction's answer echoes, by its name.
	 *
	 * The fields are read as a list (`userFields: [ … ]`), or as the request writes them
	 * (`userFields: { userField: [ … ] }`).
	 *
	 * @since 0.2.0
	 *
	 * @param string $name The field's name.
	 * @return string|null The value; null when the answer echoes no field of that name, or more than one.
	 */
	public function userField( string $name ): ?string {
		$response = $this->transactionResponse();
		$fields   = Fields::has( $response, 'userFields', 'userField' ) ? Fields::objects( $response, 'userFields', 'userField' ) : Fields::objects( $response, 'userFields' );
		$values   = array();

		foreach ( $fields as $field ) {
			if ( Fields::text( $field, 'name' ) === $name ) {
				$values[] = Fields::text( $field, 'value' );
			}
		}

		return 1 === count( $values ) ? $values[0] : null;
	}

	/**
	 * Returns the transaction a getTransactionDetailsRequest answered with.
	 *
	 * @since 0.2.0
	 *
	 * @return array<mixed> The `transaction`; empty when there is none.
	 */
	public function transaction(): array {
		return Fields::map( $this->body, 'transaction' );
	}
}
