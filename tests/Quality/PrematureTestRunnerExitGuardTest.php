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
use Throwable;

/**
 * Verifies that PHPUnit fails non-zero when collection or execution stops prematurely,
 * while normal runs, separate-process tests, CLI metadata flags, and CLI/path errors stay unaffected.
 */
final class PrematureTestRunnerExitGuardTest extends TestCase {

	private const GUARD_MARKER          = 'PHPUnit stopped before finishing';
	private const FILE_LOAD_EXIT_SOURCE = "<?php\ndeclare(strict_types=1);\nexit( 0 );\n";
	private const MAX_CONCURRENCY       = 6;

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
				$invocations = array();
				foreach ( $cases as $label => $case ) {
					$file                  = $this->write_synthetic_test( $directory, $case['class'], $case['body'] );
					$invocations[ $label ] = array( 'args' => array( '--do-not-cache-result', $file ) );
				}

				$results = $this->run_phpunit_batch( $invocations );
				foreach ( $cases as $label => $case ) {
					self::assert_guard_failure( $results[ $label ], 'test execution', $case['expected'], $label );
				}
			}
		);
	}

	public function test_collection_phase_exits_in_data_provider_file_load_and_config_suite_fail_phpunit(): void {
		$provider_import = "use PHPUnit\\Framework\\Attributes\\DataProvider;\n";

		$this->with_temp_directory(
			function ( string $directory ) use ( $provider_import ): void {
				$this->with_temp_directory(
					function ( string $config_dir ) use ( $directory, $provider_import ): void {
						$provider_exit_file   = $this->write_synthetic_test(
							$directory,
							'SyntheticDataProviderExitZeroTest',
							"public static function exit_provider(): array { exit( 0 ); }\n\t#[DataProvider( 'exit_provider' )] public function test_never_runs( bool \$flag ): void { self::assertTrue( \$flag ); }",
							$provider_import
						);
						$file_load_exit_file  = $this->write_temp_test( $directory, 'SyntheticFileLoadExitZeroTest.php', self::FILE_LOAD_EXIT_SOURCE );
						$normal_provider_file = $this->write_synthetic_test(
							$directory,
							'AaaNormalDataProviderTest',
							"public static function passing_provider(): array { return array( 'ok' => array( true ) ); }\n\t#[DataProvider( 'passing_provider' )] public function test_ok( bool \$flag ): void { self::assertTrue( \$flag ); }",
							$provider_import
						);
						$subsequent_exit_file = $this->write_temp_test( $directory, 'ZzzSubsequentFileLoadExitTest.php', self::FILE_LOAD_EXIT_SOURCE );

						// Verify the no-CLI-argument configuration-suite route (matching composer test).
						$this->write_temp_test( $config_dir, 'SyntheticConfigSuiteExitTest.php', self::FILE_LOAD_EXIT_SOURCE );
						$bootstrap   = dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'bootstrap.php';
						$config_xml  = sprintf(
							"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<phpunit bootstrap=\"%s\" backupGlobals=\"false\">\n\t<testsuites>\n\t\t<testsuite name=\"Synthetic Config Suite\">\n\t\t\t<directory suffix=\"Test.php\">%s</directory>\n\t\t</testsuite>\n\t</testsuites>\n\t<extensions>\n\t\t<bootstrap class=\"RAN\\Tests\\Support\\PrematureTestRunnerExitExtension\"/>\n\t</extensions>\n</phpunit>\n",
							htmlspecialchars( $bootstrap, ENT_XML1 | ENT_QUOTES, 'UTF-8' ),
							htmlspecialchars( $config_dir, ENT_XML1 | ENT_QUOTES, 'UTF-8' )
						);
						$config_file = $this->write_temp_test( $config_dir, 'phpunit-config-suite.xml', $config_xml );

						$results = $this->run_phpunit_batch(
							array(
								'data_provider_exit_zero' => array( 'args' => array( '--do-not-cache-result', $provider_exit_file ) ),
								'file_load_exit_zero'     => array( 'args' => array( '--do-not-cache-result', $file_load_exit_file ) ),
								'cleared_provider'        => array( 'args' => array( '--do-not-cache-result', $normal_provider_file, $subsequent_exit_file ) ),
								'config_suite'            => array(
									'args'   => array( '--do-not-cache-result' ),
									'config' => $config_file,
								),
							)
						);

						self::assert_guard_failure( $results['data_provider_exit_zero'], 'test collection', '(active data provider: SyntheticDataProviderExitZeroTest::exit_provider)', 'data_provider_exit_zero' );
						self::assert_guard_failure( $results['file_load_exit_zero'], 'test collection', '(during test file loading)', 'file_load_exit_zero' );
						// A finished data provider must clear its label so a subsequent file-load exit does not blame it.
						self::assert_guard_failure( $results['cleared_provider'], 'test collection', '(during test file loading)', 'cleared_provider' );
						self::assertStringNotContainsString( 'passing_provider', $results['cleared_provider']['stderr'] );
						self::assert_guard_failure( $results['config_suite'], 'test collection', '(during test file loading)', 'config_suite' );
					}
				);
			}
		);
	}

	public function test_fatal_and_collection_error_paths_preserve_native_behavior(): void {
		$this->with_temp_directory(
			function ( string $directory ): void {
				$this->with_temp_directory(
					function ( string $misnamed_dir ) use ( $directory ): void {
						$fatal_file        = $this->write_synthetic_test(
							$directory,
							'SyntheticCompileFatalTest',
							"public function test_duplicate(): void {}\n\tpublic function test_duplicate(): void {}"
						);
						$masked_fatal_file = $this->write_synthetic_test(
							$directory,
							'SyntheticFatalWithExitZeroShutdownTest',
							'public function test_fatal_after_shutdown_handler(): void { register_shutdown_function( static function (): void { exit( 0 ); } ); require __DIR__ . "/SyntheticCompileFatalTest.php"; }'
						);
						$empty_file        = $this->write_synthetic_test( $directory, 'SyntheticEmptyTest', '' );
						$misnamed_file     = $this->write_temp_test(
							$misnamed_dir,
							'SyntheticMisnamedTest.php',
							self::synthetic_test_source( 'UnrelatedClassName', 'public function test_never_matched(): void { self::assertTrue( true ); }' )
						);

						$results = $this->run_phpunit_batch(
							array(
								'compile_fatal' => array( 'args' => array( '--do-not-cache-result', $fatal_file ) ),
								'masked_fatal'  => array( 'args' => array( '--do-not-cache-result', $masked_fatal_file ) ),
								'empty_class'   => array( 'args' => array( '--do-not-cache-result', $empty_file ) ),
								'misnamed_dir'  => array( 'args' => array( '--do-not-cache-result', $misnamed_dir ) ),
								'misnamed_file' => array( 'args' => array( '--do-not-cache-result', $misnamed_file ) ),
							)
						);

						// Compile-time fatal errors (E_COMPILE_ERROR) preserve PHP's native exit 255 even when a later shutdown handler calls exit(0).
						foreach ( array( 'compile_fatal', 'masked_fatal' ) as $label ) {
							$result = $results[ $label ];
							self::assertSame( 255, $result['exit'], self::format_output( $result, $label ) );
							self::assertStringContainsString( 'Cannot redeclare SyntheticCompileFatalTest::test_duplicate()', $result['stdout'] . "\n" . $result['stderr'], $label );
							self::assertStringNotContainsString( self::GUARD_MARKER, $result['stderr'], $label );
						}

						// Empty test classes and directory-scanned TestSuiteLoader mismatches disarm cleanly with native exit 1.
						self::assert_clean_stderr( $results['empty_class'], 1, 'No tests found in class', 'empty_class' );
						self::assert_clean_stderr( $results['misnamed_dir'], 1, 'Class SyntheticMisnamedTest cannot be found', 'misnamed_dir' );

						// Single-file CLI collection exits directly inside PHPUnit's TestSuiteBuilder before TestSuite\Loaded or Application\Finished.
						self::assertSame( 1, $results['misnamed_file']['exit'], self::format_output( $results['misnamed_file'], 'misnamed_file' ) );
						self::assertStringContainsString( 'Class SyntheticMisnamedTest cannot be found', $results['misnamed_file']['stdout'] );
						self::assertStringContainsString( self::GUARD_MARKER . ' test collection (during test file loading)', $results['misnamed_file']['stderr'] );
						self::assertStringContainsString( 'did not complete normally', $results['misnamed_file']['stderr'] );
					}
				);
			}
		);
	}

	public function test_normal_passing_test_exits_zero_without_guard_diagnostic(): void {
		$this->with_temp_directory(
			function ( string $directory ): void {
				$file    = $this->write_synthetic_test( $directory, 'SyntheticNormalPassTest', 'public function test_passes_cleanly(): void { self::assertTrue( true ); }' );
				$results = $this->run_phpunit_batch( array( 'normal_pass' => array( 'args' => array( '--do-not-cache-result', $file ) ) ) );

				self::assert_clean_stderr( $results['normal_pass'], 0, 'OK (1 test, 1 assertion)', 'normal_pass' );
			}
		);
	}

	public function test_cli_metadata_and_error_invocations_preserve_exit_codes_and_clean_stderr(): void {
		$target = dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'Quality' . DIRECTORY_SEPARATOR . 'TestTemporaryDirectoryIsolationTest.php';

		$this->with_temp_directory(
			function ( string $directory ) use ( $target ): void {
				$xml_output = $directory . DIRECTORY_SEPARATOR . 'listed-tests.xml';
				$cases      = array(
					'version'           => array( array( '--version' ), 0, 'PHPUnit' ),
					'help'              => array( array( '--help' ), 0, 'Usage:' ),
					'list_suites'       => array( array( '--list-suites' ), 0, 'Unit Tests' ),
					'list_groups'       => array( array( '--list-groups', $target ), 0, 'Available test group' ),
					'list_tests'        => array( array( '--list-tests', $target ), 0, 'TestTemporaryDirectoryIsolationTest::test_this_process_uses_its_own_temporary_directory' ),
					'list_test_files'   => array( array( '--list-test-files', $target ), 0, 'TestTemporaryDirectoryIsolationTest.php' ),
					'list_tests_xml'    => array( array( '--list-tests-xml', $xml_output, $target ), 0, 'Wrote list of tests' ),
					'no_match_filter'   => array( array( '--do-not-cache-result', '--filter', 'does_not_exist_xyz', $target ), 0, 'No tests executed!' ),
					'invalid_flag'      => array( array( '--not-a-real-flag' ), 2, 'Unknown option' ),
					'missing_path'      => array( array( 'tests/DoesNotExistTest.php' ), 2, 'not found' ),
					'valid_and_missing' => array( array( $target, 'tests/DoesNotExistTest.php' ), 2, 'not found' ),
				);

				$invocations = array();
				foreach ( $cases as $label => $case ) {
					$invocations[ $label ] = array( 'args' => $case[0] );
				}

				$results = $this->run_phpunit_batch( $invocations );
				foreach ( $cases as $label => list( , $expected_exit, $expected_stdout ) ) {
					self::assert_clean_stderr( $results[ $label ], $expected_exit, $expected_stdout, $label );
				}
				self::assertFileExists( $xml_output );
			}
		);
	}

	public function test_separate_process_tests_pass_and_fail_cleanly(): void {
		$import = "use PHPUnit\\Framework\\Attributes\\RunInSeparateProcess;\n";

		$this->with_temp_directory(
			function ( string $directory ) use ( $import ): void {
				$pass_file = $this->write_synthetic_test( $directory, 'SyntheticSeparateProcessPassTest', '#[RunInSeparateProcess] public function test_separate_process_passes(): void { self::assertTrue( true ); }', $import );
				$exit_file = $this->write_synthetic_test( $directory, 'SyntheticSeparateProcessExitTest', '#[RunInSeparateProcess] public function test_separate_process_exits_early(): void { exit( 0 ); }', $import );
				$results   = $this->run_phpunit_batch(
					array(
						'pass' => array( 'args' => array( '--do-not-cache-result', $pass_file ) ),
						'exit' => array( 'args' => array( '--do-not-cache-result', $exit_file ) ),
					)
				);

				self::assert_clean_stderr( $results['pass'], 0, 'OK (1 test, 1 assertion)', 'pass' );
				self::assertNotSame( 0, $results['exit']['exit'], self::format_output( $results['exit'], 'exit' ) );
				self::assertStringContainsString( 'ERRORS!', $results['exit']['stdout'] );
				self::assertStringNotContainsString( self::GUARD_MARKER, $results['exit']['stderr'] );
			}
		);
	}

	private static function synthetic_test_source( string $class_name, string $body, string $imports = '' ): string {
		return "<?php\ndeclare(strict_types=1);\n{$imports}use PHPUnit\\Framework\\TestCase;\nfinal class {$class_name} extends TestCase {\n\t{$body}\n}\n";
	}

	/**
	 * @param array{exit: int, stdout: string, stderr: string} $result
	 */
	private static function format_output( array $result, string $label ): string {
		return $label . ': ' . $result['stdout'] . "\n" . $result['stderr'];
	}

	/**
	 * @param array{exit: int, stdout: string, stderr: string} $result
	 */
	private static function assert_guard_failure( array $result, string $phase, string $expected_detail, string $label ): void {
		self::assertSame( 1, $result['exit'], self::format_output( $result, $label ) );
		self::assertStringContainsString( self::GUARD_MARKER . ' ' . $phase, $result['stderr'], $label );
		self::assertStringContainsString( $expected_detail, $result['stderr'], $label );
	}

	/**
	 * @param array{exit: int, stdout: string, stderr: string} $result
	 */
	private static function assert_clean_stderr( array $result, int $expected_exit, string $expected_stdout, string $label ): void {
		self::assertSame( $expected_exit, $result['exit'], self::format_output( $result, $label ) );
		self::assertStringContainsString( $expected_stdout, $result['stdout'], $label );
		self::assertStringNotContainsString( self::GUARD_MARKER, $result['stderr'], $label );
	}

	/**
	 * Runs PHPUnit subprocess invocations in bounded concurrent batches using per-process temp files.
	 *
	 * Redirects STDOUT and STDERR to unique temp files (never pipes) and closes STDIN immediately so
	 * concurrent runs cannot deadlock on pipe buffers and remain portable across Unix and Windows.
	 *
	 * @param array<string, array{args: list<string>, config?: ?string}> $invocations
	 * @return array<string, array{exit: int, stdout: string, stderr: string}>
	 */
	private function run_phpunit_batch( array $invocations ): array {
		$root           = dirname( __DIR__, 2 );
		$phpunit_bin    = $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'phpunit';
		$default_config = $root . DIRECTORY_SEPARATOR . 'phpunit.xml';
		$results        = array();

		foreach ( array_chunk( $invocations, self::MAX_CONCURRENCY, true ) as $batch ) {
			/** @var array<string, array{process: resource, stdout_file: string, stderr_file: string}> $running */
			$running = array();
			/** @var list<string> $cleanup_files */
			$cleanup_files = array();
			$failure       = null;

			try {
				foreach ( $batch as $label => $invocation ) {
					$stdout_file = tempnam( sys_get_temp_dir(), 'ran-phpunit-out-' );
					self::assertIsString( $stdout_file );
					$cleanup_files[] = $stdout_file;

					$stderr_file = tempnam( sys_get_temp_dir(), 'ran-phpunit-err-' );
					self::assertIsString( $stderr_file );
					$cleanup_files[] = $stderr_file;

					$config_path = $invocation['config'] ?? $default_config;
					$command     = array_merge( array( PHP_BINARY, $phpunit_bin, '--configuration', $config_path ), $invocation['args'] );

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

					$running[ $label ] = array(
						'process'     => $process,
						'stdout_file' => $stdout_file,
						'stderr_file' => $stderr_file,
					);

					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin; PHPUnit reads no input.
					self::assertTrue( fclose( $pipes[0] ) );
				}

				foreach ( $running as $label => $entry ) {
					unset( $running[ $label ] );
					$results[ $label ] = array(
						'exit'   => proc_close( $entry['process'] ),
						'stdout' => $this->read_file( $entry['stdout_file'] ),
						'stderr' => $this->read_file( $entry['stderr_file'] ),
					);
				}
			} catch ( Throwable $caught ) {
				$failure = $caught;
				throw $caught;
			} finally {
				foreach ( $running as $entry ) {
					proc_close( $entry['process'] );
				}
				foreach ( $cleanup_files as $path ) {
					$unlinked = $this->unlink_file( $path );
					if ( null === $failure ) {
						self::assertTrue( $unlinked );
					}
				}
			}
		}

		return $results;
	}

	private function read_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local temporary subprocess output capture.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents );

		return $contents;
	}

	private function unlink_file( string $path ): bool {
		if ( ! is_link( $path ) && is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove a disposable file created by this test.
			return unlink( $path );
		}

		return true;
	}

	/**
	 * @param Closure(string): void $callback
	 */
	private function with_temp_directory( Closure $callback ): void {
		$directory = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'ran-exit-guard-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated temporary directory for synthetic PHPUnit fixtures.
		self::assertTrue( mkdir( $directory, 0700, true ) );
		$failure = null;
		try {
			$callback( $directory );
		} catch ( Throwable $caught ) {
			$failure = $caught;
			throw $caught;
		} finally {
			if ( is_dir( $directory ) && ! is_link( $directory ) ) {
				$entries = scandir( $directory );
				if ( is_array( $entries ) ) {
					foreach ( $entries as $entry ) {
						if ( '.' !== $entry && '..' !== $entry ) {
							$unlinked = $this->unlink_file( $directory . DIRECTORY_SEPARATOR . $entry );
							if ( null === $failure ) {
								self::assertTrue( $unlinked );
							}
						}
					}
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the now-empty isolated fixture directory.
				$removed = rmdir( $directory );
				if ( null === $failure ) {
					self::assertIsArray( $entries );
					self::assertTrue( $removed );
				}
			}
		}
	}

	private function write_synthetic_test( string $directory, string $class_name, string $body, string $imports = '' ): string {
		return $this->write_temp_test( $directory, $class_name . '.php', self::synthetic_test_source( $class_name, $body, $imports ) );
	}

	private function write_temp_test( string $directory, string $filename, string $source ): string {
		$path = $directory . DIRECTORY_SEPARATOR . $filename;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write a synthetic PHPUnit test fixture into the isolated temp directory.
		self::assertSame( strlen( $source ), file_put_contents( $path, $source ) );

		return $path;
	}
}
