<?php
/**
 * Results: what an Authorize.Net answer, transaction or event means, as SEOCart applies it
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Contracts\Payment\CaptureRequest;
use SEOCart\Contracts\Payment\GatewayRefund;
use SEOCart\Contracts\Payment\GatewayResult;
use SEOCart\Contracts\Payment\Operation;
use SEOCart\Contracts\Payment\Outcome;
use SEOCart\Contracts\Payment\PaymentGateway;
use SEOCart\Contracts\Payment\VoidRequest;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report an answer the gateway cannot read, which it turns into GatewayUnavailable; they are never HTML.

/**
 * Builds the GatewayResult SEOCart applies from what Authorize.Net said.
 *
 * Owns one fact: how a payment at Authorize.Net is named in a result, and what each state of its
 * transaction means. A payment is one transaction, named by its `transId`: it is the result's
 * provider intent, and the object of its authorization, its capture and its void, the ledger keeping
 * each by its operation; a refund is a transaction of its own, and names it, or the payment's when
 * the refund was made by voiding the payment before it settled. A decline carries the gateway's own
 * word for Authorize.Net's reason, never its text. A state the gateway cannot act on is an
 * \UnexpectedValueException, which the gateway logs with the state and answers as no answer. Pure:
 * it reads only what it is given, keeps nothing and logs nothing.
 *
 * @since 0.2.0
 */
final class Results {

	/**
	 * The decline code when Authorize.Net gave no reason the gateway lists.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const DECLINED = 'declined';

	/**
	 * The decline code of a payment the merchant, or the Fraud Detection Suite, declined after holding it for review.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FRAUD_REVIEW_DECLINED = 'fraud_review_declined';

	/**
	 * The decline code of a payment token the gateway does not accept, or Accept no longer honours.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const INVALID_TOKEN = 'invalid_payment_token';

	/**
	 * The decline code of an authorization Authorize.Net approved for another amount than the one asked, which the gateway voided.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const AMOUNT_CHANGED = 'amount_changed';

	/**
	 * The decline code of a payment Authorize.Net voided, or let expire, before it was captured.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const EXPIRED = 'expired';

	/**
	 * The decline code of a capture of an authorization that was voided, such as by a person at Authorize.Net.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const AUTHORIZATION_VOIDED = 'authorization_voided';

	/**
	 * The decline code of a capture of an authorization that expired.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const AUTHORIZATION_EXPIRED = 'authorization_expired';

	/**
	 * The decline code of a refund of part of a payment that has not settled yet: Authorize.Net refunds a part only after settlement.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND_NOT_SETTLED = 'refund_not_settled';

	/**
	 * The decline code of a refund Authorize.Net voided before it settled.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND_VOIDED = 'refund_voided';

	/**
	 * Builds a result of this gateway, turning a value the contract refuses into an answer the gateway cannot read.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the contract refuses the result, such as an approved refund of nothing.
	 *
	 * @param Operation   $operation        The operation.
	 * @param Outcome     $outcome          The outcome.
	 * @param string      $intentUuid       The intent; empty when only the transaction is known, as in a webhook.
	 * @param Money       $amount           The amount.
	 * @param string|null $providerObjectId The transaction the outcome is about.
	 * @param string|null $providerIntentId The payment's transaction.
	 * @param string|null $errorCode        Optional. The decline's code. Default none.
	 * @return GatewayResult The result.
	 */
	public static function result( Operation $operation, Outcome $outcome, string $intentUuid, Money $amount, ?string $providerObjectId, ?string $providerIntentId, ?string $errorCode = null ): GatewayResult {
		try {
			return new GatewayResult( Gateway::ID, $operation, $outcome, $intentUuid, $amount, $providerObjectId, $providerIntentId, $errorCode );
		} catch ( \InvalidArgumentException $refused ) {
			throw new \UnexpectedValueException( 'An answer the payment contract does not accept as a result.', 0, $refused );
		}
	}

	/**
	 * Returns an operation Authorize.Net approved on a payment's own transaction: an authorization, a capture, a void, or a refund made by voiding the payment.
	 *
	 * @since 0.2.0
	 *
	 * @param Operation $operation  The operation.
	 * @param string    $intentUuid The intent.
	 * @param Money     $amount     The amount it moved: the request's.
	 * @param string    $transId    The payment's transaction, its object and its intent.
	 * @return GatewayResult The result.
	 */
	public static function approved( Operation $operation, string $intentUuid, Money $amount, string $transId ): GatewayResult {
		return self::result( $operation, Outcome::Approved, $intentUuid, $amount, $transId, $transId );
	}

	/**
	 * Returns an operation declined, with the gateway's word for why.
	 *
	 * @since 0.2.0
	 *
	 * @param Operation   $operation  The operation.
	 * @param string      $intentUuid The intent.
	 * @param Money       $amount     The amount asked.
	 * @param string|null $transId    The transaction Authorize.Net made of the declined request, when it made one.
	 * @param string      $code       The decline's code.
	 * @return GatewayResult The result.
	 */
	public static function declined( Operation $operation, string $intentUuid, Money $amount, ?string $transId, string $code ): GatewayResult {
		return self::result( $operation, Outcome::Declined, $intentUuid, $amount, $transId, null, $code );
	}

	/**
	 * Returns an authorization the Fraud Detection Suite holds for review: no answer yet, named by its transaction, with no object.
	 *
	 * @since 0.2.0
	 *
	 * @param string $intentUuid The intent.
	 * @param Money  $amount     The amount asked.
	 * @param string $transId    The payment's transaction.
	 * @return GatewayResult The result.
	 */
	public static function pending( string $intentUuid, Money $amount, string $transId ): GatewayResult {
		return self::result( Operation::Authorize, Outcome::Pending, $intentUuid, $amount, null, $transId );
	}

	/**
	 * Returns the refund Authorize.Net made as a transaction of its own.
	 *
	 * @since 0.2.0
	 *
	 * @param GatewayRefund $refund   The refund.
	 * @param Money         $amount   The amount it gave back.
	 * @param string        $refundId The refund's transaction.
	 * @param string        $transId  The payment's transaction.
	 * @return GatewayResult The result.
	 */
	public static function refunded( GatewayRefund $refund, Money $amount, string $refundId, string $transId ): GatewayResult {
		return self::result( Operation::Refund, Outcome::Approved, $refund->intentUuid, $amount, $refundId, $transId );
	}

	/**
	 * Returns where a payment stands, from its transaction as a read answered it: the status query's table.
	 *
	 * An authorization still to capture is the authorization, of the amount Authorize.Net holds; a
	 * capture, settled or not, is the capture, of the amount it took: pending settlement is where
	 * every approved transaction stands until the day's batch, as final as Authorize.Net gets. A
	 * transaction still under review is no answer yet. A voided or expired one is declined `expired`,
	 * never an approved void, and a declined one is declined with the gateway's word for its reason.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the state is one the gateway does not act on, or an amount cannot be read.
	 *
	 * @param array<mixed> $transaction The transaction.
	 * @param string       $intentUuid  The intent.
	 * @param Currency     $currency    The intent's currency, the one Authorize.Net's amounts are read in.
	 * @param string       $transId     The payment's transaction.
	 * @return GatewayResult|null The result; null while it is under review.
	 */
	public static function payment( array $transaction, string $intentUuid, Currency $currency, string $transId ): ?GatewayResult {
		$status = Fields::text( $transaction, 'transactionStatus' );

		if ( in_array( $status, AuthorizeNetCodes::REVIEW_STATUSES, true ) ) {
			return null;
		}

		return match ( $status ) {
			AuthorizeNetCodes::AUTHORIZED                                           => self::approved( Operation::Authorize, $intentUuid, self::amountOf( $transaction, 'authAmount', $currency ), $transId ),
			AuthorizeNetCodes::CAPTURED, AuthorizeNetCodes::SETTLED                 => self::approved( Operation::Capture, $intentUuid, self::amountOf( $transaction, 'settleAmount', $currency ), $transId ),
			AuthorizeNetCodes::VOIDED, AuthorizeNetCodes::EXPIRED                   => self::result( Operation::Authorize, Outcome::Declined, $intentUuid, self::amountOf( $transaction, 'authAmount', $currency ), $transId, $transId, self::EXPIRED ),
			AuthorizeNetCodes::TRANSACTION_DECLINED, AuthorizeNetCodes::FAILED_REVIEW => self::result( Operation::Authorize, Outcome::Declined, $intentUuid, self::amountOf( $transaction, 'authAmount', $currency ), $transId, $transId, AuthorizeNetCodes::declineWord( Fields::text( $transaction, 'responseReasonCode' ) ) ?? self::DECLINED ),
			default                                                                 => throw new \UnexpectedValueException( 'A payment in a state the status query does not act on.' ),
		};
	}

	/**
	 * Returns what a capture's own transaction says once Authorize.Net answered the capture with anything but its approval: the transaction's state decides, not the reason.
	 *
	 * Captured for the amount asked: the capture, asked again after its answer was lost. Voided or
	 * expired: the capture declined. Anything else is no answer.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the transaction stands in another state, or captured another amount.
	 *
	 * @param array<mixed>   $transaction The payment's transaction, read after the capture's answer.
	 * @param CaptureRequest $request     The capture.
	 * @param string         $transId     The payment's transaction.
	 * @return GatewayResult The result.
	 */
	public static function afterCapture( array $transaction, CaptureRequest $request, string $transId ): GatewayResult {
		$status = Fields::text( $transaction, 'transactionStatus' );

		if ( in_array( $status, array( AuthorizeNetCodes::CAPTURED, AuthorizeNetCodes::SETTLED ), true ) && Amounts::matches( Fields::text( $transaction, 'settleAmount' ), $request->amount ) ) {
			return self::approved( Operation::Capture, $request->intentUuid, $request->amount, $transId );
		}

		return match ( $status ) {
			AuthorizeNetCodes::VOIDED  => self::declined( Operation::Capture, $request->intentUuid, $request->amount, null, self::AUTHORIZATION_VOIDED ),
			AuthorizeNetCodes::EXPIRED => self::declined( Operation::Capture, $request->intentUuid, $request->amount, null, self::AUTHORIZATION_EXPIRED ),
			default                    => throw new \UnexpectedValueException( 'A capture whose transaction is neither captured for the amount asked, nor voided, nor expired.' ),
		};
	}

	/**
	 * Returns what a void's own transaction says once Authorize.Net answered the void with anything but its approval: voided or expired, the void, asked again after its answer was lost.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the transaction stands in another state, such as captured by a person at Authorize.Net.
	 *
	 * @param array<mixed> $transaction The payment's transaction, read after the void's answer.
	 * @param VoidRequest  $request     The void.
	 * @param string       $transId     The payment's transaction.
	 * @return GatewayResult The void, of the amount it released: the request's.
	 */
	public static function afterVoid( array $transaction, VoidRequest $request, string $transId ): GatewayResult {
		if ( in_array( Fields::text( $transaction, 'transactionStatus' ), array( AuthorizeNetCodes::VOIDED, AuthorizeNetCodes::EXPIRED ), true ) ) {
			return self::approved( Operation::Void, $request->intentUuid, $request->amount, $transId );
		}

		throw new \UnexpectedValueException( 'A void whose transaction is neither voided nor expired.' );
	}

	/**
	 * Returns a refund's own transaction, found by a search, as a result: given back, settled or not, or voided before it settled.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the refund stands in another state, or its amount cannot be read.
	 *
	 * @param array<mixed>  $transaction The refund's transaction.
	 * @param GatewayRefund $refund      The refund, as it was asked.
	 * @param string        $transId     The payment's transaction.
	 * @return GatewayResult The result.
	 */
	public static function refundFound( array $transaction, GatewayRefund $refund, string $transId ): GatewayResult {
		$refundId = AuthorizeNetCodes::transId( Fields::text( $transaction, 'transId' ) ) ?? throw new \UnexpectedValueException( 'A refund named by no transaction.' );
		$amount   = self::amountOf( $transaction, 'settleAmount', $refund->amount->currency() );

		return match ( Fields::text( $transaction, 'transactionStatus' ) ) {
			AuthorizeNetCodes::REFUND_PENDING, AuthorizeNetCodes::REFUND_SETTLED => self::refunded( $refund, $amount, $refundId, $transId ),
			AuthorizeNetCodes::VOIDED                                            => self::result( Operation::Refund, Outcome::Declined, $refund->intentUuid, $amount, $refundId, $transId, self::REFUND_VOIDED ),
			default                                                              => throw new \UnexpectedValueException( 'A refund in a state the gateway does not act on.' ),
		};
	}

	/**
	 * Returns an authorization the provider has no record of: declined `not_found`, which SEOCart believes only past its search delay.
	 *
	 * @since 0.2.0
	 *
	 * @param string $intentUuid The intent.
	 * @param Money  $amount     The amount asked.
	 * @return GatewayResult The result.
	 */
	public static function notFound( string $intentUuid, Money $amount ): GatewayResult {
		return self::declined( Operation::Authorize, $intentUuid, $amount, null, PaymentGateway::NOT_FOUND );
	}

	/**
	 * Tells whether an approval names another amount than the one asked: a partial approval, which the gateway never takes.
	 *
	 * The gateway always asks for no partial approval, but an account's own setting may still give
	 * one. Its marks are a partial approval's reason, a split tender's id, or a prepaid card's approved
	 * amount other than the one asked.
	 *
	 * @since 0.2.0
	 *
	 * @param ApiAnswer $answer The authorization's answer.
	 * @param Money     $asked  The amount asked.
	 * @return bool True when it does.
	 */
	public static function partiallyApproved( ApiAnswer $answer, Money $asked ): bool {
		$response = $answer->transactionResponse();
		$approved = Fields::text( $response, 'prePaidCard', 'approvedAmount' );

		return AuthorizeNetCodes::PARTIALLY_APPROVED === $answer->reasonCode()
			|| null !== Fields::text( $response, 'splitTenderId' )
			|| ( null !== $approved && ! Amounts::matches( $approved, $asked ) );
	}

	/**
	 * Reads an amount of a transaction, in the intent's currency.
	 *
	 * @since 0.2.0
	 *
	 * @throws \UnexpectedValueException When the amount cannot be read.
	 *
	 * @param array<mixed> $transaction The transaction.
	 * @param string       $field       The amount's field.
	 * @param Currency     $currency    The currency.
	 * @return Money The amount.
	 */
	private static function amountOf( array $transaction, string $field, Currency $currency ): Money {
		return Amounts::money( Fields::text( $transaction, $field ), $currency );
	}
}
