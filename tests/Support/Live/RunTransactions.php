<?php
/**
 * RunTransactions: the transactions a run against Authorize.Net's sandbox made, and which of them its clean-up voids
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support\Live;

use SEOCart\GatewayForAuthorizeNet\Fields;
use SEOCart\GatewayForAuthorizeNet\References;

/**
 * Reads the transactions recorded exchanges made at Authorize.Net, and chooses which of a run's transactions its clean-up voids.
 *
 * Owns one fact: what of the sandbox a run may touch. A transaction is the run's when the run list
 * names it with the store uuid it was made for, and Authorize.Net's own copy says so: an
 * authorization's description names its intent (References::ownTransaction()), and a refund's names
 * the refund. The clean-up voids those still unsettled, captured ones and refunds included, so the
 * sandbox's unsettled list stays short for the next search, and touches nothing else.
 *
 * SEOCart's live steps read createdBy() through tests/live.php outside WordPress, with no
 * autoloader, where the plugin's own classes, which refuse a direct load, cannot be loaded: so it
 * reads an answer by itself, with the byte-order mark, the key's user field and the id's shape
 * written here as ApiAnswer, References and AuthorizeNetCodes write them, which a unit test holds
 * equal (RunTransactionsTest).
 *
 * @since 0.2.0
 */
final class RunTransactions {

	/**
	 * The byte-order mark Authorize.Net's answers begin with (ApiAnswer::BYTE_ORDER_MARK).
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const BYTE_ORDER_MARK = "\xEF\xBB\xBF";

	/**
	 * The user field that carries a request's key (References::KEY_FIELD).
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const KEY_FIELD = 'seocart_key';

	/**
	 * The shape of a transaction's id (AuthorizeNetCodes::transId()).
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const TRANS_ID = '/^[1-9]\d{5,11}\z/';

	/**
	 * The response codes of a transaction Authorize.Net made and holds: approved, or held for review.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const MADE = array( '1', '4' );

	/**
	 * The statuses of a transaction a void ends: an authorization, a capture or a refund not yet settled, or one held for review (AuthorizeNetCodes::TRANSACTION_STATUSES).
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const UNSETTLED = array( 'authorizedPendingCapture', 'capturedPendingSettlement', 'refundPendingSettlement', 'FDSPendingReview', 'FDSAuthorizedPendingReview' );

	/**
	 * The transaction types that make a transaction: an authorization and a refund.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private const CREATES = array( 'authOnlyTransaction', 'refundTransaction' );

	/**
	 * The shape of a store uuid.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

	/**
	 * Returns the transactions recorded exchanges made: each authorization or refund Authorize.Net approved or held, with the uuid of the key it echoed.
	 *
	 * @since 0.2.0
	 *
	 * @param list<array<mixed>> $exchanges The exchanges, as a tape keeps them.
	 * @return array<string, string> Each store uuid, by the transaction's id.
	 */
	public static function createdBy( array $exchanges ): array {
		$created = array();

		foreach ( $exchanges as $exchange ) {
			$request = json_decode( (string) ( $exchange['request']['body'] ?? '' ), true );
			$type    = is_array( $request ) ? ( $request['createTransactionRequest']['transactionRequest']['transactionType'] ?? null ) : null;

			if ( ! in_array( $type, self::CREATES, true ) ) {
				continue;
			}

			$body     = (string) ( $exchange['response']['body'] ?? '' );
			$answer   = json_decode( str_starts_with( $body, self::BYTE_ORDER_MARK ) ? substr( $body, strlen( self::BYTE_ORDER_MARK ) ) : $body, true );
			$response = is_array( $answer ) && is_array( $answer['transactionResponse'] ?? null ) ? $answer['transactionResponse'] : array();
			$transId  = is_scalar( $response['transId'] ?? null ) ? (string) $response['transId'] : '';
			$code     = is_scalar( $response['responseCode'] ?? null ) ? (string) $response['responseCode'] : '';
			$uuid     = self::echoedKey( $response );

			if ( 1 === preg_match( self::TRANS_ID, $transId ) && in_array( $code, self::MADE, true ) && 1 === preg_match( self::UUID, $uuid ) ) {
				$created[ $transId ] = $uuid;
			}
		}

		return $created;
	}

	/**
	 * Returns the key an answer echoes in its user field, as ApiAnswer::userField() reads it: a list of fields, or the request's own wrapping.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $response The transaction's answer.
	 * @return string The key; empty when it echoes none, or more than one.
	 */
	private static function echoedKey( array $response ): string {
		$fields = (array) ( $response['userFields']['userField'] ?? $response['userFields'] ?? array() );
		$keys   = array();

		foreach ( $fields as $field ) {
			if ( is_array( $field ) && self::KEY_FIELD === ( $field['name'] ?? null ) && is_string( $field['value'] ?? null ) ) {
				$keys[] = $field['value'];
			}
		}

		return 1 === count( $keys ) ? $keys[0] : '';
	}

	/**
	 * Returns the run's transactions the clean-up voids: those Authorize.Net says are the run's and still unsettled.
	 *
	 * @since 0.2.0
	 *
	 * @param array<int|string, string>       $runList      Each store uuid, by the transaction's id, which PHP keeps as an integer key.
	 * @param array<int|string, array<mixed>> $transactions Each transaction as read, by its id.
	 * @return list<string> The transactions' ids.
	 */
	public static function toVoid( array $runList, array $transactions ): array {
		$void = array();

		foreach ( $transactions as $transId => $transaction ) {
			$uuid = $runList[ $transId ] ?? null;

			if ( null !== $uuid && self::isRuns( $transaction, $uuid ) && in_array( Fields::text( $transaction, 'transactionStatus' ), self::UNSETTLED, true ) ) {
				$void[] = (string) $transId;
			}
		}

		return $void;
	}

	/**
	 * Tells whether a transaction is the one the run made for a uuid: an authorization of that intent, or that refund.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $transaction The transaction.
	 * @param string       $uuid        The store uuid.
	 * @return bool True when it is.
	 */
	public static function isRuns( array $transaction, string $uuid ): bool {
		return References::ownTransaction( $transaction, $uuid ) || str_starts_with( (string) Fields::text( $transaction, 'order', 'description' ), 'Refund ' . $uuid . ' of ' );
	}

	/**
	 * Returns the store uuid a transaction's description names it for: an authorization's intent, or a refund's own uuid; null for a description the store does not write.
	 *
	 * For a clean-up that lists what a run made from Authorize.Net's unsettled list when no tape of
	 * it was written, as a recording whose scenario failed before its end writes none.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $transaction The transaction.
	 * @return string|null The uuid.
	 */
	public static function storeUuid( array $transaction ): ?string {
		$description = (string) Fields::text( $transaction, 'order', 'description' );
		$uuid        = 1 === preg_match( '/^Refund (\S+) of /', $description, $refund ) ? $refund[1] : substr( $description, -36 );

		return 1 === preg_match( self::UUID, $uuid ) && self::isRuns( $transaction, $uuid ) ? $uuid : null;
	}
}
