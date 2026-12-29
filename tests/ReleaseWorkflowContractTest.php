<?php
/**
 * Contract tests for repository Quality and Release Please workflows.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Verifies the repository Quality and Release Please workflow contracts.
 */
final class ReleaseWorkflowContractTest extends TestCase {
	public function test_release_workflow_is_thin_pinned_shared_profile_bcaller(): void {
		self::assert_fragments(
			$this->workflow( 'release-please.yml' ),
			array(
				'uses: RocketsAreNostalgic/.github/.github/workflows/release-profile-b.yml@593768db30a0101e940e85b9a084b2c773322785',
				'expected-workflow-path: .github/workflows/quality.yml',
				'release-pr-head: release-please--branches--main--components--ran-booster',
				'artifact-prefix: ran-booster-runtime',
			),
			array( 'googleapis/release-please-action', 'gh release', '--clobber', 'pull_request:' )
		);
	}

	public function test_quality_uses_inputless_exact_release_candidate_qualification(): void {
		self::assert_fragments(
			$this->workflow( 'quality.yml' ),
			array(
				"  workflow_dispatch:\n  pull_request:",
				"github.event_name == 'pull_request' && github.event.pull_request.head.sha || github.sha",
				"release_branch='release-please--branches--main--components--ran-booster'",
				'.user.login == $bot',
				'bash scripts/validate-release-candidate.sh "$RAN_PR_BASE_SHA" "$RAN_PR_HEAD_SHA"',
			),
			array( 'release_pr:', 'release_sha:', 'triggering_actor', 'Download exact prior PR artifact', 'Exact prior PR evidence was unavailable', 'reconcile-release-candidate-marker' )
		);
	}

	public function test_quality_builds_profile_bpromotion_manifest_and_keeps_core_proofs(): void {
		$workflow = $this->workflow( 'quality.yml' );

		self::assert_fragments(
			$workflow,
			array( 'name: Runtime archive', 'bash scripts/build-release.sh "$source_commit" "$version"', 'build/ran-profile-b-promotion.json', 'schema:"ran-profile-b-promotion"' ),
			array( '"plugin_check"', 'matrix.plugin_check', 'wp plugin install plugin-check', 'plugin-check/cli.php', 'Upload Plugin Check results' )
		);
		self::assert_fragments(
			$workflow,
			array( 'wordpress-release-candidate:', 'name: Release candidate install readback', 'run: composer check:repository', 'run: composer analyze:development', 'run: pnpm check', 'fromJSON(needs.runtime-archive.outputs.wordpress-matrix)' )
		);
		// WordPress 7.2 / MySQL 8.0 floor remains in the database matrix without local Plugin Check matrix flags.
		self::assertStringContainsString( '{"wordpress":"7.2","database":"MySQL 8.0 floor","database_image":"mysql:8.0","suite":"floor"}', $workflow ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- JSON matrix key is lowercase.
		self::assertSame( 1, substr_count( $workflow, 'bash scripts/build-release.sh' ) );
		// Repository, development analysis, Windows portability, candidate readback, WordPress and PHP ceiling each verify the archive's exact source SHA.
		self::assertSame( 6, substr_count( $workflow, 'name: Verify exact source checkout' ) );

		// Plugin Check delegates to the pinned shared workflow on the runtime archive at distribution level.
		$plugin_check = $this->job_block( $workflow, 'plugin-check' );
		self::assert_fragments( $plugin_check, array( 'needs: runtime-archive', "if: \${{ needs.runtime-archive.outputs.lane == 'full' }}", "permissions:\n      contents: read\n", 'plugin-slug: ran-booster', 'level: distribution' ) );
		self::assert_fragments( $plugin_check, array( 'uses: RocketsAreNostalgic/.github/.github/workflows/plugin-check.yml@cb58541db4036c5f7b8ebdffa9fe71a51f55d741', 'artifact-name: ${{ needs.runtime-archive.outputs.artifact-name }}' ) );
	}

	public function test_analysis_split_uses_read_only_full_lane_exact_source_and_four_workers(): void {
		$workflow = $this->workflow( 'quality.yml' );
		$jobs     = array();
		foreach ( array( 'repository-quality', 'development-analysis' ) as $name ) {
			$jobs[ $name ] = $this->job_block( $workflow, $name );
			self::assert_fragments( $jobs[ $name ], array( 'needs: runtime-archive', "if: \${{ needs.runtime-archive.outputs.lane == 'full' }}", 'persist-credentials: false', 'ref: ${{ needs.runtime-archive.outputs.source-commit }}' ) );
			self::assert_ordered_positions( $jobs[ $name ], array( 'name: Verify exact source checkout', 'composer install' ) );
		}

		$development = $jobs['development-analysis'];
		self::assert_fragments(
			$development,
			array( "permissions:\n      contents: read\n    steps:", "php-version: '8.3'", 'tools: composer:v2', 'composer install --no-interaction --prefer-dist --no-progress', "PHPSTAN_DEVELOPMENT_PROCESSES: '4'", 'run: composer analyze:development' ),
			array( 'secrets.', 'continue-on-error', 'cache', 'pnpm', 'setup-node' )
		);
		// Two legs cover the complete development analysis; neither may cancel the other.
		self::assert_fragments(
			$development,
			array( 'RAN_SOURCE_COMMIT: ${{ needs.runtime-archive.outputs.source-commit }}', 'test "$(git rev-parse HEAD)" = "$RAN_SOURCE_COMMIT"', "strategy:\n      fail-fast: false\n      matrix:\n        shard: ['1/2', '2/2']\n", 'PHPSTAN_DEVELOPMENT_SHARD: ${{ matrix.shard }}' )
		);
		self::assertSame( 1, substr_count( $workflow, 'PHPSTAN_DEVELOPMENT_PROCESSES:' ) );
		self::assertSame( 1, substr_count( $workflow, 'PHPSTAN_DEVELOPMENT_SHARD:' ) );
		self::assert_fragments( $jobs['repository-quality'], array( 'run: composer check:repository', 'run: pnpm check' ) );
		self::assert_ordered_positions( $jobs['repository-quality'], array( 'run: pnpm check', 'run: composer check:repository' ) );

		$ceiling = $this->job_block( $workflow, 'php-ceiling' );
		self::assert_fragments( $ceiling, array( 'needs: runtime-archive', "if: \${{ needs.runtime-archive.outputs.lane == 'full' }}", 'continue-on-error: ${{ matrix.advisory }}', "RAN_BOOSTER_TEST_WORDPRESS_VERSION: '7.2'", 'run: composer test', 'id: composer-install', 'run: rm -rf build' ) );
		self::assert_fragments( $ceiling, array( "- php: '8.5'\n            advisory: false", "- php: '8.6'\n            advisory: true" ) );
		// Archive install and runtime smoke proofs run before the unit suite so PHP 8.6 advisory runs surface WordPress 7.2 runtime evidence even when unit tests fail.
		self::assert_ordered_positions(
			$ceiling,
			array(
				'name: Download the verified runtime archive',
				'name: Install WordPress 7.2',
				'name: Install and activate runtime archive',
				'name: Prove WordPress core package execution',
				'name: Remove disposable runtime workspace before unit suite',
				'name: Run PHP unit and characterization suite',
			)
		);
		self::assertSame(
			2,
			substr_count( $ceiling, "if: \${{ !cancelled() && steps.composer-install.outcome == 'success' && (success() || matrix.advisory) }}" ),
			'Disposable workspace cleanup and the unit suite must run after smoke proofs and report independently on advisory runs.'
		);
	}

	public function test_terminal_quality_fans_in_full_and_candidate_product_evidence(): void {
		$workflow = $this->workflow( 'quality.yml' );

		self::assert_fragments( $workflow, array( '  repository-quality:', 'name: Repository quality', '  quality:', 'name: Quality', "name: Quality\n    if: \${{ !cancelled() }}" ) );
		self::assert_fragments( $workflow, array( '- repository-quality', '- development-analysis', '- windows-portability', '- wordpress-release-candidate', '- php-ceiling', '- plugin-check' ) );
		self::assertStringContainsString( '- wordpress', $workflow ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- YAML job key is lowercase.
		self::assertStringContainsString( 'run: php vendor/bin/phpunit --configuration phpunit.xml --display-warnings --fail-on-warning --fail-on-notice --fail-on-deprecation --fail-on-skipped tests/Runtime/WindowsPortabilityProofTest.php', $workflow );
		foreach ( array( 'WINDOWS_PORTABILITY', 'WORDPRESS', 'PHP_CEILING', 'PLUGIN_CHECK', 'RELEASE_CANDIDATE' ) as $var ) {
			self::assertStringContainsString( 'test "$' . $var . '_RESULT" = success', $workflow );
		}
		foreach ( array( 'development-analysis', 'windows-portability', 'php-ceiling', 'plugin-check' ) as $job ) {
			self::assertStringContainsString( strtoupper( str_replace( '-', '_', $job ) ) . '_RESULT: ${{ needs.' . $job . '.result }}', $workflow );
		}
	}

	public function test_terminal_quality_rejects_missing_or_failed_evidence(): void {
		$workflow = $this->workflow( 'quality.yml' );
		self::assertSame( 1, preg_match( '/^  quality:\n(?:(?!^  [a-z]).)*?^        run: \|\n((?:^          .*\n|^\n)+)/ms', $workflow, $matches ) );
		$script = preg_replace( '/^          /m', '', $matches[1] ?? self::fail( 'Expected the terminal quality script.' ) );
		self::assertIsString( $script );

		$valid_lanes = array(
			'full'              => array( 'success', 'success', 'success', 'success', 'skipped', 'success', 'success', 'success' ),
			'release-candidate' => array( 'success', 'skipped', 'skipped', 'skipped', 'success', 'skipped', 'skipped', 'skipped' ),
		);
		$keys        = array( 'RUNTIME_ARCHIVE_RESULT', 'REPOSITORY_QUALITY_RESULT', 'DEVELOPMENT_ANALYSIS_RESULT', 'WINDOWS_PORTABILITY_RESULT', 'RELEASE_CANDIDATE_RESULT', 'WORDPRESS_RESULT', 'PHP_CEILING_RESULT', 'PLUGIN_CHECK_RESULT' );
		$cases       = array( array( '', $valid_lanes['full'], false ), array( 'unknown', $valid_lanes['full'], false ) );
		foreach ( $valid_lanes as $lane => $valid_results ) {
			$cases[] = array( $lane, $valid_results, true );
			foreach ( $valid_results as $index => $expected_result ) {
				foreach ( array( 'success', 'failure', 'cancelled', 'skipped', '', 'unknown', null ) as $result ) {
					if ( $expected_result === $result ) {
						continue;
					}
					$changed           = $valid_results;
					$changed[ $index ] = $result;
					$cases[]           = array( $lane, $changed, false );
				}
			}
		}

		foreach ( $cases as [ $lane, $results, $should_pass ] ) {
			$environment         = array_filter( array_combine( $keys, $results ), static fn( ?string $result ): bool => null !== $result );
			$environment['LANE'] = $lane;

			[ $exit_code, $stdout, $stderr ] = $this->run_bash( $script, null, $environment );
			self::assertSame( $should_pass, 0 === $exit_code, $lane . ': ' . implode( ', ', $environment ) . '\n' . $stdout . $stderr );
		}
	}

	public function test_quality_keeps_neutral_updater_runtime_readback(): void {
		$workflow = $this->workflow( 'quality.yml' );

		self::assert_fragments(
			$workflow,
			array( 'Read back the neutral updater runtime contract', 'php "$verifier_file" --packaging "$lock_file" "$policy_file"', 'runtime_version=${package_version#v}', '.extra["ran-updater-runtime-protocol"]', 'cmp -s "$expected_runtime_copy" "$runtime_copy"' ),
			array( 'github.run_id' )
		);
		self::assert_fragments(
			$workflow,
			array( "if: \${{ success() && steps.phpstan-cache-restore.outcome == 'success' && steps.phpstan-cache-restore.outputs.cache-hit != 'true' && steps.phpstan-cache-restore.outputs.cache-primary-key != '' }}", 'key: ${{ steps.phpstan-cache-restore.outputs.cache-primary-key }}' )
		);
		self::assertStringNotContainsString( "\t", $workflow, 'quality.yml must not embed raw TAB bytes.' );
		self::assertStringContainsString( 'Read back the neutral updater runtime contract', $this->job_block( $workflow, 'runtime-archive' ) );
		self::assertStringContainsString( "'!.phpunit.cache/**'", $workflow, 'Production PHPStan cache key must exclude generated .phpunit.cache PHP files.' );
	}

	public function test_candidate_behavior_invokes_the_validator_through_bash(): void {
		$contract = $this->read_text( __DIR__ . '/release-candidate-contract.sh' );

		self::assertSame( 2, substr_count( $contract, 'bash "$validator" "$base_sha" "$head_sha"' ) );
		self::assertSame( 0, preg_match( '/^\s*"\$validator"/m', $contract ) );
	}

	public function test_workflow_actions_are_pinned_to_immutable_commits(): void {
		foreach ( array( 'quality.yml', 'release-please.yml' ) as $workflow_name ) {
			self::assertGreaterThan( 0, preg_match_all( '/^\s*uses:\s*[^.\s][^@\s]*@([^\s#]+)/m', $this->workflow( $workflow_name ), $matches ) );
			foreach ( $matches[1] as $reference ) {
				self::assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $reference, $workflow_name . ' has a mutable action reference.' );
			}
		}
	}

	public function test_quality_removes_branch_gated_fixture_token_and_redacts_http_failure_logs(): void {
		$workflow = $this->workflow( 'quality.yml' );

		self::assert_fragments(
			$workflow,
			array(),
			array( 'RAN_PRIVATE_MIGRATOR', 'UPSTREAM_FIXTURES_CLIENT_ID', 'UPSTREAM_FIXTURES_PRIVATE_KEY', 'actions/create-github-app-token', 'refs/heads/integration/171-github-blueprint', 'cat build/portability-http.log' )
		);
		self::assertSame( 1, preg_match( '/emit_redacted_http_log\(\)\s*\{\n(.*?)\n\s*\}/s', $workflow, $matches ) );
		$helper_body = $matches[1] ?? self::fail( 'Expected the shared HTTP log redaction helper.' );
		self::assertSame( 4, substr_count( $workflow, 'emit_redacted_http_log' ) );

		$temp_dir = sys_get_temp_dir() . '/ran-http-log-redact-' . bin2hex( random_bytes( 6 ) );
		$log_file = $temp_dir . '/build/portability-http.log';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Temporary fixture directory for redaction helper verification.
		self::assertTrue( mkdir( $temp_dir . '/build', 0700, true ) );
		try {
			$sample_log = "[Mon Nov 23 01:00:00 2026] 127.0.0.1:41234 [200]: GET /wp-login.php?token=secret-value-123\n"
				. "[Mon Nov 23 01:00:01 2026] [::1]:41235 [500]: POST /wp-admin/admin-post.php?secret=do-not-leak\n"
				. "PHP Fatal error: Authorization: Bearer top-secret-token in /var/www/wp-config.php\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write temporary HTTP log fixture.
			self::assertNotFalse( file_put_contents( $log_file, $sample_log ) );

			[ $exit_code, $stdout, $stderr ] = $this->run_bash( "emit_redacted_http_log() {\n" . $helper_body . "\n}\nemit_redacted_http_log\n", $temp_dir );
			self::assertSame( 0, $exit_code );
			self::assertSame( '', $stdout );
			self::assert_fragments(
				$stderr,
				array( 'PHP server access: method=GET status=200', 'PHP server access: method=POST status=500' ),
				array( 'secret-value-123', 'do-not-leak', 'top-secret-token' )
			);
		} finally {
			if ( file_exists( $log_file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove temporary fixture file.
				unlink( $log_file );
			}
			foreach ( array( $temp_dir . '/build', $temp_dir ) as $dir ) {
				if ( is_dir( $dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove temporary fixture directories.
					rmdir( $dir );
				}
			}
		}
	}

	private function workflow( string $name ): string {
		return $this->read_text( dirname( __DIR__ ) . '/.github/workflows/' . $name );
	}

	private function read_text( string $path ): string {
		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local workflow contract.
		self::assertIsString( $contents );

		return $contents;
	}

	private function job_block( string $workflow, string $job_name ): string {
		self::assertSame( 1, preg_match( '/^  ' . preg_quote( $job_name, '/' ) . ':\n(?:(?!^  [a-z]).)*/ms', $workflow, $matches ) );

		return $matches[0] ?? self::fail( 'Expected the ' . $job_name . ' job.' );
	}

	/**
	 * @param list<string> $required
	 * @param list<string> $forbidden
	 */
	private static function assert_fragments( string $haystack, array $required, array $forbidden = array() ): void {
		foreach ( $required as $needle ) {
			self::assertStringContainsString( $needle, $haystack );
		}
		foreach ( $forbidden as $needle ) {
			self::assertStringNotContainsString( $needle, $haystack );
		}
	}

	/**
	 * @param list<string> $markers
	 */
	private static function assert_ordered_positions( string $haystack, array $markers ): void {
		$previous = -1;
		foreach ( $markers as $marker ) {
			$position = strpos( $haystack, $marker );
			self::assertIsInt( $position );
			self::assertGreaterThan( $previous, $position );
			$previous = $position;
		}
	}

	/**
	 * @param array<string, string>|null $env
	 * @return array{int, string, string}
	 */
	private function run_bash( string $script, ?string $cwd = null, ?array $env = null ): array {
		$spec = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Execute workflow shell logic in an isolated bash subprocess.
		$process = proc_open( array( '/bin/bash', '-c', $script ), $spec, $pipes, $cwd, $env );
		self::assertIsResource( $process );

		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		foreach ( array( $pipes[1], $pipes[2] ) as $pipe ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated subprocess output and error pipes.
			fclose( $pipe );
		}

		return array( proc_close( $process ), $stdout, $stderr );
	}
}
