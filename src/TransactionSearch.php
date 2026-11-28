<?php
/**
 * TransactionSearch: finds a transaction of the store's whose id was lost, by its invoice number
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Contracts\Payment\GatewayUnavailable;
use SEOCart\Contracts\Payment\Mode;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report a failed call to SEOCart's payment service; they are never HTML.

/**
 * Searches Authorize.Net's list of unsettled transactions for the one a request of the store's made, when its answer, and with it the transaction's id, was lost.
 *
 * Owns one fact: how far the gateway looks, and when it may say it found nothing. Authorize.Net
 * cannot be asked for a transaction by a reference of the store's, but lists every transaction not
 * yet settled, the newest first, each with its invoice number, which ends with the store's suffix of
 * the request's key (References::suffix()). The search reads at most PAGES pages of PAGE_SIZE, keeps
 * the entries whose invoice number ends with the suffix, reads each of them (READS at most), and
 * keeps those the caller recognises as the store's (an id is not proof: References::ownTransaction(),
 * References::ownRefund()). It says whether the listing was complete: none found on a complete
 * listing is an answer, none found on an incomplete one is not. Choosing among two of the store's
 * own is never its to do: the caller refuses them. A declined transaction is not listed, and a
 * settled one has left the list.
 *
 * @since 0.2.0
 */
final class TransactionSearch {

	/**
	 * How many transactions a page of the list holds: the most Authorize.Net gives.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const PAGE_SIZE = 1000;

	/**
	 * How many pages are read at most.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const PAGES = 3;

	/**
	 * How many listed transactions are read at most; more listed under one suffix are refused unread.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const READS = 3;

	/**
	 * The gateway's client.
	 *
	 * @since 0.2.0
	 *
	 * @var AuthorizeNetApi
	 */
	private AuthorizeNetApi $api;

	/**
	 * Builds the search on the gateway's client. Sends nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param AuthorizeNetApi $api The client.
	 */
	public function __construct( AuthorizeNetApi $api ) {
		$this->api = $api;
	}

	/**
	 * Finds the store's transactions whose invoice number ends with a suffix.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When a read failed or was refused, or more than READS transactions are listed under the suffix.
	 *
	 * @param Mode     $mode      The mode.
	 * @param string   $operation The operation searching, for the log.
	 * @param string   $suffix    The end of the invoice number (References::suffix()).
	 * @param \Closure $isOwn     Tells whether a transaction read is the store's one: (array $transaction): bool.
	 * @return array{found: list<array<mixed>>, complete: bool} The store's transactions found, and whether every unsettled transaction was listed.
	 *
	 * @phpstan-param \Closure(array<mixed>): bool $isOwn
	 */
	public function find( Mode $mode, string $operation, string $suffix, \Closure $isOwn ): array {
		$candidates = array();
		$complete   = false;

		for ( $page = 1; $page <= self::PAGES && ! $complete; $page++ ) {
			$answer  = $this->api->unsettled( $mode, $operation, $page, self::PAGE_SIZE );
			$entries = Fields::objects( $answer->body, 'transactions' );
			$total   = Fields::text( $answer->body, 'totalNumInResultSet' );

			foreach ( $entries as $entry ) {
				if ( str_ends_with( (string) Fields::text( $entry, 'invoiceNumber' ), $suffix ) ) {
					$candidates[] = AuthorizeNetCodes::transId( Fields::text( $entry, 'transId' ) ) ?? throw new GatewayUnavailable( 'Authorize.Net lists a transaction under a reference of the store\'s with an id the gateway cannot read.' );
				}
			}

			// A short page is the last; so is a full one that reaches the total Authorize.Net counted.
			$complete = count( $entries ) < self::PAGE_SIZE || ( null !== $total && $page * self::PAGE_SIZE >= (int) $total );
		}

		$candidates = array_values( array_unique( $candidates ) );

		if ( count( $candidates ) > self::READS ) {
			throw new GatewayUnavailable( sprintf( 'Authorize.Net lists %d transactions under one reference of the store\'s, more than the gateway reads.', count( $candidates ) ) );
		}

		$found = array();

		foreach ( $candidates as $transId ) {
			$transaction = $this->api->transaction( $mode, $operation, $transId );

			if ( $isOwn( $transaction ) ) {
				$found[] = $transaction;
			}
		}

		return array(
			'found'    => $found,
			'complete' => $complete,
		);
	}
}
