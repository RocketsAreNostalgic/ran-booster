<?php
/**
 * Focused headless tests for the split release-tracking read, mutation, and return-to-branch collaborators.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingMutationService;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingReadService;
use RAN\Admin\CredentialProfileService;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ReleaseManagement\ReleaseTrackingOperations;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

/**
 * Verifies stateless read outcomes, nonce-free mutations, capability defense-in-depth, and return-to-branch boundaries.
 */
final class ManagedReleaseTrackingServicesTest extends ManagedReleaseRuntimeTestCase {

	public function test_read_service_returns_self_contained_outcomes_without_leaking_state_across_successive_lookups(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 4 );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$store  = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) )
		);

		$call      = 0;
		$providers = $this->release_metadata_registry(
			list_releases: static function () use ( &$call ): RepositoryReleaseCandidateList {
				++$call;
				if ( 1 === $call ) {
					throw new ProviderRequestFailed(
						new ProviderFailure( 'rate_limited', http_status: 403, reset_at: time() + 180 )
					);
				}

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		$lock      = new RuntimeUpdaterLock();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );

		$reader = new ReleaseTrackingReadService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			new RepositorySourceGuard(),
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance'
		);

		// First lookup fails with an anonymous rate limit; second lookup succeeds with an empty list.
		[ $first_candidates, $first_failure ] = $reader->list_candidates( 'plugin', $package, 4, 'stable' );
		self::assertNull( $first_candidates );
		self::assertSame( 'rate_limited', $first_failure['provider_failure'] );
		self::assertSame( 'gh', $first_failure['anonymous_rate_limit_provider'] );
		self::assertIsArray( $first_failure['rate_limit'] );

		[ $second_candidates, $second_failure ] = $reader->list_candidates( 'plugin', $package, 4, 'stable' );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $second_candidates );
		self::assertSame( array(), $second_candidates->candidates );
		self::assertNull( $second_failure['provider_failure'] );
		self::assertNull( $second_failure['anonymous_rate_limit_provider'] );
		self::assertNull( $second_failure['rate_limit'] );

		// Stale source revision refuses cleanly without leaking prior state.
		[ $stale_candidates, $stale_failure ] = $reader->list_candidates( 'plugin', $package, 3, 'stable' );
		self::assertNull( $stale_candidates );
		self::assertNull( $stale_failure['provider_failure'] );
		self::assertNull( $stale_failure['rate_limit'] );
	}

	public function test_facade_resets_lookup_failure_state_across_successive_candidate_listings(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 4 );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$store  = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) )
		);

		$call      = 0;
		$providers = $this->release_metadata_registry(
			list_releases: static function () use ( &$call ): RepositoryReleaseCandidateList {
				++$call;
				if ( 1 === $call ) {
					throw new ProviderRequestFailed(
						new ProviderFailure( 'rate_limited', http_status: 403, reset_at: time() + 180 )
					);
				}

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		$lock      = new RuntimeUpdaterLock();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers
		);
		$nonce     = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 4, 'stable' );

		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 4, 'stable' ) );
		self::assertSame( 'rate_limited', $facade->lookup_provider_failure() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		self::assertNotNull( $facade->lookup_rate_limit() );

		$empty = $facade->list_candidates( 'plugin', 'example/example.php', 4, 'stable' );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $empty );
		self::assertSame( array(), $empty->candidates );
		self::assertNull( $facade->lookup_provider_failure() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		self::assertNull( $facade->lookup_rate_limit() );
	}

	public function test_read_service_evaluates_local_eligibility_rules_headlessly(): void {
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry();
		$lock      = new RuntimeUpdaterLock();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );

		$reader = new ReleaseTrackingReadService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			new RepositorySourceGuard(),
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance'
		);

		$this->install_update_uri_fixture( 'plugin', 'example/example.php' );
		$subdir_package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, subdirectory: 'packages/example' );
		self::assertSame(
			ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED,
			$reader->eligibility( 'plugin', 'example/example.php', $subdir_package )->code()
		);

		$eligible_package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		self::assertSame(
			ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY,
			$reader->eligibility( 'plugin', 'other/other.php', $eligible_package )->code()
		);
		self::assertSame(
			ReleaseTrackingEligibility::ELIGIBLE,
			$reader->eligibility( 'plugin', 'example/example.php', $eligible_package )->code()
		);
	}

	public function test_mutation_service_changes_channel_headlessly_with_explicit_actor_user_id(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 3 );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) )
		);
		$providers = $this->release_metadata_registry();
		$lock      = new RuntimeUpdaterLock();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );

		$reader = new ReleaseTrackingReadService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			new RepositorySourceGuard(),
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance'
		);

		$this->seed_update_transient( 'plugin', 'example/example.php' );
		$mutations = new ReleaseTrackingMutationService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			new WordPressCorePackageExecutor(),
			$reader,
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance'
		);

		$noop = $mutations->change_channel( 'plugin', 'example/example.php', 3, 'stable', $package, 42 );
		self::assertTrue( $noop->successful() );
		self::assertSame( 'release_channel_current', $noop->code() );
		$this->assert_recheck_not_requested( 'plugin', 'example/example.php' );

		$changed = $mutations->change_channel( 'plugin', 'example/example.php', 3, 'prerelease', $package, 42 );
		self::assertTrue( $changed->successful() );
		self::assertSame( 'release_channel_changed', $changed->code() );
		self::assertCount( 1, $store->channel_changes );
		self::assertSame( 'prerelease', $store->channel_changes[0]['channel'] );
		self::assertSame( 42, $store->channel_changes[0]['user_id'] );
		$this->assert_recheck_requested( 'plugin', 'example/example.php' );
	}

	public function test_facade_set_deployment_policy_manual_enforces_can_manage_defense_in_depth(): void {
		$denied_package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source: PackageSource::RELEASE_ASSET, source_revision: 3 );
		$denied_plugins = $this->createMock( PluginRepository::class );
		$denied_plugins->method( 'booster_plugin_from_file' )->willReturn( $denied_package );
		$denied_plugins->expects( self::never() )->method( 'set_plugin_deployment_policies' );
		$themes      = $this->createStub( ThemeRepository::class );
		$store       = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$denied_lock = new RuntimeUpdaterLock();
		$providers   = $this->release_metadata_registry(
			target_factory: static function ( mixed ...$options ): object {
				unset( $options );

				return new RuntimeUpdaterFacade();
			}
		);
		$this->install_update_uri_fixture( 'plugin', 'example/example.php' );
		$denied_reg    = $this->registrar( $denied_plugins, $themes, $store, $denied_lock, $providers );
		$denied_facade = $this->facade(
			$denied_plugins,
			$themes,
			$store,
			$denied_reg,
			$denied_lock,
			$providers
		);

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertSame( 'failed', $denied_facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertSame( 0, $denied_lock->acquires );

		// Identical setup with administrator capabilities transitions the policy to Manual and acquires the lock once.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$allowed_package                          = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source: PackageSource::RELEASE_ASSET, source_revision: 3 );
		$allowed_plugins                          = $this->createMock( PluginRepository::class );
		$allowed_plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$allowed_package ): Package {
				return $allowed_package;
			}
		);
		$allowed_plugins->expects( self::once() )->method( 'set_plugin_deployment_policies' )->willReturnCallback(
			function ( array $snapshots, DeploymentPolicy $policy ) use ( &$allowed_package ): array {
				unset( $snapshots );
				$allowed_package = $this->package( 'plugin', 'example/example.php', 'example', $policy, source: PackageSource::RELEASE_ASSET, source_revision: 3 );

				return array(
					'selected'  => 1,
					'changed'   => 1,
					'unchanged' => 0,
				);
			}
		);
		$allowed_lock   = new RuntimeUpdaterLock();
		$allowed_reg    = $this->registrar( $allowed_plugins, $themes, $store, $allowed_lock, $providers );
		$allowed_facade = $this->facade(
			$allowed_plugins,
			$themes,
			$store,
			$allowed_reg,
			$allowed_lock,
			$providers
		);

		self::assertSame( 'changed', $allowed_facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertSame( 1, $allowed_lock->acquires );
		self::assertSame( DeploymentPolicy::MANUAL, $allowed_package->get_deployment_policy() );
	}

	public function test_return_to_branch_reads_and_mutations_refuse_stale_revisions_and_map_closed_failure_codes(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 5 );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry();
		$lock      = new RuntimeUpdaterLock();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );

		$reader = new ReleaseTrackingReadService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			new RepositorySourceGuard(),
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance'
		);

		$mutations = new ReleaseTrackingMutationService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			new WordPressCorePackageExecutor(),
			$reader,
			maintenance_path: sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance'
		);

		$stale_preview = $reader->preview_return( 'plugin', 'example/example.php', 4, $package, 'main' );
		self::assertFalse( $stale_preview['successful'] );
		self::assertSame( 'source_changed', $stale_preview['code'] );

		$bad_branch = $reader->lookup_return_branch( 'plugin', 'example/example.php', 5, $package, 'ghp_' . str_repeat( 'a', 36 ) );
		self::assertFalse( $bad_branch['successful'] );
		self::assertSame( 'invalid_branch', $bad_branch['code'] );

		$stale_return = $mutations->execute_return( 'plugin', 'example/example.php', 4, $package, null, 7 );
		self::assertFalse( $stale_return->successful() );
		self::assertSame( 'source_changed', $stale_return->code() );

		$paused = ReleaseTrackingMutationService::failure_result( 'source_paused' );
		self::assertFalse( $paused->successful() );
		self::assertSame( 'source_paused', $paused->code() );

		$uncertain = ReleaseTrackingMutationService::failure_result( 'management_state_uncertain' );
		self::assertFalse( $uncertain->successful() );
		self::assertSame( 'management_state_uncertain', $uncertain->code() );
	}

	public function test_enable_without_confirmed_release_populates_exact_install_confirmation_from_preflight(): void {
		$this->install_update_uri_fixture( 'plugin', 'example/example.php' );
		$artifact_sha256       = str_repeat( 'c', 64 );
		$captured_confirmation = null;
		$this->stub_exact_install(
			static function (
				string $type,
				string $identifier,
				string $release_identity,
				string $tag,
				bool $allow_older,
				string $version,
				?array $confirmation
			) use ( &$captured_confirmation ): string {
				unset( $type, $identifier, $release_identity, $tag, $allow_older, $version );
				$captured_confirmation = $confirmation;

				return 'installed';
			}
		);

		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 1 );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry(
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( $artifact_sha256 ): RepositoryReleaseInspection {
				unset( $type, $repository, $channel );

				return new RepositoryReleaseInspection(
					$release_id,
					$tag,
					'2.0.0',
					str_repeat( 'a', 40 ),
					'example',
					'example.php',
					'v2:' . str_repeat( 'b', 64 ),
					'asset-101',
					$artifact_sha256
				);
			}
		);
		$lock      = new RuntimeUpdaterLock();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$facade    = $this->facade( $plugins, $themes, $store, $registrar, $lock, $providers );

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );

		self::assertTrue( $result->successful() );
		self::assertSame( 'release_enabled', $result->code() );
		self::assertSame(
			array(
				'artifact_identity' => 'asset-101',
				'artifact_sha256'   => $artifact_sha256,
				'installed_version' => '1.0.0',
			),
			$captured_confirmation
		);
	}

	public function test_manual_refresh_and_operations_handle_not_modified_across_established_and_unestablished_states(): void {
		$cases = array(
			'cached update available' => array(
				'prior'              => array( 'succeeded', 'update_available', 'newer', '2.0.0', '2.0.0' ),
				'offered_version'    => '2.0.0',
				'expected_code'      => 'release_update_available',
				'expected_success'   => true,
				'expected_ready'     => true,
				'expected_check_off' => 'refresh_newer_while_off',
			),
			'up to date'              => array(
				'prior'              => array( 'succeeded', 'no_newer_candidate', 'same', '1.0.0', null ),
				'offered_version'    => '',
				'expected_code'      => 'release_current',
				'expected_success'   => true,
				'expected_ready'     => true,
				'expected_check_off' => 'refresh_current_while_off',
			),
			'prior no candidates'     => array(
				'prior'              => array( 'succeeded', 'no_candidates', null, null, null ),
				'offered_version'    => '',
				'expected_code'      => 'release_current',
				'expected_success'   => true,
				'expected_ready'     => false,
				'expected_check_off' => 'refresh_current_while_off',
			),
			'no prior established'    => array(
				'prior'              => null,
				'offered_version'    => '',
				'expected_code'      => 'refresh_unchecked',
				'expected_success'   => false,
				'expected_ready'     => false,
				'expected_check_off' => 'refresh_unchecked',
			),
		);

		$sequence = 0;
		foreach ( $cases as $label => $case ) {
			++$sequence;
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 4 );
			$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
			$connection                                  = new \RAN\Tests\Activity\InMemoryActivityConnection();
			$activity                                    = new \RAN\Activity\ActivityStore( $connection );
			$GLOBALS['ran_booster_storage_test_options'] = array();
			$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$target                                      = new RuntimeUpdaterFacade(
				array(),
				'' !== $case['offered_version']
					? array(
						'offered_version'      => $case['offered_version'],
						'version_relationship' => 'newer',
					)
					: array()
			);
			$plugins                                     = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$store     = new RuntimeReleaseStore(
				array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) )
			);
			$providers = $this->release_metadata_registry(
				target_factory: static function ( mixed ...$options ) use ( $target ): object {
					unset( $options );

					return $target;
				}
			);
			$lock      = new RuntimeUpdaterLock();
			$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers, activity: $activity );
			$registrar->register();

			$emit_check = static function ( string $check_id, string $status, string $reason, ?string $relationship, ?string $candidate, ?string $offered ) use ( $registrar ): void {
				$registrar->activity_check_started(
					array(
						'check_id'            => $check_id,
						'network_id'          => 1,
						'blog_id'             => 1,
						'target_type'         => 'plugin',
						'installed_identity'  => self::NATIVE_PLUGIN,
						'provider_code'       => 'github',
						'repository_identity' => '123456789',
						'channel'             => 'stable',
						'binding_hash'        => str_repeat( 'b', 64 ),
					)
				);
				$registrar->activity_check_completed(
					array(
						'check_id'                  => $check_id,
						'status'                    => $status,
						'reason'                    => $reason,
						'relationship'              => $relationship,
						'installed_version'         => '1.0.0',
						'candidate_version'         => $candidate,
						'offered_version'           => $offered,
						'candidate_validation_code' => null,
						'rejections'                => array(),
						'fault'                     => null,
					)
				);
			};

			if ( is_array( $case['prior'] ) ) {
				$emit_check( str_repeat( (string) $sequence, 32 ), ...$case['prior'] );
			}

			$check_id = sprintf( '%032d', $sequence * 100 );
			$this->stub_filter(
				'ran_wp_release_updater_refresh_target_v1',
				static function () use ( $emit_check, $check_id ): array {
					$emit_check( $check_id, 'skipped', 'not_modified', null, null, null );

					return array(
						'status'  => 'skipped',
						'reason'  => 'not_modified',
						'offered' => false,
					);
				}
			);

			$facade     = $this->facade( $plugins, $themes, $store, $registrar, $lock, $providers );
			$operations = new ReleaseTrackingOperations( $facade, $registrar->last_check( ... ) );
			$outcome    = $operations->execute( 'refresh', 'plugin', self::NATIVE_PLUGIN, 4 );
			$last_check = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
			$status     = $facade->status( 'plugin', self::NATIVE_PLUGIN );
			$readiness  = PackageStatusProjection::release_readiness(
				surface: 'package_page',
				package_type: 'plugin',
				status: $status,
				last_check: $last_check,
				deployment_policy: DeploymentPolicy::MANUAL
			);

			self::assertSame( $case['expected_success'], $outcome['successful'], $label );
			self::assertSame( $case['expected_code'], $outcome['code'], $label );
			self::assertSame( $case['expected_ready'], $readiness['is_ready'], $label );
			self::assertIsArray( $last_check, $label );
			self::assertSame(
				$case['expected_check_off'],
				ReleaseTrackingOperations::check_code( $last_check, true, $status->update_available() ),
				$label
			);
		}
	}

	public function test_credential_rotation_and_public_lookup_change_clear_conditional_etags(): void {
		$provider_code = ProviderCode::parse( 'fixture' );
		$kind          = new CredentialKindMetadata( 'pat', 'Token', 'Token', '', array() );
		$admin         = new ProviderAdminMetadata( array( $kind ), array() );
		$policy        = $this->createStub( ProviderCredentialPolicy::class );
		$policy->method( 'get_provider' )->willReturn( $provider_code );
		$diagnostics   = $this->createStub( ProviderDiagnostics::class );
		$provider      = new class( $provider_code, $admin, $policy, $diagnostics ) implements RepositoryProvider, ProviderCredentialPolicySupplier, \RAN\RepositoryProvider\RepositoryBrowser {
			public function __construct(
				private readonly ProviderCode $code,
				private readonly ProviderAdminMetadata $admin,
				private readonly ProviderCredentialPolicy $policy,
				private readonly ProviderDiagnostics $diagnostics
			) {}
			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'Fixture', 'https://fixture.example', 'Owner', $this->admin );
			}
			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this->diagnostics;
			}
			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}
			public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
				unset( $request );
				throw new \LogicException( 'Unused.' );
			}
			public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
				unset( $request );
				throw new \LogicException( 'Unused.' );
			}
			public function browse_repositories( \RAN\RepositoryProvider\RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				unset( $request );
				throw new \LogicException( 'Unused.' );
			}
			public function get_public_repository_browse_metadata(): \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata {
				return new \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata( true );
			}
		};
		$registry      = new ProviderRegistry( array( $provider ) );
		$saved_profile = array(
			'label'         => 'Fixture token',
			'kind'          => 'pat',
			'configuration' => array(),
			'source'        => 'file',
			'immutable'     => false,
			'configured'    => true,
			'self_destruct' => false,
			'destroy_on'    => null,
		);
		$secrets       = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array( 'cred_one' => $saved_profile ) );
		$secrets->method( 'save_credential' )->willReturn( 'cred_one' );

		$service = new CredentialProfileService(
			$registry,
			$secrets,
			new RuntimeUpdaterLock(),
			new CredentialUsageReader(),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$this->createStub( RepositoryBranchCheckEvidenceStore::class )
		);

		$seed_etags = static function (): void {
			$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
				'last_checked'                       => 1700000000,
				'response'                           => array( 'example/example.php' => (object) array( 'new_version' => '2.0.0' ) ),
				'ran_wp_release_updater_conditional' => array( 'example/example.php' => array( 'etag' => '"abc"' ) ),
			);
			$GLOBALS['ran_booster_recheck_transients']['update_themes']  = (object) array(
				'last_checked'                       => 1700000000,
				'ran_wp_release_updater_conditional' => array( 'example-theme' => array( 'etag' => '"def"' ) ),
			);
		};

		$seed_etags();
		$service->save( $provider_code, 'cred_one', 'Fixture token', 'pat', array(), 'tok_' . str_repeat( 'a', 32 ) );
		self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_plugins'] );
		self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_themes'] );
		self::assertArrayHasKey( 'example/example.php', $GLOBALS['ran_booster_recheck_transients']['update_plugins']->response );

		$seed_etags();
		$service->save_public_lookup_profile( $provider_code, 'cred_one' );
		self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_plugins'] );
		self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_themes'] );
	}
}
