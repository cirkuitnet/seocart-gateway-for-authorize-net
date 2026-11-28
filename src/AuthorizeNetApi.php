<?php
/**
 * AuthorizeNetApi: every request the gateway sends to Authorize.Net's API
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Contracts\ExtensionContext;
use SEOCart\Contracts\OutboundRequest;
use SEOCart\Contracts\Payment\GatewayUnavailable;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\TransportFailure;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report a failed call to SEOCart's payment service; they are never HTML.

/**
 * Sends one named request to Authorize.Net's API, through the HTTP client SEOCart gives the gateway, and says what came back.
 *
 * Owns one fact: how a request to Authorize.Net is made. Every request, the reads included, is a
 * POST of one JSON object to `/xml/v1/request.api`, whose one key names the request; the mode names
 * the host, the sandbox's for test mode and Authorize.Net's own for live mode, so a live credential
 * never meets the sandbox. The credentials travel in the body, first, as Authorize.Net's schema
 * orders them: the mode's API login id and its transaction key, opened for this call only. A request
 * is sent once: nothing here sends it again, on any answer or failure.
 *
 * An answer is an ApiAnswer, read from its body whatever the HTTP status (Authorize.Net answers 200
 * whatever happened). No answer, a body that is not one JSON object, or credentials Authorize.Net
 * refuses is a GatewayUnavailable: SEOCart then applies nothing and asks again later, by a read.
 *
 * The log lines say which request, which mode and which status, and of an answer only its codes as
 * AuthorizeNetCodes allows them: never a header, a body, a message's text or a credential.
 *
 * @since 0.2.0
 */
final class AuthorizeNetApi {

	/**
	 * The one path of Authorize.Net's API.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const PATH = 'xml/v1/request.api';

	/**
	 * What SEOCart gives the gateway: its HTTP client, its settings, its logger.
	 *
	 * @since 0.2.0
	 *
	 * @var ExtensionContext
	 */
	private ExtensionContext $context;

	/**
	 * Builds the client. Sends nothing and reads nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param ExtensionContext $context What SEOCart gives the gateway.
	 */
	public function __construct( ExtensionContext $context ) {
		$this->context = $context;
	}

	/**
	 * Sends one request, with the mode's credentials first in its body.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the mode's API login id is not set or its transaction key does not open, the
	 *                            request got no answer, the answer is not one JSON object, or Authorize.Net refused
	 *                            the credentials or the account.
	 *
	 * @param Mode         $mode      The mode, which names the host and the credentials.
	 * @param string       $operation The operation the request is for, for the log, such as `capture`.
	 * @param string       $request   The request's name, one of AuthorizeNetCodes::REQUEST_NAMES.
	 * @param array<mixed> $fields    What follows the credentials in the request, in the schema's order (RequestBodies).
	 * @return ApiAnswer The answer.
	 */
	public function send( Mode $mode, string $operation, string $request, array $fields ): ApiAnswer {
		$line = array(
			'operation' => $operation,
			'request'   => in_array( $request, AuthorizeNetCodes::REQUEST_NAMES, true ) ? $request : null,
			'mode'      => $mode->value,
		);

		if ( null === $line['request'] ) {
			throw new GatewayUnavailable( 'An Authorize.Net request was asked for by a name the gateway does not send, so nothing was sent.' );
		}

		$body = self::json( array( $request => array( 'merchantAuthentication' => $this->credentials( $mode ) ) + $fields ) );

		try {
			$response = $this->context->http()->send( new OutboundRequest( Gateway::apiHostId( $mode ), 'POST', Gateway::apiBase( $mode ) . self::PATH, array( 'Content-Type' => 'application/json' ), $body ) );
		} catch ( TransportFailure $failure ) {
			$this->context->logger()->warning( 'authorize_net.unavailable', 'A request to Authorize.Net got no answer; nothing is sent again.', $line + array( 'failure' => $failure->kind ) );

			throw new GatewayUnavailable( 'A request to Authorize.Net got no answer.', 0, $failure );
		}

		try {
			$answer = ApiAnswer::read( $response->status, $response->body );
		} catch ( \UnexpectedValueException $unreadable ) {
			$this->context->logger()->warning( 'authorize_net.unavailable', 'Authorize.Net answered with a body that is not one JSON object.', $line + array( 'http_status' => $response->status ) );

			throw new GatewayUnavailable( sprintf( 'Authorize.Net answered HTTP %d with a body that could not be read.', $response->status ), 0, $unreadable );
		}

		if ( ! $answer->isOk() && in_array( $answer->messageCode(), AuthorizeNetCodes::CONFIGURATION_MESSAGES, true ) ) {
			$this->context->logger()->error(
				'authorize_net.credentials_refused',
				'Authorize.Net refused the credentials or the account of this mode, so nothing was done.',
				$line + array(
					'http_status'  => $response->status,
					'message_code' => $answer->messageCode(),
				)
			);

			throw new GatewayUnavailable( sprintf( 'Authorize.Net refused the %s mode\'s credentials or account.', $mode->value ) );
		}

		return $answer;
	}

	/**
	 * Reads one transaction as Authorize.Net holds it: its status, its amounts, its order and its masked card.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the request failed as send() says, or Authorize.Net refused the read, such as for an id it does not know.
	 *
	 * @param Mode   $mode      The mode.
	 * @param string $operation The operation the read is for, for the log.
	 * @param string $transId   The transaction.
	 * @return array<mixed> The transaction.
	 */
	public function transaction( Mode $mode, string $operation, string $transId ): array {
		$answer      = $this->send( $mode, $operation, 'getTransactionDetailsRequest', RequestBodies::details( $transId ) );
		$transaction = $answer->transaction();

		if ( $answer->isOk() && array() !== $transaction ) {
			return $transaction;
		}

		$this->refusedRead( $mode, $operation, $answer );
	}

	/**
	 * Reads one page of the unsettled transactions, the newest first.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the request failed as send() says, or Authorize.Net refused the read.
	 *
	 * @param Mode   $mode      The mode.
	 * @param string $operation The operation the read is for, for the log.
	 * @param int    $page      The page, from 1.
	 * @param int    $limit     How many a page holds.
	 * @return ApiAnswer The answer: its `transactions` and `totalNumInResultSet`.
	 */
	public function unsettled( Mode $mode, string $operation, int $page, int $limit ): ApiAnswer {
		$answer = $this->send( $mode, $operation, 'getUnsettledTransactionListRequest', RequestBodies::unsettled( $page, $limit ) );

		return $answer->isOk() ? $answer : $this->refusedRead( $mode, $operation, $answer );
	}

	/**
	 * Logs a read Authorize.Net refused, by its codes, and says that the gateway has no answer.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable Always.
	 *
	 * @param Mode      $mode      The mode.
	 * @param string    $operation The operation the read was for.
	 * @param ApiAnswer $answer    The refusal.
	 * @return never
	 */
	private function refusedRead( Mode $mode, string $operation, ApiAnswer $answer ): never {
		$this->context->logger()->warning(
			'authorize_net.read_refused',
			'Authorize.Net refused a read, so the gateway has no answer.',
			array(
				'operation'    => $operation,
				'mode'         => $mode->value,
				'http_status'  => $answer->status,
				'message_code' => $answer->messageCode(),
			)
		);

		throw new GatewayUnavailable( 'Authorize.Net refused to read what the gateway asked about.' );
	}

	/**
	 * Returns the mode's credentials as the body names them: the API login id, then the transaction key, opened for this call only.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When the API login id is not set, or the transaction key does not open.
	 *
	 * @param Mode $mode The mode.
	 * @return array{name: string, transactionKey: string} The credentials.
	 */
	private function credentials( Mode $mode ): array {
		$settings = $this->context->settings( $mode );
		$login    = $settings->value( Gateway::API_LOGIN_ID );

		if ( ! is_string( $login ) || '' === $login ) {
			$this->context->logger()->error( 'authorize_net.not_configured', 'The API login id of a mode is not set, so nothing was sent.', array( 'mode' => $mode->value ) );

			throw new GatewayUnavailable( sprintf( 'The Authorize.Net setting %1$s of the %2$s mode is not set.', Gateway::API_LOGIN_ID, $mode->value ) );
		}

		return array(
			'name'           => $login,
			'transactionKey' => $settings->secret( Gateway::TRANSACTION_KEY ),
		);
	}

	/**
	 * Encodes a body as JSON, slashes as they are, as Authorize.Net reads them.
	 *
	 * @since 0.2.0
	 *
	 * @throws GatewayUnavailable When it cannot be encoded, which a body the gateway built never is.
	 *
	 * @param array<mixed> $data The body.
	 * @return string The JSON.
	 */
	private static function json( array $data ): string {
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES );

		if ( ! is_string( $json ) ) {
			throw new GatewayUnavailable( 'An Authorize.Net request\'s body could not be encoded, so nothing was sent.' );
		}

		return $json;
	}
}
