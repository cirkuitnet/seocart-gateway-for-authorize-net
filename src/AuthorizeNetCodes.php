<?php
/**
 * AuthorizeNetCodes: the words and shapes Authorize.Net documents, against which anything it answers is checked before the gateway repeats it
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

/**
 * Authorize.Net's documented enumerations (result codes, message codes, response and reason codes, transaction statuses, event types) and the shapes of its ids.
 *
 * Owns one fact: which of Authorize.Net's words the gateway may repeat, and which of its reasons
 * are a shopper's decline. An answer is text Authorize.Net wrote, and a field meant for a code can
 * hold anything, a card number or a token included; so the gateway repeats a status, a code or a
 * reason, in a log line or in a result's decline code, only when it is one listed here or of the
 * documented shape, and an id only when it has the shape of a transaction's id; anything else it
 * repeats as nothing. A message's text is never repeated at all.
 *
 * The lists are a snapshot of Authorize.Net's API reference (the response reason codes of
 * https://developer.authorize.net/api/reference/responseCodes.html, the transaction statuses of
 * the Transaction Reporting calls, and the event types of its Webhooks API), so a value Authorize.Net
 * adds later is repeated as nothing, and a result takes the gateway's own code, until it is listed
 * here.
 *
 * @since 0.2.0
 */
final class AuthorizeNetCodes {

	/**
	 * The data descriptor of Accept's opaque data, the one kind of payment the gateway sends: Accept.js's nonce for a card.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ACCEPT_DESCRIPTOR = 'COMMON.ACCEPT.INAPP.PAYMENT';

	/**
	 * The names of the requests the gateway sends, each the one top-level key of its body.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const REQUEST_NAMES = array(
		'createTransactionRequest',
		'getTransactionDetailsRequest',
		'getUnsettledTransactionListRequest',
		'getMerchantDetailsRequest',
		'getSettledBatchListRequest',
		'getTransactionListRequest',
	);

	/**
	 * The transaction types the gateway sends or reads (`transactionRequest.transactionType`, `transaction.transactionType`).
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const TRANSACTION_TYPES = array(
		'authOnlyTransaction',
		'authCaptureTransaction',
		'captureOnlyTransaction',
		'priorAuthCaptureTransaction',
		'refundTransaction',
		'voidTransaction',
	);

	/**
	 * The outcome of a request as a whole (`messages.resultCode`).
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const RESULT_CODES = array( 'Ok', 'Error' );

	/**
	 * A transaction's response codes (`transactionResponse.responseCode`): approved, declined, error, held for review.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const RESPONSE_CODES = array( '1', '2', '3', '4' );

	/**
	 * The response code of an approved transaction.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const APPROVED = '1';

	/**
	 * The response code of a transaction the Fraud Detection Suite holds for review.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const HELD_FOR_REVIEW = '4';

	/**
	 * The reason of a request Authorize.Net refused as a duplicate of one it took inside the duplicate window: it already holds that request.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const DUPLICATE = '11';

	/**
	 * The reason of a refund the referenced transaction cannot take: it does not meet the criteria for a credit, such as being too old.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND_NOT_ALLOWED = '54';

	/**
	 * The reason of a refund that would give back more than the referenced transaction took.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND_EXCEEDS_CAPTURE = '55';

	/**
	 * The reason of a transaction Authorize.Net approved for only part of the amount asked.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const PARTIALLY_APPROVED = '295';

	/**
	 * The reasons that are the card's, its bank's, the processor's or the merchant's own fraud filters' final no to a shopper's payment, each with the gateway's word for it.
	 *
	 * Read by reason code whatever the response code, as a declined response also carries reasons of
	 * the merchant's configuration. The issuer's refusal; the address check; the card's code; both;
	 * the account's fraud filters (FraudScreen, a blocked address, the Fraud Detection Suite's
	 * filters, a held payment the merchant declined); a card number, date or expiry the processor refuses; a card type the
	 * account does not take. Each ends the payment as it was asked, so the shopper is told and may
	 * pay another way. Any other reason, such as the merchant's configuration, a "try again" error or
	 * one not listed, says nothing about the shopper's payment: the gateway logs it and answers
	 * GatewayUnavailable, never a decline.
	 *
	 * @since 0.2.0
	 *
	 * @var array<int, string> By reason code, which PHP keeps as an integer key.
	 */
	public const DECLINES = array(
		// The issuer: declined, referral, pick up the card.
		'2'   => 'declined',
		'3'   => 'declined',
		'4'   => 'declined',
		// The address check failed.
		'27'  => 'avs_mismatch',
		// The card's code: mismatch, mismatch under the merchant's settings, invalid.
		'44'  => 'card_code_mismatch',
		'65'  => 'card_code_mismatch',
		'78'  => 'card_code_mismatch',
		// The address and the card's code both failed.
		'45'  => 'card_check_failed',
		// The account's fraud filters: FraudScreen, a blocked address, a filter of the Fraud Detection Suite, a held payment the merchant declined.
		'41'  => 'declined',
		'250' => 'declined',
		'251' => 'declined',
		'254' => 'declined',
		// A card number, an expiry date or an expired card, refused by the gateway or the processor.
		'6'   => 'invalid_card',
		'7'   => 'invalid_card',
		'8'   => 'invalid_card',
		'315' => 'invalid_card',
		'316' => 'invalid_card',
		'317' => 'invalid_card',
		// A card type the account does not take.
		'17'  => 'card_type_not_accepted',
		'28'  => 'card_type_not_accepted',
	);

	/**
	 * The message codes of a payment token Accept no longer honours, each the decline `invalid_payment_token`: an invalid nonce, Accept's service error, a nonce of another account.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const TOKEN_REFUSALS = array( 'E00114', 'E00115', 'E00116' );

	/**
	 * The reasons of the merchant's own configuration: logged as an error, so the doctor shows it, and answered unavailable.
	 *
	 * The login id or account; the processor's set-up; the currency; the transaction key or
	 * fingerprint; the account's permissions.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const CONFIGURATION = array( '13', '30', '31', '32', '33', '34', '35', '36', '37', '38', '39', '43', '103', '123' );

	/**
	 * The message codes of the merchant's own configuration: credentials Authorize.Net does not accept, an inactive account or API user, an account in Test Mode, a permission the account lacks.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const CONFIGURATION_MESSAGES = array( 'E00007', 'E00008', 'E00009', 'E00011' );

	/**
	 * The reasons of a refund Authorize.Net refuses for good, each with the gateway's word for it: the payment is too old or otherwise not refundable; the refund is more than the payment took.
	 *
	 * Any other reason a refund is refused for, a duplicate's included, says nothing final: the
	 * gateway answers GatewayUnavailable, and the refund's claim stays for queryRefund().
	 *
	 * @since 0.2.0
	 *
	 * @var array<int, string> By reason code, which PHP keeps as an integer key.
	 */
	public const REFUND_DECLINES = array(
		self::REFUND_NOT_ALLOWED     => 'refund_not_allowed',
		self::REFUND_EXCEEDS_CAPTURE => 'refund_exceeds_capture',
	);

	/**
	 * The status of an authorization not yet captured.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const AUTHORIZED = 'authorizedPendingCapture';

	/**
	 * The status of a captured transaction waiting for the day's settlement.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CAPTURED = 'capturedPendingSettlement';

	/**
	 * The status of a settled transaction.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const SETTLED = 'settledSuccessfully';

	/**
	 * The status of a voided transaction.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const VOIDED = 'voided';

	/**
	 * The status of an authorization that expired uncaptured.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const EXPIRED = 'expired';

	/**
	 * The status of a declined transaction.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const TRANSACTION_DECLINED = 'declined';

	/**
	 * The status of a transaction the merchant or the Fraud Detection Suite declined after holding it for review.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FAILED_REVIEW = 'failedReview';

	/**
	 * The status of a refund waiting for the day's settlement.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND_PENDING = 'refundPendingSettlement';

	/**
	 * The status of a settled refund.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND_SETTLED = 'refundSettledSuccessfully';

	/**
	 * The statuses of a transaction (`transaction.transactionStatus`, `transactions[].transactionStatus`).
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const TRANSACTION_STATUSES = array(
		self::AUTHORIZED,
		self::CAPTURED,
		'communicationError',
		self::REFUND_SETTLED,
		self::REFUND_PENDING,
		'approvedReview',
		self::TRANSACTION_DECLINED,
		'couldNotVoid',
		self::EXPIRED,
		'generalError',
		self::FAILED_REVIEW,
		self::SETTLED,
		'settlementError',
		'underReview',
		self::VOIDED,
		'FDSPendingReview',
		'FDSAuthorizedPendingReview',
		'returnedItem',
		'chargeback',
		'chargebackReversal',
		'authorizedPendingRelease',
	);

	/**
	 * The statuses of a transaction the Fraud Detection Suite or a person is still reviewing: no answer yet.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const REVIEW_STATUSES = array( 'FDSPendingReview', 'FDSAuthorizedPendingReview', 'underReview' );

	/**
	 * The event types of Authorize.Net's webhooks (`eventType`).
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const EVENT_TYPES = array(
		'net.authorize.payment.authorization.created',
		'net.authorize.payment.authcapture.created',
		'net.authorize.payment.capture.created',
		'net.authorize.payment.fraud.approved',
		'net.authorize.payment.fraud.declined',
		'net.authorize.payment.fraud.held',
		'net.authorize.payment.priorAuthCapture.created',
		'net.authorize.payment.refund.created',
		'net.authorize.payment.void.created',
		'net.authorize.customer.created',
		'net.authorize.customer.deleted',
		'net.authorize.customer.updated',
		'net.authorize.customer.paymentProfile.created',
		'net.authorize.customer.paymentProfile.deleted',
		'net.authorize.customer.paymentProfile.updated',
		'net.authorize.customer.subscription.cancelled',
		'net.authorize.customer.subscription.created',
		'net.authorize.customer.subscription.expiring',
		'net.authorize.customer.subscription.suspended',
		'net.authorize.customer.subscription.terminated',
		'net.authorize.customer.subscription.updated',
	);

	/**
	 * The words of a transaction's other fields a tape holds and the gateway reads none of: its market type, its product, its card type.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const OTHER_WORDS = array( 'eCommerce', 'Card Not Present', 'Visa', 'MasterCard', 'AmericanExpress', 'Discover', 'JCB', 'DinersClub', 'transaction', 'submitTimeUTC', 'duplicateWindow', 'allowPartialAuth', 'seocart_key' );

	/**
	 * The names of 20 characters or more of the fields Authorize.Net's answers hold, which a tape keeps as words: SEOCart's tape scanner reads an answer that begins with a byte-order mark as text, not as JSON, so a field's name is read as a word of it.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	public const LONG_FIELD_NAMES = array( 'SupplementalDataQualificationIndicator', 'responseReasonDescription', 'authorizationIndicator', 'debtRepaymentIndicator' );

	/**
	 * The shape of a message code: `I` or `E` and five digits.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const MESSAGE_CODE = '/^[IE]\d{5}\z/';

	/**
	 * The shape of a response reason code: one to four digits.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const REASON_CODE = '/^\d{1,4}\z/';

	/**
	 * The shape of a transaction's id: 6 to 12 digits, the first not a zero.
	 *
	 * An id of 13 digits or more would reach the length of a card number, so it is refused as
	 * unreadable rather than repeated.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const TRANS_ID = '/^[1-9]\d{5,11}\z/';

	/**
	 * The shape of a card number as Authorize.Net masks it: `XXXX` and the last four digits, or the four digits alone.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const LAST_FOUR = '/^(?:XXXX)?(\d{4})\z/';

	/**
	 * Returns a transaction's id, when it has the shape of one.
	 *
	 * `0` is not an id: an account in Test Mode answers an approval with it, and holds nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value What the answer or the ledger holds.
	 * @return string|null The id; null for anything else.
	 */
	public static function transId( ?string $value ): ?string {
		return null !== $value && 1 === preg_match( self::TRANS_ID, $value ) ? $value : null;
	}

	/**
	 * Returns a card's masked number exactly as Authorize.Net returned it, when it is `XXXX` and four digits or the four digits alone.
	 *
	 * A refund names the card it gives back to by this value, as the transaction holds it: anything
	 * else, a full card number above all, is refused and never sent.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value The masked number the transaction holds.
	 * @return string|null The value; null for anything else.
	 */
	public static function lastFour( ?string $value ): ?string {
		return null !== $value && 1 === preg_match( self::LAST_FOUR, $value ) ? $value : null;
	}

	/**
	 * Returns a message code, when it has the documented shape.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value What the answer holds.
	 * @return string|null The code; null for anything else.
	 */
	public static function messageCode( ?string $value ): ?string {
		return null !== $value && 1 === preg_match( self::MESSAGE_CODE, $value ) ? $value : null;
	}

	/**
	 * Returns a response reason code, when it has the documented shape.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value What the answer holds.
	 * @return string|null The code; null for anything else.
	 */
	public static function reasonCode( ?string $value ): ?string {
		return null !== $value && 1 === preg_match( self::REASON_CODE, $value ) ? $value : null;
	}

	/**
	 * Returns a response code, when it is one Authorize.Net documents.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value What the answer holds.
	 * @return string|null The code; null for anything else.
	 */
	public static function responseCode( ?string $value ): ?string {
		return self::oneOf( $value, self::RESPONSE_CODES );
	}

	/**
	 * Returns a request's result code, when it is one Authorize.Net documents.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value What the answer holds.
	 * @return string|null The code; null for anything else.
	 */
	public static function resultCode( ?string $value ): ?string {
		return self::oneOf( $value, self::RESULT_CODES );
	}

	/**
	 * Returns a transaction's status, when it is one Authorize.Net documents.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value What the answer holds.
	 * @return string|null The status; null for anything else.
	 */
	public static function status( ?string $value ): ?string {
		return self::oneOf( $value, self::TRANSACTION_STATUSES );
	}

	/**
	 * Returns a webhook's event type, when it is one Authorize.Net documents.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value What the delivery holds.
	 * @return string|null The type; null for anything else.
	 */
	public static function eventType( ?string $value ): ?string {
		return self::oneOf( $value, self::EVENT_TYPES );
	}

	/**
	 * Returns the gateway's word for a reason that is a shopper's decline, or null when the reason is not one.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null        $reason   The response reason code.
	 * @param array<int, string> $declines Optional. The reasons that are declines, with their words. Default DECLINES, an authorization's.
	 * @return string|null The word, such as `avs_mismatch`; null when the reason is not one of them.
	 */
	public static function declineWord( ?string $reason, array $declines = self::DECLINES ): ?string {
		return null !== self::reasonCode( $reason ) ? $declines[ (int) $reason ] ?? null : null;
	}

	/**
	 * Returns every word of Authorize.Net's the gateway may repeat or read, for a test's declaration of what is public.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The words, each once.
	 */
	public static function words(): array {
		return array_values(
			array_unique(
				array_merge(
					array( self::ACCEPT_DESCRIPTOR ),
					self::REQUEST_NAMES,
					self::TRANSACTION_TYPES,
					self::RESULT_CODES,
					self::TRANSACTION_STATUSES,
					self::EVENT_TYPES,
					self::OTHER_WORDS,
					self::LONG_FIELD_NAMES,
					self::TOKEN_REFUSALS,
					self::CONFIGURATION_MESSAGES
				)
			)
		);
	}

	/**
	 * Returns a value when a list holds it.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $value The value.
	 * @param string[]    $known The values Authorize.Net documents.
	 * @return string|null The value; null when it is not one of them.
	 *
	 * @phpstan-param list<string> $known
	 */
	private static function oneOf( ?string $value, array $known ): ?string {
		return null !== $value && in_array( $value, $known, true ) ? $value : null;
	}
}
