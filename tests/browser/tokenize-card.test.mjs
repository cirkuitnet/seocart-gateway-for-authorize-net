// Tests the parts of tokenize-card.mjs that need no browser: the card it hands over, the page, and the one line it prints.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ACCEPT_JS, CARD_DIGITS, DESCRIPTOR, TEST_CARD, WORDS, card, cardIsWhole, codesOf, lineFor, outcomeWord, page, valueOf } from './tokenize-card.mjs';

const VALUE = 'eyJjb2RlIjoidW5pdF90ZXN0X3N0YW5kX2luIiwidG9rZW4iOiJzdGFuZC1pbiJ9';

test('the card is the published test card, expiring three years on', () => {
	assert.equal(TEST_CARD.cardNumber, '4111111111111111');
	assert.deepEqual(card(new Date(Date.UTC(2026, 10, 15))), { cardNumber: '4111111111111111', month: '12', cardCode: '123', year: '2029' });
	assert.equal(cardIsWhole(card()), true);
	assert.deepEqual(Object.keys(CARD_DIGITS), ['cardNumber', 'month', 'year', 'cardCode']);
});

test('a part of the card of another length is not handed over', () => {
	assert.equal(cardIsWhole({ ...card(), cardNumber: '411111111111111' }), false);
	assert.equal(cardIsWhole({ ...card(), cardCode: '12' }), false);
	assert.equal(cardIsWhole({ ...card(), year: '29' }), false);
	assert.equal(cardIsWhole({ ...card(), month: 12 }), false);
});

test('the page loads Accept.js from the sandbox and holds no card', () => {
	const html = page();

	assert.ok(html.includes(`<script src="${ACCEPT_JS}"`));
	assert.ok(ACCEPT_JS.startsWith('https://jstest.authorize.net/'));
	assert.ok(!/\d{4}/.test(html));
	assert.ok(!html.includes('console'));
	assert.ok(!html.includes('localStorage'));
});

test("a card's opaque value is printed, and nothing else of the answer", () => {
	const answer = { opaqueData: { dataDescriptor: DESCRIPTOR, dataValue: VALUE }, messages: { resultCode: 'Ok', message: [{ code: 'I_WC_01', text: 'Successful.' }] } };

	assert.equal(lineFor(answer), VALUE);
	assert.equal(valueOf(answer), VALUE);
});

test('another descriptor, a value of another shape, a refusal and no answer are words', () => {
	assert.equal(lineFor({ opaqueData: { dataDescriptor: 'COMMON.ACCEPT.INAPP.ECHECK', dataValue: VALUE }, messages: { resultCode: 'Ok' } }), 'not-a-card');
	assert.equal(lineFor({ opaqueData: { dataDescriptor: DESCRIPTOR, dataValue: 'short' }, messages: { resultCode: 'Ok' } }), 'error');
	assert.equal(lineFor({ opaqueData: { dataDescriptor: DESCRIPTOR, dataValue: `${VALUE}"<script>` }, messages: { resultCode: 'Ok' } }), 'error');
	assert.equal(lineFor({ messages: { resultCode: 'Error', message: [{ code: 'E_WC_10', text: 'Please provide valid apiloginid.' }, { code: 'E_WC_19', text: 'An error occurred.' }] } }), 'error E_WC_10 E_WC_19');
	assert.equal(lineFor({ messages: { resultCode: 'Error', message: [{ code: 'see https://example.test/?token=abc', text: 'x' }] } }), 'error ?');
	assert.equal(lineFor(null), 'timeout');
	assert.deepEqual(codesOf({}), []);
});

test('an error is reduced to its name', () => {
	assert.equal(outcomeWord(Object.assign(new Error('waited at https://example.test/?token=abc'), { name: 'TimeoutError' })), 'timeout');
	assert.equal(outcomeWord(new TypeError('The input names no API login ID.')), 'TypeError');
	assert.equal(outcomeWord({ name: 'a name with spaces and https://x.test/' }), 'Error');
	assert.equal(outcomeWord(undefined), 'Error');
	assert.ok(WORDS.includes('no-script'));
});
