<?php
/**
 * Runtime integration tests for release adoption readiness, repository conflict guards, nested/reserved refusals, and enable policy/file-mods gates.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;

final class ManagedReleaseAdoptionAndEligibilityTest extends ManagedReleaseRuntimeTestCase {

	#[DataProvider( 'release_adoption_targets' )]
	public function test_release_adoption_readiness_accepts_unmanaged_plugin_and_theme_targets( string $type, string $identifier, ManagedReleaseConfiguration $configuration ): void {
		$package = $this->package( $type, $identifier, 'plugin' === $type ? 'example' : 'example-theme', DeploymentPolicy::DISABLED );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->release_metadata_registry();
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			metadata_eligible: static fn (): bool => true
		);

		self::assertTrue( $facade->release_adoption_ready( $type, $package, $configuration ) );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $store->transitions );
	}

	/** @return iterable<string, array{string,string,ManagedReleaseConfiguration}> */
	public static function release_adoption_targets(): iterable {
		yield 'plugin' => array( 'plugin', 'example/example.php', new ManagedReleaseConfiguration( 'example', 'example.php' ) );
		yield 'theme' => array( 'theme', 'example-theme', new ManagedReleaseConfiguration( 'example-theme', 'style.css' ) );
	}

	public function test_release_adoption_readiness_refuses_a_provider_native_target_collision(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->release_metadata_registry( collision: true );
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			metadata_eligible: static fn (): bool => true
		);

		self::assertFalse( $facade->release_adoption_ready( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $store->transitions );
	}

	public function test_release_adoption_readiness_fails_closed_when_the_native_target_probe_is_unavailable(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->release_metadata_registry( collision: new \RuntimeException( 'native target query unavailable' ) );
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			metadata_eligible: static fn (): bool => true
		);

		self::assertFalse( $facade->release_adoption_ready( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $store->transitions );
	}

	public function test_read_only_preflight_binds_target_revision_and_channel_without_mutation(): void {
		$plugin  = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$theme   = $this->package(
			'theme',
			'example-theme',
			'example-theme',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH,
			repository_id: 'theme-preflight-repository'
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$plugin ) {
				return $plugin;
			}
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $theme );
		$store         = new RuntimeReleaseStore();
		$lock          = new RuntimeUpdaterLock();
		$listings      = array();
		$inspections   = array();
		$invalidations = array();
		$allowed       = true;
		$providers     = $this->release_metadata_registry(
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( &$listings ): RepositoryReleaseCandidateList {
				$listings[] = compact( 'type', 'repository', 'channel' );
				$ids        = 'plugin' === $type ? array( '101', '102' ) : array( '201' );

				$candidates = array_map(
					static fn ( string $id ): RepositoryReleaseCandidate => new RepositoryReleaseCandidate(
						$id,
						'v2.0.0',
						'2.0.0',
						false,
						'2026-08-17T12:00:00Z',
						array( 'example.zip' )
					),
					$ids
				);
				return new RepositoryReleaseCandidateList( $candidates );
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( &$inspections ): RepositoryReleaseInspection {
				$inspections[] = array(
					'type'       => $type,
					'repository' => $repository,
					'releaseId'  => $release_id,
					'tag'        => $tag,
					'channel'    => $channel,
				);
				if ( '101' === $release_id ) {
					throw RepositoryReleaseRejected::for_reason( 'release_incompatible' );
				}

				return new RepositoryReleaseInspection(
					$release_id,
					$tag,
					'2.0.0',
					str_repeat( 'a', 40 ),
					'plugin' === $type ? 'example' : 'example-theme',
					'plugin' === $type ? 'example.php' : 'style.css',
					'v2:' . str_repeat( 'b', 64 )
				);
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar(
				$plugins,
				$themes,
				$store,
				$lock,
				$this->release_metadata_registry()
			),
			$lock,
			$providers,
			static function () use ( &$allowed ): bool {
				return $allowed;
			},
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type ) use ( &$invalidations ): void {
				$invalidations[] = $type;
			}
		);

		$plugin_nonce = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'prerelease' );
		$theme_nonce  = $facade->nonce_action( 'preflight', 'theme', 'example-theme', 1, 'stable' );
		self::assertSame( 'ran-booster-release-tracking-preflight-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111-prerelease', $plugin_nonce );
		self::assertNotSame( $plugin_nonce, $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' ) );
		self::assertNotSame( $plugin_nonce, $theme_nonce );
		self::assertTrue( $facade->preflight( 'plugin', 'example/example.php', 1, 'prerelease' )?->ready() );
		self::assertTrue( $facade->preflight( 'theme', 'example-theme', 1, 'stable' )?->ready() );

		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 2, 'stable' ) );
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'preview' ) );
		$allowed = false;
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'prerelease' ) );
		$allowed = true;

		$plugin = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::RELEASE_ASSET
		);
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'stable' ) );

		self::assertSame( array( 'plugin', 'theme' ), array_column( $listings, 'type' ) );
		self::assertSame( array( 'prerelease', 'stable' ), array_column( $listings, 'channel' ) );
		self::assertSame( array( '101', '102', '201' ), array_column( $inspections, 'releaseId' ) );
		self::assertSame( array( 'prerelease', 'prerelease', 'stable' ), array_column( $inspections, 'channel' ) );
		self::assertSame( array(), $store->transitions );
		self::assertSame( array(), $invalidations );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_enable_refuses_arepository_already_owned_by_another_branch_package(): void {
		$root    = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$nested  = $this->package(
			'plugin',
			'other/other.php',
			'other',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH,
			subdirectory: 'packages/other'
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $root );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'example/example.php' => $root,
				'other/other.php'     => $nested,
			)
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store          = new RuntimeReleaseStore();
		$lock           = new RuntimeUpdaterLock();
		$provider_calls = 0;
		$providers      = $this->release_metadata_registry(
			list_releases: static function () use ( &$provider_calls ): never {
				++$provider_calls;
				throw new \RuntimeException( 'Provider preflight must not run for a repository conflict.' );
			}
		);
		$facade         = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );
		$status = $facade->status( 'plugin', 'example/example.php' );

		self::assertFalse( $result->successful() );
		self::assertSame( 'release_repository_conflict', $result->code() );
		self::assertSame( 'release_repository_conflict', $status->failure_code() );
		self::assertSame( 0, $provider_calls );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( PackageSource::BRANCH, $root->get_source() );
		self::assertSame( 1, $root->get_source_revision() );
	}

	public function test_enable_treats_missing_repository_identity_and_guard_read_failure_as_unavailable(): void {
		foreach ( array( 'missing identity', 'unavailable guard' ) as $case ) {
			$package = $this->package(
				'plugin',
				'example/example.php',
				'example',
				DeploymentPolicy::MANUAL,
				source: PackageSource::BRANCH,
				provider_repository_id: 'missing identity' === $case ? '' : null
			);
			if ( 'unavailable guard' === $case ) {
				$this->repository_rows["plugin\0example/example.php"]->source = 'unknown';
			}
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$themes = $this->createStub( ThemeRepository::class );
			$store  = new RuntimeReleaseStore();
			$lock   = new RuntimeUpdaterLock();
			$facade = $this->facade(
				$plugins,
				$themes,
				$store,
				$this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() ),
				$lock,
				$this->release_metadata_registry(),
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true
			);

			$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );
			self::assertSame( 'release_unavailable', $result->code(), $case );
			if ( 'unavailable guard' === $case ) {
				self::assertSame( 'release_unavailable', $facade->status( 'plugin', 'example/example.php' )->failure_code(), $case );
			}
			self::assertSame( array(), $store->transitions, $case );
			self::assertSame( 0, $lock->acquires, $case );
		}
	}

	public function test_switch_download_is_refused_when_a_repository_conflict_appears_after_admission(): void {
		$branch        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		[ $registrar ] = $this->native_plugin_registrar( $branch );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );
		$this->repository_rows["plugin\0other/other.php"] = (object) array(
			'type'                   => '1',
			'package'                => 'other/other.php',
			'source'                 => PackageSource::BRANCH->value,
			'provider'               => 'gh',
			'provider_repository_id' => '123456789',
		);

		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	public function test_facade_refuses_branch_package_reserved_by_core_self_updater(): void {
		$identifier = 'ran-booster/ran-booster.php';
		$package    = $this->package(
			'plugin',
			$identifier,
			'ran-booster',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$plugins    = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry();
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$providers
		);
		$registrar->reserve_core_self_update_target( $identifier );
		$expected_action = 'ran-booster-release-tracking-enable-plugin-' . $identifier . '-1-gh:123456789:11111111-1111-4111-8111-111111111111';
		$facade          = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'plugin', $identifier );
		$result = $facade->enable( 'plugin', $identifier, 1, 'stable' );

		self::assertSame( ReleaseTrackingEligibility::TARGET_ALREADY_USES_RAN_UPDATER, $status->eligibility()->code() );
		self::assertFalse( $status->eligible() );
		self::assertSame( 'target_already_uses_ran_updater', $result->code() );
		self::assertFalse( $result->successful() );
		self::assertCount( 0, $store->transitions );
	}

	public function test_facade_refuses_branch_package_already_registered_by_the_ranupdater(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes          = $this->createStub( ThemeRepository::class );
		$store           = new RuntimeReleaseStore();
		$registrar       = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry( collision: true )
		);
		$expected_action = 'ran-booster-release-tracking-enable-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111';
		$facade          = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry( collision: true ),
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'plugin', 'example/example.php' );
		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );

		self::assertSame( ReleaseTrackingEligibility::TARGET_ALREADY_USES_RAN_UPDATER, $status->eligibility()->code() );
		self::assertFalse( $status->eligible() );
		self::assertSame( 'target_already_uses_ran_updater', $result->code() );
		self::assertFalse( $result->successful() );
		self::assertCount( 0, $store->transitions );
	}

	public function test_failed_fresh_release_validation_leaves_source_state_unchanged(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::AUTOMATIC,
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store     = new RuntimeReleaseStore();
		$registrar = $this->registrar(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$facade    = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				inspect: static function (): RepositoryReleaseInspection {
					throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
				}
			),
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );

		self::assertFalse( $result->successful() );
		self::assertSame( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $result->code() );
		self::assertCount( 0, $store->transitions );
		self::assertSame( PackageSource::BRANCH, $package->get_source() );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $package->get_deployment_policy() );
	}

	public function test_nested_branch_plugin_is_rejected_before_release_provider_work(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH,
			subdirectory: 'packages/example'
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes     = $this->createStub( ThemeRepository::class );
		$store      = new RuntimeReleaseStore();
		$list_calls = 0;
		$providers  = $this->release_metadata_registry(
			list_releases: static function () use ( &$list_calls ): RepositoryReleaseCandidateList {
				++$list_calls;

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		$facade     = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $providers ),
			new RuntimeUpdaterLock(),
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'plugin', 'example/example.php' );
		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );

		self::assertSame( 'subdirectory_not_supported', $status->eligibility()->code() );
		self::assertSame( 'subdirectory_not_supported', $result->code() );
		self::assertSame( 0, $list_calls );
		self::assertSame( array(), $store->transitions );
	}

	public function test_nested_branch_theme_is_rejected_for_prerelease_before_release_provider_work(): void {
		$package = $this->package(
			'theme',
			'example-theme',
			'example-theme',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH,
			subdirectory: 'themes/example'
		);
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$store      = new RuntimeReleaseStore();
		$list_calls = 0;
		$providers  = $this->release_metadata_registry(
			list_releases: static function () use ( &$list_calls ): RepositoryReleaseCandidateList {
				++$list_calls;

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		$facade     = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $providers ),
			new RuntimeUpdaterLock(),
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'theme', 'example-theme' );
		$result = $facade->enable( 'theme', 'example-theme', 1, 'prerelease' );

		self::assertSame( 'subdirectory_not_supported', $status->eligibility()->code() );
		self::assertSame( 'subdirectory_not_supported', $result->code() );
		self::assertSame( 0, $list_calls );
		self::assertSame( array(), $store->transitions );
	}

	public function test_legacy_nested_release_status_and_channel_changes_use_the_same_bounded_reason(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			subdirectory: 'packages/example'
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->release_metadata_registry();
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'plugin', 'example/example.php' );
		foreach ( array( 'stable', 'prerelease' ) as $channel ) {
			$result = $facade->change_channel( 'plugin', 'example/example.php', 1, $channel );
			self::assertSame( 'subdirectory_not_supported', $result->code() );
		}

		self::assertSame( 'subdirectory_not_supported', $status->eligibility()->code() );
		self::assertSame( 'subdirectory_not_supported', $status->failure_code() );
		self::assertSame( array(), $store->channel_changes );
		self::assertSame( 0, $lock->acquires );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_paused_site_refuses_switching_to_branch_while_allowing_preview(): void {
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		$GLOBALS['ran_booster_storage_test_options']  = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Fresh policy reads inspect this controlled options table.
		$GLOBALS['wpdb'] = new class() {
			public string $options = 'wp_options';

			public function prepare( string $query ): string {
				return $query;
			}

			public function get_var(): null {
				return null;
			}
		};
		$package         = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		$plugins         = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->release_metadata_registry();
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$directory = sys_get_temp_dir() . '/ran-booster-paused-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/capture.json', static fn (): int => strtotime( '2026-11-19T12:00:00Z' ) );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			self::assertSame(
				array( 'source_paused', 'release_channel_changed', 'source_changed', 'release_channel_current' ),
				array(
					$facade->return_to_branch( 'plugin', 'example/example.php', 1 )->code(),
					$facade->change_channel( 'plugin', 'example/example.php', 1, 'prerelease' )->code(),
					$facade->enable( 'plugin', 'example/example.php', 1, 'prerelease' )->code(),
					$facade->change_channel( 'plugin', 'example/example.php', 1, 'stable' )->code(),
				)
			);
			$entries = array_column( $capture->snapshot()['entries'], 'line' );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $path );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
		// Only the branch switch refusal writes a source_paused line.
		self::assertSame( array( '[ran-booster] release operation refused {"event":"release_operation_refused","outcome_code":"source_paused"}' ), $entries );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enable_forwards_allow_older_to_exact_install_only_when_explicitly_confirmed(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => array(
				'status'               => 'refused',
				'code'                 => 'release_older',
				'finalization_pending' => false,
			),
		);
		[ $facade ]                             = $this->switch_facade( null );

		$refused = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );
		self::assertFalse( $refused->successful() );
		self::assertSame( 'release_older', $refused->code() );
		self::assertSame( array(), $this->shutdown_rechecks() );
		$GLOBALS['ran_booster_runtime_actions'] = array();

		// Mismatched older identity or tag fails closed before admission or updater offer.
		[ $mismatched_facade ] = $this->switch_facade( null );
		$mismatched            = $mismatched_facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'wrong-id', 'v2.0.0' );
		self::assertFalse( $mismatched->successful() );
		self::assertSame( 'release_older', $mismatched->code() );
		self::assertSame( array(), $this->shutdown_rechecks() );
		$GLOBALS['ran_booster_runtime_actions'] = array();

		$GLOBALS['ran_booster_read_only_check']['answer'] = array(
			'status'               => 'refused',
			'code'                 => 'candidate_not_eligible',
			'finalization_pending' => false,
		);

		[ $confirmed_facade ] = $this->switch_facade( null );
		$allowed              = $confirmed_facade->enable( 'plugin', 'example/example.php', 1, 'stable', '101', 'v2.0.0' );
		self::assertFalse( $allowed->successful() );

		self::assertSame(
			array(
				array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', 'example/example.php', '101', 'v2.0.0', '2.0.0', false, null ),
				array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', 'example/example.php', '101', 'v2.0.0', '2.0.0', true, null ),
			),
			$GLOBALS['ran_booster_read_only_check']['calls']
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enable_refuses_disabled_policy_before_install(): void {
		$installs      = 0;
		$invalidated   = array();
		$disabled      = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source: PackageSource::BRANCH );
		$disabled_repo = $this->createStub( PluginRepository::class );
		$disabled_repo->method( 'booster_plugin_from_file' )->willReturn( $disabled );
		$disabled_repo->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes          = $this->createStub( ThemeRepository::class );
		$store           = new RuntimeReleaseStore();
		$providers       = $this->release_metadata_registry();
		$registrar       = $this->registrar( $disabled_repo, $themes, $store, new RuntimeUpdaterLock(), $providers );
		$disabled_facade = $this->facade(
			$disabled_repo,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type ) use ( &$invalidated ): void {
				$invalidated[] = $type;
			},
			switch_install: static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			}
		);
		$disabled_result = $disabled_facade->enable( 'plugin', 'example/example.php', 1, 'stable' );
		self::assertFalse( $disabled_result->successful() );
		self::assertSame( 'policy_disabled', $disabled_result->code() );
		self::assertSame( 0, $installs );
		self::assertSame( array(), $this->shutdown_rechecks() );
		self::assertSame( array(), $invalidated );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enable_refuses_when_file_mods_are_disabled_by_site_configuration(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'DISALLOW_FILE_MODS', true );
		$installs    = 0;
		$invalidated = array();
		[ $facade ]  = $this->switch_facade(
			static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			},
			invalidate_native: static function ( string $type ) use ( &$invalidated ): void {
				$invalidated[] = $type;
			}
		);
		$result      = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );
		self::assertFalse( $result->successful() );
		self::assertSame( 'policy_forced_off', $result->code() );
		self::assertSame( 0, $installs );
		self::assertSame( array(), $this->shutdown_rechecks() );
		self::assertSame( array(), $invalidated );
	}

	public function test_expected_update_uri_provider_request_failure_surfaces_provider_access_unavailable(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$provider  = new class() implements \RAN\RepositoryProvider\RepositoryProvider, \RAN\RepositoryProvider\RepositoryReleaseSupport {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
				return new \RAN\RepositoryProvider\ProviderMetadata(
					\RAN\RepositoryProvider\ProviderCode::parse( 'gh' ),
					'GitHub',
					'https://github.com/',
					'Owner'
				);
			}

			public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
				return new \RAN\RepositoryProvider\RepositoryDescriptor(
					\RAN\RepositoryProvider\ProviderCode::parse( 'gh' ),
					$request->locator,
					'example',
					'123456789',
					false,
					'main',
					$request->credential_id
				);
			}

			public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
				unset( $request );
				throw new \RuntimeException( 'Unused.' );
			}

			public function expected_update_uri( RepositoryReference $repository ): string {
				unset( $repository );
				throw new \RAN\RepositoryProvider\ProviderRequestFailed(
					new \RAN\RepositoryProvider\ProviderFailure( 'credential_missing' )
				);
			}

			public function release_details_url( RepositoryReference $repository, string $tag ): string {
				unset( $repository, $tag );
				return 'https://github.com/owner/repo/releases';
			}

			public function list_releases( RepositoryReference $repository, array $conditional = array(), bool $asset_binding = false ): array {
				unset( $repository, $conditional, $asset_binding );
				return array( 'candidates' => array() );
			}

			public function resolve_release( RepositoryReference $repository, string $release_identity, ?string $expected_tag = null ): array {
				unset( $repository, $release_identity, $expected_tag );
				throw new \RuntimeException( 'Unused.' );
			}
		};
		$providers = new \RAN\RepositoryProvider\ProviderRegistry( array( $provider ) );
		$providers->seal();
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'plugin', 'example/example.php' );
		self::assertSame( ReleaseTrackingEligibility::PROVIDER_ACCESS_UNAVAILABLE, $status->eligibility()->code() );
		self::assertSame( 'credential_missing', $status->eligibility()->provider_failure_reason() );
	}
}
