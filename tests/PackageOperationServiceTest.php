<?php
/**
 * Unit tests for package operation command parsing, locking, edits, and removal/readopt flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageOperation;
use RAN\PackageRepositoryChangeRejected;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Tests\PackageOperation\OperationCoordinator;
use RAN\Tests\PackageOperation\OperationPluginRepository;
use RAN\Tests\PackageOperation\OperationTheme;
use RAN\Tests\PackageOperation\OperationThemeRepository;
use RAN\Tests\PackageOperation\OperationUpdaterLock;
use RAN\Tests\PackageOperation\PackageOperationServiceTestCase;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Theme;
use RAN\Troubleshooting\TroubleshootingService;

final class PackageOperationServiceTest extends PackageOperationServiceTestCase {
	/** @return list<array{string, bool}> */
	public static function operation_matrix(): array {
		return array(
			array( 'install-plugin', true ),
			array( 'install-theme', true ),
			array( 'edit-plugin', false ),
			array( 'edit-theme', false ),
			array( 'update-plugin', true ),
			array( 'update-theme', true ),
			array( 'unlink-plugin', false ),
			array( 'unlink-theme', false ),
			array( 'unlink-delete-plugin', false ),
			array( 'unlink-delete-theme', false ),
		);
	}

	public function test_initial_target_identity_is_exact_and_only_allowed_for_real_installs(): void {
		$command = PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin', array( 'expected_identifier' => 'example/Main.php' ) ) );
		self::assertSame( 'example/Main.php', $command->expected_identifier );
		self::assertNull( $command->identifier );
		self::assertSame( 'example', PackageOperation::from_input( 'install-theme', $this->input( 'install-theme', array( 'expected_identifier' => 'example' ) ) )->expected_identifier );
		foreach ( array(
			array( 'install-plugin', array( 'expected_identifier' => 'other/main.php' ), false ),
			array( 'install-plugin', array( 'expected_identifier' => 'example' ), false ),
			array( 'install-theme', array( 'expected_identifier' => 'example/main.php' ), false ),
			array( 'install-plugin', array( 'expected_identifier' => 'example/main.php' ), true ),
			array( 'edit-plugin', array( 'expected_identifier' => 'example/main.php' ), false ),
			array( 'update-plugin', array( 'expected_identifier' => 'example/main.php' ), false ),
			array( 'install-plugin', array( 'expected_identifier' => array( 'example/main.php' ) ), false ),
		) as [$action, $input, $connect_existing] ) {
			try {
				PackageOperation::from_input( $action, $this->input( $action, $input ), $connect_existing );
				self::fail( 'An invalid initial identity must refuse.' );
			} catch ( \InvalidArgumentException $failure ) {
				self::assertNotSame( '', $failure->getMessage() );
			}
		}
	}

	#[DataProvider( 'operation_matrix' )]
	public function test_the_explicit_operation_matrix_classifies_deployments( string $action, bool $deployment ): void {
		$operation = PackageOperation::from_input( action: $action, input: $this->input( $action ) );

		self::assertSame( $deployment, $operation->is_deployment() );
		self::assertSame( str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme', $operation->package_type );
	}

	/** @return list<array{string, array<string, mixed>}> */
	public static function malformed_operations(): array {
		return array(
			array( 'remove-plugin', array() ),
			array( 'install-plugin', array( 'repository' => array() ) ),
			array( 'update-theme', array( 'stylesheet' => array() ) ),
			array( 'unlink-plugin', array() ),
		);
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'malformed_operations' )]
	public function test_malformed_operations_are_rejected( string $action, array $overrides ): void {
		$input = array_merge( $this->input( $action ), $overrides );
		if ( 'unlink-plugin' === $action ) {
			unset( $input['file'] );
		}

		$this->expectException( InvalidArgumentException::class );
		PackageOperation::from_input( $action, $input );
	}

	/** @return list<array{string}> */
	public static function conflicting_branch_operations(): array {
		return array( array( 'install-plugin' ), array( 'install-theme' ), array( 'edit-plugin' ), array( 'edit-theme' ) );
	}

	#[DataProvider( 'conflicting_branch_operations' )]
	public function test_branch_admission_refuses_another_release_owner_before_writing( string $action ): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$themes  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$themes->package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$database         = new RepositorySourceGuardDatabase();
		$database->rows[] = (object) array(
			'type'                   => 2,
			'package'                => 'release-owner',
			'source'                 => 'release_asset',
			'provider'               => 'gh',
			'provider_repository_id' => 'R_example',
		);
		$lock             = new OperationUpdaterLock();
		$service          = $this->service( $plugins, $themes, new OperationCoordinator(), $lock, $database );
		try {
			$service->execute( PackageOperation::from_input( $action, $this->input( $action ), str_starts_with( $action, 'install-' ) ) );
			self::fail( 'The destination Release owner must prevent adoption or reassignment.' );
		} catch ( \RuntimeException $failure ) {
			self::assertStringContainsString( 'release-owner', $failure->getMessage() );
			self::assertNull( $plugins->stored );
			self::assertNull( $themes->stored );
			self::assertSame( array(), $plugins->edited );
			self::assertSame( array(), $themes->edited );
			self::assertSame( array( 'acquire', 'release:fixture-lock' ), $lock->events );
		}
	}

	/** @return iterable<string, array{PackageSource, DeploymentPolicy, DeploymentPolicy, bool}> */
	public static function recheck_edit_cases(): iterable {
		yield 'release disabled to manual' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, DeploymentPolicy::MANUAL, true );
		yield 'release manual to disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, DeploymentPolicy::DISABLED, true );
		yield 'release automatic to disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, DeploymentPolicy::DISABLED, true );
		yield 'release manual to automatic' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC, false );
		yield 'release disabled to disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, DeploymentPolicy::DISABLED, false );
		yield 'branch manual to disabled' => array( PackageSource::BRANCH, DeploymentPolicy::MANUAL, DeploymentPolicy::DISABLED, false );
		yield 'branch disabled to manual' => array( PackageSource::BRANCH, DeploymentPolicy::DISABLED, DeploymentPolicy::MANUAL, false );
	}

	#[DataProvider( 'recheck_edit_cases' )]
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
		$service = $this->service( new OperationPluginRepository( $plugin ), new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );

		$edit = PackageOperation::from_input(
			'edit-plugin',
			$this->input(
				'edit-plugin',
				array(
					'deployment_policy'          => $after->value,
					'expected_deployment_policy' => $before->value,
					'expected_source'            => $source->value,
				)
			)
		);

		self::assertSame( 'edited', $service->execute( $edit )['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		$stored = $GLOBALS['ran_booster_recheck_transients']['update_plugins'];
		self::assertSame( $expected ? 1 : 0, count( $GLOBALS['ran_booster_recheck_set'] ) );
		self::assertSame( ! $expected, array_key_exists( 'example/example.php', $stored->response ) );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $stored->response );
		self::assertSame( '1.0.0', $stored->checked['example/example.php'] );
	}

	public function test_link_edit_and_unlink_use_the_explicit_repositories(): void {
		$plugin      = $this->plugin();
		$plugins     = new OperationPluginRepository( $plugin );
		$themes      = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$coordinator = new OperationCoordinator();
		$service     = $this->service( $plugins, $themes, $coordinator );

		$link = PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ), true );
		self::assertSame( 'linked', $service->execute( $link )['status'] );
		self::assertSame( 'owner/example', (string) $plugins->stored?->get_repository() );

		$edit = PackageOperation::from_input( 'edit-plugin', $this->input( 'edit-plugin' ) );
		self::assertSame( 'edited', $service->execute( $edit )['status'] );
		self::assertSame( 'R_example', $plugins->edited['provider_repository_id'] );
		self::assertSame( PackageSource::BRANCH->value, $plugins->edited['expected_source'] );
		self::assertSame( 1, $plugins->edited['expected_source_revision'] );

		$unlink = PackageOperation::from_input( 'unlink-plugin', $this->input( 'unlink-plugin' ) );
		self::assertSame( 'unlinked', $service->execute( $unlink )['status'] );
		self::assertSame( 'example/example.php', $plugins->unlinked );
		self::assertSame( 0, $coordinator->calls );
	}

	public function test_theme_link_edit_and_unlink_use_the_explicit_repositories(): void {
		$plugins     = new OperationPluginRepository( $this->plugin() );
		$themes      = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$coordinator = new OperationCoordinator();
		$service     = $this->service( $plugins, $themes, $coordinator );

		$link = PackageOperation::from_input( 'install-theme', $this->input( 'install-theme' ), true );
		self::assertSame( 'linked', $service->execute( $link )['status'] );
		self::assertSame( 'owner/example', (string) $themes->stored?->get_repository() );

		$edit = PackageOperation::from_input( 'edit-theme', $this->input( 'edit-theme' ) );
		self::assertSame( 'edited', $service->execute( $edit )['status'] );
		self::assertSame( 'R_example', $themes->edited['provider_repository_id'] );

		$unlink = PackageOperation::from_input( 'unlink-theme', $this->input( 'unlink-theme' ) );
		self::assertSame( 'unlinked', $service->execute( $unlink )['status'] );
		self::assertSame( 'example', $themes->unlinked );
		self::assertSame( 0, $coordinator->calls );
	}

	public function test_link_treats_the_same_release_managed_target_as_already_managed(): void {
		$plugins                    = new OperationPluginRepository( $this->plugin() );
		$plugins->management_record = true;
		$plugins->package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'release', true, 'existing-access' ) );
		$plugins->package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$plugins->package->set_source( PackageSource::RELEASE_ASSET, 7 );
		$plugins->fresh_after_mutation = $plugins->package;
		$plugins->adoption_result      = PackageMutationResult::conflict(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_adoption_conflict',
			'Booster found existing package management data. No package changes were made.'
		);
		$service                       = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );
		$dashboard                     = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$service
		);

		self::assertSame(
			'already-managed',
			$service->execute( PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ), true ) )['status']
		);

		$redirect = $dashboard->post_package_operation(
			'install-plugin',
			$this->input(
				'install-plugin',
				array(
					'connect_verified'  => 'example/example.php',
					'connect_existing'  => true,
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
				)
			)
		);

		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( 'ran-booster-plugins', $query['page'] );
		self::assertSame( 'already-managed', $query['ran_booster_result'] );
		self::assertSame( 'example/example.php', $query['ran_booster_package'] );
		self::assertSame( 'example/example.php', $query['package'] );
		self::assertSame(
			1,
			\wp_verify_nonce(
				$query['_ran_booster_notice_nonce'],
				'ran-booster-package-success|plugin|already-managed|example/example.php'
			)
		);
		$_GET   = $query;
		$notice = $this->invoke_package_success_notice( $dashboard, 'plugin' );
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
		$plugins->adoption_result = PackageMutationResult::conflict(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_adoption_conflict',
			'Booster found existing package management data. No package changes were made.'
		);
		$service                  = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);

		try {
			$service->execute(
				PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ), true )
			);
			self::fail( 'A mismatched managed package must not be reported as linked.' );
		} catch ( \RAN\Storage\PackageStorageFailure $failure ) {
			self::assertSame( 'ran_booster_storage_adoption_conflict', $failure->get_diagnostic_id() );
		}
	}

	public function test_link_and_edit_use_the_shared_updater_lock(): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$lock    = new OperationUpdaterLock();
		$service = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator(),
			$lock
		);

		$service->execute(
			PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ), true )
		);
		$service->execute(
			PackageOperation::from_input( 'edit-plugin', $this->input( 'edit-plugin' ) )
		);

		self::assertSame(
			array( 'acquire', 'release:fixture-lock', 'acquire', 'release:fixture-lock' ),
			$lock->events
		);
	}

	/** @return list<array{string}> */
	public static function link_and_edit_actions(): array {
		return array(
			array( 'install-plugin' ),
			array( 'edit-plugin' ),
		);
	}

	#[DataProvider( 'link_and_edit_actions' )]
	public function test_updater_lock_contention_prevents_link_and_edit( string $action ): void {
		$plugins         = new OperationPluginRepository( $this->plugin() );
		$lock            = new OperationUpdaterLock();
		$lock->available = false;
		$service         = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator(),
			$lock
		);

		try {
			$service->execute( PackageOperation::from_input( $action, $this->input( $action ), str_starts_with( $action, 'install-' ) ) );
			self::fail( 'Lock contention must reject the package mutation.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Another package operation is in progress.', $failure->getMessage() );
			self::assertNull( $plugins->stored );
			self::assertSame( array(), $plugins->edited );
		}
	}

	public function test_repository_replacement_requires_a_new_adoption_before_any_write(): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$service = $this->service( $plugins, new OperationThemeRepository( new OperationTheme( 'example' ) ), new OperationCoordinator() );
		foreach (
			array(
				'different repository id' => array( 'gh', 'R_other' ),
				'different provider'      => array( 'bb', 'R_example' ),
			) as $case => [$provider, $repository_id]
		) {
			try {
				$service->execute(
					PackageOperation::from_input(
						'edit-plugin',
						$this->input(
							'edit-plugin',
							array(
								'provider'               => $provider,
								'provider_repository_id' => $repository_id,
							)
						)
					)
				);
				self::fail( 'A repository replacement must not edit the current adoption: ' . $case );
			} catch ( PackageRepositoryChangeRejected $failure ) {
				self::assertStringContainsString( 'Stop managing', $failure->getMessage(), $case );
				self::assertSame( array(), $plugins->edited, $case );
			}
		}
	}

	/** @return list<array{string}> */
	public static function edit_actions(): array {
		return array(
			array( 'edit-plugin' ),
			array( 'edit-theme' ),
		);
	}

	#[DataProvider( 'edit_actions' )]
	public function test_edit_rejects_missing_malformed_and_stale_expected_snapshots_before_writing( string $action ): void {
		foreach (
			array(
				'missing'            => static function ( array $input ): array {
					unset( $input['expected_repository'] );
					return $input;
				},
				'malformed'          => static function ( array $input ): array {
					$input['expected_source_revision'] = '01';
					return $input;
				},
				'missing_lifetime'   => static function ( array $input ): array {
					unset( $input['expected_adoption_token'] );
					return $input;
				},
				'malformed_lifetime' => static function ( array $input ): array {
					$input['expected_adoption_token'] = 'gh:R_example:broken';
					return $input;
				},
				'departed_lifetime'  => static function ( array $input ): array {
					$input['expected_adoption_token'] = 'gh:R_example:22222222-2222-4222-8222-222222222222';
					return $input;
				},
				'stale'              => static function ( array $input ): array {
					$input['expected_branch'] = 'older-branch';
					return $input;
				},
			) as $case => $change
		) {
			$package = 'edit-plugin' === $action ? $this->plugin() : new OperationTheme( 'example' );
			if ( $package instanceof Theme ) {
				$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
			}
			$plugins = new OperationPluginRepository( $this->plugin() );
			$themes  = new OperationThemeRepository( $package instanceof Theme ? $package : new OperationTheme( 'example' ) );
			if ( $package instanceof Plugin ) {
				$plugins = new OperationPluginRepository( $package );
			}
			$service = $this->service( $plugins, $themes, new OperationCoordinator() );
			$result  = $service->execute( PackageOperation::from_input( $action, $change( $this->input( $action ) ) ) );

			self::assertSame( 'conflict', $result['status'], $case );
			self::assertTrue( array_key_exists( 'package', $result ) );
			self::assertSame( $package, $result['package'], $case );
			self::assertSame( array(), 'edit-plugin' === $action ? $plugins->edited : $themes->edited, $case );
		}
	}

	#[DataProvider( 'edit_actions' )]
	public function test_edit_returns_adistinct_authoritative_repository_reread( string $action ): void {
		$plugin_original = $this->plugin();
		$plugin_fresh    = $this->plugin();
		$theme_original  = new OperationTheme( 'example' );
		$theme_original->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$theme_fresh = new OperationTheme( 'example' );
		$theme_fresh->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$plugins                       = new OperationPluginRepository( $plugin_original );
		$themes                        = new OperationThemeRepository( $theme_original );
		$plugins->fresh_after_mutation = $plugin_fresh;
		$themes->fresh_after_mutation  = $theme_fresh;

		$result = $this->service( $plugins, $themes, new OperationCoordinator() )
			->execute( PackageOperation::from_input( $action, $this->input( $action ) ) );

		$original = 'edit-plugin' === $action ? $plugin_original : $theme_original;
		$fresh    = 'edit-plugin' === $action ? $plugin_fresh : $theme_fresh;
		self::assertSame( 'edited', $result['status'] );
		self::assertTrue( array_key_exists( 'package', $result ) );
		self::assertSame( $fresh, $result['package'] );
		self::assertNotSame( $original, $result['package'] );
	}

	public function test_updater_lock_release_failure_does_not_report_link_success(): void {
		$plugins          = new OperationPluginRepository( $this->plugin() );
		$lock             = new OperationUpdaterLock();
		$lock->releasable = false;
		$service          = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator(),
			$lock
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'The package operation lock could not be released.' );
		$service->execute(
			PackageOperation::from_input( 'install-plugin', $this->input( 'install-plugin' ), true )
		);
	}

	public function test_release_managed_package_retains_its_repository_identity_while_updating_access_and_policy(): void {
		$plugin = $this->plugin( 'example/example.php', 'R_release' );
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/release', 'R_release', 'stable', true, 'old-access' ) );
		$plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugins = new OperationPluginRepository( $plugin );
		$service = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);

		$input = $this->input(
			'edit-plugin',
			array(
				'provider'                        => 'bb',
				'repository'                      => 'forged/repository',
				'provider_repository_id'          => 'forged-id',
				'branch'                          => 'forged-branch',
				'subdirectory'                    => 'forged/subdirectory',
				'credential_id'                   => 'new-access',
				'deployment_policy'               => DeploymentPolicy::AUTOMATIC->value,
				'expected_provider'               => 'gh',
				'expected_provider_repository_id' => 'R_release',
				'expected_adoption_token'         => 'gh:R_release:11111111-1111-4111-8111-111111111111',
				'expected_repository'             => 'owner/release',
				'expected_branch'                 => 'stable',
				'expected_credential_id'          => 'old-access',
				'expected_subdirectory'           => '',
				'expected_private'                => '1',
				'expected_package_slug'           => 'example',
				'expected_deployment_policy'      => DeploymentPolicy::MANUAL->value,
				'expected_source'                 => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision'        => 2,
			)
		);
		self::assertSame( 'edited', $service->execute( PackageOperation::from_input( 'edit-plugin', $input ) )['status'] );
		self::assertSame( 'gh', $plugins->edited['provider'] );
		self::assertSame( 'owner/release', (string) $plugins->edited['repository'] );
		self::assertSame( 'R_release', $plugins->edited['provider_repository_id'] );
		self::assertSame( 'stable', $plugins->edited['branch'] );
		self::assertTrue( $plugins->edited['private'] );
		self::assertNull( $plugins->edited['subdirectory'] );
		self::assertSame( 'new-access', $plugins->edited['credential_id'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $plugins->edited['deployment_policy'] );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $plugins->edited['expected_source'] );
		self::assertSame( 2, $plugins->edited['expected_source_revision'] );
		self::assertSame(
			'unlinked',
			$service->execute(
				PackageOperation::from_input(
					'unlink-plugin',
					$this->input(
						'unlink-plugin',
						array(
							'expected_source_revision' => '2',
							'expected_adoption_token'  => 'gh:R_release:11111111-1111-4111-8111-111111111111',
						)
					)
				)
			)['status']
		);
		self::assertSame( 'example/example.php', $plugins->unlinked );
	}

	public function test_legacy_release_managed_package_with_subdirectory_cannot_be_edited(): void {
		$plugin = $this->plugin();
		$plugin->set_subdirectory( 'packages/example' );
		$plugin->set_source( PackageSource::RELEASE_ASSET, 2 );
		$plugins = new OperationPluginRepository( $plugin );
		$service = $this->service(
			$plugins,
			new OperationThemeRepository( new OperationTheme( 'example' ) ),
			new OperationCoordinator()
		);
		$input   = $this->input(
			'edit-plugin',
			array(
				'expected_subdirectory'    => 'packages/example',
				'expected_source'          => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision' => 2,
			)
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'must return to Branch first' );
		$service->execute( PackageOperation::from_input( 'edit-plugin', $input ) );
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function removal_redirects(): array {
		return array(
			'unlink plugin' => array( 'unlink-plugin', 'ran-booster-plugins', 'unlink', 'example/example.php' ),
			'delete plugin' => array( 'unlink-delete-plugin', 'ran-booster-plugins', 'unlink-and-delete', 'example/example.php' ),
			'unlink theme'  => array( 'unlink-theme', 'ran-booster-themes', 'unlink', 'example' ),
			'delete theme'  => array( 'unlink-delete-theme', 'ran-booster-themes', 'unlink-and-delete', 'example' ),
		);
	}

	#[DataProvider( 'removal_redirects' )]
	public function test_dashboard_returns_each_removal_to_its_ownership_index(
		string $action,
		string $page,
		string $result,
		string $identifier
	): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$themes  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		if ( str_starts_with( $action, 'unlink-delete-' ) ) {
			if ( str_ends_with( $action, 'plugin' ) ) {
				$plugins->installed = false;
			} else {
				$themes->installed = false;
			}
		}
		$service   = $this->service( $plugins, $themes, new OperationCoordinator() );
		$dashboard = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$service
		);

		$redirect = $dashboard->post_package_operation( $action, $this->input( $action ) );
		self::assertIsString( $redirect );
		$query = $this->redirect_query( $redirect );
		self::assertSame( $page, $query['page'] );
		self::assertSame( $result, $query['ran_booster_result'] );
		self::assertSame( $identifier, $query['ran_booster_package'] );
		self::assertArrayNotHasKey( 'package', $query );
		self::assertSame(
			1,
			\wp_verify_nonce(
				$query['_ran_booster_notice_nonce'],
				'ran-booster-package-success|' . ( str_ends_with( $action, 'plugin' ) ? 'plugin' : 'theme' ) . '|' . $result . '|' . $identifier
			)
		);
		self::assertSame( array(), $dashboard->messages );
	}

	/** @return iterable<string, array{string, string, string, string, string, ?string}> */
	public static function readopt_unlink_cases(): iterable {
		yield 'plugin with subdirectory on non-github provider' => array(
			'unlink-plugin',
			'ran-booster-plugins-create',
			'example/example.php',
			'bb',
			'workspace/example-monorepo',
			'packages/example',
		);
		yield 'theme at repository root' => array(
			'unlink-theme',
			'ran-booster-themes-create',
			'example',
			'gh',
			'owner/example-theme',
			null,
		);
	}

	#[DataProvider( 'readopt_unlink_cases' )]
	public function test_unlink_with_readopt_captures_verified_stored_record_and_redirects_to_prefilled_install_form(
		string $action,
		string $expected_page,
		string $identifier,
		string $stored_provider,
		string $stored_repository,
		?string $stored_subdirectory
	): void {
		$type   = 'unlink-plugin' === $action ? 'plugin' : 'theme';
		$plugin = $this->plugin();
		$theme  = new OperationTheme( 'example' );
		if ( 'plugin' === $type ) {
			$plugin->set_repository( new ManagedRepository( $stored_provider, $stored_repository, 'R_example', 'main' ) );
			$plugin->set_subdirectory( $stored_subdirectory );
		} else {
			$theme->set_repository( new ManagedRepository( $stored_provider, $stored_repository, 'R_example', 'main' ) );
			$theme->set_subdirectory( $stored_subdirectory );
		}
		$plugins   = new OperationPluginRepository( $plugin );
		$themes    = new OperationThemeRepository( $theme );
		$service   = $this->service( $plugins, $themes, new OperationCoordinator() );
		$dashboard = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$service
		);

		$previous_capabilities                    = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'         => true,
			'update_' . $type . 's'  => true,
			'install_' . $type . 's' => true,
		);
		try {
			// Tampered POST values for provider/repository/subdirectory must be ignored in favour of stored DB record.
			$redirect = $dashboard->post_package_operation(
				$action,
				$this->input(
					$action,
					array(
						'readopt'      => '1',
						'provider'     => 'evil-provider',
						'repository'   => 'evil/tampered',
						'subdirectory' => 'evil/sub',
					)
				)
			);
			self::assertIsString( $redirect );
			$query = $this->redirect_query( $redirect );
			self::assertSame( $expected_page, $query['page'] );
			self::assertSame( 'unlink', $query['ran_booster_result'] );
			self::assertSame( $identifier, $query['ran_booster_package'] );
			self::assertSame( $identifier, $query['connect'] );
			self::assertSame( $stored_provider, $query['provider'] );
			self::assertSame( $stored_repository, $query['repository'] );
			if ( null !== $stored_subdirectory ) {
				self::assertSame( $stored_subdirectory, $query['subdirectory'] );
			} else {
				self::assertArrayNotHasKey( 'subdirectory', $query );
			}
			self::assertSame(
				1,
				\wp_verify_nonce(
					$query['_ran_booster_notice_nonce'],
					'ran-booster-package-success|' . $type . '|unlink|' . $identifier
				)
			);
			// Files remain installed on disk after stop-managing.
			self::assertTrue( 'plugin' === $type ? $plugins->installed : $themes->installed );
		} finally {
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_capabilities;
			}
		}
	}

	public function test_unlink_with_readopt_falls_back_to_index_without_install_capability_or_on_delete(): void {
		$previous_capabilities = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			// Missing install_plugins: unlink succeeds but redirects to normal list index without prefill.
			$plugins   = new OperationPluginRepository( $this->plugin() );
			$themes    = new OperationThemeRepository( new OperationTheme( 'example' ) );
			$dashboard = new Dashboard(
				new Database(),
				$plugins,
				new Booster(),
				$themes,
				( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
				( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
				null,
				null,
				$this->service( $plugins, $themes, new OperationCoordinator() )
			);

			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'  => true,
				'update_plugins'  => true,
				'install_plugins' => false,
			);
			$redirect                                 = $dashboard->post_package_operation(
				'unlink-plugin',
				$this->input( 'unlink-plugin', array( 'readopt' => '1' ) )
			);
			self::assertIsString( $redirect );
			$query = $this->redirect_query( $redirect );
			self::assertSame( 'ran-booster-plugins', $query['page'] );
			self::assertArrayNotHasKey( 'connect', $query );
			self::assertArrayNotHasKey( 'repository', $query );

			// Delete action with readopt=1 never redirects to the install form even with all capabilities.
			$plugins_del                              = new OperationPluginRepository( $this->plugin() );
			$plugins_del->installed                   = false;
			$dashboard_del                            = new Dashboard(
				new Database(),
				$plugins_del,
				new Booster(),
				$themes,
				( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
				( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
				null,
				null,
				$this->service( $plugins_del, $themes, new OperationCoordinator() )
			);
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'  => true,
				'update_plugins'  => true,
				'install_plugins' => true,
			);
			$delete_redirect                          = $dashboard_del->post_package_operation(
				'unlink-delete-plugin',
				$this->input( 'unlink-delete-plugin', array( 'readopt' => '1' ) )
			);
			self::assertIsString( $delete_redirect );
			$delete_query = $this->redirect_query( $delete_redirect );
			self::assertSame( 'ran-booster-plugins', $delete_query['page'] );
			self::assertArrayNotHasKey( 'connect', $delete_query );
		} finally {
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_capabilities;
			}
		}
	}

	public function test_a_saved_package_that_cannot_be_reinstalled_is_an_update_failure(): void {
		$plugins = new OperationPluginRepository( $this->plugin() );
		$themes  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		// The saved package reads back under another adoption, so Save and reinstall cannot reinstall it.
		$plugins->fresh_after_mutation = $this->plugin( 'example/example.php', 'R_other' );
		$dashboard                     = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$this->service( $plugins, $themes, new OperationCoordinator() )
		);

		self::assertFalse( $dashboard->post_package_operation( 'edit-plugin', $this->input( 'edit-plugin', array( 'reinstall_after_save' => '1' ) ) ) );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[1]['code'] );
		self::assertSame( 'package_update_failed', $dashboard->messages[1]['feedback'] );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	public function test_dashboard_redacts_unexpected_operation_failures(): void {
		$plugins                 = new OperationPluginRepository( $this->plugin() );
		$plugins->unlink_failure = new \RuntimeException( 'secret-canary-token' );
		$themes                  = new OperationThemeRepository( new OperationTheme( 'example' ) );
		$dashboard               = new Dashboard(
			new Database(),
			$plugins,
			new Booster(),
			$themes,
			( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor(),
			( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor(),
			null,
			null,
			$this->service( $plugins, $themes, new OperationCoordinator() )
		);

		self::assertFalse( $dashboard->post_package_operation( 'unlink-plugin', $this->input( 'unlink-plugin' ) ) );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_manual_action_failed', $dashboard->messages[0]['code'] );
		self::assertStringNotContainsString( 'secret-canary-token', $dashboard->messages[0]['message'] );
	}

	public function test_connect_and_adopt_release_emit_secret_free_boundary_logs_on_refusal_and_failure(): void {
		$directory = sys_get_temp_dir() . '/ran-op-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$plugin                     = $this->plugin();
			$plugins                    = new OperationPluginRepository( $plugin );
			$plugins->management_record = true;
			$themes                     = new OperationThemeRepository( new OperationTheme( 'example' ) );
			$lock                       = new OperationUpdaterLock();
			$lock->available            = false;
			$service                    = $this->service( $plugins, $themes, new OperationCoordinator(), $lock );
			$operation                  = PackageOperation::for_package_install(
				'plugin',
				'gh',
				'owner/example',
				'main',
				'R_example',
				'provider_lookup',
				null,
				false,
				DeploymentPolicy::DISABLED,
				'example',
				null,
				adopt: true,
				identifier: 'example/example.php'
			);

			$connected = $service->connect( $operation, 'example/example.php', static fn (): bool => true );
			self::assertSame( 'already-managed', $connected['status'] );

			$refused = false;
			try {
				$service->adopt_release( $operation, new \RAN\WordPress\ManagedReleaseConfiguration( 'example', 'example.php' ), static fn (): bool => true );
			} catch ( \RuntimeException ) {
				$refused = true;
			}
			self::assertTrue( $refused );

			$lines = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
			self::assertStringContainsString( '"operation":"package_connect"', $lines );
			self::assertStringContainsString( '"outcome_code":"package_already_managed"', $lines );
			self::assertStringContainsString( '"operation":"release_adoption"', $lines );
			self::assertStringContainsString( '"outcome_code":"lock_unavailable"', $lines );
			self::assertStringNotContainsString( 'Fixture lock unavailable', $lines );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}
}
