<?php
/**
 * RequestBodies: the body of each request the gateway sends to Authorize.Net, in the order its schema reads
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Contracts\Payment\BillingContact;
use SEOCart\Contracts\Payment\CaptureRequest;
use SEOCart\Contracts\Payment\GatewayRefund;
use SEOCart\Contracts\Payment\PaymentRequest;

/**
 * Builds what follows the credentials in each request, field by field in the order Authorize.Net's schema gives them.
 *
 * Owns one fact: what each request says. Authorize.Net reads a JSON request as the XML it was
 * designed as, so the order of the fields is part of the request: every array here lists its
 * fields in the schema's order, and AuthorizeNetApi puts the credentials before them. Nothing here
 * reads a setting or a secret.
 *
 * Every request that moves money carries its idempotency key in the user field References names,
 * and the two that create a transaction, an authorization and a refund, carry the store's
 * references in their order and Authorize.Net's duplicate window, so the same one sent twice inside
 * the window is refused rather than made twice. An authorization never takes a partial approval.
 * No card field is ever sent but the masked number a refund names its card by, exactly as
 * Authorize.Net returned it with the payment (AuthorizeNetCodes::lastFour()).
 *
 * @since 0.2.0
 */
final class RequestBodies {

	/**
	 * How long Authorize.Net refuses the same authorization or refund sent again, in seconds: eight hours, the most it takes.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const DUPLICATE_WINDOW_SECONDS = 28800;

	/**
	 * What a refund sends as the card's expiry date: Authorize.Net's mask, as it holds no expiry the store could send.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const MASKED_EXPIRY = 'XXXX';

	/**
	 * The billing contact's fields as Authorize.Net names them, in its schema's order, each with the most characters it takes.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, int>
	 */
	private const BILL_TO_LENGTHS = array(
		'firstName' => 50,
		'lastName'  => 50,
		'company'   => 50,
		'address'   => 60,
		'city'      => 40,
		'state'     => 40,
		'zip'       => 20,
		'country'   => 60,
	);

	/**
	 * Returns an authorization: Accept's opaque data for the amount, never a partial approval.
	 *
	 * @since 0.2.0
	 *
	 * @param PaymentRequest $request The authorization.
	 * @param PaymentTokens  $token   What its token asks for.
	 * @return array<string, mixed> The request's fields.
	 */
	public static function authorize( PaymentRequest $request, PaymentTokens $token ): array {
		$transaction = array(
			'transactionType' => 'authOnlyTransaction',
			'amount'          => Amounts::toDecimal( $request->amount ),
			'currencyCode'    => $request->amount->currency()->code(),
			'payment'         => array(
				'opaqueData' => array(
					'dataDescriptor' => AuthorizeNetCodes::ACCEPT_DESCRIPTOR,
					'dataValue'      => $token->dataValue,
				),
			),
			'order'           => References::paymentOrder( $request ),
		);

		$billTo = self::billTo( $request->billing, $token->zip );

		if ( array() !== $billTo ) {
			$transaction['billTo'] = $billTo;
		}

		$transaction['transactionSettings'] = self::settings( true );
		$transaction['userFields']          = References::userFields( $request->idempotencyKey() );

		return array( 'transactionRequest' => $transaction );
	}

	/**
	 * Returns a capture of an authorization, always naming the amount: Authorize.Net releases what is not captured.
	 *
	 * @since 0.2.0
	 *
	 * @param CaptureRequest $request The capture.
	 * @param string         $transId The authorization's transaction.
	 * @return array<string, mixed> The request's fields.
	 */
	public static function capture( CaptureRequest $request, string $transId ): array {
		return array(
			'transactionRequest' => array(
				'transactionType' => 'priorAuthCaptureTransaction',
				'amount'          => Amounts::toDecimal( $request->amount ),
				'refTransId'      => $transId,
				'userFields'      => References::userFields( $request->idempotencyKey() ),
			),
		);
	}

	/**
	 * Returns a void of a transaction not yet settled, under a key: the store's void's, a refund's made by a void, or a partial approval's.
	 *
	 * @since 0.2.0
	 *
	 * @param string $transId The transaction.
	 * @param string $key     The void's idempotency key.
	 * @return array<string, mixed> The request's fields.
	 */
	public static function void( string $transId, string $key ): array {
		return array(
			'transactionRequest' => array(
				'transactionType' => 'voidTransaction',
				'refTransId'      => $transId,
				'userFields'      => References::userFields( $key ),
			),
		);
	}

	/**
	 * Returns a refund of a settled transaction, naming its card by the masked number Authorize.Net holds for it.
	 *
	 * @since 0.2.0
	 *
	 * @param GatewayRefund $refund         The refund.
	 * @param string        $transId        The settled transaction.
	 * @param string        $lastFour       The masked number Authorize.Net holds for its card (AuthorizeNetCodes::lastFour()).
	 * @param string|null   $paymentInvoice The transaction's invoice number, whose order part the refund's takes.
	 * @return array<string, mixed> The request's fields.
	 */
	public static function refund( GatewayRefund $refund, string $transId, string $lastFour, ?string $paymentInvoice ): array {
		return array(
			'transactionRequest' => array(
				'transactionType'     => 'refundTransaction',
				'amount'              => Amounts::toDecimal( $refund->amount ),
				'payment'             => array(
					'creditCard' => array(
						'cardNumber'     => $lastFour,
						'expirationDate' => self::MASKED_EXPIRY,
					),
				),
				'refTransId'          => $transId,
				'order'               => References::refundOrder( $refund, $paymentInvoice ),
				'transactionSettings' => self::settings( false ),
				'userFields'          => References::userFields( $refund->idempotencyKey() ),
			),
		);
	}

	/**
	 * Returns a read of one transaction.
	 *
	 * @since 0.2.0
	 *
	 * @param string $transId The transaction.
	 * @return array<string, string> The request's fields.
	 */
	public static function details( string $transId ): array {
		return array( 'transId' => $transId );
	}

	/**
	 * Returns a read of one page of the unsettled transactions, the newest first.
	 *
	 * @since 0.2.0
	 *
	 * @param int $page  The page, from 1.
	 * @param int $limit How many a page holds.
	 * @return array<string, array<string, string>> The request's fields.
	 */
	public static function unsettled( int $page, int $limit ): array {
		return array(
			'sorting' => array(
				'orderBy'         => 'submitTimeUTC',
				'orderDescending' => 'true',
			),
			'paging'  => array(
				'limit'  => (string) $limit,
				'offset' => (string) $page,
			),
		);
	}

	/**
	 * Returns the transaction's settings: the duplicate window, and for an authorization no partial approval.
	 *
	 * @since 0.2.0
	 *
	 * @param bool $authorization Whether the transaction is an authorization.
	 * @return array{setting: list<array{settingName: string, settingValue: string}>} The settings.
	 */
	private static function settings( bool $authorization ): array {
		$settings = array(
			array(
				'settingName'  => 'duplicateWindow',
				'settingValue' => (string) self::DUPLICATE_WINDOW_SECONDS,
			),
		);

		if ( $authorization ) {
			$settings[] = array(
				'settingName'  => 'allowPartialAuth',
				'settingValue' => 'false',
			);
		}

		return array( 'setting' => $settings );
	}

	/**
	 * Returns the billing address an authorization sends: the order's billing contact, its postcode replaced by the token's in test mode, each value within Authorize.Net's length.
	 *
	 * The two address lines are one field at Authorize.Net. A value the contact does not give is not
	 * sent.
	 *
	 * @since 0.2.0
	 *
	 * @param BillingContact|null $billing The order's billing contact; null for none.
	 * @param string|null         $zip     The postcode the token gives in test mode; null for none.
	 * @return array<string, string> The address, in the schema's order; empty when there is nothing to send.
	 */
	private static function billTo( ?BillingContact $billing, ?string $zip ): array {
		$values = null === $billing ? array() : array(
			'firstName' => $billing->firstName,
			'lastName'  => $billing->lastName,
			'company'   => $billing->organization,
			'address'   => trim( $billing->line1 . ( '' === $billing->line2 ? '' : ', ' . $billing->line2 ) ),
			'city'      => $billing->city,
			'state'     => $billing->region,
			'zip'       => $billing->postcode,
			'country'   => $billing->country,
		);

		if ( null !== $zip ) {
			$values['zip'] = $zip;
		}

		$billTo = array();

		foreach ( self::BILL_TO_LENGTHS as $field => $length ) {
			$value = trim( $values[ $field ] ?? '' );

			if ( '' !== $value ) {
				$billTo[ $field ] = mb_substr( $value, 0, $length );
			}
		}

		return $billTo;
	}
}
