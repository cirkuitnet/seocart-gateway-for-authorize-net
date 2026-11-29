// Tests the checkout's Authorize.Net form, assets/island.js, as it ships, in a context of its own with a stand-in window,
// document and AcceptUI.js: when it says Authorize.Net takes a payment; what a mount shows and how it loads
// Authorize.Net's script, once for the page; what confirm() answers for each of the form's answers, a closed form and
// an unmount; where the form's answer goes; what the shopper is shown; and what it never does.
//
// The stand-in AcceptUI.js behaves as the real one was measured to: as it runs it binds the first button of the class
// `AcceptUI` in the page (or, when the page is not yet complete, once it is, from the document's onreadystatechange,
// which it assigns), reading the button's attributes then, and adds its container (holding the form's frame) and its
// backdrop to the body; a click on the bound button shows both (the class `show`); an answer calls the global function
// the button named, then the container and the backdrop are replaced by new, unshown ones; closing the form replaces
// them without a call.
//
// Planted violations, each shown red and removed:
// - an <input> created by the island: the elements test fails;
// - the nonce kept as an attribute of the button: the no-nonce-kept test fails;
// - Accept.js loaded from https://js.authorize.net/v1/Accept.js: the loading test fails;
// - `;zip=46282` appended to the token: the answer test fails;
// - another descriptor accepted: the not-a-card test fails;
// - an answer with nothing pending kept for the next confirm(): the late-answer test fails;
// - an answer for an earlier mount delivered to a later one: the earlier-mount test fails;
// - the answer's other members put in payment_data: the other-members test fails;
// - a closed form resolving, or never settling: the closed-form test fails;
// - Authorize.Net's message shown: the refused test and the showError test fail;
// - no words for a form that opened no form (accept_failed) or answered no card (not_a_card): the could-not-be-used
//   test and the showError test fail;
// - the watch on the page left connected once a confirmation settles: the settling test fails.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const SOURCE = readFileSync(new URL('../../assets/island.js', import.meta.url), 'utf8');

// Authorize.Net's script for the form, by mode.
const SCRIPTS = { test: 'https://jstest.authorize.net/v3/AcceptUI.js', live: 'https://js.authorize.net/v3/AcceptUI.js' };

// The global function the form answers.
const HANDLER = 'seocartAuthorizeNetResponse';

// A card's descriptor, and a nonce of the form's shape: base64 text, made up.
const DESCRIPTOR = 'COMMON.ACCEPT.INAPP.PAYMENT';
const NONCE = `eyJ${'QWxhZGRpbjpvcGVuIHNlc2FtZQ'.repeat(7)}abcd+/XY`;
const OTHER_NONCE = `eyJ${'b3BlbiBzZXNhbWUgYWdhaW4hIQ'.repeat(7)}wxyz/+QR`;

// Settings as the context gives them: made up, public ones only.
const SETTINGS = { api_login_id: 'ExampleLogin', client_key: 'ExamplePublicClientKey', account_country: 'US' };

// The words the island shows.
const WORDS = {
	note: 'You type your card into Authorize.Net\'s secure form, which opens when you place the order.',
	form_closed: 'The card form was closed before the card was sent. Place the order again to enter your card.',
	accept_refused: 'Authorize.Net could not take this card. Check it and place the order again.',
	form_failed: 'Authorize.Net\'s card form could not be used. Reload the page and place the order again.',
	declined: 'The payment was declined.',
};

// An answer of the form, as AcceptUI hands it to the named function: the card's masked number, expiry and first digits
// included, as the real one has them.
function answer(changes = {}) {
	return {
		opaqueData: { dataDescriptor: DESCRIPTOR, dataValue: NONCE },
		messages: { resultCode: 'Ok', message: [{ code: 'I_WC_01', text: 'Successful.' }] },
		encryptedCardData: { cardNumber: 'XXXXXXXXXXXX1111', expDate: '12/29', bin: '411111' },
		customerInformation: { firstName: 'Ada', lastName: 'Lovelace' },
		...changes,
	};
}

// A stand-in for a DOM element: what the script does with one, recorded.
function element(page, tag) {
	const listeners = {};
	const made = {
		tag,
		tagName: tag.toUpperCase(),
		id: '',
		className: '',
		textContent: '',
		hidden: false,
		type: '',
		src: '',
		charset: '',
		attributes: {},
		children: [],
		parent: null,
		classList: {
			contains: (name) => made.className.split(' ').includes(name),
			remove: (name) => {
				made.className = made.className
					.split(' ')
					.filter((part) => part && part !== name)
					.join(' ');
			},
		},
		setAttribute(name, value) {
			this.attributes[name] = String(value);
		},
		getAttribute(name) {
			return name in this.attributes ? this.attributes[name] : null;
		},
		addEventListener(type, listener) {
			(listeners[type] ??= []).push(listener);
		},
		removeEventListener(type, listener) {
			listeners[type] = (listeners[type] ?? []).filter((each) => each !== listener);
		},
		dispatch(type, event = {}) {
			for (const listener of [...(listeners[type] ?? [])]) {
				try {
					listener(event);
				} catch {
					// A browser reports a listener's error; the dispatch goes on.
				}
			}
		},
		append(...nodes) {
			for (const node of nodes) {
				node.parent?.drop(node);
				node.parent = this;
				this.children.push(node);
			}

			page.changed(this);
		},
		prepend(...nodes) {
			for (const node of nodes.reverse()) {
				node.parent?.drop(node);
				node.parent = this;
				this.children.unshift(node);
			}

			page.changed(this);
		},
		drop(node) {
			this.children = this.children.filter((child) => child !== node);
			node.parent = null;
			page.changed(this);
		},
		replaceChildren() {
			for (const child of this.children) {
				child.parent = null;
			}

			this.children = [];
			page.changed(this);
		},
		remove() {
			this.parent?.drop(this);
		},
		get isConnected() {
			let node = this;

			while (node.parent) {
				node = node.parent;
			}

			return node === page.document.documentElement;
		},
		closest(selector) {
			for (let node = this; node; node = node.parent) {
				if (`#${node.id}` === selector) {
					return node;
				}
			}

			return null;
		},
		focus() {
			page.document.activeElement = this;
		},
		click() {
			this.dispatch('click', { stopPropagation() {}, preventDefault() {} });
		},
	};

	return made;
}

// Every element under one, depth first.
function all(root) {
	return root.children.flatMap((child) => [child, ...all(child)]);
}

// The text a shopper reads in an element.
function text(root) {
	return [root.textContent, ...root.children.map(text)].join('').trim();
}

// Runs the script in a page of its own and returns what it registered and the page. `accept` says what Authorize.Net's
// script does once inserted: 'auto' loads and runs it, 'error' fails to load, 'manual' waits for page.loadScript(),
// 'nobind' loads it and binds nothing. The window's timers are recorded and run only by a test.
function load({ accept = 'auto', readyState = 'complete', wp = null, predefined = false } = {}) {
	const page = { observers: [], timers: [], created: [], writes: [], requests: [], registered: [] };
	const fake = { runs: 0, sources: [], bindings: [], calls: 0 };

	page.changed = (target) => {
		for (const observer of page.observers) {
			if (observer.active && observer.target === target) {
				queueMicrotask(() => observer.active && observer.callback([], observer));
			}
		}
	};

	const documentElement = element(page, 'html');
	const head = element(page, 'head');
	const body = element(page, 'body');
	const documentListeners = [];

	documentElement.children.push(head, body);
	head.parent = documentElement;
	body.parent = documentElement;

	const byId = (id) => all(documentElement).find((node) => node.id === id) ?? null;

	page.document = {
		documentElement,
		head,
		body,
		readyState,
		activeElement: body,
		createElement(tag) {
			page.created.push(tag);
			return element(page, tag);
		},
		getElementById: byId,
		addEventListener(type, listener) {
			documentListeners.push({ type, listener });
		},
		removeEventListener(type, listener) {
			const at = documentListeners.findIndex((each) => each.type === type && each.listener === listener);

			if (at >= 0) {
				documentListeners.splice(at, 1);
			}
		},
	};

	// The document's onreadystatechange, kept as a browser keeps an event handler property: set the first time, its
	// listener takes its place after those added before it; set again, only the function it calls changes.
	let onReadyStateChange = null;

	Object.defineProperty(page.document, 'onreadystatechange', {
		get: () => onReadyStateChange,
		set(handler) {
			if (onReadyStateChange === null) {
				documentListeners.push({ type: 'readystatechange', listener: (event) => onReadyStateChange?.(event) });
			}

			onReadyStateChange = handler;
		},
	});

	// The page completes: its readystatechange listeners, in the order they were added, so AcceptUI's handler, set as it
	// ran, before the island's listener, added at the script's load.
	page.complete = () => {
		page.document.readyState = 'complete';

		for (const { type, listener } of [...documentListeners]) {
			if (type === 'readystatechange') {
				listener({});
			}
		}
	};

	// AcceptUI's container and backdrop, new and unshown; the form's frame takes focus away from them when removed.
	const build = () => {
		const backdrop = element(page, 'div');
		const container = element(page, 'div');

		backdrop.id = 'AcceptUIBackground';
		container.id = 'AcceptUIContainer';
		container.append(element(page, 'iframe'));
		body.append(backdrop, container);
	};
	const rebuild = () => {
		const active = page.document.activeElement;

		if (active?.closest?.('#AcceptUIContainer')) {
			page.document.activeElement = body;
		}

		byId('AcceptUIBackground')?.remove();
		byId('AcceptUIContainer')?.remove();
		build();
	};

	// The stand-in AcceptUI.js, run once per script element that loads.
	const run = (script) => {
		fake.runs++;
		fake.sources.push(script.src);

		const bind = () => {
			const button = all(documentElement).find((node) => node.className.split(' ').includes('AcceptUI'));

			if (!button || accept === 'nobind') {
				return;
			}

			const read = Object.fromEntries(Object.entries(button.attributes));

			fake.bindings.push({ button, read });
			button.addEventListener('click', () => {
				byId('AcceptUIContainer').className = 'show';
				byId('AcceptUIBackground').className = 'show';
			});
			build();
		};

		if (page.document.readyState === 'complete') {
			bind();
		} else {
			page.document.onreadystatechange = () => page.document.readyState === 'complete' && bind();
		}
	};

	page.loadScript = (index = 0) => {
		const script = head.children.filter((node) => node.tag === 'script')[index];

		run(script);
		script.dispatch('load');
	};

	head.append = function (...nodes) {
		element(page, 'x').append.call(this, ...nodes);

		for (const script of nodes) {
			if (accept === 'auto' || accept === 'nobind') {
				queueMicrotask(() => {
					run(script);
					script.dispatch('load');
				});
			} else if (accept === 'error') {
				queueMicrotask(() => script.dispatch('error'));
			}
		}
	};

	// The shopper types into the frame: focus is in it.
	fake.focusFrame = () => {
		page.document.activeElement = byId('AcceptUIContainer').children[0];
	};

	// The form answers: every binding of AcceptUI calls the function its button named, then the form is rebuilt.
	fake.answer = (given = answer(), times = fake.bindings.length || 1) => {
		for (let n = 0; n < times; n++) {
			fake.calls++;
			sandbox[fake.bindings[0]?.read['data-responseHandler'] ?? HANDLER]?.(given);
		}

		rebuild();
	};

	// The shopper closes the form by its control.
	fake.close = rebuild;
	fake.shown = () => byId('AcceptUIContainer')?.className === 'show';
	fake.backdropShown = () => byId('AcceptUIBackground')?.className === 'show';
	fake.containers = () => all(documentElement).filter((node) => node.id === 'AcceptUIContainer').length;

	// A stand-in MutationObserver: what it watches, whether it still does, and how many times it was disconnected.
	class MutationObserver {
		constructor(callback) {
			this.callback = callback;
			this.active = false;
			this.disconnects = 0;
			page.observers.push(this);
		}

		observe(target, options) {
			this.target = target;
			this.options = options;
			this.active = true;
		}

		disconnect() {
			this.active = false;
			this.disconnects++;
		}
	}

	const storage = { setItem: (...args) => page.writes.push(args), getItem: () => null, removeItem: () => {} };
	const sandbox = {
		console,
		document: page.document,
		MutationObserver,
		queueMicrotask,
		fetch: (...args) => page.requests.push(args),
		seocart: { payments: { register: (island) => page.registered.push(island) } },
		localStorage: storage,
		sessionStorage: storage,
		setTimeout: (run, ms) => page.timers.push({ run, ms, cleared: false }),
		clearTimeout: (id) => {
			if (page.timers[id - 1]) {
				page.timers[id - 1].cleared = true;
			}
		},
		...(wp ? { wp } : {}),
	};

	sandbox.window = sandbox;

	if (predefined) {
		sandbox[HANDLER] = () => {};
	}

	const context = vm.createContext(sandbox);

	vm.runInContext(SOURCE, context, { filename: 'island.js' });
	page.island = page.registered[0];
	page.again = () => vm.runInContext(SOURCE, context, { filename: 'island.js' });
	page.sandbox = sandbox;
	page.fake = fake;
	page.scripts = () => head.children.filter((node) => node.tag === 'script');

	// The checkout's Place button, focused, as the shopper's press leaves it.
	page.place = element(page, 'button');
	page.place.id = 'place';
	body.append(page.place);
	page.place.focus();

	// A fresh element for a mount, in the page.
	page.element = () => {
		const el = element(page, 'div');

		body.append(el);

		return el;
	};

	return page;
}

// Lets the script's pending promises and observers run.
function settle() {
	return new Promise((resolve) => setImmediate(resolve));
}

// A payment context, as the host gives one.
function context(changes = {}) {
	return {
		gatewayId: 'authorize_net',
		mode: 'test',
		channel: 'storefront',
		amountMinor: 1999,
		currency: 'USD',
		billingCountry: 'US',
		cartVersion: 3,
		settings: { ...SETTINGS },
		currencies: ['USD'],
		locale: 'en_US',
		...changes,
	};
}

// A plain copy of what the script answered, made in its own context.
const plain = (value) => JSON.parse(JSON.stringify(value));

// Mounts the form and waits until Authorize.Net's script is bound.
async function mounted(options = {}, changes = {}) {
	const page = load(options);
	const el = page.element();
	const handle = await page.island.mount(el, context(changes));

	return { ...page, el, handle };
}

// What confirm() came to, once settled: `{ value }` or `{ error: { name, code, message } }`; `pending` before.
function track(promise) {
	const seen = { state: 'pending' };

	promise.then(
		(value) => Object.assign(seen, { state: 'resolved', value: plain(value) }),
		(error) => Object.assign(seen, { state: 'rejected', error: { name: error.name, code: error.code, message: error.message } })
	);

	return seen;
}

// The notices shown in the form.
function notices(el) {
	return el.children.filter((child) => child.className === 'seocart-notice is-error');
}

test('the island registers as authorize_net, against contract 0.1.0, taking no step itself', () => {
	const { island } = load();

	assert.deepEqual(Object.keys(island), ['id', 'contractVersion', 'supports', 'canMakePayment', 'mount']);
	assert.equal(island.id, 'authorize_net');
	assert.equal(island.contractVersion, '0.1.0');
	assert.deepEqual(plain(island.supports), { action: false });
	assert.equal('action' in island, false);
});

test('canMakePayment answers as the gateway would, row by row, and loads nothing', () => {
	const page = load();
	const rows = [
		[{}, true, 'a payment of 19.99 USD in test mode'],
		[{ mode: 'live' }, true, 'live mode'],
		[{ amountMinor: 1 }, true, 'the smallest amount'],
		[{ amountMinor: 0 }, false, 'nothing to pay'],
		[{ amountMinor: 9999999 }, true, 'the largest amount'],
		[{ amountMinor: 10000000 }, false, 'above the largest amount'],
		[{ amountMinor: 1000.5 }, false, 'not a whole number of minor units'],
		[{ amountMinor: '1999' }, false, 'an amount that is not a number'],
		[{ currency: 'GBP', currencies: ['USD', 'GBP'] }, false, 'a currency the gateway does not take'],
		[{ currencies: ['GBP'] }, false, 'a currency the method does not take'],
		[{ settings: { client_key: SETTINGS.client_key } }, false, 'no API login ID'],
		[{ settings: { ...SETTINGS, api_login_id: '' } }, false, 'an empty API login ID'],
		[{ settings: { ...SETTINGS, api_login_id: 7 } }, false, 'an API login ID that is not text'],
		[{ settings: { api_login_id: SETTINGS.api_login_id } }, false, 'no client key'],
		[{ settings: { ...SETTINGS, client_key: '' } }, false, 'an empty client key'],
		[{ settings: { ...SETTINGS, client_key: null } }, false, 'a client key that is not text'],
		[{ mode: 'staging' }, false, 'a mode with no script'],
		[{ mode: 'toString' }, false, 'a mode named as an object\'s member'],
	];

	for (const [changes, expected, row] of rows) {
		assert.equal(page.island.canMakePayment(context(changes)), expected, row);
	}

	assert.deepEqual([page.scripts().length, page.created.length], [0, 0], 'Nothing is made or loaded.');
});

test('mount() shows the note and AcceptUI\'s button, hidden, with exactly its seven attributes, and creates nothing else', async () => {
	const page = load();
	const el = page.element();
	const mounting = page.island.mount(el, context());

	assert.equal(typeof mounting.then, 'function', 'A promise of the handle.');

	const [note, button] = el.children;

	assert.equal(el.children.length, 2);
	assert.deepEqual([note.tag, note.className, note.textContent], ['p', 'seocart-island__note', WORDS.note]);
	assert.deepEqual([button.tag, button.className, button.type, button.hidden], ['button', 'AcceptUI', 'button', true]);
	assert.deepEqual(plain(button.attributes), {
		'data-apiLoginID': SETTINGS.api_login_id,
		'data-clientKey': SETTINGS.client_key,
		'data-paymentOptions': '{"showCreditCard": true, "showBankAccount": false}',
		'data-billingAddressOptions': '{"show": false, "required": false}',
		'data-acceptUIFormHeaderTxt': 'Card details',
		'data-acceptUIFormBtnTxt': 'Pay',
		'data-responseHandler': HANDLER,
	});

	const handle = await mounting;

	assert.deepEqual(Object.keys(handle), ['confirm', 'showError', 'unmount']);
	assert.deepEqual([...new Set(page.created)].sort(), ['button', 'p', 'script'], 'No input, no frame, no other element of the island\'s.');
	assert.equal(page.fake.bindings.length, 1, 'AcceptUI found the button as it ran.');
});

test('Authorize.Net\'s script is loaded from the mode\'s address alone, with its charset and nothing more, after the button', async () => {
	for (const mode of ['test', 'live']) {
		const page = load();

		page.island.mount(page.element(), context({ mode }));

		const [script] = page.scripts();

		assert.equal(page.scripts().length, 1);
		assert.equal(script.src, SCRIPTS[mode], mode);
		assert.equal(script.charset, 'utf-8');
		assert.deepEqual(plain(script.attributes), {}, 'No other attribute.');
		await settle();
		assert.deepEqual(page.fake.sources, [SCRIPTS[mode]]);
		assert.equal(page.fake.bindings.length, 1, `${mode}: the button was in the page when the script ran.`);
	}
});

test('three mounts load the script once and move the one bound button into each mount\'s element: one container, one answer', async () => {
	const page = load();
	const els = [page.element(), page.element(), page.element()];
	let handle = await page.island.mount(els[0], context());
	const [button] = els[0].children.filter((node) => node.className === 'AcceptUI');

	for (const el of els.slice(1)) {
		handle.unmount();
		assert.deepEqual(els[0].children, [], 'An unmount empties its element.');
		handle = await page.island.mount(el, context());
	}

	assert.equal(els[2].children.at(-1), button, 'The same button.');
	assert.deepEqual([els[0].children.length, els[1].children.length, els[2].children.length], [0, 0, 2]);
	assert.deepEqual([page.scripts().length, page.fake.runs, page.fake.bindings.length, page.fake.containers()], [1, 1, 1, 1]);

	const confirmed = track(handle.confirm({ billing: null }));

	assert.equal(page.fake.shown(), true, 'The bound button opens the form.');
	page.fake.answer();
	await settle();
	assert.equal(confirmed.state, 'resolved');
	assert.equal(page.fake.calls, 1, 'One answer for one submission.');
});

test('a mount while the script is still loading waits for the same load, the button moved into its element', async () => {
	const page = load({ accept: 'manual' });
	const first = track(page.island.mount(page.element(), context()));
	const el = page.element();
	const second = page.island.mount(el, context());

	assert.equal(page.scripts().length, 1);
	assert.equal(el.children.at(-1).className, 'AcceptUI');
	page.loadScript();

	const handle = await second;

	await settle();
	assert.equal(first.state, 'resolved', 'The first mount resolves too; the host unmounts it.');
	assert.equal(typeof handle.confirm, 'function');
	assert.equal(page.fake.bindings.length, 1);
});

test('a script that fails to load, or binds nothing, rejects accept_failed, removes what the mount added, and the next mount loads it again', async () => {
	for (const accept of ['error', 'nobind']) {
		const page = load({ accept });
		const el = page.element();

		await assert.rejects(page.island.mount(el, context()), { name: 'AuthorizeNetIslandError', code: 'accept_failed' }, accept);
		assert.deepEqual([el.children.length, page.scripts().length], [0, 0], `${accept}: the element emptied, the script removed.`);
		assert.equal(all(page.document.body).filter((node) => node.className === 'AcceptUI').length, 0, 'The button removed.');
		assert.equal(page.timers[0].cleared, true, 'The time limit is cleared.');

		page.island.mount(page.element(), context()).catch(() => null);
		assert.equal(page.scripts().length, 1, `${accept}: the next mount loads it again.`);
	}
});

test('a script not bound within 30 seconds rejects accept_timeout, its element and button removed, and the next mount loads it again', async () => {
	const page = load({ accept: 'manual' });
	const el = page.element();
	const mounting = track(page.island.mount(el, context()));

	assert.deepEqual(page.timers.map(({ ms }) => ms), [30000]);
	await settle();
	assert.equal(mounting.state, 'pending', 'Not before the limit.');
	page.timers[0].run();
	await settle();
	assert.deepEqual(plain(mounting.error), { name: 'AuthorizeNetIslandError', code: 'accept_timeout', message: '' });
	assert.deepEqual([el.children.length, page.scripts().length], [0, 0]);

	page.island.mount(page.element(), context());
	assert.equal(page.scripts().length, 1);
});

test('a script that runs before the page is complete is ready once AcceptUI binds, when the page completes', async () => {
	const page = load({ readyState: 'interactive' });
	const mounting = track(page.island.mount(page.element(), context()));

	await settle();
	assert.equal(mounting.state, 'pending', 'Loaded, not yet bound.');
	page.complete();
	await settle();
	assert.equal(mounting.state, 'resolved');
	assert.equal(page.timers[0].cleared, true);
});

test('a mount for another mode or other settings than the script was bound with is refused, and nothing is loaded again', async () => {
	for (const changes of [{ mode: 'live' }, { settings: { ...SETTINGS, client_key: 'AnotherPublicKey' } }]) {
		const page = load();
		const first = await page.island.mount(page.element(), context());
		const el = page.element();

		first.unmount();
		await assert.rejects(page.island.mount(el, context(changes)), { code: 'accept_failed' });
		assert.deepEqual([el.children.length, page.scripts().length], [0, 1]);
	}
});

test('confirm() opens the form and resolves exactly the nonce as the payment token, nothing appended, nothing else', async () => {
	const { handle, fake } = await mounted();
	const confirming = handle.confirm({ billing: { country: 'US', postcode: '46282' } });

	assert.equal(fake.shown(), true, 'The form is open.');
	assert.equal(fake.backdropShown(), true);
	fake.focusFrame();
	fake.answer();
	assert.deepEqual(plain(await confirming), { payment_data: { payment_token: `accept:${NONCE}` } });
});

test('the answer\'s other members are never passed on: only the nonce, and no part of the card, reaches the result', async () => {
	const { handle, fake } = await mounted();
	const confirming = handle.confirm({ billing: null });

	fake.answer();

	const result = JSON.stringify(plain(await confirming));

	for (const value of ['XXXXXXXXXXXX1111', '12/29', '411111', 'Ada', 'Lovelace', 'I_WC_01', 'Successful.']) {
		assert.equal(result.includes(value), false, value);
	}
});

test('a call while the form is open answers the same promise, and opens nothing more', async () => {
	const { handle, fake } = await mounted();
	let clicks = 0;

	fake.bindings[0].button.addEventListener('click', () => clicks++);

	const first = handle.confirm({ billing: null });
	const second = handle.confirm({ billing: null });

	assert.equal(first, second);
	assert.equal(clicks, 1);
	fake.answer();
	await first;
});

test('another descriptor, or a value outside the store\'s grammar, rejects not_a_card', async () => {
	const values = [
		['x'.repeat(31), 'too short'],
		['A'.repeat(1001), 'too long'],
		[`${NONCE.slice(0, 40)} ${NONCE.slice(41)}`, 'a space'],
		['1'.repeat(40), 'digits alone'],
		[`${NONCE.slice(0, 20)}0001234567890${NONCE.slice(33)}`, 'a run of thirteen digits'],
		[undefined, 'none'],
		[12345, 'a number'],
	];
	const answers = [
		[answer({ opaqueData: { dataDescriptor: 'COMMON.VCO.ONLINE.PAYMENT', dataValue: NONCE } }), 'another descriptor'],
		[answer({ opaqueData: undefined }), 'no opaque data'],
		[answer({ messages: { resultCode: 'Pending' } }), 'another result'],
		[null, 'null'],
		['Ok', 'a string'],
		[{}, 'an empty object'],
		...values.map(([value, row]) => [answer({ opaqueData: { dataDescriptor: DESCRIPTOR, dataValue: value } }), row]),
	];

	for (const [given, row] of answers) {
		const { handle, fake } = await mounted();
		const confirming = handle.confirm({ billing: null });

		fake.answer(given);
		await assert.rejects(confirming, { name: 'AuthorizeNetIslandError', code: 'not_a_card', message: '' }, row);
	}
});

test('a refusal of Authorize.Net\'s rejects accept_refused with the island\'s words, never Authorize.Net\'s code or text', async () => {
	const { handle, fake } = await mounted();
	const confirming = handle.confirm({ billing: null });

	fake.answer(answer({ opaqueData: undefined, messages: { resultCode: 'Error', message: [{ code: 'E_WC_05', text: 'Please provide valid credit card number.' }] } }));

	const error = await confirming.catch((thrown) => thrown);

	assert.deepEqual([error.name, error.code, error.message], ['AuthorizeNetIslandError', 'accept_refused', WORDS.accept_refused]);
});

test('a form closed by its control rejects form_closed with the island\'s words, and gives focus back to Place', async () => {
	const { handle, fake, place, document } = await mounted();
	const confirming = track(handle.confirm({ billing: null }));

	fake.focusFrame();
	fake.close();
	await settle();
	assert.deepEqual(confirming.error, { name: 'AuthorizeNetIslandError', code: 'form_closed', message: WORDS.form_closed });
	assert.equal(fake.calls, 0);
	assert.equal(document.activeElement, place, 'Focus is back on Place.');
});

test('an answer gives focus back to Place once the form is gone, but never takes it from where the shopper put it', async () => {
	const answered = await mounted();
	const confirming = answered.handle.confirm({ billing: null });

	answered.fake.focusFrame();
	answered.fake.answer();
	await confirming;
	await settle();
	assert.equal(answered.document.activeElement, answered.place);

	const moved = await mounted();
	const field = moved.element();
	const again = moved.handle.confirm({ billing: null });

	field.focus();
	moved.fake.answer();
	await again;
	await settle();
	assert.equal(moved.document.activeElement, field, 'Focus left where the shopper put it.');
});

test('a click that opens no form rejects accept_failed at once, never leaving confirm() waiting', async () => {
	const { handle, document } = await mounted();

	document.getElementById('AcceptUIContainer').remove();
	await assert.rejects(handle.confirm({ billing: null }), { code: 'accept_failed' });
});

test('unmount() while the form is open rejects unmounted, hides the form, empties the element; a later answer is dropped', async () => {
	const { handle, fake, el, sandbox } = await mounted();
	const confirming = track(handle.confirm({ billing: null }));

	handle.unmount();
	await settle();
	assert.deepEqual(confirming.error, { name: 'AuthorizeNetIslandError', code: 'unmounted', message: '' });
	assert.deepEqual([fake.shown(), fake.backdropShown(), fake.containers()], [false, false, 1], 'The one container, hidden.');
	assert.deepEqual(el.children, []);
	assert.doesNotThrow(() => sandbox[HANDLER](answer()));
	await assert.rejects(handle.confirm({ billing: null }), { code: 'unmounted' });
	handle.showError({ code: 'declined', message: '' });
	assert.deepEqual(el.children, [], 'Nothing is shown after.');
});

test('an answer with nothing pending is dropped, never kept for the next confirm()', async () => {
	const { handle, fake, sandbox } = await mounted();
	const first = handle.confirm({ billing: null });

	fake.answer();
	await first;
	sandbox[HANDLER](answer({ opaqueData: { dataDescriptor: DESCRIPTOR, dataValue: OTHER_NONCE } }));

	const second = track(handle.confirm({ billing: null }));

	await settle();
	assert.equal(second.state, 'pending', 'The late answer settles nothing.');
	assert.equal(fake.shown(), true, 'The form is opened again.');
	fake.answer(answer({ opaqueData: { dataDescriptor: DESCRIPTOR, dataValue: OTHER_NONCE } }));
	await settle();
	assert.deepEqual(second.value, { payment_data: { payment_token: `accept:${OTHER_NONCE}` } });
});

test('an answer for an earlier mount that comes before a later confirm() is never delivered to the later one', async () => {
	const page = load();
	const earlier = await page.island.mount(page.element(), context());
	const abandoned = track(earlier.confirm({ billing: null }));

	earlier.unmount();

	const later = await page.island.mount(page.element(), context({ amountMinor: 2999 }));

	page.fake.answer();
	await settle();
	assert.equal(abandoned.error.code, 'unmounted');

	const confirming = track(later.confirm({ billing: null }));

	await settle();
	assert.equal(confirming.state, 'pending', 'The earlier answer is not the later mount\'s.');
	page.fake.answer(answer({ opaqueData: { dataDescriptor: DESCRIPTOR, dataValue: OTHER_NONCE } }));
	await settle();
	assert.deepEqual(confirming.value, { payment_data: { payment_token: `accept:${OTHER_NONCE}` } });
});

// A known limit, held as it is today. When the host mounts the island again while a confirmation is open (SEOCart's
// host does so on a new amount, as it does not hold a new cart back while an island confirms), the earlier mount's form
// is hidden, not closed: what the shopper typed stays in it, and a card already sent from it is still answered.
// AcceptUI keeps one form for the page, so the later mount's confirm() shows the shopper that same frame, and an answer
// that comes after it opened cannot be told from one it asked for: it resolves the later confirmation, which pays at
// the amount then shown, for the same shopper and the same card. So it stays until the host stops mounting the island
// again during a confirmation.
test('an earlier mount\'s answer that comes after a later confirm() opened the same form resolves the later one, a known limit', async () => {
	const page = load();
	const earlier = await page.island.mount(page.element(), context());
	const abandoned = track(earlier.confirm({ billing: null }));
	const form = page.document.getElementById('AcceptUIContainer');

	// The shopper has sent the card; before Authorize.Net answers, the host mounts the island again for a new amount.
	earlier.unmount();
	assert.equal(page.fake.shown(), false, 'The form is hidden.');

	const later = await page.island.mount(page.element(), context({ amountMinor: 2999 }));
	const confirming = track(later.confirm({ billing: null }));

	assert.equal(page.fake.shown(), true, 'The later confirm() shows the form again.');
	assert.equal(page.document.getElementById('AcceptUIContainer'), form, 'The same form, with what was typed in it.');
	page.fake.answer();
	await settle();
	assert.equal(abandoned.error.code, 'unmounted');
	assert.deepEqual(confirming.value, { payment_data: { payment_token: `accept:${NONCE}` } }, 'The earlier card\'s answer resolves the later confirmation.');
	assert.equal(page.fake.calls, 1, 'One answer, for the one submission.');
});

test('every way a confirmation settles disconnects its watch on the page', async () => {
	const watches = (page) => page.observers.map(({ active, disconnects }) => [active, disconnects]);
	const ways = [
		['answered', ({ fake }) => fake.answer()],
		['no card', ({ fake }) => fake.answer(answer({ opaqueData: undefined }))],
		['refused', ({ fake }) => fake.answer(answer({ opaqueData: undefined, messages: { resultCode: 'Error', message: [] } }))],
		['closed', ({ fake }) => fake.close()],
		['unmounted', ({ handle }) => handle.unmount()],
	];

	for (const [way, end] of ways) {
		const page = await mounted();
		const confirming = track(page.handle.confirm({ billing: null }));

		assert.deepEqual(watches(page), [[true, 0]], `${way}: one watch while the form is open.`);
		end(page);
		await settle();
		assert.notEqual(confirming.state, 'pending', way);
		assert.deepEqual(watches(page), [[false, 1]], `${way}: the watch disconnected.`);
	}

	const failed = await mounted();

	failed.document.getElementById('AcceptUIContainer').remove();
	await assert.rejects(failed.handle.confirm({ billing: null }), { code: 'accept_failed' });
	assert.deepEqual(watches(failed), [[false, 1]], 'A click that opens no form: the watch disconnected.');
});

test('an answer called twice for one submission, as a second binding would, settles once', async () => {
	const { handle, fake } = await mounted();
	const first = handle.confirm({ billing: null });

	fake.answer(answer(), 2);
	await first;

	const second = track(handle.confirm({ billing: null }));

	await settle();
	assert.equal(second.state, 'pending');
});

test('once settled, the nonce is nowhere in the page: no text, no attribute, no storage, no request', async () => {
	const { handle, fake, document, writes, requests } = await mounted();
	const confirming = handle.confirm({ billing: null });

	fake.answer();
	await confirming;
	await settle();

	for (const node of all(document.documentElement)) {
		assert.equal(JSON.stringify([node.textContent, node.attributes, node.src, node.id, node.className]).includes(NONCE), false, `${node.tag} holds the nonce.`);
	}

	assert.deepEqual([writes, requests], [[], []]);
});

test('the handler is the island\'s own: defined once, neither writable nor configurable; a second copy of the script registers nothing', async () => {
	const page = load();
	const descriptor = Object.getOwnPropertyDescriptor(page.sandbox, HANDLER);

	assert.deepEqual([typeof descriptor.value, descriptor.writable, descriptor.configurable], ['function', false, false]);
	assert.doesNotThrow(() => page.again());
	assert.equal(page.registered.length, 1);

	const taken = load({ predefined: true });

	assert.equal(taken.registered.length, 0, 'A page whose handler name is taken gets no island.');
});

test('showError() shows a decline by the store\'s message or the island\'s, and the island\'s own refusals; never any other text', async () => {
	const { el, handle } = await mounted();

	handle.showError({ code: 'declined', message: 'Your card was declined by its bank.' });
	assert.deepEqual(notices(el).map(text), ['Your card was declined by its bank.']);
	assert.equal(notices(el)[0].attributes.role, 'alert');
	assert.equal(el.children[0], notices(el)[0], 'At the top of the form.');

	handle.showError({ code: 'declined', message: '' });
	assert.deepEqual(notices(el).map(text), [WORDS.declined], 'One notice at a time.');

	for (const detail of ['form_closed', 'accept_refused']) {
		handle.showError({ code: 'island_refused', detail, message: 'whatever the message' });
		assert.deepEqual(notices(el).map(text), [WORDS[detail]], detail);
	}

	for (const detail of ['accept_failed', 'not_a_card']) {
		handle.showError({ code: 'island_refused', detail, message: '' });
		assert.deepEqual(notices(el).map(text), [WORDS.form_failed], detail);
	}

	handle.showError({ code: 'island_refused', detail: 'x', message: 'E_WC_05 Please provide valid credit card number.' });
	handle.showError({ code: 'stale', message: 'not mounted' });
	assert.deepEqual(notices(el).map(text), [WORDS.form_failed], 'Another text is never shown.');
});

test('a form that could not be used, opening no form or answering no card, is shown in the island\'s words, never Authorize.Net\'s', async () => {
	const opened = await mounted();

	opened.document.getElementById('AcceptUIContainer').remove();

	const failed = await opened.handle.confirm({ billing: null }).catch((thrown) => thrown);
	const answered = await mounted();
	const confirming = answered.handle.confirm({ billing: null });

	answered.fake.answer(answer({ opaqueData: { dataDescriptor: 'COMMON.VCO.ONLINE.PAYMENT', dataValue: NONCE } }));

	const notCard = await confirming.catch((thrown) => thrown);

	assert.deepEqual([failed.code, notCard.code], ['accept_failed', 'not_a_card']);

	for (const [{ el, handle }, error] of [[opened, failed], [answered, notCard]]) {
		// As the host hands an island's refusal back.
		handle.showError({ code: 'island_refused', detail: error.code, message: error.message });
		assert.deepEqual(notices(el).map(text), [WORDS.form_failed], error.code);
		assert.equal(notices(el)[0].attributes.role, 'alert');
	}
});

test('the next confirm() clears the notice', async () => {
	const { el, handle, fake } = await mounted();

	handle.showError({ code: 'declined', message: '' });

	const confirming = track(handle.confirm({ billing: null }));

	assert.deepEqual(notices(el), []);
	fake.close();
	await settle();
	assert.equal(confirming.error.code, 'form_closed');
});

test('the words go through wp.i18n when the page has it, in the plugin\'s text domain, the form\'s header and button included', async () => {
	const asked = [];
	const wp = { i18n: { __: (words, domain) => (asked.push(domain), `«${words}»`) } };
	const { el } = await mounted({ wp });
	const button = el.children.find((node) => node.className === 'AcceptUI');

	assert.equal(text(el), `«${WORDS.note}»`);
	assert.deepEqual([button.attributes['data-acceptUIFormHeaderTxt'], button.attributes['data-acceptUIFormBtnTxt']], ['«Card details»', '«Pay»']);
	assert.ok(asked.length >= 6);
	assert.deepEqual([...new Set(asked)], ['seocart-gateway-for-authorize-net']);
});
