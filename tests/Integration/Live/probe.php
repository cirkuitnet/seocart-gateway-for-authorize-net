<?php
/**
 * Asks Authorize.Net's sandbox, once, what the gateway is built on, through the gateway's own classes
 *
 * Usage: php probe.php <settings file> [<run list>]
 *
 * Has Accept.js make tokens of the published test card (on an http page first, then an https one),
 * then, through the gateway's client and request builders: authorizes a payment and lists the
 * unsettled transactions at once; authorizes again with the token already spent; reads the payment,
 * captures part of it, captures it again, and reads it; authorizes a second payment, voids it,
 * voids it again, reads it, and captures it after the void; authorizes one the sandbox declines by
 * its postcode, and one in euros; lists the unsettled transactions again; and voids what it made
 * that still holds money. It prints, for each answer, its HTTP status, whether it began with a
 * byte-order mark, its codes, its field names, the lengths of its ids and whether each id and echo is
 * the one sent: never a value of the settings file, a token, an id, an amount or a name. With a run
 * list, each transaction made is written to it, its id and the key's uuid, for cleanup.php.
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

use SEOCart\Contracts\Payment\BillingContact;
use SEOCart\Contracts\Payment\CaptureRequest;
use SEOCart\Contracts\Payment\Mode;
use SEOCart\Contracts\Payment\PaymentRequest;
use SEOCart\GatewayForAuthorizeNet\Amounts;
use SEOCart\GatewayForAuthorizeNet\ApiAnswer;
use SEOCart\GatewayForAuthorizeNet\AuthorizeNetCodes;
use SEOCart\GatewayForAuthorizeNet\Fields;
use SEOCart\GatewayForAuthorizeNet\Gateway;
use SEOCart\GatewayForAuthorizeNet\PaymentTokens;
use SEOCart\GatewayForAuthorizeNet\References;
use SEOCart\GatewayForAuthorizeNet\RequestBodies;
use SEOCart\GatewayForAuthorizeNet\Tests\Integration\Live\AuthorizeNetTestApi;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\AcceptTokens;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\SandboxContext;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- a command-line script's report: field names, codes, statuses, lengths and the script's own words.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- the variables and functions of a command-line script, which no plugin code loads.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

// The unit tests' bootstrap: SEOCart's development autoloader and this plugin's src/ and tests/.
require dirname( __DIR__, 2 ) . '/bootstrap.php';

SandboxContext::withoutWordPress();

$settings = SandboxContext::settingsOf( (string) ( $argv[1] ?? '' ) );
$runList  = (string) ( $argv[2] ?? '' );
$api      = new AuthorizeNetTestApi( new SandboxContext( $settings ) );
$usd      = Currency::of( 'USD' );
$made     = array();
$contact  = new BillingContact( 'US', 'Probe', 'Tester', '', '1 Main St', '', 'Bellevue', 'WA', '98004' );

/**
 * Prints one line of the report.
 *
 * @param string $what   What was asked.
 * @param string $answer What came back, in the script's words.
 */
function probe_say( string $what, string $answer ): void {
	echo str_pad( $what, 34 ) . ' ' . $answer . "\n";
}

/**
 * Returns a fresh uuid, version 4.
 *
 * @return string The uuid.
 */
function probe_uuid(): string {
	$bytes    = random_bytes( 16 );
	$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
	$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );

	return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
}

/**
 * Describes an answer to a createTransactionRequest without a value: its status, mark, codes, id's length, echo and field names.
 *
 * @param AuthorizeNetTestApi $api    The client, whose last raw answer is read for its mark.
 * @param ApiAnswer           $answer The answer.
 * @param string              $key    The key the request sent.
 * @param string|null         $sameAs The id the answer's should be, when it should be one sent.
 * @return string The description.
 */
function probe_transaction( AuthorizeNetTestApi $api, ApiAnswer $answer, string $key, ?string $sameAs = null ): string {
	$response = $answer->transactionResponse();
	$raw      = (string) end( $api->context()->answers );
	$echoes   = Fields::has( $response, 'userFields', 'userField' ) ? 'wrapped' : ( Fields::has( $response, 'userFields' ) ? 'listed' : 'none' );

	return sprintf(
		'HTTP %1$d, mark %2$s, result %3$s %4$s, response %5$s, reason %6$s, transId %7$s%8$s, refTransID %9$s, echo %10$s %11$s, top keys [%12$s], response keys [%13$s]',
		$answer->status,
		str_starts_with( $raw, ApiAnswer::BYTE_ORDER_MARK ) ? 'yes' : 'no',
		$answer->resultCode() ?? '-',
		$answer->messageCode() ?? '-',
		$answer->responseCode() ?? '-',
		$answer->reasonCode() ?? '-',
		null === $answer->rawTransId() ? 'absent' : ( '0' === $answer->rawTransId() ? '0' : strlen( (string) $answer->rawTransId() ) . ' digits' . ( null === $answer->transId() ? ' (not an id)' : '' ) ),
		null === $sameAs ? '' : ( $answer->rawTransId() === $sameAs ? ' (the one sent)' : ' (another)' ),
		null === Fields::text( $response, 'refTransID' ) ? 'empty' : ( Fields::text( $response, 'refTransID' ) === $sameAs ? 'the one sent' : 'another' ),
		$echoes,
		References::ownAnswer( $answer, $key ) ? 'is the key' : 'is not the key',
		implode( ' ', array_keys( $answer->body ) ),
		implode( ' ', array_keys( $response ) )
	);
}

/**
 * Describes a transaction a details read answered, without a value.
 *
 * @param ApiAnswer   $answer      The answer.
 * @param string|null $amount      The amount sent, as text, to compare the amounts with.
 * @param string|null $description The description sent.
 * @param string|null $invoice     The invoice number sent.
 * @return string The description.
 */
function probe_details( ApiAnswer $answer, ?string $amount, ?string $description, ?string $invoice ): string {
	$transaction = $answer->transaction();
	$card        = Fields::text( $transaction, 'payment', 'creditCard', 'cardNumber' );

	return sprintf(
		'result %1$s %2$s, status %3$s, type %4$s, authAmount %5$s, settleAmount %6$s, description %7$s, invoice %8$s, card %9$s, expiry %10$s, refTransId %11$s, userFields %12$s, keys [%13$s]',
		$answer->resultCode() ?? '-',
		$answer->messageCode() ?? '-',
		AuthorizeNetCodes::status( Fields::text( $transaction, 'transactionStatus' ) ) ?? 'unknown',
		in_array( Fields::text( $transaction, 'transactionType' ), AuthorizeNetCodes::TRANSACTION_TYPES, true ) ? (string) Fields::text( $transaction, 'transactionType' ) : 'unknown',
		probe_amount( Fields::text( $transaction, 'authAmount' ), $amount ),
		probe_amount( Fields::text( $transaction, 'settleAmount' ), $amount ),
		null === Fields::text( $transaction, 'order', 'description' ) ? 'absent' : ( Fields::text( $transaction, 'order', 'description' ) === $description ? 'as sent' : 'other' ),
		null === Fields::text( $transaction, 'order', 'invoiceNumber' ) ? 'absent' : ( Fields::text( $transaction, 'order', 'invoiceNumber' ) === $invoice ? 'as sent' : 'other' ),
		null === $card ? 'absent' : ( null === AuthorizeNetCodes::lastFour( $card ) ? 'not masked as XXXX and 4 digits (' . strlen( $card ) . ' characters)' : 'masked, ' . strlen( $card ) . ' characters' ),
		null === Fields::text( $transaction, 'payment', 'creditCard', 'expirationDate' ) ? 'absent' : ( 'XXXX' === Fields::text( $transaction, 'payment', 'creditCard', 'expirationDate' ) ? 'XXXX' : 'other' ),
		null === Fields::text( $transaction, 'refTransId' ) ? 'absent' : 'present',
		Fields::has( $transaction, 'userFields' ) ? 'present' : 'absent',
		implode( ' ', array_keys( $transaction ) )
	);
}

/**
 * Compares an amount answered with the one sent, without printing either.
 *
 * @param string|null $answered The amount's text.
 * @param string|null $sent     The amount sent.
 * @return string The comparison.
 */
function probe_amount( ?string $answered, ?string $sent ): string {
	if ( null === $answered ) {
		return 'absent';
	}

	try {
		if ( null !== $sent && Amounts::toMinor( $sent, 2 ) === Amounts::toMinor( $answered, 2 ) ) {
			return 'equals ' . $sent;
		}
	} catch ( \UnexpectedValueException ) {
		return 'not a decimal of dollars (' . strlen( $answered ) . ' characters)';
	}

	return 1 === preg_match( '/^0(?:\.0+)?\z/', $answered ) ? 'zero' : 'another (' . strlen( $answered ) . ' characters)';
}

/**
 * Describes where transactions stand on the unsettled list, without a value.
 *
 * @param AuthorizeNetTestApi   $api     The client.
 * @param array<string, string> $made    The transactions made, by their name in the report.
 * @param array<string, string> $invoice The invoice number each was sent with, by name.
 * @return void
 */
function probe_listing( AuthorizeNetTestApi $api, array $made, array $invoice ): void {
	$answer = $api->unsettled( 1 );
	$listed = array();

	foreach ( Fields::objects( $answer->body, 'transactions' ) as $entry ) {
		$listed[ (string) Fields::text( $entry, 'transId' ) ] = $entry;
	}

	probe_say( 'unsettled list, page 1', sprintf( 'result %1$s %2$s, total %3$s, on the page %4$d, top keys [%5$s]', $answer->resultCode() ?? '-', $answer->messageCode() ?? '-', Fields::text( $answer->body, 'totalNumInResultSet' ) ?? 'absent', count( $listed ), implode( ' ', array_keys( $answer->body ) ) ) );

	foreach ( $made as $name => $id ) {
		$entry = $listed[ $id ] ?? null;

		probe_say(
			'  ' . $name,
			null === $entry ? 'not listed' : sprintf(
				'listed, status %1$s, invoice %2$s, keys [%3$s]',
				AuthorizeNetCodes::status( Fields::text( $entry, 'transactionStatus' ) ) ?? 'unknown',
				null === Fields::text( $entry, 'invoiceNumber' ) ? 'absent' : ( Fields::text( $entry, 'invoiceNumber' ) === ( $invoice[ $name ] ?? null ) ? 'as sent' : 'other' ),
				implode( ' ', array_keys( $entry ) )
			)
		);
	}
}

/**
 * Authorizes an amount with a token, through the gateway's request builder.
 *
 * @param AuthorizeNetTestApi $api     The client.
 * @param string              $uuid    The intent's uuid.
 * @param Money               $amount  The amount.
 * @param string              $token   The payment token.
 * @param BillingContact      $contact The billing contact.
 * @return array{ApiAnswer, PaymentRequest} The answer, and the request.
 *
 * @throws \RuntimeException When the token does not read as one the gateway accepts.
 */
function probe_authorize( AuthorizeNetTestApi $api, string $uuid, Money $amount, string $token, BillingContact $contact ): array {
	$request = new PaymentRequest( $uuid, $amount, $token, Mode::Test, probe_uuid(), 'probe' . substr( $uuid, 0, 4 ), null, $contact );
	$read    = PaymentTokens::read( $token, Mode::Test );

	if ( null === $read ) {
		throw new \RuntimeException( 'The token does not read as one the gateway accepts.' );
	}

	return array( $api->send( 'createTransactionRequest', RequestBodies::authorize( $request, $read ) ), $request );
}

/**
 * Has Accept.js make a token, and reports how.
 *
 * @param array<string, string> $settings The settings.
 * @param string                $origin   Where the page is served.
 * @param string                $name     The token's name in the report.
 * @return string|null The value; null when none was made.
 */
function probe_token( array $settings, string $origin, string $name ): ?string {
	$started = microtime( true );

	try {
		$value = AcceptTokens::mint( (string) ( $settings[ Gateway::API_LOGIN_ID ] ?? '' ), (string) ( $settings[ Gateway::CLIENT_KEY ] ?? '' ), $origin );
		probe_say( "token {$name} ({$origin})", sprintf( 'made: %1$d characters, base64, in %2$.1f s', strlen( $value ), microtime( true ) - $started ) );

		return $value;
	} catch ( \RuntimeException $refused ) {
		probe_say( "token {$name} ({$origin})", $refused->getMessage() );

		return null;
	}
}

/**
 * Notes a transaction the run made, in the run list.
 *
 * @param string $runList The run list's path; empty for none.
 * @param string $id      The transaction.
 * @param string $uuid    The key's uuid.
 */
function probe_note( string $runList, string $id, string $uuid ): void {
	if ( '' !== $runList ) {
		file_put_contents( $runList, $id . ' ' . $uuid . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the run list, a command's own file.
	}
}

// A stop part way, an exception of any kind, is reported by its class and the gateway's own words alone (a trace could
// quote a request's body), and what the run made is voided before the script ends.
set_exception_handler(
	static function ( \Throwable $failed ) use ( $api, &$made ): void {
		probe_say( 'stop', get_class( $failed ) . ': ' . $failed->getMessage() );

		/**
		 * The transactions the run made, by their name in the report.
		 *
		 * @var array<string, string> $made
		 */
		foreach ( $made as $name => $id ) {
			try {
				probe_say( "void {$name} (clean-up)", probe_transaction( $api, $api->void( $id, probe_uuid() . ':cleanup' ), '', $id ) );
			} catch ( \Throwable $unvoided ) {
				probe_say( "void {$name} (clean-up)", 'not voided: ' . get_class( $unvoided ) );
			}
		}

		exit( 1 );
	}
);

// f: Accept.js on an http page of 127.0.0.1, then on an https one.
$origin = 'http';
$first  = probe_token( $settings, 'http', 'N1' );

if ( null === $first ) {
	$origin = 'https';
	$first  = probe_token( $settings, 'https', 'N1' );
}

if ( null === $first ) {
	probe_say( 'stop', 'no token was made, so nothing was sent' );
	exit( 1 );
}

// a, b, c: the first authorization, and the list at once (e).
$uuidA                      = probe_uuid();
list( $answerA, $requestA ) = probe_authorize( $api, $uuidA, Money::of( 2000, $usd ), 'accept:' . $first, $contact );
$idA                        = $answerA->transId();
$orderA                     = References::paymentOrder( $requestA );
probe_say( 'authorize A 20.00', probe_transaction( $api, $answerA, $uuidA ) );

if ( null === $idA ) {
	probe_say( 'stop', 'A was not approved with an id, so nothing more was sent' );
	exit( 1 );
}

$made['A'] = $idA;
probe_note( $runList, $idA, $uuidA );
probe_listing( $api, array( 'A' => $idA ), array( 'A' => $orderA['invoiceNumber'] ) );

// f: the token already spent, for another intent.
$uuidA2           = probe_uuid();
list( $answerA2 ) = probe_authorize( $api, $uuidA2, Money::of( 2000, $usd ), 'accept:' . $first, $contact );
probe_say( 'authorize A2, the token again', probe_transaction( $api, $answerA2, $uuidA2 ) );

if ( null !== $answerA2->transId() && '1' === $answerA2->responseCode() ) {
	$made['A2'] = (string) $answerA2->transId();
	probe_note( $runList, $made['A2'], $uuidA2 );
	probe_say( 'void A2', probe_transaction( $api, $api->void( $made['A2'], $uuidA2 . ':void' ), $uuidA2 . ':void', $made['A2'] ) );
}

// d: the payment as Authorize.Net holds it.
probe_say( 'read A', probe_details( $api->details( $idA ), '20.00', $orderA['description'], $orderA['invoiceNumber'] ) );

// a, b, h: a capture of part, the same capture again, and the payment after.
$capture = new CaptureRequest( $uuidA, $idA, Money::of( 1999, $usd ), Mode::Test );
probe_say( 'capture A 19.99', probe_transaction( $api, $api->send( 'createTransactionRequest', RequestBodies::capture( $capture, $idA ) ), $capture->idempotencyKey(), $idA ) );
probe_say( 'capture A 19.99 again', probe_transaction( $api, $api->send( 'createTransactionRequest', RequestBodies::capture( $capture, $idA ) ), $capture->idempotencyKey(), $idA ) );
probe_say( 'read A', probe_details( $api->details( $idA ), '19.99', $orderA['description'], $orderA['invoiceNumber'] ) );

// a, b, h: a second payment, voided, voided again, read, and captured after the void.
$second = probe_token( $settings, $origin, 'N2' );

if ( null !== $second ) {
	$uuidB                      = probe_uuid();
	list( $answerB, $requestB ) = probe_authorize( $api, $uuidB, Money::of( 2000, $usd ), 'accept:' . $second, $contact );
	$orderB                     = References::paymentOrder( $requestB );
	probe_say( 'authorize B 20.00', probe_transaction( $api, $answerB, $uuidB ) );

	if ( null !== $answerB->transId() ) {
		$idB       = (string) $answerB->transId();
		$made['B'] = $idB;
		probe_note( $runList, $idB, $uuidB );
		probe_say( 'void B', probe_transaction( $api, $api->void( $idB, $uuidB . ':void' ), $uuidB . ':void', $idB ) );
		probe_say( 'void B again', probe_transaction( $api, $api->void( $idB, $uuidB . ':void' ), $uuidB . ':void', $idB ) );
		probe_say( 'read B', probe_details( $api->details( $idB ), '20.00', $orderB['description'], $orderB['invoiceNumber'] ) );

		$captureB = new CaptureRequest( $uuidB, $idB, Money::of( 2000, $usd ), Mode::Test );
		probe_say( 'capture B after its void', probe_transaction( $api, $api->send( 'createTransactionRequest', RequestBodies::capture( $captureB, $idB ) ), $captureB->idempotencyKey(), $idB ) );
	}
}

// j, e: the sandbox's decline by the billing postcode 46282.
$third = probe_token( $settings, $origin, 'N3' );

if ( null !== $third ) {
	$uuidC                      = probe_uuid();
	list( $answerC, $requestC ) = probe_authorize( $api, $uuidC, Money::of( 2000, $usd ), 'accept:' . $third . ';zip=46282', $contact );
	probe_say( 'authorize C, postcode 46282', probe_transaction( $api, $answerC, $uuidC ) );

	if ( null !== $answerC->transId() ) {
		$made['C'] = (string) $answerC->transId();
		probe_note( $runList, $made['C'], $uuidC );
		probe_say( 'read C', probe_details( $api->details( $made['C'] ), '20.00', References::paymentOrder( $requestC )['description'], References::paymentOrder( $requestC )['invoiceNumber'] ) );
	}
}

// i: a currency the account does not process.
$fourth = probe_token( $settings, $origin, 'N4' );

if ( null !== $fourth ) {
	$uuidD           = probe_uuid();
	list( $answerD ) = probe_authorize( $api, $uuidD, Money::of( 2000, Currency::of( 'EUR' ) ), 'accept:' . $fourth, $contact );
	probe_say( 'authorize D 20.00 EUR', probe_transaction( $api, $answerD, $uuidD ) );

	if ( null !== $answerD->transId() ) {
		$made['D'] = (string) $answerD->transId();
		probe_note( $runList, $made['D'], $uuidD );

		if ( '1' === $answerD->responseCode() ) {
			probe_say( 'void D', probe_transaction( $api, $api->void( $made['D'], $uuidD . ':void' ), $uuidD . ':void', $made['D'] ) );
		}
	}
}

// e: the list once more.
probe_listing( $api, $made, array( 'A' => $orderA['invoiceNumber'] ) + ( isset( $orderB ) ? array( 'B' => $orderB['invoiceNumber'] ) : array() ) );

// The clean-up of what still holds money: A, captured and unsettled.
probe_say( 'void A, captured (clean-up)', probe_transaction( $api, $api->void( $idA, $uuidA . ':cleanup' ), $uuidA . ':cleanup', $idA ) );
probe_say( 'read A', probe_details( $api->details( $idA ), '19.99', $orderA['description'], $orderA['invoiceNumber'] ) );
probe_say( 'made', sprintf( '%d transactions (%s)', count( $made ), implode( ' ', array_keys( $made ) ) ) );
