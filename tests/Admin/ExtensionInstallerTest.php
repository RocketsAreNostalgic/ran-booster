<?php
/**
 * Unit tests for first-party ExtensionInstaller execution, failure logging, and lock invariants.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionInstaller;
use RAN\PackageArtifactLimit;
use RAN\Tests\Support\{AssertsMarkupStrings, ExtensionInstallerTestHarness, FakeExtensionExecutor, FakeExtensionLock};
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use ZipArchive;

/** Exercises ExtensionInstaller download, redirect, preflight, lock, temp-archive, and logging invariants. */
final class ExtensionInstallerTest extends TestCase {
	use AssertsMarkupStrings;
	use ExtensionInstallerTestHarness;

	private string $zip;
	private string $base_download;
	private string $base_sha256;
	/** @var array<string, string|bool> */
	private array $entry;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$this->set_up_extension_installer_harness();
		$this->zip = $this->directory . '/fixture.zip';
		$zip       = new ZipArchive();
		self::assertTrue( $zip->open( $this->zip, ZipArchive::CREATE ) );
		self::assertTrue( $zip->addFromString( 'example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: 1.2.3\n*/\n" ) );
		self::assertTrue( $zip->close() );
		$this->base_download = $this->read_bytes( $this->zip );
		$sha256              = hash_file( 'sha256', $this->zip );
		self::assertIsString( $sha256 );
		$this->base_sha256                              = $sha256;
		$GLOBALS['ran_booster_extension_test_download'] = $this->base_download;
		$this->entry                                    = self::extension_catalogue_entry( $this->base_sha256 );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$this->tear_down_extension_installer_harness();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_configured_ceiling_refuses_oversized_download_and_installs_exact_bytes(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES );

		// Download over configured ceiling is refused before lock or install.
		$oversized = $this->directory . '/oversized.zip';
		self::assertTrue( copy( $this->zip, $oversized ) );
		$zip = new ZipArchive();
		self::assertTrue( $zip->open( $oversized ) );
		self::assertTrue( $zip->addFromString( 'example/assets/data.txt', str_repeat( 'a', PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES ) ) );
		self::assertTrue( $zip->setCompressionName( 'example/assets/data.txt', ZipArchive::CM_STORE ) );
		self::assertTrue( $zip->close() );
		$download                                       = $this->read_bytes( $oversized );
		$GLOBALS['ran_booster_extension_test_download'] = $download;
		$this->entry['asset_sha256']                    = (string) hash_file( 'sha256', $oversized );

		self::assertGreaterThan( PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES, strlen( $download ), 'oversized download' );
		$this->assert_download_failed( 'oversized download' );
		self::assertSame( PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES + 1, $GLOBALS['ran_booster_extension_test_limit'], 'oversized download' );

		// Exact-bytes download within ceiling installs inactive and cleans temp.
		$this->reset_case();
		$this->assert_installed_cleanly( array( (string) $this->entry['asset_url'] ), 'valid install' );
		self::assertSame( 1, $this->lock->acquires, 'valid install' );
		self::assertSame( array( 'ran-booster', 'ran-booster' ), $GLOBALS['ran_booster_package_mutation_guard_contexts'], 'valid install' );
		self::assertFileExists( WP_PLUGIN_DIR . '/example/example.php' );
		self::assertSame( PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES + 1, $GLOBALS['ran_booster_extension_test_limit'], 'valid install' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_download_redirects_and_transport_errors_fail_closed_and_allow_one_https_hop(): void {
		foreach ( self::download_redirect_refusal_cases() as $label => $case ) {
			$this->reset_case();
			[ $initial_url, $responses, $expected_urls, $expected_event, $expected_status, $forbidden_canary ] = $case;
			if ( null !== $initial_url ) {
				$this->entry['asset_url'] = $initial_url;
			}
			$GLOBALS['ran_booster_extension_test_responses'] = $responses;
			$expected_request_urls                           = array_map(
				fn ( string $url ): string => '__INITIAL__' === $url ? (string) $this->entry['asset_url'] : $url,
				$expected_urls
			);
			$needles = null !== $expected_event ? array( '"step":"download"', '"event":"' . $expected_event . '"' ) : array();
			if ( null !== $expected_event && null !== $expected_status ) {
				$needles[] = '"http_status":' . $expected_status;
				$needles[] = '"reason":"redirect_blocked"';
			}

			$this->assert_download_failed( $label, $needles, '' !== $forbidden_canary ? array( $forbidden_canary ) : array() );
			self::assertSame( $expected_request_urls, array_column( $this->recorded_requests(), 'url' ), $label );
		}

		// Tampered direct download fails before lock/mutation and cleans temp.
		$this->reset_case();
		$GLOBALS['ran_booster_extension_test_download'] = 'modified';
		$this->assert_download_failed( 'tampered download' );

		// WP_Error transport failure logs classified reason without leaking URL or query token.
		$this->reset_case();
		$GLOBALS['ran_booster_extension_test_wp_error'] = new class() {
			public function get_error_code(): string {
				return 'http_request_failed';
			}
			public function get_error_message(): string {
				return 'cURL error 28: Operation timed out after 60000 ms for https://github.com/owner/repo?token=secret-ext-canary';
			}
		};
		$this->assert_download_failed(
			'wp_error download',
			array( '"step":"download"', '"reason":"http_timeout"', '"source_code":"wp_http.http_request_failed"', '"exception_class":"RuntimeException"' ),
			array( 'secret-ext-canary', 'github.com' )
		);

		// Non-200 HTTP status logs status and derived reason.
		$this->reset_case();
		$GLOBALS['ran_booster_extension_test_status'] = 500;
		$this->assert_download_failed( 'http 500 download', array( '"step":"download"', '"http_status":500', '"reason":"http_5xx"', '"exception_code":"500"' ) );

		// Single HTTPS redirect succeeds and preserves SHA-256 verification.
		$this->reset_case();
		$redirect_target                                 = 'https://release-assets.githubusercontent.com/assets/example-1.2.3.zip';
		$GLOBALS['ran_booster_extension_test_responses'] = array(
			self::response( 302, array( 'Location' => $redirect_target ), 'redirect' ),
			self::response( 200, array(), $this->base_download ),
		);
		$this->assert_installed_cleanly( array( (string) $this->entry['asset_url'], $redirect_target ), 'single https redirect' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_valid_zip_with_mismatched_sha256_fails_before_mutation_and_cleans_temp(): void {
		$this->executor->install                       = true;
		$GLOBALS['ran_booster_extension_test_plugins'] = array( 'example/example.php' => array( 'Version' => '1.2.3' ) );
		$this->entry['asset_sha256']                   = str_repeat( '0', 64 );

		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
		self::assertDirectoryDoesNotExist( WP_PLUGIN_DIR . '/example' );
		self::assertSame( array(), $this->temp_files() );
		self::assertSame(
			array( self::expected_log( 'failed', '"step":"temporary_archive","event":"digest_mismatch","exception_class":"RAN\\\\UpdaterSupport\\\\V1\\\\TemporaryArchiveException","exception_code":"0"' ) ),
			$this->captured_log_lines()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_catalogue_preflight_and_destination_guards_prevent_mutation(): void {
		// Unknown, incompatible, and malformed plugin identifiers never download.
		self::assertSame( 'failed', $this->installer()->install( 'unknown' ), 'unknown extension id' );
		$this->entry['compatible'] = false;
		self::assertSame( 'incompatible', $this->installer()->install( 'example' ), 'incompatible extension' );
		self::assertArrayNotHasKey( 'ran_booster_extension_test_url', $GLOBALS, 'unknown/incompatible' );

		foreach ( array( 'example.php', 'example/sub/example.php', 'con/example.php' ) as $invalid_plugin ) {
			$this->reset_case();
			$this->entry['plugin'] = $invalid_plugin;
			self::assertSame( 'failed', $this->installer()->install( 'example' ), $invalid_plugin );
			self::assertArrayNotHasKey( 'ran_booster_extension_test_url', $GLOBALS, $invalid_plugin );
		}

		// Guard refusal before download and inside lock stop mutation and log codes only.
		$this->reset_case();
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$this->assert_preflight_refused( 0, array( 'ran-booster' ), 'preflight before download' );
		self::assertArrayNotHasKey( 'ran_booster_extension_test_url', $GLOBALS, 'preflight before download' );

		$this->reset_case();
		$this->lock->disallow_file_mods_on_acquire = true;
		$this->assert_preflight_refused( 1, array( 'ran-booster', 'ran-booster' ), 'preflight inside lock' );

		// Existing unmanaged directory and symlink destination are not overwritten.
		$this->reset_case();
		$destination = WP_PLUGIN_DIR . '/example';
		$this->make_dir( $destination );
		$this->write_file( $destination . '/keep.php', 'keep' );
		self::assertSame( 'already_installed', $this->installer()->install( 'example' ), 'existing unmanaged directory' );
		self::assertSame( 0, $this->executor->calls, 'existing unmanaged directory' );
		self::assertSame( 'keep', $this->read_bytes( $destination . '/keep.php' ), 'existing unmanaged directory' );
		self::assertSame( array(), $this->temp_files(), 'existing unmanaged directory' );
		$this->remove_file( $destination . '/keep.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean unmanaged fixture before symlink case.
		rmdir( $destination );

		$this->reset_case();
		symlink( $this->directory . '/missing', $destination );
		self::assertSame( 'already_installed', $this->installer()->install( 'example' ), 'symlink destination' );
		self::assertSame( 0, $this->executor->calls, 'symlink destination' );
		self::assertTrue( is_link( $destination ), 'symlink destination' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_temp_archive_and_execution_failures_report_uncertain_with_screened_logs(): void {
		// Executor exception reports uncertain and cleans temp.
		$this->executor->throws = true;
		$this->assert_uncertain( 1, '"step":"execute","exception_class":"RuntimeException","exception_code":"0"', 'executor throws' );
		self::assertSame( array(), $this->temp_files(), 'executor throws' );

		// Execution failure result logs closed branch reason and screens unsafe detail.
		$this->reset_case();
		$this->executor->result = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, 'incompatible_archive' );
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ), 'execution failure safe detail' );
		$this->executor->result = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_REFUSED, 'Authorization: Bearer secret-detail-canary' );
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ), 'execution failure screened detail' );
		$lines = $this->captured_log_lines();
		self::assertCount( 2, $lines, 'execution failure results' );
		self::assert_contains_all( $lines[0], array( '"step":"execute"', '"branch_reason":"core_wordpress_failed"', '"source_code":"incompatible_archive"' ), 'execution failure safe detail' );
		self::assertStringContainsString( '"branch_reason":"core_wordpress_refused"', $lines[1], 'execution failure screened detail' );
		self::assert_omits_all( $lines[1], array( 'source_code', 'secret-detail-canary' ), 'execution failure screened detail' );

		// Changed temp identity is not deleted or reported as success.
		$this->reset_case();
		$GLOBALS['ran_booster_extension_test_replace_file'] = true;
		$this->assert_uncertain( 0, '"step":"temporary_archive","event":"archive_identity_changed","exception_class":"RAN\\\\UpdaterSupport\\\\V1\\\\TemporaryArchiveException","exception_code":"0"', 'changed temp identity' );
		$allocated = $this->allocated_temp_path();
		self::assertSame( array( $allocated, $allocated . '.original' ), $this->temp_files(), 'changed temp identity' );

		// Cleanup failure after non-attempted outcome reports uncertain and preserves foreign inode.
		$this->reset_case();
		$this->make_dir( WP_PLUGIN_DIR . '/example' );
		$swapped                = null;
		$this->lock->on_acquire = function () use ( &$swapped ): void {
			$paths = $GLOBALS['ran_booster_extension_test_temp_paths'] ?? array();
			if ( is_array( $paths ) && 1 === count( $paths ) && is_string( $paths[0] ) ) {
				$swapped = $paths[0];
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Simulate a post-verification temp-file swap before cleanup runs.
				rename( $swapped, $swapped . '.original' );
				$this->write_file( $swapped, 'foreign' );
			}
		};
		$this->assert_uncertain( 0, '"step":"temporary_archive","event":"cleanup_failed","exception_class":"RAN\\\\UpdaterSupport\\\\V1\\\\TemporaryArchiveException","exception_code":"0"', 'cleanup failure' );
		$allocated = $this->allocated_temp_path();
		self::assertSame( $allocated, $swapped, 'cleanup failure' );
		self::assertSame( array( $allocated, $allocated . '.original' ), $this->temp_files(), 'cleanup failure' );
	}

	/** @param list<string> $expected_urls */
	private function assert_installed_cleanly( array $expected_urls, string $label ): void {
		$this->executor->install                       = true;
		$GLOBALS['ran_booster_extension_test_plugins'] = array( 'example/example.php' => array( 'Version' => '1.2.3' ) );
		self::assertSame( 'installed', $this->installer()->install( 'example' ), $label );
		self::assertSame( 1, $this->executor->calls, $label );
		self::assertSame( array(), $this->captured_log_lines(), $label );
		self::assertSame( array(), $this->temp_files(), $label );
		$requests = $this->recorded_requests();
		self::assertSame( $expected_urls, array_column( $requests, 'url' ), $label );
		foreach ( $requests as $index => $request ) {
			self::assertSame( 0, $request['args']['redirection'] ?? null, $label . ' #' . $index );
			self::assertTrue( $request['args']['reject_unsafe_urls'] ?? false, $label . ' #' . $index );
		}
	}

	/**
	 * @param list<string> $log_needles
	 * @param list<string> $omitted
	 */
	private function assert_download_failed( string $label, array $log_needles = array(), array $omitted = array() ): void {
		self::assertSame( 'failed', $this->installer()->install( 'example' ), $label );
		self::assertSame( 0, $this->lock->acquires, $label );
		self::assertSame( 0, $this->executor->calls, $label );
		self::assertSame( array(), $this->temp_files(), $label );
		if ( array() !== $log_needles ) {
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines, $label );
			self::assert_contains_all( $lines[0], $log_needles, $label );
			self::assert_omits_all( $lines[0], $omitted, $label );
		}
	}

	/** @param list<string> $expected_contexts */
	private function assert_preflight_refused( int $expected_acquires, array $expected_contexts, string $label ): void {
		self::assertSame( 'failed', $this->installer()->install( 'example' ), $label );
		self::assertSame( $expected_acquires, $this->lock->acquires, $label );
		self::assertSame( 0, $this->executor->calls, $label );
		self::assertSame( $expected_contexts, $GLOBALS['ran_booster_package_mutation_guard_contexts'], $label );
		self::assertSame( array(), $this->temp_files(), $label );
		$lines = $this->captured_log_lines();
		self::assertCount( 2, $lines, $label );
		self::assertSame( self::expected_log( 'failed', '"step":"preflight","exception_class":"RAN\\\\Deployment\\\\DeploymentCheckFailure","exception_code":"0"' ), $lines[1], $label );
	}

	private function assert_uncertain( int $expected_calls, string $fields, string $label ): void {
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ), $label );
		self::assertSame( $expected_calls, $this->executor->calls, $label );
		self::assertSame( array( self::expected_log( 'uncertain', $fields ) ), $this->captured_log_lines(), $label );
	}

	private static function expected_log( string $outcome, string $fields ): string {
		return '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"' . $outcome . '","package_slug":"example",' . $fields . '}';
	}

	/** @return array<string, array{?string, list<array{code: int, headers?: array<string, string|list<string>>, body?: string}>, list<string>, ?string, ?int, string}> */
	private static function download_redirect_refusal_cases(): array {
		$ok      = self::response( 200, array(), 'tampered-bytes' );
		$invalid = static fn ( int $code, array $headers, string $canary ): array => array( null, array( self::response( $code, $headers ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', $code, $canary );
		return array(
			'non-https initial url'                 => array( 'http://insecure.example.test/example.zip', array(), array(), 'invalid_asset_url', null, 'insecure.example.test' ),
			'tampered payload after valid redirect' => array( null, array( self::response( 302, array( 'Location' => 'https://release-assets.githubusercontent.com/assets/example-1.2.3.zip' ) ), $ok ), array( '__INITIAL__', 'https://release-assets.githubusercontent.com/assets/example-1.2.3.zip' ), null, null, '' ),
			'http downgrade 302'                    => $invalid( 302, array( 'location' => 'http://downgrade.example.test/example.zip' ), 'downgrade.example.test' ),
			'http downgrade 301'                    => $invalid( 301, array( 'Location' => 'http://permanent-downgrade.example.test/example.zip' ), 'permanent-downgrade.example.test' ),
			'non-http scheme 303'                   => $invalid( 303, array( 'location' => 'ftp://ftp.example.test/example.zip' ), 'ftp.example.test' ),
			'relative location 307'                 => $invalid( 307, array( 'location' => '/releases/download/example.zip' ), 'releases/download' ),
			'userinfo in location 308'              => $invalid( 308, array( 'location' => 'https://user:secret@userinfo.example.test/example.zip' ), 'userinfo.example.test' ),
			'fragment in location'                  => $invalid( 302, array( 'location' => 'https://fragment.example.test/example.zip#frag' ), 'fragment.example.test' ),
			'missing host'                          => $invalid( 302, array( 'location' => 'https:///example.zip' ), 'example.zip' ),
			'missing location header'               => $invalid( 302, array(), '' ),
			'empty location header'                 => $invalid( 302, array( 'location' => '' ), '' ),
			'duplicate location headers'            => $invalid( 302, array( 'location' => array( 'https://first.example.test/a.zip', 'https://second.example.test/b.zip' ) ), 'first.example.test' ),
			'exceeds 1 redirect hop limit'          => array(
				null,
				array(
					self::response( 302, array( 'location' => 'https://hop-one.example.test/example.zip' ) ),
					self::response( 307, array( 'location' => 'https://hop-two.example.test/example.zip' ) ),
					$ok,
				),
				array( '__INITIAL__', 'https://hop-one.example.test/example.zip' ),
				'archive_redirect_limit',
				307,
				'hop-two.example.test',
			),
		);
	}

	/**
	 * @param array<string, string|list<string>> $headers
	 * @return array{code: int, headers: array<string, string|list<string>>, body?: string}
	 */
	private static function response( int $code, array $headers = array(), ?string $body = null ): array {
		return array(
			'code'    => $code,
			'headers' => $headers,
		) + ( null !== $body ? array( 'body' => $body ) : array() );
	}

	private function reset_case(): void {
		foreach ( $this->temp_files() as $path ) {
			$this->remove_file( $path );
		}
		unset( $GLOBALS['ran_booster_extension_test_status'], $GLOBALS['ran_booster_extension_test_wp_error'], $GLOBALS['ran_booster_extension_test_requests'], $GLOBALS['ran_booster_extension_test_responses'], $GLOBALS['ran_booster_extension_test_url'], $GLOBALS['ran_booster_extension_test_limit'], $GLOBALS['ran_booster_extension_test_replace_file'], $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
		$GLOBALS['ran_booster_extension_test_download']         = $this->base_download;
		$GLOBALS['ran_booster_extension_test_plugins']          = array();
		$GLOBALS['ran_booster_extension_test_temp_paths']       = array();
		$GLOBALS['ran_booster_package_mutation_guard_contexts'] = array();
		$this->entry    = self::extension_catalogue_entry( $this->base_sha256 );
		$this->lock     = new FakeExtensionLock();
		$this->executor = new FakeExtensionExecutor();
		$this->stop_log_capture();
		$this->start_log_capture();
	}

	private function installer(): ExtensionInstaller {
		return new ExtensionInstaller( $this->lock, $this->executor, fn (): array => array( $this->entry ) );
	}

	private function allocated_temp_path(): string {
		$paths = $GLOBALS['ran_booster_extension_test_temp_paths'] ?? null;
		self::assertIsArray( $paths );
		self::assertCount( 1, $paths );
		self::assertIsString( $paths[0] );

		return $paths[0];
	}

	/** @return list<array{url: string, args: array<string, mixed>}> */
	private function recorded_requests(): array {
		$requests = $GLOBALS['ran_booster_extension_test_requests'] ?? array();
		self::assertIsArray( $requests );
		$typed = array();
		foreach ( $requests as $request ) {
			self::assertIsArray( $request );
			self::assertIsString( $request['url'] ?? null );
			self::assertIsArray( $request['args'] ?? null );
			$typed[] = array(
				'url'  => $request['url'],
				'args' => $request['args'],
			);
		}
		return $typed;
	}

	private function read_bytes( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local test fixture bytes.
		$bytes = file_get_contents( $path );
		self::assertIsString( $bytes );
		return $bytes;
	}

	private function make_dir( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture directory setup.
		mkdir( $path );
	}

	private function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only fixture file setup.
		file_put_contents( $path, $contents );
	}

	private function remove_file( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture cleanup.
		unlink( $path );
	}
}
