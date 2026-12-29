<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\WordPress\BranchUpdaterBootstrap;

/** Verifies isolated autoloading and vendor-directory readability guards for branch execution. */
#[CoversClass( BranchUpdaterBootstrap::class )]
final class BranchUpdaterBootstrapTest extends TestCase {

	private ?string $temp_root = null;

	#[After]
	protected function tear_down(): void {
		if ( is_string( $this->temp_root ) ) {
			$this->remove_tree( $this->temp_root );
			$this->temp_root = null;
		}
	}

	public function test_autoloader_loads_updater_support_without_branch_updater_bootstrap(): void {
		$script = <<<'PHP'
define( 'ABSPATH', $argv[1] . '/tests/fixtures/wordpress/' );
require $argv[1] . '/autoload.php';
if ( ! class_exists( RAN\UpdaterSupport\V1\FailureText::class ) ) {
	fwrite( STDERR, "FailureText did not autoload\n" );
	exit( 1 );
}
if ( 'Safe message.' !== RAN\UpdaterSupport\V1\FailureText::display( 'Safe message.', 64 ) ) {
	fwrite( STDERR, "Unexpected FailureText::display result\n" );
	exit( 2 );
}
echo 'OK';
PHP;

		self::assertSame( 'OK', $this->run_isolated_php( $script, array( dirname( __DIR__, 2 ) ) ) );
	}

	public function test_multisite_early_return_keeps_updater_support_autoloadable_without_composer_autoload(): void {
		$script = <<<'PHP'
require $argv[1] . '/tests/Support/BootstrapRuntimeWordPressFunctions.php';
define( 'WPINC', 'wp-includes' );
define( 'ABSPATH', $argv[1] . '/tests/fixtures/wordpress/' );
require $argv[1] . '/ran-booster.php';
if ( ! defined( 'RAN_BOOSTER_RUNTIME_MODE' ) || 'multisite_unsupported' !== constant( 'RAN_BOOSTER_RUNTIME_MODE' ) ) {
	fwrite( STDERR, "Expected multisite early return\n" );
	exit( 1 );
}
if ( 'Multisite safe.' !== RAN\UpdaterSupport\V1\FailureText::display( 'Multisite safe.', 64 ) ) {
	fwrite( STDERR, "FailureText unavailable after multisite early return\n" );
	exit( 2 );
}
echo 'OK';
PHP;

		self::assertSame( 'OK', $this->run_isolated_php( $script, array( dirname( __DIR__, 2 ) ) ) );
	}

	public function test_branch_updater_bootstrap_enforces_dependency_directory_readability(): void {
		$this->temp_root = sys_get_temp_dir() . '/ran-booster-branch-bootstrap-' . bin2hex( random_bytes( 6 ) );
		$bootstrap_copy  = $this->temp_root . '/RAN/WordPress/BranchUpdaterBootstrap.php';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable isolated plugin root for readability checks.
		self::assertTrue( mkdir( dirname( $bootstrap_copy ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.copy_copy -- Copy production bootstrap class into disposable root lacking vendor directories.
		self::assertTrue( copy( dirname( __DIR__, 2 ) . '/RAN/WordPress/BranchUpdaterBootstrap.php', $bootstrap_copy ) );

		$script = <<<'PHP'
$root   = $argv[1];
$vendor = $root . '/vendor/rocketsarenostalgic';
require $root . '/RAN/WordPress/BranchUpdaterBootstrap.php';
$probe = static function (): string {
	clearstatcache();
	try {
		RAN\WordPress\BranchUpdaterBootstrap::register();
		return 'REGISTERED';
	} catch ( LogicException $exception ) {
		return 'LOGIC:' . $exception->getMessage();
	}
};
$phases = array( $probe() );
if ( ! mkdir( $vendor . '/wp-branch-updater/src', 0700, true ) ) {
	exit( 1 );
}
$phases[] = $probe();
if ( ! rename( $vendor . '/wp-branch-updater', $vendor . '/updater-support' ) ) {
	exit( 2 );
}
$phases[] = $probe();
if ( ! mkdir( $vendor . '/wp-branch-updater/src', 0700, true ) ) {
	exit( 3 );
}
$phases[] = $probe();
echo implode( "\n", $phases );
PHP;

		$missing = 'LOGIC:RAN Booster branch updater dependency is unavailable.';
		self::assertSame(
			array( $missing, $missing, $missing, 'REGISTERED' ),
			explode( "\n", $this->run_isolated_php( $script, array( $this->temp_root ) ) )
		);
	}

	/** @param list<string> $arguments */
	private function run_isolated_php( string $code, array $arguments ): string {
		$pipes = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated PHP subprocess proves release-ZIP autoloading without Composer's vendor/autoload.php.
		$process = proc_open(
			array_merge( array( PHP_BINARY, '-r', $code, '--' ), $arguments ),
			array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ),
			$pipes
		);
		self::assertIsResource( $process );
		unset( $pipes[0] );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		unset( $pipes );
		self::assertSame( 0, proc_close( $process ), $stderr );

		return $stdout;
	}

	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable fixture files owned by this test.
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_tree( $path . '/' . $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable fixture directories owned by this test.
		rmdir( $path );
	}
}
