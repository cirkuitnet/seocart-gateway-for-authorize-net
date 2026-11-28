<?php
/**
 * Answers: the bodies Authorize.Net answers the gateway's requests with, for unit tests
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support;

use SEOCart\GatewayForAuthorizeNet\References;

/**
 * Builds answers of Authorize.Net's sandbox, field for field in the shapes it answered the probe with, with made-up values.
 *
 * The field names, their order, the codes and which fields an approval, a decline, an error, a
 * read and the list carry are those the sandbox answered tests/Integration/Live/probe.php with: a
 * transaction's echo of the user fields as a list, the reasons 310 and 311 with the id `0` for a void
 * and a capture asked again, an error's `errors` in place of `messages`, a read's masked card number
 * and expiry, a list that names no `transactions` when it is empty. The values are written here:
 * every id, amount, code and text is made up, and the card number is the published test card's mask.
 * Amounts are written as JSON numbers, as Authorize.Net writes them. FakeAuthorizeNet adds the
 * byte-order mark every answer begins with.
 *
 * @since 0.2.0
 */
final class Answers {

	/**
	 * A payment's transaction id.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const TRANS_ID = '120012345678';

	/**
	 * Another transaction's id, such as a refund's.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const OTHER_ID = '120087654321';

	/**
	 * The card's number, as Authorize.Net masks it.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const MASKED_CARD = 'XXXX1111';

	/**
	 * The fields whose values Authorize.Net writes as JSON numbers.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private const NUMBERS = array( 'authAmount', 'settleAmount', 'approvedAmount', 'requestedAmount', 'totalNumInResultSet', 'SupplementalDataQualificationIndicator' );

	/**
	 * Returns the answer to a createTransactionRequest that made a transaction: its response and reason codes, its id and its echo of the key.
	 *
	 * An approval (`1`) and a hold for review (`4`) carry `messages`; a decline (`2`) and an error
	 * (`3`) carry `errors`, the request's result being `Ok` for a decline and `Error` for an error.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $responseCode The response code.
	 * @param string               $reason       The reason code.
	 * @param string               $transId      The transaction's id; `0` for none.
	 * @param string|null          $key          The key the answer echoes; null for an answer that echoes none.
	 * @param array<string, mixed> $extra        Optional. More fields of the transaction's answer, such as `prePaidCard`. Default none.
	 * @return string The body.
	 */
	public static function transaction( string $responseCode, string $reason, string $transId, ?string $key, array $extra = array() ): string {
		$failed   = in_array( $responseCode, array( '2', '3' ), true );
		$response = array(
			'responseCode'   => $responseCode,
			'authCode'       => '1' === $responseCode && '0' !== $transId ? 'QX7Z2M' : '',
			'avsResultCode'  => 'Y',
			'cvvResultCode'  => 'P',
			'cavvResultCode' => '2',
			'transId'        => $transId,
			'refTransID'     => '',
			'transHash'      => '',
			'testRequest'    => '0',
			'accountNumber'  => self::MASKED_CARD,
			'accountType'    => 'Visa',
		);

		$response += $failed
			? array(
				'errors' => array(
					array(
						'errorCode' => $reason,
						'errorText' => 'This transaction has been declined.',
					),
				),
			)
			: array(
				'messages' => array(
					array(
						'code'        => $reason,
						'description' => 'This transaction has been approved.',
					),
				),
			);

		if ( null !== $key ) {
			$response['userFields'] = array(
				array(
					'name'  => References::KEY_FIELD,
					'value' => $key,
				),
			);
		}

		$response += $extra + array(
			'transHashSha2'                          => str_repeat( 'A1B2', 32 ),
			'SupplementalDataQualificationIndicator' => '0',
		);

		return self::encode(
			array(
				'transactionResponse' => $response,
				'messages'            => '3' === $responseCode ? self::messages( 'Error', 'E00027', 'The transaction was unsuccessful.' ) : self::messages( 'Ok', 'I00001', 'Successful.' ),
			)
		);
	}

	/**
	 * Returns the answer to a request Authorize.Net refused before it made a transaction, such as a spent token's.
	 *
	 * @since 0.2.0
	 *
	 * @param string $messageCode The message code, such as `E00114`.
	 * @return string The body.
	 */
	public static function refused( string $messageCode ): string {
		return self::encode(
			array(
				'transactionResponse' => array( 'SupplementalDataQualificationIndicator' => '0' ),
				'messages'            => self::messages( 'Error', $messageCode, 'The request was refused.' ),
			)
		);
	}

	/**
	 * Returns the answer to a getTransactionDetailsRequest: the transaction, its fields in the order the sandbox wrote them.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $status     The transaction's status.
	 * @param string               $intentUuid The intent the transaction's description names.
	 * @param array<string, mixed> $fields     Optional. Fields replacing the defaults, such as `settleAmount`. Default none.
	 * @return string The body.
	 */
	public static function details( string $status, string $intentUuid, array $fields = array() ): string {
		return self::encode(
			array(
				'transaction' => array_replace( self::transactionRead( $status, 'Order 1001 ' . $intentUuid, '1001' . References::suffix( References::AUTHORIZATION, $intentUuid ) ), $fields ),
				'messages'    => self::messages( 'Ok', 'I00001', 'Successful.' ),
			)
		);
	}

	/**
	 * Returns a transaction as a read answers it, before it is encoded.
	 *
	 * @since 0.2.0
	 *
	 * @param string $status      The status.
	 * @param string $description The order's description.
	 * @param string $invoice     The order's invoice number.
	 * @return array<string, mixed> The transaction.
	 */
	public static function transactionRead( string $status, string $description, string $invoice ): array {
		return array(
			'transId'            => self::TRANS_ID,
			'submitTimeUTC'      => '2026-11-15T11:59:00.123Z',
			'submitTimeLocal'    => '2026-11-15T03:59:00.123',
			'transactionType'    => 'authOnlyTransaction',
			'transactionStatus'  => $status,
			'responseCode'       => '1',
			'responseReasonCode' => '1',
			'authCode'           => 'QX7Z2M',
			'AVSResponse'        => 'Y',
			'cardCodeResponse'   => 'P',
			'order'              => array(
				'invoiceNumber' => $invoice,
				'description'   => $description,
			),
			'authAmount'         => '20.00',
			'settleAmount'       => '20.00',
			'taxExempt'          => false,
			'payment'            => array(
				'creditCard' => array(
					'cardNumber'     => self::MASKED_CARD,
					'expirationDate' => 'XXXX',
					'cardType'       => 'Visa',
				),
			),
			'recurringBilling'   => false,
			'product'            => 'Card Not Present',
			'marketType'         => 'eCommerce',
		);
	}

	/**
	 * Returns a refund's transaction as a read answers it, before it is encoded.
	 *
	 * @since 0.2.0
	 *
	 * @param string $status     The refund's status.
	 * @param string $refundUuid The refund's uuid.
	 * @param string $intentUuid The intent's uuid.
	 * @param string $paymentId  The payment it refers to.
	 * @return array<string, mixed> The transaction.
	 */
	public static function refundRead( string $status, string $refundUuid, string $intentUuid, string $paymentId ): array {
		return array(
			'transId'         => self::OTHER_ID,
			'refTransId'      => $paymentId,
			'transactionType' => 'refundTransaction',
		) + self::transactionRead( $status, 'Refund ' . $refundUuid . ' of ' . $intentUuid, '1001' . References::suffix( References::REFUND, $refundUuid ) );
	}

	/**
	 * Returns the answer to a getTransactionDetailsRequest of a transaction already built.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $transaction The transaction.
	 * @return string The body.
	 */
	public static function read( array $transaction ): string {
		return self::encode(
			array(
				'transaction' => $transaction,
				'messages'    => self::messages( 'Ok', 'I00001', 'Successful.' ),
			)
		);
	}

	/**
	 * Returns the answer to a read Authorize.Net refused, such as of an id it does not know.
	 *
	 * @since 0.2.0
	 *
	 * @return string The body.
	 */
	public static function readRefused(): string {
		return self::encode( array( 'messages' => self::messages( 'Error', 'E00040', 'The record cannot be found.' ) ) );
	}

	/**
	 * Returns a page of the unsettled list: each entry's id and invoice number, with the fields the sandbox lists.
	 *
	 * @since 0.2.0
	 *
	 * @param array<int|string, string> $entries The entries, invoice number by transaction id.
	 * @param int|null                  $total   Optional. The total Authorize.Net counts; null for the entries' count. Default null.
	 * @return string The body.
	 */
	public static function unsettled( array $entries, ?int $total = null ): string {
		if ( array() === $entries ) {
			return self::encode(
				array(
					'totalNumInResultSet' => (string) ( $total ?? 0 ),
					'messages'            => self::messages( 'Ok', 'I00004', 'No records found.' ),
				)
			);
		}

		$listed = array();

		foreach ( $entries as $transId => $invoice ) {
			$listed[] = array(
				'transId'           => (string) $transId,
				'submitTimeUTC'     => '2026-11-15T11:59:00Z',
				'submitTimeLocal'   => '2026-11-15T03:59:00',
				'transactionStatus' => 'authorizedPendingCapture',
				'invoiceNumber'     => $invoice,
				'firstName'         => 'Unit',
				'lastName'          => 'Shopper',
				'accountType'       => 'Visa',
				'accountNumber'     => self::MASKED_CARD,
				'settleAmount'      => '20.00',
				'marketType'        => 'eCommerce',
				'product'           => 'Card Not Present',
			);
		}

		return self::encode(
			array(
				'transactions'        => $listed,
				'totalNumInResultSet' => (string) ( $total ?? count( $listed ) ),
				'messages'            => self::messages( 'Ok', 'I00001', 'Successful.' ),
			)
		);
	}

	/**
	 * Returns a request's messages.
	 *
	 * @since 0.2.0
	 *
	 * @param string $result The result code.
	 * @param string $code   The message code.
	 * @param string $text   The message's text.
	 * @return array<string, mixed> The messages.
	 */
	private static function messages( string $result, string $code, string $text ): array {
		return array(
			'resultCode' => $result,
			'message'    => array(
				array(
					'code' => $code,
					'text' => $text,
				),
			),
		);
	}

	/**
	 * Encodes a body, writing the amounts and counts as the JSON numbers Authorize.Net writes.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $body The body.
	 * @return string The JSON.
	 */
	private static function encode( array $body ): string {
		$json = (string) json_encode( $body, JSON_UNESCAPED_SLASHES );

		return (string) preg_replace( '/"(' . implode( '|', self::NUMBERS ) . ')":"(-?\d+(?:\.\d+)?)"/', '"$1":$2', $json );
	}
}
