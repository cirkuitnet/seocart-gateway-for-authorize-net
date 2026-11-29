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
 * the choices of its parts input the declaration's, the checkout part among them, and the verdict's
 * needs and checkout. Once a job's settings file is written, which holds the sandbox account's
 * transaction key, the job runs only what SettingsLast's closed lists allow: SEOCart's suite and live
 * steps, and the script's configure, checkout and clean-up, which run only commands that cannot
 * install, download or build, the two that name Authorize.Net only as written. The clean-up lists
 * the checkout site's payments before it voids, and, when it cannot list them, voids what is listed,
 * then fails and keeps what it needs to run again. No class of SEOCart's live workflow is left
 * copied in the plugin's tests. The verdict claims refunds after settlement only as holding when the
 * run found a settled payment, which its facts say. The conformance job's clean-up alone also sweeps
 * in what the job made since its settings step.
 *
 * Planted violations, each shown red and removed: `push:` among the workflow's triggers fails
 * test_a_fact_planted_broken_is_found; the checkout job's condition changed, and the verdict's needs
 * without the checkout job, fail test_each_checkout_fact_planted_broken_is_found; `npm ci` in the
 * script's clean-up, and in its checkout(), fail the closed lists' tests; the harvest left out of
 * the script's cleanup() fails test_the_cleanup_harvests_the_site_before_it_voids; refunds after
 * settlement claimed without their condition fails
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
	private const STEPS = array( 'configure', 'checkout', 'cleanup', 'cleanup since-start' );

	/**
	 * The calls of the script that name Authorize.Net, allowed only as written: the gateway's configuration, and the site's payments read for the run list.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private const EXACT = array(
		'site_wp seocart gateway configure authorize_net --mode=test --from-file="$settings" --user=admin',
		'site_wp db query "SELECT provider_intent_id, uuid FROM ${prefix}seocart_payment_intents WHERE gateway_id = \'authorize_net\' AND provider_intent_id REGEXP \'^[1-9][0-9]{5,11}\$\'" --skip-column-names',
	);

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
		$this->assertNotSame( array(), WorkflowFacts::violations( self::declaration(), self::after( self::lines(), '/^on:$/', '    push:' ) ) );
	}

	/**
	 * Tests that the checkout job's facts, each planted broken, are found.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider checkoutPlants
	 *
	 * @param string   $expected Text of the violation expected.
	 * @param \Closure $plant    The plant: the lines in, the lines broken out.
	 */
	public function test_each_checkout_fact_planted_broken_is_found( string $expected, \Closure $plant ): void {
		$this->assertStringContainsString( $expected, implode( "\n", WorkflowFacts::violations( self::declaration(), $plant( self::lines() ) ) ) );
	}

	/**
	 * Returns one plant per fact of the checkout job's.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, \Closure}> Each violation expected and its plant, by name.
	 */
	public static function checkoutPlants(): array {
		$condition = '/^        if: .*"checkout"/';

		return array(
			'a condition without all'    => array( 'the job checkout has no condition fromJSON(\'["all", "checkout"]\')', static fn( array $lines ): array => self::replaced( $lines, $condition, "        if: github.repository == 'cirkuitnet/seocart-gateway-for-authorize-net' && contains(fromJSON('[\"checkout\"]'), inputs.parts || 'all')" ) ),
			'a condition with no part'   => array( 'the job checkout has no condition fromJSON(\'["all", "checkout"]\')', static fn( array $lines ): array => self::replaced( $lines, $condition, "        if: github.repository == 'cirkuitnet/seocart-gateway-for-authorize-net'" ) ),
			'a verdict without checkout' => array( 'the verdict needs live-conformance, payments, settled-refunds, webhooks, not exactly checkout, live-conformance, payments, settled-refunds, webhooks.', static fn( array $lines ): array => self::replaced( $lines, '/^        needs: /', '        needs: [live-conformance, payments, settled-refunds, webhooks]' ) ),
			'no checkout choice'         => array( 'The parts input offers all, conformance, payments, settled-refunds, webhooks, not exactly', static fn( array $lines ): array => self::without( $lines, '/^                    - checkout$/' ) ),
		);
	}

	/**
	 * Tests that, once a job's settings file is written, the job runs only SEOCart's suite and live steps and the script's steps the lists allow, and those only the commands on the lists.
	 *
	 * @since 0.2.0
	 */
	public function test_only_the_listed_steps_and_commands_run_once_the_settings_file_is_written(): void {
		$this->assertSame( array(), self::rule()->violations( SettingsLast::sources( self::declaration() ) ) );
	}

	/**
	 * Tests that a command off the lists in one of the script's steps run after the settings file is found.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider functionsAfterSettings
	 *
	 * @param string $step The script's function the command is planted in.
	 */
	public function test_a_command_off_the_lists_after_the_settings_file_is_found( string $step ): void {
		$sources = SettingsLast::sources( self::declaration() );
		$script  = self::after( $sources['script'], '/^' . preg_quote( $step, '/' ) . '\(\) \{$/', "\t(cd \"\$core\" && npm ci)" );

		$this->assertStringContainsString( '`npm ci`', implode( "\n", self::rule()->violations( array( 'script' => $script ) + $sources ) ) );
	}

	/**
	 * Returns the script's functions a job runs after its settings step.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string}> Each function, by name.
	 */
	public static function functionsAfterSettings(): array {
		return array(
			'cleanup'  => array( 'cleanup' ),
			'checkout' => array( 'checkout' ),
		);
	}

	/**
	 * Tests that the clean-up puts the site's payments on the run list before it voids, so that a checkout step that failed or ran out of time before its own end leaves nothing held.
	 *
	 * @since 0.2.0
	 */
	public function test_the_cleanup_harvests_the_site_before_it_voids(): void {
		$this->assertNull( self::cleanupHarvestsFirst( self::script() ) );
	}

	/**
	 * Tests that a clean-up that voids without harvesting first is found.
	 *
	 * @since 0.2.0
	 */
	public function test_a_cleanup_that_does_not_harvest_first_is_found(): void {
		$this->assertSame( 'cleanup() voids what the run list names without putting the site\'s payments on it first.', self::cleanupHarvestsFirst( self::without( self::script(), '/^\t\t\tharvest_site \|\| /' ) ) );
	}

	/**
	 * Tests that the clean-up voids what the run list names whatever became of the site's harvest, and that, when the site's payments could not be put on the list, it then fails, saying why, and keeps the settings file, the run list and the site.
	 *
	 * The script's cleanup step runs for real, its RUNNER_TEMP a folder of the test's own holding a settings file, a run
	 * list naming one transaction, the site's file and its folder, and WP-CLI and PHP stood in for at the head of its
	 * PATH: WP-CLI answers as the case says, and PHP, in the place of the voiding, keeps the run list it is given.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider harvests
	 *
	 * @param string $wp     The stand-in WP-CLI's script.
	 * @param bool   $failed Whether the harvest fails.
	 * @param string $voided The run list the voiding is given.
	 * @param string $said   Text the step prints.
	 */
	public function test_the_cleanup_voids_what_is_listed_and_fails_when_the_harvest_fails( string $wp, bool $failed, string $voided, string $said ): void {
		$root   = self::folder();
		$work   = $root . '/seocart-live';
		$listed = "120000000001 0199c0de-0000-7000-8000-00000000a001\n";

		try {
			mkdir( $root . '/bin', 0700, true );
			mkdir( $work . '/site', 0700, true );
			file_put_contents( $work . '/settings.json', "{}\n" );
			file_put_contents( $work . '/site.env', "WP_BASE_URL=http://127.0.0.1:9\n" );
			file_put_contents( $work . '/run-list', $listed );
			file_put_contents( $root . '/bin/wp', "#!/bin/sh\n" . $wp );
			file_put_contents( $root . '/bin/php', "#!/bin/sh\ncat \"\$3\" >\"\$SEOCART_TEST_VOIDED\"\n" );
			chmod( $root . '/bin/wp', 0700 );
			chmod( $root . '/bin/php', 0700 );

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- the script's own step, with stand-ins of the test's own.
			exec( sprintf( 'env PATH=%1$s RUNNER_TEMP=%2$s SEOCART_TEST_VOIDED=%3$s sh %4$s cleanup 2>&1', escapeshellarg( $root . '/bin:' . getenv( 'PATH' ) ), escapeshellarg( $root ), escapeshellarg( $root . '/voided' ), escapeshellarg( dirname( __DIR__, 2 ) . '/' . self::declaration()->script() ) ), $output, $status );
			$printed = implode( "\n", $output );

			$this->assertSame( $failed, 0 !== $status, 'The step fails when the harvest failed, and only then: ' . $printed );
			$this->assertStringContainsString( $said, $printed );
			$this->assertSame( $voided, is_file( $root . '/voided' ) ? file_get_contents( $root . '/voided' ) : 'nothing', 'The voiding is given the run list.' );
			$this->assertSame( $failed ? $listed : 'nothing', is_file( $work . '/settings.json' ) && is_dir( $work . '/site' ) ? file_get_contents( $work . '/run-list' ) : 'nothing', 'The settings file, the run list and the site are kept when the harvest failed, and only then.' );
		} finally {
			self::remove( $root );
		}
	}

	/**
	 * Returns the ways the clean-up's harvest can go: the site's folder missing, as when WP-CLI fails on every command; the database's prefix read and its query refused; and the harvest done.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{string, bool, string, string}> The stand-in WP-CLI's script, whether the harvest fails, the run list the voiding is given and text the step prints; by name.
	 */
	public static function harvests(): array {
		$refused = "echo 'Error: This does not seem to be a WordPress installation.' >&2\nexit 1\n";
		$prefix  = "[ \"\$2 \$3\" = 'db prefix' ] && echo wp_ && exit 0\n";
		$listed  = "120000000001 0199c0de-0000-7000-8000-00000000a001\n";
		$error   = '::error::The site\'s Authorize.Net payments could not be put on the run list';

		return array(
			'the site\'s folder missing' => array( $refused, true, $listed, $error ),
			'its query refused'          => array( $prefix . $refused, true, $listed, $error ),
			'the harvest done'           => array( $prefix . "printf '120000000002\\t0199c0de-0000-7000-8000-00000000a002\\n'\n", false, $listed . "120000000002 0199c0de-0000-7000-8000-00000000a002\n", '2 Authorize.Net transactions on the run list.' ),
		);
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
	 * Says why the script's cleanup() could void before the site's payments are on the run list, or null when it cannot.
	 *
	 * The function's lines are read from `cleanup() {` to the first `}` that starts a line: the line
	 * that runs harvest_site must come before the one that runs the voiding's PHP.
	 *
	 * @since 0.2.0
	 *
	 * @param string[] $script The script's lines.
	 * @return string|null Why; null when the harvest comes first.
	 * @phpstan-param list<string> $script
	 */
	private static function cleanupHarvestsFirst( array $script ): ?string {
		$start = array_search( 'cleanup() {', $script, true );
		$body  = array();

		if ( false !== $start ) {
			$body = array_slice( $script, $start + 1 );
			$body = array_slice( $body, 0, (int) array_search( '}', $body, true ) );
		}

		$void = array_keys( preg_grep( '/^\s*php "\$ext\/tests\/Integration\/Live\/cleanup\.php"/', $body ) );
		$reap = array_keys( preg_grep( '/^\s*harvest_site\b/', $body ) );

		return array() !== $void && array() !== $reap && $reap[0] < $void[0] ? null : 'cleanup() voids what the run list names without putting the site\'s payments on it first.';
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
	 * Returns SEOCart's rule of the settings file, with the script's steps and calls this workflow runs after it.
	 *
	 * @since 0.2.0
	 *
	 * @return SettingsLast The rule.
	 */
	private static function rule(): SettingsLast {
		return new SettingsLast( self::declaration(), self::STEPS, self::EXACT );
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

	/**
	 * Returns the lines of the provider's script, bin/ci/authorize-net-sandbox.sh.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The lines.
	 */
	private static function script(): array {
		$lines = file( dirname( __DIR__, 2 ) . '/' . self::declaration()->script(), FILE_IGNORE_NEW_LINES );

		self::assertIsArray( $lines, 'The script cannot be read.' );

		return $lines;
	}

	/**
	 * Makes a new, empty folder of the test's own, readable by its owner alone, in the system's temporary directory.
	 *
	 * @since 0.2.0
	 *
	 * @return string The folder's path.
	 */
	private static function folder(): string {
		$path = sys_get_temp_dir() . '/authorize-net-sandbox-cleanup-' . bin2hex( random_bytes( 8 ) );

		mkdir( $path, 0700 );

		return $path;
	}

	/**
	 * Removes a file or a folder of the test's own, and everything in it, without following links.
	 *
	 * @since 0.2.0
	 *
	 * @param string $path The file or folder.
	 */
	private static function remove( string $path ): void {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( array_diff( (array) scandir( $path ), array( '.', '..' ) ) as $name ) {
				self::remove( $path . '/' . $name );
			}

			rmdir( $path );
		} elseif ( file_exists( $path ) || is_link( $path ) ) {
			unlink( $path );
		}
	}

	/**
	 * Inserts a line after the first that matches.
	 *
	 * @since 0.2.0
	 *
	 * @param string[] $lines   The lines.
	 * @param string   $pattern The line after which it goes.
	 * @param string   $line    The line.
	 * @return list<string> The lines, planted.
	 * @phpstan-param list<string> $lines
	 */
	private static function after( array $lines, string $pattern, string $line ): array {
		array_splice( $lines, self::find( $lines, $pattern ) + 1, 0, array( $line ) );

		return $lines;
	}

	/**
	 * Replaces the first line that matches.
	 *
	 * @since 0.2.0
	 *
	 * @param string[] $lines   The lines.
	 * @param string   $pattern The line replaced.
	 * @param string   $line    The line put in its place.
	 * @return list<string> The lines, planted.
	 * @phpstan-param list<string> $lines
	 */
	private static function replaced( array $lines, string $pattern, string $line ): array {
		$lines[ self::find( $lines, $pattern ) ] = $line;

		return $lines;
	}

	/**
	 * Removes the first line that matches.
	 *
	 * @since 0.2.0
	 *
	 * @param string[] $lines   The lines.
	 * @param string   $pattern The line removed.
	 * @return list<string> The lines, planted.
	 * @phpstan-param list<string> $lines
	 */
	private static function without( array $lines, string $pattern ): array {
		array_splice( $lines, self::find( $lines, $pattern ), 1 );

		return $lines;
	}

	/**
	 * Finds the first line that matches, failing the test when none does: a plant must break the file.
	 *
	 * @since 0.2.0
	 *
	 * @param string[] $lines   The lines.
	 * @param string   $pattern The pattern.
	 * @return int The line's index.
	 * @phpstan-param list<string> $lines
	 */
	private static function find( array $lines, string $pattern ): int {
		foreach ( $lines as $at => $line ) {
			if ( 1 === preg_match( $pattern, $line ) ) {
				return $at;
			}
		}

		self::fail( sprintf( 'The plant found no line matching %s.', $pattern ) );
	}
}
