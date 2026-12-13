<?php
/**
 * Focused headless tests for the split release-tracking read, mutation, and return-to-branch collaborators.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use RAN\AddOn\ReleaseTracking\ReleaseReturnToBranchService;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingMutationService;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingReadService;
use RAN\Deployment\DeploymentPolicy;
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
			$providers,
			new RepositorySourceGuard(),
			static fn (): bool => true,
			true,
			false,
			static fn ( $pkg ): array => array( $pkg->get_repository()->reference )
		);

		// First lookup fails with an anonymous rate limit; second lookup succeeds with an empty list.
		$first = $reader->list_candidates( 'plugin', $package, 4, 'stable' );
		self::assertNull( $first['candidates'] );
		self::assertSame( 'rate_limited', $first['failure']['provider_failure'] );
		self::assertSame( 'gh', $first['failure']['anonymous_rate_limit_provider'] );
		self::assertIsArray( $first['failure']['rate_limit'] );

		// Reset cooldown transient so the second lookup hits the provider directly.
		set_site_transient( 'ran_booster_anonymous_cooldown_gh', false, 0 );

		$second = $reader->list_candidates( 'plugin', $package, 4, 'stable' );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $second['candidates'] );
		self::assertSame( array(), $second['candidates']->candidates );
		self::assertNull( $second['failure']['provider_failure'] );
		self::assertNull( $second['failure']['anonymous_rate_limit_provider'] );
		self::assertNull( $second['failure']['rate_limit'] );

		// Stale source revision refuses cleanly without leaking prior state.
		$stale = $reader->list_candidates( 'plugin', $package, 3, 'stable' );
		self::assertNull( $stale['candidates'] );
		self::assertNull( $stale['failure']['provider_failure'] );
		self::assertNull( $stale['failure']['rate_limit'] );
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

		set_site_transient( 'ran_booster_anonymous_cooldown_gh', false, 0 );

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
			$providers,
			new RepositorySourceGuard(),
			static fn (): bool => true,
			true,
			false,
			static fn ( $pkg ): array => array( $pkg->get_repository()->reference )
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
			$providers,
			new RepositorySourceGuard(),
			static fn (): bool => true,
			true,
			false,
			static fn ( $pkg ): array => array( $pkg->get_repository()->reference )
		);

		$invalidated = array();
		$mutations   = new ReleaseTrackingMutationService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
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
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->release_metadata_registry();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			static fn (): bool => false,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true
		);

		self::assertSame( 'failed', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );
	}

	public function test_return_service_refuses_stale_revisions_and_maps_closed_failure_codes(): void {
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
			$providers,
			new RepositorySourceGuard(),
			static fn (): bool => true,
			true,
			false,
			static fn ( $pkg ): array => array( $pkg->get_repository()->reference )
		);

		$return_service = new ReleaseReturnToBranchService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			new WordPressCorePackageExecutor(),
			sys_get_temp_dir() . '/ran-booster-nonexistent.maintenance',
			$reader,
			static fn ( $pkg ): array => array( $pkg->get_repository()->reference ),
			static function (): void {},
			true,
			static fn (): ?string => null,
			static fn (): bool => false,
			static fn (): array => array()
		);

		$stale_preview = $return_service->preview( 'plugin', 'example/example.php', 4, $package, 'main' );
		self::assertFalse( $stale_preview['successful'] );
		self::assertSame( 'source_changed', $stale_preview['code'] );

		$bad_branch = $return_service->lookup_branch( 'plugin', 'example/example.php', 5, $package, 'ghp_' . str_repeat( 'a', 36 ) );
		self::assertFalse( $bad_branch['successful'] );
		self::assertSame( 'invalid_branch', $bad_branch['code'] );

		$paused = ReleaseReturnToBranchService::failure_result( 'source_paused' );
		self::assertFalse( $paused->successful() );
		self::assertSame( 'source_paused', $paused->code() );

		$uncertain = ReleaseReturnToBranchService::failure_result( 'management_state_uncertain' );
		self::assertFalse( $uncertain->successful() );
		self::assertSame( 'management_state_uncertain', $uncertain->code() );
	}
}
