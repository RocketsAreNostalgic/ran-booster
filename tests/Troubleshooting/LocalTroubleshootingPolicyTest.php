<?php

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\SecretsFile;
use RAN\Troubleshooting\LocalTroubleshootingService;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class LocalTroubleshootingPolicyTest extends TestCase {
	/** @return list<array{bool}> */
	public static function policy_provider(): array {
		return array( array( true ), array( false ) );
	}

	#[DataProvider( 'policy_provider' )]
	public function test_host_policy_result_and_context_take_precedence_over_the_constant( bool $allowed ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned policy constant without changing its runtime identity.
		define( 'DISALLOW_FILE_MODS', $allowed );
		$GLOBALS['ran_booster_diagnostic_policy_allowed']  = $allowed;
		$GLOBALS['ran_booster_diagnostic_policy_contexts'] = array();

		$result = $this->run_filesystem_diagnostic();

		self::assertFalse( $result['partial'] );
		self::assertSame(
			$allowed ? 'local.filesystem.direct_unavailable' : 'local.filesystem.modifications_disabled',
			$result['code']
		);
		self::assertSame( $allowed ? 1 : 0, $result['filesystem_reads'] );
		self::assertSame( array( 'ran_booster_diagnostics' ), $GLOBALS['ran_booster_diagnostic_policy_contexts'] );
	}

	public function test_missing_host_policy_reports_unavailable_before_any_filesystem_probe(): void {
		$GLOBALS['ran_booster_test_init_has_run'] = true;
		require_once dirname( __DIR__ ) . '/Storage/PackageStorageFailureWordPressFunctions.php';
		self::assertFalse( function_exists( 'wp_is_file_mod_allowed' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned policy constant without changing its runtime identity.
		define( 'DISALLOW_FILE_MODS', false );

		$result = $this->run_filesystem_diagnostic();

		self::assertFalse( $result['partial'] );
		self::assertSame( 'local.filesystem.unavailable', $result['code'] );
		self::assertSame( 0, $result['filesystem_reads'] );
	}

	/** @return array{partial: bool, code: string, filesystem_reads: int} */
	private function run_filesystem_diagnostic(): array {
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

		return array(
			'partial'          => $payload['partial'],
			'code'             => $payload['results'][1]->code,
			'filesystem_reads' => $service->filesystem_reads,
		);
	}
}
