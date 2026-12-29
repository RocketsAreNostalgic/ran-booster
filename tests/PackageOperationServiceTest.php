<?php
/**
 * Unit tests for package operation command parsing, locking, edits, and removal/readopt flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\{Booster, Dashboard, ManagedRepository, PackageOperation, PackageOperationService, PackageRepositoryChangeRejected, PackageSource};
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\{CredentialUsageReader, Database, PackageMutationResult, PackageStorageFailure, PackageStorageOperation};
use RAN\Tests\PackageOperation\{OperationCoordinator, OperationPluginRepository, OperationTheme, OperationThemeRepository, OperationUpdaterLock, PackageOperationServiceTestCase};
use RAN\Tests\Support\{AssertsExceptions, AssertsNoPhpWarnings, CapturesBoosterLog, RepositorySourceGuardDatabase};
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RAN\WordPress\ManagedReleaseConfiguration;
use RuntimeException;

final class PackageOperationServiceTest extends PackageOperationServiceTestCase {
	use AssertsExceptions;
	use AssertsNoPhpWarnings;
	use CapturesBoosterLog;

	public function test_initial_target_identity_is_exact_and_only_allowed_for_real_installs(): void {
		$command = $this->operation( 'install-plugin', array( 'expected_identifier' => 'example/Main.php' ) );
		self::assertSame( 'example/Main.php', $command->expected_identifier );
		self::assertNull( $command->identifier );
		self::assertSame( 'example', $this->operation( 'install-theme', array( 'expected_identifier' => 'example' ) )->expected_identifier );

		foreach ( array(
			array( 'install-plugin', 'other/main.php', false ),
			array( 'install-plugin', 'example', false ),
			array( 'install-theme', 'example/main.php', false ),
			array( 'install-plugin', 'example/main.php', true ),
			array( 'edit-plugin', 'example/main.php', false ),
			array( 'update-plugin', 'example/main.php', false ),
			array( 'install-plugin', array( 'example/main.php' ), false ),
		) as [$action, $expected_identifier, $connect_existing] ) {
			$failure = self::assert_throws( InvalidArgumentException::class, fn (): PackageOperation => $this->operation( $action, array( 'expected_identifier' => $expected_identifier ), $connect_existing ), 'An invalid initial identity must refuse.' );
			self::assertNotSame( '', $failure->getMessage() );
		}
	}

	#[TestWith( array( 'install-plugin', true ) )]
	#[TestWith( array( 'install-theme', true ) )]
	#[TestWith( array( 'edit-plugin', false ) )]
	#[TestWith( array( 'edit-theme', false ) )]
	#[TestWith( array( 'update-plugin', true ) )]
	#[TestWith( array( 'update-theme', true ) )]
	#[TestWith( array( 'unlink-plugin', false ) )]
	#[TestWith( array( 'unlink-theme', false ) )]
	#[TestWith( array( 'unlink-delete-plugin', false ) )]
	#[TestWith( array( 'unlink-delete-theme', false ) )]
	public function test_the_explicit_operation_matrix_classifies_deployments( string $action, bool $deployment ): void {
		$operation = $this->operation( $action );

		self::assertSame( $deployment, $operation->is_deployment() );
		self::assertSame( str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme', $operation->package_type );
	}

	/** @param array<string, mixed> $overrides */
	#[TestWith( array( 'remove-plugin', array() ) )]
	#[TestWith( array( 'install-plugin', array( 'repository' => array() ) ) )]
	#[TestWith( array( 'update-theme', array( 'stylesheet' => array() ) ) )]
	#[TestWith( array( 'unlink-plugin', array() ) )]
	public function test_malformed_operations_are_rejected( string $action, array $overrides ): void {
		$input = array_merge( $this->input( $action ), $overrides );
		if ( 'unlink-plugin' === $action ) {
			unset( $input['file'] );
		}

		$this->expectException( InvalidArgumentException::class );
		PackageOperation::from_input( $action, $input );
	}

	#[TestWith( array( 'install-plugin' ) )]
	#[TestWith( array( 'install-theme' ) )]
	#[TestWith( array( 'edit-plugin' ) )]
	#[TestWith( array( 'edit-theme' ) )]
	public function test_branch_admission_refuses_another_release_owner_before_writing( string $action ): void {
		$plugins          = new OperationPluginRepository( $this->plugin() );
		$themes           = new OperationThemeRepository( $this->managed_theme() );
		$database         = new RepositorySourceGuardDatabase();
		$database->rows[] = (object) array(
			'type'                   => 2,
			'package'                => 'release-owner',
			'source'                 => 'release_asset',
			'provider'               => 'gh',
			'provider_repository_id' => 'R_example',
		);
		$lock             = new OperationUpdaterLock();
		$service          = $this->operation_service( $plugins, $themes, lock: $lock, database: $database );

		$failure = self::assert_throws( RuntimeException::class, fn (): array => $service->execute( $this->operation( $action, connect_existing: str_starts_with( $action, 'install-' ) ) ), 'The destination Release owner must prevent adoption or reassignment.' );
		self::assertStringContainsString( 'release-owner', $failure->getMessage() );
		self::assertNull( $plugins->stored );
		self::assertNull( $themes->stored );
		self::assertSame( array(), $plugins->edited );
		self::assertSame( array(), $themes->edited );
		self::assertSame( array( 'acquire', 'release:fixture-lock' ), $lock->events );
	}

	#[TestWith( array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, DeploymentPolicy::MANUAL, true ), 'release disabled to manual' )]
	#[TestWith( array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, DeploymentPolicy::DISABLED, true ), 'release manual to disabled' )]
	#[TestWith( array( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, DeploymentPolicy::DISABLED, true ), 'release automatic to disabled' )]
	#[TestWith( array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC, false ), 'release manual to automatic' )]
	#[TestWith( array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, DeploymentPolicy::DISABLED, false ), 'release disabled to disabled' )]
	#[TestWith( array( PackageSource::BRANCH, DeploymentPolicy::MANUAL, DeploymentPolicy::DISABLED, false ), 'branch manual to disabled' )]
	#[TestWith( array( PackageSource::BRANCH, DeploymentPolicy::DISABLED, DeploymentPolicy::MANUAL, false ), 'branch disabled to manual' )]
	public function test_edit_clears_the_update_cache_only_when_updates_are_turned_on_or_off_for_a_release_package( PackageSource $source, DeploymentPolicy $before, DeploymentPolicy $after, bool $expected ): void {
		$GLOBALS['ran_booster_recheck_deleted']                      = array();
		$GLOBALS['ran_booster_recheck_set']                          = array();
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
			'checked'  => array(
				'example/example.php'     => '1.0.0',
				'unrelated/unrelated.php' => '2.0.0',
			),
			'response' => array(
				'example/example.php'     => (object) array( 'new_version' => '1.1.0' ),
				'unrelated/unrelated.php' => (object) array( 'new_version' => '2.1.0' ),
			),
		);
		unset( $GLOBALS['ran_booster_recheck_failure'], $GLOBALS['ran_booster_recheck_write_failure'], $GLOBALS['ran_booster_recheck_write_result'] );

		$plugin = $this->plugin();
		$plugin->set_source( $source, 1 );
		$plugin->set_deployment_policy( $before );
		$edit = $this->operation(
			'edit-plugin',
			array(
				'deployment_policy'          => $after->value,
				'expected_deployment_policy' => $before->value,
				'expected_source'            => $source->value,
			)
		);

		self::assertSame( 'edited', $this->operation_service( new OperationPluginRepository( $plugin ) )->execute( $edit )['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		$stored = $GLOBALS['ran_booster_recheck_transients']['update_plugins'];
		self::assertSame( $expected ? 1 : 0, count( $GLOBALS['ran_booster_recheck_set'] ) );
		self::assertSame( ! $expected, array_key_exists( 'example/example.php', $stored->response ) );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $stored->response );
		self::assertSame( '1.0.0', $stored->checked['example/example.php'] );
	}

	#[TestWith( array( 'plugin', 'example/example.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example' ), 'theme' )]
	public function test_link_edit_and_unlink_use_the_explicit_repositories( string $type, string $identifier ): void {
		$plugins     = new OperationPluginRepository( $this->plugin() );
		$themes      = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$coordinator = new OperationCoordinator();
		$service     = $this->service( $plugins, $themes, $coordinator );
		$repository  = 'plugin' === $type ? $plugins : $themes;

		self::assertSame( 'linked', $service->execute( $this->operation( 'install-' . $type, connect_existing: true ) )['status'] );
		self::assertSame( 'owner/example', (string) $repository->stored?->get_repository() );

		self::assertSame( 'edited', $service->execute( $this->operation( 'edit-' . $type ) )['status'] );
		self::assertSame( 'R_example', $repository->edited['provider_repository_id'] );
		self::assertSame( PackageSource::BRANCH->value, $repository->edited['expected_source'] );
		self::assertSame( 1, $repository->edited['expected_source_revision'] );

		self::assertSame( 'unlinked', $service->execute( $this->operation( 'unlink-' . $type ) )['status'] );
		self::assertSame( $identifier, $repository->unlinked );
		self::assertSame( 0, $coordinator->calls );
	}

	public function test_link_treats_the_same_release_managed_target_as_already_managed(): void {
		$plugins                    = new OperationPluginRepository( $this->plugin() );
		$plugins->management_record = true;
		$plugins->package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'release', true, 'existing-access' ) );
		$plugins->package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$plugins->package->set_source( PackageSource::RELEASE_ASSET, 7 );
		$plugins->fresh_after_mutation = $plugins->package;
		$plugins->adoption_result      = self::adoption_conflict();
		$service                       = $this->operation_service( $plugins );
		$dashboard                     = $this->dashboard_for( $plugins, service: $service );

		self::assertSame( 'already-managed', $service->execute( $this->operation( 'install-plugin', connect_existing: true ) )['status'] );

		$query = $this->post_redirect_query(
			$dashboard,
			'install-plugin',
			array(
				'connect_verified'  => 'example/example.php',
				'connect_existing'  => true,
				'deployment_policy' => DeploymentPolicy::DISABLED->value,
			)
		);
		self::assert_package_redirect( $query, 'ran-booster-plugins', 'already-managed', 'example/example.php' );
		self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_notice_nonce'], 'ran-booster-package-success|plugin|already-managed|example/example.php' ) );
		self::assertSame( 'example/example.php', $query['package'] );

		$previous_get = $_GET;
		$_GET         = $query;
		try {
			$notice = $this->invoke_package_success_notice( $dashboard, 'plugin' );
		} finally {
			$_GET = $previous_get;
		}
		self::assertSame(
			array(
				'operation'  => 'already-managed',
				'identifier' => 'example/example.php',
			),
			$notice
		);
		self::assertSame( 'warning', $dashboard->messages[0]['type'] );
		self::assertSame( 'Plugin is already installed and managed by Booster. No package settings were changed.', $dashboard->messages[0]['message'] );
	}

	public function test_link_keeps_mismatched_existing_management_as_storage_failure(): void {
		$plugins                       = new OperationPluginRepository( $this->plugin() );
		$plugins->fresh_after_mutation = $this->plugin();
		$plugins->fresh_after_mutation->set_repository( new ManagedRepository( 'gh', 'owner/other', 'R_other', 'main' ) );
		$plugins->adoption_result = self::adoption_conflict();

		$failure = self::assert_throws( PackageStorageFailure::class, fn (): array => $this->operation_service( $plugins )->execute( $this->operation( 'install-plugin', connect_existing: true ) ), 'A mismatched managed package must not be reported as linked.' );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $failure->get_diagnostic_id() );
	}

	public function test_link_and_edit_use_the_shared_updater_lock(): void {
		$lock    = new OperationUpdaterLock();
		$service = $this->operation_service( lock: $lock );

		$service->execute( $this->operation( 'install-plugin', connect_existing: true ) );
		$service->execute( $this->operation( 'edit-plugin' ) );

		self::assertSame( array( 'acquire', 'release:fixture-lock', 'acquire', 'release:fixture-lock' ), $lock->events );
	}

	#[TestWith( array( 'install-plugin' ) )]
	#[TestWith( array( 'edit-plugin' ) )]
	public function test_updater_lock_contention_prevents_link_and_edit( string $action ): void {
		$plugins         = new OperationPluginRepository( $this->plugin() );
		$lock            = new OperationUpdaterLock();
		$lock->available = false;

		$failure = self::assert_throws( RuntimeException::class, fn (): array => $this->operation_service( $plugins, lock: $lock )->execute( $this->operation( $action, connect_existing: str_starts_with( $action, 'install-' ) ) ), 'Lock contention must reject the package mutation.' );
		self::assertSame( 'Another package operation is in progress.', $failure->getMessage() );
		self::assertNull( $plugins->stored );
		self::assertSame( array(), $plugins->edited );
	}

	public function test_repository_replacement_requires_a_new_adoption_before_any_write(): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$service = $this->operation_service( $plugins );
		foreach ( array(
			'different repository id' => array( 'gh', 'R_other' ),
			'different provider'      => array( 'bb', 'R_example' ),
		) as $case => [$provider, $repository_id] ) {
			$operation = $this->operation(
				'edit-plugin',
				array(
					'provider'               => $provider,
					'provider_repository_id' => $repository_id,
				)
			);
			$failure   = self::assert_throws( PackageRepositoryChangeRejected::class, static fn (): array => $service->execute( $operation ), 'A repository replacement must not edit the current adoption: ' . $case );
			self::assertStringContainsString( 'Stop managing', $failure->getMessage(), $case );
			self::assertSame( array(), $plugins->edited, $case );
		}
	}

	#[TestWith( array( 'edit-plugin' ) )]
	#[TestWith( array( 'edit-theme' ) )]
	public function test_edit_rejects_missing_malformed_and_stale_expected_snapshots_before_writing( string $action ): void {
		foreach ( array(
			'missing'            => array( 'expected_repository', null ),
			'malformed'          => array( 'expected_source_revision', '01' ),
			'missing_lifetime'   => array( 'expected_adoption_token', null ),
			'malformed_lifetime' => array( 'expected_adoption_token', 'gh:R_example:broken' ),
			'departed_lifetime'  => array( 'expected_adoption_token', 'gh:R_example:22222222-2222-4222-8222-222222222222' ),
			'stale'              => array( 'expected_branch', 'older-branch' ),
		) as $case => [$field, $value] ) {
			$input = $this->input( $action );
			if ( null === $value ) {
				unset( $input[ $field ] );
			} else {
				$input[ $field ] = $value;
			}
			$plugins    = new OperationPluginRepository( $this->plugin() );
			$themes     = new OperationThemeRepository( $this->managed_theme() );
			$result     = $this->operation_service( $plugins, $themes )->execute( PackageOperation::from_input( $action, $input ) );
			$repository = 'edit-plugin' === $action ? $plugins : $themes;

			self::assertSame( 'conflict', $result['status'], $case );
			self::assertTrue( array_key_exists( 'package', $result ) );
			self::assertSame( $repository->package, $result['package'], $case );
			self::assertSame( array(), $repository->edited, $case );
		}
	}

	public function test_expected_source_revision_rejects_overflow_and_non_canonical_values_without_php_warnings(): void {
		self::assert_no_php_warnings(
			function (): void {
				foreach ( array( array( '0', 0 ), array( 0, 0 ), array( '1', 1 ), array( 1, 1 ), array( (string) PHP_INT_MAX, PHP_INT_MAX ), array( PHP_INT_MAX, PHP_INT_MAX ) ) as $index => [$raw, $expected] ) {
					$operation = $this->operation( 'edit-plugin', array( 'expected_source_revision' => $raw ) );
					self::assertSame( $expected, $operation->get_expected_source_revision(), "valid #{$index}" );
					self::assertTrue( $operation->has_expected_package(), "valid #{$index}" );

					if ( $expected >= 1 ) {
						self::assertSame( $expected, $this->operation( 'unlink-plugin', array( 'expected_source_revision' => $raw ) )->get_expected_source_revision(), "valid #{$index}" );
					} else {
						self::assert_throws_exact( InvalidArgumentException::class, fn (): PackageOperation => $this->operation( 'unlink-plugin', array( 'expected_source_revision' => $raw ) ), "Zero revision must be rejected for unlink: #{$index}", 'Refresh the package settings before continuing.' );
					}
				}

				$invalid_groups = array(
					array( '9223372036854775808', '9999999999999999999', '00', '01', '007', ' 5 ', ' 1', '1 ', "1\n", '', '   ', '+5', '-0', '-1' ),
					array( -1, true, false, 1.0, 1.5, 0.0, '1e5', '1.0', sprintf( '0x%x', 16 ), null, array( '1' ) ),
				);
				foreach ( array_merge( ...$invalid_groups ) as $index => $raw ) {
					$operation = $this->operation( 'edit-plugin', array( 'expected_source_revision' => $raw ) );
					self::assertNull( $operation->get_expected_source_revision(), "invalid #{$index}" );
					self::assertFalse( $operation->has_expected_package(), "invalid #{$index}" );
					self::assert_throws_exact( InvalidArgumentException::class, fn (): PackageOperation => $this->operation( 'unlink-plugin', array( 'expected_source_revision' => $raw ) ), "Invalid revision must be rejected for unlink: #{$index}", 'Refresh the package settings before continuing.' );
				}
			}
		);
	}

	#[TestWith( array( 'edit-plugin' ) )]
	#[TestWith( array( 'edit-theme' ) )]
	public function test_edit_returns_adistinct_authoritative_repository_reread( string $action ): void {
		$plugins                       = new OperationPluginRepository( $this->plugin() );
		$themes                        = new OperationThemeRepository( $this->managed_theme() );
		$plugins->fresh_after_mutation = $this->plugin();
		$themes->fresh_after_mutation  = $this->managed_theme();

		$result     = $this->operation_service( $plugins, $themes )->execute( $this->operation( $action ) );
		$repository = 'edit-plugin' === $action ? $plugins : $themes;

		self::assertSame( 'edited', $result['status'] );
		self::assertTrue( array_key_exists( 'package', $result ) );
		self::assertSame( $repository->fresh_after_mutation, $result['package'] );
		self::assertNotSame( $repository->package, $result['package'] );
	}

	public function test_updater_lock_release_failure_does_not_report_link_success(): void {
		$lock             = new OperationUpdaterLock();
		$lock->releasable = false;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The package operation lock could not be released.' );
		$this->operation_service( lock: $lock )->execute( $this->operation( 'install-plugin', connect_existing: true ) );
	}

	public function test_release_managed_package_retains_its_repository_identity_while_updating_access_and_policy(): void {
		$plugin = $this->plugin( 'example/example.php', 'R_release' );
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/release', 'R_release', 'stable', true, 'old-access' ) );
		$plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugins = new OperationPluginRepository( $plugin );
		$service = $this->operation_service( $plugins );
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
			'last_checked'                       => 1700000000,
			'response'                           => array( 'example/example.php' => (object) array( 'new_version' => '2.0.0' ) ),
			'ran_wp_release_updater_conditional' => array(
				'example/example.php' => array( 'etag' => '"old-etag"' ),
				'other/other.php'     => array( 'etag' => '"other-etag"' ),
			),
		);

		$edit = $this->operation(
			'edit-plugin',
			array(
				'provider'                        => 'bb',
				'repository'                      => 'forged/repository',
				'provider_repository_id'          => 'forged-id',
				'branch'                          => 'forged-branch',
				'subdirectory'                    => 'forged/subdirectory',
				'credential_id'                   => 'new-access',
				'deployment_policy'               => DeploymentPolicy::AUTOMATIC->value,
				'expected_provider_repository_id' => 'R_release',
				'expected_adoption_token'         => 'gh:R_release:11111111-1111-4111-8111-111111111111',
				'expected_repository'             => 'owner/release',
				'expected_branch'                 => 'stable',
				'expected_credential_id'          => 'old-access',
				'expected_private'                => '1',
				'expected_source'                 => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision'        => 2,
			)
		);
		self::assertSame( 'edited', $service->execute( $edit )['status'] );

		$stored_transient = $GLOBALS['ran_booster_recheck_transients']['update_plugins'];
		self::assertArrayNotHasKey( 'example/example.php', $stored_transient->ran_wp_release_updater_conditional );
		self::assertArrayHasKey( 'other/other.php', $stored_transient->ran_wp_release_updater_conditional );
		self::assertArrayHasKey( 'example/example.php', $stored_transient->response );
		self::assertSame( 'owner/release', (string) $plugins->edited['repository'] );
		foreach ( array(
			'provider'                 => 'gh',
			'provider_repository_id'   => 'R_release',
			'branch'                   => 'stable',
			'private'                  => true,
			'subdirectory'             => null,
			'credential_id'            => 'new-access',
			'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
			'expected_source'          => PackageSource::RELEASE_ASSET->value,
			'expected_source_revision' => 2,
		) as $key => $expected_value ) {
			self::assertSame( $expected_value, $plugins->edited[ $key ], $key );
		}

		$unlink = $this->operation(
			'unlink-plugin',
			array(
				'expected_source_revision' => '2',
				'expected_adoption_token'  => 'gh:R_release:11111111-1111-4111-8111-111111111111',
			)
		);
		self::assertSame( 'unlinked', $service->execute( $unlink )['status'] );
		self::assertSame( 'example/example.php', $plugins->unlinked );
	}

	public function test_legacy_release_managed_package_with_subdirectory_cannot_be_edited(): void {
		$plugin = $this->plugin();
		$plugin->set_subdirectory( 'packages/example' );
		$plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$edit = $this->operation(
			'edit-plugin',
			array(
				'expected_subdirectory'    => 'packages/example',
				'expected_source'          => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision' => 2,
			)
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'must return to Branch first' );
		$this->operation_service( new OperationPluginRepository( $plugin ) )->execute( $edit );
	}

	#[TestWith( array( 'unlink-plugin', 'ran-booster-plugins', 'unlink', 'example/example.php' ), 'unlink plugin' )]
	#[TestWith( array( 'unlink-delete-plugin', 'ran-booster-plugins', 'unlink-and-delete', 'example/example.php' ), 'delete plugin' )]
	#[TestWith( array( 'unlink-theme', 'ran-booster-themes', 'unlink', 'example' ), 'unlink theme' )]
	#[TestWith( array( 'unlink-delete-theme', 'ran-booster-themes', 'unlink-and-delete', 'example' ), 'delete theme' )]
	public function test_dashboard_returns_each_removal_to_its_ownership_index( string $action, string $page, string $result, string $identifier ): void {
		$plugins    = new OperationPluginRepository( $this->plugin() );
		$themes     = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$type       = str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme';
		$repository = 'plugin' === $type ? $plugins : $themes;
		if ( str_starts_with( $action, 'unlink-delete-' ) ) {
			$repository->installed = false;
		}
		$dashboard = $this->dashboard_for( $plugins, $themes );

		$query = $this->post_redirect_query( $dashboard, $action );
		self::assert_package_redirect( $query, $page, $result, $identifier, $type );
		self::assertArrayNotHasKey( 'package', $query );
		self::assertSame( array(), $dashboard->messages );
	}

	#[TestWith( array( 'unlink-plugin', 'ran-booster-plugins-create', 'example/example.php', 'bb', 'workspace/example-monorepo', 'packages/example' ), 'plugin with subdirectory on non-github provider' )]
	#[TestWith( array( 'unlink-theme', 'ran-booster-themes-create', 'example', 'gh', 'owner/example-theme', null ), 'theme at repository root' )]
	public function test_unlink_with_readopt_captures_verified_stored_record_and_redirects_to_prefilled_install_form( string $action, string $expected_page, string $identifier, string $stored_provider, string $stored_repository, ?string $stored_subdirectory ): void {
		$plugin = $this->plugin();
		if ( 'unlink-plugin' === $action ) {
			$plugin->set_repository( new ManagedRepository( $stored_provider, $stored_repository, 'R_example', 'main' ) );
			$plugin->set_subdirectory( $stored_subdirectory );
		}
		$type       = 'unlink-plugin' === $action ? 'plugin' : 'theme';
		$plugins    = new OperationPluginRepository( $plugin );
		$themes     = new OperationThemeRepository( 'theme' === $type ? $this->managed_theme( $stored_provider, $stored_repository, $stored_subdirectory ) : new OperationTheme( 'example' ) );
		$dashboard  = $this->dashboard_for( $plugins, $themes );
		$repository = 'plugin' === $type ? $plugins : $themes;

		$this->with_capabilities(
			array(
				'manage_options'         => true,
				'update_' . $type . 's'  => true,
				'install_' . $type . 's' => true,
			),
			function () use ( $dashboard, $action, $expected_page, $identifier, $stored_provider, $stored_repository, $stored_subdirectory, $type, $repository ): void {
				// Tampered POST values for provider/repository/subdirectory must be ignored in favour of stored DB record.
				$query = $this->post_redirect_query(
					$dashboard,
					$action,
					array(
						'readopt'      => '1',
						'provider'     => 'evil-provider',
						'repository'   => 'evil/tampered',
						'subdirectory' => 'evil/sub',
					)
				);
				self::assert_package_redirect( $query, $expected_page, 'unlink', $identifier, $type );
				self::assertSame( $identifier, $query['connect'] );
				self::assertSame( $stored_provider, $query['provider'] );
				self::assertSame( $stored_repository, $query['repository'] );
				if ( null !== $stored_subdirectory ) {
					self::assertSame( $stored_subdirectory, $query['subdirectory'] );
				} else {
					self::assertArrayNotHasKey( 'subdirectory', $query );
				}
				self::assertTrue( $repository->installed );
			}
		);
	}

	#[TestWith( array( 'unlink-plugin', true, false ), 'missing install capability falls back to index' )]
	#[TestWith( array( 'unlink-delete-plugin', false, true ), 'delete ignores readopt even with install capability' )]
	public function test_unlink_with_readopt_falls_back_to_index_without_install_capability_or_on_delete( string $action, bool $installed, bool $can_install ): void {
		$plugins            = new OperationPluginRepository( $this->plugin() );
		$plugins->installed = $installed;
		$dashboard          = $this->dashboard_for( $plugins );

		$this->with_capabilities(
			array(
				'manage_options'  => true,
				'update_plugins'  => true,
				'install_plugins' => $can_install,
			),
			function () use ( $dashboard, $action ): void {
				$query = $this->post_redirect_query( $dashboard, $action, array( 'readopt' => '1' ) );
				self::assertSame( 'ran-booster-plugins', $query['page'] );
				self::assertArrayNotHasKey( 'connect', $query );
				self::assertArrayNotHasKey( 'repository', $query );
			}
		);
	}

	public function test_a_saved_package_that_cannot_be_reinstalled_is_an_update_failure(): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		// The saved package reads back under another adoption, so Save and reinstall cannot reinstall it.
		$plugins->fresh_after_mutation = $this->plugin( 'example/example.php', 'R_other' );
		$dashboard                     = $this->dashboard_for( $plugins );

		try {
			self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $this->input( 'edit-plugin', array( 'reinstall_after_save' => '1' ) ) ) );
			self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[1]['code'] );
			self::assertSame( 'package_update_failed', $dashboard->messages[1]['feedback'] );
		} finally {
			unset( $GLOBALS['ran_booster_test_status_header'] );
		}
	}

	public function test_dashboard_redacts_unexpected_operation_failures(): void {
		$plugins                 = new OperationPluginRepository( $this->plugin() );
		$plugins->unlink_failure = new RuntimeException( 'secret-canary-token' );
		$dashboard               = $this->dashboard_for( $plugins );

		self::assertFalse( $dashboard->post_package_operation( 'unlink-plugin', $this->input( 'unlink-plugin' ) ) );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[0]['code'] );
		self::assertStringNotContainsString( 'secret-canary-token', $dashboard->messages[0]['message'] );
	}

	public function test_connect_and_adopt_release_emit_secret_free_boundary_logs_on_refusal_and_failure(): void {
		$this->start_log_capture();
		try {
			$plugins                    = new OperationPluginRepository( $this->plugin() );
			$plugins->management_record = true;
			$lock                       = new OperationUpdaterLock();
			$lock->available            = false;
			$service                    = $this->operation_service( $plugins, lock: $lock );
			$operation                  = PackageOperation::for_package_install( 'plugin', 'gh', 'owner/example', 'main', 'R_example', 'provider_lookup', null, false, DeploymentPolicy::DISABLED, 'example', null, adopt: true, identifier: 'example/example.php' );

			self::assertSame( 'already-managed', $service->connect( $operation, 'example/example.php', static fn (): bool => true )['status'] );
			self::assert_throws( RuntimeException::class, static fn (): array => $service->adopt_release( $operation, new ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true ), 'Lock contention must refuse release adoption.' );

			$lines = implode( "\n", $this->captured_log_lines() );
			foreach ( array( '"operation":"package_connect"', '"outcome_code":"package_already_managed"', '"operation":"release_adoption"', '"outcome_code":"lock_unavailable"' ) as $fragment ) {
				self::assertStringContainsString( $fragment, $lines );
			}
			self::assertStringNotContainsString( 'Fixture lock unavailable', $lines );
		} finally {
			$this->stop_log_capture();
		}
	}

	/** @param array<string, mixed> $overrides */
	private function operation( string $action, array $overrides = array(), bool $connect_existing = false ): PackageOperation {
		return PackageOperation::from_input( $action, $this->input( $action, $overrides ), $connect_existing );
	}

	private static function adoption_conflict(): PackageMutationResult {
		return PackageMutationResult::conflict( PackageStorageOperation::INSERT, 'ran_booster_storage_adoption_conflict', 'Booster found existing package management data. No package changes were made.' );
	}

	/** @param array<string, string> $query */
	private static function assert_package_redirect( array $query, string $page, string $result, string $identifier, ?string $verify_type = null ): void {
		self::assertSame( $page, $query['page'] );
		self::assertSame( $result, $query['ran_booster_result'] );
		self::assertSame( $identifier, $query['ran_booster_package'] );
		if ( null !== $verify_type ) {
			self::assertSame( 1, \wp_verify_nonce( $query['_ran_booster_notice_nonce'], "ran-booster-package-success|{$verify_type}|{$result}|{$identifier}" ) );
		}
	}

	private function operation_service( ?OperationPluginRepository $plugins = null, ?OperationThemeRepository $themes = null, ?OperationUpdaterLock $lock = null, ?RepositorySourceGuardDatabase $database = null ): PackageOperationService {
		return $this->service( $plugins ?? new OperationPluginRepository( $this->plugin() ), $themes ?? new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator(), $lock, $database );
	}

	private function dashboard_for( OperationPluginRepository $plugins, ?OperationThemeRepository $themes = null, ?PackageOperationService $service = null ): Dashboard {
		$themes  ??= new OperationThemeRepository( new OperationTheme( 'example' ) );
		$service ??= $this->service( $plugins, $themes, new OperationCoordinator() );
		$secrets   = new SecretsFile( null, array() );
		$providers = new ProviderRegistry( array() );

		return new Dashboard( new Database(), $plugins, new Booster(), $themes, new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader() ), new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ), null, null, $service );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, string>
	 */
	private function post_redirect_query( Dashboard $dashboard, string $action, array $overrides = array() ): array {
		$redirect = $dashboard->post_package_operation( $action, $this->input( $action, $overrides ) );
		self::assertIsString( $redirect );

		return $this->redirect_query( $redirect );
	}

	private function managed_theme( string $provider = 'gh', string $repository = 'owner/example', ?string $subdirectory = null ): OperationTheme {
		$theme = new OperationTheme( 'example' );
		$theme->set_repository( new ManagedRepository( $provider, $repository, 'R_example', 'main' ) );
		if ( null !== $subdirectory ) {
			$theme->set_subdirectory( $subdirectory );
		}

		return $theme;
	}

	/** @param array<string, bool> $capabilities */
	private function with_capabilities( array $capabilities, callable $callback ): void {
		$had_previous                             = array_key_exists( 'ran_booster_test_capabilities', $GLOBALS );
		$previous                                 = $had_previous ? $GLOBALS['ran_booster_test_capabilities'] : null;
		$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
		try {
			$callback();
		} finally {
			if ( $had_previous ) {
				$GLOBALS['ran_booster_test_capabilities'] = $previous;
			} else {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			}
		}
	}
}
