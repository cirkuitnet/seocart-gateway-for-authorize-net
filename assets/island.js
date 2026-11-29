/**
 * SEOCart Gateway for Authorize.Net: the card payment in SEOCart's checkout, a payment island as SEOCart's
 * docs/payment-islands.md describes one.
 *
 * The card is typed into Authorize.Net's own payment form (its hosted form, AcceptUI.js), which opens over the page
 * when the shopper places the order and answers with a one-time nonce. confirm() opens the form and resolves with that
 * nonce as the payment token; the store then authorizes the payment with it at once.
 *
 * - Authorize.Net's script binds itself once, as it runs, to the first button of the class `AcceptUI` in the page,
 *   reading the button's attributes then. So the script is loaded once, after the first mount's button is in the
 *   page, and that one button is moved into each later mount's element: a script loaded again would bind again and
 *   answer each submission once for every time it ran.
 * - The form tells the page nothing when it is closed without a card: AcceptUI removes its container, the element
 *   that holds the form's frame and carries the class `show` while the form is open. The island reads that, in the
 *   page's own document, and never anything inside the frame.
 *
 * Shipped as written (ES2020, no build, no dependency). It sends no request of its own, keeps nothing, and never
 * creates, reads or watches a field for the card: the card exists only in Authorize.Net's frame.
 */
( function () {
	'use strict';

	// Authorize.Net's script for the form, loaded from Authorize.Net alone, by mode.
	const SCRIPTS = { test: 'https://jstest.authorize.net/v3/AcceptUI.js', live: 'https://js.authorize.net/v3/AcceptUI.js' };

	// What canMakePayment() mirrors of the gateway's isAvailable(); tests/Unit/IslandTest.php holds each to
	// Gateway::CURRENCIES, Gateway::MINIMUM_MINOR and Gateway::MAXIMUM_MINOR.
	const CURRENCIES = [ 'USD' ];
	const MINIMUM_MINOR = 1;
	const MAXIMUM_MINOR = 9999999;

	// The two public settings the form needs: Gateway::API_LOGIN_ID and Gateway::CLIENT_KEY.
	const LOGIN_SETTING = 'api_login_id';
	const KEY_SETTING = 'client_key';

	// The payment token the store reads (PaymentTokens::PREFIX), and Accept's descriptor of a card's nonce
	// (AuthorizeNetCodes::ACCEPT_DESCRIPTOR).
	const PREFIX = 'accept:';
	const DESCRIPTOR = 'COMMON.ACCEPT.INAPP.PAYMENT';

	// The global function the form answers, named on the button.
	const HANDLER = 'seocartAuthorizeNetResponse';

	// How long Authorize.Net's script may take to load and bind, in milliseconds.
	const READY_MS = 30000;

	// AcceptUI's container and backdrop, by id, in the page's document.
	const CONTAINER = 'AcceptUIContainer';
	const BACKDROP = 'AcceptUIBackground';

	// A nonce the store's grammar takes: base64 text, its pattern that of the value in PaymentTokens::TOKEN, its fewest
	// characters the first of PaymentTokens::VALUE_LENGTH (tests/Unit/IslandTest.php holds both to them). One that
	// holds a run of thirteen digits is refused too, so nothing like a card number is ever sent.
	const VALUE = /^[A-Za-z0-9+\/]{30,1000}={0,2}$/;
	const VALUE_MINIMUM = 32;

	// The words the shopper reads, translated through WordPress's wp.i18n when the page has it.
	const i18n = window.wp && window.wp.i18n;
	const __ = ( text, domain ) => ( i18n && 'function' === typeof i18n.__ ? i18n.__( text, domain ) : text );
	const WORDS = {
		note: __( 'You type your card into Authorize.Net\'s secure form, which opens when you place the order.', 'seocart-gateway-for-authorize-net' ),
		header: __( 'Card details', 'seocart-gateway-for-authorize-net' ),
		button: __( 'Pay', 'seocart-gateway-for-authorize-net' ),
		form_closed: __( 'The card form was closed before the card was sent. Place the order again to enter your card.', 'seocart-gateway-for-authorize-net' ),
		accept_refused: __( 'Authorize.Net could not take this card. Check it and place the order again.', 'seocart-gateway-for-authorize-net' ),
		form_failed: __( 'Authorize.Net\'s card form could not be used. Reload the page and place the order again.', 'seocart-gateway-for-authorize-net' ),
		declined: __( 'The payment was declined.', 'seocart-gateway-for-authorize-net' ),
	};

	// Authorize.Net's script on this page, once loaded: its address, the two settings its button names, the script's
	// element, the button and whether it is bound. One per page, as AcceptUI binds once.
	let accept = null;

	// Takes the form's next answer: set by the confirm() that opened the form, for that confirm() alone.
	let answering = null;

	// An error of the island's, named for the console, which logs its name alone.
	function islandError( code, message = '' ) {
		const error = new Error( message );

		error.name = 'AuthorizeNetIslandError';
		error.code = code;

		return error;
	}

	// Creates an element.
	function node( tag, className = '', text = '' ) {
		const made = document.createElement( tag );

		made.className = className;
		made.textContent = text;

		return made;
	}

	// Whether Authorize.Net takes the payment, as the gateway's isAvailable() says: both public settings, a mode with a
	// script, a currency the method and the gateway take, an amount within the gateway's bounds.
	function canMakePayment( ctx ) {
		const login = ctx.settings[ LOGIN_SETTING ];
		const key = ctx.settings[ KEY_SETTING ];

		return (
			'string' === typeof login &&
			'' !== login &&
			'string' === typeof key &&
			'' !== key &&
			'string' === typeof SCRIPTS[ ctx.mode ] &&
			ctx.currencies.includes( ctx.currency ) &&
			CURRENCIES.includes( ctx.currency ) &&
			Number.isInteger( ctx.amountMinor ) &&
			ctx.amountMinor >= MINIMUM_MINOR &&
			ctx.amountMinor <= MAXIMUM_MINOR
		);
	}

	// Whether the form is open: AcceptUI's container is in the page and shown.
	function shown() {
		const container = document.getElementById( CONTAINER );

		return Boolean( container && container.classList.contains( 'show' ) );
	}

	// The button AcceptUI binds to: never shown, never focused, never read by a screen reader.
	function trigger( login, key ) {
		const button = node( 'button', 'AcceptUI' );
		const attributes = {
			'data-apiLoginID': login,
			'data-clientKey': key,
			'data-paymentOptions': '{"showCreditCard": true, "showBankAccount": false}',
			'data-billingAddressOptions': '{"show": false, "required": false}',
			'data-acceptUIFormHeaderTxt': WORDS.header,
			'data-acceptUIFormBtnTxt': WORDS.button,
			'data-responseHandler': HANDLER,
		};

		button.type = 'button';
		button.hidden = true;

		for ( const [ name, value ] of Object.entries( attributes ) ) {
			button.setAttribute( name, value );
		}

		return button;
	}

	// Forgets a script that did not bind, and removes its element and its button.
	function forget( loaded ) {
		if ( accept === loaded ) {
			accept = null;
		}

		loaded.script.remove();
		loaded.button.remove();
	}

	// Loads Authorize.Net's script, its button already in the page, and resolves once AcceptUI has bound it: its
	// container is in the page. AcceptUI binds as it runs, or, when it runs before the page is complete, once the page
	// is. A script that fails, binds nothing, or is not bound within READY_MS is forgotten, and rejects.
	function load( loaded ) {
		const script = document.createElement( 'script' );

		script.src = loaded.src;
		script.charset = 'utf-8';
		loaded.script = script;

		return new Promise( ( resolve, reject ) => {
			const fail = ( code ) => {
				stop();
				forget( loaded );
				reject( islandError( code ) );
			};
			const check = () => {
				if ( document.getElementById( CONTAINER ) ) {
					stop();
					resolve();
				} else if ( 'complete' === document.readyState ) {
					fail( 'accept_failed' );
				}
			};
			const limit = window.setTimeout( () => fail( 'accept_timeout' ), READY_MS );
			const stop = () => {
				window.clearTimeout( limit );
				document.removeEventListener( 'readystatechange', check );
			};

			script.addEventListener( 'load', () => {
				document.addEventListener( 'readystatechange', check );
				check();
			} );
			script.addEventListener( 'error', () => fail( 'accept_failed' ) );
			document.head.append( script );
		} );
	}

	// Puts AcceptUI's button in a mount's element, loading the script for the first mount, and resolves once it is
	// bound. A mount for another mode or other settings than the script was bound with is refused: AcceptUI cannot
	// bind again on this page.
	function bind( el, ctx ) {
		const src = SCRIPTS[ ctx.mode ];
		const login = ctx.settings[ LOGIN_SETTING ];
		const key = ctx.settings[ KEY_SETTING ];

		if ( accept && ( accept.src !== src || accept.login !== login || accept.key !== key ) ) {
			return Promise.reject( islandError( 'accept_failed' ) );
		}

		if ( ! accept ) {
			accept = { src, login, key, button: trigger( login, key ) };
			el.append( accept.button );
			accept.ready = load( accept );
		} else {
			el.append( accept.button );
		}

		return accept.ready;
	}

	// Gives focus back to an element once the form is gone, unless the shopper has moved it into the page since.
	function giveFocus( element ) {
		const active = document.activeElement;
		const away = ! active || active === document.body || active === document.documentElement || Boolean( active.closest && active.closest( `#${ CONTAINER }` ) );

		if ( away && element && element !== document.body && element.isConnected && 'function' === typeof element.focus ) {
			element.focus();
		}
	}

	// Reads the members of the form's answer the island needs, and no other: its result, the nonce's descriptor and
	// the nonce. The answer also names the card in part (masked number, first digits, expiry), which is never read.
	function read( answer ) {
		try {
			const opaque = answer.opaqueData || {};

			return { result: answer.messages.resultCode, descriptor: opaque.dataDescriptor, value: opaque.dataValue };
		} catch {
			return {};
		}
	}

	/**
	 * Shows the note, puts AcceptUI's button in the element, and resolves once Authorize.Net's script has bound it.
	 *
	 * @param {HTMLElement} el  The element to show it in, fresh for this mount.
	 * @param {Object}      ctx The payment context.
	 * @return {Promise<Object>} The handle: confirm(), showError(), unmount().
	 */
	function mount( el, ctx ) {
		let live = true;
		let pending = null;
		let notice = null;

		const clearNotice = () => {
			if ( notice ) {
				notice.remove();
				notice = null;
			}
		};

		const show = ( message ) => {
			clearNotice();
			notice = node( 'div', 'seocart-notice is-error', message );
			notice.setAttribute( 'role', 'alert' );
			el.prepend( notice );
		};

		const handle = {
			/**
			 * Opens Authorize.Net's form and waits for its answer: the nonce, as the payment token. A second call while
			 * the form is open is answered the same.
			 *
			 * @return {Promise<Object>} `{ payment_data: { payment_token } }`.
			 */
			confirm() {
				if ( pending ) {
					return pending.promise;
				}

				if ( ! live ) {
					return Promise.reject( islandError( 'unmounted' ) );
				}

				clearNotice();

				const focused = document.activeElement;
				const mine = {};
				const watcher = new MutationObserver( () => shown() || mine.end( islandError( 'form_closed', WORDS.form_closed ) ) );
				const take = ( answer ) => {
					const { result, descriptor, value } = read( answer );

					if ( 'Ok' === result && DESCRIPTOR === descriptor && 'string' === typeof value && VALUE.test( value ) && value.length >= VALUE_MINIMUM && ! /\d{13}/.test( value ) ) {
						mine.end( null, { payment_data: { payment_token: PREFIX + value } } );
					} else {
						mine.end( 'Error' === result ? islandError( 'accept_refused', WORDS.accept_refused ) : islandError( 'not_a_card' ) );
					}
				};

				mine.promise = new Promise( ( resolve, reject ) => {
					// Settles the confirmation once, whatever comes first: the answer, the form closed, the unmount.
					mine.end = ( error, result ) => {
						if ( pending !== mine ) {
							return;
						}

						pending = null;
						watcher.disconnect();

						if ( answering === take ) {
							answering = null;
						}

						queueMicrotask( () => giveFocus( focused ) );

						if ( error ) {
							reject( error );
						} else {
							resolve( result );
						}
					};
				} );

				pending = mine;
				answering = take;
				watcher.observe( document.body, { childList: true } );

				if ( accept ) {
					accept.button.click();
				}

				if ( ! shown() ) {
					mine.end( islandError( 'accept_failed' ) );
				}

				return mine.promise;
			},

			/**
			 * Shows a decline, by the store's message or the island's, or the island's words for its own refusals: the form
			 * closed, the card refused, and the form that could not be opened or answered no card. Never a word of
			 * Authorize.Net's.
			 *
			 * @param {Object} given The error: code, detail, message.
			 */
			showError( given ) {
				const code = given && given.code;
				const message = String( ( given && given.message ) || '' );
				const detail = given && given.detail;

				if ( ! live ) {
					return;
				}

				if ( 'declined' === code ) {
					show( message || WORDS.declined );
				} else if ( 'form_closed' === detail || 'accept_refused' === detail ) {
					show( WORDS[ detail ] );
				} else if ( 'accept_failed' === detail || 'not_a_card' === detail ) {
					show( WORDS.form_failed );
				}
			},

			/**
			 * Abandons the confirmation in flight, which rejects `unmounted`, hides the form when it is open, and empties
			 * the element, the button with it.
			 */
			unmount() {
				live = false;

				if ( pending ) {
					pending.end( islandError( 'unmounted' ) );

					for ( const id of [ CONTAINER, BACKDROP ] ) {
						const part = document.getElementById( id );

						if ( part ) {
							part.classList.remove( 'show' );
						}
					}
				}

				el.replaceChildren();
			},
		};

		el.append( node( 'p', 'seocart-island__note', WORDS.note ) );

		return bind( el, ctx ).then(
			() => handle,
			( error ) => {
				el.replaceChildren();
				throw error;
			}
		);
	}

	// The form's answer goes to the confirm() that opened the form, and to nothing else; with none waiting, it is dropped.
	if ( Object.prototype.hasOwnProperty.call( window, HANDLER ) ) {
		return;
	}

	Object.defineProperty( window, HANDLER, {
		value( answer ) {
			const take = answering;

			answering = null;

			if ( take ) {
				take( answer );
			}
		},
	} );

	( ( window.seocart = window.seocart || {} ).payments = window.seocart
		.payments || {
		queue: [],
		register( island ) {
			this.queue.push( island );
		},
	} ).register( {
		id: 'authorize_net',
		contractVersion: '0.1.0',
		supports: { action: false },
		canMakePayment,
		mount,
	} );
} )();
