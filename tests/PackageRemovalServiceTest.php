<?php

declare(strict_types=1);

namespace RAN\Tests;

require_once __DIR__ . '/Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/Support/WPError.php';
require_once __DIR__ . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/RepositoryProvider/SelectionContextDatabase.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageAdminController;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\ManagedRepository;
use RAN\PackageOperation;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalResult;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\WordPress\WordPressUpdaterLock;
use WP_Error;

final class PackageRemovalServiceTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_repository_admin_translations']    = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_repository_admin_translations']
		);
	}

	public function test_deletion_uses_physical_target_absence_instead_of_installed_metadata(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'partial', 'gone-false', 'gone-throw', 'replacement', 'capture-failure', 'observation-failure' ) as $state ) {
				$fixture                                 = $this->fixture();
				$repository                              = 'plugin' === $type ? $fixture->plugins : $fixture->themes;
				$presence_reads                          = 0;
				$fixture->gateway->capture_fails         = 'capture-failure' === $state;
				$fixture->gateway->physical_presence     = static function ( string $type ) use ( $state, &$presence_reads ): bool {
					unset( $type );
					++$presence_reads;
					if ( 'observation-failure' === $state ) {
						throw new \RuntimeException( 'Physical root observation unavailable.' );
					}
					return 'partial' === $state || ( 'replacement' === $state && $presence_reads > 1 );
				};
				$fixture->gateway->{ $type . '_delete' } = static function () use ( $repository, $state ): bool {
					// Metadata disappears in partial deletion, but can stay cached after full deletion.
					$repository->installed = 'partial' !== $state;
					if ( 'gone-throw' === $state ) {
						throw new \RuntimeException( 'Native hook threw after physical deletion.' );
					}
					return 'gone-false' !== $state;
				};
				$input                                   = 'plugin' === $type ? $this->input() : $this->theme_input();
				$result                                  = $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-' . $type, $input ) );
				self::assertSame(
					match ( $state ) {
					'partial' => 'files_still_present',
					'replacement', 'capture-failure', 'observation-failure' => 'management_state_uncertain',
					default => '' },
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
			try {
				$fixture->service->recover( 'plugin', 'example/example.php', $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
				self::fail( 'A changed confirmation target must be rejected.' );
			} catch ( \RuntimeException ) {
				self::assertFalse( $fixture->plugins->unlinked );
				self::assertSame( array(), $fixture->gateway->invalidated );
			}
		}
	}

	public function test_recovery_rejects_uncertain_work_storage_and_releases_lock(): void {
		$fixture              = $this->fixture();
		$database             = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$attempts             = $this->attempts( $database );
		$lock                 = new RemovalUpdaterLock();
		$service              = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $attempts, $lock );
		$confirmation         = $service->recovery_confirmation( 'plugin', 'example/example.php' );
		$database->fail_reads = true;
		try {
			$service->recover( 'plugin', 'example/example.php', $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
			self::fail( 'Unresolved target work must prevent recovery.' );
		} catch ( \RuntimeException ) {
			self::assertFalse( $fixture->plugins->unlinked );
			self::assertNotEmpty( $database->queries );
			self::assertSame( array( 'acquire', 'release:fixture-lock' ), $lock->events );
		}
	}

	public function test_recovery_review_refuses_missing_running_or_unreadable_work_state_before_offering_confirmation(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'missing', 'running', 'unreadable' ) as $state ) {
				$fixture    = $this->fixture();
				$identifier = 'plugin' === $type ? 'example/example.php' : 'example';
				$database   = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
				$attempts   = 'missing' === $state ? null : $this->attempts( $database );
				if ( 'running' === $state ) {
					$database->rows = array(
						array(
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
							'request_json'            => ( new \RAN\Deployment\DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1 ) )->to_json(),
						),
					);
					self::assertSame( \RAN\Deployment\DeploymentState::RUNNING, \RAN\Deployment\DeploymentAttempt::from_database( $database->rows[0] )->get_state() );
				} elseif ( 'unreadable' === $state ) {
					$database->fail_reads = true;
				}
				$lock    = new RemovalUpdaterLock();
				$service = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $attempts, $lock );

				try {
					$service->recovery_confirmation( $type, $identifier );
					self::fail( 'Unverified work state must prevent a removal confirmation.' );
				} catch ( \RuntimeException $failure ) {
					if ( 'missing' === $state ) {
						self::assertSame( 'The recovery operation state is unavailable.', $failure->getMessage() );
					} elseif ( 'running' === $state ) {
						self::assertSame( 'Unresolved deployment work prevents recovery.', $failure->getMessage() );
					}
					self::assertFalse( $fixture->plugins->unlinked );
					self::assertFalse( $fixture->themes->unlinked );
					self::assertSame( array(), $fixture->gateway->events );
					self::assertSame( array(), $fixture->gateway->invalidated );
					self::assertSame( array(), $lock->events );
				}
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
			try {
				PackageOperation::from_input( 'unlink-plugin', array_merge( $this->input(), $override ) );
				self::fail( 'Expected an invalid removal request.' );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}

		$operation = PackageOperation::from_input( 'unlink-delete-plugin', $this->input() );
		self::assertSame( 'unlink-and-delete', $operation->operation );
		self::assertSame( 7, $operation->get_expected_source_revision() );
	}

	public function test_stale_revision_changes_nothing(): void {
		$fixture = $this->fixture();
		$result  = $fixture->service->execute(
			PackageOperation::from_input(
				'unlink-delete-plugin',
				$this->input( array( 'expected_source_revision' => '6' ) )
			)
		);

		self::assertSame( 'failed', $result->status );
		self::assertSame( 'stale', $result->outcome_code );
		self::assertEquals( PackageRemovalResult::failed( outcome_code: 'stale' ), $result );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertFalse( $fixture->plugins->unlinked );
		self::assertSame( array(), $fixture->gateway->events );
	}

	public function test_confirmed_unlink_leaves_package_files_installed(): void {
		$fixture = $this->fixture();
		$result  = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-plugin', $this->input() )
		);

		self::assertSame( 'unlinked', $result->status );
		self::assertTrue( $fixture->plugins->unlinked );
		self::assertTrue( $fixture->plugins->installed );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertSame( array(), $fixture->gateway->events );
	}

	public function test_confirmed_unlink_clears_branch_evidence_before_the_same_identity_can_be_reused(): void {
		$fixture  = $this->fixture();
		$evidence = new RemovalBranchCheckEvidenceStore();
		$evidence->begin_check( 'plugin', $fixture->plugin, 'profile-a' );
		$evidence->record( 'plugin', $fixture->plugin, 'profile-a', 'verified' );
		$service = new PackageRemovalService(
			$fixture->plugins,
			$fixture->themes,
			$fixture->gateway,
			$this->attempts(),
			new RemovalUpdaterLock(),
			$evidence
		);

		self::assertNotNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
		self::assertSame( 'unlinked', $service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) )->status );
		self::assertNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
	}

	public function test_failed_unlink_conservatively_invalidates_branch_evidence(): void {
		$fixture                          = $this->fixture();
		$evidence                         = new RemovalBranchCheckEvidenceStore();
		$fixture->plugins->unlink_failure = true;
		$service                          = new PackageRemovalService(
			$fixture->plugins,
			$fixture->themes,
			$fixture->gateway,
			$this->attempts(),
			new RemovalUpdaterLock(),
			$evidence
		);
		$evidence->begin_check( 'plugin', $fixture->plugin, 'profile-a' );
		$evidence->record( 'plugin', $fixture->plugin, 'profile-a', 'verified' );

		try {
			$service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );
			self::fail( 'Failed unlink should preserve the invalidated branch evidence state.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Fixture unlink failed.', $failure->getMessage() );
		}
		self::assertFalse( $fixture->plugins->unlinked );
		self::assertNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
	}

	public function test_optional_evidence_failure_does_not_block_removal_or_native_cleanup(): void {
		$fixture  = $this->fixture();
		$evidence = new RemovalBranchCheckEvidenceStore();
		$service  = new PackageRemovalService(
			$fixture->plugins,
			$fixture->themes,
			$fixture->gateway,
			$this->attempts(),
			new RemovalUpdaterLock(),
			$evidence
		);
		$evidence->begin_check( 'plugin', $fixture->plugin, 'profile-a' );
		$evidence->record( 'plugin', $fixture->plugin, 'profile-a', 'verified' );
		$evidence->clear_fails = true;

		self::assertSame( 'unlinked', $service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) )->status );
		self::assertTrue( $fixture->plugins->unlinked );
		self::assertNotNull( $evidence->find( 'plugin', $fixture->plugin, 'profile-a' ) );
		self::assertSame( array( 'plugin:example/example.php' ), $fixture->gateway->invalidated );
	}

	public function test_confirmed_unlink_uses_the_shared_updater_lock(): void {
		$fixture = $this->fixture();
		$lock    = new RemovalUpdaterLock();
		$service = new PackageRemovalService(
			$fixture->plugins,
			$fixture->themes,
			$fixture->gateway,
			$this->attempts(),
			$lock
		);

		$result = $service->execute(
			PackageOperation::from_input( 'unlink-plugin', $this->input() )
		);

		self::assertSame( 'unlinked', $result->status );
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $lock->events );
	}

	public function test_changed_lock_token_refuses_before_removal(): void {
		$fixture       = $this->fixture();
		$lock          = new RemovalUpdaterLock();
		$lock->current = 'replacement-lock';
		$service       = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $this->attempts(), $lock );

		$result = $service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );
		self::assertSame( 'operation_in_progress', $result->outcome_code );
		self::assertFalse( $fixture->plugins->unlinked );
	}

	public function test_recovery_confirmation_preflight_cannot_admit_a_replaced_lock_token(): void {
		$fixture                                    = $this->fixture();
		$lock                                       = new RemovalUpdaterLock();
		$fixture->gateway->on_installed_fingerprint = static function () use ( $lock ): void {
			$lock->current = 'replacement-lock';
		};
		$service                                    = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $this->attempts(), $lock );
		$result                                     = $service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );
		self::assertSame( 'operation_in_progress', $result->outcome_code );
		self::assertFalse( $fixture->plugins->unlinked );
	}

	public function test_ordinary_removals_and_recovery_refuse_live_or_malformed_locks_and_reclaim_expired_locks(): void {
		$previous_database = $GLOBALS['wpdb'] ?? null;
		$database          = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database for the actual WordPress updater lock.
		$GLOBALS['wpdb'] = $database;
		try {
			foreach ( array( 'malformed', (string) ( time() + 600 ) ) as $held ) {
				foreach ( array( 'unlink-plugin', 'unlink-delete-plugin' ) as $action ) {
					$fixture                                    = $this->fixture();
					$database->option_rows['auto_updater.lock'] = $held;
					$service                                    = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $this->attempts( $database ), new WordPressUpdaterLock() );
					$result                                     = $service->execute( PackageOperation::from_input( $action, $this->input() ) );
					self::assertSame( 'operation_in_progress', $result->outcome_code );
					self::assertSame( $held, $database->option_rows['auto_updater.lock'] );
					// The refused Unlink leaves the holder its read observed for the failure notice to name.
					self::assertSame( $held, WordPressUpdaterLock::take_refusal() );
					self::assertFalse( $fixture->plugins->unlinked );
					self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
					self::assertSame( 7, $fixture->plugin->get_source_revision() );
					self::assertSame( array(), $fixture->gateway->events );
				}

				$fixture                                    = $this->fixture();
				$service                                    = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $this->attempts( $database ), new WordPressUpdaterLock() );
				$confirmation                               = $service->recovery_confirmation( 'plugin', 'example/example.php' );
				$database->option_rows['auto_updater.lock'] = $held;
				try {
					$service->recover( 'plugin', 'example/example.php', $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
					self::fail( 'A live or malformed updater lock admitted legacy recovery.' );
				} catch ( \RuntimeException ) {
					self::assertSame( $held, $database->option_rows['auto_updater.lock'] );
					self::assertFalse( $fixture->plugins->unlinked );
				}
			}

			// Valid hour-old expired locks are reclaimed cleanly under PU-039's single reclaim rule.
			$expired                                    = (string) ( time() - 7200 );
			$fixture                                    = $this->fixture();
			$database->option_rows['auto_updater.lock'] = $expired;
			$service                                    = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $this->attempts( $database ), new WordPressUpdaterLock() );
			$result                                     = $service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );
			self::assertSame( 'unlinked', $result->status );
			self::assertTrue( $fixture->plugins->unlinked );
			self::assertArrayNotHasKey( 'auto_updater.lock', $database->option_rows );

			$fixture                                    = $this->fixture();
			$service                                    = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $this->attempts( $database ), new WordPressUpdaterLock() );
			$confirmation                               = $service->recovery_confirmation( 'plugin', 'example/example.php' );
			$database->option_rows['auto_updater.lock'] = $expired;
			$service->recover( 'plugin', 'example/example.php', $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
			self::assertTrue( $fixture->plugins->unlinked );
			self::assertArrayNotHasKey( 'auto_updater.lock', $database->option_rows );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the inherited database after this isolated lock proof.
			$GLOBALS['wpdb'] = $previous_database;
		}
	}

	public function test_plain_unlink_lock_contention_changes_nothing(): void {
		$fixture         = $this->fixture();
		$lock            = new RemovalUpdaterLock();
		$lock->available = false;
		$service         = new PackageRemovalService(
			$fixture->plugins,
			$fixture->themes,
			$fixture->gateway,
			$this->attempts(),
			$lock
		);

		$result = $service->execute(
			PackageOperation::from_input( 'unlink-plugin', $this->input() )
		);

		self::assertSame( 'failed', $result->status );
		self::assertSame( 'operation_in_progress', $result->outcome_code );
		self::assertFalse( $fixture->plugins->unlinked );
	}

	public function test_plain_unlink_lock_release_failure_does_not_report_success(): void {
		$fixture          = $this->fixture();
		$lock             = new RemovalUpdaterLock();
		$lock->releasable = false;
		$service          = new PackageRemovalService(
			$fixture->plugins,
			$fixture->themes,
			$fixture->gateway,
			$this->attempts(),
			$lock
		);

		$result = $service->execute(
			PackageOperation::from_input( 'unlink-plugin', $this->input() )
		);

		self::assertSame( 'failed', $result->status );
		self::assertSame( 'operation_lock_failed', $result->outcome_code );
		self::assertTrue( $fixture->plugins->unlinked );
	}

	public function test_destructive_removal_cleans_only_target_observations_without_blocking_on_cleanup_failure(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( false, true ) as $cleanup_failure ) {
				$fixture    = $this->fixture();
				$package    = 'plugin' === $type ? $fixture->plugin : $fixture->theme;
				$other      = 'plugin' === $type ? $fixture->theme : $fixture->plugin;
				$other_type = 'plugin' === $type ? 'theme' : 'plugin';
				$repository = 'plugin' === $type ? $fixture->plugins : $fixture->themes;
				$evidence   = new RemovalBranchCheckEvidenceStore();
				$evidence->begin_check( $type, $package, 'profile-a' );
				$evidence->record( $type, $package, 'profile-a', 'verified' );
				$observed_package = clone $package;
				$evidence->begin_check( $other_type, $other, 'profile-a' );
				$evidence->record( $other_type, $other, 'profile-a', 'verified' );
				$evidence->clear_fails                   = $cleanup_failure;
				$fixture->gateway->cleanup_fails         = $cleanup_failure;
				$fixture->gateway->{ $type . '_delete' } = static function () use ( $repository ): bool {
					$repository->installed = false;
					return true;
				};
				$service                                 = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $this->attempts(), new RemovalUpdaterLock(), $evidence );
				$input                                   = 'plugin' === $type ? $this->input() : $this->theme_input();
				self::assertSame( 'deleted', $service->execute( PackageOperation::from_input( 'unlink-delete-' . $type, $input ) )->status );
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
			$input                              = 'plugin' === $type ? $this->input() : $this->theme_input();
			self::assertSame( 'unlinked', $fixture->service->execute( PackageOperation::from_input( 'unlink-' . $type, $input ) )->status );
			self::assertSame( array(), $fixture->gateway->events );
		}
	}

	public function test_plugin_is_disabled_deactivated_uninstalled_deleted_then_unlinked(): void {
		$fixture                         = $this->fixture();
		$fixture->gateway->plugin_active = true;
		$fixture->gateway->plugin_delete = static function () use ( $fixture ): bool {
			$fixture->plugins->installed = false;
			return true;
		};

		$result = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
		);

		self::assertSame( 'deleted', $result->status );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->plugin->get_deployment_policy() );
		self::assertSame( 8, $fixture->plugin->get_source_revision() );
		self::assertTrue( $fixture->plugins->unlinked );
		self::assertSame(
			array( 'plugin_path', 'plugin_shared', 'plugin_dependents', 'plugin_active', 'plugin_deactivate', 'plugin_active', 'plugin_delete' ),
			$fixture->gateway->events
		);
	}

	public function test_destructive_removal_uses_the_shared_updater_lock(): void {
		$fixture                         = $this->fixture();
		$lock                            = new RemovalUpdaterLock();
		$fixture->gateway->plugin_delete = static function () use ( $fixture ): bool {
			$fixture->plugins->installed = false;
			return true;
		};
		$service                         = new PackageRemovalService(
			$fixture->plugins,
			$fixture->themes,
			$fixture->gateway,
			$this->attempts(),
			$lock
		);

		$result = $service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
		);

		self::assertSame( 'deleted', $result->status );
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $lock->events );
	}

	public function test_updater_lock_contention_changes_nothing(): void {
		$fixture         = $this->fixture();
		$lock            = new RemovalUpdaterLock();
		$lock->available = false;
		$service         = new PackageRemovalService(
			$fixture->plugins,
			$fixture->themes,
			$fixture->gateway,
			$this->attempts(),
			$lock
		);

		$result = $service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
		);

		self::assertSame( 'operation_in_progress', $result->outcome_code );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertSame( 7, $fixture->plugin->get_source_revision() );
		self::assertFalse( $fixture->plugins->unlinked );
	}

	public function test_active_plugin_dependents_leave_the_managed_package_unchanged(): void {
		$fixture                                    = $this->fixture();
		$fixture->gateway->plugin_active_dependents = true;

		$result = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
		);

		self::assertSame( 'active_dependents', $result->outcome_code );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertSame( 7, $fixture->plugin->get_source_revision() );
		self::assertFalse( $fixture->plugins->unlinked );
		self::assertSame( array( 'plugin_path', 'plugin_shared', 'plugin_dependents' ), $fixture->gateway->events );
	}

	#[DataProvider( 'unsafe_plugin_deletion_states' )]
	public function test_unsafe_plugin_deletion_preconditions_change_nothing(
		bool $safe_path,
		bool $shared_directory,
		string $outcome_code
	): void {
		$fixture                                   = $this->fixture();
		$fixture->gateway->plugin_safe_path        = $safe_path;
		$fixture->gateway->plugin_shared_directory = $shared_directory;

		$result = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
		);

		self::assertSame( $outcome_code, $result->outcome_code );
		self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
		self::assertSame( 7, $fixture->plugin->get_source_revision() );
		self::assertFalse( $fixture->plugins->unlinked );
	}

	/** @return list<array{bool, bool, string}> */
	public static function unsafe_plugin_deletion_states(): array {
		return array(
			array( false, false, 'unsafe_path' ),
			array( true, true, 'shared_plugin_directory' ),
		);
	}

	public function test_failed_plugin_deactivation_leaves_the_managed_package_disabled(): void {
		$fixture                                     = $this->fixture();
		$fixture->gateway->plugin_active             = true;
		$fixture->gateway->deactivation_stays_active = true;

		$result = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
		);

		self::assertSame( 'deactivation_failed', $result->outcome_code );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->plugin->get_deployment_policy() );
		self::assertFalse( $fixture->plugins->unlinked );
		self::assertNotContains( 'plugin_delete', $fixture->gateway->events );
	}

	public function test_reported_deletion_must_also_remove_the_files(): void {
		$fixture                         = $this->fixture();
		$fixture->gateway->plugin_delete = static fn (): bool => true;

		$result = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
		);

		self::assertSame( 'files_still_present', $result->outcome_code );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->plugin->get_deployment_policy() );
		self::assertFalse( $fixture->plugins->unlinked );
	}

	public function test_verified_absence_wins_over_an_unreliable_word_press_return_value(): void {
		$fixture                         = $this->fixture();
		$fixture->gateway->plugin_delete = static function () use ( $fixture ): bool {
			$fixture->plugins->installed = false;
			return false;
		};

		$result = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
		);

		self::assertSame( 'deleted', $result->status );
		self::assertTrue( $fixture->plugins->unlinked );
	}

	public function test_files_deleted_but_management_unlink_failure_is_bounded(): void {
		$fixture                          = $this->fixture();
		$fixture->plugins->unlink_failure = true;
		$fixture->gateway->plugin_delete  = static function () use ( $fixture ): bool {
			$fixture->plugins->installed = false;
			return true;
		};

		$result = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
		);

		self::assertSame( 'management_state_uncertain', $result->outcome_code );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->plugin->get_deployment_policy() );
		self::assertFalse( $fixture->plugins->unlinked );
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

		$result = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-theme', $this->theme_input() )
		);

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

		$result = $fixture->service->execute(
			PackageOperation::from_input( 'unlink-delete-theme', $this->theme_input() )
		);

		self::assertSame( 'deleted', $result->status );
		self::assertSame( DeploymentPolicy::DISABLED, $fixture->theme->get_deployment_policy() );
		self::assertSame( 8, $fixture->theme->get_source_revision() );
		self::assertTrue( $fixture->themes->unlinked );
		self::assertSame( array( 'theme_path', 'theme_blocker', 'theme_delete' ), $fixture->gateway->events );
	}

	public function test_disabled_file_modifications_prevent_any_state_change(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$fixture = $this->fixture();

		$this->expectException( \RuntimeException::class );
		try {
			$fixture->service->execute(
				PackageOperation::from_input( 'unlink-delete-plugin', $this->input() )
			);
		} finally {
			self::assertSame( DeploymentPolicy::MANUAL, $fixture->plugin->get_deployment_policy() );
			self::assertFalse( $fixture->plugins->unlinked );
		}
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

	#[DataProvider( 'working_copy_deletion_cases' )]
	public function test_working_copy_deletion_is_refused_before_deactivation_or_file_removal(
		string $type,
		string $marker,
		string $kind
	): void {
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
			$fixture = 'plugin' === $type ? $this->fixture( $identifier, 'example' ) : $this->fixture( 'example/example.php', $identifier );
			if ( 'plugin' === $type ) {
				$fixture->gateway->plugin_active = true;
			}
			$input  = 'plugin' === $type ? $this->input( array( 'file' => $identifier ) ) : $this->theme_input( array( 'stylesheet' => $identifier ) );
			$result = $fixture->service->execute( PackageOperation::from_input( 'unlink-delete-' . $type, $input ) );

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

	public function test_dashboard_maps_only_bounded_removal_failures_to_safe_notices(): void {
		$dashboard  = ( new \ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$controller = ( new \ReflectionClass( PackageAdminController::class ) )->newInstanceWithoutConstructor();
		$method     = new \ReflectionMethod( PackageAdminController::class, 'removal_failure' );
		$operation  = PackageOperation::from_input( 'unlink-delete-plugin', $this->input() );

		foreach (
			array(
				'active_dependents',
				'deactivation_failed',
				'deletion_failed',
				'files_still_present',
				'management_state_uncertain',
				'operation_in_progress',
				'operation_lock_failed',
				'shared_plugin_directory',
				'stale',
				'unsafe_path',
				'working_copy',
			) as $outcome_code
		) {
			$dashboard->messages = array();
			$method->invoke(
				$controller,
				$operation,
				$outcome_code,
				static function ( WP_Error $message ) use ( $dashboard ): void {
					$dashboard->messages[] = array(
						'type'    => 'error',
						'code'    => $message->get_error_code(),
						'data'    => $message->get_error_data(),
						'message' => $message->get_error_message(),
					);
				}
			);
			self::assertCount( 1, $dashboard->messages );
			self::assertSame(
				'ran_booster_package_removal_' . $outcome_code,
				$dashboard->messages[0]['code']
			);
			self::assertStringNotContainsString(
				'example/example.php',
				$dashboard->messages[0]['message']
			);
		}
		self::assertStringContainsString( 'version-controlled working copy', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Stop managing plugin', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Plugins screen', $dashboard->messages[0]['message'] );

		$dashboard->messages = array();
		$method->invoke(
			$controller,
			PackageOperation::from_input( 'unlink-delete-theme', $this->theme_input() ),
			'working_copy',
			static function ( WP_Error $message ) use ( $dashboard ): void {
				$dashboard->messages[] = array( 'message' => $message->get_error_message() );
			}
		);
		self::assertStringContainsString( 'version-controlled working copy', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Stop managing theme', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Themes screen', $dashboard->messages[0]['message'] );
	}

	public function test_dashboard_removal_failure_uses_contextual_package_type_translation(): void {
		$dashboard  = ( new \ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$controller = ( new \ReflectionClass( PackageAdminController::class ) )->newInstanceWithoutConstructor();
		$method     = new \ReflectionMethod( PackageAdminController::class, 'removal_failure' );
		$operation  = PackageOperation::from_input( 'unlink-delete-plugin', $this->input() );
		$GLOBALS['ran_booster_repository_admin_translations'] = array(
			'ran-booster' => array(
				"package type\4Plugin" => 'Extension',
				'%s was disabled in Booster, but WordPress could not delete it.' => '%s a été désactivée dans Booster, mais WordPress n’a pas pu la supprimer.',
			),
		);

		$method->invoke(
			$controller,
			$operation,
			'deletion_failed',
			static function ( WP_Error $message ) use ( $dashboard ): void {
				$dashboard->messages[] = array( 'message' => $message->get_error_message() );
			}
		);

		self::assertSame( 'Extension a été désactivée dans Booster, mais WordPress n’a pas pu la supprimer.', $dashboard->messages[0]['message'] );
	}

	public function test_unlink_clears_switch_to_releases_check_for_departed_identity_and_ignores_cleanup_failure(): void {
		$fixture      = $this->fixture();
		$switch_store = new RemovalSwitchToReleasesCheckStore();
		$service      = new PackageRemovalService(
			$fixture->plugins,
			$fixture->themes,
			$fixture->gateway,
			$this->attempts(),
			new RemovalUpdaterLock(),
			null,
			$switch_store
		);

		$result = $service->execute(
			PackageOperation::from_input( 'unlink-plugin', $this->input() )
		);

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
		$failing_fixture             = $this->fixture();
		$failing_switch_store        = new RemovalSwitchToReleasesCheckStore();
		$failing_switch_store->fails = true;
		$failing_service             = new PackageRemovalService(
			$failing_fixture->plugins,
			$failing_fixture->themes,
			$failing_fixture->gateway,
			$this->attempts(),
			new RemovalUpdaterLock(),
			null,
			$failing_switch_store
		);

		$failing_result = $failing_service->execute(
			PackageOperation::from_input( 'unlink-plugin', $this->input() )
		);

		self::assertSame( 'unlinked', $failing_result->status );
		self::assertTrue( $failing_fixture->plugins->unlinked );
	}

	/**
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	private function input( array $overrides = array() ): array {
		return array_merge(
			array(
				'file'                     => 'example/example.php',
				'expected_source_revision' => '7',
				'expected_adoption_token'  => 'gh:R_example:11111111-1111-4111-8111-111111111111',
				'confirm_package_removal'  => '1',
			),
			$overrides
		);
	}

	/**
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	private function theme_input( array $overrides = array() ): array {
		return array_merge(
			array(
				'stylesheet'               => 'example',
				'expected_source_revision' => '7',
				'expected_adoption_token'  => 'gh:R_example:11111111-1111-4111-8111-111111111111',
				'confirm_package_removal'  => '1',
			),
			$overrides
		);
	}

	private function attempts( ?\RAN\Tests\Deployment\AttemptRepositoryDatabase $database = null ): \RAN\Deployment\DeploymentAttemptRepository {
		return new \RAN\Deployment\DeploymentAttemptRepository( $database ?? new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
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
		$connection                              = new \RAN\Tests\Activity\InMemoryActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$activity                                = new \RAN\Activity\ActivityStore( $connection );
		/** @var list<array<string, mixed>> $heard */
		$heard = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$heard ): void {
			$heard[] = $record;
		};
		$directory = sys_get_temp_dir() . '/ran-removal-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$fixture = $this->fixture();
			$lock    = new RemovalUpdaterLock();
			$service = new PackageRemovalService( $fixture->plugins, $fixture->themes, $fixture->gateway, $this->attempts(), $lock, activity: $activity );
			$input   = $this->input();
			if ( 'stale' === $scenario ) {
				$input['expected_source_revision'] = '999';
			} elseif ( 'deactivation_failed' === $scenario ) {
				$fixture->gateway->plugin_active             = true;
				$fixture->gateway->deactivation_stays_active = true;
			} elseif ( 'files_still_present' === $scenario ) {
				$fixture->gateway->physical_presence = static fn (): bool => true;
				$fixture->gateway->plugin_delete     = static fn (): bool => true;
			} elseif ( 'deletion_failed' === $scenario ) {
				$fixture->gateway->physical_presence = static fn (): bool => true;
				$fixture->gateway->plugin_delete     = static fn (): bool => false;
			} elseif ( 'operation_lock_failed' === $scenario ) {
				$fixture->gateway->physical_presence = static fn (): bool => false;
				$fixture->gateway->plugin_delete     = static fn (): bool => true;
				$lock->releasable                    = false;
			} else {
				$fixture->gateway->physical_presence = static fn (): bool => false;
				$fixture->gateway->plugin_delete     = static fn (): bool => true;
			}

			$action = 'unlink' === $mode ? 'unlink-plugin' : 'unlink-delete-plugin';
			$service->execute( PackageOperation::from_input( $action, $input ) );

			self::assertCount( 1, $connection->rows );
			$expected_operation = 'unlink' === $mode ? 'package.unlink' : 'package.delete';
			self::assertSame( $expected_operation, $connection->rows[0]['operation'] );
			self::assertSame( $expected_status ?? 'incomplete', $connection->rows[0]['status'] );
			self::assertSame( $expected_code, null === $expected_status ? $connection->rows[0]['stage'] : $connection->rows[0]['reason'] );
			self::assertCount( 1, $heard );
			self::assertSame( array( $expected_operation, $expected_status ?? 'needs_attention', $expected_code ), array( $heard[0]['operation'] ?? null, $heard[0]['status'] ?? null, $heard[0]['reason'] ?? null ) );

			$lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertNotEmpty( $lines );
			$last = end( $lines );
			self::assertIsString( $last );
			self::assertStringContainsString( '"package_slug":"example"', $last );
			self::assertStringContainsString( '"provider":"gh"', $last );
			self::assertStringContainsString( '"operation":"' . ( 'unlink' === $mode ? 'package_unlink' : 'package_delete' ) . '"', $last );

			if ( 'unlink' === $mode ) {
				$recovery_fixture = $this->fixture();
				$recovery_service = new PackageRemovalService( $recovery_fixture->plugins, $recovery_fixture->themes, $recovery_fixture->gateway, $this->attempts(), new RemovalUpdaterLock(), activity: $activity );
				$confirmation     = $recovery_service->recovery_confirmation( 'plugin', 'example/example.php' );
				$recovery_service->recover( 'plugin', 'example/example.php', $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
				self::assertCount( 2, $connection->rows );
				self::assertSame( array( 'package.unlink', 'succeeded', 'package_recovery_unlinked' ), array( $connection->rows[1]['operation'], $connection->rows[1]['status'], $connection->rows[1]['reason'] ) );

				// Thrown ordinary unlink vs failed recovery emit distinct closed Activity reasons.
				$failing_fixture                          = $this->fixture();
				$failing_fixture->plugins->unlink_failure = true;
				$failing_service                          = new PackageRemovalService( $failing_fixture->plugins, $failing_fixture->themes, $failing_fixture->gateway, $this->attempts(), new RemovalUpdaterLock(), activity: $activity );
				try {
					$failing_service->execute( PackageOperation::from_input( 'unlink-plugin', $this->input() ) );
					self::fail( 'Expected unlink failure.' );
				} catch ( \RuntimeException ) {
					self::assertSame( array( 'failed', 'package_unlink_failed' ), array( $connection->rows[2]['status'], $connection->rows[2]['reason'] ) );
				}
				try {
					$failing_service->recover( 'plugin', 'example/example.php', $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
					self::fail( 'Expected recovery failure.' );
				} catch ( \RuntimeException ) {
					self::assertSame( array( 'failed', 'package_recovery_failed' ), array( $connection->rows[3]['status'], $connection->rows[3]['reason'] ) );
				}

				// Recovery lock acquisition failure and observation cleanup failure log package_slug, operation, and provider.
				$busy_lock            = new RemovalUpdaterLock();
				$busy_lock->available = false;
				$busy_service         = new PackageRemovalService( $recovery_fixture->plugins, $recovery_fixture->themes, $recovery_fixture->gateway, $this->attempts(), $busy_lock, activity: $activity );
				try {
					$busy_service->recover( 'plugin', 'example/example.php', $confirmation['adoption_token'], $confirmation['digest'], $confirmation['installed_digest'] );
					self::fail( 'Expected recovery lock failure.' );
				} catch ( \RuntimeException ) {
					$all_lines = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
					self::assertStringContainsString( '"step":"package_recovery_lock_acquire"', $all_lines );
					self::assertStringContainsString( '"operation":"package_recovery"', $all_lines );
					self::assertStringContainsString( '"package_slug":"example"', $all_lines );
					self::assertStringContainsString( '"provider":"gh"', $all_lines );
				}
				$cleanup_fixture                         = $this->fixture();
				$cleanup_fixture->gateway->cleanup_fails = true;
				$cleanup_service                         = new PackageRemovalService( $cleanup_fixture->plugins, $cleanup_fixture->themes, $cleanup_fixture->gateway, $this->attempts(), new RemovalUpdaterLock(), activity: $activity );
				$cleanup_confirmation                    = $cleanup_service->recovery_confirmation( 'plugin', 'example/example.php' );
				$cleanup_service->recover( 'plugin', 'example/example.php', $cleanup_confirmation['adoption_token'], $cleanup_confirmation['digest'], $cleanup_confirmation['installed_digest'] );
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
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	private function fixture( string $plugin_file = 'example/example.php', string $theme_stylesheet = 'example' ): RemovalFixture {
		$plugin = RemovalPlugin::make( $plugin_file );
		$theme  = new RemovalTheme( $theme_stylesheet );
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

		return new RemovalFixture(
			$plugin,
			$theme,
			$plugins,
			$themes,
			$gateway,
			new PackageRemovalService( $plugins, $themes, $gateway, $this->attempts(), new RemovalUpdaterLock() )
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final readonly class RemovalFixture {
	public function __construct(
		public RemovalPlugin $plugin,
		public RemovalTheme $theme,
		public RemovalPluginRepository $plugins,
		public RemovalThemeRepository $themes,
		public RemovalGateway $gateway,
		public PackageRemovalService $service
	) {
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalPlugin extends Plugin {
	public static function make( string $identifier ): self {
		return self::from_wp_array(
			$identifier,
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
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalTheme extends Theme {
	public function __construct( string $stylesheet = '' ) {
		$this->stylesheet = $stylesheet;
		$this->name       = 'Example';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalPluginRepository extends PluginRepository {
	public bool $hydrate_fails        = false;
	public string $record_digest      = 'record';
	public ?string $replacement_token = null;
	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	public function recovery_record( string $identifier ): array {
		return array(
			'id'             => '1',
			'package'        => $identifier,
			'type'           => 1,
			'adoption_token' => (string) $this->package->get_adoption_token(),
			'source'         => $this->package->get_source()->value,
			'digest'         => $this->record_digest,
		);
	}
	public function recover_unlink( string $identifier, string $expected_token, string $expected_record_digest, callable $guard ): PackageMutationResult {
		$stored_token = $this->replacement_token ?? $this->package->get_adoption_token();
		if ( $expected_token !== $stored_token || $expected_record_digest !== $this->record_digest ) {
			throw new \RuntimeException( 'The management record changed.' );
		}
		$guard();
		return $this->record_recovery_unlink( $identifier );
	}

	public bool $installed      = true;
	public bool $unlinked       = false;
	public bool $unlink_failure = false;

	public function __construct( private readonly RemovalPlugin $package ) {
	}

	public function booster_plugin_from_file( mixed $file ): Plugin {
		unset( $file );
		if ( $this->hydrate_fails ) {
			throw new \RuntimeException( 'Corrupt package hydration.' );
		}
		return $this->package;
	}

	public function disable_plugin_for_removal( Plugin $plugin ): PackageMutationResult {
		$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		$plugin->set_source( $plugin->get_source(), $plugin->get_source_revision() + 1 );

		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	public function is_installed( string $identifier ): bool {
		unset( $identifier );
		return $this->installed;
	}

	/** @param string $file */
	public function record_recovery_unlink( $file ): PackageMutationResult {
		unset( $file );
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
final class RemovalThemeRepository extends ThemeRepository {
	public bool $hydrate_fails        = false;
	public string $record_digest      = 'record';
	public ?string $replacement_token = null;
	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	public function recovery_record( string $identifier ): array {
		return array(
			'id'             => '1',
			'package'        => $identifier,
			'type'           => 2,
			'adoption_token' => (string) $this->package->get_adoption_token(),
			'source'         => $this->package->get_source()->value,
			'digest'         => $this->record_digest,
		);
	}
	public function recover_unlink( string $identifier, string $expected_token, string $expected_record_digest, callable $guard ): PackageMutationResult {
		$stored_token = $this->replacement_token ?? $this->package->get_adoption_token();
		if ( $expected_token !== $stored_token || $expected_record_digest !== $this->record_digest ) {
			throw new \RuntimeException( 'The management record changed.' );
		}
		$guard();
		return $this->record_recovery_unlink( $identifier );
	}

	public bool $installed = true;
	public bool $unlinked  = false;

	public function __construct( private readonly RemovalTheme $package ) {
	}

	public function booster_theme_from_stylesheet( mixed $stylesheet ): Theme {
		unset( $stylesheet );
		if ( $this->hydrate_fails ) {
			throw new \RuntimeException( 'Corrupt package hydration.' );
		}
		return $this->package;
	}

	public function disable_theme_for_removal( Theme $theme ): PackageMutationResult {
		$theme->set_deployment_policy( DeploymentPolicy::DISABLED );
		$theme->set_source( $theme->get_source(), $theme->get_source_revision() + 1 );

		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	public function is_installed( string $identifier ): bool {
		unset( $identifier );
		return $this->installed;
	}

	/** @param string $stylesheet */
	public function record_recovery_unlink( $stylesheet ): PackageMutationResult {
		unset( $stylesheet );
		$this->unlinked = true;

		return PackageMutationResult::changed( PackageStorageOperation::DELETE );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class RemovalBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {
	public function __construct() {
		require_once __DIR__ . '/Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		parent::__construct( new \RAN\Activity\ActivityStore( new \RAN\Tests\Support\BranchActivityConnection(), 'test_activity' ) );
	}


	/** @var array<string, mixed> */
	private array $records   = array();
	public bool $clear_fails = false;

	public function clear_identity( string $type, string $identifier, string $token ): void {
		if ( $this->clear_fails ) {
			throw new \RuntimeException( 'Fixture evidence clear failed.' );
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
			throw new \RuntimeException( 'Fixture switch-to-releases check clear failed.' );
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
	public function __construct(
		private readonly string $plugin_identifier = 'example/example.php',
		private readonly string $theme_identifier = 'example'
	) {
	}

	public string $fingerprint                  = 'installed';
	public bool $cleanup_fails                  = false;
	public ?\Closure $on_installed_fingerprint  = null;
	public ?\Closure $on_deletion_postcondition = null;
	/** @var list<string> */
	public array $invalidated = array();
	public function installed_targets( string $type ): array {
		return array( 'plugin' === $type ? $this->plugin_identifier : $this->theme_identifier => 'Example' );
	}
	public function installed_fingerprint( string $type, string $identifier ): string {
		unset( $type, $identifier );
		$this->on_installed_fingerprint?->__invoke();
		return $this->fingerprint;
	}
	/** @var \Closure(string): bool|null */
	public ?\Closure $physical_presence = null;
	public bool $capture_fails          = false;
	/** @return \Closure(): bool */
	public function deletion_postcondition( string $type, string $identifier, bool $allow_absent = false ): \Closure {
		unset( $allow_absent );
		unset( $identifier );
		$this->on_deletion_postcondition?->__invoke();
		if ( $this->capture_fails ) {
			throw new \RuntimeException( 'Physical capture unavailable.' );
		}
		return fn (): bool => null !== $this->physical_presence && ! ( $this->physical_presence )( $type );
	}
	public function invalidate_native_target( string $type, string $identifier ): void {
		$this->invalidated[] = $type . ':' . $identifier;
		if ( $this->cleanup_fails ) {
			throw new \RuntimeException( 'Fixture native cleanup failure.' );
		}
	}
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
	public array $events = array();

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
			throw new \RuntimeException( 'Fixture lock unavailable.' );
		}

		return 'fixture-lock';
	}

	public function try_acquire_without_reclaim( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): ?string {
		unset( $owner_operation );
		$this->events[] = 'acquire';
		return $this->available ? 'fixture-lock' : null;
	}

	public function current_token(): ?string {
		return $this->current ?? ( $this->available ? 'fixture-lock' : null );
	}

	public function release( string $token ): bool {
		$this->events[] = 'release:' . $token;
		return $this->releasable;
	}
}
