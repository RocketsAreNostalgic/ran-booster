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
		foreach ( array( 'critical-core', 'critical-releases', 'critical-switch' ) as $critical_suite ) {
			self::assertStringContainsString( '"database":"MySQL 8.4","database_image":"mysql:8.4","suite":"' . $critical_suite . '"', $workflow );
			self::assertStringContainsString( '"database":"MariaDB 10.11","database_image":"mariadb:10.11","suite":"' . $critical_suite . '"', $workflow );
		}
		self::assertSame( 1, substr_count( $workflow, 'bash scripts/build-release.sh' ) );
		// Runtime archive, asset quality, repository, unit shards, development analysis, Windows portability, candidate readback, WordPress, PHP ceiling, and PHP ceiling unit shards each verify the exact source SHA.
		self::assertSame( 10, substr_count( $workflow, 'name: Verify exact source checkout' ) );

		// Plugin Check delegates to the pinned shared workflow on the runtime archive at distribution level.
		$plugin_check = $this->job_block( $workflow, 'plugin-check' );
		self::assert_fragments( $plugin_check, array( 'needs: runtime-archive', "if: \${{ needs.runtime-archive.outputs.lane == 'full' }}", "permissions:\n      contents: read\n", 'plugin-slug: ran-booster', 'level: distribution' ) );
		self::assert_fragments( $plugin_check, array( 'uses: RocketsAreNostalgic/.github/.github/workflows/plugin-check.yml@cb58541db4036c5f7b8ebdffa9fe71a51f55d741', 'artifact-name: ${{ needs.runtime-archive.outputs.artifact-name }}' ) );
	}

	public function test_analysis_split_uses_read_only_full_lane_exact_source_and_four_workers(): void {
		$workflow = $this->workflow( 'quality.yml' );
		$classify = $this->job_block( $workflow, 'classify' );
		self::assert_fragments(
			$classify,
			array( "permissions:\n      contents: read\n      pull-requests: read\n", 'lane: ${{ steps.identity.outputs.lane }}', 'source-commit: ${{ steps.identity.outputs.source-commit }}' ),
			array( 'actions/checkout' )
		);

		$jobs = array();
		foreach ( array( 'asset-quality', 'repository-quality', 'unit-tests', 'development-analysis', 'php-ceiling-unit', 'windows-portability' ) as $name ) {
			$jobs[ $name ] = $this->job_block( $workflow, $name );
			self::assert_fragments( $jobs[ $name ], array( 'needs: classify', "if: \${{ needs.classify.outputs.lane == 'full' }}", 'persist-credentials: false', 'ref: ${{ needs.classify.outputs.source-commit }}' ) );
		}
		foreach ( array( 'repository-quality', 'unit-tests', 'development-analysis', 'php-ceiling-unit', 'windows-portability' ) as $name ) {
			self::assert_ordered_positions( $jobs[ $name ], array( 'name: Verify exact source checkout', 'composer install' ) );
		}
		self::assert_ordered_positions( $jobs['asset-quality'], array( 'name: Verify exact source checkout', 'pnpm install --frozen-lockfile', 'run: pnpm check' ) );

		$development = $jobs['development-analysis'];
		self::assert_fragments(
			$development,
			array( "permissions:\n      contents: read\n    steps:", "php-version: '8.3'", 'tools: composer:v2', 'composer install --no-interaction --prefer-dist --no-progress', "PHPSTAN_DEVELOPMENT_PROCESSES: '4'", 'run: composer analyze:development' ),
			array( 'secrets.', 'continue-on-error', 'cache', 'pnpm', 'setup-node' )
		);
		// Two legs cover the complete development analysis; neither may cancel the other.
		self::assert_fragments(
			$development,
			array( 'RAN_SOURCE_COMMIT: ${{ needs.classify.outputs.source-commit }}', 'test "$(git rev-parse HEAD)" = "$RAN_SOURCE_COMMIT"', "strategy:\n      fail-fast: false\n      matrix:\n        shard: ['1/2', '2/2']\n", 'PHPSTAN_DEVELOPMENT_SHARD: ${{ matrix.shard }}' )
		);
		self::assertSame( 1, substr_count( $workflow, 'PHPSTAN_DEVELOPMENT_PROCESSES:' ) );
		self::assertSame( 1, substr_count( $workflow, 'PHPSTAN_DEVELOPMENT_SHARD:' ) );

		// PHP 8.3 unit tests shard 3/3 runs inside repository-quality while shards 1/3 and 2/3 run in parallel under unit-tests.
		self::assert_fragments( $jobs['repository-quality'], array( "PHPUNIT_UNIT_SHARD: '3/3'", 'run: composer check:repository' ), array( 'pnpm', 'setup-node' ) );
		self::assert_fragments(
			$jobs['unit-tests'],
			array( "strategy:\n      fail-fast: false\n      matrix:\n        shard: ['1/3', '2/3']\n", 'PHPUNIT_UNIT_SHARD: ${{ matrix.shard }}', 'run: composer test:unit:remaining', 'tools: composer:v2' ),
			array( 'wp-cli', 'pnpm', 'setup-node' )
		);

		$ceiling = $this->job_block( $workflow, 'php-ceiling' );
		self::assert_fragments( $ceiling, array( 'needs: runtime-archive', "if: \${{ needs.runtime-archive.outputs.lane == 'full' }}", 'continue-on-error: ${{ matrix.advisory }}', "RAN_BOOSTER_TEST_WORDPRESS_VERSION: '7.2'" ), array( "run: composer test\n" ) );
		self::assert_fragments( $ceiling, array( "- php: '8.5'\n            advisory: false", "- php: '8.6'\n            advisory: true" ) );
		self::assert_ordered_positions(
			$ceiling,
			array(
				'name: Download the verified runtime archive',
				'name: Install WordPress 7.2',
				'name: Install and activate runtime archive',
				'name: Prove WordPress core package execution',
			)
		);

		// PHP 8.5 (blocking) and PHP 8.6 (advisory) unit & characterization suites run independently in parallel with installed WordPress proofs.
		$ceiling_unit = $jobs['php-ceiling-unit'];
		self::assert_fragments(
			$ceiling_unit,
			array(
				'continue-on-error: ${{ matrix.advisory }}',
				'fail-fast: false',
				"- php: '8.5'\n            shard: '1/2'\n            advisory: false",
				"- php: '8.5'\n            shard: '2/2'\n            advisory: false",
				"- php: '8.6'\n            shard: '1/2'\n            advisory: true",
				"- php: '8.6'\n            shard: '2/2'\n            advisory: true",
				"if: \${{ matrix.shard == '1/2' }}",
				'run: composer test',
				"if: \${{ matrix.shard != '1/2' }}",
				'run: composer test:unit:remaining',
			),
			array( 'wp-cli', 'services:', 'mysql' )
		);
	}

	public function test_terminal_quality_fans_in_full_and_candidate_product_evidence(): void {
		$workflow = $this->workflow( 'quality.yml' );

		self::assert_fragments( $workflow, array( '  repository-quality:', 'name: Repository quality', '  quality:', 'name: Quality', "name: Quality\n    if: \${{ !cancelled() }}" ) );
		self::assert_fragments( $workflow, array( '- classify', '- runtime-archive', '- asset-quality', '- repository-quality', '- unit-tests', '- development-analysis', '- windows-portability', '- wordpress-release-candidate', '- php-ceiling', '- php-ceiling-unit', '- plugin-check' ) );
		self::assertStringContainsString( '- wordpress', $workflow ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- YAML job key is lowercase.
		self::assertStringContainsString( 'run: php vendor/bin/phpunit --configuration phpunit.xml --display-warnings --fail-on-warning --fail-on-notice --fail-on-deprecation --fail-on-skipped tests/Runtime/WindowsPortabilityProofTest.php', $workflow );
		foreach ( array( 'CLASSIFY', 'RUNTIME_ARCHIVE', 'ASSET_QUALITY', 'REPOSITORY_QUALITY', 'UNIT_TESTS', 'DEVELOPMENT_ANALYSIS', 'WINDOWS_PORTABILITY', 'WORDPRESS', 'PHP_CEILING', 'PHP_CEILING_UNIT', 'PLUGIN_CHECK', 'RELEASE_CANDIDATE' ) as $var ) {
			self::assertStringContainsString( 'test "$' . $var . '_RESULT" = success', $workflow );
		}
		foreach ( array( 'classify', 'asset-quality', 'unit-tests', 'development-analysis', 'windows-portability', 'php-ceiling', 'php-ceiling-unit', 'plugin-check' ) as $job ) {
			self::assertStringContainsString( strtoupper( str_replace( '-', '_', $job ) ) . '_RESULT: ${{ needs.' . $job . '.result }}', $workflow );
		}
	}

	public function test_terminal_quality_rejects_missing_or_failed_evidence(): void {
		$workflow = $this->workflow( 'quality.yml' );
		self::assertSame( 1, preg_match( '/^  quality:\n(?:(?!^  [a-z]).)*?^        run: \|\n((?:^          .*\n|^\n)+)/ms', $workflow, $matches ) );
		$script = preg_replace( '/^          /m', '', $matches[1] ?? self::fail( 'Expected the terminal quality script.' ) );
		self::assertIsString( $script );

		$valid_lanes = array(
			'full'              => array( 'success', 'success', 'success', 'success', 'success', 'success', 'success', 'skipped', 'success', 'success', 'success', 'success' ),
			'release-candidate' => array( 'success', 'success', 'skipped', 'skipped', 'skipped', 'skipped', 'skipped', 'success', 'skipped', 'skipped', 'skipped', 'skipped' ),
		);
		$keys        = array( 'CLASSIFY_RESULT', 'RUNTIME_ARCHIVE_RESULT', 'ASSET_QUALITY_RESULT', 'REPOSITORY_QUALITY_RESULT', 'UNIT_TESTS_RESULT', 'DEVELOPMENT_ANALYSIS_RESULT', 'WINDOWS_PORTABILITY_RESULT', 'RELEASE_CANDIDATE_RESULT', 'WORDPRESS_RESULT', 'PHP_CEILING_RESULT', 'PHP_CEILING_UNIT_RESULT', 'PLUGIN_CHECK_RESULT' );
		$cases       = array(
			array( '', '', $valid_lanes['full'], false ),
			array( 'unknown', 'unknown', $valid_lanes['full'], false ),
			array( 'full', 'release-candidate', $valid_lanes['full'], false ),
			array( 'release-candidate', 'full', $valid_lanes['release-candidate'], false ),
		);
		foreach ( $valid_lanes as $lane => $valid_results ) {
			$cases[] = array( $lane, $lane, $valid_results, true );
			foreach ( $valid_results as $index => $expected_result ) {
				foreach ( array( 'success', 'failure', 'cancelled', 'skipped', '', 'unknown', null ) as $result ) {
					if ( $expected_result === $result ) {
						continue;
					}
					$changed           = $valid_results;
					$changed[ $index ] = $result;
					$cases[]           = array( $lane, $lane, $changed, false );
				}
			}
		}

		foreach ( $cases as [ $classify_lane, $lane, $results, $should_pass ] ) {
			$environment                  = array_filter( array_combine( $keys, $results ), static fn( ?string $result ): bool => null !== $result );
			$environment['CLASSIFY_LANE'] = $classify_lane;
			$environment['LANE']          = $lane;

			[ $exit_code, $stdout, $stderr ] = $this->run_bash( $script, null, $environment );
			self::assertSame( $should_pass, 0 === $exit_code, $classify_lane . '/' . $lane . ': ' . implode( ', ', $environment ) . '\n' . $stdout . $stderr );
		}
	}

	public function test_phpunit_unit_shard_runner_covers_unit_suite_disjointly_without_omissions(): void {
		$root      = dirname( __DIR__ );
		$real_root = realpath( $root );
		self::assertIsString( $real_root );
		$root_prefix = rtrim( str_replace( '\\', '/', $real_root ), '/' ) . '/';
		$script      = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/scripts/phpunit-unit-shard.php' );

		// Forwarded PHPUnit CLI flags must pass through instead of being rejected by the shard wrapper.
		// Pin PHPUNIT_UNIT_SHARD=1/1 so inherited CI shard env vars do not truncate the full-suite inventory.
		[ $phpunit_code, $phpunit_out, $phpunit_err ] = $this->run_bash( 'PHPUNIT_UNIT_SHARD=1/1 ' . $script . ' -- --list-test-files', $root );
		self::assertSame( 0, $phpunit_code, $phpunit_err );
		$expected_files = array();
		$lines          = preg_split( '/\r?\n/', $phpunit_out );
		self::assertIsArray( $lines );
		foreach ( $lines as $line ) {
			if ( ! str_starts_with( $line, ' - ' ) ) {
				continue;
			}
			$path             = str_replace( '\\', '/', trim( substr( $line, 3 ) ) );
			$expected_files[] = str_starts_with( $path, $root_prefix ) ? substr( $path, strlen( $root_prefix ) ) : $path;
		}
		sort( $expected_files );
		self::assertNotEmpty( $expected_files );

		foreach ( array( 2, 3 ) as $shard_count ) {
			[ $exit_code, $stdout, $stderr ] = $this->run_bash( $script . ' --verify-shards=' . $shard_count, $root );
			self::assertSame( 0, $exit_code, $stderr );
			$summary = json_decode( $stdout, true, 16, JSON_THROW_ON_ERROR );
			self::assertIsArray( $summary );
			self::assertSame( $shard_count, $summary['shards'] ?? null );
			$total = $summary['total'] ?? 0;
			self::assertIsInt( $total );
			self::assertSame( count( $expected_files ), $total );

			$seen = array();
			for ( $shard = 1; $shard <= $shard_count; ++$shard ) {
				[ $list_code, $list_out, $list_err ] = $this->run_bash( $script . ' --list-shard=' . $shard . '/' . $shard_count, $root );
				self::assertSame( 0, $list_code, $list_err );
				$files = json_decode( $list_out, true, 16, JSON_THROW_ON_ERROR );
				self::assertIsArray( $files );
				self::assertNotEmpty( $files );
				foreach ( $files as $file ) {
					self::assertIsString( $file );
					self::assertArrayNotHasKey( $file, $seen, 'Duplicate file across shards: ' . $file );
					$seen[ $file ] = true;
				}
			}
			$seen_files = array_keys( $seen );
			sort( $seen_files );
			self::assertSame( $expected_files, $seen_files );
		}

		foreach ( array( '0/2', '3/2', '1/0', 'invalid' ) as $invalid ) {
			[ $exit_code ] = $this->run_bash( $script . ' --list-shard=' . escapeshellarg( $invalid ), $root );
			self::assertSame( 2, $exit_code );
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
		foreach ( array( 'quality.yml', 'release-please.yml', 'e2e-smoke.yml' ) as $workflow_name ) {
			self::assertGreaterThan( 0, preg_match_all( '/^\s*uses:\s*[^.\s][^@\s]*@([^\s#]+)/m', $this->workflow( $workflow_name ), $matches ) );
			foreach ( $matches[1] as $reference ) {
				self::assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $reference, $workflow_name . ' has a mutable action reference.' );
			}
		}
	}

	public function test_e2e_smoke_uses_always_run_gate_path_filter_and_two_way_sharding(): void {
		$workflow = $this->workflow( 'e2e-smoke.yml' );

		self::assertStringNotContainsString( "\t", $workflow, 'e2e-smoke.yml must not embed raw TAB bytes.' );
		self::assert_fragments(
			$workflow,
			array(
				"  schedule:\n    - cron: '17 5 * * *'\n  pull_request:\n",
				'runs-on: ubuntu-latest',
			),
			array(
				"pull_request:\n    paths:",
				'dorny/paths-filter',
				'blacksmith',
			)
		);

		// Never interpolate untrusted GitHub expressions inside run: shell blocks.
		self::assertGreaterThan(
			0,
			preg_match_all( '/^        run: (?:\|\n(?:^          [^\n]*\n|^\n)+|[^\n]+)/m', $workflow, $run_matches )
		);
		foreach ( $run_matches[0] as $run_block ) {
			self::assertStringNotContainsString( '${{', $run_block, 'e2e-smoke.yml run block must pass values via env, not inline expressions.' );
		}

		$changes = $this->job_block( $workflow, 'changes' );
		self::assert_fragments(
			$changes,
			array(
				'name: Detect Playwright scope',
				'runs-on: ubuntu-latest',
				"permissions:\n      contents: read\n",
				'mode: ${{ steps.scope.outputs.mode }}',
				'should-run: ${{ steps.scope.outputs.should-run }}',
				'source-commit: ${{ steps.scope.outputs.source-commit }}',
				'persist-credentials: false',
				'git diff --no-renames --name-only -z "$merge_base" "$RAN_PR_HEAD_SHA"',
			)
		);

		$smoke = $this->job_block( $workflow, 'playwright-smoke' );
		self::assert_fragments(
			$smoke,
			array(
				'name: Playwright smoke ${{ matrix.shard }}',
				'needs: changes',
				"if: \${{ needs.changes.outputs.should-run == 'true' && needs.changes.outputs.mode == 'smoke' }}",
				'fail-fast: false',
				"- shard: '1/2'\n            artifact_suffix: 'shard-1-of-2'",
				"- shard: '2/2'\n            artifact_suffix: 'shard-2-of-2'",
				'ref: ${{ needs.changes.outputs.source-commit }}',
				'RAN_E2E_SHARD: ${{ matrix.shard }}',
				'pnpm exec playwright test --project=chromium-smoke --project=chromium-nojs-smoke --shard="$RAN_E2E_SHARD"',
				'name: playwright-failure-artifacts-smoke-${{ matrix.artifact_suffix }}-${{ github.run_id }}-${{ github.run_attempt }}',
			)
		);

		$full = $this->job_block( $workflow, 'playwright-full' );
		self::assert_fragments(
			$full,
			array(
				'name: Playwright full + no-JS',
				'needs: changes',
				"if: \${{ needs.changes.outputs.should-run == 'true' && needs.changes.outputs.mode == 'full' }}",
				'ref: ${{ needs.changes.outputs.source-commit }}',
				'pnpm exec playwright test --project=chromium-full --project=chromium-nojs',
				'name: playwright-failure-artifacts-full-${{ github.run_id }}-${{ github.run_attempt }}',
			),
			array( '--shard=' )
		);

		$gate = $this->job_block( $workflow, 'playwright-smoke-gate' );
		self::assert_fragments(
			$gate,
			array(
				"name: Playwright smoke\n    if: \${{ !cancelled() }}",
				"- changes\n      - playwright-smoke\n      - playwright-full",
				'CHANGES_RESULT: ${{ needs.changes.result }}',
				'SHOULD_RUN: ${{ needs.changes.outputs.should-run }}',
				'MODE: ${{ needs.changes.outputs.mode }}',
				'PLAYWRIGHT_SMOKE_RESULT: ${{ needs.playwright-smoke.result }}',
				'PLAYWRIGHT_FULL_RESULT: ${{ needs.playwright-full.result }}',
			)
		);
	}

	public function test_e2e_smoke_gate_rejects_missing_or_failed_evidence(): void {
		$workflow = $this->workflow( 'e2e-smoke.yml' );
		self::assertSame( 1, preg_match( '/^  playwright-smoke-gate:\n(?:(?!^  [a-z]).)*?^        run: \|\n((?:^          [^\n]*\n|^\n)+)/ms', $workflow, $matches ) );
		$script = preg_replace( '/^          /m', '', $matches[1] ?? self::fail( 'Expected the terminal playwright-smoke-gate script.' ) );
		self::assertIsString( $script );

		$valid_states = array(
			array( 'false', 'smoke', array( 'success', 'skipped', 'skipped' ) ),
			array( 'true', 'smoke', array( 'success', 'success', 'skipped' ) ),
			array( 'true', 'full', array( 'success', 'skipped', 'success' ) ),
		);
		$keys         = array( 'CHANGES_RESULT', 'PLAYWRIGHT_SMOKE_RESULT', 'PLAYWRIGHT_FULL_RESULT' );
		$cases        = array(
			array( '', '', array( 'success', 'skipped', 'skipped' ), false ),
			array( 'false', 'full', array( 'success', 'skipped', 'skipped' ), false ),
			array( 'false', '', array( 'success', 'skipped', 'skipped' ), false ),
			array( 'true', '', array( 'success', 'success', 'skipped' ), false ),
			array( 'true', 'unknown', array( 'success', 'success', 'skipped' ), false ),
			array( 'maybe', 'smoke', array( 'success', 'success', 'skipped' ), false ),
		);

		foreach ( $valid_states as [ $should_run, $mode, $valid_results ] ) {
			$cases[] = array( $should_run, $mode, $valid_results, true );
			foreach ( $valid_results as $index => $expected_result ) {
				foreach ( array( 'success', 'failure', 'cancelled', 'skipped', '', 'unknown', null ) as $result ) {
					if ( $expected_result === $result ) {
						continue;
					}
					$changed           = $valid_results;
					$changed[ $index ] = $result;
					$cases[]           = array( $should_run, $mode, $changed, false );
				}
			}
		}

		foreach ( $cases as [ $should_run, $mode, $results, $should_pass ] ) {
			$environment               = array_filter( array_combine( $keys, $results ), static fn( ?string $result ): bool => null !== $result );
			$environment['SHOULD_RUN'] = $should_run;
			$environment['MODE']       = $mode;

			[ $exit_code, $stdout, $stderr ] = $this->run_bash( $script, null, $environment );
			self::assertSame( $should_pass, 0 === $exit_code, $should_run . '/' . $mode . ': ' . implode( ', ', $environment ) . "\n" . $stdout . $stderr );
			if ( $should_pass && 'false' === $should_run ) {
				self::assertStringContainsString( 'Skipped Playwright smoke: no UI/runtime paths changed.', $stdout );
			}
		}
	}

	public function test_e2e_smoke_changes_classifier_matches_scoped_paths_and_fails_closed(): void {
		$workflow = $this->workflow( 'e2e-smoke.yml' );
		self::assertSame( 1, preg_match( '/^  changes:\n(?:(?!^  [a-z]).)*?^        run: \|\n((?:^          [^\n]*\n|^\n)+)/ms', $workflow, $matches ) );
		$script = preg_replace( '/^          /m', '', $matches[1] ?? self::fail( 'Expected the changes classifier script.' ) );
		self::assertIsString( $script );

		$temp_dir = sys_get_temp_dir() . '/ran-e2e-scope-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary git fixture for workflow path-filter contract verification.
		self::assertTrue( mkdir( $temp_dir, 0700, true ) );
		$output_file = $temp_dir . '/github-output.txt';

		try {
			$repo = $temp_dir . '/repo';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary git fixture repository.
			self::assertTrue( mkdir( $repo, 0700, true ) );

			$init_script                = <<<'BASH'
set -euo pipefail
git init -q
git config user.name 'Test'
git config user.email 'test@example.com'
mkdir -p docs views/admin RAN/Admin playwright.config.dir
printf 'base\n' > docs/guide.md
printf 'base\n' > views/admin/page.php
printf 'base\n' > RAN/Admin/Screen.php
git add -A
git commit -q -m 'base'
BASH;
			[ $init_code, , $init_err ] = $this->run_bash( $init_script, $repo );
			self::assertSame( 0, $init_code, $init_err );
			[ $sha_code, $base_sha ] = $this->run_bash( 'git rev-parse HEAD', $repo );
			self::assertSame( 0, $sha_code );
			$base_sha = trim( $base_sha );

			/**
			 * @param array<string, string> $env
			 * @return array{int, array<string, string>, string}
			 */
			$run_classifier = function ( array $env ) use ( $script, $repo, $output_file ): array {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Reset temporary GITHUB_OUTPUT capture file.
				self::assertNotFalse( file_put_contents( $output_file, '' ) );
				$env['GITHUB_OUTPUT']       = $output_file;
				[ $code, $stdout, $stderr ] = $this->run_bash( $script, $repo, $env );
				$outputs                    = array();
				$raw                        = file_get_contents( $output_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read temporary GITHUB_OUTPUT capture file.
				if ( is_string( $raw ) ) {
					$lines = preg_split( '/\r?\n/', trim( $raw ) );
					if ( is_array( $lines ) ) {
						foreach ( $lines as $line ) {
							if ( str_contains( $line, '=' ) ) {
								[ $k, $v ]     = explode( '=', $line, 2 );
								$outputs[ $k ] = $v;
							}
						}
					}
				}
				return array( $code, $outputs, $stdout . $stderr );
			};

			// Schedule and workflow_dispatch paths.
			[ $code, $out, $log ] = $run_classifier(
				array(
					'GITHUB_EVENT_NAME'  => 'schedule',
					'RAN_DISPATCH_SUITE' => '',
					'RAN_PR_BASE_SHA'    => '',
					'RAN_PR_HEAD_SHA'    => '',
					'RAN_SOURCE_SHA'     => $base_sha,
				)
			);
			self::assertSame( 0, $code, $log );
			self::assertSame(
				array(
					'should-run'    => 'true',
					'mode'          => 'full',
					'source-commit' => $base_sha,
				),
				$out
			);

			[ $code, $out, $log ] = $run_classifier(
				array(
					'GITHUB_EVENT_NAME'  => 'workflow_dispatch',
					'RAN_DISPATCH_SUITE' => 'smoke',
					'RAN_PR_BASE_SHA'    => '',
					'RAN_PR_HEAD_SHA'    => '',
					'RAN_SOURCE_SHA'     => $base_sha,
				)
			);
			self::assertSame( 0, $code, $log );
			self::assertSame(
				array(
					'should-run'    => 'true',
					'mode'          => 'smoke',
					'source-commit' => $base_sha,
				),
				$out
			);

			[ $code ] = $run_classifier(
				array(
					'GITHUB_EVENT_NAME'  => 'workflow_dispatch',
					'RAN_DISPATCH_SUITE' => 'invalid',
					'RAN_PR_BASE_SHA'    => '',
					'RAN_PR_HEAD_SHA'    => '',
					'RAN_SOURCE_SHA'     => $base_sha,
				)
			);
			self::assertNotSame( 0, $code );

			// Pull request commits against base_sha.
			$pr_cases = array(
				array( 'docs-only', 'printf "edit\n" >> docs/guide.md', 'false' ),
				array( 'nested-playwright-dir', 'printf "x\n" > playwright.config.dir/note.txt', 'false' ),
				array( 'views-change', 'printf "edit\n" >> views/admin/page.php', 'true' ),
				array( 'playwright-config', 'printf "export default {};\n" > playwright.config.mjs', 'true' ),
				array( 'rename-out-of-admin', 'git mv RAN/Admin/Screen.php docs/moved-screen.php', 'true' ),
			);

			foreach ( $pr_cases as [ $label, $mutation, $expected_should_run ] ) {
				[ $c_code, $head_sha, $c_err ] = $this->run_bash(
					"set -euo pipefail\ngit checkout -q -B " . escapeshellarg( $label ) . ' ' . escapeshellarg( $base_sha ) . "\n" . $mutation . "\ngit add -A\ngit commit -q -m " . escapeshellarg( $label ) . "\ngit rev-parse HEAD\n",
					$repo
				);
				self::assertSame( 0, $c_code, $label . ': ' . $c_err );
				$head_sha = trim( $head_sha );

				[ $code, $out, $log ] = $run_classifier(
					array(
						'GITHUB_EVENT_NAME'  => 'pull_request',
						'RAN_DISPATCH_SUITE' => '',
						'RAN_PR_BASE_SHA'    => $base_sha,
						'RAN_PR_HEAD_SHA'    => $head_sha,
						'RAN_SOURCE_SHA'     => $head_sha,
					)
				);
				self::assertSame( 0, $code, $label . ': ' . $log );
				self::assertSame(
					array(
						'should-run'    => $expected_should_run,
						'mode'          => 'smoke',
						'source-commit' => $head_sha,
					),
					$out,
					$label
				);
			}

			// Mismatched HEAD vs RAN_PR_HEAD_SHA must fail closed.
			[ $code ] = $run_classifier(
				array(
					'GITHUB_EVENT_NAME'  => 'pull_request',
					'RAN_DISPATCH_SUITE' => '',
					'RAN_PR_BASE_SHA'    => $base_sha,
					'RAN_PR_HEAD_SHA'    => $base_sha,
					'RAN_SOURCE_SHA'     => $base_sha,
				)
			);
			self::assertNotSame( 0, $code );
		} finally {
			$this->run_bash( 'rm -rf ' . escapeshellarg( $temp_dir ) );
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
