<?php
/**
 * Runtime integration tests for release adoption readiness, repository conflict guards, nested/reserved refusals, and enable policy/file-mods gates.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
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
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseAdoptionAndEligibilityTest extends ManagedReleaseRuntimeTestCase {

	#[TestWith( array( 'plugin', 'example/example.php', 'example', 'example.php', false, true ), 'unmanaged plugin' )]
	#[TestWith( array( 'theme', 'example-theme', 'example-theme', 'style.css', false, true ), 'unmanaged theme' )]
	#[TestWith( array( 'plugin', 'example/example.php', 'example', 'example.php', true, false ), 'provider native target collision' )]
	#[TestWith( array( 'plugin', 'example/example.php', 'example', 'example.php', 'native target query unavailable', false ), 'native target probe unavailable' )]
	public function test_release_adoption_readiness( string $type, string $identifier, string $slug, string $header_file, bool|string $collision, bool $expected_ready ): void {
		$package                   = $this->package( $type, $identifier, $slug, DeploymentPolicy::DISABLED );
		$providers                 = $this->release_metadata_registry( collision: is_string( $collision ) ? new \RuntimeException( $collision ) : $collision );
		[ $facade, $store, $lock ] = $this->package_facade( $type, $package, providers: $providers, with_update_uri: true );

		self::assertSame( array( $expected_ready, 0, array() ), array( $facade->release_adoption_ready( $type, $package, self::release_config( $slug, $header_file ) ), $lock->acquires, $store->transitions ) );
	}

	public function test_read_only_preflight_binds_target_revision_and_channel_without_mutation(): void {
		$plugin  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$theme   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, repository_id: 'theme-preflight-repository' );
		$plugins = $this->stub_plugins(
			single: static function () use ( &$plugin ): Package {
				return $plugin;
			}
		);
		$themes  = $this->stub_themes( single: $theme );
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$this->install_update_uri_fixture( 'theme', 'example-theme' );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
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
				return new RepositoryReleaseCandidateList( array_map( static fn ( string $id ) => self::candidate( $id ), 'plugin' === $type ? array( '101', '102' ) : array( '201' ) ) );
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( &$inspections ): RepositoryReleaseInspection {
				$inspections[] = array(
					'type'       => $type,
					'repository' => $repository,
					'releaseId'  => $release_id,
					'tag'        => $tag,
					'channel'    => $channel,
				);
				return '101' === $release_id
					? throw RepositoryReleaseRejected::for_reason( 'release_incompatible' )
					: self::inspection( $release_id, $tag, '2.0.0', 'plugin' === $type ? 'example' : 'example-theme', 'plugin' === $type ? 'example.php' : 'style.css' );
			}
		);
		$facade      = $this->build_facade( $plugins, $themes, $store, $providers, $lock, $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() ) );

		$plugin_nonce = $facade->nonce_action( 'preflight', 'plugin', self::NATIVE_PLUGIN, 1, 'prerelease' );
		$theme_nonce  = $facade->nonce_action( 'preflight', 'theme', 'example-theme', 1, 'stable' );
		self::assertSame( 'ran-booster-release-tracking-preflight-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111-prerelease', $plugin_nonce );
		self::assertNotSame( $plugin_nonce, $facade->nonce_action( 'preflight', 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
		self::assertNotSame( $plugin_nonce, $theme_nonce );
		self::assertTrue( $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'prerelease' )?->ready() );
		self::assertTrue( $facade->preflight( 'theme', 'example-theme', 1, 'stable' )?->ready() );

		self::assertNull( $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 2, 'stable' ) );
		self::assertNull( $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'preview' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			self::assertNull( $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'prerelease' ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}

		$plugin = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET );
		self::assertNull( $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );

		self::assertSame( array( array( 'plugin', 'theme' ), array( 'prerelease', 'stable' ), array( '101', '102', '201' ), array( 'prerelease', 'prerelease', 'stable' ), array(), 0 ), array( array_column( $listings, 'type' ), array_column( $listings, 'channel' ), array_column( $inspections, 'releaseId' ), array_column( $inspections, 'channel' ), $store->transitions, $lock->acquires ) );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
		$this->assert_recheck_not_requested( 'theme', 'example-theme' );
	}

	public function test_enable_and_switch_download_refuse_repository_conflict_and_unavailable_guard_state(): void {
		// 1. Repository already owned by another branch package refuses before provider work.
		$root                      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$nested                    = $this->package( 'plugin', 'other/other.php', 'other', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, subdirectory: 'packages/other' );
		$provider_calls            = 0;
		$providers                 = $this->release_metadata_registry(
			list_releases: static function () use ( &$provider_calls ): never {
				++$provider_calls;
				throw new \RuntimeException( 'Provider preflight must not run for a repository conflict.' );
			}
		);
		[ $facade, $store, $lock ] = $this->package_facade(
			'plugin',
			$root,
			providers: $providers,
			all_plugins: array(
				self::NATIVE_PLUGIN => $root,
				'other/other.php'   => $nested,
			),
			with_update_uri: true
		);
		self::assert_refused( $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), 'release_repository_conflict' );
		self::assertSame( array( 'release_repository_conflict', 0, array(), 0, PackageSource::BRANCH, 1 ), array( $facade->status( 'plugin', self::NATIVE_PLUGIN )->failure_code(), $provider_calls, $store->transitions, $lock->acquires, $root->get_source(), $root->get_source_revision() ) );

		// 2. Switch download is refused if a repository conflict appears after admission.
		$this->reset_scenario_state();
		$branch        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		[ $registrar ] = $this->native_plugin_registrar( $branch );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, self::release_config(), 7 ) );
		$this->repository_rows["plugin\0other/other.php"] = (object) array(
			'type'                   => '1',
			'package'                => 'other/other.php',
			'source'                 => PackageSource::BRANCH->value,
			'provider'               => 'gh',
			'provider_repository_id' => '123456789',
		);
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	#[TestWith( array( '', false ), 'missing identity' )]
	#[TestWith( array( null, true ), 'unavailable guard' )]
	public function test_enable_treats_missing_repository_identity_and_guard_read_failure_as_unavailable( ?string $provider_repository_id, bool $corrupt_guard_row ): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, provider_repository_id: $provider_repository_id );
		if ( $corrupt_guard_row ) {
			$this->repository_rows[ "plugin\0" . self::NATIVE_PLUGIN ]->source = 'unknown';
		}
		[ $facade, $store, $lock ] = $this->package_facade( 'plugin', $package, with_update_uri: true );

		$result = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertSame( array( 'release_unavailable', '', array(), 0 ), array( $result->code(), $result->reason(), $store->transitions, $lock->acquires ) );
		if ( $corrupt_guard_row ) {
			self::assertSame( 'release_unavailable', $facade->status( 'plugin', self::NATIVE_PLUGIN )->failure_code() );
		}
	}

	#[TestWith( array( 'ran-booster/ran-booster.php', 'ran-booster', true, false ), 'reserved by core self updater' )]
	#[TestWith( array( 'example/example.php', 'example', false, true ), 'already registered by provider' )]
	public function test_facade_refuses_branch_package_already_managed_by_ran_updater( string $identifier, string $slug, bool $reserve_self_update, bool $provider_collision ): void {
		$package                          = $this->package( 'plugin', $identifier, $slug, DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		[ $facade, $store, , $registrar ] = $this->package_facade( 'plugin', $package, providers: $this->release_metadata_registry( collision: $provider_collision ), with_update_uri: true );
		if ( $reserve_self_update ) {
			$registrar->reserve_core_self_update_target( $identifier );
		}

		$status = $facade->status( 'plugin', $identifier );
		$result = $facade->enable( 'plugin', $identifier, 1, 'stable' );
		self::assertSame( array( ReleaseTrackingEligibility::TARGET_ALREADY_USES_RAN_UPDATER, false, false, 'target_already_uses_ran_updater', array() ), array( $status->eligibility()->code(), $status->eligible(), $result->successful(), $result->code(), $store->transitions ) );
	}

	public function test_failed_fresh_release_validation_and_nested_packages_leave_source_state_unchanged(): void {
		$package            = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC, source: PackageSource::BRANCH );
		$providers          = $this->release_metadata_registry( inspect: static fn (): never => throw RepositoryReleaseRejected::for_reason( 'release_invalid' ) );
		[ $facade, $store ] = $this->package_facade( 'plugin', $package, providers: $providers, registrar_providers: $this->release_metadata_registry(), with_update_uri: true );
		self::assert_refused( $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS );
		self::assertSame( array( array(), PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ), array( $store->transitions, $package->get_source(), $package->get_deployment_policy() ) );

		foreach ( array( array( 'plugin', self::NATIVE_PLUGIN, 'example', 'packages/example', 'stable' ), array( 'theme', 'example-theme', 'example-theme', 'themes/example', 'prerelease' ) ) as [ $type, $id, $slug, $subdir, $channel ] ) {
			$this->reset_scenario_state();
			$nested                           = $this->package( $type, $id, $slug, DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, subdirectory: $subdir );
			$list_calls                       = 0;
			$reg                              = $this->release_metadata_registry(
				list_releases: static function () use ( &$list_calls ): RepositoryReleaseCandidateList {
					++$list_calls;
					return self::candidate_list();
				}
			);
			[ $nested_facade, $nested_store ] = $this->package_facade( $type, $nested, providers: $reg );
			self::assertSame( array( 'subdirectory_not_supported', 'subdirectory_not_supported', 0, array() ), array( $nested_facade->status( $type, $id )->eligibility()->code(), $nested_facade->enable( $type, $id, 1, $channel )->code(), $list_calls, $nested_store->transitions ), $type );
		}

		// Legacy nested release status and channel changes share the bounded subdirectory_not_supported reason.
		$this->reset_scenario_state();
		$legacy                    = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, subdirectory: 'packages/example' );
		[ $facade, $store, $lock ] = $this->package_facade( 'plugin', $legacy, configurations: array( "plugin\0" . self::NATIVE_PLUGIN => self::release_config() ), with_update_uri: true );
		$status                    = $facade->status( 'plugin', self::NATIVE_PLUGIN );
		foreach ( array( 'stable', 'prerelease' ) as $channel ) {
			self::assertSame( 'subdirectory_not_supported', $facade->change_channel( 'plugin', self::NATIVE_PLUGIN, 1, $channel )->code() );
		}
		self::assertSame( array( 'subdirectory_not_supported', 'subdirectory_not_supported', array(), 0 ), array( $status->eligibility()->code(), $status->failure_code(), $store->channel_changes, $lock->acquires ) );
	}

	public function test_a_paused_site_refuses_switching_to_branch_while_allowing_preview(): void {
		$saved_env  = $GLOBALS['ran_booster_test_environment_type'] ?? null;
		$saved_home = $GLOBALS['ran_booster_test_home_url'] ?? null;
		$saved_opts = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		$saved_act  = $GLOBALS['ran_booster_activity_options'] ?? null;
		$saved_wpdb = $GLOBALS['wpdb'] ?? null;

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
			$package            = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
			[ $facade, $store ] = $this->package_facade( 'plugin', $package, configurations: array( "plugin\0" . self::NATIVE_PLUGIN => self::release_config() ), with_update_uri: true );

			self::assertSame(
				array( 'source_paused', 'release_channel_changed', 'source_changed', 'release_channel_current' ),
				array(
					$facade->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1 )->code(),
					$facade->change_channel( 'plugin', self::NATIVE_PLUGIN, 1, 'prerelease' )->code(),
					$facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'prerelease' )->code(),
					$facade->change_channel( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' )->code(),
				)
			);
			self::assertSame( array( '[ran-booster] release operation refused {"event":"release_operation_refused","outcome_code":"source_paused"}' ), $this->captured_log_lines() );
			self::assertSame( array( array(), array( 'prerelease' ) ), array( $store->transitions, array_column( $store->channel_changes, 'channel' ) ) );
		} finally {
			$GLOBALS['ran_booster_test_environment_type'] = $saved_env;
			$GLOBALS['ran_booster_test_home_url']         = $saved_home;
			$GLOBALS['ran_booster_storage_test_options']  = $saved_opts;
			$GLOBALS['ran_booster_activity_options']      = $saved_act;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior test wpdb global.
			$GLOBALS['wpdb'] = $saved_wpdb;
			foreach ( array( 'ran_booster_test_environment_type', 'ran_booster_test_home_url', 'ran_booster_storage_test_options', 'ran_booster_activity_options', 'wpdb' ) as $key ) {
				if ( null === $GLOBALS[ $key ] ) {
					unset( $GLOBALS[ $key ] );
				}
			}
		}
	}

	public function test_enable_forwards_allow_older_only_when_confirmed_and_refuses_disabled_policy(): void {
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
		self::assert_refused( $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), 'release_older' );
		self::assertSame( array(), $this->shutdown_rechecks() );
		$GLOBALS['ran_booster_runtime_actions'] = array();

		[ $mismatched_facade ] = $this->switch_facade( null );
		self::assert_refused( $mismatched_facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable', 'wrong-id', 'v2.0.0' ), 'release_older' );
		self::assertSame( array(), $this->shutdown_rechecks() );
		$GLOBALS['ran_booster_runtime_actions'] = array();

		$GLOBALS['ran_booster_read_only_check']['answer'] = array(
			'status'               => 'refused',
			'code'                 => 'candidate_not_eligible',
			'finalization_pending' => false,
		);
		[ $confirmed_facade ]                             = $this->switch_facade( null );
		self::assertFalse( $confirmed_facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable', '101', 'v2.0.0' )->successful() );
		self::assertSame(
			array(
				array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', self::NATIVE_PLUGIN, '101', 'v2.0.0', '2.0.0', false, null ),
				array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', self::NATIVE_PLUGIN, '101', 'v2.0.0', '2.0.0', true, null ),
			),
			$GLOBALS['ran_booster_read_only_check']['calls']
		);

		// Disabled policy refuses before install.
		$this->reset_scenario_state();
		$installs = 0;
		$disabled = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source: PackageSource::BRANCH );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		$this->stub_exact_install(
			static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			}
		);
		[ $disabled_facade ] = $this->package_facade( 'plugin', $disabled, all_plugins: array(), with_update_uri: true );
		self::assert_refused( $disabled_facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), 'policy_disabled' );
		self::assertSame( array( 0, array() ), array( $installs, $this->shutdown_rechecks() ) );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enable_refuses_when_file_mods_are_disabled_by_site_configuration(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'DISALLOW_FILE_MODS', true );
		$installs = 0;
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		[ $facade ] = $this->switch_facade(
			static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			}
		);

		self::assert_refused( $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), 'policy_forced_off' );
		self::assertSame( array( 0, array() ), array( $installs, $this->shutdown_rechecks() ) );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
	}

	public function test_expected_update_uri_provider_request_failure_surfaces_provider_access_unavailable(): void {
		$package   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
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
		[ $facade ] = $this->package_facade( 'plugin', $package, providers: $providers );

		$eligibility = $facade->status( 'plugin', self::NATIVE_PLUGIN )->eligibility();
		self::assertSame( array( ReleaseTrackingEligibility::PROVIDER_ACCESS_UNAVAILABLE, 'credential_missing' ), array( $eligibility->code(), $eligibility->provider_failure_reason() ) );
	}

	/**
	 * @param array<string, ManagedReleaseConfiguration> $configurations
	 * @param array<string, Package>|null                $all_plugins
	 * @return array{NativeReleaseTrackingFacade, RuntimeReleaseStore, RuntimeUpdaterLock, ManagedReleaseTargetRegistrar}
	 */
	private function package_facade(
		string $type,
		Package $package,
		?ProviderRegistry $providers = null,
		?ProviderRegistry $registrar_providers = null,
		array $configurations = array(),
		?array $all_plugins = null,
		bool $with_update_uri = false
	): array {
		$plugins = $this->stub_plugins( $all_plugins ?? array(), 'plugin' === $type ? $package : null );
		$themes  = $this->stub_themes( array(), 'theme' === $type ? $package : null );
		if ( $with_update_uri ) {
			$this->install_update_uri_fixture( $type, $package->get_identifier() );
		}
		$store       = new RuntimeReleaseStore( $configurations );
		$lock        = new RuntimeUpdaterLock();
		$providers ??= $this->release_metadata_registry();
		$registrar   = $this->registrar( $plugins, $themes, $store, $lock, $registrar_providers ?? $providers );

		return array( $this->build_facade( $plugins, $themes, $store, $providers, $lock, $registrar ), $store, $lock, $registrar );
	}
}
