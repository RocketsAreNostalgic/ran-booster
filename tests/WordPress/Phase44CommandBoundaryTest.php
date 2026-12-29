<?php
/**
 * Unit tests for Phase 4.4 disposable harness command boundaries, constructor args, and MySQL readiness guards.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\TestCase;

/** Verifies Phase 4.4 disposable harness helper contracts without starting WordPress or MySQL. */
final class Phase44CommandBoundaryTest extends TestCase {

	public function test_native_target_uses_the_loaded_artifact_constructor_argument_order(): void {
		$source = self::harness_source();
		$start  = strpos( $source, '( new ReflectionClass( RAN\\BoosterGitHubProvider\\V1\\GitHubReleaseNativeTarget::class ) )' );
		self::assertIsInt( $start );
		$end = strpos( $source, ';', $start );
		self::assertIsInt( $end );
		$recorder    = new class() {
			/** @var array<array-key, mixed> */
			public array $arguments;
			public function __construct( mixed ...$arguments ) {
				$this->arguments = $arguments;
			}
		};
		$expression  = str_replace( array( 'RAN\\BoosterGitHubProvider\\V1\\GitHubReleaseNativeTarget::class', 'WP_PLUGIN_DIR', 'get_theme_root()' ), array( '$recorder::class', '$plugin_root', '$theme_root' ), substr( $source, $start, $end - $start ) );
		$plugin_root = '/fixture/plugins';
		$theme_root  = '/fixture/themes';
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$slug   = 'phase44-' . $type;
			$id     = 'plugin' === $type ? $slug . '/' . $slug . '.php' : $slug;
			$policy = 'controlled-policy';
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Execute the actual nine-argument constructor expression against a recorder in place of the installed historical class.
			$target = eval( 'return ' . $expression . ';' );
			self::assertInstanceOf( $recorder::class, $target );
			self::assertCount( 9, $target->arguments );
			self::assertSame( array( $type, 'plugin' === $type ? $plugin_root . '/' . $id : $theme_root . '/' . $id . '/style.css', 'phase44-owner/' . $slug, '101', $slug, $id ), array_slice( $target->arguments, 0, 6 ) );
			self::assertInstanceOf( \Closure::class, $target->arguments[6] );
			self::assertSame( array( 'phase44-token', array( 'stable', $policy ) ), array( $target->arguments[6](), array_slice( $target->arguments, 7 ) ) );
		}
	}

	public function test_command_preserves_output_and_rejects_failed_reads(): void {
		self::assertSame(
			array(
				'stdout' => 'out',
				'stderr' => 'err',
			),
			$this->command( false )( array( PHP_BINARY, '-r', 'echo "out"; fwrite(STDERR, "err");' ), __DIR__ )
		);
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Could not read disposable command output.' );
		$this->command( true )( array( PHP_BINARY, '-r', 'echo "out";' ), __DIR__ );
	}

	public function test_uninitialized_mysql_handles_never_reach_connection_attempts(): void {
		$source = self::harness_source();
		$start  = strpos( $source, 'function ran_booster_phase44_mysql_ready(' );
		self::assertIsInt( $start );
		$end = strpos( $source, '/**', $start );
		self::assertIsInt( $end );
		$fixture = "namespace RAN\\Tests\\Phase44FailedMySQL;\nuse RuntimeException;\nfunction mysqli_init() { return false; }\nfunction mysqli_real_connect() { throw new \\LogicException('An invalid MySQL handle reached connection.'); }\nfunction usleep(\$delay) {}\n";
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Evaluate the actual isolated readiness loop with failed allocation and no socket/process side effects.
		$ready = eval( $fixture . substr( $source, $start, $end - $start ) . ' return \Closure::fromCallable(__NAMESPACE__ . "\\\\ran_booster_phase44_mysql_ready");' );
		self::assertInstanceOf( \Closure::class, $ready );
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Isolated MySQL did not become ready.' );
		$ready( '/unused-fixture-socket' );
	}

	/** @return \Closure(list<string>, string): array{stdout: string, stderr: string} */
	private function command( bool $failed_reads ): \Closure {
		$source = self::harness_source();
		$start  = strpos( $source, 'function ran_booster_phase44_command(' );
		self::assertIsInt( $start );
		$end = strpos( $source, '/** @param list<string> $exclude */', $start );
		self::assertIsInt( $end );
		$namespace = 'RAN\\Tests\\Phase44Command' . ( $failed_reads ? 'FailedRead' : 'SuccessfulRead' );
		$reader    = $failed_reads ? 'function stream_get_contents($stream) { \stream_get_contents($stream); return false; }' : '';
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Evaluate only the real command helper in isolated fixture namespaces; inject failed pipe reads without launching the destructive harness.
		$command = eval( 'namespace ' . $namespace . '; use RuntimeException; ' . $reader . substr( $source, $start, $end - $start ) . ' return \Closure::fromCallable(__NAMESPACE__ . "\\\\ran_booster_phase44_command");' );
		self::assertInstanceOf( \Closure::class, $command );
		return $command;
	}

	private static function harness_source(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect only the bounded Phase 4.4 harness helper source without starting WordPress or MySQL.
		$source = file_get_contents( dirname( __DIR__ ) . '/Integration/phase-4.4-core-disposable-harness.php' );
		self::assertIsString( $source );
		return $source;
	}
}
