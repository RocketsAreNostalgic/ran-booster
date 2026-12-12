<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionInstaller;
use RAN\PackageArtifactLimit;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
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
	private string $zip;
	/** @var array<string, string|bool> */
	private array $entry;
	private FakeExtensionLock $lock;
	private FakeExtensionExecutor $executor;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		require_once __DIR__ . '/ExtensionInstallerWordPressFunctions.php';
		$this->start_log_capture();
		$this->directory = sys_get_temp_dir() . '/ran-ext-installer-test-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( $this->directory, 0700 );
		define( 'WP_PLUGIN_DIR', $this->directory );
		$this->zip = $this->directory . '/fixture.zip';
		$zip       = new ZipArchive();
		self::assertTrue( $zip->open( $this->zip, ZipArchive::CREATE ) );
		self::assertTrue( $zip->addFromString( 'example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: 1.2.3\n*/\n" ) );
		self::assertTrue( $zip->close() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test-only fixture custody and cleanup.
		$GLOBALS['ran_booster_extension_test_download']         = file_get_contents( $this->zip );
		$GLOBALS['ran_booster_extension_test_plugins']          = array();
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
		$before                                        = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertSame( 'installed', $this->installer()->install( 'example' ) );
		self::assertSame( 1, $this->executor->calls );
		self::assertSame( 1, $this->lock->acquires );
		self::assertSame( array( 'ran-booster', 'ran-booster' ), $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		self::assertSame( array(), $this->captured_log_lines() );
		self::assertSame( $before, glob( sys_get_temp_dir() . '/ran-extension-*' ) );
		self::assertFileExists( WP_PLUGIN_DIR . '/example/example.php' );
		self::assertSame( PackageArtifactLimit::MINIMUM_ARTIFACT_BYTES + 1, $GLOBALS['ran_booster_extension_test_limit'] );
	}

	public function test_guard_refusal_before_download_does_not_download_and_logs_codes_only(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$before = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertArrayNotHasKey( 'ran_booster_extension_test_url', $GLOBALS );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( array( 'ran-booster' ), $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		self::assertSame( $before, glob( sys_get_temp_dir() . '/ran-extension-*' ) );
		$lines = $this->captured_log_lines();
		self::assertCount( 2, $lines );
		self::assertSame( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"failed","package_slug":"example"}', $lines[1] );
	}

	public function test_guard_refusal_inside_lock_stops_before_wordpress_install_and_cleans_temp(): void {
		$this->lock->disallow_file_mods_on_acquire = true;
		$before                                    = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertSame( 1, $this->lock->acquires );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( array( 'ran-booster', 'ran-booster' ), $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		self::assertSame( $before, glob( sys_get_temp_dir() . '/ran-extension-*' ) );
		$lines = $this->captured_log_lines();
		self::assertCount( 2, $lines );
		self::assertSame( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"failed","package_slug":"example"}', $lines[1] );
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
		$before = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertSame( 'failed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( 0, $this->lock->acquires );
		self::assertSame( $before, glob( sys_get_temp_dir() . '/ran-extension-*' ) );
	}

	public function test_existing_unmanaged_directory_is_not_overwritten(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( WP_PLUGIN_DIR . '/example' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only fixture custody and cleanup.
		file_put_contents( WP_PLUGIN_DIR . '/example/keep.php', 'keep' );
		$before = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertSame( 'already_installed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame( 'keep', file_get_contents( WP_PLUGIN_DIR . '/example/keep.php' ) );
		self::assertSame( $before, glob( sys_get_temp_dir() . '/ran-extension-*' ) );
	}

	public function test_symlink_destination_is_not_overwritten(): void {
		symlink( $this->directory . '/missing', WP_PLUGIN_DIR . '/example' );
		self::assertSame( 'already_installed', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertTrue( is_link( WP_PLUGIN_DIR . '/example' ) );
	}

	public function test_changed_temp_identity_is_not_deleted_or_reported_as_success(): void {
		$GLOBALS['ran_booster_extension_test_replace_file'] = true;
		$before = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame(
			array( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"uncertain","package_slug":"example"}' ),
			$this->captured_log_lines()
		);
		$after = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertIsArray( $before );
		self::assertIsArray( $after );
		$remaining = array_values( array_diff( $after, $before ) );
		self::assertCount( 2, $remaining );
		foreach ( $remaining as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture custody and cleanup.
			unlink( $path );
		}
	}

	public function test_cleanup_failure_after_non_attempted_outcome_reports_uncertain(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( WP_PLUGIN_DIR . '/example' );
		$before = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertIsArray( $before );
		$this->lock->on_acquire = static function () use ( $before ): void {
			$current   = glob( sys_get_temp_dir() . '/ran-extension-*' );
			$allocated = is_array( $current ) ? array_values( array_diff( $current, $before ) ) : array();
			if ( 1 === count( $allocated ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Simulate a post-verification temp-file swap before cleanup runs.
				rename( $allocated[0], $allocated[0] . '.original' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Leave a foreign inode at the temp path so cleanup_failed fires.
				file_put_contents( $allocated[0], 'foreign' );
			}
		};
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ) );
		self::assertSame( 0, $this->executor->calls );
		self::assertSame(
			array( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"uncertain","package_slug":"example"}' ),
			$this->captured_log_lines()
		);
		$after = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertIsArray( $after );
		$remaining = array_values( array_diff( $after, $before ) );
		self::assertCount( 2, $remaining );
		foreach ( $remaining as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture custody and cleanup.
			unlink( $path );
		}
	}

	public function test_uncertain_wordpress_failure_is_not_reported_as_success(): void {
		$this->executor->throws = true;
		$before                 = glob( sys_get_temp_dir() . '/ran-extension-*' );
		self::assertSame( 'uncertain', $this->installer()->install( 'example' ) );
		self::assertSame( 1, $this->executor->calls );
		self::assertSame( $before, glob( sys_get_temp_dir() . '/ran-extension-*' ) );
		self::assertSame(
			array( '[ran-booster] Extension install failed. {"operation":"extension_install","outcome_code":"uncertain","package_slug":"example"}' ),
			$this->captured_log_lines()
		);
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
	public int $calls    = 0;
	public bool $throws  = false;
	public bool $install = false;
	public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		if ( 'example' !== $package_slug || null !== $subdirectory ) {
			throw new RuntimeException( 'Unexpected package target.' );
		}
		++$this->calls;
		if ( $this->throws ) {
			throw new RuntimeException( 'simulated failure' ); }
		if ( $this->install ) {
			$zip = new ZipArchive();
			$zip->open( $artifact->get_path() );
			$zip->extractTo( WP_PLUGIN_DIR );
			$zip->close();
		}
		return CorePackageExecutionResult::succeeded();
	}
}
