<?php
/**
 * Isolated subprocess tests for updater-support autoloading and branch-updater directory readability guards.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\Tests\Support\TempDirectoryTrait;
use RAN\WordPress\BranchUpdaterBootstrap;

/** Verifies isolated autoloading and vendor-directory readability guards for branch execution. */
#[CoversClass( BranchUpdaterBootstrap::class )]
final class BranchUpdaterBootstrapTest extends TestCase {
	use TempDirectoryTrait;

	public function test_autoloader_loads_updater_support_without_branch_updater_bootstrap(): void {
		$script = <<<'PHP'
define( 'ABSPATH', $argv[1] . '/tests/fixtures/wordpress/' );
require $argv[1] . '/autoload.php';
if ( ! class_exists( RAN\UpdaterSupport\V1\FailureText::class ) || 'Safe message.' !== RAN\UpdaterSupport\V1\FailureText::display( 'Safe message.', 64 ) ) {
	fwrite( STDERR, "FailureText autoload check failed\n" );
	exit( 1 );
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
if ( ! defined( 'RAN_BOOSTER_RUNTIME_MODE' ) || 'multisite_unsupported' !== constant( 'RAN_BOOSTER_RUNTIME_MODE' ) || 'Multisite safe.' !== RAN\UpdaterSupport\V1\FailureText::display( 'Multisite safe.', 64 ) ) {
	fwrite( STDERR, "Multisite FailureText check failed\n" );
	exit( 1 );
}
echo 'OK';
PHP;
		self::assertSame( 'OK', $this->run_isolated_php( $script, array( dirname( __DIR__, 2 ) ) ) );
	}

	public function test_branch_updater_bootstrap_enforces_dependency_directory_readability(): void {
		$temp_root      = $this->make_temp_dir( 'ran-booster-branch-bootstrap-' );
		$bootstrap_copy = $temp_root . '/RAN/WordPress/BranchUpdaterBootstrap.php';
		self::make_dir( dirname( $bootstrap_copy ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.copy_copy -- Copy production bootstrap class into disposable root lacking vendor directories.
		self::assertTrue( copy( dirname( __DIR__, 2 ) . '/RAN/WordPress/BranchUpdaterBootstrap.php', $bootstrap_copy ) );

		$script  = <<<'PHP'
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
if ( ! mkdir( $vendor . '/wp-branch-updater/src', 0700, true ) ) { exit( 1 ); }
$phases[] = $probe();
if ( ! rename( $vendor . '/wp-branch-updater', $vendor . '/updater-support' ) ) { exit( 2 ); }
$phases[] = $probe();
if ( ! mkdir( $vendor . '/wp-branch-updater/src', 0700, true ) ) { exit( 3 ); }
$phases[] = $probe();
echo implode( "\n", $phases );
PHP;
		$missing = 'LOGIC:RAN Booster branch updater dependency is unavailable.';
		self::assertSame( array( $missing, $missing, $missing, 'REGISTERED' ), explode( "\n", $this->run_isolated_php( $script, array( $temp_root ) ) ) );
	}

	/** @param list<string> $arguments */
	private function run_isolated_php( string $code, array $arguments ): string {
		$pipes = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated PHP subprocess proves release-ZIP autoloading without Composer's vendor/autoload.php.
		$process = proc_open( array_merge( array( PHP_BINARY, '-r', $code, '--' ), $arguments ), array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ), $pipes );
		self::assertIsResource( $process );
		unset( $pipes[0] );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		unset( $pipes );
		self::assertSame( 0, proc_close( $process ), $stderr );

		return $stdout;
	}
}
