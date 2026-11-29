<?php
/**
 * Island: the checkout's Authorize.Net form, as a script the checkout loads
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Checkout\Interfaces\Storefront\PaymentIslands;
use SEOCart\Contracts\OutboundHost;
use SEOCart\Platform\Hooks\EnqueuePaymentIslandsAction;

/**
 * Adds the Authorize.Net form's script, assets/island.js, to a page that shows the checkout's payment methods and offers Authorize.Net.
 *
 * Owns one fact: the Authorize.Net form's script, how the checkout loads it, and what the readme
 * discloses of the Authorize.Net service the shopper's browser reaches through it: Authorize.Net's
 * hosted payment form, its script in each mode (acceptScripts()). The script is SEOCart's kind of
 * payment island (SEOCart's docs/payment-islands.md), shipped as written: it registers with the
 * checkout, and when the order is placed opens Authorize.Net's own form, where the shopper types the
 * card, and hands the store the one-time nonce the form answers.
 *
 * The main file calls listen() once the gateway is registered, which happens only when something
 * needs a payment gateway, so an idle request costs nothing here. SEOCart enqueues the script
 * deferred, in the footer, and only on a page that offers Authorize.Net; its words are translated
 * through WordPress's script translations, so the page also loads wp-i18n. Authorize.Net's script
 * itself is loaded by the form, from Authorize.Net, once the method is shown.
 *
 * @since 0.2.0
 */
final class Island {

	/**
	 * The script's handle.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const HANDLE = 'seocart-gateway-for-authorize-net-island';

	/**
	 * The script, relative to the plugin's directory.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const SCRIPT = 'assets/island.js';

	/**
	 * Listens for a page that shows the checkout's payment methods. Adding the listener again changes nothing.
	 *
	 * @since 0.2.0
	 */
	public static function listen(): void {
		add_action( EnqueuePaymentIslandsAction::NAME, array( self::class, 'enqueue' ) );
	}

	/**
	 * Adds the script to the page, under the plugin's URL and version, with its words' translations; SEOCart enqueues it when the page offers Authorize.Net.
	 *
	 * @since 0.2.0
	 *
	 * @param PaymentIslands $islands The page's payment islands.
	 */
	public static function enqueue( PaymentIslands $islands ): void {
		$main = self::mainFile();

		$islands->add( Gateway::ID, self::HANDLE, plugins_url( self::SCRIPT, $main ), (string) get_file_data( $main, array( 'version' => 'Version' ) )['version'] );

		// Only once SEOCart registered the script: on a page that does not offer Authorize.Net, there is none to translate.
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			wp_set_script_translations( self::HANDLE, 'seocart-gateway-for-authorize-net' );
		}
	}

	/**
	 * Declares Authorize.Net's hosted payment form, which the Authorize.Net form loads in the shopper's browser to take the card, live and in the sandbox, as the readme discloses it.
	 *
	 * Each declaration is the disclosure alone: this site never calls the address, its shoppers'
	 * browsers do, so it is no host of the gateway's and the outbound HTTP client never allows it.
	 * tests/Unit/ExternalServicesTest.php renders them into readme.txt's External services section;
	 * tests/Unit/IslandTest.php holds the script's addresses to their endpoints.
	 *
	 * @since 0.2.0
	 *
	 * @return list<OutboundHost> The declarations: live, then the sandbox.
	 */
	public static function acceptScripts(): array {
		$texts = array(
			'purpose'    => 'Authorize.Net\'s hosted payment form (the AcceptUI form of Accept.js) is a page of Authorize.Net\'s own, which its script loads in a frame from Authorize.Net\'s host when the shopper is shown Authorize.Net as a payment method. SEOCart Gateway for Authorize.Net loads that script on the checkout page, and the form opens over the page when the shopper places the order: the card is typed into Authorize.Net\'s form, never into the store\'s page, and the form answers with a one-time code that stands for the card, which the store then authorizes.',
			'dataSent'   => 'Sent to Authorize.Net by the shopper\'s browser, never by your site: the account\'s API login ID and public client key, and the checkout page\'s origin (its scheme, host and port), which Authorize.Net\'s script hands its form; and the card number, expiry date and security code the shopper types into the form, which the form sends to Authorize.Net\'s API host and Authorize.Net answers with a one-time code. Authorize.Net\'s form page itself loads Google Tag Manager and Google Analytics scripts and sets Cloudflare cookies on Authorize.Net\'s own domain. The plugin and the store\'s page request nothing from Google, and set no cookie or storage item for the form.',
			'sentWhen'   => 'On a checkout page that shows Authorize.Net as a payment method, once it is shown (the form\'s page is loaded then, and again each time the form closes), and when the shopper places the order with it. Nothing is loaded on any other page.',
			'termsUrl'   => 'https://www.authorize.net/about-us/terms.html',
			'privacyUrl' => 'https://www.visa.com/privacy',
		);

		$form = static fn( string $id, string $service, string $endpoint ): OutboundHost => new OutboundHost(
			id: $id,
			service: $service,
			purpose: $texts['purpose'],
			endpoint: $endpoint,
			dataSent: $texts['dataSent'],
			sentWhen: $texts['sentWhen'],
			termsUrl: $texts['termsUrl'],
			privacyUrl: $texts['privacyUrl']
		);

		return array(
			$form( 'authorize-net-acceptui-live', 'Authorize.Net hosted payment form', 'https://js.authorize.net/v3/AcceptUI.js' ),
			$form( 'authorize-net-acceptui-sandbox', 'Authorize.Net hosted payment form (sandbox)', 'https://jstest.authorize.net/v3/AcceptUI.js' ),
		);
	}

	/**
	 * Returns the plugin's main file, whose header holds its version.
	 *
	 * @since 0.2.0
	 *
	 * @return string The path.
	 */
	private static function mainFile(): string {
		return dirname( __DIR__ ) . '/seocart-gateway-for-authorize-net.php';
	}
}
