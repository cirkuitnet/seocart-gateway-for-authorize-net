// Typing a card into Authorize.Net's own payment form (AcceptUI.js's hosted form) in a browser, as a shopper does: for
// the checkout's browser tests (specs/checkout.spec.mjs).
//
// The form is a frame in AcceptUI's container, which AcceptUI adds to the page's body and shows when the order is
// placed. Only the published test card of tokenize-card.mjs is typed, key by key, into the frame's own fields. What is
// typed is read back only as the count of digits a field holds, never its value; a field that dropped a key is cleared
// and typed again, more slowly, at most twice. The island never does any of this: only this driver, standing in for the
// shopper, reaches into the frame.

import { CARD_DIGITS, card } from './tokenize-card.mjs';

export { TEST_CARD, card } from './tokenize-card.mjs';

// AcceptUI's container in the page's document, shown while the form is open, and its frame.
export const CONTAINER = '#AcceptUIContainer';
export const SHOWN = '#AcceptUIContainer.show';
export const FRAME = '#AcceptUIContainer iframe';

// The form's controls, as Authorize.Net's sandbox form has them: one field for the number, one for the expiry (month
// and year, the form adding the slash), one for the security code; the submit button and the close control.
export const FIELDS = { number: '#cardNum', expiry: '#expiryDate', code: '#cvv' };
export const SUBMIT = '#payButton';
export const CLOSE = 'button.close';

// How long to wait between keys on each try of a field: a field that dropped a key is typed again, more slowly.
export const KEY_DELAYS_MS = [40, 90, 150];

// How long the form may take to be shown with its fields ready.
export const FORM_MS = 30_000;

// Returns the count of digits in a text.
export function digitCount(text) {
	return (String(text ?? '').match(/\d/g) ?? []).length;
}

// Returns what is typed into each field of the form for a card: its number, its expiry as the month's two digits and
// the year's last two, and its code.
export function fieldValues(given = card()) {
	return { number: given.cardNumber, expiry: `${given.month}${given.year.slice(-2)}`, code: given.cardCode };
}

// Returns how many digits each field must hold once typed: the card's own counts, the expiry's month and short year.
export function wantedDigits() {
	return { number: CARD_DIGITS.cardNumber, expiry: CARD_DIGITS.month + 2, code: CARD_DIGITS.cardCode };
}

// Returns the form's frame in a page.
export function formFrame(page) {
	return page.frameLocator(FRAME);
}

// Waits until the form is shown, its card number field visible.
export async function waitForForm(page, timeout = FORM_MS) {
	await page.locator(SHOWN).waitFor({ state: 'attached', timeout });
	await formFrame(page).locator(FIELDS.number).waitFor({ state: 'visible', timeout });
}

// Types a value into one field until it holds the digits wanted: typed once, then, when it holds fewer or more, cleared
// and typed again, at most twice, more slowly. True once the counts match.
export async function typeField(page, field, value, wanted, delays = KEY_DELAYS_MS) {
	const input = formFrame(page).locator(FIELDS[field]);

	for (const [attempt, delay] of delays.entries()) {
		if (attempt > 0) {
			await input.click();
			await input.press('ControlOrMeta+A');
			await input.press('Backspace');
		}

		await input.click();
		await input.pressSequentially(value, { delay });

		if (digitCount(await input.inputValue()) === wanted) {
			return true;
		}
	}

	return false;
}

// Types the test card into the open form, field by field; returns the first field that never held every digit typed,
// or null once all did.
export async function typeCard(page, given = card()) {
	const values = fieldValues(given);
	const wanted = wantedDigits();

	await waitForForm(page);

	for (const field of Object.keys(FIELDS)) {
		if (!(await typeField(page, field, values[field], wanted[field]))) {
			return field;
		}
	}

	return null;
}

// Presses the form's submit button.
export async function submitForm(page) {
	await formFrame(page).locator(SUBMIT).click();
}

// Presses the form's own close control.
export async function closeForm(page) {
	await formFrame(page).locator(CLOSE).click();
}

// Tells whether the form is shown.
export async function formShown(page) {
	return (await page.locator(SHOWN).count()) > 0;
}
