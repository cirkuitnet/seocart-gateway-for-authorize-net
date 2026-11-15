<?php
/**
 * FakeAuthorizeNet: Authorize.Net's API, for unit tests
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support;

use SEOCart\Contracts\HttpClient;
use SEOCart\Contracts\OutboundRequest;
use SEOCart\Contracts\OutboundResponse;
use SEOCart\Contracts\TransportFailure;
use SEOCart\GatewayForAuthorizeNet\ApiAnswer;

/**
 * Stands in for SEOCart's HTTP client: answers each request with the next answer queued for its kind, and records every request.
 *
 * A request's kind is the one key of its body, and for a createTransactionRequest its transaction
 * type too, such as `createTransactionRequest:voidTransaction` or `getTransactionDetailsRequest`.
 * A request nothing was queued for fails the test: the gateway sent something the test did not
 * expect. Every body served is kept, with the byte-order mark Authorize.Net begins its answers
 * with, so a test can check that none of it reached a log.
 *
 * @since 0.2.0
 */
final class FakeAuthorizeNet implements HttpClient {

	/**
	 * The kind of an authorization.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const AUTHORIZE = 'createTransactionRequest:authOnlyTransaction';

	/**
	 * The kind of a capture.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CAPTURE = 'createTransactionRequest:priorAuthCaptureTransaction';

	/**
	 * The kind of a void.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const VOID = 'createTransactionRequest:voidTransaction';

	/**
	 * The kind of a refund.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND = 'createTransactionRequest:refundTransaction';

	/**
	 * The kind of a read of one transaction.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const DETAILS = 'getTransactionDetailsRequest';

	/**
	 * The kind of a read of a page of the unsettled transactions.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const UNSETTLED = 'getUnsettledTransactionListRequest';

	/**
	 * Every request received, in order.
	 *
	 * @since 0.2.0
	 *
	 * @var list<OutboundRequest>
	 */
	public array $requests = array();

	/**
	 * Every body served, in order.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public array $served = array();

	/**
	 * The answers waiting, in order.
	 *
	 * @since 0.2.0
	 *
	 * @var list<array{kind: string, status: int, body: string, failure: string|null}>
	 */
	private array $queue = array();

	/**
	 * Queues an answer, with the byte-order mark Authorize.Net begins its answers with.
	 *
	 * @since 0.2.0
	 *
	 * @param string $kind   The request's kind.
	 * @param string $body   The body, without the mark.
	 * @param int    $status Optional. The HTTP status. Default 200, as Authorize.Net answers whatever happened.
	 * @return self The client.
	 */
	public function answer( string $kind, string $body, int $status = 200 ): self {
		$this->queue[] = array(
			'kind'    => $kind,
			'status'  => $status,
			'body'    => ApiAnswer::BYTE_ORDER_MARK . $body,
			'failure' => null,
		);

		return $this;
	}

	/**
	 * Queues a request that gets no answer.
	 *
	 * @since 0.2.0
	 *
	 * @param string $kind    The request's kind.
	 * @param string $failure Optional. The TransportFailure kind. Default a timeout.
	 * @return self The client.
	 */
	public function fail( string $kind, string $failure = TransportFailure::TIMEOUT ): self {
		$this->queue[] = array(
			'kind'    => $kind,
			'status'  => 0,
			'body'    => '',
			'failure' => $failure,
		);

		return $this;
	}

	/**
	 * Answers a request with the first answer queued for its kind.
	 *
	 * @since 0.2.0
	 *
	 * @throws TransportFailure When the answer queued is a failure.
	 * @throws \LogicException  When nothing was queued for the request.
	 *
	 * @param OutboundRequest $request The request.
	 * @return OutboundResponse The answer.
	 */
	public function send( OutboundRequest $request ): OutboundResponse {
		$this->requests[] = $request;
		$kind             = self::kindOf( $request );

		foreach ( $this->queue as $index => $queued ) {
			if ( $queued['kind'] !== $kind ) {
				continue;
			}

			array_splice( $this->queue, $index, 1 );

			if ( null !== $queued['failure'] ) {
				throw new TransportFailure( $queued['failure'], (string) parse_url( $request->url, PHP_URL_HOST ) );
			}

			$this->served[] = $queued['body'];

			return new OutboundResponse( $queued['status'], array( 'content-type' => 'application/json; charset=utf-8' ), $queued['body'] );
		}

		throw new \LogicException( "The gateway sent {$kind}, which the test did not expect." );
	}

	/**
	 * Returns the kind of each request, in order.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The kinds.
	 */
	public function sent(): array {
		return array_map( static fn( OutboundRequest $request ): string => self::kindOf( $request ), $this->requests );
	}

	/**
	 * Returns a request's body, decoded, below its one key.
	 *
	 * @since 0.2.0
	 *
	 * @param int $index Optional. The request's position, from 0; negative counts from the end. Default the last.
	 * @return array<mixed> The body below its key.
	 */
	public function body( int $index = -1 ): array {
		$request = $this->requests[ $index < 0 ? count( $this->requests ) + $index : $index ];
		$decoded = (array) json_decode( (string) $request->body, true );

		return (array) reset( $decoded );
	}

	/**
	 * Returns a request's raw body.
	 *
	 * @since 0.2.0
	 *
	 * @param int $index Optional. The request's position, from 0; negative counts from the end. Default the last.
	 * @return string The body.
	 */
	public function raw( int $index = -1 ): string {
		return (string) $this->requests[ $index < 0 ? count( $this->requests ) + $index : $index ]->body;
	}

	/**
	 * Tells whether every queued answer was asked for.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True when the queue is empty.
	 */
	public function isDrained(): bool {
		return array() === $this->queue;
	}

	/**
	 * Returns a request's kind: its body's one key, and a transaction's type.
	 *
	 * @since 0.2.0
	 *
	 * @param OutboundRequest $request The request.
	 * @return string The kind.
	 */
	public static function kindOf( OutboundRequest $request ): string {
		$decoded = json_decode( (string) $request->body, true );
		$name    = is_array( $decoded ) ? (string) array_key_first( $decoded ) : '';
		$type    = is_array( $decoded ) ? ( $decoded[ $name ]['transactionRequest']['transactionType'] ?? null ) : null;

		return is_string( $type ) ? $name . ':' . $type : $name;
	}
}
