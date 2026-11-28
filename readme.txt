=== SEOCart Gateway for Authorize.Net ===
Contributors: cirkuitnet
Tags: seocart, payments
Requires at least: 7.1
Tested up to: 7.1
Requires PHP: 8.3
Stable tag: 0.1.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

SEOCart Gateway for Authorize.Net connects the SEOCart store plugin to Authorize.Net.

== Description ==

SEOCart Gateway for Authorize.Net is a free extension of SEOCart, the free, open-source store plugin for WordPress. It needs SEOCart, installed and active.

It takes card payments through Authorize.Net, with your own Authorize.Net account and Accept, Authorize.Net's way of taking a card: the shopper's card is turned into a one-time token by Authorize.Net's own script in the shopper's browser, so card details never reach your site. A payment is authorized when the order is placed, and captured later, in full or in part, or voided. A captured payment can be refunded: in full at any time, and in part once Authorize.Net has settled it in its daily batch. Until then, a refund of the whole payment cancels it, and a refund of a part is declined, to be asked for again once the payment has settled. A payment your Authorize.Net fraud filters hold for review waits until you approve or decline it in Authorize.Net's Merchant Interface.

Authorize.Net reports what happens to each payment through a webhook, which you create yourself. In the Merchant Interface, generate a Signature Key (Account, Settings, API Credentials & Keys) and paste it into the extension's settings, then add a webhook (Account, Settings, Webhooks) pointing at your site's address `https://<your site>/wp-json/seocart/v1/webhooks/authorize_net/live` (or `/test` for your sandbox account), with the events net.authorize.payment.authorization.created, net.authorize.payment.priorAuthCapture.created, net.authorize.payment.fraud.approved, net.authorize.payment.fraud.declined, net.authorize.payment.fraud.held, net.authorize.payment.void.created, net.authorize.payment.refund.created, net.authorize.payment.authcapture.created and net.authorize.payment.capture.created. The store takes the authorizations and the fraud filters' decisions on payments held for review from these events; the other events change nothing, and a capture is recorded from Authorize.Net's answer to the store's own request. Each delivery is checked against its signature on your site before anything of it is read. Webhook deliveries have so far been tested only as Authorize.Net's documentation describes them, signed by the extension's own tests. No delivery from Authorize.Net itself has yet been checked, so the signature header, the form of the Signature Key and the events' names and fields are not yet verified against a real one.

What the store does not see: a capture, a refund or a void you make in Authorize.Net's Merchant Interface is not reflected in the store. Capture and refund from the store; a payment you void at Authorize.Net is found when the store next captures it, which Authorize.Net then declines.

It has a test mode, for Authorize.Net's sandbox, and a live mode, each with its own API login ID, transaction key, public client key and Signature Key. It takes payments for Authorize.Net accounts in the United States, in US dollars. Your account must not be in Authorize.Net's own Test Mode, in which it approves every payment and holds no money: the extension refuses such an approval.

To try it in test mode, use Authorize.Net's sandbox test card 4111 1111 1111 1111 with any future expiry date and any three-digit security code (https://developer.authorize.net/hello_world/testing_guide.html). In the sandbox, a billing postcode of 46282 makes Authorize.Net decline the payment.

== Installation ==

1. Install and activate SEOCart.
2. In your site's dashboard, go to **Store > Extensions**, find SEOCart Gateway for Authorize.Net and select **Install**, then **Activate**.
3. Or install it from WordPress.org: go to **Plugins > Add Plugin**, search for "SEOCart Gateway for Authorize.Net", then select **Install Now** and **Activate**.

== External services ==

SEOCart connects to the external services listed below, each only for the purpose stated and only under the condition stated. It contacts no other server.

= Authorize.Net =

Authorize.Net is a payment gateway. SEOCart Gateway for Authorize.Net uses its API to authorize the store's card payments, to capture, void and refund them, and to look up a payment or a refund whose answer was lost.

* Endpoint: `https://api.authorize.net/*`
* Data sent: The account's API login ID and transaction key; the payment's amount and currency; the one-time payment token Authorize.Net's own script made in the shopper's browser, which holds the card and is never a card number; the order's number and SEOCart's references for the payment and its refunds; the billing name, company and address the shopper gave; and, for a refund of a settled payment, the card's last four digits as Authorize.Net masked them. No email address, phone number or IP address.
* When: When a customer places an order paid by card through Authorize.Net; when SEOCart checks a payment or a refund whose answer it did not receive; and when an order's payment is captured, voided or refunded. Nothing is sent before Authorize.Net is configured.
* Terms of use: https://www.authorize.net/about-us/terms.html
* Privacy policy: https://www.visa.com/privacy

= Authorize.Net (sandbox) =

Authorize.Net is a payment gateway. SEOCart Gateway for Authorize.Net uses its API to authorize the store's card payments, to capture, void and refund them, and to look up a payment or a refund whose answer was lost.

* Endpoint: `https://apitest.authorize.net/*`
* Data sent: The account's API login ID and transaction key; the payment's amount and currency; the one-time payment token Authorize.Net's own script made in the shopper's browser, which holds the card and is never a card number; the order's number and SEOCart's references for the payment and its refunds; the billing name, company and address the shopper gave; and, for a refund of a settled payment, the card's last four digits as Authorize.Net masked them. No email address, phone number or IP address.
* When: When a customer places an order paid by card through Authorize.Net; when SEOCart checks a payment or a refund whose answer it did not receive; and when an order's payment is captured, voided or refunded. Nothing is sent before Authorize.Net is configured.
* Terms of use: https://www.authorize.net/about-us/terms.html
* Privacy policy: https://www.visa.com/privacy

== Source code and build steps ==

The complete, human-readable source code of this plugin is public at https://github.com/cirkuitnet/seocart-gateway-for-authorize-net. It is built with SEOCart's tools, from a SEOCart checkout beside it: `php ../seocart/bin/build-zip.php --plugin=.` assembles the installable zip in `dist/`.

== Changelog ==

= 0.1.0 =
* The extension's starting point. It does not do anything yet.
