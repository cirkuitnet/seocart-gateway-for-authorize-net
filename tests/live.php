<?php
/**
 * The Authorize.Net sandbox workflow, as SEOCart's live steps read it: its parts, what each proves, the conformance suite's
 * run against the sandbox, the shape of Authorize.Net's credentials, the transactions a recorded run made, and the webhooks
 * part that waits for the account's Signature Key
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

use SEOCart\GatewayForAuthorizeNet\Tests\Support\Live\RunTransactions;
use SEOCart\Tests\Conformance\Payment\Live\LiveDeclaration;

// SEOCart reads this file by path, where no autoloader may be: what it needs of the plugin's tests is required by path too.
require_once __DIR__ . '/Support/Live/RunTransactions.php';

return new class() extends LiveDeclaration {

	/**
	 * Returns the live workflow's file name.
	 *
	 * @since 0.2.0
	 *
	 * @return string The file name.
	 */
	public function workflow(): string {
		return 'authorize-net-sandbox.yml';
	}

	/**
	 * Returns the jobs, each with its choice of the `parts` input.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Each choice, by job.
	 */
	public function jobs(): array {
		return array(
			'live-conformance' => 'conformance',
			'payments'         => 'payments',
			'settled-refunds'  => 'settled-refunds',
			'webhooks'         => 'webhooks',
			'checkout'         => 'checkout',
		);
	}

	/**
	 * Returns the live parts' tests: a run of fewer proved less than the part claims.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{filter: string, tests: int}> Each part's filter and count.
	 */
	public function liveParts(): array {
		return array(
			'payments'        => array(
				'filter' => '/Live\\\\PaymentsTest::/',
				'tests'  => 6,
			),
			'settled-refunds' => array(
				'filter' => '/Live\\\\SettledRefundsTest::/',
				'tests'  => 2,
			),
			'webhooks'        => array(
				'filter' => '/Live\\\\WebhooksTest::/',
				'tests'  => 2,
			),
		);
	}

	/**
	 * Returns what a run proves, each with its job.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Each job, by what it proves.
	 */
	public function proofs(): array {
		return array(
			'The conformance suite, every request sent to Authorize.Net\'s sandbox' => 'live-conformance',
			'The account: not in Test Mode, in US dollars, its public client key the one configured' => 'payments',
			'A card declined by its billing postcode' => 'payments',
			'The same authorization sent twice refused as a duplicate and found by the search, a new one of the same card and amount approved' => 'payments',
			'A payment never sent answered `not_found` after a complete listing' => 'payments',
			'The authorized amount read back'         => 'payments',
			'A currency the account does not process refused by Authorize.Net, and by the gateway before any request' => 'payments',
			'Only when the run facts say a settled payment was found: it is refunded in two parts, each found again, and more than is left is declined' => 'settled-refunds',
			'Two captured payments left to settle for the next run' => 'settled-refunds',
			'The account\'s webhook listens to the events the gateway reads' => 'webhooks',
			'The run\'s notification read by the gateway as the payment it is about' => 'webhooks',
			'The checkout\'s card form in a browser: Authorize.Net\'s script loaded only once the method is shown, and the test card approved, the order processing and its payment authorized' => 'checkout',
			'The checkout\'s card form declined by its billing postcode, the cart open again, and a second attempt approved under a new nonce' => 'checkout',
			'The checkout\'s card form closed sends nothing, two presses place once, a new amount mounts it again, and a phone\'s width is approved' => 'checkout',
			'No card digit or nonce outside its placement\'s body, and only the host\'s writes to the store' => 'checkout',
		);
	}

	/**
	 * Returns the facts a job reports beyond its counts and nonce: how soon a transaction is listed, the settled payments found and the ones planted, and the webhook's events.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The facts.
	 */
	public function facts(): array {
		return array( 'listed-after', 'settled', 'planted', 'events', 'signature-key' );
	}

	/**
	 * Returns how many tests the conformance test holds.
	 *
	 * @since 0.2.0
	 *
	 * @return int The count.
	 */
	public function suiteTests(): int {
		return 17;
	}

	/**
	 * Returns the tests the suite skips against Authorize.Net's sandbox, by the scenario each cannot produce.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Each scenario, by test.
	 */
	public function suiteSkips(): array {
		return array( 'test_rule_09_expiry' => 'expires' );
	}

	/**
	 * Returns the tests the suite skips because the gateway's matrix declares no `sca`: Authorize.Net never asks a shopper to act, so rules 11 and 17 do not apply.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> Each operation, by test.
	 */
	public function suiteUndeclared(): array {
		return array(
			'test_rule_11_next_action_shape'         => 'sca',
			'test_rule_17_void_answers_the_approval' => 'sca',
		);
	}

	/**
	 * Returns the shape of Authorize.Net's credentials: an API login ID or a transaction key is a run of 8 to 25 letters and digits that holds both; a Signature Key is 128 hexadecimal digits.
	 *
	 * A transaction's id is digits alone, and a test's name, a nonce, a commit's hash and a uuid are
	 * runs of other lengths or with other characters, so none is hidden.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, string> The pattern, by what it matches.
	 */
	public function shapes(): array {
		return array(
			'a login id or a transaction key' => '/(?<![A-Za-z0-9_\-])(?=[A-Za-z0-9]*[0-9])(?=[A-Za-z0-9]*[A-Za-z])[A-Za-z0-9]{8,25}(?![A-Za-z0-9_\-])/',
			'a Signature Key'                 => '/(?<![A-Za-z0-9])[0-9A-Fa-f]{128}(?![A-Za-z0-9])/',
		);
	}

	/**
	 * Returns the transactions recorded exchanges made at Authorize.Net.
	 *
	 * @since 0.2.0
	 *
	 * @param list<array<mixed>> $exchanges The exchanges.
	 * @return array<string, string> Each store uuid, by the transaction's id.
	 */
	public function createdBy( array $exchanges ): array {
		return RunTransactions::createdBy( $exchanges );
	}

	/**
	 * Returns the webhooks part, which runs nothing while the repository has no Signature Key.
	 *
	 * @since 0.2.0
	 *
	 * @return array{job: string, secret: string, output: string, reason: string} The part.
	 */
	public function optionalPart(): array {
		return array(
			'job'    => 'webhooks',
			'secret' => 'AUTHORIZE_NET_SIGNATURE_KEY',
			'output' => 'signature-key',
			'reason' => 'the repository has no AUTHORIZE_NET_SIGNATURE_KEY secret yet, the sandbox account\'s Signature Key, with which Authorize.Net signs the deliveries of the webhook the merchant creates',
		);
	}
};
