<?php
/**
 * Tests how a request to Authorize.Net is made
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\TransportFailure;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetApi;
use SEOCart\GatewayForAuthorizeNet\RequestBodies;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\FakeAuthorizeNet;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\FakeContext;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\GatewayTestCase;

/**
 * Every request is one POST of one JSON object to `/xml/v1/request.api` on the mode's host, its one
 * key naming it, the mode's login id and transaction key first; it is sent once, whatever comes
 * back; an answer is read from its body; no answer, an answer that is not one JSON object, and
 * credentials Authorize.Net refuses are GatewayUnavailable, logged with the request, the mode and
 * the status, never the key.
 *
 * Planted violations, each shown red and removed: the live host used in test mode fails
 * test_one_post_to_the_modes_host_with_the_credentials_first; a request sent again after a timeout
 * fails test_a_request_that_gets_no_answer_is_never_sent_again.
 *
 * @since 0.2.0
 */
final class AuthorizeNetApiTest extends GatewayTestCase {

	/**
	 * Tests the request.
	 *
	 * @since 0.2.0
	 */
	public function test_one_post_to_the_modes_host_with_the_credentials_first(): void {
		foreach ( array( Mode::Test, Mode::Live ) as $mode ) {
			$this->context->anet->answer( FakeAuthorizeNet::DETAILS, '{"transaction":{"transId":"120012345678"},"messages":{"resultCode":"Ok","message":[{"code":"I00001","text":"Successful."}]}}' );

			$answer  = ( new AuthorizeNetApi( $this->context ) )->send( $mode, 'query', 'getTransactionDetailsRequest', RequestBodies::details( '120012345678' ) );
			$request = $this->context->anet->requests[ count( $this->context->anet->requests ) - 1 ];
			$login   = $this->context->settings[ $mode->value ]['api_login_id'];
			$key     = $this->context->settings[ $mode->value ]['transaction_key'];

			$this->assertTrue( $answer->isOk() );
			$this->assertSame( 'POST', $request->method );
			$this->assertSame( Mode::Test === $mode ? 'https://apitest.authorize.net/xml/v1/request.api' : 'https://api.authorize.net/xml/v1/request.api', $request->url );
			$this->assertSame( Mode::Test === $mode ? 'authorize-net-api-sandbox' : 'authorize-net-api-live', $request->hostId );
			$this->assertSame( array( 'Content-Type' => 'application/json' ), $request->headers );
			$this->assertSame( '{"getTransactionDetailsRequest":{"merchantAuthentication":{"name":"' . $login . '","transactionKey":"' . $key . '"},"transId":"120012345678"}}', $request->body );
		}

		$this->assertSame( array( 'test/api_login_id', 'test/transaction_key', 'live/api_login_id', 'live/transaction_key' ), $this->context->reads );
	}

	/**
	 * Tests a request that gets no answer.
	 *
	 * @since 0.2.0
	 */
	public function test_a_request_that_gets_no_answer_is_never_sent_again(): void {
		$this->context->anet->fail( FakeAuthorizeNet::DETAILS, TransportFailure::TIMEOUT );

		$this->unavailable( fn() => ( new AuthorizeNetApi( $this->context ) )->send( Mode::Test, 'query', 'getTransactionDetailsRequest', RequestBodies::details( '120012345678' ) ) );

		$this->assertCount( 1, $this->context->anet->requests );
		$this->assertSame(
			array(
				'operation' => 'query',
				'request'   => 'getTransactionDetailsRequest',
				'mode'      => 'test',
				'failure'   => 'timeout',
			),
			$this->context->log->contextOf( 'authorize_net.unavailable' )
		);
	}

	/**
	 * Tests answers that are not one JSON object.
	 *
	 * @since 0.2.0
	 */
	public function test_an_answer_that_is_not_one_json_object_is_no_answer(): void {
		foreach ( array( '<html>502 Bad Gateway</html>', '[]', '' ) as $body ) {
			$this->context->anet->answer( FakeAuthorizeNet::DETAILS, $body, 502 );

			$this->unavailable( fn() => ( new AuthorizeNetApi( $this->context ) )->send( Mode::Test, 'query', 'getTransactionDetailsRequest', RequestBodies::details( '120012345678' ) ) );
		}

		$this->assertSame( 502, $this->context->log->contextOf( 'authorize_net.unavailable' )['http_status'] ?? null );
		$this->assertCount( 3, $this->context->anet->requests );
	}

	/**
	 * Tests credentials Authorize.Net refuses, and a login id never set.
	 *
	 * @since 0.2.0
	 */
	public function test_refused_or_missing_credentials_are_no_answer(): void {
		$this->context->anet->answer( FakeAuthorizeNet::DETAILS, '{"messages":{"resultCode":"Error","message":[{"code":"E00007","text":"User authentication failed due to invalid authentication values."}]}}' );

		$this->unavailable( fn() => ( new AuthorizeNetApi( $this->context ) )->send( Mode::Test, 'query', 'getTransactionDetailsRequest', RequestBodies::details( '120012345678' ) ) );

		$this->assertSame( 'error', $this->context->log->levelOf( 'authorize_net.credentials_refused' ) );
		$this->assertSame( 'E00007', $this->context->log->contextOf( 'authorize_net.credentials_refused' )['message_code'] ?? null );

		$this->context->settings['test']['api_login_id'] = '';

		$this->unavailable( fn() => ( new AuthorizeNetApi( $this->context ) )->send( Mode::Test, 'query', 'getTransactionDetailsRequest', RequestBodies::details( '120012345678' ) ) );

		$this->assertCount( 1, $this->context->anet->requests );
		$this->assertContains( 'authorize_net.not_configured', $this->context->log->codes() );
	}

	/**
	 * Tests a request of a name the gateway does not send.
	 *
	 * @since 0.2.0
	 */
	public function test_a_request_of_another_name_is_never_sent(): void {
		$this->unavailable( fn() => ( new AuthorizeNetApi( $this->context ) )->send( Mode::Test, 'query', 'deleteCustomerProfileRequest', array() ) );

		$this->assertSame( array(), $this->context->anet->requests );
		$this->assertSame( FakeContext::TEST_KEY, $this->context->settings['test']['transaction_key'] );
	}
}
