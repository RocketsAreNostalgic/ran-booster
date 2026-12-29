<?php
/**
 * Unit tests for prospective release lock boundaries, pre/post-lock conflicts, executor/probe uncertainty, and persistence failures.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;

/**
 * Verifies lock-boundary re-checks, cleanup failure escalation, destination-probe uncertainty, and adoption persistence failures.
 */
final class ProspectiveReleaseLockAndFailureClassificationTest extends NativeProspectiveReleaseFacadeTestCase {

	/** @return array<string, array{0: callable(ProspectivePluginRepository): void, 1: string}> */
	public static function post_lock_pre_handoff_stop_cases(): array {
		return array(
			'identity_appears_after_lock'    => array(
				static function ( ProspectivePluginRepository $plugins ): void {
					$plugins->installed = true;
				},
				'package_already_exists',
			),
			'wp_pusher_activated_after_lock' => array(
				static function ( ProspectivePluginRepository $plugins ): void {
					unset( $plugins );
					$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
				},
				'install_failed',
			),
		);
	}

	/** @param callable(ProspectivePluginRepository): void $on_acquire */
	#[DataProvider( 'post_lock_pre_handoff_stop_cases' )]
	public function test_state_change_after_lock_acquisition_stops_before_handoff( callable $on_acquire, string $expected_code ): void {
		$plugins          = new ProspectivePluginRepository();
		$executor         = new ProspectiveExecutor();
		$lock             = new ProspectiveUpdaterLock();
		$lock->on_acquire = static function () use ( $on_acquire, $plugins ): void {
			$on_acquire( $plugins );
		};

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor, 7, $lock ) );

		self::assertFalse( $result->successful() );
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( 0, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 1, $this->ready_acquisition()->discard_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
	}

	public function test_conflict_discovered_after_lock_acquisition_returns_cleanup_failure_when_lock_release_fails(): void {
		$plugins                     = new ProspectivePluginRepository();
		$executor                    = new ProspectiveExecutor();
		$lock                        = new ProspectiveUpdaterLock();
		$lock->release_result        = false;
		[ $database, $source_guard ] = $this->source_guard_with_reads( array( array(), array(), array( self::conflict_row() ) ) );

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor, 7, $lock, null, $source_guard ) );

		self::assert_cleanup_failure( $result, array() );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertSame( 3, $database->reads );
		self::assertSame( 1, $this->ready_acquisition()->discard_calls );
	}

	public function test_conflict_discovered_before_lock_acquisition_returns_cleanup_failure_when_discard_fails(): void {
		$plugins                     = new ProspectivePluginRepository();
		$executor                    = new ProspectiveExecutor();
		$lock                        = new ProspectiveUpdaterLock();
		[ $database, $source_guard ] = $this->source_guard_with_reads( array( array(), array( self::conflict_row() ) ) );

		$result = $this->install_ready_plugin(
			$this->facade( $plugins, $executor, 7, $lock, null, $source_guard ),
			discard_result: false
		);

		self::assert_cleanup_failure( $result, array() );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $lock->release_calls );
		self::assertSame( 0, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 1, $this->ready_acquisition()->discard_calls );
		self::assertSame( 2, $database->reads );
		self::assertSame( 0, $executor->install_calls );
	}

	/** @return array<string, array{0: int, 1: int, 2: int}> */
	public static function unavailable_relationship_cases(): array {
		return array(
			'before_lock' => array( 1, 0, 0 ),
			'after_lock'  => array( 2, 1, 1 ),
		);
	}

	#[DataProvider( 'unavailable_relationship_cases' )]
	public function test_unavailable_relationship_stops_without_mutation(
		int $empty_reads_before_unavailable,
		int $expected_acquire_calls,
		int $expected_release_calls
	): void {
		$plugins            = new ProspectivePluginRepository();
		$executor           = new ProspectiveExecutor();
		$lock               = new ProspectiveUpdaterLock();
		$reads              = array_fill( 0, $empty_reads_before_unavailable, array() );
		$reads[]            = array( (object) array() );
		[ , $source_guard ] = $this->source_guard_with_reads( $reads );

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor, 7, $lock, null, $source_guard ) );

		self::assertSame( 'release_unavailable', $result->code() );
		self::assertSame( $expected_acquire_calls, $lock->acquire_calls );
		self::assertSame( $expected_release_calls, $lock->release_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_unrelated_concurrent_activation_does_not_block_adoption(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$executor->on_install = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'unrelated/unrelated.php' );
		};

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor ) );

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

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor ) );

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertSame( array(), Recorder::fired(), 'An install Booster could not adopt is not a managed install.' );
	}

	public function test_wrong_installed_version_is_reported_with_its_actual_identity(): void {
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed_version = '9.9.9';

		$result = $this->install_ready_plugin( $this->facade( $plugins, new ProspectiveExecutor() ) );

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
		$lock                   = new ProspectiveUpdaterLock();
		$lock->throw_on_acquire = true;

		$result = $this->install_ready_plugin(
			$this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), 7, $lock ),
			discard_result: false
		);

		self::assert_cleanup_failure( $result );
		self::assertSame( 1, $this->ready_acquisition()->discard_calls );
		self::assertSame( 0, $lock->release_calls );
		self::assertFileExists( (string) $this->artifact_path );
	}

	public function test_core_failure_with_exact_package_present_reports_installed_but_unmanaged(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = self::failed_executor( FailureReason::CORE_WORDPRESS_FAILED, mark_installed: true );

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor ) );

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_core_failure_returns_ordinary_failure_only_when_target_is_proven_absent(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = self::failed_executor( FailureReason::CORE_WORDPRESS_FAILED, 'incompatible_archive' );

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor ) );

		self::assertFalse( $result->successful() );
		self::assertSame( 'wordpress_failed', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"step":"prospective_release_install","operation":"plugin","outcome_code":"wordpress_failed","event":"incompatible_archive"', $lines[0] );
	}

	public function test_absent_target_ignores_unrelated_activation_side_effect(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = self::failed_executor( FailureReason::CORE_WORDPRESS_FAILED );
		$executor->on_install = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'unrelated/unrelated.php' );
		};

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor ) );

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
		$plugins  = new ProspectivePluginRepository();
		$executor = self::failed_executor( FailureReason::CORE_WORDPRESS_UNCERTAIN );

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor ) );

		$this->assert_uncertain_outcome( $result, $plugins, 'wordpress_uncertain' );
	}

	/** @return array<string, array{0: bool, 1: string}> */
	public static function failed_destination_probe_cases(): array {
		return array(
			'remaining'  => array( false, 'destination_exists' ),
			'unreadable' => array( true, 'destination_check_failed' ),
		);
	}

	#[DataProvider( 'failed_destination_probe_cases' )]
	public function test_failed_install_with_remaining_or_unreadable_destination_escalates_to_management_state_uncertain(
		bool $throw_on_probe,
		string $expected_event
	): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = self::failed_executor( FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' );
		$installed_called     = false;
		$executor->on_install = static function () use ( &$installed_called ): void {
			$installed_called = true;
		};
		$destination_exists   = static function () use ( &$installed_called, $throw_on_probe ): bool {
			if ( ! $installed_called ) {
				return false;
			}
			if ( $throw_on_probe ) {
				throw new \RuntimeException( 'stat failed' );
			}

			return true;
		};

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor, destination_exists: $destination_exists ) );

		$this->assert_uncertain_outcome( $result, $plugins, $expected_event );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_real_production_destination_probe_fails_closed_when_plugin_root_is_unreadable_with_partial_directory(): void {
		$plugin_root = sys_get_temp_dir() . '/ran-booster-prospective-unreadable-' . bin2hex( random_bytes( 6 ) );
		self::assertTrue( self::create_temp_directory( $plugin_root ) );
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', $plugin_root );
		}

		$partial_dir = $plugin_root . '/example';
		try {
			$plugins              = new ProspectivePluginRepository();
			$executor             = self::failed_executor( FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' );
			$locked_root          = false;
			$executor->on_install = static function () use ( $plugin_root, $partial_dir, &$locked_root ): void {
				self::create_temp_directory( $partial_dir );
				$locked_root = self::set_directory_mode( $plugin_root, 0000 );
			};

			$result = $this->install_ready_plugin( $this->facade( $plugins, $executor, use_default_destination_probe: true ) );

			self::assertTrue( $locked_root );
			if ( is_readable( $plugin_root ) ) {
				self::markTestSkipped( 'chmod 0000 remains readable under the current user (e.g. root).' );
			}
			$this->assert_uncertain_outcome( $result, $plugins, 'destination_check_failed' );
		} finally {
			self::set_directory_mode( $plugin_root, 0700 );
			self::remove_temp_directory( $partial_dir );
			self::remove_temp_directory( $plugin_root );
		}
	}

	public function test_unreadable_installed_target_reports_bounded_uncertainty(): void {
		$plugins                              = new ProspectivePluginRepository();
		$plugins->installed_package_available = false;

		$result = $this->install_ready_plugin( $this->facade( $plugins, new ProspectiveExecutor() ) );

		$this->assert_uncertain_outcome( $result, $plugins );
	}

	/** @return array<string, array{0: bool, 1: bool}> */
	public static function lock_release_failure_cases(): array {
		return array(
			'release_exception'     => array( true, true ),
			'release_returns_false' => array( false, false ),
		);
	}

	#[DataProvider( 'lock_release_failure_cases' )]
	public function test_lock_release_failure_converts_installed_outcome_to_cleanup_failure(
		bool $throw_on_release,
		bool $release_result
	): void {
		$lock                   = new ProspectiveUpdaterLock();
		$lock->throw_on_release = $throw_on_release;
		$lock->release_result   = $release_result;

		$result = $this->install_ready_plugin(
			$this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), 7, $lock )
		);

		self::assert_cleanup_failure(
			$result,
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			)
		);
		self::assertSame( 1, $lock->release_calls );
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

		$result = $this->install_ready_plugin( $this->facade( $plugins, $executor ) );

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

	private function install_ready_plugin(
		NativeProspectiveReleaseFacade $facade,
		bool $discard_result = true
	): ProspectiveReleaseResult {
		$this->set_ready_release();
		if ( ! $discard_result ) {
			$this->ready_acquisition()->discard_result = false;
		}

		return $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable' );
	}

	/**
	 * @param list<list<object>> $rows_by_read
	 * @return array{SequencedSourceGuardDatabase, RepositorySourceGuard}
	 */
	private function source_guard_with_reads( array $rows_by_read ): array {
		$database = new SequencedSourceGuardDatabase( $rows_by_read );

		return array( $database, new RepositorySourceGuard( $database, $this->createStub( Database::class ) ) );
	}

	private static function conflict_row(): object {
		return (object) array(
			'type'                   => 2,
			'package'                => 'other/other.php',
			'source'                 => PackageSource::RELEASE_ASSET->value,
			'provider'               => 'gh',
			'provider_repository_id' => '123456789',
		);
	}

	private static function failed_executor(
		FailureReason $reason,
		?string $detail = null,
		bool $mark_installed = false
	): ProspectiveExecutor {
		$executor                 = new ProspectiveExecutor();
		$executor->mark_installed = $mark_installed;
		$executor->result         = CorePackageExecutionResult::failed( $reason, $detail );

		return $executor;
	}

	/** @param array<string, mixed>|null $expected_data */
	private static function assert_cleanup_failure( ProspectiveReleaseResult $result, ?array $expected_data = null ): void {
		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		if ( null !== $expected_data ) {
			self::assertSame( $expected_data, $result->data() );
		}
	}

	private function assert_uncertain_outcome(
		ProspectiveReleaseResult $result,
		ProspectivePluginRepository $plugins,
		?string $expected_event = null
	): void {
		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertSame( array( 'identifier' => 'example/example.php' ), $result->data() );
		self::assertSame( 0, $plugins->adoption_calls );
		if ( null === $expected_event ) {
			return;
		}
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"outcome_code":"management_state_uncertain"', $lines[0] );
		self::assertStringContainsString( '"event":"' . $expected_event . '"', $lines[0] );
	}

	private static function create_temp_directory( string $path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable directory owned by the isolated destination-probe test.
		return mkdir( $path, 0700, true );
	}

	private static function set_directory_mode( string $path, int $mode ): bool {
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Toggle permissions on the disposable plugin root in the isolated destination-probe test.
		return chmod( $path, $mode );
	}

	private static function remove_temp_directory( string $path ): void {
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable directory in isolated destination-probe cleanup.
		rmdir( $path );
	}
}
