<?php
/**
 * References: where the store's references travel in an Authorize.Net transaction, and how one is told for the store's
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Contracts\Payment\GatewayRefund;
use SEOCart\Contracts\Payment\PaymentRequest;

/**
 * Builds the three fields that carry the store's references, and reads them back.
 *
 * Owns one fact: how a transaction at Authorize.Net is tied to the store's payment. Authorize.Net
 * has no request key and no field of 32 characters that it both stores and returns beside its own
 * 20-character ones, so three fields share the work:
 *
 * - the user field `seocart_key` carries the request's idempotency key on every request that moves
 *   money, and Authorize.Net echoes it in its answer, so an answer whose echo differs is not this
 *   request's (ownAnswer());
 * - the order's description carries the intent's uuid (`Order <number> <uuid>`), or the refund's
 *   and the intent's (`Refund <uuid> of <uuid>`), and Authorize.Net stores it, so a transaction
 *   read back is the store's only when its description is (ownTransaction(), ownRefund());
 * - the order's invoice number carries the order's number, at most its last 10 characters, then
 *   `-`, a letter (`a` for an authorization, `r` for a refund) and the last 8 hexadecimal digits of
 *   the key's uuid, its random end (a version 7 uuid begins with the time it was made, which every
 *   key of the same minute shares): unique per key, so Authorize.Net's duplicate window refuses the same
 *   authorization or refund sent twice and lets a new attempt of the same order through, and listed
 *   with every unsettled transaction, so a transaction whose id was lost can be found (suffix()).
 *
 * No `refId` is sent: its 20 characters hold no uuid, and nothing reads its echo that the user field
 * does not give.
 *
 * @since 0.2.0
 */
final class References {

	/**
	 * The name of the user field that carries a request's idempotency key.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const KEY_FIELD = 'seocart_key';

	/**
	 * The letter of an authorization's invoice number.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const AUTHORIZATION = 'a';

	/**
	 * The letter of a refund's invoice number.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const REFUND = 'r';

	/**
	 * The most characters of the order's number an invoice number keeps: its last ones, so the 20 Authorize.Net takes hold the suffix too.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const ORDER_PART_LENGTH = 10;

	/**
	 * The most characters of the order's number a description keeps, so the 255 Authorize.Net takes always hold the uuid.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const DESCRIBED_NUMBER_LENGTH = 64;

	/**
	 * The shape of a uuid the store wrote.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

	/**
	 * Returns the user fields of a request that moves money: the one field that carries its key.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key The request's idempotency key.
	 * @return array{userField: list<array{name: string, value: string}>} The user fields.
	 */
	public static function userFields( string $key ): array {
		return array(
			'userField' => array(
				array(
					'name'  => self::KEY_FIELD,
					'value' => $key,
				),
			),
		);
	}

	/**
	 * Returns the order of an authorization: its invoice number, then its description, in the schema's order.
	 *
	 * @since 0.2.0
	 *
	 * @param PaymentRequest $request The authorization.
	 * @return array{invoiceNumber: string, description: string} The order.
	 */
	public static function paymentOrder( PaymentRequest $request ): array {
		return array(
			'invoiceNumber' => self::orderPart( $request->orderNumber ) . self::suffix( self::AUTHORIZATION, $request->intentUuid ),
			'description'   => 'Order ' . mb_substr( $request->orderNumber, 0, self::DESCRIBED_NUMBER_LENGTH ) . ' ' . $request->intentUuid,
		);
	}

	/**
	 * Returns the order of a refund: its invoice number, the payment's order part with the refund's own suffix, then its description.
	 *
	 * A refund carries no order number, so its invoice number takes the order part from the
	 * payment's own invoice number, as Authorize.Net holds it.
	 *
	 * @since 0.2.0
	 *
	 * @param GatewayRefund $refund         The refund.
	 * @param string|null   $paymentInvoice The payment's invoice number, as Authorize.Net holds it.
	 * @return array{invoiceNumber: string, description: string} The order.
	 */
	public static function refundOrder( GatewayRefund $refund, ?string $paymentInvoice ): array {
		return array(
			'invoiceNumber' => self::orderPartOf( $paymentInvoice ) . self::suffix( self::REFUND, $refund->refundUuid ),
			'description'   => self::refundDescription( $refund ),
		);
	}

	/**
	 * Returns what ends the invoice number of a key: `-`, the letter, and the last 8 hexadecimal digits of the key's uuid, its random end.
	 *
	 * @since 0.2.0
	 *
	 * @param string $letter The kind: AUTHORIZATION or REFUND.
	 * @param string $uuid   The uuid of the request's key: the intent's, or the refund's.
	 * @return string The suffix, such as `-a1b2c3d4e`.
	 */
	public static function suffix( string $letter, string $uuid ): string {
		return '-' . $letter . substr( strtolower( $uuid ), -8 );
	}

	/**
	 * Tells whether an answer to a request that moves money is that request's: it echoes the request's key in its user field.
	 *
	 * @since 0.2.0
	 *
	 * @param ApiAnswer $answer The answer.
	 * @param string    $key    The request's idempotency key.
	 * @return bool True when the echo is the key.
	 */
	public static function ownAnswer( ApiAnswer $answer, string $key ): bool {
		return $answer->userField( self::KEY_FIELD ) === $key;
	}

	/**
	 * Tells whether a transaction Authorize.Net holds is the store's authorization of an intent: its description is the one an authorization writes for that intent.
	 *
	 * An id is not proof: a transaction read by an id the ledger holds, or found by its invoice
	 * number, is the store's only when the description Authorize.Net stored with it names the intent.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed> $transaction The transaction, as a details read answered it.
	 * @param string       $intentUuid  The intent.
	 * @return bool True when it is.
	 */
	public static function ownTransaction( array $transaction, string $intentUuid ): bool {
		$description = (string) Fields::text( $transaction, 'order', 'description' );

		return 1 === preg_match( self::UUID, $intentUuid )
			&& str_starts_with( $description, 'Order ' )
			&& str_ends_with( $description, ' ' . $intentUuid );
	}

	/**
	 * Tells whether a transaction Authorize.Net holds is the store's refund of a payment: its description is the refund's, and it refers to the payment.
	 *
	 * @since 0.2.0
	 *
	 * @param array<mixed>  $transaction The transaction, as a details read answered it.
	 * @param GatewayRefund $refund      The refund.
	 * @param string        $paymentId   The payment's transaction id.
	 * @return bool True when it is.
	 */
	public static function ownRefund( array $transaction, GatewayRefund $refund, string $paymentId ): bool {
		return Fields::text( $transaction, 'order', 'description' ) === self::refundDescription( $refund )
			&& Fields::text( $transaction, 'refTransId' ) === $paymentId;
	}

	/**
	 * Returns a refund's description: its uuid and its intent's.
	 *
	 * @since 0.2.0
	 *
	 * @param GatewayRefund $refund The refund.
	 * @return string The description.
	 */
	private static function refundDescription( GatewayRefund $refund ): string {
		return 'Refund ' . $refund->refundUuid . ' of ' . $refund->intentUuid;
	}

	/**
	 * Returns the part of an order's number an invoice number keeps: its last ORDER_PART_LENGTH characters.
	 *
	 * @since 0.2.0
	 *
	 * @param string $orderNumber The order's number.
	 * @return string The part.
	 */
	private static function orderPart( string $orderNumber ): string {
		return mb_substr( $orderNumber, -self::ORDER_PART_LENGTH );
	}

	/**
	 * Returns the order part of an authorization's invoice number, as Authorize.Net holds it: what precedes its suffix.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $invoice The authorization's invoice number.
	 * @return string The order part; empty when the invoice number is not one an authorization writes.
	 */
	private static function orderPartOf( ?string $invoice ): string {
		return null !== $invoice && 1 === preg_match( '/^(.{0,' . self::ORDER_PART_LENGTH . '})-' . self::AUTHORIZATION . '[0-9a-f]{8}\z/u', $invoice, $parts ) ? $parts[1] : '';
	}
}
