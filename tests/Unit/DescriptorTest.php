<?php
/**
 * Tests what the gateway declares
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\Contracts\ExtensionContext;
use SEOCart\Contracts\OutboundHost;
use SEOCart\Contracts\Payment\GatewayDescriptor;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\Operations;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\Support\Currency;
use SEOCart\Support\Schema\FieldSpec;
use SEOCart\Support\Schema\Privacy;

/**
 * The gateway is `authorize_net`, written against contract 0.2.0, with test and live modes; the
 * five settings of each mode, the transaction key and the Signature Key secret; one matrix row, a
 * United States account in US dollars, with every operation but 3-D Secure, a second capture and
 * payments without the shopper; no request key, a search by the store's references; and the two
 * hosts of Authorize.Net's API, each with what the readme discloses.
 *
 * Planted violation, shown red and removed: `multi_capture` added to the operations fails
 * test_one_row_a_united_states_account_in_dollars.
 *
 * @since 0.2.0
 */
final class DescriptorTest extends TestCase {

	/**
	 * Tests the id, the contract and the modes.
	 *
	 * @since 0.2.0
	 */
	public function test_the_id_the_contract_and_the_modes(): void {
		$descriptor = $this->descriptor();

		$this->assertSame( 'authorize_net', $descriptor->id );
		$this->assertSame( '0.2.0', $descriptor->contract );
		$this->assertSame( array( Mode::Test, Mode::Live ), $descriptor->modes );
	}

	/**
	 * Tests the settings, their privacy and their limits.
	 *
	 * @since 0.2.0
	 */
	public function test_five_settings_two_of_them_secret(): void {
		$settings = array();

		foreach ( $this->descriptor()->settings as $field ) {
			$settings[ $field->name() ] = array( $field->privacy(), $field->maxLength() );
		}

		$this->assertSame(
			array(
				'api_login_id'    => array( Privacy::Public, 25 ),
				'transaction_key' => array( Privacy::Secret, 64 ),
				'client_key'      => array( Privacy::Public, 255 ),
				'webhook_secret'  => array( Privacy::Secret, 255 ),
				'account_country' => array( Privacy::Public, 2 ),
			),
			$settings
		);

		$country = array_values( array_filter( $this->descriptor()->settings, static fn( FieldSpec $field ): bool => GatewayDescriptor::ACCOUNT_COUNTRY === $field->name() ) )[0];

		$this->assertSame( array( 'US' ), $country->allowedValues() );
	}

	/**
	 * Tests the matrix.
	 *
	 * @since 0.2.0
	 */
	public function test_one_row_a_united_states_account_in_dollars(): void {
		$rows = $this->descriptor()->matrix->rows;

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'USD', 'US' ), array( $rows[0]->currency->code(), $rows[0]->accountCountry ) );
		$this->assertSame(
			array( Operations::AUTHORIZE, Operations::CAPTURE, Operations::PARTIAL_CAPTURE, Operations::VOID, Operations::REFUND, Operations::PARTIAL_REFUND, Operations::QUERY, Operations::QUERY_REFUND, Operations::WEBHOOKS ),
			$rows[0]->operations
		);

		foreach ( array( Operations::SCA, Operations::MULTI_CAPTURE, Operations::OFF_SESSION ) as $operation ) {
			$this->assertFalse( $this->descriptor()->matrix->allows( $operation, Currency::of( 'USD' ), 'US' ), $operation );
		}

		foreach ( array( 'GBP', 'EUR', 'CAD' ) as $code ) {
			$this->assertFalse( $this->descriptor()->matrix->allows( Operations::AUTHORIZE, Currency::of( $code ), 'US' ), $code );
		}
	}

	/**
	 * Tests the idempotency profile.
	 *
	 * @since 0.2.0
	 */
	public function test_no_request_key_and_a_search_by_the_stores_references(): void {
		$profile = $this->descriptor()->idempotency;

		$this->assertSame( array( null, true, 300 ), array( $profile->keyRetentionSeconds, $profile->searchable, $profile->searchDelaySeconds ) );
	}

	/**
	 * Tests the two hosts, by mode.
	 *
	 * @since 0.2.0
	 */
	public function test_the_two_hosts_of_the_api(): void {
		$hosts = array();

		foreach ( $this->descriptor()->hosts as $host ) {
			$hosts[ $host->id ] = array( $host->endpoint, $host->timeoutSeconds );

			foreach ( array( $host->service, $host->purpose, $host->dataSent, $host->sentWhen, $host->termsUrl, $host->privacyUrl ) as $text ) {
				$this->assertNotSame( '', $text );
			}

			$this->assertStringContainsString( 'billing name', $host->dataSent );
		}

		$this->assertSame(
			array(
				'authorize-net-api-live'    => array( 'https://api.authorize.net/*', 30 ),
				'authorize-net-api-sandbox' => array( 'https://apitest.authorize.net/*', 30 ),
			),
			$hosts
		);
		$this->assertSame( 'https://apitest.authorize.net/', Gateway::apiBase( Mode::Test ) );
		$this->assertSame( 'https://api.authorize.net/', Gateway::apiBase( Mode::Live ) );
		$this->assertSame( array( 'authorize-net-api-sandbox', 'authorize-net-api-live' ), array( Gateway::apiHostId( Mode::Test ), Gateway::apiHostId( Mode::Live ) ) );
		$this->assertContainsOnlyInstancesOf( OutboundHost::class, $this->descriptor()->hosts );
	}

	/**
	 * Returns the gateway's descriptor.
	 *
	 * @since 0.2.0
	 *
	 * @return GatewayDescriptor The descriptor.
	 */
	private function descriptor(): GatewayDescriptor {
		return ( new Gateway( $this->createStub( ExtensionContext::class ) ) )->describe();
	}
}
