// Tests the pure parts of accept-form.mjs, the driver that types the test card into Authorize.Net's form: what each
// field is given, how many digits each must hold, and how digits are counted.

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { FIELDS, TEST_CARD, card, digitCount, fieldValues, wantedDigits } from './accept-form.mjs';

test('each field is given the test card\'s part: the number, the expiry as month and short year, the code', () => {
	const values = fieldValues(card(new Date(Date.UTC(2026, 10, 28))));

	assert.deepEqual(Object.keys(values), Object.keys(FIELDS));
	assert.equal(values.number, TEST_CARD.cardNumber);
	assert.equal(values.expiry, '1229', 'December, three years on.');
	assert.equal(values.code, TEST_CARD.cardCode);
});

test('each field must hold as many digits as its part has', () => {
	const values = fieldValues(card(new Date(Date.UTC(2026, 10, 28))));
	const wanted = wantedDigits();

	assert.deepEqual(wanted, { number: 16, expiry: 4, code: 3 });

	for (const field of Object.keys(FIELDS)) {
		assert.equal(digitCount(values[field]), wanted[field], field);
	}
});

test('digits are counted whatever the form adds between them, and nothing is no digit', () => {
	assert.equal(digitCount('12/29'), 4);
	assert.equal(digitCount('0000 1111 2222'), 12);
	assert.equal(digitCount(''), 0);
	assert.equal(digitCount(null), 0);
	assert.equal(digitCount(undefined), 0);
});

test('the form\'s controls are named once, by Authorize.Net\'s sandbox form\'s selectors', () => {
	assert.deepEqual(FIELDS, { number: '#cardNum', expiry: '#expiryDate', code: '#cvv' });
});
