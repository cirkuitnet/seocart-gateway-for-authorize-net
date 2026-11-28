<?php
/**
 * Tests the shape of the Authorize.Net sandbox workflow, which holds the test account's keys, as SEOCart's checks of a live workflow read it
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SEOCart\Tests\Conformance\Payment\Live\LiveDeclaration;
use SEOCart\Tests\Conformance\Payment\Live\SettingsLast;
use SEOCart\Tests\Conformance\Payment\Live\WorkflowFacts;

/**
 * The Authorize.Net sandbox workflow keeps every fact SEOCart's WorkflowFacts reads with the
 * plugin's declaration (tests/live.php): its triggers, its permissions, the repository's guard on
 * every job, a secret only in the env of a step that needs it, one concurrency group, its jobs and
 * the choices of its parts input the declaration's, and the verdict's needs and checkout. Once a
 * job's settings file is written, which holds the sandbox account's transaction key, the job runs
 * only what SettingsLast's closed lists allow: SEOCart's suite and live steps, and the clean-up, which
 * runs only commands that cannot install, download or build. No class of SEOCart's live workflow is
 * left copied in the plugin's tests. The verdict claims refunds after settlement only as holding
 * when the run found a settled payment, which its facts say. The conformance job's clean-up alone
 * also sweeps in what the job made since its settings step.
 *
 * Planted violations, each shown red and removed: `push:` among the workflow's triggers fails
 * test_a_fact_planted_broken_is_found; `npm ci` in the script's clean-up fails
 * test_a_command_off_the_lists_after_the_settings_file_is_found; refunds after settlement claimed
 * without their condition fails
 * test_refunds_after_settlement_are_claimed_only_when_a_settled_payment_was_found; the conformance
 * job's clean-up without its sweep fails test_the_conformance_jobs_clean_up_alone_sweeps_since_it_began.
 *
 * @since 0.2.0
 */
final class AuthorizeNetSandboxWorkflowTest extends TestCase {

	/**
	 * The script's steps a job may run after its settings step.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private const STEPS = array( 'cleanup', 'cleanup since-start' );

	/**
	 * Tests that the workflow as committed keeps every fact.
	 *
	 * @since 0.2.0
	 */
	public function test_the_workflow_keeps_every_fact(): void {
		$this->assertSame( array(), WorkflowFacts::violations( self::declaration(), self::lines() ) );
	}

	/**
	 * Tests that a trigger planted beside the schedule and the dispatch is found.
	 *
	 * @since 0.2.0
	 */
	public function test_a_fact_planted_broken_is_found(): void {
		$lines = array();

		foreach ( self::lines() as $line ) {
			$lines[] = $line;

			if ( 'on:' === $line ) {
				$lines[] = '    push:';
			}
		}

		$this->assertNotSame( array(), WorkflowFacts::violations( self::declaration(), $lines ) );
	}

	/**
	 * Tests that, once a job's settings file is written, the job runs only SEOCart's suite and live steps and the clean-up, and those only the commands on the lists.
	 *
	 * @since 0.2.0
	 */
	public function test_only_the_listed_steps_and_commands_run_once_the_settings_file_is_written(): void {
		$this->assertSame( array(), self::rule()->violations( SettingsLast::sources( self::declaration() ) ) );
	}

	/**
	 * Tests that a command off the lists in the clean-up is found.
	 *
	 * @since 0.2.0
	 */
	public function test_a_command_off_the_lists_after_the_settings_file_is_found(): void {
		$sources = SettingsLast::sources( self::declaration() );
		$script  = array();

		foreach ( $sources['script'] as $line ) {
			$script[] = $line;

			if ( 'cleanup() {' === $line ) {
				$script[] = "\t(cd \"\$core\" && npm ci)";
			}
		}

		$this->assertStringContainsString( '`npm ci`', implode( "\n", self::rule()->violations( array( 'script' => $script ) + $sources ) ) );
	}

	/**
	 * Tests that no class of SEOCart's live workflow is left copied in the plugin's tests.
	 *
	 * @since 0.2.0
	 */
	public function test_no_class_of_seocarts_live_workflow_is_copied(): void {
		$this->assertSame( array(), WorkflowFacts::copies( dirname( __DIR__, 2 ) ) );
	}

	/**
	 * Tests that the verdict claims refunds after settlement only for a run that found a settled payment: a run that found none, as a first run does, says so in its facts and proved none.
	 *
	 * @since 0.2.0
	 */
	public function test_refunds_after_settlement_are_claimed_only_when_a_settled_payment_was_found(): void {
		$declaration = self::declaration();
		$claims      = array_filter( array_keys( $declaration->proofs(), 'settled-refunds', true ), static fn( string $proof ): bool => str_contains( $proof, 'refunded' ) );

		$this->assertContains( 'settled', $declaration->facts(), 'The verdict must show whether a settled payment was found.' );
		$this->assertNotSame( array(), $claims );

		foreach ( $claims as $proof ) {
			$this->assertStringStartsWith( 'Only when the run facts say a settled payment was found: ', $proof );
		}
	}

	/**
	 * Tests that the conformance job's clean-up, and no other job's, also sweeps in what the job made since its settings step: a scenario that fails before its end records its transactions on no run list.
	 *
	 * @since 0.2.0
	 */
	public function test_the_conformance_jobs_clean_up_alone_sweeps_since_it_began(): void {
		$sweeps = array();
		$job    = '';

		foreach ( self::lines() as $line ) {
			if ( 1 === preg_match( '/^    ([a-z][a-z-]*):$/', $line, $match ) ) {
				$job = $match[1];
			} elseif ( str_ends_with( $line, ' run: sh ext/bin/ci/authorize-net-sandbox.sh cleanup since-start' ) ) {
				$sweeps[] = $job;
			}
		}

		$this->assertSame( array( self::declaration()->suiteJob() ), $sweeps );
	}

	/**
	 * Returns the plugin's declaration of its live workflow.
	 *
	 * @since 0.2.0
	 *
	 * @return LiveDeclaration The declaration.
	 */
	private static function declaration(): LiveDeclaration {
		return LiveDeclaration::load( dirname( __DIR__, 2 ) );
	}

	/**
	 * Returns SEOCart's rule of the settings file, with the script's steps this workflow runs after it.
	 *
	 * @since 0.2.0
	 *
	 * @return SettingsLast The rule.
	 */
	private static function rule(): SettingsLast {
		return new SettingsLast( self::declaration(), self::STEPS, array() );
	}

	/**
	 * Returns the workflow's lines.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The lines.
	 */
	private static function lines(): array {
		$lines = file( dirname( __DIR__, 2 ) . '/.github/workflows/' . self::declaration()->workflow(), FILE_IGNORE_NEW_LINES );

		self::assertIsArray( $lines, 'The workflow cannot be read.' );

		return $lines;
	}
}
