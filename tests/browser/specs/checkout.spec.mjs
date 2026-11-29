// The checkout's Authorize.Net form in a browser: SEOCart's payment host with this plugin's island and Authorize.Net's
// own payment form, on SEOCart's payment fixture page (its tests/E2E/support/payments-page.ts, in the SEOCart checkout
// beside this one), against a site whose Authorize.Net gateway is in test mode, against Authorize.Net's sandbox.
//
// The site is WP_BASE_URL, its administrator WP_USERNAME and WP_PASSWORD, who creates the one product the tests buy and
// trashes it afterwards. The page's configuration takes the gateway's three public settings (the API login ID, the
// public client key and the account's country) from the sandbox settings file SEOCART_TAPE_SETTINGS names, read by
// PHP, which never answers the transaction key or the Signature Key. The run's nonce, SEOCART_TAPE_NONCE, names the
// run's product: without it the tests fail, never skip. The site must trust the runner's own address as a proxy
// (SEOCART_TRUSTED_PROXIES): each test is then a client of its own, by a fresh address in X-Forwarded-For, since the
// store allows one client five placements and resumes an hour.
//
// Every test is a guest's, whose cart is built through the page's own request context; records every request the page
// and its frames send; and holds the page to the host's contract: only the host's two writes reach the Store API, no
// secret or card number is in a Store API request or the site's addresses, and the tab keeps nothing secret. Each
// nonce the form answered is in exactly one request body, its placement's payment token, and in no address, other
// body, cookie, the page's HTML or a console line: the spec reads the nonces from the placements, in memory, and no
// check of its own prints one, failing or not. Only the published test card is typed, only into Authorize.Net's frame,
// key by key (accept-form.mjs). No trace, video or screenshot is taken.
//
// The store's answer decides every payment: the island hands the host the form's nonce, and the order is the one the
// host hands over, read back with its key.
//
// 1. With a bank transfer selected nothing of Authorize.Net's is requested; Authorize.Net selected loads one script, from
//    the sandbox's address; the page holds no card field, and its hidden button is never reached by Tab;
// 2. the test card is approved: the order processing, its payment authorized;
// 3. the billing postcode 46282 is declined, shown in the island, and the cart is open again; with another postcode,
//    Place opens the form again, its nonce is new, and the order is approved as a new one;
// 4. the form closed by its own control places nothing, the island says so, and focus is back on Place; Escape does not
//    close it; then the card is approved;
// 5. Place pressed twice at once opens one form and places once;
// 6. a new amount while the form is mounted mounts it again, once, with one container; an answer the new mount did not
//    ask for is dropped; the new amount is placed with the form's own nonce;
// 7. at a phone's width, 390 by 844, the form fits and the card is approved.

import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { expect, request, test } from '@playwright/test';

import {
	expectNoSecretInUrls,
	expectNothingSecretKept,
	expectOnlyHostWrites,
	expectRemountOn,
	forwardClientAddress,
	hostEvents,
	hostState,
	placedOrders,
	restUrlOf,
	servePaymentsPage,
	storeRequests,
	waitForHost,
} from '../../../../seocart/tests/E2E/support/payments-page.ts';
import { CONTAINER, FIELDS, SHOWN, SUBMIT, closeForm, formFrame, formShown, submitForm, typeCard, waitForForm } from '../accept-form.mjs';

// The island's script, as it ships.
const ISLAND = readFileSync(new URL('../../../assets/island.js', import.meta.url), 'utf8');

// Authorize.Net's script for the form in test mode, and the hosts of Authorize.Net.
const ACCEPT_UI = 'https://jstest.authorize.net/v3/AcceptUI.js';
const AUTHORIZE_NET = /^https:\/\/([a-z0-9-]+\.)*authorize\.net\//;

// The token's prefix: the rest is the form's nonce.
const PREFIX = 'accept:';

// A nonce the store takes, as the island's script reads one (tests/Unit/IslandTest.php holds both to the gateway's
// PaymentTokens): its pattern and its fewest characters.
const NONCE = new RegExp(ISLAND.match(/^\tconst VALUE = \/(.+)\/;$/m)[1]);
const NONCE_MINIMUM = Number(ISLAND.match(/^\tconst VALUE_MINIMUM = (\d+);$/m)[1]);

// The billing postcode the sandbox declines (tests/Unit/IslandTest.php holds it to the conformance suite's).
const DECLINE_POSTCODE = '46282';

// The Store API's namespace.
const STORE = '/seocart/store/v1';

// The product's price, in minor units.
const PRICE = 1999;

// How long Authorize.Net and the store's answers may take.
const ANSWER_MS = 90_000;

// The billing address the checkout holds and the host gives the island at each call: outside the sandbox's decline
// postcodes, 46201 to 46299.
const BILLING = {
	country: 'US',
	first_name: 'Ada',
	last_name: 'Lovelace',
	line1: '1 Main Street',
	city: 'Springfield',
	region: 'IL',
	postcode: '62701',
	email: 'ada@example.com',
};

// The address the running test's requests to the site come from; set before each test.
let client = '';

// What the running test's page wrote to its console.
let consoleLines = [];

// Every request the running test's page and its frames sent: address, body and the frame's origin.
let sent = [];

// The addresses of Authorize.Net's form script the running test's page itself requested.
let scriptLoads = [];

// Returns a line with every address's query replaced, and every run of thirty or more of a nonce's characters (a long
// path may go with them), so that a nonce the page wrote to its console is never printed.
function redacted(line) {
	return line.replace(/(https?:\/\/[^\s?'"]+)\?[^\s'"]*/g, '$1?<query>').replace(/[A-Za-z0-9+/]{30,}={0,2}/g, '<value>');
}

// Returns the site's home URL, with its trailing slash.
function home() {
	return String(process.env.WP_BASE_URL ?? '').replace(/\/?$/, '/');
}

// Returns the URL of a Store API route.
function storeUrl(route) {
	return restUrlOf(home(), `${STORE}${route}`);
}

// Returns the headers of the running test's Store API requests.
function storeHeaders() {
	return { 'X-SEOCart-Store': '1', 'X-Forwarded-For': client };
}

// Returns the gateway's public settings from the settings file. PHP reads the file and answers these three members only:
// the transaction key and the Signature Key never reach this process.
function publicSettings() {
	const code =
		'$s = json_decode( (string) file_get_contents( $argv[1] ), true ); $p = array();' +
		'foreach ( array( "api_login_id", "client_key", "account_country" ) as $n ) { $p[ $n ] = (string) ( $s[ $n ] ?? "" ); }' +
		'echo json_encode( $p );';

	return JSON.parse(execFileSync('php', ['-r', code, process.env.SEOCART_TAPE_SETTINGS ?? ''], { encoding: 'utf8' }));
}

// The Authorize.Net method, as a checkout's payment configuration lists it.
function cardMethod() {
	return { id: 'authorize_net', label: 'Card', mode: 'test', island: true, settings: publicSettings(), currencies: ['USD'], instructions: null, paysOnDelivery: false };
}

// A method paid outside any provider, listed first in the first case.
const BANK = {
	id: 'bank_transfer',
	label: 'Bank transfer',
	mode: 'test',
	island: false,
	settings: {},
	currencies: ['USD'],
	instructions: 'Pay by transfer, quoting your order number.',
	paysOnDelivery: false,
};

// Signs the administrator in, in a request context of its own, and returns it with the headers of its REST requests.
async function administrator() {
	const admin = await request.newContext({ baseURL: home(), ignoreHTTPSErrors: true });

	await admin.get('wp-login.php');

	const signedIn = await admin.post('wp-login.php', {
		form: { log: process.env.WP_USERNAME ?? '', pwd: process.env.WP_PASSWORD ?? '', 'wp-submit': 'Log In', testcookie: '1' },
		maxRedirects: 0,
	});

	expect(signedIn.status(), 'The administrator signs in.').toBe(302);

	const nonce = (await (await admin.get('wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();

	return { admin, headers: { 'X-WP-Nonce': nonce } };
}

// Returns the guest's cart as the Store API answers it.
async function readCart(api) {
	return (await api.get(storeUrl('/cart'), { headers: storeHeaders() })).json();
}

// Adds units of the product to the cart.
async function addLine(api, variantId, quantity) {
	const cart = await readCart(api);
	const added = await api.post(storeUrl('/cart/lines'), {
		headers: storeHeaders(),
		data: { lines: [{ variant_id: variantId, quantity }], ...(cart.version > 0 ? { cart_version: cart.version } : {}) },
	});

	expect(added.status(), 'The line is added.').toBe(200);
}

// Writes the checkout: the billing address with the postcode given, paid with Authorize.Net.
async function writeCheckout(api, postcode) {
	const { email, ...address } = { ...BILLING, postcode };
	const written = await api.put(storeUrl('/checkout'), {
		headers: storeHeaders(),
		data: { cart_version: (await readCart(api)).version, billing_address: { ...address, email }, shipping_address: address, payment_method_key: 'authorize_net' },
	});

	expect(written.status(), 'The checkout is written.').toBe(200);
}

// Builds a guest's cart: one unit of the product, and a checkout paid with Authorize.Net.
async function readyCart(api, variantId, postcode = BILLING.postcode) {
	await addLine(api, variantId, 1);
	await writeCheckout(api, postcode);
}

// Hands the host the cart as the Store API has it now, with the billing address, as the checkout does: read in one
// evaluation, handed over in another that awaits nothing.
async function updateHost(page, postcode = BILLING.postcode) {
	const cart = await page.evaluate(() => window.__seocartPayments.readCart());

	await page.evaluate(([read, billing]) => {
		window.__seocartPayments.host.update({ ...read, billingCountry: billing.country, billing });
	}, [cart, { ...BILLING, postcode }]);
}

// The island's element.
function island(page) {
	return page.locator('.seocart-island[data-gateway="authorize_net"]');
}

// Serves the fixture page with the island and the methods given, opens it, and gives the host the billing address.
async function openCheckout(page, pluginBasePath, methods = [cardMethod()], postcode = BILLING.postcode) {
	const address = await servePaymentsPage(page, {
		baseURL: home(),
		pluginBasePath,
		config: { contract: '0.1.0', restRoot: `${home()}?rest_route=/`, returnQueryArg: 'seocart_payment', locale: 'en_US', methods },
		islands: [{ source: ISLAND, at: 'before' }],
	});

	await page.goto(address);
	await waitForHost(page);
	await updateHost(page, postcode);

	return address;
}

// Waits until the island is mounted and Authorize.Net's script bound: its note shown, AcceptUI's container in the page.
async function islandReady(page) {
	await expect(island(page).locator('.seocart-island__note')).toBeVisible();
	await expect(page.locator(CONTAINER)).toHaveCount(1, { timeout: ANSWER_MS });
}

// Presses the page's Place button.
async function placeOrder(page) {
	await page.locator('#seocart-place').click();
}

// Places the order and pays with the test card in Authorize.Net's form.
async function payByCard(page) {
	await placeOrder(page);
	expect(await typeCard(page), 'card not typed: a field never held every digit typed.').toBeNull();
	await submitForm(page);
}

// Waits until the host has handed over an order, and returns it.
async function awaitPlaced(page) {
	await expect.poll(async () => (await placedOrders(page)).length, { timeout: ANSWER_MS }).toBe(1);

	return (await placedOrders(page))[0];
}

// Waits until the host rests with an error, and returns it.
async function awaitError(page, code) {
	await expect.poll(async () => (await hostState(page))?.error?.code ?? null, { timeout: ANSWER_MS }).toBe(code);

	return (await hostState(page)).error;
}

// Reads an order's statuses as its customer does, with its key in the header.
async function orderStatus(api, placed) {
	const answer = await api.get(storeUrl(`/orders/${placed.orderUuid}`), {
		headers: { ...storeHeaders(), 'X-SEOCart-Order-Key': placed.orderKey },
	});

	expect(answer.status(), 'The order is read with its key.').toBe(200);

	const { status, payment_status: paymentStatus } = await answer.json();

	return { status, paymentStatus };
}

// Expects the order handed over to be approved: processing, its payment authorized for later capture.
async function expectApproved(page, placed) {
	expect(placed.outcome).toBe('approved');
	expect(await orderStatus(page.request, placed)).toEqual({ status: 'processing', paymentStatus: 'authorized' });
	expect((await hostState(page))?.phase).toBe('settled');
}

// Returns the page's placements, in order: the idempotency key, the amount and the form's nonce, read in memory.
function placementsOf(ledger) {
	return ledger.store
		.filter((entry) => entry.method === 'POST' && entry.route === `${STORE}/checkout`)
		.map((entry) => {
			const body = JSON.parse(entry.body);
			const token = String(body.payment_data?.payment_token ?? '');

			return { key: entry.idempotencyKey, amount: body.grand_total_minor, token, nonce: token.startsWith(PREFIX) ? token.slice(PREFIX.length) : '' };
		});
}

// Expects each nonce of the store's grammar, in exactly one request body, its placement's payment token and nothing
// else, and nowhere else: no address, no cookie, not the page's HTML, no console line. Each check compares a count, a
// list of names or a boolean, never a value, so that a failure prints no nonce, token or body.
async function expectNoncesOnlyPlaced(page, ledger, nonces) {
	const cookies = await page.context().cookies();
	const html = await page.content();

	for (const nonce of nonces) {
		expect(NONCE.test(nonce) && nonce.length >= NONCE_MINIMUM, 'A nonce of the store\'s grammar, nothing appended.').toBe(true);

		const carrying = sent.filter((entry) => entry.body.includes(nonce));
		const placed = placementsOf(ledger).filter((placement) => placement.nonce === nonce);

		expect(carrying.length, 'The nonce is in exactly one request body.').toBe(1);
		expect(placed.length, 'That body is its placement\'s.').toBe(1);

		const paymentData = JSON.parse(carrying[0].body).payment_data ?? {};

		expect(Object.keys(paymentData), 'The placement carries the token alone.').toEqual(['payment_token']);
		expect(paymentData.payment_token === `${PREFIX}${nonce}`, 'The token is the prefix and the nonce.').toBe(true);
		expect(sent.some((entry) => entry.url.includes(nonce)), 'No address carries the nonce.').toBe(false);
		expect(cookies.some((cookie) => `${cookie.name}=${cookie.value}`.includes(nonce)), 'No cookie holds the nonce.').toBe(false);
		expect(html.includes(nonce), 'The page\'s HTML holds no nonce.').toBe(false);
		expect(consoleLines.some((line) => line.includes(nonce)), 'No console line holds the nonce.').toBe(false);
	}
}

// Holds the page to the host's contract and the nonces to their placements: only the host's writes reached the Store
// API; no secret given or card number is in a Store API request or an address of the site; the tab keeps nothing
// secret, the nonces included; each nonce is in its placement alone (the placement's body is the one place a nonce
// belongs, so the nonces are held there by expectNoncesOnlyPlaced(), not by the ledger's check of every body).
async function expectContractKept(page, ledger, secrets = []) {
	const origin = new URL(home()).origin;
	const nonces = placementsOf(ledger).map((placement) => placement.nonce);

	expect(nonces.every(Boolean), 'Every placement carries a nonce of the form\'s.').toBe(true);
	await expectOnlyHostWrites(page, ledger);
	expectNoSecretInUrls({ ...ledger, urls: ledger.urls.filter((url) => url.startsWith(`${origin}/`)) }, secrets);
	await expectNothingSecretKept(page, [...secrets, ...nonces]);
	await expectNoncesOnlyPlaced(page, ledger, nonces);
}

test.use({ trace: 'off', screenshot: 'off', video: 'off' });

test.describe('The Authorize.Net form in the checkout, as a guest', () => {
	let product;
	let ledger;
	let pluginBasePath;

	test.beforeAll(async () => {
		const runNonce = process.env.SEOCART_TAPE_NONCE ?? '';

		expect(runNonce, 'The run\'s nonce, SEOCART_TAPE_NONCE, is set: the checkout step makes it.').not.toBe('');

		const { admin, headers } = await administrator();
		const created = await admin.post(restUrlOf(home(), '/wp/v2/seocart-products'), {
			headers,
			data: { title: 'Authorize.Net form spec: a product a guest pays for', status: 'publish', seocart: { sku: `ANET-E2E-${runNonce.replace(/[^A-Za-z0-9]/g, '-')}-${Date.now()}`, price_minor: PRICE } },
		});

		expect(created.status(), 'The product is created.').toBe(201);

		const { id, seocart } = await created.json();
		const stocked = await admin.post(restUrlOf(home(), `/seocart/v1/stock-items/${seocart.variant_id}/adjustments`), {
			headers,
			data: { delta: 400, reason: 'received' },
		});

		expect(stocked.status(), 'The product is stocked.').toBeLessThan(300);

		product = { id, variantId: seocart.variant_id };
		pluginBasePath = `${new URL(home()).pathname}wp-content/plugins/seocart/`;
		await admin.dispose();
	});

	test.afterAll(async () => {
		if (!product) {
			return;
		}

		const { admin, headers } = await administrator();

		// The trash, not a delete: the orders' allocations keep the variant from being deleted.
		await admin.delete(restUrlOf(home(), `/wp/v2/seocart-products/${product.id}`), { headers });
		await admin.dispose();
	});

	test.beforeEach(async ({ page }) => {
		// A client of its own, for this test.
		client = await forwardClientAddress(page.context(), home());
		ledger = storeRequests(page);
		consoleLines = [];
		sent = [];
		scriptLoads = [];
		page.context().on('request', (request) => {
			let frame = '';

			try {
				frame = new URL(request.frame().url()).origin;
			} catch {
				// A request of no frame, such as a worker's.
			}

			sent.push({ url: request.url(), body: request.postData() ?? '', frame });

			if (frame === new URL(home()).origin && request.url() === ACCEPT_UI) {
				scriptLoads.push(request.url());
			}
		});
		page.on('console', (message) => consoleLines.push(`${message.type()}: ${message.text()}`));
	});

	test.afterEach(async ({ page }, testInfo) => {
		if (testInfo.status !== testInfo.expectedStatus) {
			const state = await hostState(page).catch(() => null);

			// eslint-disable-next-line no-console
			console.log([ledger.describe(), `The host: ${state?.phase ?? 'unknown'}, ${state?.error?.code ?? 'no error'} ${state?.error?.detail ?? ''}`, 'Console:', ...consoleLines.slice(-20).map(redacted)].join('\n'));
		}
	});

	test('(1) nothing of Authorize.Net\'s is requested for a bank transfer; Authorize.Net loads one script, and the page holds no card field', async ({ page }) => {
		await readyCart(page.request, product.variantId);
		await openCheckout(page, pluginBasePath, [BANK, cardMethod()]);

		const authorizeNet = () => sent.filter((entry) => AUTHORIZE_NET.test(entry.url));

		await expect(page.locator('.seocart-choice[data-method="bank_transfer"]')).toHaveClass(/is-selected/);
		await page.waitForTimeout(1000);
		expect(authorizeNet().length, 'Nothing is requested from Authorize.Net while a bank transfer is chosen.').toBe(0);
		await expectOnlyHostWrites(page, ledger);

		await page.locator('.seocart-choice[data-method="authorize_net"] input[type="radio"]').check();
		await islandReady(page);
		expect(scriptLoads, 'One script, from the sandbox\'s address.').toEqual([ACCEPT_UI]);

		const sources = await page.locator('script[src*="authorize.net"]').evaluateAll((scripts) => scripts.map((script) => script.src));

		expect(sources.length, 'One script element.').toBe(1);
		expect(sources[0] === ACCEPT_UI, 'Its address is the sandbox\'s.').toBe(true);
		expect(await page.locator('input:not([type="radio"]), select, textarea').count(), 'No card field in the page\'s document.').toBe(0);
		expect(await island(page).locator('input').count()).toBe(0);
		await expect(island(page).locator('button.AcceptUI')).toBeHidden();

		const reached = [];

		await page.evaluate(() => document.activeElement?.blur());

		for (let press = 0; press < 12; press++) {
			await page.keyboard.press('Tab');
			reached.push(await page.evaluate(() => document.activeElement?.className ?? ''));
		}

		expect(reached.some((name) => name.includes('AcceptUI')), 'Tab never reaches the hidden button.').toBe(false);
		await expectContractKept(page, ledger);
	});

	test('(2) the test card is approved: the order processing, its payment authorized', async ({ page }) => {
		await readyCart(page.request, product.variantId);
		await openCheckout(page, pluginBasePath);
		await islandReady(page);
		await payByCard(page);

		const placed = await awaitPlaced(page);

		await expectApproved(page, placed);
		expect(placementsOf(ledger).length, 'One placement.').toBe(1);
		await expectContractKept(page, ledger, [placed.orderKey]);
	});

	test('(3) the postcode 46282 is declined and shown in the island; with another postcode the form opens again, its nonce new, and the order is approved', async ({ page }) => {
		await readyCart(page.request, product.variantId, DECLINE_POSTCODE);
		await openCheckout(page, pluginBasePath, [cardMethod()], DECLINE_POSTCODE);
		await islandReady(page);
		await payByCard(page);
		await awaitError(page, 'declined');
		await expect(island(page).locator('.seocart-notice.is-error')).not.toBeEmpty();
		expect((await hostEvents(page)).filter((event) => event.type === 'stale').map((event) => event.detail.reason)).toEqual(['declined']);
		expect((await placedOrders(page)).length, 'Nothing is handed over.').toBe(0);
		expect((await readCart(page.request)).lines.length, 'The cart is open again, with its line.').toBe(1);

		await writeCheckout(page.request, BILLING.postcode);
		await updateHost(page, BILLING.postcode);
		await payByCard(page);

		const placed = await awaitPlaced(page);
		const [declined, approved] = placementsOf(ledger);

		await expectApproved(page, placed);
		expect(placementsOf(ledger).length, 'Two placements.').toBe(2);
		expect(approved.key !== declined.key, 'The second attempt has a key of its own.').toBe(true);
		expect(approved.nonce === declined.nonce, 'The form answered a new nonce.').toBe(false);
		await expectContractKept(page, ledger, [placed.orderKey]);
	});

	test('(4) the form closed by its control places nothing and says so, focus back on Place; Escape leaves it open; then the card is approved', async ({ page }) => {
		await readyCart(page.request, product.variantId);
		await openCheckout(page, pluginBasePath);
		await islandReady(page);
		await placeOrder(page);
		await waitForForm(page);
		await closeForm(page);

		const closed = await awaitError(page, 'island_refused');

		expect(closed.detail).toBe('form_closed');
		await expect(island(page).locator('.seocart-notice.is-error')).toHaveText('The card form was closed before the card was sent. Place the order again to enter your card.');
		await expect(page.locator('#seocart-place')).toBeFocused();
		expect(placementsOf(ledger).length, 'Nothing is placed.').toBe(0);

		await placeOrder(page);
		await waitForForm(page);
		await formFrame(page).locator(FIELDS.number).click();
		await page.keyboard.press('Escape');
		await page.waitForTimeout(1000);
		expect(await formShown(page), 'Escape does not close the form.').toBe(true);
		expect(await typeCard(page), 'card not typed: a field never held every digit typed.').toBeNull();
		await submitForm(page);

		const placed = await awaitPlaced(page);

		await expectApproved(page, placed);
		expect(placementsOf(ledger).length, 'One placement.').toBe(1);
		await expectContractKept(page, ledger, [placed.orderKey]);
	});

	test('(5) Place pressed twice at once opens one form and places once', async ({ page }) => {
		await readyCart(page.request, product.variantId);
		await openCheckout(page, pluginBasePath);
		await islandReady(page);
		// The fixture's Place button calls the host on every click, and stays enabled: both clicks reach it, in one task,
		// before the form's backdrop could cover the button.
		await page.evaluate(() => {
			const place = document.getElementById('seocart-place');

			window.__placeClicks = 0;
			place.addEventListener('click', () => window.__placeClicks++);
			place.focus();
			place.click();
			place.click();
		});
		await waitForForm(page);
		expect(await page.evaluate(() => window.__placeClicks), 'Both clicks reached Place.').toBeGreaterThanOrEqual(2);
		expect([await page.locator(CONTAINER).count(), await page.locator(SHOWN).count()], 'One form.').toEqual([1, 1]);
		expect(await typeCard(page), 'card not typed: a field never held every digit typed.').toBeNull();
		await formFrame(page).locator(SUBMIT).click();

		const placed = await awaitPlaced(page);

		await expectApproved(page, placed);
		expect(placementsOf(ledger).length, 'One placement.').toBe(1);
		await expectContractKept(page, ledger, [placed.orderKey]);
	});

	test('(6) a new amount mounts the form again, once; an answer the new mount did not ask for is dropped; the new amount is placed', async ({ page }) => {
		await readyCart(page.request, product.variantId);
		await openCheckout(page, pluginBasePath);
		await islandReady(page);

		const first = (await readCart(page.request)).totals.summary.grand_minor;

		await expectRemountOn(page, 'authorize_net', async () => {
			await addLine(page.request, product.variantId, 1);
			await updateHost(page);
		});

		const total = (await readCart(page.request)).totals.summary.grand_minor;

		expect(total).toBeGreaterThan(first);
		await islandReady(page);
		expect([await page.locator(CONTAINER).count(), await page.locator('.AcceptUI').count(), scriptLoads.length], 'One container, one button, one script.').toEqual([1, 1, 1]);

		// An answer no confirmation asked for, as a late one of the earlier mount's: made up, of a nonce's shape.
		const stray = `eyJ${'c3RyYXkgYW5zd2VyIG9mIG5vIGZvcm0'.repeat(6)}`;

		await page.evaluate((value) => window.seocartAuthorizeNetResponse({ opaqueData: { dataDescriptor: 'COMMON.ACCEPT.INAPP.PAYMENT', dataValue: value }, messages: { resultCode: 'Ok', message: [] } }), stray);
		await page.waitForTimeout(500);
		expect(placementsOf(ledger).length, 'Nothing is placed by an answer no one asked for.').toBe(0);

		await payByCard(page);

		const placed = await awaitPlaced(page);
		const [placement] = placementsOf(ledger);

		await expectApproved(page, placed);
		expect(placement.amount, 'The placement is for the new amount.').toBe(total);
		expect(placement.nonce === stray, 'The placement carries the form\'s own nonce.').toBe(false);
		expect(sent.some((entry) => entry.body.includes(stray) || entry.url.includes(stray)), 'The stray answer is sent nowhere.').toBe(false);
		await expectContractKept(page, ledger, [placed.orderKey]);
	});

	test('(7) at a phone\'s width the form fits and the card is approved', async ({ page }) => {
		await page.setViewportSize({ width: 390, height: 844 });
		await readyCart(page.request, product.variantId);
		await openCheckout(page, pluginBasePath);
		await islandReady(page);
		await placeOrder(page);
		await waitForForm(page);

		const box = await page.locator(CONTAINER).boundingBox();

		expect(box.x >= 0 && box.x + box.width <= 390 && box.y >= 0 && box.y + box.height <= 844, 'The form fits the screen.').toBe(true);
		await expect(formFrame(page).locator(SUBMIT)).toBeInViewport();
		expect(await typeCard(page), 'card not typed: a field never held every digit typed.').toBeNull();
		await submitForm(page);

		const placed = await awaitPlaced(page);

		await expectApproved(page, placed);
		await expectContractKept(page, ledger, [placed.orderKey]);
	});
});
