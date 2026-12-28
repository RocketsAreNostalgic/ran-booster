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
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\CredentialProfileService;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ReleaseManagement\ReleaseSwitchWorkflowController;
use RAN\Admin\ReleaseManagement\ReleaseTrackingOperations;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Package;
use RAN\PackageOperationService;
use RAN\PackageSource;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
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
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$artifact_sha256       = str_repeat( 'c', 64 );
		$captured_confirmation = null;
		$this->stub_exact_install(
			static function ( string $type, string $identifier, string $release_identity, string $tag, bool $allow_older, string $version, ?array $confirmation ) use ( &$captured_confirmation ): string {
				unset( $type, $identifier, $release_identity, $tag, $allow_older, $version );
				$captured_confirmation = $confirmation;
				return 'installed';
			}
		);

		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry(
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( $artifact_sha256 ): RepositoryReleaseInspection {
				unset( $type, $repository, $channel );
				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ), 'asset-101', $artifact_sha256 );
			}
		);
		$lock      = new RuntimeUpdaterLock();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$result    = $this->facade( $plugins, $themes, $store, $registrar, $lock, $providers )->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );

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
			'cached update available' => array( array( 'succeeded', 'update_available', 'newer', '2.0.0', '2.0.0' ), '2.0.0', 'release_update_available', true, true, 'refresh_newer_while_off' ),
			'up to date'              => array( array( 'succeeded', 'no_newer_candidate', 'same', '1.0.0', null ), '', 'release_current', true, true, 'refresh_current_while_off' ),
			'prior no candidates'     => array( array( 'succeeded', 'no_candidates', null, null, null ), '', 'release_current', true, false, 'refresh_current_while_off' ),
			'no prior established'    => array( null, '', 'refresh_unchecked', false, false, 'refresh_unchecked' ),
		);

		$sequence = 0;
		foreach ( $cases as $label => [$prior, $offered_version, $expected_code, $expected_success, $expected_ready, $expected_check_off] ) {
			++$sequence;
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 4 );
			$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
			$activity                                    = new \RAN\Activity\ActivityStore( new \RAN\Tests\Activity\InMemoryActivityConnection() );
			$GLOBALS['ran_booster_storage_test_options'] = array();
			$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$target                                      = new RuntimeUpdaterFacade(
				array(),
				'' !== $offered_version
					? array(
						'offered_version'      => $offered_version,
						'version_relationship' => 'newer',
					)
					: array()
			);
			$plugins                                     = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$store     = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) ) );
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
			if ( is_array( $prior ) ) {
				$emit_check( str_repeat( (string) $sequence, 32 ), ...$prior );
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
			$outcome    = ( new ReleaseTrackingOperations( $facade, $registrar->last_check( ... ) ) )->execute( 'refresh', 'plugin', self::NATIVE_PLUGIN, 4 );
			$last_check = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
			$status     = $facade->status( 'plugin', self::NATIVE_PLUGIN );
			$readiness  = PackageStatusProjection::release_readiness( 'package_page', 'plugin', null, $status, $last_check, DeploymentPolicy::MANUAL );

			self::assertSame( $expected_success, $outcome['successful'], $label );
			self::assertSame( $expected_code, $outcome['code'], $label );
			self::assertSame( $expected_ready, $readiness['is_ready'], $label );
			self::assertIsArray( $last_check, $label );
			self::assertSame( $expected_check_off, ReleaseTrackingOperations::check_code( $last_check, true, $status->update_available() ), $label );
		}
	}

	public function test_credential_mutations_and_portability_lookup_clear_conditional_etags(): void {
		$provider_code = ProviderCode::parse( 'fixture' );
		$policy        = $this->createStub( ProviderCredentialPolicy::class );
		$policy->method( 'get_provider' )->willReturn( $provider_code );
		$provider = new class( $provider_code, new ProviderAdminMetadata( array( new CredentialKindMetadata( 'pat', 'Token', 'Token', '', array() ) ), array() ), $policy ) implements \RAN\RepositoryProvider\RepositoryProvider, ProviderCredentialPolicySupplier, \RAN\RepositoryProvider\RepositoryBrowser {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private readonly ProviderCode $code, private readonly ProviderAdminMetadata $admin, private readonly ProviderCredentialPolicy $policy ) {}
			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'Fixture', 'https://fixture.example', 'Owner', $this->admin );
			}
			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}
			public function browse_repositories( \RAN\RepositoryProvider\RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				unset( $request );
				throw new \LogicException( 'Unused.' );
			}
			public function get_public_repository_browse_metadata(): \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata {
				return new \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata( true );
			}
		};
		$registry = new ProviderRegistry( array( $provider ) );
		$profiles = array(
			'cred_one' => array(
				'label'         => 'Fixture token',
				'kind'          => 'pat',
				'configuration' => array(),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
				'self_destruct' => false,
				'destroy_on'    => null,
			),
		);
		$secrets  = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static function () use ( &$profiles ): array {
				return $profiles;
			}
		);
		$secrets->method( 'has_available_credential' )->willReturn( true );
		$secrets->method( 'save_credential' )->willReturn( 'cred_one' );
		$secrets->method( 'delete_credential' )->willReturnCallback(
			static function () use ( &$profiles ): bool {
				unset( $profiles['cred_one'] );
				return true;
			}
		);
		$usage_db = $this->createStub( \wpdb::class );
		$usage_db->method( 'prepare' )->willReturn( 'SELECT 0' );
		$usage_db->method( 'get_var' )->willReturn( '0' );
		$usage          = new CredentialUsageReader( $usage_db, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) );
		$lock           = new RuntimeUpdaterLock();
		$service        = new CredentialProfileService( $registry, $secrets, $lock, $usage, new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore(), $this->createStub( RepositoryBranchCheckEvidenceStore::class ) );
		$plugins        = $this->createStub( PluginRepository::class );
		$themes         = $this->createStub( ThemeRepository::class );
		$operations     = new PackageOperationService( $plugins, $themes, $this->createStub( \RAN\Deployment\DeploymentCoordinator::class ), new \RAN\PackageRemoval\PackageRemovalService( $plugins, $themes, $this->createStub( \RAN\PackageRemoval\PackageRemovalGateway::class ), null, $lock ), $lock );
		$portability    = new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			$operations,
			$secrets,
			providers: $registry,
			public_lookup_profiles: new InMemoryPublicRepositoryLookupProfileStore(),
			branch_check_evidence: $this->createStub( RepositoryBranchCheckEvidenceStore::class )
		);
		$blueprint      = new PackageBlueprint( array(), array( new BlueprintCredential( 'fixture', 'Fixture token', 'pat', array(), 'tok_' . str_repeat( 'b', 32 ), array(), true ) ) );
		$seed           = static function (): void {
			$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
				'last_checked'                       => 1700000000,
				'response'                           => array( self::NATIVE_PLUGIN => (object) array( 'new_version' => '2.0.0' ) ),
				'ran_wp_release_updater_conditional' => array( self::NATIVE_PLUGIN => array( 'etag' => '"abc"' ) ),
			);
			$GLOBALS['ran_booster_recheck_transients']['update_themes']  = (object) array(
				'last_checked'                       => 1700000000,
				'ran_wp_release_updater_conditional' => array( 'example-theme' => array( 'etag' => '"def"' ) ),
			);
		};
		$assert_cleared = static function (): void {
			self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_plugins'] );
			self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_themes'] );
			self::assertArrayHasKey( self::NATIVE_PLUGIN, $GLOBALS['ran_booster_recheck_transients']['update_plugins']->response );
		};

		foreach ( array(
			fn () => $service->save( $provider_code, 'cred_one', 'Fixture token', 'pat', array(), 'tok_' . str_repeat( 'a', 32 ) ),
			fn () => $service->save_public_lookup_profile( $provider_code, 'cred_one' ),
			fn () => self::assertSame( 'lookup_set', $portability->apply_public_lookup( $blueprint, 0, BlueprintCredentialAction::TARGET, 'cred_one', '' )['status'] ),
			fn () => $service->delete( $provider_code, 'cred_one' ),
		) as $mutation ) {
			$seed();
			$mutation();
			$assert_cleared();
		}
	}

	public function test_requested_revision_accepts_canonical_positive_values_and_rejects_malformed_or_overflowing_inputs_without_php_warnings(): void {
		self::assert_no_php_warnings(
			static function (): void {
				foreach ( array(
					'int one'            => array( 1, 1 ),
					'string one'         => array( '1', 1 ),
					'int forty-two'      => array( 42, 42 ),
					'string forty-two'   => array( '42', 42 ),
					'int PHP_INT_MAX'    => array( PHP_INT_MAX, PHP_INT_MAX ),
					'string PHP_INT_MAX' => array( (string) PHP_INT_MAX, PHP_INT_MAX ),
					'missing'            => array( null, 0 ),
					'empty string'       => array( '', 0 ),
					'int zero'           => array( 0, 0 ),
					'string zero'        => array( '0', 0 ),
					'int negative'       => array( -1, 0 ),
					'string negative'    => array( '-1', 0 ),
					'negative zero'      => array( '-0', 0 ),
					'plus-signed'        => array( '+5', 0 ),
					'spaced int'         => array( ' 5 ', 0 ),
					'leading zero 00'    => array( '00', 0 ),
					'leading zero 01'    => array( '01', 0 ),
					'leading zero 007'   => array( '007', 0 ),
					'bool true'          => array( true, 0 ),
					'bool false'         => array( false, 0 ),
					'float whole'        => array( 1.0, 0 ),
					'float fractional'   => array( 1.5, 0 ),
					'float string'       => array( '1.0', 0 ),
					'scientific string'  => array( '1e2', 0 ),
					'non-numeric'        => array( 'abc', 0 ),
					'array value'        => array( array( '1' ), 0 ),
					'PHP_INT_MAX + 1'    => array( '9223372036854775808', 0 ),
					'19 nines overflow'  => array( '9999999999999999999', 0 ),
				) as $label => [ $raw, $expected ] ) {
					$request = null === $raw ? array() : array( 'expected_source_revision' => $raw );
					self::assertSame( $expected, ReleaseSwitchWorkflowController::requested_revision( $request ), $label );
				}
			}
		);
	}

	public function test_settled_reconciles_canonical_revisions_and_rejects_malformed_or_overflowing_revisions_without_php_warnings(): void {
		$eligible        = new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE );
		$release_rev_4   = new ReleaseTrackingStatus( 'plugin', self::NATIVE_PLUGIN, PackageSource::RELEASE_ASSET->value, 4, '123456789', DeploymentPolicy::MANUAL->value, $eligible );
		$branch_rev_3    = new ReleaseTrackingStatus( 'plugin', self::NATIVE_PLUGIN, PackageSource::BRANCH->value, 3, '123456789', DeploymentPolicy::MANUAL->value, $eligible );
		$release_rev_max = new ReleaseTrackingStatus( 'plugin', self::NATIVE_PLUGIN, PackageSource::RELEASE_ASSET->value, PHP_INT_MAX, '123456789', DeploymentPolicy::MANUAL->value, $eligible );
		$branch_rev_max  = new ReleaseTrackingStatus( 'plugin', self::NATIVE_PLUGIN, PackageSource::BRANCH->value, PHP_INT_MAX, '123456789', DeploymentPolicy::MANUAL->value, $eligible );

		self::assert_no_php_warnings(
			static function () use ( $release_rev_4, $branch_rev_3, $release_rev_max, $branch_rev_max ): void {
				self::assertSame( array( 'release_enabled', true ), ReleaseTrackingOperations::settled( 'release_enabled', true, $release_rev_4, '3' ) );
				self::assertSame( array( 'switch_failed_unchanged', false ), ReleaseTrackingOperations::settled( 'switch_refused', false, $branch_rev_3, '3' ) );
				self::assertSame( array( 'release_enabled', true ), ReleaseTrackingOperations::settled( 'release_enabled', true, $release_rev_max, (string) ( PHP_INT_MAX - 1 ) ) );
				self::assertSame( array( 'switch_failed_unchanged', false ), ReleaseTrackingOperations::settled( 'switch_refused', false, $branch_rev_max, (string) PHP_INT_MAX ) );
				self::assertSame( array( 'switch_not_confirmed', false ), ReleaseTrackingOperations::settled( 'release_enabled', true, $release_rev_max, (string) PHP_INT_MAX ) );

				foreach ( array(
					'empty'             => '',
					'zero'              => '0',
					'leading zero 00'   => '00',
					'leading zero 01'   => '01',
					'leading zero 007'  => '007',
					'spaced int'        => ' 3 ',
					'plus-signed'       => '+3',
					'negative zero'     => '-0',
					'negative int'      => '-1',
					'float string'      => '3.0',
					'scientific string' => '1e2',
					'non-numeric'       => 'abc',
					'PHP_INT_MAX + 1'   => '9223372036854775808',
					'19 nines overflow' => '9999999999999999999',
				) as $label => $attempt_revision ) {
					self::assertSame(
						array( 'switch_not_confirmed', false ),
						ReleaseTrackingOperations::settled( 'release_enabled', true, $release_rev_4, $attempt_revision ),
						'release_enabled:' . $label
					);
					self::assertSame(
						array( 'switch_not_confirmed', false ),
						ReleaseTrackingOperations::settled( 'switch_refused', false, $branch_rev_3, $attempt_revision ),
						'switch_refused:' . $label
					);
				}
			}
		);
	}

	private static function assert_no_php_warnings( callable $callback ): void {
		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Assert overflowing revision strings emit zero PHP runtime warnings even without --fail-on-warning.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = $severity . ':' . $message;
				return true;
			}
		);
		try {
			$callback();
		} finally {
			restore_error_handler();
		}
		self::assertSame( array(), $warnings );
	}
}
