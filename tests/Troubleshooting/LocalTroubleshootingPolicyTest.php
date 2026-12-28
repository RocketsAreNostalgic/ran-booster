<?php
/**
 * Isolated subprocess tests for WordPress file-modification policy precedence in local troubleshooting.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\SecretsFile;
use RAN\Troubleshooting\LocalTroubleshootingService;

/** Verifies wp_is_file_mod_allowed() precedence and missing-policy fail-closed guards in clean-slate subprocesses. */
final class LocalTroubleshootingPolicyTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_host_policy_allowing_file_mods_takes_precedence_over_disallow_constant(): void {
		self::define_disallow_file_mods( true );

		$this->assert_host_policy_precedence( true, 'local.filesystem.direct_unavailable', 1 );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_missing_and_denying_host_policy_block_probes_when_constant_is_false(): void {
		$GLOBALS['ran_booster_test_init_has_run'] = true;
		require_once dirname( __DIR__ ) . '/Storage/PackageStorageFailureWordPressFunctions.php';
		self::define_disallow_file_mods( false );

		// Phase 1: missing wp_is_file_mod_allowed() fails closed before any filesystem probe.
		$this->assert_filesystem_diagnostic( 'local.filesystem.unavailable', 0 );

		// Phase 2: load WordPressTestStubs.php dead last so host policy denial overrides DISALLOW_FILE_MODS = false.
		$this->assert_host_policy_precedence( false, 'local.filesystem.modifications_disabled', 0 );
	}

	private static function define_disallow_file_mods( bool $disallowed ): void {
		self::assertFalse( defined( 'DISALLOW_FILE_MODS' ) );
		self::assertFalse( function_exists( 'wp_is_file_mod_allowed' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned policy constant without changing its runtime identity.
		define( 'DISALLOW_FILE_MODS', $disallowed );
	}

	private function assert_host_policy_precedence( bool $allowed, string $expected_code, int $expected_reads ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_diagnostic_policy_allowed']  = $allowed;
		$GLOBALS['ran_booster_diagnostic_policy_contexts'] = array();

		$this->assert_filesystem_diagnostic( $expected_code, $expected_reads );
		self::assertSame( array( 'ran_booster_diagnostics' ), $GLOBALS['ran_booster_diagnostic_policy_contexts'] );
	}

	private function assert_filesystem_diagnostic( string $expected_code, int $expected_reads ): void {
		$service = new class( new SecretsFile( null, array() ) ) extends LocalTroubleshootingService {
			public int $filesystem_reads = 0;

			protected function wordpress_version(): string {
				return '7.0.1';
			}

			protected function filesystem_method(): string {
				++$this->filesystem_reads;
				return 'ftpext';
			}
		};
		$payload = $service->diagnose_for_support_report();

		self::assertFalse( $payload['partial'] );
		self::assertSame( $expected_code, $payload['results'][1]->code );
		self::assertSame( $expected_reads, $service->filesystem_reads );
	}
}
