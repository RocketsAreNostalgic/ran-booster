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
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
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
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance',
			static fn (): bool => true,
			false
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
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true
		);
		$nonce     = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 4, 'stable' );

		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 4, 'stable', $nonce ) );
		self::assertSame( 'rate_limited', $facade->lookup_provider_failure() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		self::assertNotNull( $facade->lookup_rate_limit() );

		$empty = $facade->list_candidates( 'plugin', 'example/example.php', 4, 'stable', $nonce );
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
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance',
			static fn (): bool => true,
			false
		);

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
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance',
			static fn (): bool => true,
			false
		);

		$invalidated = array();
		$mutations   = new ReleaseTrackingMutationService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			new WordPressCorePackageExecutor(),
			$reader,
			static fn (): mixed => null,
			static function ( string $type, string $identifier ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			},
			null,
			false,
			static fn (): string => 'unsupported',
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance'
		);

		$noop = $mutations->change_channel( 'plugin', 'example/example.php', 3, 'stable', $package, 42 );
		self::assertTrue( $noop->successful() );
		self::assertSame( 'release_channel_current', $noop->code() );
		self::assertSame( array(), $invalidated );

		$changed = $mutations->change_channel( 'plugin', 'example/example.php', 3, 'prerelease', $package, 42 );
		self::assertTrue( $changed->successful() );
		self::assertSame( 'release_channel_changed', $changed->code() );
		self::assertCount( 1, $store->channel_changes );
		self::assertSame( 'prerelease', $store->channel_changes[0]['channel'] );
		self::assertSame( 42, $store->channel_changes[0]['user_id'] );
		self::assertSame( array( array( 'plugin', 'example/example.php' ) ), $invalidated );
	}

	public function test_facade_set_deployment_policy_manual_enforces_can_manage_defense_in_depth(): void {
		$denied_package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source: PackageSource::RELEASE_ASSET, source_revision: 3 );
		$denied_plugins = $this->createMock( PluginRepository::class );
		$denied_plugins->method( 'booster_plugin_from_file' )->willReturn( $denied_package );
		$denied_plugins->expects( self::never() )->method( 'set_plugin_deployment_policies' );
		$themes        = $this->createStub( ThemeRepository::class );
		$store         = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$denied_lock   = new RuntimeUpdaterLock();
		$providers     = $this->release_metadata_registry(
			target_factory: static function ( mixed ...$options ): object {
				unset( $options );

				return new RuntimeUpdaterFacade();
			}
		);
		$denied_reg    = $this->registrar( $denied_plugins, $themes, $store, $denied_lock, $providers );
		$denied_facade = $this->facade(
			$denied_plugins,
			$themes,
			$store,
			$denied_reg,
			$denied_lock,
			$providers,
			static fn (): bool => false,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function (): void {}
		);

		self::assertSame( 'failed', $denied_facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertSame( 0, $denied_lock->acquires );

		// Identical setup with $can_manage => true transitions the policy to Manual and acquires the lock once.
		$allowed_package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source: PackageSource::RELEASE_ASSET, source_revision: 3 );
		$allowed_plugins = $this->createMock( PluginRepository::class );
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
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function (): void {}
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
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance',
			static fn (): bool => true,
			false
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
}
