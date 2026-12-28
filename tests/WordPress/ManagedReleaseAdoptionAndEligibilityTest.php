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
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseAdoptionAndEligibilityTest extends ManagedReleaseRuntimeTestCase {

	#[DataProvider( 'release_adoption_cases' )]
	public function test_release_adoption_readiness(
		string $type,
		string $identifier,
		string $slug,
		string $header_file,
		bool|string $collision,
		bool $expected_ready
	): void {
		$package                   = $this->package( $type, $identifier, $slug, DeploymentPolicy::DISABLED );
		$providers                 = $this->release_metadata_registry(
			collision: is_string( $collision ) ? new \RuntimeException( $collision ) : $collision
		);
		[ $facade, $store, $lock ] = $this->build_facade( $type, $package, providers: $providers, with_update_uri: true );

		self::assertSame(
			$expected_ready,
			$facade->release_adoption_ready( $type, $package, new ManagedReleaseConfiguration( $slug, $header_file ) )
		);
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $store->transitions );
	}

	/** @return iterable<string, array{string, string, string, string, bool|string, bool}> */
	public static function release_adoption_cases(): iterable {
		yield 'unmanaged plugin' => array( 'plugin', 'example/example.php', 'example', 'example.php', false, true );
		yield 'unmanaged theme' => array( 'theme', 'example-theme', 'example-theme', 'style.css', false, true );
		yield 'provider native target collision' => array( 'plugin', 'example/example.php', 'example', 'example.php', true, false );
		yield 'native target probe unavailable' => array( 'plugin', 'example/example.php', 'example', 'example.php', 'native target query unavailable', false );
	}

	public function test_read_only_preflight_binds_target_revision_and_channel_without_mutation(): void {
		$plugin  = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$theme   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, repository_id: 'theme-preflight-repository' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$plugin ): Package {
				return $plugin;
			}
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $theme );
		$this->install_update_uri_fixture( 'plugin', 'example/example.php' );
		$this->install_update_uri_fixture( 'theme', 'example-theme' );
		$this->seed_update_transient( 'plugin', 'example/example.php' );
		$this->seed_update_transient( 'theme', 'example-theme' );
		$store       = new RuntimeReleaseStore();
		$lock        = new RuntimeUpdaterLock();
		$listings    = array();
		$inspections = array();
		$providers   = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( &$listings ): RepositoryReleaseCandidateList {
				$listings[] = array(
					'type'       => $type,
					'repository' => $repository,
					'channel'    => $channel,
				);
				$ids        = 'plugin' === $type ? array( '101', '102' ) : array( '201' );

				return new RepositoryReleaseCandidateList(
					array_map(
						static fn ( string $id ): RepositoryReleaseCandidate => new RepositoryReleaseCandidate(
							$id,
							'v2.0.0',
							'2.0.0',
							false,
							'2026-08-17T12:00:00Z',
							array( 'example.zip' )
						),
						$ids
					)
				);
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
		$facade      = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() ),
			$lock,
			$providers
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
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'prerelease' ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}

		$plugin = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET );
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'stable' ) );

		self::assertSame( array( 'plugin', 'theme' ), array_column( $listings, 'type' ) );
		self::assertSame( array( 'prerelease', 'stable' ), array_column( $listings, 'channel' ) );
		self::assertSame( array( '101', '102', '201' ), array_column( $inspections, 'releaseId' ) );
		self::assertSame( array( 'prerelease', 'prerelease', 'stable' ), array_column( $inspections, 'channel' ) );
		self::assertSame( array(), $store->transitions );
		$this->assert_recheck_not_requested( 'plugin', 'example/example.php' );
		$this->assert_recheck_not_requested( 'theme', 'example-theme' );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_enable_refuses_repository_already_owned_by_another_branch_package(): void {
		$root                      = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$nested                    = $this->package( 'plugin', 'other/other.php', 'other', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, subdirectory: 'packages/other' );
		$provider_calls            = 0;
		$providers                 = $this->release_metadata_registry(
			list_releases: static function () use ( &$provider_calls ): never {
				++$provider_calls;
				throw new \RuntimeException( 'Provider preflight must not run for a repository conflict.' );
			}
		);
		[ $facade, $store, $lock ] = $this->build_facade(
			'plugin',
			$root,
			providers: $providers,
			all_plugins: array(
				'example/example.php' => $root,
				'other/other.php'     => $nested,
			),
			with_update_uri: true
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

	#[DataProvider( 'unavailable_enable_cases' )]
	public function test_enable_treats_missing_repository_identity_and_guard_read_failure_as_unavailable(
		?string $provider_repository_id,
		bool $corrupt_guard_row
	): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH,
			provider_repository_id: $provider_repository_id
		);
		if ( $corrupt_guard_row ) {
			$this->repository_rows["plugin\0example/example.php"]->source = 'unknown';
		}
		[ $facade, $store, $lock ] = $this->build_facade( 'plugin', $package, with_update_uri: true );

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );
		self::assertSame( 'release_unavailable', $result->code() );
		if ( $corrupt_guard_row ) {
			self::assertSame( 'release_unavailable', $facade->status( 'plugin', 'example/example.php' )->failure_code() );
		}
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}

	/** @return iterable<string, array{?string, bool}> */
	public static function unavailable_enable_cases(): iterable {
		yield 'missing identity' => array( '', false );
		yield 'unavailable guard' => array( null, true );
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

	#[DataProvider( 'ran_updater_conflict_cases' )]
	public function test_facade_refuses_branch_package_already_managed_by_ran_updater(
		string $identifier,
		string $slug,
		bool $reserve_self_update,
		bool $provider_collision
	): void {
		$package                          = $this->package( 'plugin', $identifier, $slug, DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$providers                        = $this->release_metadata_registry( collision: $provider_collision );
		[ $facade, $store, , $registrar ] = $this->build_facade( 'plugin', $package, providers: $providers, with_update_uri: true );
		if ( $reserve_self_update ) {
			$registrar->reserve_core_self_update_target( $identifier );
		}

		$status = $facade->status( 'plugin', $identifier );
		$result = $facade->enable( 'plugin', $identifier, 1, 'stable' );

		self::assertSame( ReleaseTrackingEligibility::TARGET_ALREADY_USES_RAN_UPDATER, $status->eligibility()->code() );
		self::assertFalse( $status->eligible() );
		self::assertSame( 'target_already_uses_ran_updater', $result->code() );
		self::assertFalse( $result->successful() );
		self::assertCount( 0, $store->transitions );
	}

	/** @return iterable<string, array{string, string, bool, bool}> */
	public static function ran_updater_conflict_cases(): iterable {
		yield 'reserved by core self updater' => array( 'ran-booster/ran-booster.php', 'ran-booster', true, false );
		yield 'already registered by provider' => array( 'example/example.php', 'example', false, true );
	}

	public function test_failed_fresh_release_validation_leaves_source_state_unchanged(): void {
		$package            = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::AUTOMATIC, source: PackageSource::BRANCH );
		$providers          = $this->release_metadata_registry(
			inspect: static function (): RepositoryReleaseInspection {
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}
		);
		[ $facade, $store ] = $this->build_facade(
			'plugin',
			$package,
			providers: $providers,
			registrar_providers: $this->release_metadata_registry(),
			with_update_uri: true
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );

		self::assertFalse( $result->successful() );
		self::assertSame( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $result->code() );
		self::assertCount( 0, $store->transitions );
		self::assertSame( PackageSource::BRANCH, $package->get_source() );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $package->get_deployment_policy() );
	}

	#[DataProvider( 'nested_branch_cases' )]
	public function test_nested_branch_package_is_rejected_before_release_provider_work(
		string $type,
		string $identifier,
		string $slug,
		string $subdirectory,
		string $channel
	): void {
		$package            = $this->package( $type, $identifier, $slug, DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, subdirectory: $subdirectory );
		$list_calls         = 0;
		$providers          = $this->release_metadata_registry(
			list_releases: static function () use ( &$list_calls ): RepositoryReleaseCandidateList {
				++$list_calls;

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		[ $facade, $store ] = $this->build_facade( $type, $package, providers: $providers );

		$status = $facade->status( $type, $identifier );
		$result = $facade->enable( $type, $identifier, 1, $channel );

		self::assertSame( 'subdirectory_not_supported', $status->eligibility()->code() );
		self::assertSame( 'subdirectory_not_supported', $result->code() );
		self::assertSame( 0, $list_calls );
		self::assertSame( array(), $store->transitions );
	}

	/** @return iterable<string, array{string, string, string, string, string}> */
	public static function nested_branch_cases(): iterable {
		yield 'plugin stable' => array( 'plugin', 'example/example.php', 'example', 'packages/example', 'stable' );
		yield 'theme prerelease' => array( 'theme', 'example-theme', 'example-theme', 'themes/example', 'prerelease' );
	}

	public function test_legacy_nested_release_status_and_channel_changes_use_the_same_bounded_reason(): void {
		$package                   = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, subdirectory: 'packages/example' );
		[ $facade, $store, $lock ] = $this->build_facade(
			'plugin',
			$package,
			configurations: array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) ),
			with_update_uri: true
		);

		$status = $facade->status( 'plugin', 'example/example.php' );
		foreach ( array( 'stable', 'prerelease' ) as $channel ) {
			self::assertSame( 'subdirectory_not_supported', $facade->change_channel( 'plugin', 'example/example.php', 1, $channel )->code() );
		}

		self::assertSame( 'subdirectory_not_supported', $status->eligibility()->code() );
		self::assertSame( 'subdirectory_not_supported', $status->failure_code() );
		self::assertSame( array(), $store->channel_changes );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_a_paused_site_refuses_switching_to_branch_while_allowing_preview(): void {
		$previous_environment      = $GLOBALS['ran_booster_test_environment_type'] ?? null;
		$previous_home_url         = $GLOBALS['ran_booster_test_home_url'] ?? null;
		$previous_options          = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		$had_activity_options      = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$previous_activity_options = $GLOBALS['ran_booster_activity_options'] ?? null;
		$previous_wpdb             = $GLOBALS['wpdb'] ?? null;

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		$GLOBALS['ran_booster_storage_test_options']  = array();
		unset( $GLOBALS['ran_booster_activity_options'] );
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

		try {
			$package            = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
			[ $facade, $store ] = $this->build_facade(
				'plugin',
				$package,
				configurations: array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) ),
				with_update_uri: true
			);

			self::assertSame(
				array( 'source_paused', 'release_channel_changed', 'source_changed', 'release_channel_current' ),
				array(
					$facade->return_to_branch( 'plugin', 'example/example.php', 1 )->code(),
					$facade->change_channel( 'plugin', 'example/example.php', 1, 'prerelease' )->code(),
					$facade->enable( 'plugin', 'example/example.php', 1, 'prerelease' )->code(),
					$facade->change_channel( 'plugin', 'example/example.php', 1, 'stable' )->code(),
				)
			);
			// Only the branch switch refusal writes a source_paused line.
			self::assertSame(
				array( '[ran-booster] release operation refused {"event":"release_operation_refused","outcome_code":"source_paused"}' ),
				$this->captured_log_lines()
			);
			self::assertSame( array(), $store->transitions );
			self::assertSame( array( 'prerelease' ), array_column( $store->channel_changes, 'channel' ) );
		} finally {
			if ( null === $previous_environment ) {
				unset( $GLOBALS['ran_booster_test_environment_type'] );
			} else {
				$GLOBALS['ran_booster_test_environment_type'] = $previous_environment;
			}
			if ( null === $previous_home_url ) {
				unset( $GLOBALS['ran_booster_test_home_url'] );
			} else {
				$GLOBALS['ran_booster_test_home_url'] = $previous_home_url;
			}
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			} else {
				$GLOBALS['ran_booster_storage_test_options'] = $previous_options;
			}
			if ( $had_activity_options ) {
				$GLOBALS['ran_booster_activity_options'] = $previous_activity_options;
			} else {
				unset( $GLOBALS['ran_booster_activity_options'] );
			}
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the prior database handle after the paused-site policy check.
				$GLOBALS['wpdb'] = $previous_wpdb;
			}
		}
	}

	public function test_enable_forwards_allow_older_to_exact_install_only_when_explicitly_confirmed(): void {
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

	public function test_enable_refuses_disabled_policy_before_install(): void {
		$installs = 0;
		$disabled = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source: PackageSource::BRANCH );
		$this->seed_update_transient( 'plugin', 'example/example.php' );
		$this->stub_exact_install(
			static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			}
		);
		[ $facade ] = $this->build_facade( 'plugin', $disabled, all_plugins: array(), with_update_uri: true );

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );
		self::assertFalse( $result->successful() );
		self::assertSame( 'policy_disabled', $result->code() );
		self::assertSame( 0, $installs );
		self::assertSame( array(), $this->shutdown_rechecks() );
		$this->assert_recheck_not_requested( 'plugin', 'example/example.php' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enable_refuses_when_file_mods_are_disabled_by_site_configuration(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'DISALLOW_FILE_MODS', true );
		$installs = 0;
		$this->seed_update_transient( 'plugin', 'example/example.php' );
		[ $facade ] = $this->switch_facade(
			static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			}
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );
		self::assertFalse( $result->successful() );
		self::assertSame( 'policy_forced_off', $result->code() );
		self::assertSame( 0, $installs );
		self::assertSame( array(), $this->shutdown_rechecks() );
		$this->assert_recheck_not_requested( 'plugin', 'example/example.php' );
	}

	public function test_expected_update_uri_provider_request_failure_surfaces_provider_access_unavailable(): void {
		$package   = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$provider  = new class() implements RepositoryProvider, RepositoryReleaseSupport {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new \RuntimeException( 'Unused.' );
			}

			public function expected_update_uri( RepositoryReference $repository ): string {
				unset( $repository );
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_missing' ) );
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
		$providers = new ProviderRegistry( array( $provider ) );
		$providers->seal();
		[ $facade ] = $this->build_facade( 'plugin', $package, providers: $providers );

		$status = $facade->status( 'plugin', 'example/example.php' );
		self::assertSame( ReleaseTrackingEligibility::PROVIDER_ACCESS_UNAVAILABLE, $status->eligibility()->code() );
		self::assertSame( 'credential_missing', $status->eligibility()->provider_failure_reason() );
	}

	/**
	 * Build a single-package facade wired with matched registrar, store, and lock doubles.
	 *
	 * @param array<string, ManagedReleaseConfiguration> $configurations
	 * @param array<string, Package>|null                $all_plugins
	 * @return array{NativeReleaseTrackingFacade, RuntimeReleaseStore, RuntimeUpdaterLock, ManagedReleaseTargetRegistrar}
	 */
	private function build_facade(
		string $type,
		Package $package,
		?ProviderRegistry $providers = null,
		?ProviderRegistry $registrar_providers = null,
		array $configurations = array(),
		?array $all_plugins = null,
		bool $with_update_uri = false
	): array {
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		if ( 'plugin' === $type ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		} else {
			$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		}
		if ( null !== $all_plugins ) {
			$plugins->method( 'all_deployment_plugins' )->willReturn( $all_plugins );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
		}
		if ( $with_update_uri ) {
			$this->install_update_uri_fixture( $type, $package->get_identifier() );
		}
		$store       = new RuntimeReleaseStore( $configurations );
		$lock        = new RuntimeUpdaterLock();
		$providers ??= $this->release_metadata_registry();
		$registrar   = $this->registrar( $plugins, $themes, $store, $lock, $registrar_providers ?? $providers );
		$facade      = $this->facade( $plugins, $themes, $store, $registrar, $lock, $providers );

		return array( $facade, $store, $lock, $registrar );
	}
}
