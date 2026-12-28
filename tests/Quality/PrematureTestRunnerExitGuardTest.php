<?php
/**
 * Regression tests for the PHPUnit premature exit guard.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Quality;

use Closure;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that PHPUnit fails non-zero when collection or execution stops prematurely,
 * while normal runs, separate-process tests, CLI metadata flags, and CLI/path errors stay unaffected.
 */
final class PrematureTestRunnerExitGuardTest extends TestCase {

	private const GUARD_MARKER = 'PHPUnit stopped before finishing';

	public function test_in_process_exit_and_die_fail_phpunit_with_stderr_diagnostic(): void {
		$cases = array(
			'exit_zero'    => array(
				'class'    => 'SyntheticInProcessExitZeroTest',
				'expected' => 'SyntheticInProcessExitZeroTest::test_exits_zero_in_process',
				'body'     => 'public function test_exits_zero_in_process(): void { exit( 0 ); }',
			),
			'die'          => array(
				'class'    => 'SyntheticInProcessDieTest',
				'expected' => 'SyntheticInProcessDieTest::test_dies_in_process',
				'body'     => 'public function test_dies_in_process(): void { die; }',
			),
			'setup_exit'   => array(
				'class'    => 'SyntheticInProcessSetupExitTest',
				'expected' => 'SyntheticInProcessSetupExitTest::test_never_reached_after_setup_exit',
				'body'     => 'protected function setUp(): void { exit( 0 ); } public function test_never_reached_after_setup_exit(): void { self::assertTrue( true ); }',
			),
			'before_class' => array(
				'class'    => 'SyntheticInProcessBeforeClassExitTest',
				'expected' => '(last started test: <unknown>)',
				'body'     => 'public static function setUpBeforeClass(): void { exit( 0 ); } public function test_never_started(): void { self::assertTrue( true ); }',
			),
		);

		$this->with_temp_directory(
			function ( string $directory ) use ( $cases ): void {
				foreach ( $cases as $label => $case ) {
					$source = self::synthetic_test_source( $case['class'], $case['body'] );
					$file   = $this->write_temp_test( $directory, $case['class'] . '.php', $source );
					$result = $this->run_phpunit( array( '--do-not-cache-result', $file ) );

					self::assertSame( 1, $result['exit'], $label . ': ' . $result['stdout'] . "\n" . $result['stderr'] );
					self::assertStringContainsString( self::GUARD_MARKER . ' test execution', $result['stderr'], $label );
					self::assertStringContainsString( $case['expected'], $result['stderr'], $label );
				}
			}
		);
	}

	public function test_collection_phase_exits_in_data_provider_and_file_load_fail_phpunit(): void {
		$provider_import = "use PHPUnit\\Framework\\Attributes\\DataProvider;\n";
		$cases           = array(
			'data_provider_exit_zero' => array(
				'filename' => 'SyntheticDataProviderExitZeroTest.php',
				'source'   => self::synthetic_test_source(
					'SyntheticDataProviderExitZeroTest',
					"public static function exit_provider(): array { exit( 0 ); }\n\t#[DataProvider( 'exit_provider' )] public function test_never_runs( bool \$flag ): void { self::assertTrue( \$flag ); }",
					$provider_import
				),
				'expected' => '(active data provider: SyntheticDataProviderExitZeroTest::exit_provider)',
			),
			'file_load_exit_zero'     => array(
				'filename' => 'SyntheticFileLoadExitZeroTest.php',
				'source'   => "<?php\ndeclare(strict_types=1);\nexit( 0 );\n",
				'expected' => '(during test file loading)',
			),
		);

		$this->with_temp_directory(
			function ( string $directory ) use ( $cases ): void {
				foreach ( $cases as $label => $case ) {
					$file   = $this->write_temp_test( $directory, $case['filename'], $case['source'] );
					$result = $this->run_phpunit( array( '--do-not-cache-result', $file ) );

					self::assertSame( 1, $result['exit'], $label . ': ' . $result['stdout'] . "\n" . $result['stderr'] );
					self::assertStringContainsString( self::GUARD_MARKER . ' test collection', $result['stderr'], $label );
					self::assertStringContainsString( $case['expected'], $result['stderr'], $label );
				}
			}
		);
	}

	public function test_normal_passing_test_exits_zero_without_guard_diagnostic(): void {
		$source = self::synthetic_test_source(
			'SyntheticNormalPassTest',
			'public function test_passes_cleanly(): void { self::assertTrue( true ); }'
		);

		$this->with_temp_directory(
			function ( string $directory ) use ( $source ): void {
				$file   = $this->write_temp_test( $directory, 'SyntheticNormalPassTest.php', $source );
				$result = $this->run_phpunit( array( '--do-not-cache-result', $file ) );

				self::assertSame( 0, $result['exit'], $result['stdout'] . "\n" . $result['stderr'] );
				self::assertStringContainsString( 'OK (1 test, 1 assertion)', $result['stdout'] );
				self::assertStringNotContainsString( self::GUARD_MARKER, $result['stderr'] );
			}
		);
	}

	public function test_cli_metadata_and_error_invocations_preserve_exit_codes_and_clean_stderr(): void {
		$target = dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'Quality' . DIRECTORY_SEPARATOR . 'TestTemporaryDirectoryIsolationTest.php';

		$cases = array(
			'version'         => array(
				'args'     => array( '--version' ),
				'exit'     => 0,
				'expected' => 'PHPUnit',
			),
			'help'            => array(
				'args'     => array( '--help' ),
				'exit'     => 0,
				'expected' => 'Usage:',
			),
			'list_suites'     => array(
				'args'     => array( '--list-suites' ),
				'exit'     => 0,
				'expected' => 'Unit Tests',
			),
			'list_groups'     => array(
				'args'     => array( '--list-groups', $target ),
				'exit'     => 0,
				'expected' => 'Available test group',
			),
			'list_tests'      => array(
				'args'     => array( '--list-tests', $target ),
				'exit'     => 0,
				'expected' => 'TestTemporaryDirectoryIsolationTest::test_this_process_uses_its_own_temporary_directory',
			),
			'no_match_filter' => array(
				'args'     => array( '--do-not-cache-result', '--filter', 'does_not_exist_xyz', $target ),
				'exit'     => 0,
				'expected' => 'No tests executed!',
			),
			'invalid_flag'    => array(
				'args'     => array( '--not-a-real-flag' ),
				'exit'     => 2,
				'expected' => 'Unknown option',
			),
			'missing_path'    => array(
				'args'     => array( 'tests/DoesNotExistTest.php' ),
				'exit'     => 2,
				'expected' => 'not found',
			),
		);

		foreach ( $cases as $label => $case ) {
			$result = $this->run_phpunit( $case['args'] );
			self::assertSame( $case['exit'], $result['exit'], $label . ': ' . $result['stdout'] . "\n" . $result['stderr'] );
			self::assertStringContainsString( $case['expected'], $result['stdout'], $label );
			self::assertStringNotContainsString( self::GUARD_MARKER, $result['stderr'], $label );
		}
	}

	public function test_separate_process_tests_pass_and_fail_cleanly(): void {
		$import      = "use PHPUnit\\Framework\\Attributes\\RunInSeparateProcess;\n";
		$pass_source = self::synthetic_test_source(
			'SyntheticSeparateProcessPassTest',
			'#[RunInSeparateProcess] public function test_separate_process_passes(): void { self::assertTrue( true ); }',
			$import
		);
		$exit_source = self::synthetic_test_source(
			'SyntheticSeparateProcessExitTest',
			'#[RunInSeparateProcess] public function test_separate_process_exits_early(): void { exit( 0 ); }',
			$import
		);

		$this->with_temp_directory(
			function ( string $directory ) use ( $pass_source, $exit_source ): void {
				$pass_file   = $this->write_temp_test( $directory, 'SyntheticSeparateProcessPassTest.php', $pass_source );
				$pass_result = $this->run_phpunit( array( '--do-not-cache-result', $pass_file ) );
				self::assertSame( 0, $pass_result['exit'], $pass_result['stdout'] . "\n" . $pass_result['stderr'] );
				self::assertStringContainsString( 'OK (1 test, 1 assertion)', $pass_result['stdout'] );
				self::assertStringNotContainsString( self::GUARD_MARKER, $pass_result['stderr'] );

				$exit_file   = $this->write_temp_test( $directory, 'SyntheticSeparateProcessExitTest.php', $exit_source );
				$exit_result = $this->run_phpunit( array( '--do-not-cache-result', $exit_file ) );
				self::assertNotSame( 0, $exit_result['exit'], $exit_result['stdout'] . "\n" . $exit_result['stderr'] );
				self::assertStringContainsString( 'ERRORS!', $exit_result['stdout'] );
				self::assertStringNotContainsString( self::GUARD_MARKER, $exit_result['stderr'] );
			}
		);
	}

	private static function synthetic_test_source( string $class_name, string $body, string $imports = '' ): string {
		return "<?php\ndeclare(strict_types=1);\n{$imports}use PHPUnit\\Framework\\TestCase;\nfinal class {$class_name} extends TestCase {\n\t{$body}\n}\n";
	}

	/**
	 * @param list<string> $arguments
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_phpunit( array $arguments ): array {
		$root        = dirname( __DIR__, 2 );
		$phpunit_bin = $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'phpunit';
		$config_path = $root . DIRECTORY_SEPARATOR . 'phpunit.xml';
		$command     = array_merge( array( PHP_BINARY, $phpunit_bin, '--configuration', $config_path ), $arguments );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Exercise PHPUnit's real process exit code and STDERR in an isolated subprocess.
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$root
		);
		self::assertIsResource( $process );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin; PHPUnit reads no input.
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdout pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stderr pipe.
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		self::assertIsString( $stdout );
		self::assertIsString( $stderr );

		return array(
			'exit'   => $exit_code,
			'stdout' => $stdout,
			'stderr' => $stderr,
		);
	}

	/**
	 * @param Closure(string): void $callback
	 */
	private function with_temp_directory( Closure $callback ): void {
		$directory = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'ran-exit-guard-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated temporary directory for synthetic PHPUnit fixtures.
		self::assertTrue( mkdir( $directory, 0700, true ) );
		try {
			$callback( $directory );
		} finally {
			$entries = scandir( $directory );
			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only synthetic test files created inside this isolated directory.
					unlink( $directory . DIRECTORY_SEPARATOR . $entry );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the now-empty isolated fixture directory.
			rmdir( $directory );
		}
	}

	private function write_temp_test( string $directory, string $filename, string $source ): string {
		$path = $directory . DIRECTORY_SEPARATOR . $filename;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write a synthetic PHPUnit test fixture into the isolated temp directory.
		self::assertSame( strlen( $source ), file_put_contents( $path, $source ) );

		return $path;
	}
}
