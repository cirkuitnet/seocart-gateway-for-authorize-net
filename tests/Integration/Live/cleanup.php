<?php
/**
 * Voids what a run against Authorize.Net's sandbox left unsettled, and checks nothing of it still is
 *
 * Usage: php cleanup.php <settings file> <run list>
 *
 * Reads each transaction on the run list (a transaction's id and the store uuid it was made for,
 * one a line) as Authorize.Net holds it, voids each the run made that is still unsettled, captured
 * ones and refunds included (RunTransactions), then reads them all again: the clean-up fails when
 * one is still unsettled, or when Authorize.Net could not be asked. Nothing the run did not make is
 * touched, nothing is deleted, and no webhook, key or setting of the account is created or changed.
 * Prints counts and transaction ids only.
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

use SEOCart\Contracts\Payment\GatewayUnavailable;
use SEOCart\GatewayForAuthorizeNet\Tests\Integration\Live\AuthorizeNetTestApi;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\RunTransactions;
use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\SandboxContext;
use SEOCart\Tests\Conformance\Payment\Live\LiveRun;

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- a command-line script's report: counts and transaction ids.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- the variables and functions of a command-line script, which no plugin code loads.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

// The unit tests' bootstrap: SEOCart's development autoloader and this plugin's src/ and tests/.
require dirname( __DIR__, 2 ) . '/bootstrap.php';

SandboxContext::withoutWordPress();

$runList = LiveRun::runList( is_readable( $argv[2] ?? '' ) ? (string) file_get_contents( $argv[2] ) : '' );

if ( ! is_readable( $argv[1] ?? '' ) ) {
	printf( "cleanup: no settings file, so the run made no request to Authorize.Net; %d transactions on the run list.\n", count( $runList ) );
	exit( array() === $runList ? 0 : 1 );
}

$api      = AuthorizeNetTestApi::fromSettingsFile( $argv[1] );
$failures = array();

/**
 * Reads the run's transactions as Authorize.Net holds them now.
 *
 * @param AuthorizeNetTestApi   $api      The client.
 * @param array<string, string> $runList  The run's transactions.
 * @param string[]              $failures Each read Authorize.Net did not answer, to which this adds.
 * @return array<string, array<mixed>> The transactions, by id.
 * @phpstan-param list<string> $failures
 */
function cleanup_read_back( AuthorizeNetTestApi $api, array $runList, array &$failures ): array {
	$transactions = array();

	foreach ( array_keys( $runList ) as $transId ) {
		try {
			$answer = $api->details( (string) $transId );
		} catch ( GatewayUnavailable $unavailable ) {
			$failures[] = sprintf( 'transaction %1$s not read: %2$s', $transId, $unavailable->getMessage() );
			continue;
		}

		if ( $answer->isOk() ) {
			$transactions[ (string) $transId ] = $answer->transaction();
		} else {
			$failures[] = sprintf( 'transaction %1$s not read: %2$s', $transId, (string) $answer->messageCode() );
		}
	}

	return $transactions;
}

$void = RunTransactions::toVoid( $runList, cleanup_read_back( $api, $runList, $failures ) );

foreach ( $void as $transId ) {
	try {
		$api->void( $transId, $runList[ $transId ] . ':cleanup' );
	} catch ( GatewayUnavailable $unavailable ) {
		$failures[] = sprintf( 'transaction %1$s not voided: %2$s', $transId, $unavailable->getMessage() );
	}
}

$unsettled = RunTransactions::toVoid( $runList, cleanup_read_back( $api, $runList, $failures ) );

printf(
	"cleanup: %1\$d transactions on the run list, %2\$d voided (%3\$s); afterwards %4\$d still unsettled (%5\$s). No webhook, key or setting was created or changed.\n",
	count( $runList ),
	count( $void ),
	implode( ' ', $void ),
	count( $unsettled ),
	implode( ' ', $unsettled )
);

foreach ( $failures as $failure ) {
	printf( "::error::%s\n", $failure );
}

exit( array() === $failures && array() === $unsettled ? 0 : 1 );
