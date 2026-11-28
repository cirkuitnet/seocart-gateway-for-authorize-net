<?php
/**
 * AuthorizeNetTestApi: the live tests' and the commands' own requests to Authorize.Net's sandbox
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Integration\Live;

use SEOCart\Contracts\OutboundRequest;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\GatewayForAuthorizeNet\ApiAnswer;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetApi;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\RequestBodies;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\SandboxContext;

/**
 * Asks Authorize.Net's sandbox what the gateway never asks, and voids what a run made, through the gateway's own client.
 *
 * Owns one fact: the requests of the tests and the commands that are not the gateway's operations:
 * the account's details (its currencies, whether it is in Test Mode, its public client key), a
 * transaction or a page of the unsettled ones read by the commands, the settled batches and their
 * transactions, and a void of a transaction a run made. Every request goes through AuthorizeNetApi,
 * with the test mode's credentials, to the sandbox alone (SandboxContext).
 *
 * @since 0.2.0
 */
final class AuthorizeNetTestApi {

	/**
	 * The context the client is built with.
	 *
	 * @since 0.2.0
	 *
	 * @var SandboxContext
	 */
	private SandboxContext $context;

	/**
	 * The gateway's client.
	 *
	 * @since 0.2.0
	 *
	 * @var AuthorizeNetApi
	 */
	private AuthorizeNetApi $api;

	/**
	 * Builds the client on a context.
	 *
	 * @since 0.2.0
	 *
	 * @param SandboxContext $context The context.
	 */
	public function __construct( SandboxContext $context ) {
		$this->context = $context;
		$this->api     = new AuthorizeNetApi( $context );
	}

	/**
	 * Builds the client on a settings file of the test mode.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException When the file cannot be used (SandboxContext::settingsOf()).
	 *
	 * @param string $file The settings file.
	 * @return self The client.
	 */
	public static function fromSettingsFile( string $file ): self {
		return new self( SandboxContext::fromSettingsFile( $file ) );
	}

	/**
	 * Returns the context, which the gateway's other classes are built with.
	 *
	 * @since 0.2.0
	 *
	 * @return SandboxContext The context.
	 */
	public function context(): SandboxContext {
		return $this->context;
	}

	/**
	 * Sends one request to the sandbox.
	 *
	 * @since 0.2.0
	 *
	 * @param string       $request The request's name.
	 * @param array<mixed> $fields  What follows the credentials.
	 * @return ApiAnswer The answer.
	 */
	public function send( string $request, array $fields = array() ): ApiAnswer {
		return $this->api->send( Mode::Test, 'live_test', $request, $fields );
	}

	/**
	 * Reads the account's details: its currencies, whether it is in Test Mode, its public client key.
	 *
	 * @since 0.2.0
	 *
	 * @return ApiAnswer The answer.
	 */
	public function merchantDetails(): ApiAnswer {
		return $this->send( 'getMerchantDetailsRequest' );
	}

	/**
	 * Reads one transaction.
	 *
	 * @since 0.2.0
	 *
	 * @param string $transId The transaction.
	 * @return ApiAnswer The answer.
	 */
	public function details( string $transId ): ApiAnswer {
		return $this->send( 'getTransactionDetailsRequest', RequestBodies::details( $transId ) );
	}

	/**
	 * Reads one page of the unsettled transactions, the newest first.
	 *
	 * @since 0.2.0
	 *
	 * @param int $page  The page, from 1.
	 * @param int $limit Optional. How many a page holds. Default 1000.
	 * @return ApiAnswer The answer.
	 */
	public function unsettled( int $page, int $limit = 1000 ): ApiAnswer {
		return $this->send( 'getUnsettledTransactionListRequest', RequestBodies::unsettled( $page, $limit ) );
	}

	/**
	 * Voids a transaction a run made, under a key of the run's.
	 *
	 * @since 0.2.0
	 *
	 * @param string $transId The transaction.
	 * @param string $key     The void's key.
	 * @return ApiAnswer The answer.
	 */
	public function void( string $transId, string $key ): ApiAnswer {
		return $this->send( 'createTransactionRequest', RequestBodies::void( $transId, $key ) );
	}

	/**
	 * Reads a resource of Authorize.Net's Webhooks API in the sandbox, such as `webhooks` or `notifications/<id>`, with the test mode's login ID and transaction key as its HTTP Basic credentials.
	 *
	 * The Webhooks API is a REST API of its own beside the one the gateway calls, on the same host;
	 * only the live tests read it, and they read it alone: nothing here creates, changes or removes a
	 * webhook.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException When Authorize.Net answered no JSON with HTTP 200.
	 *
	 * @param string $path The resource, after `/rest/v1/`.
	 * @return array<mixed> The answer, decoded.
	 */
	public function rest( string $path ): array {
		$settings    = $this->context->settings( Mode::Test );
		$credentials = (string) $settings->value( Gateway::API_LOGIN_ID ) . ':' . $settings->secret( Gateway::TRANSACTION_KEY );
		$response    = $this->context->http()->send(
			new OutboundRequest(
				Gateway::apiHostId( Mode::Test ),
				'GET',
				Gateway::apiBase( Mode::Test ) . 'rest/v1/' . $path,
				array(
					'Authorization' => 'Basic ' . base64_encode( $credentials ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic credentials are base64 by definition.
					'Accept'        => 'application/json',
				)
			)
		);
		$body        = str_starts_with( $response->body, ApiAnswer::BYTE_ORDER_MARK ) ? substr( $response->body, strlen( ApiAnswer::BYTE_ORDER_MARK ) ) : $response->body;
		$decoded     = json_decode( $body, true );

		if ( 200 !== $response->status || ! is_array( $decoded ) ) {
			throw new \RuntimeException( sprintf( 'Authorize.Net\'s Webhooks API answered HTTP %d with no JSON the tests read.', $response->status ) );
		}

		return $decoded;
	}

	/**
	 * Reads the settled batches of a period of at most 31 days.
	 *
	 * @since 0.2.0
	 *
	 * @param \DateTimeImmutable $first The first day, UTC.
	 * @param \DateTimeImmutable $last  The last day, UTC.
	 * @return ApiAnswer The answer.
	 */
	public function settledBatches( \DateTimeImmutable $first, \DateTimeImmutable $last ): ApiAnswer {
		return $this->send(
			'getSettledBatchListRequest',
			array(
				'includeStatistics'   => 'false',
				'firstSettlementDate' => $first->format( 'Y-m-d\TH:i:s\Z' ),
				'lastSettlementDate'  => $last->format( 'Y-m-d\TH:i:s\Z' ),
			)
		);
	}

	/**
	 * Reads one page of a settled batch's transactions.
	 *
	 * @since 0.2.0
	 *
	 * @param string $batchId The batch.
	 * @param int    $page    The page, from 1.
	 * @return ApiAnswer The answer.
	 */
	public function batchTransactions( string $batchId, int $page ): ApiAnswer {
		return $this->send(
			'getTransactionListRequest',
			array( 'batchId' => $batchId ) + RequestBodies::unsettled( $page, 1000 )
		);
	}
}
