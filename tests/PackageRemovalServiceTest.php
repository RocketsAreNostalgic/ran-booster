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

use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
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
use RAN\Tests\Support\{BranchActivityConnection, RepositorySourceGuardDatabase};
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RAN\WordPress\{SwitchToReleasesCheckStore, WordPressUpdaterLock};
use RuntimeException;
use Throwable;

final class PackageRemovalServiceTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_repository_admin_translations']    = array();
		$GLOBALS['ran_booster_test_status_header']               = null;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_repository_admin_translations'],
			$GLOBALS['ran_booster_test_status_header']
		);
	}

	public function test_deletion_uses_physical_target_absence_instead_of_installed_metadata(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'partial', 'gone-false', 'gone-throw', 'replacement', 'capture-failure', 'observation-failure' ) as $state ) {
				$fixture                                 = $this->fixture();
				$repository                              = 'plugin' === $type ? $fixture->plugins : $fixture->themes;
				$presence_reads                          = 0;
				$fixture->gateway->capture_fails         = 'capture-failure' === $state;
				$fixture->gateway->physical_presence     = static function ( string $target_type ) use ( $state, &$presence_reads ): bool {
					unset( $target_type );
					++$presence_reads;
					if ( 'observation-failure' === $state ) {
						throw new RuntimeException( 'Physical root observation unavailable.' );
					}
					return 'partial' === $state || ( 'replacement' === $state && $presence_reads > 1 );
				};
				$fixture->gateway->{ $type . '_delete' } = static function () use ( $repository, $state ): bool {
					// Metadata disappears in partial deletion, but can stay cached after full deletion.
					$repository->installed = 'partial' !== $state;
					if ( 'gone-throw' === $state ) {
						throw new RuntimeException( 'Native hook threw after physical deletion.' );
					}
					return 'gone-false' !== $state;
				};
				$input                                   = $this->input( array(), $type );
				$result                                  = $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-' . $type, $input ) );
				self::assertSame(
					match ( $state ) {
						'partial'                                             => 'files_still_present',
						'replacement', 'capture-failure', 'observation-failure' => 'management_state_uncertain',
						default                                               => '',
					},
					$result->outcome_code
				);
				self::assertSame( in_array( $state, array( 'gone-false', 'gone-throw' ), true ), $repository->unlinked );
				self::assertSame( 'capture-failure' === $state ? DeploymentPolicy::MANUAL : DeploymentPolicy::DISABLED, ( 'plugin' === $type ? $fixture->plugin : $fixture->theme )->get_deployment_policy() );
			}
		}
	}

	public function test_recovery_bypasses_corrupt_hydration_for_each_source_and_type(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ) as $source ) {
				$fixture    = $this->fixture();
				$package    = 'plugin' === $type ? $fixture->plugin : $fixture->theme;
				$repository = 'plugin' === $type ? $fixture->plugins : $fixture->themes;
				$identifier = (string) $package->get_identifier();
				$package->set_source( $source, 7 );
				$repository->hydrate_fails = true;
				$confirmation              = $fixture->service->recovery_confirmation( $type, $identifier );
				$fixture->service->recover( $type, $identifier, $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
				self::assertTrue( $repository->unlinked );
				self::assertTrue( $repository->installed );
				self::assertSame( array(), $fixture->gateway->events );
				self::assertSame( array( $type . ':' . $identifier ), $fixture->gateway->invalidated );
			}
		}
	}

	public function test_recovery_rejects_changed_installed_target_and_record(): void {
		foreach ( array( 'installed', 'record', 'lifetime' ) as $change ) {
			$fixture      = $this->fixture();
			$confirmation = $fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
			if ( 'installed' === $change ) {
				$fixture->gateway->fingerprint = 'replaced';
			} elseif ( 'record' === $change ) {
				$fixture->plugins->record_digest = 'changed';
			} else {
				$fixture->plugins->replacement_token = 'gh:R_example:22222222-2222-4222-8222-222222222222';
			}

			$this->assert_recover_throws( $fixture->service, $confirmation, 'A changed confirmation target must be rejected.' );
			self::assertFalse( $fixture->plugins->unlinked );
			self::assertSame( array(), $fixture->gateway->invalidated );
		}
	}

	public function test_recovery_rejects_uncertain_work_storage_and_releases_lock(): void {
		$database             = new AttemptRepositoryDatabase();
		$fixture              = $this->fixture( attempts: $this->attempts( $database ) );
		$confirmation         = $fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
		$database->fail_reads = true;

		$this->assert_recover_throws( $fixture->service, $confirmation, 'Unresolved target work must prevent recovery.' );
		self::assertFalse( $fixture->plugins->unlinked );
		self::assertNotEmpty( $database->queries );
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $fixture->lock->events );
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
				$fixture = $this->fixture( attempts: 'missing' === $state ? null : $this->attempts( $database ), omit_attempts: 'missing' === $state );

				$failure = $this->assert_throws(
					RuntimeException::class,
					static fn (): mixed => $fixture->service->recovery_confirmation( $type, $identifier ),
					'Unverified work state must prevent a removal confirmation.'
				);
				if ( 'missing' === $state ) {
					self::assertSame( 'The recovery operation state is unavailable.', $failure->getMessage() );
				} elseif ( 'running' === $state ) {
					self::assertSame( 'Unresolved deployment work prevents recovery.', $failure->getMessage() );
				}
				self::assertFalse( $fixture->plugins->unlinked );
				self::assertFalse( $fixture->themes->unlinked );
				self::assertSame( array(), $fixture->gateway->events );
				self::assertSame( array(), $fixture->gateway->invalidated );
				self::assertSame( array(), $fixture->lock->events );
			}
		}
	}

	public function test_removal_requires_exact_confirmation_and_source_revision(): void {
		foreach (
			array(
				array( 'confirm_package_removal' => '0' ),
				array( 'expected_source_revision' => '01' ),
				array( 'expected_source_revision' => '0' ),
				array( 'file' => '../example/example.php' ),
				array( 'file' => 'example/example.txt' ),
			) as $override
		) {
			$this->assert_throws(
				InvalidArgumentException::class,
				fn (): PackageOperation => PackageOperation::from_input( 'unlink-plugin', array_merge( $this->input(), $override ) ),
				'Expected an invalid removal request.'
			);
		}

		$operation = PackageOperation::from_input( 'unlink-delete-plugin', $this->input() );
		self::assertSame( 'unlink-and-delete', $operation->operation );
		self::assertSame( 7, $operation->get_expected_source_revision() );
	}

	public function test_stale_revision_changes_nothing(): void {
		$fixture = $this->fixture();
		$result  = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input( array( 'expected_source_revision' => '6' ) ) )
		);

		self::assertSame( 'failed', $result->status );
		self::assertSame( 'stale', $result->outcome_code );
		self::assertEquals( PackageRemovalResult::failed( outcome_code: 'stale' ), $result );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertFalse( $fixture->plugins->unlinked );
		self::assertSame( array(), $fixture->gateway->events );
	}

	public function test_confirmed_unlink_leaves_package_files_installed_and_uses_shared_lock(): void {
		$fixture = $this->fixture();
		$result  = $fixture->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );

		self::assertSame( 'unlinked', $result->status );
		self::assertTrue( $fixture->plugins->unlinked );
		self::assertTrue( $fixture->plugins->installed );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertSame( array(), $fixture->gateway->events );
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $fixture->lock->events );
	}

	public function test_confirmed_unlink_clears_branch_evidence_before_the_same_identity_can_be_reused(): void {
		$evidence = new RemovalBranchCheckEvidenceStore();
		$fixture  = $this->fixture( evidence: $evidence );
		$this->record_verified_evidence( $evidence, 'plugin', $fixture->plugin );

		self::assertNotNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
		self::assertSame( 'unlinked', $fixture->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) )->status );
		self::assertNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
	}

	public function test_failed_unlink_conservatively_invalidates_branch_evidence(): void {
		$evidence                         = new RemovalBranchCheckEvidenceStore();
		$fixture                          = $this->fixture( evidence: $evidence );
		$fixture->plugins->unlink_failure = true;
		$this->record_verified_evidence( $evidence, 'plugin', $fixture->plugin );

		$failure = $this->assert_throws(
			RuntimeException::class,
			fn (): PackageRemovalResult => $fixture->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) ),
			'Failed unlink should preserve the invalidated branch evidence state.'
		);
		self::assertSame( 'Fixture unlink failed.', $failure->getMessage() );
		self::assertFalse( $fixture->plugins->unlinked );
		self::assertNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
	}

	public function test_optional_evidence_failure_does_not_block_removal_or_native_cleanup(): void {
		$evidence = new RemovalBranchCheckEvidenceStore();
		$fixture  = $this->fixture( evidence: $evidence );
		$this->record_verified_evidence( $evidence, 'plugin', $fixture->plugin );
		$evidence->clear_fails = true;

		self::assertSame( 'unlinked', $fixture->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) )->status );
		self::assertTrue( $fixture->plugins->unlinked );
		self::assertNotNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
		self::assertSame( array( 'plugin:example/example.php' ), $fixture->gateway->invalidated );
	}

	public function test_changed_or_preflight_replaced_lock_token_refuses_before_removal(): void {
		$changed                = $this->fixture();
		$changed->lock->current = 'replacement-lock';
		$result                 = $changed->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );
		self::assertSame( 'operation_in_progress', $result->outcome_code );
		self::assertFalse( $changed->plugins->unlinked );

		$preflight                                    = $this->fixture();
		$preflight->gateway->on_installed_fingerprint = static function () use ( $preflight ): void {
			$preflight->lock->current = 'replacement-lock';
		};
		$preflight_result                             = $preflight->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );
		self::assertSame( 'operation_in_progress', $preflight_result->outcome_code );
		self::assertFalse( $preflight->plugins->unlinked );
	}

	public function test_ordinary_removals_and_recovery_refuse_live_or_malformed_locks_and_reclaim_expired_locks(): void {
		$previous_database = $GLOBALS['wpdb'] ?? null;
		$database          = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database for the actual WordPress updater lock.
		$GLOBALS['wpdb'] = $database;
		try {
			foreach ( array( 'malformed', (string) ( time() + 600 ) ) as $held ) {
				foreach ( array( 'unlink-plugin', 'unlink-delete-plugin' ) as $action ) {
					$fixture                                    = $this->fixture( attempts: $this->attempts( $database ), lock: new WordPressUpdaterLock() );
					$database->option_rows['auto_updater.lock'] = $held;
					$result                                     = $fixture->service->execute( PackageOperation::from_input( $action, $this->input() ) );
					self::assertSame( 'operation_in_progress', $result->outcome_code );
					self::assertSame( $held, $database->option_rows['auto_updater.lock'] );
					// The refused Unlink leaves the holder its read observed for the failure notice to name.
					self::assertSame( $held, WordPressUpdaterLock::take_refusal() );
					self::assertFalse( $fixture->plugins->unlinked );
					self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
					self::assertSame( 7, $fixture->plugin->get_source_revision() );
					self::assertSame( array(), $fixture->gateway->events );
				}

				$fixture                                    = $this->fixture( attempts: $this->attempts( $database ), lock: new WordPressUpdaterLock() );
				$confirmation                               = $fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
				$database->option_rows['auto_updater.lock'] = $held;
				$this->assert_recover_throws( $fixture->service, $confirmation, 'A live or malformed updater lock admitted legacy recovery.' );
				self::assertSame( $held, $database->option_rows['auto_updater.lock'] );
				self::assertFalse( $fixture->plugins->unlinked );
			}

			// Valid hour-old expired locks are reclaimed cleanly under PU-039's single reclaim rule.
			$expired                                    = (string) ( time() - 7200 );
			$fixture                                    = $this->fixture( attempts: $this->attempts( $database ), lock: new WordPressUpdaterLock() );
			$database->option_rows['auto_updater.lock'] = $expired;
			$result                                     = $fixture->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );
			self::assertSame( 'unlinked', $result->status );
			self::assertTrue( $fixture->plugins->unlinked );
			self::assertArrayNotHasKey( 'auto_updater.lock', $database->option_rows );

			$fixture                                    = $this->fixture( attempts: $this->attempts( $database ), lock: new WordPressUpdaterLock() );
			$confirmation                               = $fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
			$database->option_rows['auto_updater.lock'] = $expired;
			$this->recover_plugin( $fixture->service, $confirmation );
			self::assertTrue( $fixture->plugins->unlinked );
			self::assertArrayNotHasKey( 'auto_updater.lock', $database->option_rows );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the inherited database after this isolated lock proof.
			$GLOBALS['wpdb'] = $previous_database;
		}
	}

	/** @return array<string, array{string}> */
	public static function removal_actions(): array {
		return array(
			'plain unlink'       => array( 'unlink-plugin' ),
			'destructive delete' => array( 'unlink-delete-plugin' ),
		);
	}

	#[DataProvider( 'removal_actions' )]
	public function test_updater_lock_contention_changes_nothing( string $action ): void {
		$fixture                  = $this->fixture();
		$fixture->lock->available = false;

		$result = $fixture->service->execute( PackageOperation::from_input( $action, $this->input() ) );

		self::assertSame( 'failed', $result->status );
		self::assertSame( 'operation_in_progress', $result->outcome_code );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertSame( 7, $fixture->plugin->get_source_revision() );
		self::assertFalse( $fixture->plugins->unlinked );
	}

	public function test_plain_unlink_lock_release_failure_does_not_report_success(): void {
		$fixture                   = $this->fixture();
		$fixture->lock->releasable = false;

		$result = $fixture->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );

		self::assertSame( 'failed', $result->status );
		self::assertSame( 'operation_lock_failed', $result->outcome_code );
		self::assertTrue( $fixture->plugins->unlinked );
	}

	public function test_destructive_removal_cleans_only_target_observations_without_blocking_on_cleanup_failure(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( false, true ) as $cleanup_failure ) {
				$evidence   = new RemovalBranchCheckEvidenceStore();
				$fixture    = $this->fixture( evidence: $evidence );
				$package    = 'plugin' === $type ? $fixture->plugin : $fixture->theme;
				$other      = 'plugin' === $type ? $fixture->theme : $fixture->plugin;
				$other_type = 'plugin' === $type ? 'theme' : 'plugin';
				$repository = 'plugin' === $type ? $fixture->plugins : $fixture->themes;
				$this->record_verified_evidence( $evidence, $type, $package );
				$observed_package = clone $package;
				$this->record_verified_evidence( $evidence, $other_type, $other );
				$evidence->clear_fails                   = $cleanup_failure;
				$fixture->gateway->cleanup_fails         = $cleanup_failure;
				$fixture->gateway->{ $type . '_delete' } = static function () use ( $repository ): bool {
					$repository->installed = false;
					return true;
				};
				$input                                   = $this->input( array(), $type );
				self::assertSame( 'deleted', $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-' . $type, $input ) )->status );
				self::assertTrue( $repository->unlinked );
				self::assertSame( array( $type . ':' . $package->get_identifier() ), $fixture->gateway->invalidated );
				self::assertNotNull( $evidence->find( $other_type, $other, 'profile-a' ) );
				if ( ! $cleanup_failure ) {
					self::assertNull( $evidence->find( $type, $observed_package, 'profile-a' ) );
				}
			}
		}
	}

	public function test_management_only_unlink_does_not_apply_destructive_path_restrictions(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$fixture                            = $this->fixture();
			$fixture->gateway->plugin_safe_path = false;
			$fixture->gateway->theme_safe_path  = false;
			$input                              = $this->input( array(), $type );
			self::assertSame( 'unlinked', $fixture->service->execute( PackageOperation::from_input( 'unlink-' . $type, $input ) )->status );
			self::assertSame( array(), $fixture->gateway->events );
		}
	}

	public function test_plugin_is_disabled_deactivated_uninstalled_deleted_then_unlinked_under_shared_lock(): void {
		$fixture                         = $this->fixture();
		$fixture->gateway->plugin_active = true;
		$fixture->gateway->plugin_delete = static function () use ( $fixture ): bool {
			$fixture->plugins->installed = false;
			return true;
		};

		$result = $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-plugin', $this->input() ) );

		self::assertSame( 'deleted', $result->status );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->plugin->get_deployment_policy() );
		self::assertSame( 8, $fixture->plugin->get_source_revision() );
		self::assertTrue( $fixture->plugins->unlinked );
		self::assertSame(
			array( 'plugin_path', 'plugin_shared', 'plugin_dependents', 'plugin_active', 'plugin_deactivate', 'plugin_active', 'plugin_delete' ),
			$fixture->gateway->events
		);
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $fixture->lock->events );
	}

	/** @return array<string, array{bool, bool, bool, string, list<string>}> */
	public static function unsafe_plugin_deletion_states(): array {
		return array(
			'unsafe path'       => array( false, false, false, 'unsafe_path', array( 'plugin_path' ) ),
			'shared directory'  => array( true, true, false, 'shared_plugin_directory', array( 'plugin_path', 'plugin_shared' ) ),
			'active dependents' => array( true, false, true, 'active_dependents', array( 'plugin_path', 'plugin_shared', 'plugin_dependents' ) ),
		);
	}

	/** @param list<string> $expected_events */
	#[DataProvider( 'unsafe_plugin_deletion_states' )]
	public function test_unsafe_plugin_deletion_preconditions_change_nothing(
		bool $safe_path,
		bool $shared_directory,
		bool $active_dependents,
		string $outcome_code,
		array $expected_events
	): void {
		$fixture                                    = $this->fixture();
		$fixture->gateway->plugin_safe_path         = $safe_path;
		$fixture->gateway->plugin_shared_directory  = $shared_directory;
		$fixture->gateway->plugin_active_dependents = $active_dependents;

		$result = $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-plugin', $this->input() ) );

		self::assertSame( $outcome_code, $result->outcome_code );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertSame( 7, $fixture->plugin->get_source_revision() );
		self::assertFalse( $fixture->plugins->unlinked );
		self::assertSame( $expected_events, $fixture->gateway->events );
	}

	/** @return array<string, array{string, string, string, bool, bool}> */
	public static function plugin_post_disable_deletion_cases(): array {
		return array(
			'failed deactivation stops before delete'    => array( 'deactivation_failed', 'failed', 'deactivation_failed', false, false ),
			'reported deletion must remove files'        => array( 'files_still_present', 'failed', 'files_still_present', false, true ),
			'verified absence overrides false wp return' => array( 'verified_absence_false_return', 'deleted', '', true, true ),
			'deleted files with failed unlink stays bounded' => array( 'unlink_failed_after_delete', 'failed', 'management_state_uncertain', false, true ),
		);
	}

	#[DataProvider( 'plugin_post_disable_deletion_cases' )]
	public function test_plugin_post_disable_deletion_outcomes(
		string $scenario,
		string $expected_status,
		string $expected_outcome_code,
		bool $expected_unlinked,
		bool $expects_delete_call
	): void {
		$fixture = $this->fixture();
		if ( 'deactivation_failed' === $scenario ) {
			$fixture->gateway->plugin_active             = true;
			$fixture->gateway->deactivation_stays_active = true;
		} elseif ( 'files_still_present' === $scenario ) {
			$fixture->gateway->plugin_delete = static fn (): bool => true;
		} elseif ( 'verified_absence_false_return' === $scenario ) {
			$fixture->gateway->plugin_delete = static function () use ( $fixture ): bool {
				$fixture->plugins->installed = false;
				return false;
			};
		} else {
			$fixture->plugins->unlink_failure = true;
			$fixture->gateway->plugin_delete  = static function () use ( $fixture ): bool {
				$fixture->plugins->installed = false;
				return true;
			};
		}

		$result = $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-plugin', $this->input() ) );

		self::assertSame( $expected_status, $result->status );
		self::assertSame( $expected_outcome_code, $result->outcome_code );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->plugin->get_deployment_policy() );
		self::assertSame( $expected_unlinked, $fixture->plugins->unlinked );
		if ( ! $expects_delete_call ) {
			self::assertNotContains( 'plugin_delete', $fixture->gateway->events );
		}
	}

	/** @return list<array{string}> */
	public static function theme_blockers(): array {
		return array(
			array( 'theme_active' ),
			array( 'theme_parent_in_use' ),
			array( 'theme_has_children' ),
		);
	}

	#[DataProvider( 'theme_blockers' )]
	public function test_theme_safety_blocker_leaves_the_managed_theme_unchanged( string $blocker ): void {
		$fixture                         = $this->fixture();
		$fixture->gateway->theme_blocker = $blocker;

		$result = $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-theme', $this->input( array(), 'theme' ) ) );

		self::assertSame( $blocker, $result->outcome_code );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->theme->get_deployment_policy() );
		self::assertSame( 7, $fixture->theme->get_source_revision() );
		self::assertFalse( $fixture->themes->unlinked );
		self::assertNotContains( 'theme_delete', $fixture->gateway->events );
	}

	public function test_theme_deletion_is_verified_before_management_is_unlinked(): void {
		$fixture                        = $this->fixture();
		$fixture->gateway->theme_delete = static function () use ( $fixture ): bool {
			$fixture->themes->installed = false;
			return true;
		};

		$result = $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-theme', $this->input( array(), 'theme' ) ) );

		self::assertSame( 'deleted', $result->status );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->theme->get_deployment_policy() );
		self::assertSame( 8, $fixture->theme->get_source_revision() );
		self::assertTrue( $fixture->themes->unlinked );
		self::assertSame( array( 'theme_path', 'theme_blocker', 'theme_delete' ), $fixture->gateway->events );
	}

	public function test_disabled_file_modifications_prevent_any_state_change(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$fixture = $this->fixture();

		$this->assert_throws(
			RuntimeException::class,
			fn (): PackageRemovalResult => $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-plugin', $this->input() ) ),
			'Disabled file modifications must refuse destructive removal.'
		);
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertFalse( $fixture->plugins->unlinked );
	}

	/** @return array<string, array{'plugin'|'theme', string, 'dir'|'file'|'symlink'}> */
	public static function working_copy_deletion_cases(): array {
		return array(
			'plugin .git directory' => array( 'plugin', '.git', 'dir' ),
			'plugin .git file'      => array( 'plugin', '.git', 'file' ),
			'plugin .git symlink'   => array( 'plugin', '.git', 'symlink' ),
			'plugin .svn directory' => array( 'plugin', '.svn', 'dir' ),
			'plugin .hg directory'  => array( 'plugin', '.hg', 'dir' ),
			'plugin .bzr directory' => array( 'plugin', '.bzr', 'dir' ),
			'theme .git directory'  => array( 'theme', '.git', 'dir' ),
			'theme .git file'       => array( 'theme', '.git', 'file' ),
			'theme .git symlink'    => array( 'theme', '.git', 'symlink' ),
			'theme .svn directory'  => array( 'theme', '.svn', 'dir' ),
			'theme .hg directory'   => array( 'theme', '.hg', 'dir' ),
			'theme .bzr directory'  => array( 'theme', '.bzr', 'dir' ),
		);
	}

	/**
	 * @param 'plugin'|'theme'      $type
	 * @param 'dir'|'file'|'symlink' $kind
	 */
	#[DataProvider( 'working_copy_deletion_cases' )]
	public function test_working_copy_deletion_is_refused_before_deactivation_or_file_removal(
		string $type,
		string $marker,
		string $kind
	): void {
		$this->with_working_copy(
			$type,
			$marker,
			$kind,
			function ( string $identifier ) use ( $type ): void {
				$fixture = 'plugin' === $type ? $this->fixture( $identifier, 'example' ) : $this->fixture( 'example/example.php', $identifier );
				if ( 'plugin' === $type ) {
					$fixture->gateway->plugin_active = true;
				}
				$input      = $this->input( array( 'plugin' === $type ? 'file' : 'stylesheet' => $identifier ), $type );
				$result     = $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-' . $type, $input ) );
				$package    = 'plugin' === $type ? $fixture->plugin : $fixture->theme;
				$repository = 'plugin' === $type ? $fixture->plugins : $fixture->themes;
				self::assertSame( 'failed', $result->status );
				self::assertSame( 'working_copy', $result->outcome_code );
				self::assertSame( DeploymentPolicy::MANUAL, $package->get_deployment_policy() );
				self::assertSame( 7, $package->get_source_revision() );
				self::assertFalse( $repository->unlinked );
				self::assertSame( array( $type . '_path' ), $fixture->gateway->events );
				self::assertTrue( PackageMutationGuard::is_working_copy_identifier( $type, $identifier ) );

				// Stop managing (unlink without deletion) remains permitted and leaves the working copy intact.
				$unlink = $fixture->service->execute( PackageOperation::from_input( 'unlink-' . $type, $input ) );
				self::assertSame( 'unlinked', $unlink->status );
				self::assertTrue( $repository->unlinked );
				self::assertTrue( PackageMutationGuard::is_working_copy_identifier( $type, $identifier ) );
			}
		);
	}

	/** @return array<string, array{string}> */
	public static function bounded_plugin_removal_failure_codes(): array {
		return array(
			'active_dependents'          => array( 'active_dependents' ),
			'deactivation_failed'        => array( 'deactivation_failed' ),
			'deletion_failed'            => array( 'deletion_failed' ),
			'files_still_present'        => array( 'files_still_present' ),
			'management_state_uncertain' => array( 'management_state_uncertain' ),
			'operation_in_progress'      => array( 'operation_in_progress' ),
			'operation_lock_failed'      => array( 'operation_lock_failed' ),
			'shared_plugin_directory'    => array( 'shared_plugin_directory' ),
			'stale'                      => array( 'stale' ),
			'unsafe_path'                => array( 'unsafe_path' ),
		);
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

	public function test_dashboard_maps_working_copy_removal_failures_to_safe_package_type_notices(): void {
		foreach (
			array(
				'plugin' => array( 'Stop managing plugin', 'Plugins screen' ),
				'theme'  => array( 'Stop managing theme', 'Themes screen' ),
			) as $type => $phrases
		) {
			$this->with_working_copy(
				$type,
				'.git',
				'dir',
				function ( string $identifier ) use ( $type, $phrases ): void {
					$fixture   = 'plugin' === $type ? $this->fixture( $identifier, 'example' ) : $this->fixture( 'example/example.php', $identifier );
					$input     = $this->input( array( 'plugin' === $type ? 'file' : 'stylesheet' => $identifier ), $type );
					$dashboard = $this->dashboard_for( $fixture );

					self::assertFalse( $dashboard->post_package_operation( 'unlink-delete-' . $type, $input ) );
					self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
					self::assertCount( 1, $dashboard->messages );
					self::assertSame( 'ran_booster_package_removal_working_copy', $dashboard->messages[0]['code'] );
					self::assertStringNotContainsString( $identifier, $dashboard->messages[0]['message'] );
					self::assertStringContainsString( 'version-controlled working copy', $dashboard->messages[0]['message'] );
					self::assertStringContainsString( $phrases[0], $dashboard->messages[0]['message'] );
					self::assertStringContainsString( $phrases[1], $dashboard->messages[0]['message'] );
				}
			);
		}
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
		self::assertSame(
			'Extension a été désactivée dans Booster, mais WordPress n’a pas pu la supprimer.',
			$dashboard->messages[0]['message']
		);
	}

	public function test_unlink_clears_switch_to_releases_check_for_departed_identity_and_ignores_cleanup_failure(): void {
		$switch_store = new RemovalSwitchToReleasesCheckStore();
		$fixture      = $this->fixture( switch_checks: $switch_store );

		$result = $fixture->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );

		self::assertSame( 'unlinked', $result->status );
		self::assertTrue( $fixture->plugins->unlinked );
		self::assertSame(
			array(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
					'token'      => 'gh:R_example:11111111-1111-4111-8111-111111111111',
				),
			),
			$switch_store->cleared
		);

		// A throwing SwitchToReleasesCheckStore cleanup must never block recovery/unlink.
		$failing_switch_store        = new RemovalSwitchToReleasesCheckStore();
		$failing_switch_store->fails = true;
		$failing_fixture             = $this->fixture( switch_checks: $failing_switch_store );

		$failing_result = $failing_fixture->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );

		self::assertSame( 'unlinked', $failing_result->status );
		self::assertTrue( $failing_fixture->plugins->unlinked );
	}

	/** @return iterable<string, array{string, string, ?string, string}> */
	public static function removal_activity_and_logging_cases(): iterable {
		yield 'unlink succeeded' => array( 'unlink', 'unlinked', 'succeeded', 'package_unlinked' );
		yield 'delete succeeded' => array( 'unlink-and-delete', 'deleted', 'succeeded', 'package_deleted' );
		yield 'stale refusal' => array( 'unlink-and-delete', 'stale', 'failed', 'stale' );
		yield 'deactivation failed' => array( 'unlink-and-delete', 'deactivation_failed', 'failed', 'deactivation_failed' );
		yield 'files still present' => array( 'unlink-and-delete', 'files_still_present', 'failed', 'files_still_present' );
		yield 'deletion failed' => array( 'unlink-and-delete', 'deletion_failed', 'failed', 'deletion_failed' );
		yield 'lock release failed' => array( 'unlink-and-delete', 'operation_lock_failed', null, 'package_removal.unconfirmed' );
	}

	#[DataProvider( 'removal_activity_and_logging_cases' )]
	public function test_package_removal_records_activity_and_secret_free_logs(
		string $mode,
		string $scenario,
		?string $expected_status,
		string $expected_code
	): void {
		$this->with_activity_and_capture(
			function ( InMemoryActivityConnection $connection, ActivityStore $activity, TemporaryDebugCapture $capture, array &$heard ) use ( $mode, $scenario, $expected_status, $expected_code ): void {
				$fixture = $this->fixture( activity: $activity );
				$input   = in_array( $scenario, array( 'stale', 'deactivation_failed', 'files_still_present', 'deletion_failed', 'operation_lock_failed' ), true )
					? $this->configure_plugin_failure_scenario( $fixture, $scenario )
					: $this->input();
				if ( in_array( $scenario, array( 'unlinked', 'deleted' ), true ) ) {
					$fixture->gateway->physical_presence = static fn (): bool => false;
					$fixture->gateway->plugin_delete     = static fn (): bool => true;
				}

				$action = 'unlink' === $mode ? 'unlink-plugin' : 'unlink-delete-plugin';
				$fixture->service->execute( PackageOperation::from_input( $action, $input ) );

				self::assertCount( 1, $connection->rows );
				$expected_operation = 'unlink' === $mode ? 'package.unlink' : 'package.delete';
				self::assertSame( $expected_operation, $connection->rows[0]['operation'] );
				self::assertSame( $expected_status ?? 'incomplete', $connection->rows[0]['status'] );
				self::assertSame( $expected_code, null === $expected_status ? $connection->rows[0]['stage'] : $connection->rows[0]['reason'] );
				self::assertCount( 1, $heard );
				self::assertSame(
					array( $expected_operation, $expected_status ?? 'needs_attention', $expected_code ),
					array( $heard[0]['operation'] ?? null, $heard[0]['status'] ?? null, $heard[0]['reason'] ?? null )
				);

				$lines = array_column( $capture->snapshot()['entries'], 'line' );
				self::assertNotEmpty( $lines );
				$last = end( $lines );
				self::assertIsString( $last );
				self::assertStringContainsString( '"package_slug":"example"', $last );
				self::assertStringContainsString( '"provider":"gh"', $last );
				self::assertStringContainsString( '"operation":"' . ( 'unlink' === $mode ? 'package_unlink' : 'package_delete' ) . '"', $last );
			}
		);
	}

	public function test_package_recovery_records_activity_and_secret_free_logs(): void {
		$this->with_activity_and_capture(
			function ( InMemoryActivityConnection $connection, ActivityStore $activity, TemporaryDebugCapture $capture ): void {
				$recovery_fixture = $this->fixture( activity: $activity );
				$confirmation     = $recovery_fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
				$this->recover_plugin( $recovery_fixture->service, $confirmation );
				self::assertCount( 1, $connection->rows );
				self::assertSame( array( 'package.unlink', 'succeeded', 'package_recovery_unlinked' ), array( $connection->rows[0]['operation'], $connection->rows[0]['status'], $connection->rows[0]['reason'] ) );

				// Thrown ordinary unlink vs failed recovery emit distinct closed Activity reasons.
				$failing_fixture                          = $this->fixture( activity: $activity );
				$failing_fixture->plugins->unlink_failure = true;
				$this->assert_throws(
					RuntimeException::class,
					fn (): PackageRemovalResult => $failing_fixture->service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) ),
					'Expected unlink failure.'
				);
				self::assertSame( array( 'failed', 'package_unlink_failed' ), array( $connection->rows[1]['status'], $connection->rows[1]['reason'] ) );

				$this->assert_recover_throws( $failing_fixture->service, $confirmation, 'Expected recovery failure.' );
				self::assertSame( array( 'failed', 'package_recovery_failed' ), array( $connection->rows[2]['status'], $connection->rows[2]['reason'] ) );

				// Recovery lock acquisition failure and observation cleanup failure log package_slug, operation, and provider.
				$busy_fixture                  = $this->fixture( activity: $activity );
				$busy_fixture->lock->available = false;
				$this->assert_recover_throws( $busy_fixture->service, $confirmation, 'Expected recovery lock failure.' );
				$all_lines = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
				self::assertStringContainsString( '"step":"package_recovery_lock_acquire"', $all_lines );
				self::assertStringContainsString( '"operation":"package_recovery"', $all_lines );
				self::assertStringContainsString( '"package_slug":"example"', $all_lines );
				self::assertStringContainsString( '"provider":"gh"', $all_lines );

				$cleanup_fixture                         = $this->fixture( activity: $activity );
				$cleanup_fixture->gateway->cleanup_fails = true;
				$cleanup_confirmation                    = $cleanup_fixture->service->recovery_confirmation( 'plugin', 'example/example.php' );
				$this->recover_plugin( $cleanup_fixture->service, $cleanup_confirmation );
				$cleanup_lines = array_values(
					array_filter(
						array_column( $capture->snapshot()['entries'], 'line' ),
						static fn ( string $line ): bool => str_contains( $line, '"step":"recovery_cleanup_native_cache"' )
					)
				);
				self::assertCount( 1, $cleanup_lines );
				self::assertStringContainsString( '"operation":"package_recovery"', $cleanup_lines[0] );
				self::assertStringContainsString( '"package_slug":"example"', $cleanup_lines[0] );
				self::assertStringContainsString( '"provider":"gh"', $cleanup_lines[0] );
			}
		);
	}

	/**
	 * Asserts a callable throws the expected exception without swallowing PHPUnit AssertionFailedError.
	 *
	 * @template TException of Throwable
	 * @param class-string<TException> $exception_class
	 * @param callable(): mixed        $action
	 * @return TException
	 */
	private function assert_throws( string $exception_class, callable $action, string $message ): Throwable {
		try {
			$action();
		} catch ( AssertionFailedError $failure ) {
			throw $failure;
		} catch ( Throwable $failure ) {
			self::assertInstanceOf( $exception_class, $failure, $message );
			return $failure;
		}

		self::fail( $message );
	}

	/** @param array{adoption_token: string, digest: string, installed_digest: string} $confirmation */
	private function recover_plugin( PackageRemovalService $service, array $confirmation ): void {
		$service->recover( 'plugin', 'example/example.php', $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
	}

	/** @param array{adoption_token: string, digest: string, installed_digest: string} $confirmation */
	private function assert_recover_throws( PackageRemovalService $service, array $confirmation, string $message ): void {
		$this->assert_throws(
			RuntimeException::class,
			function () use ( $service, $confirmation ): void {
				$this->recover_plugin( $service, $confirmation );
			},
			$message
		);
	}

	private function record_verified_evidence( RemovalBranchCheckEvidenceStore $evidence, string $type, Package $package ): void {
		$evidence->begin_check( $type, $package, 'profile-a' );
		$evidence->record( $type, $package, 'profile-a', 'verified' );
	}

	/**
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	private function input( array $overrides = array(), string $type = 'plugin' ): array {
		return array_merge(
			array(
				'plugin' === $type ? 'file' : 'stylesheet' => 'plugin' === $type ? 'example/example.php' : 'example',
				'expected_source_revision'                 => '7',
				'expected_adoption_token'                  => 'gh:R_example:11111111-1111-4111-8111-111111111111',
				'confirm_package_removal'                  => '1',
			),
			$overrides
		);
	}

	/** @return array<string, string> */
	private function configure_plugin_failure_scenario( RemovalFixture $fixture, string $outcome_code ): array {
		$overrides = array();
		switch ( $outcome_code ) {
			case 'active_dependents':
				$fixture->gateway->plugin_active_dependents = true;
				break;
			case 'deactivation_failed':
				$fixture->gateway->plugin_active             = true;
				$fixture->gateway->deactivation_stays_active = true;
				break;
			case 'deletion_failed':
				$fixture->gateway->physical_presence = static fn (): bool => true;
				$fixture->gateway->plugin_delete     = static fn (): bool => false;
				break;
			case 'files_still_present':
				$fixture->gateway->physical_presence = static fn (): bool => true;
				$fixture->gateway->plugin_delete     = static fn (): bool => true;
				break;
			case 'management_state_uncertain':
				$fixture->gateway->capture_fails = true;
				break;
			case 'operation_in_progress':
				$fixture->lock->available = false;
				break;
			case 'operation_lock_failed':
				$fixture->gateway->physical_presence = static fn (): bool => false;
				$fixture->gateway->plugin_delete     = static fn (): bool => true;
				$fixture->lock->releasable           = false;
				break;
			case 'shared_plugin_directory':
				$fixture->gateway->plugin_shared_directory = true;
				break;
			case 'stale':
				$overrides['expected_source_revision'] = '999';
				break;
			case 'unsafe_path':
				$fixture->gateway->plugin_safe_path = false;
				break;
			default:
				throw new InvalidArgumentException( 'Unsupported plugin failure scenario: ' . $outcome_code );
		}

		return $this->input( $overrides );
	}

	private function dashboard_for( RemovalFixture $fixture ): Dashboard {
		$providers  = new ProviderRegistry();
		$secrets    = new SecretsFile( '/path/that/does/not/exist.php', array() );
		$operations = new PackageOperationService(
			$fixture->plugins,
			$fixture->themes,
			$this->createStub( DeploymentCoordinator::class ),
			$fixture->service,
			$fixture->lock,
			new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) )
		);

		return new Dashboard(
			new Database(),
			$fixture->plugins,
			new Booster(),
			$fixture->themes,
			new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ),
			package_operations: $operations
		);
	}

	/**
	 * @param 'plugin'|'theme'       $type
	 * @param 'dir'|'file'|'symlink' $kind
	 * @param callable(string): void $callback
	 */
	private function with_working_copy( string $type, string $marker, string $kind, callable $callback ): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Provide a disposable plugin root when no earlier suite defined it.
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-removal-plugins' );
		}
		$slug       = 'wc-refuse-' . bin2hex( random_bytes( 6 ) );
		$identifier = 'plugin' === $type ? $slug . '/' . $slug . '.php' : $slug;
		$root       = 'plugin' === $type ? (string) constant( 'WP_PLUGIN_DIR' ) : get_theme_root( $slug );
		$folder     = rtrim( $root, '/\\' ) . '/' . $slug;
		$marker_at  = $folder . '/' . $marker;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated working-copy fixture owned by this test.
		self::assertTrue( is_dir( $folder ) || mkdir( $folder, 0700, true ) );
		if ( 'dir' === $kind ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated VCS marker fixture owned by this test.
			self::assertTrue( mkdir( $marker_at, 0700 ) );
		} elseif ( 'file' === $kind ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated Git worktree/submodule marker fixture owned by this test.
			self::assertNotFalse( file_put_contents( $marker_at, 'gitdir: /tmp/worktree' ) );
		} else {
			self::assertTrue( symlink( sys_get_temp_dir() . '/ran-booster-missing-vcs-' . $slug, $marker_at ) );
		}

		try {
			$callback( $identifier );
		} finally {
			if ( 'dir' === $kind && is_dir( $marker_at ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable VCS marker fixture.
				rmdir( $marker_at );
			} elseif ( file_exists( $marker_at ) || is_link( $marker_at ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable VCS marker fixture.
				unlink( $marker_at );
			}
			if ( is_dir( $folder ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable package fixture folder.
				rmdir( $folder );
			}
		}
	}

	/**
	 * @param callable(InMemoryActivityConnection, ActivityStore, TemporaryDebugCapture, list<array<string, mixed>>&): void $callback
	 */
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$callback( $connection, $activity, $capture, $heard );
		} finally {
			BoosterLogger::configure_capture( null );
			unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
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
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'running',
			'mutation_started_at'     => null,
			'outcome_code'            => null,
			'finished_at'             => null,
			'created_at'              => '2026-10-20 00:00:00',
			'request_json'            => ( new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1 ) )->to_json(),
		);
	}

	private function attempts( ?AttemptRepositoryDatabase $database = null ): DeploymentAttemptRepository {
		return new DeploymentAttemptRepository(
			$database ?? new AttemptRepositoryDatabase(),
			'wp_ran_booster_attempts',
			database_lifecycle: $this->createStub( Database::class )
		);
	}

	private function fixture(
		string $plugin_file = 'example/example.php',
		string $theme_stylesheet = 'example',
		?DeploymentAttemptRepository $attempts = null,
		bool $omit_attempts = false,
		?WordPressUpdaterLock $lock = null,
		?RepositoryBranchCheckEvidenceStore $evidence = null,
		?SwitchToReleasesCheckStore $switch_checks = null,
		?ActivityStore $activity = null
	): RemovalFixture {
		$plugin = Plugin::from_wp_array(
			$plugin_file,
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$theme  = new class( $theme_stylesheet ) extends Theme {
			public function __construct( string $stylesheet = '' ) {
				$this->stylesheet = $stylesheet;
				$this->name       = 'Example';
			}
		};
		foreach ( array( $plugin, $theme ) as $package ) {
			$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
			$package->set_deployment_policy( DeploymentPolicy::MANUAL );
			$package->set_source( PackageSource::BRANCH, 7 );
			$package->set_adoption_token( 'gh:R_example:11111111-1111-4111-8111-111111111111' );
		}
		$plugins                    = new RemovalPluginRepository( $plugin );
		$themes                     = new RemovalThemeRepository( $theme );
		$gateway                    = new RemovalGateway( $plugin_file, $theme_stylesheet );
		$gateway->physical_presence = static fn ( string $type ): bool => 'plugin' === $type ? $plugins->installed : $themes->installed;
		$fixture_lock               = new RemovalUpdaterLock();
		$service_lock               = $lock ?? $fixture_lock;

		return new RemovalFixture(
			$plugin,
			$theme,
			$plugins,
			$themes,
			$gateway,
			$fixture_lock,
			new PackageRemovalService(
				$plugins,
				$themes,
				$gateway,
				$omit_attempts ? null : ( $attempts ?? $this->attempts() ),
				$service_lock,
				$evidence,
				$switch_checks,
				$activity
			)
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final readonly class RemovalFixture {
	public function __construct(
		public Plugin $plugin,
		public Theme $theme,
		public RemovalPluginRepository $plugins,
		public RemovalThemeRepository $themes,
		public RemovalGateway $gateway,
		public RemovalUpdaterLock $lock,
		public PackageRemovalService $service
	) {
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Shared in-memory removal repository state for this test suite.
trait RemovalRepositoryState {
	public bool $hydrate_fails        = false;
	public string $record_digest      = 'record';
	public ?string $replacement_token = null;
	public bool $installed            = true;
	public bool $unlinked             = false;
	public bool $unlink_failure       = false;

	abstract protected function target_package(): Package;

	abstract protected function target_type_code(): int;

	protected function disable_package_for_removal( Package $package ): PackageMutationResult {
		$package->set_deployment_policy( DeploymentPolicy::DISABLED );
		$package->set_source( $package->get_source(), $package->get_source_revision() + 1 );

		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	public function recovery_record( string $identifier ): array {
		$package = $this->target_package();
		return array(
			'id'             => '1',
			'package'        => $identifier,
			'type'           => $this->target_type_code(),
			'adoption_token' => (string) $package->get_adoption_token(),
			'source'         => $package->get_source()->value,
			'digest'         => $this->record_digest,
		);
	}

	public function recover_unlink( string $identifier, string $expected_token, string $expected_record_digest, callable $guard ): PackageMutationResult {
		$stored_token = $this->replacement_token ?? $this->target_package()->get_adoption_token();
		if ( $expected_token !== $stored_token || $expected_record_digest !== $this->record_digest ) {
			throw new RuntimeException( 'The management record changed.' );
		}
		$guard();
		return $this->record_recovery_unlink( $identifier );
	}

	public function is_installed( string $identifier ): bool {
		unset( $identifier );
		return $this->installed;
	}

	/** @param string $identifier */
	public function record_recovery_unlink( $identifier ): PackageMutationResult {
		unset( $identifier );
		if ( $this->unlink_failure ) {
			return PackageMutationResult::failed(
				operation: PackageStorageOperation::DELETE,
				diagnostic_id: 'fixture_unlink_failed',
				message: 'Fixture unlink failed.',
				recovery_required: true
			);
		}
		$this->unlinked = true;

		return PackageMutationResult::changed( PackageStorageOperation::DELETE );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalPluginRepository extends PluginRepository {
	use RemovalRepositoryState;

	public function __construct( private readonly Plugin $package ) {
	}

	protected function target_package(): Plugin {
		return $this->package;
	}

	protected function target_type_code(): int {
		return 1;
	}

	public function booster_plugin_from_file( mixed $file ): Plugin {
		unset( $file );
		if ( $this->hydrate_fails ) {
			throw new RuntimeException( 'Corrupt package hydration.' );
		}
		return $this->package;
	}

	public function disable_plugin_for_removal( Plugin $plugin ): PackageMutationResult {
		return $this->disable_package_for_removal( $plugin );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalThemeRepository extends ThemeRepository {
	use RemovalRepositoryState;

	public function __construct( private readonly Theme $package ) {
	}

	protected function target_package(): Theme {
		return $this->package;
	}

	protected function target_type_code(): int {
		return 2;
	}

	public function booster_theme_from_stylesheet( mixed $stylesheet ): Theme {
		unset( $stylesheet );
		if ( $this->hydrate_fails ) {
			throw new RuntimeException( 'Corrupt package hydration.' );
		}
		return $this->package;
	}

	public function disable_theme_for_removal( Theme $theme ): PackageMutationResult {
		return $this->disable_package_for_removal( $theme );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {
	/** @var array<string, mixed> */
	private array $records   = array();
	public bool $clear_fails = false;

	public function __construct() {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalSwitchToReleasesCheckStore extends SwitchToReleasesCheckStore {
	/** @var list<array{type: string, identifier: string, token: string}> */
	public array $cleared = array();
	public bool $fails    = false;

	public function clear_identity( string $type, string $identifier, string $token ): void {
		if ( $this->fails ) {
			throw new RuntimeException( 'Fixture switch-to-releases check clear failed.' );
		}

		$this->cleared[] = array(
			'type'       => $type,
			'identifier' => $identifier,
			'token'      => $token,
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalGateway implements PackageRemovalGateway {
	public string $fingerprint                 = 'installed';
	public bool $cleanup_fails                 = false;
	public ?\Closure $on_installed_fingerprint = null;
	/** @var \Closure(string): bool|null */
	public ?\Closure $physical_presence    = null;
	public bool $capture_fails             = false;
	public bool $plugin_active             = false;
	public bool $plugin_active_dependents  = false;
	public bool $plugin_shared_directory   = false;
	public bool $plugin_safe_path          = true;
	public bool $theme_safe_path           = true;
	public bool $deactivation_stays_active = false;
	public ?string $theme_blocker          = null;
	/** @var callable(): bool|null */
	public $plugin_delete = null;
	/** @var callable(): bool|null */
	public $theme_delete = null;
	/** @var list<string> */
	public array $invalidated = array();
	/** @var list<string> */
	public array $events = array();

	public function __construct(
		private readonly string $plugin_identifier = 'example/example.php',
		private readonly string $theme_identifier = 'example'
	) {
	}

	public function installed_targets( string $type ): array {
		return array( 'plugin' === $type ? $this->plugin_identifier : $this->theme_identifier => 'Example' );
	}

	public function installed_fingerprint( string $type, string $identifier ): string {
		unset( $type, $identifier );
		$this->on_installed_fingerprint?->__invoke();
		return $this->fingerprint;
	}

	/** @return \Closure(): bool */
	public function deletion_postcondition( string $type, string $identifier, bool $allow_absent = false ): \Closure {
		unset( $allow_absent, $identifier );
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
		return null === $this->plugin_delete ? false : ( $this->plugin_delete )();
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
		return null === $this->theme_delete ? false : ( $this->theme_delete )();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalUpdaterLock extends WordPressUpdaterLock {
	public bool $available  = true;
	public bool $releasable = true;
	public ?string $current = null;
	/** @var list<string> */
	public array $events = array();

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		$this->events[] = 'acquire';
		if ( ! $this->available ) {
			throw new RuntimeException( 'Fixture lock unavailable.' );
		}

		return 'fixture-lock';
	}

	public function current_token(): ?string {
		return $this->current ?? ( $this->available ? 'fixture-lock' : null );
	}

	public function release( string $token ): bool {
		$this->events[] = 'release:' . $token;
		return $this->releasable;
	}
}
