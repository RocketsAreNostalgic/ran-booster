<?php
/**
 * Unit tests for prospective release lock boundaries, pre/post-lock conflicts, executor/probe uncertainty, and persistence failures.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;

final class ProspectiveReleaseLockAndFailureClassificationTest extends NativeProspectiveReleaseFacadeTestCase {

	public function test_identity_that_appears_after_lock_acquisition_stops_before_handoff(): void {
		$plugins          = new ProspectivePluginRepository();
		$executor         = new ProspectiveExecutor();
		$lock             = new ProspectiveUpdaterLock();
		$lock->on_acquire = static function () use ( $plugins ): void {
			$plugins->installed = true;
		};
		$facade           = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'package_already_exists', $result->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 1, $this->acquisition->discard_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
	}

	public function test_wp_pusher_activated_after_lock_acquisition_stops_before_handoff(): void {
		$plugins          = new ProspectivePluginRepository();
		$executor         = new ProspectiveExecutor();
		$lock             = new ProspectiveUpdaterLock();
		$lock->on_acquire = static function (): void {
			$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		};
		$facade           = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'install_failed', $result->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 1, $this->acquisition->discard_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
	}

	public function test_conflict_discovered_after_lock_acquisition_returns_cleanup_failure_when_lock_release_fails(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$lock                 = new ProspectiveUpdaterLock();
		$lock->release_result = false;
		$database             = new SequencedSourceGuardDatabase(
			array(
				array(),
				array(),
				array(
					(object) array(
						'type'                   => 2,
						'package'                => 'other/other.php',
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '123456789',
					),
				),
			)
		);
		$source_guard         = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$this->set_ready_release();
		$facade = $this->facade( $plugins, $executor, 7, $lock, null, $source_guard );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertSame( 3, $database->reads );
		self::assertSame( 1, $this->acquisition?->discard_calls );
	}

	public function test_conflict_discovered_before_lock_acquisition_returns_cleanup_failure_when_discard_fails(): void {
		$plugins      = new ProspectivePluginRepository();
		$executor     = new ProspectiveExecutor();
		$database     = new SequencedSourceGuardDatabase(
			array(
				array(),
				array(
					(object) array(
						'type'                   => 2,
						'package'                => 'other/other.php',
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '123456789',
					),
				),
			)
		);
		$lock         = new ProspectiveUpdaterLock();
		$source_guard = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->discard_result = false;
		$facade                            = $this->facade( $plugins, $executor, 7, $lock, null, $source_guard );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $lock->release_calls );
		self::assertSame( 0, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 1, $this->ready_acquisition()->discard_calls );
		self::assertSame( 2, $database->reads );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_unavailable_relationship_before_lock_acquisition_stops_without_mutation(): void {
		$plugins      = new ProspectivePluginRepository();
		$executor     = new ProspectiveExecutor();
		$database     = new SequencedSourceGuardDatabase( array( array(), array( (object) array() ) ) );
		$lock         = new ProspectiveUpdaterLock();
		$source_guard = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$this->set_ready_release();
		$facade = $this->facade( $plugins, $executor, 7, $lock, null, $source_guard );

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( 'release_unavailable', $result->code() );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_unavailable_relationship_after_lock_acquisition_stops_without_mutation(): void {
		$plugins      = new ProspectivePluginRepository();
		$executor     = new ProspectiveExecutor();
		$database     = new SequencedSourceGuardDatabase( array( array(), array(), array( (object) array() ) ) );
		$lock         = new ProspectiveUpdaterLock();
		$source_guard = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$this->set_ready_release();
		$facade = $this->facade( $plugins, $executor, 7, $lock, null, $source_guard );

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( 'release_unavailable', $result->code() );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_unrelated_concurrent_activation_does_not_block_adoption(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$executor->on_install = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'unrelated/unrelated.php' );
		};
		$facade               = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_target_activation_change_reports_installed_but_unmanaged_without_adoption(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$executor->on_install = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'example/example.php' );
		};
		$facade               = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertSame( array(), Recorder::fired(), 'An install Booster could not adopt is not a managed install.' );
	}

	public function test_wrong_installed_version_is_reported_with_its_actual_identity(): void {
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed_version = '9.9.9';
		$executor                   = new ProspectiveExecutor();
		$facade                     = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '9.9.9',
			),
			$result->data()
		);
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_lock_acquisition_exception_reports_updater_cleanup_failure(): void {
		$plugins                = new ProspectivePluginRepository();
		$executor               = new ProspectiveExecutor();
		$lock                   = new ProspectiveUpdaterLock();
		$lock->throw_on_acquire = true;
		$facade                 = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->discard_result = false;

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( 1, $this->ready_acquisition()->discard_calls );
		self::assertSame( 0, $lock->release_calls );
		self::assertFileExists( (string) $this->artifact_path );
	}

	public function test_core_failure_with_exact_package_present_reports_installed_but_unmanaged(): void {
		$plugins          = new ProspectivePluginRepository();
		$executor         = new ProspectiveExecutor();
		$executor->result = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
		$facade           = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_core_failure_returns_ordinary_failure_only_when_target_is_proven_absent(): void {
		$plugins                  = new ProspectivePluginRepository();
		$executor                 = new ProspectiveExecutor();
		$executor->mark_installed = false;
		$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'incompatible_archive' );
		$facade                   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'wordpress_failed', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"step":"prospective_release_install","operation":"plugin","outcome_code":"wordpress_failed","event":"incompatible_archive"', $lines[0] );
	}

	public function test_absent_target_ignores_unrelated_activation_side_effect(): void {
		$plugins                  = new ProspectivePluginRepository();
		$executor                 = new ProspectiveExecutor();
		$executor->mark_installed = false;
		$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
		$executor->on_install     = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'unrelated/unrelated.php' );
		};
		$facade                   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'wordpress_failed', $result->code() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 0, $plugins->adoption_calls );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"outcome_code":"wordpress_failed"', $lines[0] );
		self::assertStringNotContainsString( '"event"', $lines[0] );
	}

	public function test_wordpress_uncertain_failure_escalates_to_management_state_uncertain_with_identifier(): void {
		$plugins                  = new ProspectivePluginRepository();
		$executor                 = new ProspectiveExecutor();
		$executor->mark_installed = false;
		$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_UNCERTAIN );
		$facade                   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertSame( array( 'identifier' => 'example/example.php' ), $result->data() );
		self::assertSame( 0, $plugins->adoption_calls );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"outcome_code":"management_state_uncertain"', $lines[0] );
		self::assertStringContainsString( '"event":"wordpress_uncertain"', $lines[0] );
	}

	public function test_failed_install_with_remaining_or_unreadable_destination_escalates_to_management_state_uncertain(): void {
		foreach ( array( 'remaining', 'unreadable' ) as $mode ) {
			$this->stop_log_capture();
			$this->start_log_capture();
			$plugins                  = new ProspectivePluginRepository();
			$executor                 = new ProspectiveExecutor();
			$executor->mark_installed = false;
			$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' );
			$installed_called         = false;
			$executor->on_install     = static function () use ( &$installed_called ): void {
				$installed_called = true;
			};
			$destination_exists       = static function () use ( &$installed_called, $mode ): bool {
				if ( ! $installed_called ) {
					return false;
				}
				if ( 'unreadable' === $mode ) {
					throw new \RuntimeException( 'stat failed' );
				}

				return true;
			};
			$facade                   = $this->facade( $plugins, $executor, destination_exists: $destination_exists );
			$this->set_ready_release();

			$result = $facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable',
				'valid-nonce'
			);

			self::assertFalse( $result->successful(), $mode );
			self::assertSame( 'management_state_uncertain', $result->code(), $mode );
			self::assertSame( array( 'identifier' => 'example/example.php' ), $result->data(), $mode );
			self::assertSame( 0, $plugins->adoption_calls, $mode );
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines, $mode );
			self::assertStringContainsString( '"outcome_code":"management_state_uncertain"', $lines[0], $mode );
			self::assertStringContainsString(
				'remaining' === $mode ? '"event":"destination_exists"' : '"event":"destination_check_failed"',
				$lines[0],
				$mode
			);
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_real_production_destination_probe_fails_closed_when_plugin_root_is_unreadable_with_partial_directory(): void {
		$plugin_root = sys_get_temp_dir() . '/ran-booster-prospective-unreadable-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable plugin root owned by this isolated test.
		self::assertTrue( mkdir( $plugin_root, 0700, true ) );
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', $plugin_root );
		}

		$partial_dir = $plugin_root . '/example';
		try {
			$plugins                  = new ProspectivePluginRepository();
			$executor                 = new ProspectiveExecutor();
			$executor->mark_installed = false;
			$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' );
			$locked_root              = false;
			$executor->on_install     = static function () use ( $plugin_root, $partial_dir, &$locked_root ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Simulate headerless partial target directory left behind by a failed install.
				mkdir( $partial_dir, 0700, true );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Simulate an unreadable/unsearchable plugin root after install failure.
				$locked_root = chmod( $plugin_root, 0000 );
			};
			$facade                   = $this->facade( $plugins, $executor, use_default_destination_probe: true );
			$this->set_ready_release();

			$result = $facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable',
				'valid-nonce'
			);

			self::assertTrue( $locked_root );
			if ( is_readable( $plugin_root ) ) {
				self::markTestSkipped( 'chmod 0000 remains readable under the current user (e.g. root).' );
			}
			self::assertFalse( $result->successful() );
			self::assertSame( 'management_state_uncertain', $result->code() );
			self::assertSame( array( 'identifier' => 'example/example.php' ), $result->data() );
			self::assertSame( 0, $plugins->adoption_calls );
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines );
			self::assertStringContainsString( '"outcome_code":"management_state_uncertain"', $lines[0] );
			self::assertStringContainsString( '"event":"destination_check_failed"', $lines[0] );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions before removing the disposable plugin root.
			chmod( $plugin_root, 0700 );
			if ( is_dir( $partial_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable partial target directory.
				rmdir( $partial_dir );
			}
			if ( is_dir( $plugin_root ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable plugin root.
				rmdir( $plugin_root );
			}
		}
	}

	public function test_unreadable_installed_target_reports_bounded_uncertainty(): void {
		$plugins                              = new ProspectivePluginRepository();
		$plugins->installed_package_available = false;
		$executor                             = new ProspectiveExecutor();
		$facade                               = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertSame( array( 'identifier' => 'example/example.php' ), $result->data() );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_release_exception_converts_installed_outcome_to_cleanup_failure(): void {
		$plugins                = new ProspectivePluginRepository();
		$executor               = new ProspectiveExecutor();
		$lock                   = new ProspectiveUpdaterLock();
		$lock->throw_on_release = true;
		$facade                 = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			),
			$result->data()
		);
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_false_lock_release_converts_installed_outcome_to_cleanup_failure(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$lock                 = new ProspectiveUpdaterLock();
		$lock->release_result = false;
		$facade               = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			),
			$result->data()
		);
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_persistence_failure_after_install_reports_management_state_uncertain(): void {
		$plugins                  = new ProspectivePluginRepository();
		$plugins->adoption_result = PackageMutationResult::failed(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_write_failed',
			'The release management record could not be saved.',
			true
		);
		$executor                 = new ProspectiveExecutor();
		$facade                   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			),
			$result->data()
		);
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugins->adopted_package?->get_source() );
		self::assertSame( DeploymentPolicy::MANUAL, $plugins->adopted_package->get_deployment_policy() );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}
}
