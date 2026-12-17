<?php
/**
 * Unit tests for first-party ExtensionInstaller execution, failure logging, and lock invariants.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionInstaller;
use RAN\PackageArtifactLimit;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use ZipArchive;


#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ExtensionInstallerTest extends TestCase {
	use CapturesBoosterLog;

	private string $directory;
	private string $temp_directory;
	private string $zip;
	/** @var array<string, string|bool> */
	private array $entry;
	private FakeExtensionLock $lock;
	private FakeExtensionExecutor $executor;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		require_once __DIR__ . '/ExtensionInstallerWordPressFunctions.php';
		$this->start_log_capture();
		$this->directory      = sys_get_temp_dir() . '/ran-ext-installer-test-' . bin2hex( random_bytes( 8 ) );
		$this->temp_directory = $this->directory . '/tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( $this->directory, 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( $this->temp_directory, 0700 );
		define( 'WP_PLUGIN_DIR', $this->directory );
		$this->zip = $this->directory . '/fixture.zip';
		$zip       = new ZipArchive();
		self::assertTrue( $zip->open( $this->zip, ZipArchive::CREATE ) );
		self::assertTrue( $zip->addFromString( 'example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: 1.2.3\n*/\n" ) );
		self::assertTrue( $zip->close() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test-only fixture custody and cleanup.
		$GLOBALS['ran_booster_extension_test_download']         = file_get_contents( $this->zip );
		$GLOBALS['ran_booster_extension_test_plugins']          = array();
		$GLOBALS['ran_booster_extension_test_temp_dir']         = $this->temp_directory;
		$GLOBALS['ran_booster_extension_test_temp_paths']       = array();
		$GLOBALS['ran_booster_package_mutation_guard_contexts'] = array();
		$this->entry    = array(
			'id'              => 'example',
			'plugin'          => 'example/example.php',
			'release_version' => '1.2.3',
			'asset_url'       => 'https://github.com/owner/repo/releases/download/v1.2.3/example.zip',
			'asset_sha256'    => hash_file( 'sha256', $this->zip ),
			'compatible'      => true,
			'state'           => 'Not installed',
		);
		$this->lock     = new FakeExtensionLock();
		$this->executor = new FakeExtensionExecutor();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$tracked_paths = $GLOBALS['ran_booster_extension_test_temp_paths'] ?? array();
		if ( is_array( $tracked_paths ) ) {
			foreach ( $tracked_paths as $path ) {
				if ( is_string( $path ) && '' !== $path && ( is_file( $path ) || is_link( $path ) ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture custody and cleanup.
					unlink( $path );
				}
			}
		}
		unset(
			$GLOBALS['ran_booster_extension_test_temp_dir'],
			$GLOBALS['ran_booster_extension_test_temp_paths'],
			$GLOBALS['ran_booster_extension_test_status'],
			$GLOBALS['ran_booster_extension_test_wp_error'],
			$GLOBALS['ran_booster_extension_test_requests'],
			$GLOBALS['ran_booster_extension_test_responses'],
			$GLOBALS['ran_booster_extension_test_url'],
			$GLOBALS['ran_booster_extension_test_limit']
		);
		$this->stop_log_capture();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->directory, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture custody and cleanup.
				rmdir( $entry->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture custody and cleanup.
				unlink( $entry->getPathname() ); }
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture custody and cleanup.
		rmdir( $this->directory );
	}

	public function test_success_installs_exact_bytes_inactive_and_cleans_temp(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES );
		$this->executor->install                       = true;
		$GLOBALS['ran_booster_extension_test_plugins'] = array( 'example/example.php' => array( 'Version' => '1.2.3' ) );
		self::assertSame( 'installed', $this->installer()->install( 'example' ) );
		self::assertSame( 1, $this->executor->calls );
		self::assertSame( 1, $this->lock->acquires );
		self::assertSame( array( 'ran-booster', 'ran-booster' ), $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		self::assertSame( array(), $this->captured_log_lines() );
		self::assertSame( array(), $this->temp_files() );
		self::assertFileExists( WP_PLUGIN_DIR . '/example/example.php' );
		self::assertSame( PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES + 1, $GLOBALS['ran_booster_extension_test_limit'] );
		$requests = $this->recorded_requests();
		self::assertCount( 1, $requests );
		self::assertSame( $this->entry['asset_url'], $requests[0]['url'] );
		self::assertSame( 0, $requests[0]['args']['redirection'] ?? null );
		self::assertTrue( $requests[0]['args']['reject_unsafe_urls'] ?? false );
	}

	public function test_single_https_redirect_succeeds_and_preserves_sha256_verification(): void {
		$redirect_target                                 = 'https://release-assets.githubusercontent.com/assets/example-1.2.3.zip';
		$this->executor->install                         = true;
		$GLOBALS['ran_booster_extension_test_plugins']   = array( 'example/example.php' => array( 'Version' => '1.2.3' ) );
		$GLOBALS['ran_booster_extension_test_responses'] = array(
			self::response( 302, array( 'Location' => $redirect_target ), 'redirect' ),
			self::response( 200, array(), $GLOBALS['ran_booster_extension_test_download'] ),
		);

		self::assertSame( 'installed', $this->installer()->install( 'example' ) );
		self::assertSame( 1, $this->executor->calls );
		self::assertSame( array(), $this->captured_log_lines() );
		self::assertSame( array(), $this->temp_files() );
		$requests = $this->recorded_requests();
		self::assertSame( array( $this->entry['asset_url'], $redirect_target ), array_column( $requests, 'url' ) );
		foreach ( $requests as $request ) {
			self::assertSame( 0, $request['args']['redirection'] ?? null );
			self::assertTrue( $request['args']['reject_unsafe_urls'] ?? false );
		}
	}

	/**
	 * @param list<array{code: int, headers?: array<string, string|list<string>>, body?: string}> $responses
	 * @param list<string>                                                                        $expected_urls
	 */
	#[DataProvider( 'download_redirect_refusal_cases' )]
	public function test_download_redirect_and_url_refusals_fail_closed_and_clean_temp(
		?string $initial_url,
		array $responses,
		array $expected_urls,
		?string $expected_event,
		?int $expected_status,
		string $forbidden_canary
	): void {
		if ( null !== $initial_url ) {
			$this->entry['asset_url'] = $initial_url;
		}
		$GLOBALS['ran_booster_extension_test_responses'] = $responses;
		$expected_request_urls                           = array_map(
			fn ( string $url ): string => '__INITIAL__' === $url ? (string) $this->entry['asset_url'] : $url,
			$expected_urls
		);

		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( array(), $this->temp_files() );
		self::assertSame( $expected_request_urls, array_column( $this->recorded_requests(), 'url' ) );

		$lines = $this->captured_log_lines();
		if ( null !== $expected_event ) {
			self::assertCount( 1, $lines );
			self::assertStringContainsString( '"step":"download"', $lines[0] );
			self::assertStringContainsString( '"event":"' . $expected_event . '"', $lines[0] );
			if ( null !== $expected_status ) {
				self::assertStringContainsString( '"http_status":' . $expected_status, $lines[0] );
				self::assertStringContainsString( '"reason":"redirect_blocked"', $lines[0] );
			}
			if ( '' !== $forbidden_canary ) {
				self::assertStringNotContainsString( $forbidden_canary, $lines[0] );
			}
		}
	}

	/** @return iterable<string, array{?string, list<array{code: int, headers?: array<string, string|list<string>>, body?: string}>, list<string>, ?string, ?int, string}> */
	public static function download_redirect_refusal_cases(): iterable {
		$ok = self::response( 200, array(), 'tampered-bytes' );
		yield 'non-https initial url' => array( 'http://insecure.example.test/example.zip', array(), array(), 'invalid_asset_url', null, 'insecure.example.test' );
		yield 'tampered payload after valid redirect' => array( null, array( self::response( 302, array( 'Location' => 'https://release-assets.githubusercontent.com/assets/example-1.2.3.zip' ) ), $ok ), array( '__INITIAL__', 'https://release-assets.githubusercontent.com/assets/example-1.2.3.zip' ), null, null, '' );
		yield 'http downgrade 302' => array( null, array( self::response( 302, array( 'location' => 'http://downgrade.example.test/example.zip' ) ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 302, 'downgrade.example.test' );
		yield 'http downgrade 301' => array( null, array( self::response( 301, array( 'Location' => 'http://permanent-downgrade.example.test/example.zip' ) ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 301, 'permanent-downgrade.example.test' );
		yield 'non-http scheme 303' => array( null, array( self::response( 303, array( 'location' => 'ftp://ftp.example.test/example.zip' ) ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 303, 'ftp.example.test' );
		yield 'relative location 307' => array( null, array( self::response( 307, array( 'location' => '/releases/download/example.zip' ) ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 307, 'releases/download' );
		yield 'userinfo in location 308' => array( null, array( self::response( 308, array( 'location' => 'https://user:secret@userinfo.example.test/example.zip' ) ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 308, 'userinfo.example.test' );
		yield 'fragment in location' => array( null, array( self::response( 302, array( 'location' => 'https://fragment.example.test/example.zip#frag' ) ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 302, 'fragment.example.test' );
		yield 'missing host' => array( null, array( self::response( 302, array( 'location' => 'https:///example.zip' ) ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 302, 'example.zip' );
		yield 'missing location header' => array( null, array( self::response( 302 ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 302, '' );
		yield 'empty location header' => array( null, array( self::response( 302, array( 'location' => '' ) ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 302, '' );
		yield 'duplicate location headers' => array( null, array( self::response( 302, array( 'location' => array( 'https://first.example.test/a.zip', 'https://second.example.test/b.zip' ) ) ), $ok ), array( '__INITIAL__' ), 'invalid_redirect_location', 302, 'first.example.test' );
		yield 'exceeds 1 redirect hop limit' => array(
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
		);
	}

	/**
	 * @param array<string, string|list<string>> $headers
	 * @return array{code: int, headers: array<string, string|list<string>>, body?: string}
	 */
	private static function response( int $code, array $headers = array(), ?string $body = null ): array {
		$response = array(
			'code'    => $code,
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$response['body'] = $body;
		}
		return $response;
	}

	public function test_guard_refusal_before_download_does_not_download_and_logs_codes_only(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertArrayNotHasKey( 'ran_booster_extension_test_url', $GLOBALS );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( array( 'ran-booster' ), $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		self::assertSame( array(), $this->temp_files() );
		$lines = $this->captured_log_lines();
		self::assertCount( 2, $lines );
		self::assertSame( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"failed","package_slug":"example","step":"preflight","exception_class":"RAN\\\\Deployment\\\\DeploymentCheckFailure","exception_code":"0"}', $lines[1] );
	}

	public function test_guard_refusal_inside_lock_stops_before_wordpress_install_and_cleans_temp(): void {
		$this->lock->disallow_file_mods_on_acquire = true;
		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertSame( 1, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( array( 'ran-booster', 'ran-booster' ), $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		self::assertSame( array(), $this->temp_files() );
		$lines = $this->captured_log_lines();
		self::assertCount( 2, $lines );
		self::assertSame( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"failed","package_slug":"example","step":"preflight","exception_class":"RAN\\\\Deployment\\\\DeploymentCheckFailure","exception_code":"0"}', $lines[1] );
	}

	public function test_download_over_the_configured_ceiling_is_refused_before_install(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES );
		$zip = new ZipArchive();
		self::assertTrue( $zip->open( $this->zip ) );
		self::assertTrue( $zip->addFromString( 'example/assets/data.txt', str_repeat( 'a', PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES ) ) );
		self::assertTrue( $zip->setCompressionName( 'example/assets/data.txt', ZipArchive::CM_STORE ) );
		self::assertTrue( $zip->close() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the exact fixture bytes supplied by the test transport.
		$download = file_get_contents( $this->zip );
		self::assertIsString( $download );
		$GLOBALS['ran_booster_extension_test_download'] = $download;
		$this->entry['asset_sha256']                    = hash_file( 'sha256', $this->zip );

		self::assertGreaterThan( PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES, strlen( $download ) );
		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertSame( PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES + 1, $GLOBALS['ran_booster_extension_test_limit'] );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
	}

	public function test_tampered_download_fails_before_mutation_and_cleans_temp(): void {
		$GLOBALS['ran_booster_extension_test_download'] = 'modified';
		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( array(), $this->temp_files() );
	}

	public function test_existing_unmanaged_directory_is_not_overwritten(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( WP_PLUGIN_DIR . '/example' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only fixture custody and cleanup.
		file_put_contents( WP_PLUGIN_DIR . '/example/keep.php', 'keep' );
		self::assertSame( 'already_installed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( 'keep', file_get_contents( WP_PLUGIN_DIR . '/example/keep.php' ) );
		self::assertSame( array(), $this->temp_files() );
	}

	public function test_symlink_destination_is_not_overwritten(): void {
		symlink( $this->directory . '/missing', WP_PLUGIN_DIR . '/example' );
		self::assertSame( 'already_installed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertTrue( is_link( WP_PLUGIN_DIR . '/example' ) );
	}

	public function test_changed_temp_identity_is_not_deleted_or_reported_as_success(): void {
		$GLOBALS['ran_booster_extension_test_replace_file'] = true;
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame(
			array( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"uncertain","package_slug":"example","step":"temporary_archive","event":"archive_identity_changed","exception_class":"RAN\\\\UpdaterSupport\\\\V1\\\\TemporaryArchiveException","exception_code":"0"}' ),
			$this->captured_log_lines()
		);
		$allocated = $this->allocated_temp_path();
		self::assertSame( array( $allocated, $allocated . '.original' ), $this->temp_files() );
	}

	public function test_cleanup_failure_after_non_attempted_outcome_reports_uncertain(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( WP_PLUGIN_DIR . '/example' );
		$swapped                = null;
		$this->lock->on_acquire = static function () use ( &$swapped ): void {
			$paths = $GLOBALS['ran_booster_extension_test_temp_paths'] ?? array();
			if ( is_array( $paths ) && 1 === count( $paths ) && is_string( $paths[0] ) ) {
				$swapped = $paths[0];
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Simulate a post-verification temp-file swap before cleanup runs.
				rename( $swapped, $swapped . '.original' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Leave a foreign inode at the temp path so cleanup_failed fires.
				file_put_contents( $swapped, 'foreign' );
			}
		};
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame(
			array( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"uncertain","package_slug":"example","step":"temporary_archive","event":"cleanup_failed","exception_class":"RAN\\\\UpdaterSupport\\\\V1\\\\TemporaryArchiveException","exception_code":"0"}' ),
			$this->captured_log_lines()
		);
		$allocated = $this->allocated_temp_path();
		self::assertSame( $allocated, $swapped );
		self::assertSame( array( $allocated, $allocated . '.original' ), $this->temp_files() );
	}

	public function test_uncertain_wordpress_failure_is_not_reported_as_success(): void {
		$this->executor->throws = true;
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ) );
		self::assertSame( 1, $this->executor->calls );
		self::assertSame( array(), $this->temp_files() );
		self::assertSame(
			array( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"uncertain","package_slug":"example","step":"execute","exception_class":"RuntimeException","exception_code":"0"}' ),
			$this->captured_log_lines()
		);
	}

	public function test_download_wp_error_logs_classified_transport_reason_without_leaking_url(): void {
		$GLOBALS['ran_booster_extension_test_wp_error'] = new class() {
			public function get_error_code(): string {
				return 'http_request_failed';
			}
			public function get_error_message(): string {
				return 'cURL error 28: Operation timed out after 60000 ms for https://github.com/owner/repo?token=secret-ext-canary';
			}
		};

		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"step":"download"', $lines[0] );
		self::assertStringContainsString( '"reason":"http_timeout"', $lines[0] );
		self::assertStringContainsString( '"source_code":"wp_http.http_request_failed"', $lines[0] );
		self::assertStringContainsString( '"exception_class":"RuntimeException"', $lines[0] );
		self::assertStringNotContainsString( 'secret-ext-canary', $lines[0] );
		self::assertStringNotContainsString( 'github.com', $lines[0] );
	}

	public function test_download_http_status_failure_logs_status_and_derived_reason(): void {
		$GLOBALS['ran_booster_extension_test_status'] = 500;

		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"step":"download"', $lines[0] );
		self::assertStringContainsString( '"http_status":500', $lines[0] );
		self::assertStringContainsString( '"reason":"http_5xx"', $lines[0] );
		self::assertStringContainsString( '"exception_code":"500"', $lines[0] );
	}

	public function test_execution_failure_result_logs_closed_branch_reason_and_screened_detail(): void {
		$this->executor->result = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'incompatible_archive' );
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ) );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"step":"execute"', $lines[0] );
		self::assertStringContainsString( '"branch_reason":"core_wordpress_failed"', $lines[0] );
		self::assertStringContainsString( '"source_code":"incompatible_archive"', $lines[0] );

		$this->executor->result = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_REFUSED, 'Authorization: Bearer secret-detail-canary' );
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ) );
		$lines = $this->captured_log_lines();
		self::assertCount( 2, $lines );
		self::assertStringContainsString( '"branch_reason":"core_wordpress_refused"', $lines[1] );
		self::assertStringNotContainsString( 'source_code', $lines[1] );
		self::assertStringNotContainsString( 'secret-detail-canary', $lines[1] );
	}

	public function test_unknown_and_incompatible_ids_do_not_download(): void {
		self::assertSame( 'failed', $this->installer()->install( 'unknown' ) );
		$this->entry['compatible'] = false;
		self::assertSame( 'incompatible', $this->installer()->install( 'example' ) );
		self::assertArrayNotHasKey( 'ran_booster_extension_test_url', $GLOBALS );
	}

	public function test_plugin_identifier_requires_exactly_one_valid_folder(): void {
		foreach ( array( 'example.php', 'example/sub/example.php', 'con/example.php' ) as $invalid_plugin ) {
			$this->entry['plugin'] = $invalid_plugin;
			self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		}
		self::assertArrayNotHasKey( 'ran_booster_extension_test_url', $GLOBALS );
	}

	private function installer(): ExtensionInstaller {
		return new ExtensionInstaller( $this->lock, $this->executor, fn(): array => array( $this->entry ) );
	}

	private function allocated_temp_path(): string {
		$paths = $GLOBALS['ran_booster_extension_test_temp_paths'] ?? null;
		self::assertIsArray( $paths );
		self::assertCount( 1, $paths );
		self::assertIsString( $paths[0] );

		return $paths[0];
	}

	/** @return list<string> */
	private function temp_files(): array {
		$files = glob( $this->temp_directory . '/ran-extension-*' );
		self::assertIsArray( $files );
		sort( $files );

		return $files;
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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused in-process lock test double.
final class FakeExtensionLock extends WordPressUpdaterLock {
	public int $acquires                       = 0;
	public bool $disallow_file_mods_on_acquire = false;
	/** @var (\Closure(): void)|null */
	public ?\Closure $on_acquire = null;
	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		++$this->acquires;
		if ( $this->disallow_file_mods_on_acquire ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		}
		if ( null !== $this->on_acquire ) {
			( $this->on_acquire )();
		}
		return 'token'; }
	public function release( string $token ): bool {
		return 'token' === $token; }
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused in-process executor test double.
final class FakeExtensionExecutor extends WordPressCorePackageExecutor {
	public int $calls                          = 0;
	public bool $throws                        = false;
	public bool $install                       = false;
	public ?CorePackageExecutionResult $result = null;
	public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		if ( 'example' !== $package_slug || null !== $subdirectory ) {
			throw new RuntimeException( 'Unexpected package target.' );
		}
		++$this->calls;
		if ( $this->throws ) {
			throw new RuntimeException( 'simulated failure' ); }
		if ( null !== $this->result ) {
			return $this->result;
		}
		if ( $this->install ) {
			$zip = new ZipArchive();
			$zip->open( $artifact->get_path() );
			$zip->extractTo( WP_PLUGIN_DIR );
			$zip->close();
		}
		return CorePackageExecutionResult::succeeded();
	}
}
