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

use SEOCart\Contracts\Payment\GatewayResult;
use SEOCart\Contracts\Payment\Operation;
use SEOCart\Contracts\Payment\Outcome;
use SEOCart\Support\Money;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report an answer the gateway cannot read, which it turns into GatewayUnavailable; they are never HTML.

/**
 * Builds the GatewayResult SEOCart applies from what Authorize.Net said.
 *
 * Owns one fact: how a payment at Authorize.Net is named in a result. A payment is one
 * transaction, named by its `transId`: it is the result's provider intent, and the object of its
 * authorization, its capture and its void, the ledger keeping each by its operation; a refund is a
 * transaction of its own, and names it, or the payment's when the refund was made by voiding the
 * payment before it settled. A decline carries the gateway's own word for Authorize.Net's reason,
 * never its text. Pure: it reads only what it is given, keeps nothing and logs nothing.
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
}
