<?php
/**
 * Shared isolated filesystem, log-capture, lock, and executor harness for ExtensionInstaller tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use Closure;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use ZipArchive;

/** Sets up and tears down isolated temp-file, plugin-root, log-capture, and double state for ExtensionInstaller tests. */
trait ExtensionInstallerTestHarness {
	use CapturesBoosterLog;

	private string $directory;
	private string $temp_directory;
	private FakeExtensionLock $lock;
	private FakeExtensionExecutor $executor;

	/** @param array<string, array<string, string>> $installed_plugins */
	private function set_up_extension_installer_harness( array $installed_plugins = array() ): void {
		require_once dirname( __DIR__ ) . '/Admin/ExtensionInstallerWordPressFunctions.php';
		$this->start_log_capture();
		$this->directory      = sys_get_temp_dir() . '/ran-ext-test-' . bin2hex( random_bytes( 8 ) );
		$this->temp_directory = $this->directory . '/tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( $this->directory, 0700 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only fixture custody and cleanup.
		mkdir( $this->temp_directory, 0700 );
		define( 'WP_PLUGIN_DIR', $this->directory );
		$GLOBALS['ran_booster_extension_test_plugins']          = $installed_plugins;
		$GLOBALS['ran_booster_extension_test_temp_dir']         = $this->temp_directory;
		$GLOBALS['ran_booster_extension_test_temp_paths']       = array();
		$GLOBALS['ran_booster_package_mutation_guard_contexts'] = array();
		$this->lock     = new FakeExtensionLock();
		$this->executor = new FakeExtensionExecutor();
	}

	private function tear_down_extension_installer_harness(): void {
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
			$GLOBALS['ran_booster_extension_test_download'],
			$GLOBALS['ran_booster_extension_test_plugins'],
			$GLOBALS['ran_booster_extension_test_temp_dir'],
			$GLOBALS['ran_booster_extension_test_temp_paths'],
			$GLOBALS['ran_booster_extension_test_status'],
			$GLOBALS['ran_booster_extension_test_wp_error'],
			$GLOBALS['ran_booster_extension_test_requests'],
			$GLOBALS['ran_booster_extension_test_responses'],
			$GLOBALS['ran_booster_extension_test_url'],
			$GLOBALS['ran_booster_extension_test_limit'],
			$GLOBALS['ran_booster_extension_test_replace_file']
		);
		$this->stop_log_capture();
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture custody and cleanup.
				rmdir( $entry->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture custody and cleanup.
				unlink( $entry->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture custody and cleanup.
		rmdir( $this->directory );
	}

	/** @return array<string, string|bool> */
	private static function extension_catalogue_entry( string $sha256 ): array {
		return array(
			'id'              => 'example',
			'plugin'          => 'example/example.php',
			'release_version' => '1.2.3',
			'asset_url'       => 'https://github.com/owner/repo/releases/download/v1.2.3/example.zip',
			'asset_sha256'    => $sha256,
			'compatible'      => true,
			'state'           => 'Not installed',
		);
	}

	/** @return list<string> */
	private function temp_files(): array {
		$files = glob( $this->temp_directory . '/ran-extension-*' );
		self::assertIsArray( $files );
		sort( $files );

		return $files;
	}
}

/** Focused in-process updater lock double for ExtensionInstaller tests. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Shared test double stays beside the harness trait that instantiates it.
final class FakeExtensionLock extends WordPressUpdaterLock {
	public int $acquires                       = 0;
	public bool $disallow_file_mods_on_acquire = false;
	/** @var (Closure(): void)|null */
	public ?Closure $on_acquire = null;

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		++$this->acquires;
		if ( $this->disallow_file_mods_on_acquire ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		}
		if ( null !== $this->on_acquire ) {
			( $this->on_acquire )();
		}

		return 'token';
	}

	public function release( string $token ): bool {
		return 'token' === $token;
	}
}

/** Focused in-process package executor double for ExtensionInstaller tests. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Shared test double stays beside the harness trait that instantiates it.
final class FakeExtensionExecutor extends WordPressCorePackageExecutor {
	public int $calls                          = 0;
	public bool $throws                        = false;
	public bool $install                       = false;
	public ?CorePackageExecutionResult $result = null;

	public function preflight( \RAN\WPBranchUpdater\V1\Runtime\BranchTarget $target, PreparedPackageArtifact $artifact ): void {
		unset( $target, $artifact );
	}

	public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		if ( '' === $artifact->get_path() || 'example' !== $package_slug || null !== $subdirectory ) {
			throw new RuntimeException( 'Unexpected package target.' );
		}
		++$this->calls;
		if ( $this->throws ) {
			throw new RuntimeException( 'simulated failure' );
		}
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
