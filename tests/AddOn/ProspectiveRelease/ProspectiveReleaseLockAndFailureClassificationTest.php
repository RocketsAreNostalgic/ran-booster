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
use PHPUnit\Framework\Attributes\TestWith;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\AddOn\TempFixtureFiles;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;

/**
 * Verifies lock-boundary re-checks, cleanup failure escalation, destination-probe uncertainty, and adoption persistence failures.
 */
final class ProspectiveReleaseLockAndFailureClassificationTest extends NativeProspectiveReleaseFacadeTestCase {

	#[TestWith( array( 'installed', 'package_already_exists' ), 'identity_appears_after_lock' )]
	#[TestWith( array( 'wp_pusher', 'install_failed' ), 'wp_pusher_activated_after_lock' )]
	public function test_state_change_after_lock_acquisition_stops_before_handoff( string $change, string $expected_code ): void {
		$this->lock->on_acquire = function () use ( $change ): void {
			if ( 'installed' === $change ) {
				$this->plugins->installed = true;
			} else {
				$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
			}
		};

		self::assert_refused( $this->install_ready_plugin( $this->facade() ), $expected_code );
		self::assertSame( array( 0, 1, 1 ), array( $this->ready_acquisition()->handoff_calls, $this->ready_acquisition()->discard_calls, $this->lock->release_calls ) );
		$this->assert_no_mutation();
	}

	#[TestWith( array( 2, true, false, 1, 1, 3 ), 'after lock when lock release fails' )]
	#[TestWith( array( 1, false, true, 0, 0, 2 ), 'before lock when discard fails' )]
	public function test_conflict_with_cleanup_failure_escalates_to_cleanup_failure(
		int $empty_reads_before_conflict,
		bool $discard_result,
		bool $release_result,
		int $expected_acquires,
		int $expected_releases,
		int $expected_reads
	): void {
		$reads                       = array_fill( 0, $empty_reads_before_conflict, array() );
		$reads[]                     = array( self::conflict_row( 'other/other.php' ) );
		[ $database, $source_guard ] = $this->source_guard_with_reads( $reads );
		$this->lock->release_result  = $release_result;

		self::assert_cleanup_failure( $this->install_ready_plugin( $this->facade( source_guard: $source_guard ), discard_result: $discard_result ), array() );
		self::assertSame( array( $expected_acquires, $expected_releases, 0, 1, $expected_reads ), array( $this->lock->acquire_calls, $this->lock->release_calls, $this->ready_acquisition()->handoff_calls, $this->ready_acquisition()->discard_calls, $database->reads ) );
		$this->assert_no_mutation();
	}

	#[TestWith( array( 1, 0, 0 ), 'before_lock' )]
	#[TestWith( array( 2, 1, 1 ), 'after_lock' )]
	public function test_unavailable_relationship_stops_without_mutation( int $empty_reads_before_unavailable, int $expected_acquire_calls, int $expected_release_calls ): void {
		$reads              = array_fill( 0, $empty_reads_before_unavailable, array() );
		$reads[]            = array( (object) array() );
		[ , $source_guard ] = $this->source_guard_with_reads( $reads );

		self::assertSame( 'release_unavailable', $this->install_ready_plugin( $this->facade( source_guard: $source_guard ) )->code() );
		self::assertSame( array( $expected_acquire_calls, $expected_release_calls ), array( $this->lock->acquire_calls, $this->lock->release_calls ) );
		$this->assert_no_mutation();
	}

	/** @param array<string, mixed>|null $expected_data */
	#[TestWith( array( 'unrelated_activation', true, 'installed', 1, null, null, false ), 'unrelated concurrent activation allows adoption' )]
	#[TestWith( array( 'target_activation', false, 'installed_but_unmanaged', 0, null, null, false ), 'target activation blocks adoption' )]
	#[TestWith(
		array(
			'wrong_version',
			false,
			'installed_but_unmanaged',
			0,
			array(
				'identifier' => 'example/example.php',
				'version'    => '9.9.9',
			),
			null,
			false,
		),
		'wrong installed version reports actual identity'
	)]
	#[TestWith( array( 'core_fail_present', false, 'installed_but_unmanaged', 0, null, null, false ), 'core failure with package present' )]
	#[TestWith( array( 'core_fail_absent', false, 'wordpress_failed', 0, null, '"step":"prospective_release_install","operation":"plugin","outcome_code":"wordpress_failed","event":"incompatible_archive"', false ), 'core failure with absent target logs detail' )]
	#[TestWith( array( 'absent_unrelated_activation', false, 'wordpress_failed', 0, array(), '"outcome_code":"wordpress_failed"', true ), 'absent target ignores unrelated activation' )]
	public function test_post_execution_outcomes_classify_presence_activation_version_and_failures(
		string $scenario,
		bool $expected_success,
		string $expected_code,
		int $expected_adoptions,
		?array $expected_data,
		?string $expected_log,
		bool $forbid_event_key
	): void {
		match ( $scenario ) {
			'unrelated_activation'        => $this->executor->on_install       = static function (): void {
				$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'unrelated/unrelated.php' );
			},
			'target_activation'           => $this->executor->on_install       = static function (): void {
				$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'example/example.php' );
			},
			'wrong_version'               => $this->plugins->installed_version = '9.9.9',
			'core_fail_present'           => $this->executor->result           = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED ),
			'core_fail_absent'            => ( function (): void {
				$this->executor->mark_installed = false;
				$this->executor->result         = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, 'incompatible_archive' );
			} )(),
			'absent_unrelated_activation' => ( function (): void {
				$this->executor->mark_installed = false;
				$this->executor->result         = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED );
				$this->executor->on_install     = static function (): void {
					$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'unrelated/unrelated.php' );
				};
			} )(),
			default                       => null,
		};

		$result = $this->install_ready_plugin( $this->facade() );

		self::assertSame( $expected_success, $result->successful() );
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( $expected_adoptions, $this->plugins->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		if ( ! $expected_success ) {
			self::assertSame( array(), Recorder::fired(), 'An install Booster could not adopt is not a managed install.' );
		}
		if ( null !== $expected_data ) {
			self::assertSame( $expected_data, $result->data() );
		}
		if ( null !== $expected_log ) {
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines );
			self::assertStringContainsString( $expected_log, $lines[0] );
			if ( $forbid_event_key ) {
				self::assertStringNotContainsString( '"event"', $lines[0] );
			}
		}
	}

	public function test_lock_acquisition_exception_reports_updater_cleanup_failure(): void {
		$this->lock->throw_on_acquire = true;

		self::assert_cleanup_failure( $this->install_ready_plugin( $this->facade(), discard_result: false ) );
		self::assertSame( array( 1, 0 ), array( $this->ready_acquisition()->discard_calls, $this->lock->release_calls ) );
		self::assertFileExists( (string) $this->artifact_path );
	}

	public function test_wordpress_uncertain_failure_escalates_to_management_state_uncertain_with_identifier(): void {
		$this->executor->mark_installed = false;
		$this->executor->result         = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN );

		$this->assert_uncertain_outcome( $this->install_ready_plugin( $this->facade() ), 'wordpress_uncertain' );
	}

	#[TestWith( array( false, 'destination_exists' ), 'remaining' )]
	#[TestWith( array( true, 'destination_check_failed' ), 'unreadable' )]
	public function test_failed_install_with_remaining_or_unreadable_destination_escalates_to_management_state_uncertain( bool $throw_on_probe, string $expected_event ): void {
		$installed_called               = false;
		$this->executor->mark_installed = false;
		$this->executor->result         = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' );
		$this->executor->on_install     = static function () use ( &$installed_called ): void {
			$installed_called = true;
		};
		$destination_exists             = static function () use ( &$installed_called, $throw_on_probe ): bool {
			if ( ! $installed_called ) {
				return false;
			}
			return $throw_on_probe ? throw new \RuntimeException( 'stat failed' ) : true;
		};

		$this->assert_uncertain_outcome( $this->install_ready_plugin( $this->facade( destination_exists: $destination_exists ) ), $expected_event );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_real_production_destination_probe_fails_closed_when_plugin_root_is_unreadable_with_partial_directory(): void {
		$plugin_root = sys_get_temp_dir() . '/ran-booster-prospective-unreadable-' . bin2hex( random_bytes( 6 ) );
		self::assertTrue( TempFixtureFiles::make_dir( $plugin_root ) );
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', $plugin_root );
		}

		$partial_dir = $plugin_root . '/example';
		try {
			$this->executor->mark_installed = false;
			$this->executor->result         = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' );
			$locked_root                    = false;
			$this->executor->on_install     = static function () use ( $plugin_root, $partial_dir, &$locked_root ): void {
				TempFixtureFiles::make_dir( $partial_dir );
				$locked_root = self::set_directory_mode( $plugin_root, 0000 );
			};

			$result = $this->install_ready_plugin( $this->facade( use_default_destination_probe: true ) );

			self::assertTrue( $locked_root );
			if ( is_readable( $plugin_root ) ) {
				self::markTestSkipped( 'chmod 0000 remains readable under the current user (e.g. root).' );
			}
			$this->assert_uncertain_outcome( $result, 'destination_check_failed' );
		} finally {
			self::set_directory_mode( $plugin_root, 0700 );
			TempFixtureFiles::remove_path( $plugin_root );
		}
	}

	public function test_unreadable_installed_target_reports_bounded_uncertainty(): void {
		$this->plugins->installed_package_available = false;

		$this->assert_uncertain_outcome( $this->install_ready_plugin( $this->facade() ) );
	}

	#[TestWith( array( true, true ), 'release_exception' )]
	#[TestWith( array( false, false ), 'release_returns_false' )]
	public function test_lock_release_failure_converts_installed_outcome_to_cleanup_failure( bool $throw_on_release, bool $release_result ): void {
		$this->lock->throw_on_release = $throw_on_release;
		$this->lock->release_result   = $release_result;

		self::assert_cleanup_failure(
			$this->install_ready_plugin( $this->facade() ),
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			)
		);
		self::assertSame( 1, $this->lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_persistence_failure_after_install_reports_management_state_uncertain(): void {
		$this->plugins->adoption_result = PackageMutationResult::failed(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_write_failed',
			'The release management record could not be saved.',
			true
		);

		self::assert_refused(
			$this->install_ready_plugin( $this->facade() ),
			'installed_but_unmanaged',
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			)
		);
		self::assertSame( array( 1, 1 ), array( $this->executor->install_calls, $this->plugins->adoption_calls ) );
		self::assertSame( PackageSource::RELEASE_ASSET, $this->plugins->adopted_package?->get_source() );
		self::assertSame( DeploymentPolicy::MANUAL, $this->plugins->adopted_package->get_deployment_policy() );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	private function install_ready_plugin( NativeProspectiveReleaseFacade $facade, bool $discard_result = true ): ProspectiveReleaseResult {
		$this->set_ready_release()->discard_result = $discard_result;

		return $this->install_release( $facade );
	}

	/**
	 * @param list<list<object>> $rows_by_read
	 * @return array{ProspectiveSourceGuardDatabase, RepositorySourceGuard}
	 */
	private function source_guard_with_reads( array $rows_by_read ): array {
		$database = new ProspectiveSourceGuardDatabase( $rows_by_read );

		return array( $database, new RepositorySourceGuard( $database, $this->createStub( Database::class ) ) );
	}

	/** @param array<string, mixed>|null $expected_data */
	private static function assert_cleanup_failure( ProspectiveReleaseResult $result, ?array $expected_data = null ): void {
		self::assert_refused( $result, 'installation_cleanup_failed', $expected_data );
		self::assertSame( array(), Recorder::fired() );
	}

	private function assert_uncertain_outcome( ProspectiveReleaseResult $result, ?string $expected_event = null ): void {
		self::assert_refused( $result, 'management_state_uncertain', array( 'identifier' => 'example/example.php' ) );
		self::assertSame( 0, $this->plugins->adoption_calls );
		if ( null === $expected_event ) {
			return;
		}
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"outcome_code":"management_state_uncertain"', $lines[0] );
		self::assertStringContainsString( '"event":"' . $expected_event . '"', $lines[0] );
	}

	private static function set_directory_mode( string $path, int $mode ): bool {
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Toggle permissions on the disposable plugin root in the isolated destination-probe test.
		return chmod( $path, $mode );
	}
}
