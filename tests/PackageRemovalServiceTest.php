<?php
/**
 * Tests for removing and forgetting managed packages under the shared updater lock.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests;

require_once __DIR__ . '/Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/Support/WPError.php';
require_once __DIR__ . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/RepositoryProvider/SelectionContextDatabase.php';

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\{After, Before, DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\{Booster, Dashboard, ManagedRepository, Package, PackageOperation, PackageOperationService, PackageSource, Plugin, Theme};
use RAN\Deployment\{DeploymentAttempt, DeploymentAttemptRepository, DeploymentCoordinator, DeploymentPolicy, DeploymentRequest, DeploymentState, PackageMutationGuard, RepositoryBranchCheckEvidenceStore};
use RAN\Logging\{BoosterLogger, TemporaryDebugCapture};
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalResult, PackageRemovalService};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\{CredentialUsageReader, Database, PackageMutationResult, PackageStorageOperation, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\PackageOperation\OperationTheme;
use RAN\Tests\Support\{AssertsExceptions, BranchActivityConnection, RepositorySourceGuardDatabase};
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RAN\WordPress\{SwitchToReleasesCheckStore, WordPressUpdaterLock};
use RuntimeException;

/** Verifies PackageRemovalService unlink, deletion, recovery, lock, notice, activity, and logging contracts. */
final class PackageRemovalServiceTest extends TestCase {
	use AssertsExceptions;

	#[Before]
	protected function set_up_removal_globals(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_repository_admin_translations']    = array();
		$GLOBALS['ran_booster_test_status_header']               = null;
	}

	#[After]
	protected function tear_down_removal_globals(): void {
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_package_mutation_guard_multisite'], $GLOBALS['ran_booster_repository_admin_translations'], $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_deletion_uses_physical_target_absence_instead_of_installed_metadata(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'partial', 'gone-false', 'gone-throw', 'replacement', 'capture-failure', 'observation-failure' ) as $state ) {
				$fixture                            = $this->fixture();
				$presence_reads                     = 0;
				$fixture->capture_fails             = 'capture-failure' === $state;
				$fixture->physical_presence         = static function ( string $target_type ) use ( $state, &$presence_reads ): bool {
					unset( $target_type );
					++$presence_reads;
					if ( 'observation-failure' === $state ) {
						throw new RuntimeException( 'Physical root observation unavailable.' );
					}
					return 'partial' === $state || ( 'replacement' === $state && $presence_reads > 1 );
				};
				$fixture->delete_callbacks[ $type ] = static function () use ( $fixture, $type, $state ): bool {
					// Metadata disappears in partial deletion, but can stay cached after full deletion.
					$fixture->installed[ $type ] = 'partial' !== $state;
					if ( 'gone-throw' === $state ) {
						throw new RuntimeException( 'Native hook threw after physical deletion.' );
					}
					return 'gone-false' !== $state;
				};
				$result                             = $fixture->execute( 'unlink-delete-' . $type );

				self::assertSame(
					match ( $state ) {
						'partial'                                             => 'files_still_present',
						'replacement', 'capture-failure', 'observation-failure' => 'management_state_uncertain',
						default                                               => '',
					},
					$result->outcome_code
				);
				self::assertSame( in_array( $state, array( 'gone-false', 'gone-throw' ), true ), $fixture->unlinked[ $type ] );
				self::assertSame( 'capture-failure' === $state ? DeploymentPolicy::MANUAL : DeploymentPolicy::DISABLED, $fixture->package( $type )->get_deployment_policy() );
			}
		}
	}

	public function test_recovery_bypasses_corrupt_hydration_for_each_source_and_type(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ) as $source ) {
				$fixture    = $this->fixture();
				$package    = $fixture->package( $type );
				$identifier = (string) $package->get_identifier();
				$package->set_source( $source, 7 );
				$fixture->hydrate_fails = true;
				$confirmation           = $fixture->service->recovery_confirmation( $type, $identifier );
				$fixture->service->recover( $type, $identifier, $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );

				self::assertTrue( $fixture->unlinked[ $type ] );
				self::assertTrue( $fixture->installed[ $type ] );
				self::assertSame( array(), $fixture->events );
				self::assertSame( array( $type . ':' . $identifier ), $fixture->invalidated );
			}
		}
	}

	public function test_recovery_rejects_changed_installed_target_and_record(): void {
		foreach ( array( 'installed', 'record', 'lifetime' ) as $change ) {
			$fixture      = $this->fixture();
			$confirmation = $fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
			match ( $change ) {
				'installed' => $fixture->fingerprint       = 'replaced',
				'record'    => $fixture->record_digest     = 'changed',
				'lifetime'  => $fixture->replacement_token = 'gh:R_example:22222222-2222-4222-8222-222222222222',
			};

			$this->assert_recover_throws( $fixture, $confirmation, 'A changed confirmation target must be rejected.' );
			self::assertFalse( $fixture->unlinked['plugin'] );
			self::assertSame( array(), $fixture->invalidated );
		}
	}

	public function test_recovery_rejects_uncertain_work_storage_and_releases_lock(): void {
		$database             = new AttemptRepositoryDatabase();
		$fixture              = $this->fixture( attempts: $this->attempts( $database ) );
		$confirmation         = $fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
		$database->fail_reads = true;

		$this->assert_recover_throws( $fixture, $confirmation, 'Unresolved target work must prevent recovery.' );
		self::assertFalse( $fixture->unlinked['plugin'] );
		self::assertNotEmpty( $database->queries );
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $fixture->lock_events );
	}

	public function test_pre_existing_managed_listed_extension_can_unlink_and_recover_but_cannot_delete_while_core_stays_blocked(): void {
		$extension = 'ran-booster-bitbucket/ran-booster-bitbucket.php';

		// Non-destructive unlink removes the stale management row without touching extension files.
		$unlink_fixture = $this->fixture( plugin_file: $extension );
		$unlink_result  = $unlink_fixture->execute( 'unlink-plugin' );
		self::assertSame( 'unlinked', $unlink_result->status );
		self::assertTrue( $unlink_fixture->unlinked['plugin'] );
		self::assertTrue( $unlink_fixture->installed['plugin'] );

		// Registered recovery confirmation and execution succeed for a pre-existing managed extension.
		$recovery_fixture = $this->fixture( plugin_file: $extension );
		$confirmation     = $recovery_fixture->service->recovery_confirmation( 'plugin', $extension );
		$recovery_fixture->service->recover( 'plugin', $extension, $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
		self::assertTrue( $recovery_fixture->unlinked['plugin'] );
		self::assertTrue( $recovery_fixture->installed['plugin'] );

		// Unregistered recovery also succeeds for a pre-existing managed extension record.
		$unregistered_fixture                      = $this->fixture( plugin_file: $extension );
		$unregistered_fixture->installed['plugin'] = false;
		$unregistered_confirmation                 = $unregistered_fixture->service->unregistered_recovery_confirmation( 'plugin', $extension );
		$unregistered_fixture->service->recover_unregistered( 'plugin', $extension, $unregistered_confirmation['adoption_token'], $unregistered_confirmation['digest'] );
		self::assertTrue( $unregistered_fixture->unlinked['plugin'] );

		// Destructive unlink-and-delete remains strictly blocked for listed extensions.
		$delete_fixture = $this->fixture( plugin_file: $extension );
		self::assert_throws(
			RuntimeException::class,
			static fn () => $delete_fixture->execute( 'unlink-delete-plugin' ),
			'Destructive deletion of a listed extension must remain blocked.',
			'Booster cannot manage its own plugin files.'
		);
		self::assertFalse( $delete_fixture->unlinked['plugin'] );
		self::assertTrue( $delete_fixture->installed['plugin'] );

		// Booster Core itself remains blocked across recovery confirmation, unlink, and unlink-and-delete.
		$core_fixture = $this->fixture( plugin_file: PackageMutationGuard::BOOSTER_PLUGIN_FILE );
		foreach ( array(
			'recovery_confirmation'              => static fn () => $core_fixture->service->recovery_confirmation( 'plugin', PackageMutationGuard::BOOSTER_PLUGIN_FILE ),
			'unregistered_recovery_confirmation' => static fn () => $core_fixture->service->unregistered_recovery_confirmation( 'plugin', PackageMutationGuard::BOOSTER_PLUGIN_FILE ),
			'unlink-plugin'                      => static fn () => $core_fixture->execute( 'unlink-plugin' ),
			'unlink-delete-plugin'               => static fn () => $core_fixture->execute( 'unlink-delete-plugin' ),
		) as $label => $call ) {
			self::assert_throws( RuntimeException::class, $call, 'Booster Core must remain blocked for ' . $label, 'Booster cannot manage its own plugin files.' );
		}
	}

	public function test_recovery_review_refuses_missing_running_or_unreadable_work_state_before_offering_confirmation(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'missing', 'running', 'unreadable' ) as $state ) {
				$identifier = 'plugin' === $type ? 'example/example.php' : 'example';
				$database   = new AttemptRepositoryDatabase();
				if ( 'running' === $state ) {
					$database->rows = array( $this->running_attempt_row( $type ) );
					self::assertSame( DeploymentState::RUNNING, DeploymentAttempt::from_database( $database->rows[0] )->get_state() );
				} elseif ( 'unreadable' === $state ) {
					$database->fail_reads = true;
				}
				$fixture          = $this->fixture( attempts: 'missing' === $state ? null : $this->attempts( $database ), omit_attempts: 'missing' === $state );
				$expected_message = match ( $state ) {
					'missing' => 'The recovery operation state is unavailable.',
					'running' => 'Unresolved deployment work prevents recovery.',
					default   => null,
				};

				self::assert_throws( RuntimeException::class, static fn (): mixed => $fixture->service->recovery_confirmation( $type, $identifier ), 'Unverified work state must prevent a removal confirmation.', $expected_message );
				self::assertFalse( $fixture->unlinked['plugin'] );
				self::assertFalse( $fixture->unlinked['theme'] );
				self::assertSame( array(), $fixture->events );
				self::assertSame( array(), $fixture->invalidated );
				self::assertSame( array(), $fixture->lock_events );
			}
		}
	}

	public function test_removal_requires_exact_confirmation_and_source_revision(): void {
		$fixture = $this->fixture();
		foreach ( array( array( 'confirm_package_removal' => '0' ), array( 'expected_source_revision' => '01' ), array( 'expected_source_revision' => '0' ), array( 'file' => '../example/example.php' ), array( 'file' => 'example/example.txt' ) ) as $override ) {
			self::assert_throws( InvalidArgumentException::class, static fn (): PackageOperation => PackageOperation::from_input( 'unlink-plugin', $fixture->input( 'plugin', $override ) ), 'Expected an invalid removal request.' );
		}

		$operation = PackageOperation::from_input( 'unlink-delete-plugin', $fixture->input() );
		self::assertSame( 'unlink-and-delete', $operation->operation );
		self::assertSame( 7, $operation->get_expected_source_revision() );
	}

	public function test_stale_revision_changes_nothing(): void {
		$fixture = $this->fixture();
		self::assert_failed( $fixture->execute( 'unlink-delete-plugin', array( 'expected_source_revision' => '6' ) ), 'stale' );
		$this->assert_unchanged_refusal( $fixture );
	}

	public function test_mismatched_adoption_token_refuses_before_removal_or_deletion(): void {
		foreach ( array( 'unlink-delete-plugin', 'unlink-delete-theme', 'unlink-plugin', 'unlink-theme' ) as $action ) {
			$type = str_ends_with( $action, '-theme' ) ? 'theme' : 'plugin';
			foreach ( array( 'gh:R_example:22222222-2222-4222-8222-222222222222', '' ) as $token ) {
				$fixture = $this->fixture();
				$fixture->remove_files_on_delete( $type );

				self::assert_failed( $fixture->execute( $action, array( 'expected_adoption_token' => $token ) ), 'stale' );
				$this->assert_unchanged_refusal( $fixture, $type );
			}
		}
	}

	public function test_confirmed_unlink_leaves_package_files_installed_and_uses_shared_lock(): void {
		$fixture = $this->fixture();

		self::assertSame( 'unlinked', $fixture->execute( 'unlink-plugin' )->status );
		self::assertTrue( $fixture->unlinked['plugin'] );
		self::assertTrue( $fixture->installed['plugin'] );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertSame( array(), $fixture->events );
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $fixture->lock_events );
	}

	#[TestWith( array( false, false, true, false ), 'confirmed unlink clears evidence' )]
	#[TestWith( array( true, false, false, false ), 'failed unlink conservatively invalidates evidence' )]
	#[TestWith( array( false, true, true, true ), 'optional clear failure does not block unlink' )]
	public function test_unlink_branch_evidence_handling( bool $unlink_fails, bool $clear_fails, bool $expect_unlinked, bool $expect_evidence_remains ): void {
		$evidence = $this->evidence_store( clear_fails: $clear_fails );
		$fixture  = $this->fixture( evidence: $evidence );
		$this->record_verified_evidence( $evidence, 'plugin', $fixture->plugin );
		self::assertNotNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );

		if ( $unlink_fails ) {
			$fixture->unlink_failure = true;
			self::assert_throws( RuntimeException::class, static fn (): PackageRemovalResult => $fixture->execute( 'unlink-plugin' ), 'Failed unlink should preserve the invalidated branch evidence state.', 'Fixture unlink failed.' );
		} else {
			self::assertSame( 'unlinked', $fixture->execute( 'unlink-plugin' )->status );
		}

		self::assertSame( $expect_unlinked, $fixture->unlinked['plugin'] );
		if ( $expect_evidence_remains ) {
			self::assertNotNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
			self::assertSame( array( 'plugin:example/example.php' ), $fixture->invalidated );
		} else {
			self::assertNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
		}
	}

	public function test_changed_or_preflight_replaced_lock_token_refuses_before_removal(): void {
		foreach ( array( false, true ) as $during_preflight ) {
			$fixture = $this->fixture();
			if ( $during_preflight ) {
				$fixture->on_installed_fingerprint = static function () use ( $fixture ): void {
					$fixture->lock_current = 'replacement-lock';
				};
			} else {
				$fixture->lock_current = 'replacement-lock';
			}

			self::assertSame( 'operation_in_progress', $fixture->execute( 'unlink-plugin' )->outcome_code );
			self::assertFalse( $fixture->unlinked['plugin'] );
		}
	}

	public function test_lost_or_replaced_updater_lock_refuses_before_deletion(): void {
		foreach ( array(
			'plugin' => array( 'plugin_path', 'plugin_shared', 'plugin_dependents' ),
			'theme'  => array( 'theme_path', 'theme_blocker' ),
		) as $type => $expected_preflight_events ) {
			foreach ( array( 'replaced', 'lost' ) as $loss_mode ) {
				$fixture = $this->fixture();
				if ( 'plugin' === $type ) {
					$fixture->plugin_active = true;
				}
				$fixture->remove_files_on_delete( $type );
				$fixture->on_deletion_postcondition = static function () use ( $fixture, $loss_mode ): void {
					if ( 'replaced' === $loss_mode ) {
						$fixture->lock_current = 'replacement-lock';
					} else {
						$fixture->lock_available = false;
					}
				};

				self::assert_failed( $fixture->execute( 'unlink-delete-' . $type ), 'operation_in_progress' );
				$this->assert_unchanged_refusal( $fixture, $type, $expected_preflight_events );
			}
		}
	}

	public function test_unlink_rejects_source_revision_change_during_locked_recovery(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$fixture                           = $this->fixture();
			$package                           = $fixture->package( $type );
			$fingerprint_reads                 = 0;
			$fixture->on_installed_fingerprint = static function () use ( $package, &$fingerprint_reads ): void {
				if ( 2 === ++$fingerprint_reads ) {
					$package->set_source( PackageSource::BRANCH, 8 );
				}
			};

			self::assert_throws( RuntimeException::class, static fn (): PackageRemovalResult => $fixture->execute( 'unlink-' . $type ), 'A source revision change during locked unlink recovery must be rejected.', 'The managed source changed after confirmation.' );
			self::assertSame( 2, $fingerprint_reads );
			self::assertFalse( $fixture->unlinked[ $type ] );
			self::assertTrue( $fixture->installed[ $type ] );
			self::assertSame( DeploymentPolicy::MANUAL, $package->get_deployment_policy() );
			self::assertSame( 8, $package->get_source_revision() );
			self::assertSame( array(), $fixture->events );
			self::assertSame( array(), $fixture->invalidated );
			self::assertSame( array( 'acquire', 'release:fixture-lock' ), $fixture->lock_events );
		}
	}

	public function test_ordinary_removals_and_recovery_refuse_live_or_malformed_locks_and_reclaim_expired_locks(): void {
		$previous_database = $GLOBALS['wpdb'] ?? null;
		$database          = new AttemptRepositoryDatabase();
		$real_lock_fixture = fn (): RemovalFixture => $this->fixture( attempts: $this->attempts( $database ), lock: new WordPressUpdaterLock() );
		$this->set_wpdb( $database );
		try {
			foreach ( array( 'malformed', (string) ( time() + 600 ) ) as $held ) {
				foreach ( array( 'unlink-plugin', 'unlink-delete-plugin' ) as $action ) {
					$fixture                                    = $real_lock_fixture();
					$database->option_rows['auto_updater.lock'] = $held;

					self::assertSame( 'operation_in_progress', $fixture->execute( $action )->outcome_code );
					self::assertSame( $held, $database->option_rows['auto_updater.lock'] );
					// The refused Unlink leaves the holder its read observed for the failure notice to name.
					self::assertSame( $held, WordPressUpdaterLock::take_refusal() );
					$this->assert_package_unchanged( $fixture );
					self::assertSame( array(), $fixture->events );
				}

				$fixture                                    = $real_lock_fixture();
				$confirmation                               = $fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
				$database->option_rows['auto_updater.lock'] = $held;
				$this->assert_recover_throws( $fixture, $confirmation, 'A live or malformed updater lock admitted legacy recovery.' );
				self::assertSame( $held, $database->option_rows['auto_updater.lock'] );
				self::assertFalse( $fixture->unlinked['plugin'] );
			}

			// Valid hour-old expired locks are reclaimed cleanly under PU-039's single reclaim rule.
			$expired = (string) ( time() - 7200 );
			foreach ( array( false, true ) as $via_recovery ) {
				$fixture = $real_lock_fixture();
				if ( $via_recovery ) {
					$confirmation                               = $fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
					$database->option_rows['auto_updater.lock'] = $expired;
					$fixture->recover_plugin( $confirmation );
				} else {
					$database->option_rows['auto_updater.lock'] = $expired;
					self::assertSame( 'unlinked', $fixture->execute( 'unlink-plugin' )->status );
				}
				self::assertTrue( $fixture->unlinked['plugin'] );
				self::assertArrayNotHasKey( 'auto_updater.lock', $database->option_rows );
			}
		} finally {
			$this->set_wpdb( $previous_database );
		}
	}

	#[TestWith( array( 'unlink-plugin' ), 'plain unlink' )]
	#[TestWith( array( 'unlink-delete-plugin' ), 'destructive delete' )]
	public function test_updater_lock_contention_changes_nothing( string $action ): void {
		$fixture                 = $this->fixture();
		$fixture->lock_available = false;
		$result                  = $fixture->execute( $action );

		self::assertSame( 'failed', $result->status );
		self::assertSame( 'operation_in_progress', $result->outcome_code );
		$this->assert_package_unchanged( $fixture );
	}

	public function test_plain_unlink_lock_release_failure_does_not_report_success(): void {
		$fixture                  = $this->fixture();
		$fixture->lock_releasable = false;
		$result                   = $fixture->execute( 'unlink-plugin' );

		self::assertSame( 'failed', $result->status );
		self::assertSame( 'operation_lock_failed', $result->outcome_code );
		self::assertTrue( $fixture->unlinked['plugin'] );
	}

	public function test_destructive_removal_cleans_only_target_observations_without_blocking_on_cleanup_failure(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( false, true ) as $cleanup_failure ) {
				$evidence   = $this->evidence_store( clear_fails: $cleanup_failure );
				$fixture    = $this->fixture( evidence: $evidence );
				$other_type = 'plugin' === $type ? 'theme' : 'plugin';
				$package    = $fixture->package( $type );
				$other      = $fixture->package( $other_type );
				$this->record_verified_evidence( $evidence, $type, $package );
				$observed_package = clone $package;
				$this->record_verified_evidence( $evidence, $other_type, $other );
				$fixture->cleanup_fails = $cleanup_failure;
				$fixture->remove_files_on_delete( $type );

				self::assertSame( 'deleted', $fixture->execute( 'unlink-delete-' . $type )->status );
				self::assertTrue( $fixture->unlinked[ $type ] );
				self::assertSame( array( $type . ':' . $package->get_identifier() ), $fixture->invalidated );
				self::assertNotNull( $evidence->find( $other_type, $other, 'profile-a' ) );
				if ( ! $cleanup_failure ) {
					self::assertNull( $evidence->find( $type, $observed_package, 'profile-a' ) );
				}
			}
		}
	}

	public function test_management_only_unlink_does_not_apply_destructive_path_restrictions(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$fixture                   = $this->fixture();
			$fixture->plugin_safe_path = false;
			$fixture->theme_safe_path  = false;

			self::assertSame( 'unlinked', $fixture->execute( 'unlink-' . $type )->status );
			self::assertSame( array(), $fixture->events );
		}
	}

	/** @param list<string> $expected_events */
	#[TestWith( array( 'plugin', true, array( 'plugin_path', 'plugin_shared', 'plugin_dependents', 'plugin_active', 'plugin_deactivate', 'plugin_active', 'plugin_delete' ) ), 'active plugin' )]
	#[TestWith( array( 'theme', false, array( 'theme_path', 'theme_blocker', 'theme_delete' ) ), 'theme' )]
	public function test_package_deletion_disables_verifies_and_unlinks_under_shared_lock( string $type, bool $plugin_active, array $expected_events ): void {
		$fixture                = $this->fixture();
		$fixture->plugin_active = $plugin_active;
		$fixture->remove_files_on_delete( $type );

		self::assertSame( 'deleted', $fixture->execute( 'unlink-delete-' . $type )->status );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->package( $type )->get_deployment_policy() );
		self::assertSame( 8, $fixture->package( $type )->get_source_revision() );
		self::assertTrue( $fixture->unlinked[ $type ] );
		self::assertSame( $expected_events, $fixture->events );
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $fixture->lock_events );
	}

	/** @param list<string> $expected_events */
	#[TestWith( array( false, false, false, 'unsafe_path', array( 'plugin_path' ) ), 'unsafe path' )]
	#[TestWith( array( true, true, false, 'shared_plugin_directory', array( 'plugin_path', 'plugin_shared' ) ), 'shared directory' )]
	#[TestWith( array( true, false, true, 'active_dependents', array( 'plugin_path', 'plugin_shared', 'plugin_dependents' ) ), 'active dependents' )]
	public function test_unsafe_plugin_deletion_preconditions_change_nothing( bool $safe_path, bool $shared_directory, bool $active_dependents, string $outcome_code, array $expected_events ): void {
		$fixture                           = $this->fixture();
		$fixture->plugin_safe_path         = $safe_path;
		$fixture->plugin_shared_directory  = $shared_directory;
		$fixture->plugin_active_dependents = $active_dependents;

		self::assertSame( $outcome_code, $fixture->execute( 'unlink-delete-plugin' )->outcome_code );
		$this->assert_package_unchanged( $fixture );
		self::assertSame( $expected_events, $fixture->events );
	}

	#[TestWith( array( 'deactivation_failed', 'failed', 'deactivation_failed', false, false ), 'failed deactivation stops before delete' )]
	#[TestWith( array( 'files_still_present', 'failed', 'files_still_present', false, true ), 'reported deletion must remove files' )]
	#[TestWith( array( 'verified_absence_false_return', 'deleted', '', true, true ), 'verified absence overrides false wp return' )]
	#[TestWith( array( 'unlink_failed_after_delete', 'failed', 'management_state_uncertain', false, true ), 'deleted files with failed unlink stays bounded' )]
	public function test_plugin_post_disable_deletion_outcomes( string $scenario, string $expected_status, string $expected_outcome_code, bool $expected_unlinked, bool $expects_delete_call ): void {
		$fixture = $this->fixture();
		if ( 'deactivation_failed' === $scenario ) {
			$fixture->plugin_active             = true;
			$fixture->deactivation_stays_active = true;
		} elseif ( 'files_still_present' === $scenario ) {
			$fixture->delete_callbacks['plugin'] = static fn (): bool => true;
		} elseif ( 'verified_absence_false_return' === $scenario ) {
			$fixture->remove_files_on_delete( 'plugin', false );
		} else {
			$fixture->unlink_failure = true;
			$fixture->remove_files_on_delete( 'plugin' );
		}

		$result = $fixture->execute( 'unlink-delete-plugin' );

		self::assertSame( $expected_status, $result->status );
		self::assertSame( $expected_outcome_code, $result->outcome_code );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->plugin->get_deployment_policy() );
		self::assertSame( $expected_unlinked, $fixture->unlinked['plugin'] );
		if ( ! $expects_delete_call ) {
			self::assertNotContains( 'plugin_delete', $fixture->events );
		}
	}

	#[TestWith( array( 'theme_active' ) )]
	#[TestWith( array( 'theme_parent_in_use' ) )]
	#[TestWith( array( 'theme_has_children' ) )]
	public function test_theme_safety_blocker_leaves_the_managed_theme_unchanged( string $blocker ): void {
		$fixture                = $this->fixture();
		$fixture->theme_blocker = $blocker;

		self::assertSame( $blocker, $fixture->execute( 'unlink-delete-theme' )->outcome_code );
		$this->assert_package_unchanged( $fixture, 'theme' );
		self::assertNotContains( 'theme_delete', $fixture->events );
	}

	public function test_disabled_file_modifications_prevent_any_state_change(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$fixture = $this->fixture();

		self::assert_throws( RuntimeException::class, static fn (): PackageRemovalResult => $fixture->execute( 'unlink-delete-plugin' ), 'Disabled file modifications must refuse destructive removal.' );
		$this->assert_package_unchanged( $fixture );
	}

	/** @return iterable<string, array{'plugin'|'theme', string, 'dir'|'file'|'symlink'}> */
	public static function working_copy_deletion_cases(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( array( '.git', 'dir' ), array( '.git', 'file' ), array( '.git', 'symlink' ), array( '.svn', 'dir' ), array( '.hg', 'dir' ), array( '.bzr', 'dir' ) ) as [$marker, $kind] ) {
				yield $type . ' ' . $marker . ' ' . ( 'dir' === $kind ? 'directory' : $kind ) => array( $type, $marker, $kind );
			}
		}
	}

	/**
	 * @param 'plugin'|'theme'       $type
	 * @param 'dir'|'file'|'symlink' $kind
	 */
	#[DataProvider( 'working_copy_deletion_cases' )]
	public function test_working_copy_deletion_is_refused_before_deactivation_or_file_removal( string $type, string $marker, string $kind ): void {
		$this->with_working_copy(
			$type,
			$marker,
			$kind,
			function ( string $identifier, RemovalFixture $fixture ) use ( $type ): void {
				if ( 'plugin' === $type ) {
					$fixture->plugin_active = true;
				}
				$result = $fixture->execute( 'unlink-delete-' . $type );

				self::assertSame( 'failed', $result->status );
				self::assertSame( 'working_copy', $result->outcome_code );
				$this->assert_package_unchanged( $fixture, $type );
				self::assertSame( array( $type . '_path' ), $fixture->events );
				self::assertTrue( PackageMutationGuard::is_working_copy_identifier( $type, $identifier ) );

				// Stop managing (unlink without deletion) remains permitted and leaves the working copy intact.
				self::assertSame( 'unlinked', $fixture->execute( 'unlink-' . $type )->status );
				self::assertTrue( $fixture->unlinked[ $type ] );
				self::assertTrue( PackageMutationGuard::is_working_copy_identifier( $type, $identifier ) );
			}
		);
	}

	/** @return array<string, array{string}> */
	public static function bounded_plugin_removal_failure_codes(): array {
		$codes = array( 'active_dependents', 'deactivation_failed', 'deletion_failed', 'files_still_present', 'management_state_uncertain', 'operation_in_progress', 'operation_lock_failed', 'shared_plugin_directory', 'stale', 'unsafe_path' );
		return array_combine( $codes, array_map( static fn ( string $code ): array => array( $code ), $codes ) );
	}

	#[DataProvider( 'bounded_plugin_removal_failure_codes' )]
	public function test_dashboard_maps_bounded_plugin_removal_failures_to_safe_notices( string $outcome_code ): void {
		$fixture   = $this->fixture();
		$input     = $this->configure_plugin_failure_scenario( $fixture, $outcome_code );
		$dashboard = $this->dashboard_for( $fixture );

		self::assertFalse( $dashboard->post_package_operation( 'unlink-delete-plugin', $input ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_package_removal_' . $outcome_code, $dashboard->messages[0]['code'] );
		self::assertStringNotContainsString( 'example/example.php', $dashboard->messages[0]['message'] );
	}

	/** @param 'plugin'|'theme' $type */
	#[TestWith( array( 'plugin', 'Stop managing plugin', 'Plugins screen' ), 'plugin working copy' )]
	#[TestWith( array( 'theme', 'Stop managing theme', 'Themes screen' ), 'theme working copy' )]
	public function test_dashboard_maps_working_copy_removal_failures_to_safe_package_type_notices( string $type, string $action_phrase, string $screen_phrase ): void {
		$this->with_working_copy(
			$type,
			'.git',
			'dir',
			function ( string $identifier, RemovalFixture $fixture ) use ( $type, $action_phrase, $screen_phrase ): void {
				$dashboard = $this->dashboard_for( $fixture );

				self::assertFalse( $dashboard->post_package_operation( 'unlink-delete-' . $type, $fixture->input( $type ) ) );
				self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
				self::assertCount( 1, $dashboard->messages );
				self::assertSame( 'ran_booster_package_removal_working_copy', $dashboard->messages[0]['code'] );
				self::assertStringNotContainsString( $identifier, $dashboard->messages[0]['message'] );
				foreach ( array( 'version-controlled working copy', $action_phrase, $screen_phrase ) as $phrase ) {
					self::assertStringContainsString( $phrase, $dashboard->messages[0]['message'] );
				}
			}
		);
	}

	public function test_dashboard_removal_failure_uses_contextual_package_type_translation(): void {
		$GLOBALS['ran_booster_repository_admin_translations'] = array(
			'ran-booster' => array(
				"package type\4Plugin" => 'Extension',
				'%s was disabled in Booster, but WordPress could not delete it.' => '%s a été désactivée dans Booster, mais WordPress n’a pas pu la supprimer.',
			),
		);
		$fixture   = $this->fixture();
		$input     = $this->configure_plugin_failure_scenario( $fixture, 'deletion_failed' );
		$dashboard = $this->dashboard_for( $fixture );

		self::assertFalse( $dashboard->post_package_operation( 'unlink-delete-plugin', $input ) );
		self::assertSame( 'Extension a été désactivée dans Booster, mais WordPress n’a pas pu la supprimer.', $dashboard->messages[0]['message'] );
	}

	public function test_unlink_clears_switch_to_releases_check_for_departed_identity_and_ignores_cleanup_failure(): void {
		$switch_store = new class() extends SwitchToReleasesCheckStore {
			/** @var list<string> */
			public array $cleared = array();
			public bool $fails    = false;

			public function clear_identity( string $type, string $identifier, string $token ): void {
				if ( $this->fails ) {
					throw new RuntimeException( 'Fixture switch-to-releases check clear failed.' );
				}
				$this->cleared[] = "{$type}|{$identifier}|{$token}";
			}
		};

		$fixture = $this->fixture( switch_checks: $switch_store );
		self::assertSame( 'unlinked', $fixture->execute( 'unlink-plugin' )->status );
		self::assertTrue( $fixture->unlinked['plugin'] );
		self::assertSame( array( 'plugin|example/example.php|gh:R_example:11111111-1111-4111-8111-111111111111' ), $switch_store->cleared );

		// A throwing SwitchToReleasesCheckStore cleanup must never block recovery/unlink.
		$switch_store->fails = true;
		$failing_fixture     = $this->fixture( switch_checks: $switch_store );
		self::assertSame( 'unlinked', $failing_fixture->execute( 'unlink-plugin' )->status );
		self::assertTrue( $failing_fixture->unlinked['plugin'] );
		self::assertCount( 1, $switch_store->cleared );
	}

	#[TestWith( array( 'unlink', 'unlinked', 'succeeded', 'package_unlinked' ), 'unlink succeeded' )]
	#[TestWith( array( 'unlink-and-delete', 'deleted', 'succeeded', 'package_deleted' ), 'delete succeeded' )]
	#[TestWith( array( 'unlink-and-delete', 'stale', 'failed', 'stale' ), 'stale refusal' )]
	#[TestWith( array( 'unlink-and-delete', 'deactivation_failed', 'failed', 'deactivation_failed' ), 'deactivation failed' )]
	#[TestWith( array( 'unlink-and-delete', 'files_still_present', 'failed', 'files_still_present' ), 'files still present' )]
	#[TestWith( array( 'unlink-and-delete', 'deletion_failed', 'failed', 'deletion_failed' ), 'deletion failed' )]
	#[TestWith( array( 'unlink-and-delete', 'operation_lock_failed', null, 'package_removal.unconfirmed' ), 'lock release failed' )]
	public function test_package_removal_records_activity_and_secret_free_logs( string $mode, string $scenario, ?string $expected_status, string $expected_code ): void {
		$this->with_activity_and_capture(
			function ( InMemoryActivityConnection $connection, ActivityStore $activity, TemporaryDebugCapture $capture, array &$heard ) use ( $mode, $scenario, $expected_status, $expected_code ): void {
				$fixture = $this->fixture( activity: $activity );
				if ( in_array( $scenario, array( 'unlinked', 'deleted' ), true ) ) {
					$fixture->configure_plugin_delete( present: false, return_value: true );
					$input = $fixture->input();
				} else {
					$input = $this->configure_plugin_failure_scenario( $fixture, $scenario );
				}

				$fixture->service->execute( PackageOperation::from_input( 'unlink' === $mode ? 'unlink-plugin' : 'unlink-delete-plugin', $input ) );

				self::assertCount( 1, $connection->rows );
				$expected_operation = 'unlink' === $mode ? 'package.unlink' : 'package.delete';
				self::assertSame( $expected_operation, $connection->rows[0]['operation'] );
				self::assertSame( $expected_status ?? 'incomplete', $connection->rows[0]['status'] );
				self::assertSame( $expected_code, null === $expected_status ? $connection->rows[0]['stage'] : $connection->rows[0]['reason'] );
				self::assertCount( 1, $heard );
				self::assertSame( array( $expected_operation, $expected_status ?? 'needs_attention', $expected_code ), array( $heard[0]['operation'] ?? null, $heard[0]['status'] ?? null, $heard[0]['reason'] ?? null ) );

				$lines = self::captured_lines( $capture );
				self::assertNotEmpty( $lines );
				$last = end( $lines );
				self::assertIsString( $last );
				self::assert_log_contains_target( $last, 'unlink' === $mode ? 'package_unlink' : 'package_delete' );
			}
		);
	}

	public function test_package_recovery_records_activity_and_secret_free_logs(): void {
		$this->with_activity_and_capture(
			function ( InMemoryActivityConnection $connection, ActivityStore $activity, TemporaryDebugCapture $capture ): void {
				$recovery_fixture = $this->fixture( activity: $activity );
				$confirmation     = $recovery_fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
				$recovery_fixture->recover_plugin( $confirmation );
				self::assertCount( 1, $connection->rows );
				self::assertSame( array( 'package.unlink', 'succeeded', 'package_recovery_unlinked' ), array( $connection->rows[0]['operation'], $connection->rows[0]['status'], $connection->rows[0]['reason'] ) );

				// Thrown ordinary unlink vs failed recovery emit distinct closed Activity reasons.
				$failing_fixture                 = $this->fixture( activity: $activity );
				$failing_fixture->unlink_failure = true;
				self::assert_throws( RuntimeException::class, static fn (): PackageRemovalResult => $failing_fixture->execute( 'unlink-plugin' ), 'Expected unlink failure.' );
				self::assertSame( array( 'failed', 'package_unlink_failed' ), array( $connection->rows[1]['status'], $connection->rows[1]['reason'] ) );

				$this->assert_recover_throws( $failing_fixture, $confirmation, 'Expected recovery failure.' );
				self::assertSame( array( 'failed', 'package_recovery_failed' ), array( $connection->rows[2]['status'], $connection->rows[2]['reason'] ) );

				// Recovery lock acquisition failure and observation cleanup failure log package_slug, operation, and provider.
				$busy_fixture                 = $this->fixture( activity: $activity );
				$busy_fixture->lock_available = false;
				$this->assert_recover_throws( $busy_fixture, $confirmation, 'Expected recovery lock failure.' );
				$all_lines = implode( "\n", self::captured_lines( $capture ) );
				self::assertStringContainsString( '"step":"package_recovery_lock_acquire"', $all_lines );
				self::assert_log_contains_target( $all_lines, 'package_recovery' );

				$cleanup_fixture                = $this->fixture( activity: $activity );
				$cleanup_fixture->cleanup_fails = true;
				$cleanup_fixture->recover_plugin( $cleanup_fixture->service->recovery_confirmation( 'plugin', 'example/example.php' ) );
				$cleanup_lines = array_values( array_filter( self::captured_lines( $capture ), static fn ( string $line ): bool => str_contains( $line, '"step":"recovery_cleanup_native_cache"' ) ) );
				self::assertCount( 1, $cleanup_lines );
				self::assert_log_contains_target( $cleanup_lines[0], 'package_recovery' );
			}
		);
	}

	private static function assert_failed( PackageRemovalResult $result, string $outcome_code ): void {
		self::assertSame( 'failed', $result->status );
		self::assertSame( $outcome_code, $result->outcome_code );
		self::assertEquals( PackageRemovalResult::failed( outcome_code: $outcome_code ), $result );
	}

	private function assert_package_unchanged( RemovalFixture $fixture, string $type = 'plugin' ): void {
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->package( $type )->get_deployment_policy() );
		self::assertSame( 7, $fixture->package( $type )->get_source_revision() );
		self::assertFalse( $fixture->unlinked[ $type ] );
	}

	/** @param list<string> $expected_events */
	private function assert_unchanged_refusal( RemovalFixture $fixture, string $type = 'plugin', array $expected_events = array() ): void {
		$this->assert_package_unchanged( $fixture, $type );
		self::assertTrue( $fixture->installed[ $type ] );
		self::assertSame( $expected_events, $fixture->events );
		self::assertSame( array(), $fixture->invalidated );
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $fixture->lock_events );
	}

	/** @return list<string> */
	private static function captured_lines( TemporaryDebugCapture $capture ): array {
		return array_values( array_map( static fn ( array $entry ): string => (string) $entry['line'], $capture->snapshot()['entries'] ) );
	}

	private static function assert_log_contains_target( string $line, string $operation ): void {
		self::assertStringContainsString( '"operation":"' . $operation . '"', $line );
		self::assertStringContainsString( '"package_slug":"example"', $line );
		self::assertStringContainsString( '"provider":"gh"', $line );
	}

	/** @param array{adoption_token: string, digest: string, installed_digest: string} $confirmation */
	private function assert_recover_throws( RemovalFixture $fixture, array $confirmation, string $message ): void {
		self::assert_throws( RuntimeException::class, static fn () => $fixture->recover_plugin( $confirmation ), $message );
	}

	private function record_verified_evidence( RepositoryBranchCheckEvidenceStore $evidence, string $type, Package $package ): void {
		$evidence->begin_check( $type, $package, 'profile-a' );
		$evidence->record( $type, $package, 'profile-a', 'verified' );
	}

	/** @return array<string, string> */
	private function configure_plugin_failure_scenario( RemovalFixture $fixture, string $outcome_code ): array {
		if ( 'stale' === $outcome_code ) {
			return $fixture->input( 'plugin', array( 'expected_source_revision' => '999' ) );
		}
		if ( 'deactivation_failed' === $outcome_code ) {
			$fixture->plugin_active             = true;
			$fixture->deactivation_stays_active = true;
			return $fixture->input();
		}

		match ( $outcome_code ) {
			'active_dependents'          => $fixture->plugin_active_dependents = true,
			'deletion_failed'            => $fixture->configure_plugin_delete( present: true, return_value: false ),
			'files_still_present'        => $fixture->configure_plugin_delete( present: true, return_value: true ),
			'management_state_uncertain' => $fixture->capture_fails            = true,
			'operation_in_progress'      => $fixture->lock_available           = false,
			'operation_lock_failed'      => $fixture->configure_plugin_delete( present: false, return_value: true, lock_releasable: false ),
			'shared_plugin_directory'    => $fixture->plugin_shared_directory  = true,
			'unsafe_path'                => $fixture->plugin_safe_path         = false,
			default                      => throw new InvalidArgumentException( 'Unsupported plugin failure scenario: ' . $outcome_code ),
		};

		return $fixture->input();
	}

	private function dashboard_for( RemovalFixture $fixture ): Dashboard {
		$providers  = new ProviderRegistry();
		$secrets    = new SecretsFile( '/path/that/does/not/exist.php', array() );
		$operations = new PackageOperationService( $fixture->plugins, $fixture->themes, $this->createStub( DeploymentCoordinator::class ), $fixture->service, $fixture->lock, new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) ) );

		return new Dashboard( new Database(), $fixture->plugins, new Booster(), $fixture->themes, new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader() ), new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ), package_operations: $operations );
	}

	private function evidence_store( bool $clear_fails = false ): RepositoryBranchCheckEvidenceStore {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		return new class( $clear_fails ) extends RepositoryBranchCheckEvidenceStore {
			/** @var array<string, mixed> */
			private array $records = array();

			public function __construct( private readonly bool $clear_fails ) {
				parent::__construct( new ActivityStore( new BranchActivityConnection(), 'test_activity' ) );
			}

			public function clear_identity( string $type, string $identifier, string $token ): void {
				if ( $this->clear_fails ) {
					throw new RuntimeException( 'Fixture evidence clear failed.' );
				}
				parent::clear_identity( $type, $identifier, $token );
			}

			/** @return array<array-key, mixed> */
			protected function read_option(): array {
				return $this->records;
			}

			protected function write_option( mixed $expected, array $records ): bool {
				if ( $expected !== $this->records ) {
					return false;
				}
				$this->records = $records;
				return true;
			}
		};
	}

	private function set_wpdb( mixed $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate and restore $wpdb around real WordPressUpdaterLock proofs.
		$GLOBALS['wpdb'] = $database;
	}

	/**
	 * @param 'plugin'|'theme'                       $type
	 * @param 'dir'|'file'|'symlink'                 $kind
	 * @param callable(string, RemovalFixture): void $callback
	 */
	private function with_working_copy( string $type, string $marker, string $kind, callable $callback ): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Provide a disposable plugin root when no earlier suite defined it.
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-removal-plugins' );
		}
		$slug       = 'wc-refuse-' . bin2hex( random_bytes( 6 ) );
		$identifier = 'plugin' === $type ? $slug . '/' . $slug . '.php' : $slug;
		$folder     = rtrim( 'plugin' === $type ? (string) constant( 'WP_PLUGIN_DIR' ) : get_theme_root( $slug ), '/\\' ) . '/' . $slug;
		$marker_at  = $folder . '/' . $marker;

		$this->make_directory( $folder, recursive: true, allow_existing: true );
		try {
			if ( 'dir' === $kind ) {
				$this->make_directory( $marker_at );
			} elseif ( 'file' === $kind ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated Git worktree/submodule marker fixture.
				self::assertNotFalse( file_put_contents( $marker_at, 'gitdir: /tmp/worktree' ) );
			} else {
				self::assertTrue( symlink( sys_get_temp_dir() . '/ran-booster-missing-vcs-' . $slug, $marker_at ) );
			}
			$callback( $identifier, 'plugin' === $type ? $this->fixture( $identifier, 'example' ) : $this->fixture( 'example/example.php', $identifier ) );
		} finally {
			$this->remove_path( $folder );
		}
	}

	/** @param callable(InMemoryActivityConnection, ActivityStore, TemporaryDebugCapture, list<array<string, mixed>>&): void $callback */
	private function with_activity_and_capture( callable $callback ): void {
		$connection                              = new InMemoryActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$activity                                = new ActivityStore( $connection );
		/** @var list<array<string, mixed>> $heard */
		$heard = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$heard ): void {
			$heard[] = $record;
		};
		$directory = sys_get_temp_dir() . '/ran-removal-log-' . bin2hex( random_bytes( 8 ) );
		$this->make_directory( $directory );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$callback( $connection, $activity, $capture, $heard );
		} finally {
			BoosterLogger::configure_capture( null );
			unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
			$this->remove_path( $directory );
		}
	}

	private function make_directory( string $path, bool $recursive = false, bool $allow_existing = false ): void {
		if ( $allow_existing && is_dir( $path ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated disposable test fixture directory.
		self::assertTrue( mkdir( $path, 0700, $recursive ) );
	}

	private function remove_path( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable test fixture file or symlink.
			self::assertTrue( unlink( $path ) );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		self::assertIsArray( $entries );
		foreach ( $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_path( $path . '/' . $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable test fixture directory.
		self::assertTrue( rmdir( $path ) );
	}

	/** @return array<string, mixed> */
	private function running_attempt_row( string $type ): array {
		return array(
			'id'                      => 1,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'install',
			'package_type'            => $type,
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 0,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'state'                   => 'running',
			'created_at'              => '2026-10-20 00:00:00',
			'request_json'            => ( new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1 ) )->to_json(),
		);
	}

	private function attempts( ?AttemptRepositoryDatabase $database = null ): DeploymentAttemptRepository {
		return new DeploymentAttemptRepository( $database ?? new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
	}

	private function fixture( string $plugin_file = 'example/example.php', string $theme_stylesheet = 'example', ?DeploymentAttemptRepository $attempts = null, bool $omit_attempts = false, ?WordPressUpdaterLock $lock = null, ?RepositoryBranchCheckEvidenceStore $evidence = null, ?SwitchToReleasesCheckStore $switch_checks = null, ?ActivityStore $activity = null ): RemovalFixture {
		return new RemovalFixture( $plugin_file, $theme_stylesheet, $omit_attempts ? null : ( $attempts ?? $this->attempts() ), $lock, $evidence, $switch_checks, $activity );
	}
}

/** In-memory removal harness implementing PackageRemovalGateway with isolated plugin/theme repositories and updater lock. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test harness shared only by PackageRemovalServiceTest.
final class RemovalFixture implements PackageRemovalGateway {
	public readonly Plugin $plugin;
	public readonly Theme $theme;
	public readonly PluginRepository $plugins;
	public readonly ThemeRepository $themes;
	public readonly WordPressUpdaterLock $lock;
	public readonly PackageRemovalService $service;

	public bool $hydrate_fails        = false;
	public string $record_digest      = 'record';
	public ?string $replacement_token = null;
	public bool $unlink_failure       = false;
	/** @var array<string, bool> */
	public array $installed = array(
		'plugin' => true,
		'theme'  => true,
	);
	/** @var array<string, bool> */
	public array $unlinked = array(
		'plugin' => false,
		'theme'  => false,
	);
	/** @var array<string, (callable(): bool)|null> */
	public array $delete_callbacks = array(
		'plugin' => null,
		'theme'  => null,
	);

	public string $fingerprint                 = 'installed';
	public bool $cleanup_fails                 = false;
	public ?Closure $on_installed_fingerprint  = null;
	public ?Closure $on_deletion_postcondition = null;
	/** @var Closure(string): bool|null */
	public ?Closure $physical_presence     = null;
	public bool $capture_fails             = false;
	public bool $plugin_active             = false;
	public bool $plugin_active_dependents  = false;
	public bool $plugin_shared_directory   = false;
	public bool $plugin_safe_path          = true;
	public bool $theme_safe_path           = true;
	public bool $deactivation_stays_active = false;
	public ?string $theme_blocker          = null;
	/** @var list<string> */
	public array $invalidated = array();
	/** @var list<string> */
	public array $events         = array();
	public bool $lock_available  = true;
	public bool $lock_releasable = true;
	public ?string $lock_current = null;
	/** @var list<string> */
	public array $lock_events = array();

	public function __construct(
		private readonly string $plugin_identifier = 'example/example.php',
		private readonly string $theme_identifier = 'example',
		?DeploymentAttemptRepository $attempts = null,
		?WordPressUpdaterLock $lock = null,
		?RepositoryBranchCheckEvidenceStore $evidence = null,
		?SwitchToReleasesCheckStore $switch_checks = null,
		?ActivityStore $activity = null
	) {
		$this->plugin = Plugin::from_wp_array(
			$plugin_identifier,
			array(
				'Name'    => 'Example',
				'Version' => '1.0.0',
			)
		);
		$this->theme  = new OperationTheme( $theme_identifier );
		foreach ( array( $this->plugin, $this->theme ) as $package ) {
			$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
			$package->set_deployment_policy( DeploymentPolicy::MANUAL );
			$package->set_source( PackageSource::BRANCH, 7 );
			$package->set_adoption_token( 'gh:R_example:11111111-1111-4111-8111-111111111111' );
		}

		$this->physical_presence = fn ( string $type ): bool => $this->installed[ $type ];
		$this->plugins           = new class( $this ) extends PluginRepository {
			public function __construct( private readonly RemovalFixture $fixture ) {}
			/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
			public function recovery_record( string $identifier ): array {
				return $this->fixture->recovery_record( 'plugin', $identifier );
			}
			public function recover_unlink( string $identifier, string $expected_token, string $expected_record_digest, callable $guard ): PackageMutationResult {
				unset( $identifier );
				return $this->fixture->recover_unlink( 'plugin', $expected_token, $expected_record_digest, $guard );
			}
			public function is_installed( string $identifier ): bool {
				unset( $identifier );
				return $this->fixture->installed['plugin'];
			}
			public function booster_plugin_from_file( mixed $file ): Plugin {
				unset( $file );
				$this->fixture->assert_hydratable();
				return $this->fixture->plugin;
			}
			public function disable_plugin_for_removal( Plugin $plugin ): PackageMutationResult {
				return $this->fixture->disable_package( $plugin );
			}
		};
		$this->themes            = new class( $this ) extends ThemeRepository {
			public function __construct( private readonly RemovalFixture $fixture ) {}
			/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
			public function recovery_record( string $identifier ): array {
				return $this->fixture->recovery_record( 'theme', $identifier );
			}
			public function recover_unlink( string $identifier, string $expected_token, string $expected_record_digest, callable $guard ): PackageMutationResult {
				unset( $identifier );
				return $this->fixture->recover_unlink( 'theme', $expected_token, $expected_record_digest, $guard );
			}
			public function is_installed( string $identifier ): bool {
				unset( $identifier );
				return $this->fixture->installed['theme'];
			}
			public function booster_theme_from_stylesheet( mixed $stylesheet ): Theme {
				unset( $stylesheet );
				$this->fixture->assert_hydratable();
				return $this->fixture->theme;
			}
			public function disable_theme_for_removal( Theme $theme ): PackageMutationResult {
				return $this->fixture->disable_package( $theme );
			}
		};
		$this->lock              = $lock ?? new class( $this ) extends WordPressUpdaterLock {
			public function __construct( private readonly RemovalFixture $fixture ) {}
			public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
				unset( $owner_operation );
				$this->fixture->lock_events[] = 'acquire';
				if ( ! $this->fixture->lock_available ) {
					throw new RuntimeException( 'Fixture lock unavailable.' );
				}
				return 'fixture-lock';
			}
			public function current_token(): ?string {
				return $this->fixture->lock_current ?? ( $this->fixture->lock_available ? 'fixture-lock' : null );
			}
			public function release( string $token ): bool {
				$this->fixture->lock_events[] = 'release:' . $token;
				return $this->fixture->lock_releasable;
			}
		};
		$this->service           = new PackageRemovalService( $this->plugins, $this->themes, $this, $attempts, $this->lock, $evidence, $switch_checks, $activity );
	}

	public function package( string $type ): Plugin|Theme {
		return 'plugin' === $type ? $this->plugin : $this->theme;
	}

	/**
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	public function input( string $type = 'plugin', array $overrides = array() ): array {
		return array_replace(
			array(
				'plugin' === $type ? 'file' : 'stylesheet' => 'plugin' === $type ? $this->plugin_identifier : $this->theme_identifier,
				'expected_source_revision'                 => '7',
				'expected_adoption_token'                  => 'gh:R_example:11111111-1111-4111-8111-111111111111',
				'confirm_package_removal'                  => '1',
			),
			$overrides
		);
	}

	/** @param array<string, string> $overrides */
	public function execute( string $action, array $overrides = array() ): PackageRemovalResult {
		$type = str_ends_with( $action, '-theme' ) ? 'theme' : 'plugin';
		return $this->service->execute( PackageOperation::from_input( $action, $this->input( $type, $overrides ) ) );
	}

	/** @param array{adoption_token: string, digest: string, installed_digest: string} $confirmation */
	public function recover_plugin( array $confirmation ): void {
		$this->service->recover( 'plugin', $this->plugin_identifier, $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
	}

	public function remove_files_on_delete( string $type, bool $return_value = true ): void {
		$this->delete_callbacks[ $type ] = function () use ( $type, $return_value ): bool {
			$this->installed[ $type ] = false;
			return $return_value;
		};
	}

	public function configure_plugin_delete( bool $present, bool $return_value, bool $lock_releasable = true ): void {
		$this->physical_presence          = static fn (): bool => $present;
		$this->delete_callbacks['plugin'] = static fn (): bool => $return_value;
		$this->lock_releasable            = $lock_releasable;
	}

	public function assert_hydratable(): void {
		if ( $this->hydrate_fails ) {
			throw new RuntimeException( 'Corrupt package hydration.' );
		}
	}

	public function disable_package( Package $package ): PackageMutationResult {
		$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		$package->set_source( $package->get_source(), $package->get_source_revision() + 1 );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	public function recovery_record( string $type, string $identifier ): array {
		$package = $this->package( $type );
		return array(
			'id'             => '1',
			'package'        => $identifier,
			'type'           => 'plugin' === $type ? 1 : 2,
			'adoption_token' => (string) $package->get_adoption_token(),
			'source'         => $package->get_source()->value,
			'digest'         => $this->record_digest,
		);
	}

	public function recover_unlink( string $type, string $expected_token, string $expected_record_digest, callable $guard ): PackageMutationResult {
		$stored_token = $this->replacement_token ?? $this->package( $type )->get_adoption_token();
		if ( $expected_token !== $stored_token || $expected_record_digest !== $this->record_digest ) {
			throw new RuntimeException( 'The management record changed.' );
		}
		$guard();
		if ( $this->unlink_failure ) {
			return PackageMutationResult::failed( PackageStorageOperation::DELETE, 'fixture_unlink_failed', 'Fixture unlink failed.', recovery_required: true );
		}
		$this->unlinked[ $type ] = true;
		return PackageMutationResult::changed( PackageStorageOperation::DELETE );
	}

	public function installed_targets( string $type ): array {
		return $this->installed[ $type ]
			? array( 'plugin' === $type ? $this->plugin_identifier : $this->theme_identifier => 'Example' )
			: array();
	}

	public function installed_fingerprint( string $type, string $identifier ): string {
		unset( $type, $identifier );
		$this->on_installed_fingerprint?->__invoke();
		return $this->fingerprint;
	}

	/** @return Closure(): bool */
	public function deletion_postcondition( string $type, string $identifier, bool $allow_absent = false ): Closure {
		unset( $allow_absent, $identifier );
		$this->on_deletion_postcondition?->__invoke();
		if ( $this->capture_fails ) {
			throw new RuntimeException( 'Physical capture unavailable.' );
		}
		return fn (): bool => null !== $this->physical_presence && ! ( $this->physical_presence )( $type );
	}

	public function invalidate_native_target( string $type, string $identifier ): void {
		$this->invalidated[] = $type . ':' . $identifier;
		if ( $this->cleanup_fails ) {
			throw new RuntimeException( 'Fixture native cleanup failure.' );
		}
	}

	public function plugin_is_active( string $identifier ): bool {
		unset( $identifier );
		$this->events[] = 'plugin_active';
		return $this->plugin_active;
	}

	public function plugin_has_active_dependents( string $identifier ): bool {
		unset( $identifier );
		$this->events[] = 'plugin_dependents';
		return $this->plugin_active_dependents;
	}

	public function plugin_shares_directory( string $identifier ): bool {
		unset( $identifier );
		$this->events[] = 'plugin_shared';
		return $this->plugin_shared_directory;
	}

	public function plugin_path_is_safe( string $identifier ): bool {
		unset( $identifier );
		$this->events[] = 'plugin_path';
		return $this->plugin_safe_path;
	}

	public function deactivate_plugin( string $identifier ): void {
		unset( $identifier );
		$this->events[] = 'plugin_deactivate';
		if ( ! $this->deactivation_stays_active ) {
			$this->plugin_active = false;
		}
	}

	public function delete_plugin( string $identifier ): bool {
		unset( $identifier );
		$this->events[] = 'plugin_delete';
		return null === $this->delete_callbacks['plugin'] ? false : ( $this->delete_callbacks['plugin'] )();
	}

	public function theme_deletion_blocker( string $stylesheet ): ?string {
		unset( $stylesheet );
		$this->events[] = 'theme_blocker';
		return $this->theme_blocker;
	}

	public function theme_path_is_safe( string $stylesheet ): bool {
		unset( $stylesheet );
		$this->events[] = 'theme_path';
		return $this->theme_safe_path;
	}

	public function delete_theme( string $stylesheet ): bool {
		unset( $stylesheet );
		$this->events[] = 'theme_delete';
		return null === $this->delete_callbacks['theme'] ? false : ( $this->delete_callbacks['theme'] )();
	}
}
