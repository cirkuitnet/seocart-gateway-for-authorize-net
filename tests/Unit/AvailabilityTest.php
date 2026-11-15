<?php
/**
 * Tests when the gateway is offered
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use SEOCart\Contracts\Payment\AvailabilityContext;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\GatewayTestCase;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;

/**
 * The gateway is offered when the mode's API login id and public client key are set, in US
 * dollars, for 0.01 to 99,999.99, and it reads nothing else: no request, no setting, no secret.
 *
 * Planted violation, shown red and removed: the client key left out of the check fails
 * test_the_two_public_settings_must_be_set.
 *
 * @since 0.2.0
 */
final class AvailabilityTest extends GatewayTestCase {

	/**
	 * Tests the settings.
	 *
	 * @since 0.2.0
	 */
	public function test_the_two_public_settings_must_be_set(): void {
		$this->assertTrue( $this->gateway->isAvailable( self::context( 2000 ) ) );
		$this->assertFalse( $this->gateway->isAvailable( self::context( 2000, array( 'client_key' => '' ) ) ) );
		$this->assertFalse( $this->gateway->isAvailable( self::context( 2000, array( 'client_key' => null ) ) ) );
		$this->assertFalse( $this->gateway->isAvailable( self::context( 2000, array( 'api_login_id' => '' ) ) ) );
		$this->assertSame( array(), $this->context->anet->requests );
		$this->assertSame( array(), $this->context->reads );
	}

	/**
	 * Tests the amounts and the currency.
	 *
	 * @since 0.2.0
	 */
	public function test_the_amount_and_the_currency(): void {
		$this->assertTrue( $this->gateway->isAvailable( self::context( 1 ) ) );
		$this->assertTrue( $this->gateway->isAvailable( self::context( 9999999 ) ) );
		$this->assertFalse( $this->gateway->isAvailable( self::context( 0 ) ) );
		$this->assertFalse( $this->gateway->isAvailable( self::context( 10000000 ) ) );
		$this->assertFalse( $this->gateway->isAvailable( self::context( 2000, array(), 'EUR' ) ) );
	}

	/**
	 * Returns an availability context.
	 *
	 * @since 0.2.0
	 *
	 * @param int                        $minor    The amount in minor units.
	 * @param array<string, string|null> $account  Changes to the mode's public settings.
	 * @param string                     $currency Optional. The currency. Default USD.
	 * @return AvailabilityContext The context.
	 */
	private static function context( int $minor, array $account = array(), string $currency = 'USD' ): AvailabilityContext {
		return new AvailabilityContext(
			Currency::of( $currency ),
			Money::of( $minor, Currency::of( $currency ) ),
			'US',
			'storefront',
			Mode::Test,
			$account + array(
				'api_login_id'    => 'UnitTestLogin',
				'client_key'      => 'UnitTestPublicClientKeyOfTheTestMode',
				'account_country' => 'US',
			)
		);
	}
}
