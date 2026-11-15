// Turns Authorize.Net's published test card into a one-time payment token with Accept.js in a browser, for the
// conformance suite's recording and the Authorize.Net sandbox workflow's live tests.
//
// Reads one JSON line on its standard input, never an argument a process list would show:
//   { "apiLoginId": the sandbox account's API login ID, "clientKey": its public client key,
//     "browser": a browser to launch, or "" for Playwright's own, "origin": "https" (the default) or "http" }
// Opens a page that loads Accept.js from Authorize.Net's sandbox, hands it the published test card (TEST_CARD, the one
// card number of the repository, which goes from this script to Authorize.Net's script in the browser and to
// Authorize.Net, and never through PHP), and prints one line: the opaque value Accept answered, for a card's data
// descriptor alone; or a word of WORDS, followed, for `error`, by the codes Accept named (capitals, digits and
// underscores only, such as E_WC_10). Each part of the card is checked by its count of digits before it is handed over,
// never by its value. Any other error is reduced to its name, as a message can quote an address that holds a token.
// Nothing else is printed, and no trace, video or screenshot is taken.
//
// The page is served at a fixed https address of no real host, answered by the browser's own request routing
// (`https`), or at http://127.0.0.1 on a free port (`http`).

import { createServer } from 'node:http';
import { pathToFileURL } from 'node:url';

// Authorize.Net's published test card: a Visa that the sandbox approves, typed by no one.
export const TEST_CARD = Object.freeze({ cardNumber: '4111111111111111', month: '12', cardCode: '123' });

// How many digits each part of the card holds, checked before the card is handed to Accept.
export const CARD_DIGITS = Object.freeze({ cardNumber: 16, month: 2, year: 4, cardCode: 3 });

// Accept.js in Authorize.Net's sandbox.
export const ACCEPT_JS = 'https://jstest.authorize.net/v1/Accept.js';

// The data descriptor of a card's opaque data, the one the gateway sends.
export const DESCRIPTOR = 'COMMON.ACCEPT.INAPP.PAYMENT';

// The address the page is served at in `https`: of no real host, so nothing but this script answers it.
export const HTTPS_PAGE = 'https://tokenize-card.seocart.invalid/';

// Every word the script prints instead of a value: Accept refused (`error`, then its codes), answered with another
// descriptor (`not-a-card`), never loaded (`no-script`), or never answered (`timeout`); a part of the card was not of its
// length (`bad-card`).
export const WORDS = ['error', 'not-a-card', 'no-script', 'timeout', 'bad-card'];

// How long Accept.js may take to load, and to answer.
const SCRIPT_MS = 30_000;
const ANSWER_MS = 30_000;

// Returns the card handed to Accept: the test card, expiring in December three years from the given year.
export function card(now = new Date()) {
	return { ...TEST_CARD, year: String(now.getUTCFullYear() + 3) };
}

// Tells whether each part of a card holds the digits it should, by count alone.
export function cardIsWhole(data) {
	return Object.entries(CARD_DIGITS).every(([part, digits]) => typeof data[part] === 'string' && /^\d+$/.test(data[part]) && data[part].length === digits);
}

// Returns the opaque value when Accept answered a card's: base64 text of 32 to 1000 characters; null otherwise.
export function valueOf(answer) {
	const value = answer && answer.opaqueData ? answer.opaqueData.dataValue : null;

	return typeof value === 'string' && /^[A-Za-z0-9+/]{30,1000}={0,2}$/.test(value) && value.length >= 32 && value.length <= 1000 ? value : null;
}

// Returns the codes Accept named in a refusal, each capitals, digits and underscores: never its text.
export function codesOf(answer) {
	const messages = answer && answer.messages && Array.isArray(answer.messages.message) ? answer.messages.message : [];

	return messages.map((message) => (message && typeof message.code === 'string' && /^[A-Z][A-Z0-9_]{0,31}$/.test(message.code) ? message.code : '?')).slice(0, 5);
}

// Reduces what Accept answered to the line printed: the value, or a word and its codes.
export function lineFor(answer) {
	if (answer === null || answer === undefined) {
		return 'timeout';
	}

	if (answer.messages && answer.messages.resultCode === 'Ok') {
		if (!answer.opaqueData || answer.opaqueData.dataDescriptor !== DESCRIPTOR) {
			return 'not-a-card';
		}

		return valueOf(answer) ?? 'error';
	}

	return ['error', ...codesOf(answer)].join(' ');
}

// Reduces an error to one word: `timeout` for Playwright's timeouts, otherwise the error's name.
export function outcomeWord(error) {
	const name = error && typeof error.name === 'string' ? error.name : '';

	if (name === 'TimeoutError') {
		return 'timeout';
	}

	return /^[A-Za-z]{1,40}$/.test(name) ? name : 'Error';
}

// Returns the page that loads Accept.js and, once asked, hands it the card; the card is never part of the page.
export function page() {
	return `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Tokenize</title>
<script src="${ACCEPT_JS}" charset="utf-8"></script></head>
<body>
<script>
window.answer = null;
window.tokenize = (authData, cardData) => {
	Accept.dispatchData({ authData, cardData }, (response) => { window.answer = response; });
};
</script>
</body></html>`;
}

// Serves the page once on a free port of 127.0.0.1, and returns its address and a way to stop serving.
async function serve(html) {
	const server = createServer((request, response) => {
		response.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' });
		response.end(html);
	});

	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));

	return { url: `http://127.0.0.1:${server.address().port}/`, close: () => new Promise((resolve) => server.close(resolve)) };
}

// Opens the page, hands Accept the card, and waits for its answer: the line to print. Without a browser of its own it
// runs Playwright's Chromium as a whole browser in its headless mode, never the stripped headless shell.
async function tokenize({ apiLoginId, clientKey, browser, origin }) {
	const data = card();

	if (!cardIsWhole(data)) {
		return 'bad-card';
	}

	const { chromium } = await import('playwright');
	const launched = await chromium.launch({ headless: true, ...(browser ? { executablePath: browser } : { channel: 'chromium' }) });
	const served = origin === 'http' ? await serve(page()) : null;

	try {
		const context = await launched.newContext();
		const browserPage = await context.newPage();

		if (served === null) {
			await context.route(HTTPS_PAGE, (route) => route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: page() }));
		}

		await browserPage.goto(served === null ? HTTPS_PAGE : served.url, { waitUntil: 'load', timeout: SCRIPT_MS });

		const loaded = await browserPage
			.waitForFunction(() => typeof window.Accept === 'object' && typeof window.Accept.dispatchData === 'function', null, { timeout: SCRIPT_MS })
			.then(() => true)
			.catch(() => false);

		if (!loaded) {
			return 'no-script';
		}

		await browserPage.evaluate(([authData, cardData]) => window.tokenize(authData, cardData), [{ clientKey, apiLoginID: apiLoginId }, data]);

		const answered = await browserPage
			.waitForFunction(() => window.answer !== null, null, { timeout: ANSWER_MS })
			.then(() => true)
			.catch(() => false);

		return lineFor(answered ? await browserPage.evaluate(() => window.answer) : null);
	} finally {
		await launched.close();

		if (served !== null) {
			await served.close();
		}
	}
}

// Reads the one JSON line of the standard input.
async function readInput() {
	let text = '';

	for await (const chunk of process.stdin) {
		text += chunk;
	}

	const input = JSON.parse(text.split('\n')[0]);

	if (typeof input.apiLoginId !== 'string' || input.apiLoginId === '' || typeof input.clientKey !== 'string' || input.clientKey === '' || !['http', 'https', undefined].includes(input.origin)) {
		throw new TypeError('The input names no API login ID, public client key or known origin.');
	}

	return { browser: '', origin: 'https', ...input };
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
	let line;

	try {
		line = await tokenize(await readInput());
	} catch (error) {
		line = outcomeWord(error);
	}

	process.stdout.write(`${line}\n`);
}
