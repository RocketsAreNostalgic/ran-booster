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

	public function test_collection_phase_exits_in_data_provider_file_load_and_config_suite_fail_phpunit(): void {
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
			function ( string $directory ) use ( $cases, $provider_import ): void {
				foreach ( $cases as $label => $case ) {
					$file   = $this->write_temp_test( $directory, $case['filename'], $case['source'] );
					$result = $this->run_phpunit( array( '--do-not-cache-result', $file ) );

					self::assertSame( 1, $result['exit'], $label . ': ' . $result['stdout'] . "\n" . $result['stderr'] );
					self::assertStringContainsString( self::GUARD_MARKER . ' test collection', $result['stderr'], $label );
					self::assertStringContainsString( $case['expected'], $result['stderr'], $label );
				}

				// A finished data provider must clear its label so a subsequent file-load exit does not blame it.
				$normal_provider_file = $this->write_temp_test(
					$directory,
					'AaaNormalDataProviderTest.php',
					self::synthetic_test_source(
						'AaaNormalDataProviderTest',
						"public static function passing_provider(): array { return array( 'ok' => array( true ) ); }\n\t#[DataProvider( 'passing_provider' )] public function test_ok( bool \$flag ): void { self::assertTrue( \$flag ); }",
						$provider_import
					)
				);
				$subsequent_exit_file = $this->write_temp_test(
					$directory,
					'ZzzSubsequentFileLoadExitTest.php',
					"<?php\ndeclare(strict_types=1);\nexit( 0 );\n"
				);
				$cleared_result       = $this->run_phpunit( array( '--do-not-cache-result', $normal_provider_file, $subsequent_exit_file ) );
				self::assertSame( 1, $cleared_result['exit'], $cleared_result['stdout'] . "\n" . $cleared_result['stderr'] );
				self::assertStringContainsString( self::GUARD_MARKER . ' test collection', $cleared_result['stderr'] );
				self::assertStringContainsString( '(during test file loading)', $cleared_result['stderr'] );
				self::assertStringNotContainsString( 'passing_provider', $cleared_result['stderr'] );
			}
		);

		// Verify the no-CLI-argument configuration-suite route (matching composer test).
		$this->with_temp_directory(
			function ( string $directory ): void {
				$this->write_temp_test(
					$directory,
					'SyntheticConfigSuiteExitTest.php',
					"<?php\ndeclare(strict_types=1);\nexit( 0 );\n"
				);
				$bootstrap   = dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'bootstrap.php';
				$config_xml  = sprintf(
					"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<phpunit bootstrap=\"%s\" backupGlobals=\"false\">\n\t<testsuites>\n\t\t<testsuite name=\"Synthetic Config Suite\">\n\t\t\t<directory suffix=\"Test.php\">%s</directory>\n\t\t</testsuite>\n\t</testsuites>\n\t<extensions>\n\t\t<bootstrap class=\"RAN\\Tests\\Support\\PrematureTestRunnerExitExtension\"/>\n\t</extensions>\n</phpunit>\n",
					htmlspecialchars( $bootstrap, ENT_XML1 | ENT_QUOTES, 'UTF-8' ),
					htmlspecialchars( $directory, ENT_XML1 | ENT_QUOTES, 'UTF-8' )
				);
				$config_file = $this->write_temp_test( $directory, 'phpunit-config-suite.xml', $config_xml );
				$result      = $this->run_phpunit( array( '--do-not-cache-result' ), $config_file );

				self::assertSame( 1, $result['exit'], $result['stdout'] . "\n" . $result['stderr'] );
				self::assertStringContainsString( self::GUARD_MARKER . ' test collection', $result['stderr'] );
				self::assertStringContainsString( '(during test file loading)', $result['stderr'] );
			}
		);
	}

	public function test_fatal_and_collection_error_paths_preserve_native_behavior(): void {
		$this->with_temp_directory(
			function ( string $directory ): void {
				// Compile-time fatal error (E_COMPILE_ERROR) preserves PHP's native exit code 255 and clean STDERR.
				$fatal_file   = $this->write_temp_test(
					$directory,
					'SyntheticCompileFatalTest.php',
					self::synthetic_test_source(
						'SyntheticCompileFatalTest',
						"public function test_duplicate(): void {}\n\tpublic function test_duplicate(): void {}"
					)
				);
				$fatal_result = $this->run_phpunit( array( '--do-not-cache-result', $fatal_file ) );
				self::assertSame( 255, $fatal_result['exit'], $fatal_result['stdout'] . "\n" . $fatal_result['stderr'] );
				self::assertStringContainsString( 'Cannot redeclare SyntheticCompileFatalTest::test_duplicate()', $fatal_result['stdout'] . "\n" . $fatal_result['stderr'] );
				self::assertStringNotContainsString( self::GUARD_MARKER, $fatal_result['stderr'] );

				// A later shutdown handler calling exit(0) must not mask a fatal error into silent exit 0.
				$masked_fatal_file   = $this->write_temp_test(
					$directory,
					'SyntheticFatalWithExitZeroShutdownTest.php',
					self::synthetic_test_source(
						'SyntheticFatalWithExitZeroShutdownTest',
						'public function test_fatal_after_shutdown_handler(): void { register_shutdown_function( static function (): void { exit( 0 ); } ); require __DIR__ . "/SyntheticCompileFatalTest.php"; }'
					)
				);
				$masked_fatal_result = $this->run_phpunit( array( '--do-not-cache-result', $masked_fatal_file ) );
				self::assertSame( 255, $masked_fatal_result['exit'], $masked_fatal_result['stdout'] . "\n" . $masked_fatal_result['stderr'] );
				self::assertStringContainsString( 'Cannot redeclare SyntheticCompileFatalTest::test_duplicate()', $masked_fatal_result['stdout'] . "\n" . $masked_fatal_result['stderr'] );
				self::assertStringNotContainsString( self::GUARD_MARKER, $masked_fatal_result['stderr'] );

				// Empty test class emits PHPUnit's native runner warning and exits 1 with no guard diagnostic.
				$empty_file   = $this->write_temp_test(
					$directory,
					'SyntheticEmptyTest.php',
					self::synthetic_test_source( 'SyntheticEmptyTest', '' )
				);
				$empty_result = $this->run_phpunit( array( '--do-not-cache-result', $empty_file ) );
				self::assertSame( 1, $empty_result['exit'], $empty_result['stdout'] . "\n" . $empty_result['stderr'] );
				self::assertStringContainsString( 'No tests found in class', $empty_result['stdout'] );
				self::assertStringNotContainsString( self::GUARD_MARKER, $empty_result['stderr'] );
			}
		);

		$this->with_temp_directory(
			function ( string $directory ): void {
				$misnamed_file = $this->write_temp_test(
					$directory,
					'SyntheticMisnamedTest.php',
					self::synthetic_test_source(
						'UnrelatedClassName',
						'public function test_never_matched(): void { self::assertTrue( true ); }'
					)
				);

				// Directory / suite collection converts TestSuiteLoader mismatch into a runner warning and disarms cleanly.
				$dir_result = $this->run_phpunit( array( '--do-not-cache-result', $directory ) );
				self::assertSame( 1, $dir_result['exit'], $dir_result['stdout'] . "\n" . $dir_result['stderr'] );
				self::assertStringContainsString( 'Class SyntheticMisnamedTest cannot be found', $dir_result['stdout'] );
				self::assertStringNotContainsString( self::GUARD_MARKER, $dir_result['stderr'] );

				// Single-file CLI collection exits directly inside PHPUnit's TestSuiteBuilder before TestSuite\Loaded or Application\Finished.
				$file_result = $this->run_phpunit( array( '--do-not-cache-result', $misnamed_file ) );
				self::assertSame( 1, $file_result['exit'], $file_result['stdout'] . "\n" . $file_result['stderr'] );
				self::assertStringContainsString( 'Class SyntheticMisnamedTest cannot be found', $file_result['stdout'] );
				self::assertStringContainsString( self::GUARD_MARKER . ' test collection (during test file loading)', $file_result['stderr'] );
				self::assertStringContainsString( 'did not complete normally', $file_result['stderr'] );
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
			'version'           => array(
				'args'     => array( '--version' ),
				'exit'     => 0,
				'expected' => 'PHPUnit',
			),
			'help'              => array(
				'args'     => array( '--help' ),
				'exit'     => 0,
				'expected' => 'Usage:',
			),
			'list_suites'       => array(
				'args'     => array( '--list-suites' ),
				'exit'     => 0,
				'expected' => 'Unit Tests',
			),
			'list_groups'       => array(
				'args'     => array( '--list-groups', $target ),
				'exit'     => 0,
				'expected' => 'Available test group',
			),
			'list_tests'        => array(
				'args'     => array( '--list-tests', $target ),
				'exit'     => 0,
				'expected' => 'TestTemporaryDirectoryIsolationTest::test_this_process_uses_its_own_temporary_directory',
			),
			'list_test_files'   => array(
				'args'     => array( '--list-test-files', $target ),
				'exit'     => 0,
				'expected' => 'TestTemporaryDirectoryIsolationTest.php',
			),
			'no_match_filter'   => array(
				'args'     => array( '--do-not-cache-result', '--filter', 'does_not_exist_xyz', $target ),
				'exit'     => 0,
				'expected' => 'No tests executed!',
			),
			'invalid_flag'      => array(
				'args'     => array( '--not-a-real-flag' ),
				'exit'     => 2,
				'expected' => 'Unknown option',
			),
			'missing_path'      => array(
				'args'     => array( 'tests/DoesNotExistTest.php' ),
				'exit'     => 2,
				'expected' => 'not found',
			),
			'valid_and_missing' => array(
				'args'     => array( $target, 'tests/DoesNotExistTest.php' ),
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

		$this->with_temp_directory(
			function ( string $directory ) use ( $target ): void {
				$xml_output = $directory . DIRECTORY_SEPARATOR . 'listed-tests.xml';
				$result     = $this->run_phpunit( array( '--list-tests-xml', $xml_output, $target ) );

				self::assertSame( 0, $result['exit'], $result['stdout'] . "\n" . $result['stderr'] );
				self::assertStringContainsString( 'Wrote list of tests', $result['stdout'] );
				self::assertFileExists( $xml_output );
				self::assertStringNotContainsString( self::GUARD_MARKER, $result['stderr'] );
			}
		);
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
	private function run_phpunit( array $arguments, ?string $config_path = null ): array {
		$root        = dirname( __DIR__, 2 );
		$phpunit_bin = $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'phpunit';
		$config_path = $config_path ?? ( $root . DIRECTORY_SEPARATOR . 'phpunit.xml' );
		$command     = array_merge( array( PHP_BINARY, $phpunit_bin, '--configuration', $config_path ), $arguments );

		$stdout_file = tempnam( sys_get_temp_dir(), 'ran-phpunit-out-' );
		$stderr_file = tempnam( sys_get_temp_dir(), 'ran-phpunit-err-' );
		self::assertIsString( $stdout_file );
		self::assertIsString( $stderr_file );

		try {
			// Redirect stdout and stderr to temp files so large output on either stream cannot deadlock proc_open pipes.
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Exercise PHPUnit's real process exit code and STDERR in an isolated subprocess.
			$process = proc_open(
				$command,
				array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'file', $stdout_file, 'wb' ),
					2 => array( 'file', $stderr_file, 'wb' ),
				),
				$pipes,
				$root
			);
			self::assertIsResource( $process );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin; PHPUnit reads no input.
			fclose( $pipes[0] );
			$exit_code = proc_close( $process );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local temporary subprocess stdout capture.
			$stdout = file_get_contents( $stdout_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local temporary subprocess stderr capture.
			$stderr = file_get_contents( $stderr_file );

			self::assertIsString( $stdout );
			self::assertIsString( $stderr );

			return array(
				'exit'   => $exit_code,
				'stdout' => $stdout,
				'stderr' => $stderr,
			);
		} finally {
			if ( is_file( $stdout_file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove temporary subprocess stdout capture.
				unlink( $stdout_file );
			}
			if ( is_file( $stderr_file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove temporary subprocess stderr capture.
				unlink( $stderr_file );
			}
		}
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
