<?php
/**
 * Runtime integration tests for managed release configuration, registration, quarantine, neutral target offers, and status projection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageSourceGate;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseNativeTarget;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;

final class ManagedReleaseRuntimeTest extends ManagedReleaseRuntimeTestCase {

	#[TestWith( array( null, 'stable', '{"channel":"stable","package_root":"example","metadata_file":"example.php"}' ), 'default stable' )]
	#[TestWith( array( 'prerelease', 'prerelease', '{"channel":"prerelease","package_root":"example","metadata_file":"example.php"}' ), 'prerelease' )]
	public function test_configuration_uses_canonical_json_for_channel( ?string $channel_arg, string $expected_channel, string $expected_json ): void {
		$configuration = null === $channel_arg ? self::release_config() : self::release_config( channel: $channel_arg );
		$parsed        = ManagedReleaseConfiguration::from_json( $expected_json );
		self::assertSame( array( $expected_json, $configuration->to_array(), $expected_channel, $expected_channel ), array( $configuration->to_json(), $parsed->to_array(), $configuration->channel(), $parsed->channel() ) );
	}

	#[TestWith( array( '{ "channel":"stable","package_root":"example","metadata_file":"example.php"}' ), 'non-canonical whitespace' )]
	#[TestWith( array( '{"channel":"stable","package_root":"example","metadata_file":"example.php","asset_prefix":"example"}' ), 'removed asset_prefix' )]
	#[TestWith( array( '{"channel":"stable","package_root":"example","metadata_file":"example.php","manifest_public_keys":{"current":"unused"}}' ), 'removed manifest_public_keys' )]
	public function test_configuration_rejects_non_canonical_and_removed_json( string $json ): void {
		$this->expectException( InvalidArgumentException::class );
		ManagedReleaseConfiguration::from_json( $json );
	}

	#[TestWith( array( '../example', 'example.php', 'stable' ), 'package root traversal' )]
	#[TestWith( array( 'example', '../example.php', 'stable' ), 'metadata file traversal' )]
	#[TestWith( array( 'example', 'example.php', 'preview' ), 'invalid channel' )]
	public function test_configuration_rejects_traversal_and_invalid_channel( string $package_root, string $metadata_file, string $channel ): void {
		$this->expectException( InvalidArgumentException::class );
		new ManagedReleaseConfiguration( $package_root, $metadata_file, $channel );
	}

	public function test_eligibility_uses_provider_metadata_facet_and_refuses_invalid_installed_header(): void {
		$package   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, provider: 'vendor-fixture', source: PackageSource::BRANCH );
		$plugins   = $this->stub_plugins( single: $package );
		$store     = new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry( 'vendor-fixture', 'https://vendor.example/' );
		$registrar = $this->registrar( $plugins, $this->stub_themes(), $store, new RuntimeUpdaterLock(), $providers );
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN, 'https://vendor.example/owner/example' );

		$status = $this->build_facade( $plugins, store: $store, providers: $providers, registrar: $registrar )->status( 'plugin', self::NATIVE_PLUGIN );
		self::assertSame( array( true, 'https://vendor.example/owner/example' ), array( $status->eligible(), $status->eligibility()->expected_update_uri() ) );
		foreach ( array( new ProviderRegistry(), $this->metadata_only_registry( 'vendor-fixture', 'https://vendor.example/' ) ) as $registry ) {
			self::assertSame( ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER, $this->build_facade( $plugins, store: $store, providers: $registry, registrar: $registrar )->status( 'plugin', self::NATIVE_PLUGIN )->eligibility()->code() );
		}

		$identifier                                  = 'example/' . str_repeat( 'a', 101 ) . '.php';
		$lock                                        = new RuntimeUpdaterLock();
		$GLOBALS['ran_booster_test_file_data_calls'] = array();
		$invalid_status                              = $this->build_facade( $this->stub_plugins( single: $this->real_package( 'plugin', $identifier, PackageSource::BRANCH ) ), lock: $lock )->status( 'plugin', $identifier );
		self::assertSame( array( ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY, array(), 0 ), array( $invalid_status->eligibility()->code(), $GLOBALS['ran_booster_test_file_data_calls'], $lock->acquires ) );
	}

	public function test_registrar_registers_provider_owned_plugin_and_theme_targets_with_mapped_policies(): void {
		$plugin   = $this->package( 'plugin', 'installed-example/example.php', 'installed-example', DeploymentPolicy::MANUAL, true, 'profile_1', repository_id: 'plugin-repository' );
		$disabled = $this->package( 'plugin', 'disabled/disabled.php', 'disabled', DeploymentPolicy::DISABLED, repository_id: 'disabled-repository' );
		$theme    = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::AUTOMATIC, repository_id: 'theme-repository' );
		$store    = new RuntimeReleaseStore(
			array(
				"plugin\0installed-example/example.php" => self::release_config( 'installed-example' ),
				"plugin\0disabled/disabled.php"         => self::release_config( 'disabled', 'disabled.php' ),
				"theme\0example-theme"                  => self::release_config( 'example-theme', 'style.css', 'prerelease' ),
			)
		);
		$plugins  = $this->createMock( PluginRepository::class );
		$plugins->expects( self::once() )->method( 'all_deployment_plugins' )->with( PackageSource::RELEASE_ASSET )->willReturn(
			array(
				'installed-example/example.php' => $plugin,
				'disabled/disabled.php'         => $disabled,
			)
		);
		$themes = $this->createMock( ThemeRepository::class );
		$themes->expects( self::once() )->method( 'all_deployment_themes' )->with( PackageSource::RELEASE_ASSET )->willReturn( array( 'example-theme' => $theme ) );
		[ $target_factory, $targets ] = self::recording_target_factory();
		$registrar                    = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry( target_factory: $target_factory ) );
		$registrar->register();
		$recorded = $targets->getArrayCopy();

		self::assertCount( 3, $recorded );
		self::assertSame( array( 'plugin', rtrim( WP_PLUGIN_DIR, '/\\' ) . '/installed-example/example.php', 'installed-example', 'manual', 'stable', 'disabled', 'theme', 'example-theme', 'automatic', 'prerelease' ), array( $recorded[0]['targetType'], $recorded[0]['plugin_file'], $recorded[0]['pluginSlug'], $recorded[0]['autoUpdatePolicy'], $recorded[0]['channel'], $recorded[1]['autoUpdatePolicy'], $recorded[2]['targetType'], $recorded[2]['stylesheet'], $recorded[2]['autoUpdatePolicy'], $recorded[2]['channel'] ) );
		self::assertArrayNotHasKey( 'nativeUpdateObserver', $recorded[0] );
		self::assertArrayNotHasKey( 'nativeUpdateObserver', $recorded[2] );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'plugin', 'installed-example/example.php' ) );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'theme', 'example-theme' ) );
		$pre_download = array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'], static fn ( array $r ): bool => 'upgrader_pre_download' === ( $r['hook'] ?? null ) && is_array( $r['callback'] ?? null ) && 'authorize_native_download' === ( $r['callback'][1] ?? null ) ) );
		self::assertCount( 1, $pre_download );
		self::assertSame( array( PHP_INT_MIN, 4 ), array( $pre_download[0]['priority'], $pre_download[0]['acceptedArgs'] ) );
	}

	public function test_registrar_keeps_preview_track_policy_active_on_production(): void {
		$saved_env  = $GLOBALS['ran_booster_test_environment_type'] ?? null;
		$saved_home = $GLOBALS['ran_booster_test_home_url'] ?? null;
		$saved_opts = $GLOBALS['ran_booster_storage_test_options'] ?? null;

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		$GLOBALS['ran_booster_storage_test_options']  = array();
		try {
			self::assertFalse( PackageSourceGate::is_development_site() );
			$plugin                       = $this->package( 'plugin', 'stable/stable.php', 'stable', DeploymentPolicy::MANUAL, repository_id: 'stable-repository' );
			$theme                        = $this->package( 'theme', 'preview-theme', 'preview-theme', DeploymentPolicy::AUTOMATIC, repository_id: 'preview-repository' );
			[ $target_factory, $targets ] = self::recording_target_factory();
			$registrar                    = $this->registered_registrar(
				plugins: array( 'stable/stable.php' => $plugin ),
				themes: array( 'preview-theme' => $theme ),
				configs: array(
					"plugin\0stable/stable.php" => self::release_config( 'stable', 'stable.php' ),
					"theme\0preview-theme"      => self::release_config( 'preview-theme', 'style.css', 'prerelease' ),
				),
				providers: $this->release_metadata_registry( target_factory: $target_factory )
			);
			self::assertSame( array( '', array( 'manual', 'automatic' ), array( 'stable', 'prerelease' ), DeploymentPolicy::AUTOMATIC ), array( $registrar->failure_code( 'theme', 'preview-theme' ), array_column( $targets->getArrayCopy(), 'autoUpdatePolicy' ), array_column( $targets->getArrayCopy(), 'channel' ), $theme->get_deployment_policy() ) );
		} finally {
			$GLOBALS['ran_booster_test_environment_type'] = $saved_env;
			$GLOBALS['ran_booster_test_home_url']         = $saved_home;
			$GLOBALS['ran_booster_storage_test_options']  = $saved_opts;
			foreach ( array( 'ran_booster_test_environment_type', 'ran_booster_test_home_url', 'ran_booster_storage_test_options' ) as $key ) {
				if ( null === $GLOBALS[ $key ] ) {
					unset( $GLOBALS[ $key ] );
				}
			}
		}
	}

	public function test_registrar_quarantines_conflicts_invalid_nested_and_rejected_targets(): void {
		// 1. Legacy release targets sharing one repository are both quarantined.
		[ $target_factory, $targets ] = self::recording_target_factory();
		$registrar                    = $this->registered_registrar(
			plugins: array( self::NATIVE_PLUGIN => $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED ) ),
			themes: array( 'example-theme' => $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::DISABLED ) ),
			configs: array(
				"plugin\0" . self::NATIVE_PLUGIN => self::release_config(),
				"theme\0example-theme"           => self::release_config( 'example-theme', 'style.css', 'prerelease' ),
			),
			providers: $this->release_metadata_registry( target_factory: $target_factory )
		);
		self::assertSame( array( array(), null, null, 'repository_release_owner_exists', 'repository_release_owner_exists' ), array( $targets->getArrayCopy(), $registrar->target( 'plugin', self::NATIVE_PLUGIN ), $registrar->target( 'theme', 'example-theme' ), $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ), $registrar->failure_code( 'theme', 'example-theme' ) ) );

		// 2. Quarantines only the package whose repository source read fails.
		$this->reset_scenario_state();
		$database  = new class() {
			public string $last_error = '';
			/** @return array<array-key, mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );
				return $arguments;
			}
			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				return 'unavailable' === $arguments[2] ? throw new \RuntimeException( 'repository source unavailable' ) : array();
			}
		};
		$providers = $this->release_metadata_registry();
		$guard_reg = new ManagedReleaseTargetRegistrar(
			$this->stub_plugins(
				array(
					'available/available.php'     => $this->package( 'plugin', 'available/available.php', 'available', DeploymentPolicy::MANUAL ),
					'unavailable/unavailable.php' => $this->package( 'plugin', 'unavailable/unavailable.php', 'unavailable', DeploymentPolicy::MANUAL, provider_repository_id: 'unavailable' ),
				)
			),
			$this->stub_themes(),
			new RuntimeReleaseStore(
				array(
					"plugin\0available/available.php"     => self::release_config( 'available', 'available.php' ),
					"plugin\0unavailable/unavailable.php" => self::release_config( 'unavailable', 'unavailable.php' ),
				)
			),
			new RuntimeUpdaterLock(),
			$providers,
			new RepositorySourceGuard( $database, $this->createStub( Database::class ) ),
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);
		$guard_reg->register();
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $guard_reg->target( 'plugin', 'available/available.php' ) );
		self::assertSame( array( null, 'repository_source_unavailable' ), array( $guard_reg->target( 'plugin', 'unavailable/unavailable.php' ), $guard_reg->failure_code( 'plugin', 'unavailable/unavailable.php' ) ) );

		// 3. Isolates an invalid provider target.
		$this->reset_scenario_state();
		$isolated = $this->registered_registrar(
			plugins: array(
				'valid/valid.php'     => $this->package( 'plugin', 'valid/valid.php', 'valid', DeploymentPolicy::MANUAL ),
				'invalid/invalid.php' => $this->package( 'plugin', 'invalid/invalid.php', 'invalid', DeploymentPolicy::MANUAL, provider: 'bb' ),
			),
			configs: array(
				"plugin\0valid/valid.php"     => self::release_config( 'valid', 'valid.php' ),
				"plugin\0invalid/invalid.php" => self::release_config( 'invalid', 'invalid.php' ),
			)
		);
		self::assertNotNull( $isolated->target( 'plugin', 'valid/valid.php' ) );
		self::assertSame( array( null, 'target_registration_failed' ), array( $isolated->target( 'plugin', 'invalid/invalid.php' ), $isolated->failure_code( 'plugin', 'invalid/invalid.php' ) ) );

		// 4. Quarantines nested legacy plugin and theme and suppresses their offers.
		$this->reset_scenario_state();
		$plugin = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, subdirectory: 'packages/example' );
		$theme  = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL, subdirectory: 'themes/example', repository_id: 'nested-theme-repository' );
		$nested = $this->registered_registrar(
			plugins: array( self::NATIVE_PLUGIN => $plugin ),
			themes: array( 'example-theme' => $theme ),
			configs: array(
				"plugin\0" . self::NATIVE_PLUGIN => self::release_config(),
				"theme\0example-theme"           => self::release_config( 'example-theme', 'style.css' ),
			),
			single_plugin: $plugin,
			single_theme: $theme
		);
		self::assertSame( array( null, null, 'subdirectory_not_supported', 'subdirectory_not_supported' ), array( $nested->target( 'plugin', self::NATIVE_PLUGIN ), $nested->target( 'theme', 'example-theme' ), $nested->failure_code( 'plugin', self::NATIVE_PLUGIN ), $nested->failure_code( 'theme', 'example-theme' ) ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, self::filter_offers( $nested, array( self::NATIVE_PLUGIN ) )->response );
		self::assertArrayNotHasKey( 'example-theme', self::filter_offers( $nested, array( 'example-theme' ), type: 'theme' )->response );

		// 5. Rejects a provider target whose register() returns false.
		$this->reset_scenario_state();
		$target = new RuntimeUpdaterFacade();
		$target->fail_registration();
		$rejected = $this->registered_registrar(
			plugins: array( self::NATIVE_PLUGIN => $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) ),
			configs: array( "plugin\0" . self::NATIVE_PLUGIN => self::release_config() ),
			providers: $this->release_metadata_registry( target_factory: self::fixed_target_factory( $target ) )
		);
		self::assertSame( array( null, 'target_registration_failed' ), array( $rejected->target( 'plugin', self::NATIVE_PLUGIN ), $rejected->failure_code( 'plugin', self::NATIVE_PLUGIN ) ) );
	}

	// Isolated from CoreSelfUpdateCheckWordPressFunctions.php, which defines RAN\WordPress\add_action() in the shared process.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_keeps_fences_and_quarantines_conflicts_when_plugin_repository_read_fails(): void {
		$theme = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$this->package( 'plugin', 'branch/branch.php', 'branch', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$registrar = $this->registered_registrar(
			themes: array( 'example-theme' => $theme ),
			configs: array( "theme\0example-theme" => self::release_config( 'example-theme', 'style.css' ) ),
			plugin_list_failure: new \RuntimeException( 'read failed' )
		);

		self::assertSame( array( null, 'repository_read_failed', 'repository_release_owner_exists' ), array( $registrar->target( 'theme', 'example-theme' ), $registrar->failure_code( 'plugin', 'unavailable/unavailable.php' ), $registrar->failure_code( 'theme', 'example-theme' ) ) );
		self::assertSame(
			array( 'ran_wp_release_updater_check_started_v1', 'ran_wp_release_updater_check_completed_v1', 'pre_set_site_transient_update_plugins', 'set_site_transient_update_plugins', 'pre_set_site_transient_update_themes', 'set_site_transient_update_themes', 'shutdown', 'upgrader_pre_download', 'upgrader_pre_install', 'site_transient_update_plugins', 'site_transient_update_themes', 'auto_update_plugin', 'auto_update_theme', 'upgrader_process_complete' ),
			array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' )
		);
		self::assertSame( array( 'unmanaged-other-theme' ), array_keys( self::filter_offers( $registrar, array( 'example-theme', 'unmanaged-other-theme' ), type: 'theme' )->response ) );
	}

	/** @param 'plugin'|'theme' $type */
	#[TestWith( array( 'plugin', self::NATIVE_PLUGIN, 'example', 'example.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example-theme', 'example-theme', 'style.css' ), 'theme' )]
	public function test_real_installed_identity_rejects_wrong_configuration_at_registration_and_fresh_fence( string $type, string $identifier, string $root, string $header ): void {
		$this->package( $type, $identifier, $root, DeploymentPolicy::MANUAL );
		$package  = $this->real_package( $type, $identifier, PackageSource::RELEASE_ASSET, 'gh:123456789:11111111-1111-4111-8111-111111111111' );
		$plugins  = 'plugin' === $type ? $this->stub_plugins( array( $identifier => $package ), $package ) : $this->stub_plugins();
		$themes   = 'theme' === $type ? $this->stub_themes( array( $identifier => $package ), $package ) : $this->stub_themes();
		$store    = self::release_store( $type, $identifier, strtoupper( $root ), $header );
		$lock     = new RuntimeUpdaterLock();
		$register = function () use ( $plugins, $themes, $store, $lock ): ManagedReleaseTargetRegistrar {
			$registrar = $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() );
			$registrar->register();
			return $registrar;
		};

		self::assertNull( $register()->target( $type, $identifier ) );
		$store->replace_configuration( $type, $identifier, self::release_config( $root, $header ) );
		$registrar = $register();
		self::assertNotNull( $registrar->target( $type, $identifier ) );

		$extra = array(
			$type    => $identifier,
			'action' => 'update',
			'type'   => $type,
		);
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
		$store->replace_configuration( $type, $identifier, self::release_config( 'different', $header ) );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, $extra ) );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	public function test_facade_projects_neutral_target_offers_and_validation_failures(): void {
		$package = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$plugins = $this->stub_plugins();
		$themes  = $this->stub_themes( array( 'example-theme' => $package ), $package );
		$store   = self::release_store( 'theme', 'example-theme', 'example-theme', 'style.css' );
		$native  = array(
			'candidate_tag'             => 'v2.0.0',
			'candidate_validation_code' => 'archive_identity_verified',
			'candidate_version'         => '2.0.0',
			'candidate_header_version'  => '2.0.0',
			'failure_code'              => null,
			'installed_version'         => '1.0.0',
			'last_check'                => 1_700_000_000,
			'last_native_outcome'       => null,
			'offered_release_identity'  => '42',
			'offered_version'           => '2.0.0',
			'relationship'              => 'newer',
		);
		$updater = new class( $native ) {
			/** @var array<string, mixed> */
			public array $current_status;
			/** @param array<string, mixed> $native */
			public function __construct( array $native ) {
				$this->current_status = array(
					'state'                => 'active',
					'declaration_accepted' => true,
					'hooks_registered'     => true,
					'code'                 => 'target_active',
					'native'               => $native,
				);
			}
			public function register(): bool {
				return true;
			}
			/** @return array<string, mixed> */
			public function status(): array {
				return $this->current_status;
			}
		};
		$stub    = new class() {
			public function theme( mixed ...$arguments ): object {
				unset( $arguments );
				return new \stdClass();
			}
		};
		$target  = new ManagedReleaseNativeTarget( new ManagedReleaseUpdaterRegistrar( $stub ), 'github', 'theme', '/wordpress/wp-content/themes/example-theme/style.css', 'owner/example-theme', '123456789', 'stable', 'manual' );
		( new \ReflectionProperty( ManagedReleaseNativeTarget::class, 'updater' ) )->setValue( $target, $updater );
		self::assertTrue( $target->status()->active );

		$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry( target_factory: self::fixed_target_factory( $target ) ) );
		$registrar->register();
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'theme', 'example-theme' ), $registrar->failure_code( 'theme', 'example-theme' ) );
		$facade = $this->build_facade( $plugins, $themes, $store, registrar: $registrar );
		$offer  = $facade->status( 'theme', 'example-theme' );
		self::assertSame( array( '2.0.0', true, '' ), array( $offer->latest_version(), $offer->update_available(), $offer->failure_code() ) );

		$updater->current_status['native'] = array_replace(
			$native,
			array(
				'candidate_validation_code' => 'archive_header_missing',
				'candidate_header_version'  => null,
				'offered_release_identity'  => null,
				'offered_version'           => null,
			)
		);
		$failure                           = $facade->status( 'theme', 'example-theme' );
		self::assertSame( array( '2.0.0', false, ReleaseTrackingPreflight::RELEASE_HEADER_MISSING ), array( $failure->latest_version(), $failure->update_available(), $failure->failure_code() ) );
	}

	public function test_refresh_failures_passive_branch_statuses_and_revision_bound_nonces(): void {
		$theme          = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$throwing_store = new class() extends ManagedReleaseStore {
			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				unset( $type, $identifier );
				throw new InvalidArgumentException( 'Retired release configuration.' );
			}
		};
		self::assert_refused( $this->build_facade( $this->stub_plugins(), $this->stub_themes( single: $theme ), $throwing_store )->refresh( 'theme', 'example-theme', 1 ), 'release_configuration_invalid' );
		self::assert_refused( $this->build_facade( $this->stub_plugins(), $this->stub_themes( single: $theme ), self::release_store( 'theme', 'example-theme', 'example-theme', 'style.css' ) )->refresh( 'theme', 'example-theme', 1 ), 'source_changed' );

		$branch          = $this->package( 'plugin', 'branch/branch.php', 'branch', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$preflight_calls = 0;
		$lock            = new RuntimeUpdaterLock();
		$providers       = $this->release_metadata_registry(
			list_releases: static function () use ( &$preflight_calls ): RepositoryReleaseCandidateList {
				++$preflight_calls;
				return self::candidate_list();
			}
		);
		$this->install_update_uri_fixture( 'plugin', 'branch/branch.php' );
		$branch_facade = $this->build_facade( $this->stub_plugins( single: $branch ), providers: $providers, lock: $lock );
		$listed        = $branch_facade->statuses( 'plugin', array( 'branch/branch.php' ) )['branch/branch.php'];
		$status        = $branch_facade->status( 'plugin', 'branch/branch.php' );
		self::assertSame( array( 0, 'branch', 'stable', true, null, 'branch', '1.0.0', '', false, null, '', 0, array() ), array( $preflight_calls, $listed->source(), $listed->channel(), $listed->eligible(), $listed->preflight(), $listed->package_root(), $listed->installed_version(), $listed->latest_version(), $listed->update_available(), $status->preflight(), $status->latest_version(), $lock->acquires, $lock->releases ) );

		$nonce_facade = $this->build_facade( $this->stub_plugins( single: $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) ) );
		$refresh_1    = $nonce_facade->nonce_action( 'refresh', 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertSame( 'ran-booster-release-tracking-refresh-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111', $refresh_1 );
		self::assertNotSame( $refresh_1, $nonce_facade->nonce_action( 'refresh', 'plugin', self::NATIVE_PLUGIN, 2 ) );
		self::assertSame( 'ran-booster-release-tracking-change_channel-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111', $nonce_facade->nonce_action( 'change_channel', 'plugin', self::NATIVE_PLUGIN, 1 ) );
	}

	public function test_release_managed_status_projects_candidate_mismatch_non_newer_and_newer_ineligible_states(): void {
		$mismatch = $this->release_status_for_diagnostics(
			array(
				'state'                => 'ready',
				'code'                 => 'release_available',
				'offered_version'      => null,
				'candidate_validation' => array(
					'code'                   => 'release_version_mismatch',
					'release_tag'            => 'v2.1.0',
					'release_version'        => '2.1.0',
					'package_header_version' => '2.0.0',
				),
			)
		);
		self::assertSame( array( 'release_version_mismatch', false, 'v2.1.0', '2.0.0' ), array( $mismatch->failure_code(), $mismatch->update_available(), $mismatch->preflight()?->release_tag(), $mismatch->preflight()?->package_header_version() ) );

		foreach ( array( 'same', 'older' ) as $relationship ) {
			$non_newer = $this->release_status_for_diagnostics( self::incompatible_candidate_diagnostics( $relationship, '2.0.0' ) );
			self::assertSame( array( '', false, null ), array( $non_newer->failure_code(), $non_newer->update_available(), $non_newer->preflight() ), $relationship );
			self::assertNotSame( '', $non_newer->last_checked_at(), $relationship );
		}

		$newer = $this->release_status_for_diagnostics( self::incompatible_candidate_diagnostics( 'newer', '3.0.0' ) );
		self::assertSame( array( 'release_unavailable', 'release_incompatible' ), array( $newer->failure_code(), $newer->preflight()?->reason_code() ) );
	}

	/** @return array<string, mixed> */
	private static function incompatible_candidate_diagnostics( string $relationship, string $version ): array {
		return array(
			'state'                => 'ready',
			'code'                 => 'release_available',
			'offered_version'      => null,
			'last_check'           => 1790000000,
			'version_relationship' => $relationship,
			'candidate_validation' => array(
				'code'                   => 'github_updater_release_incompatible',
				'release_tag'            => 'v' . $version,
				'release_version'        => $version,
				'package_header_version' => '',
			),
		);
	}

	/** @param array<string, mixed> $diagnostics */
	private function release_status_for_diagnostics( array $diagnostics ): ReleaseTrackingStatus {
		$package   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$plugins   = $this->stub_plugins( array( self::NATIVE_PLUGIN => $package ), $package );
		$store     = self::release_store();
		$registrar = $this->registrar( $plugins, $this->stub_themes(), $store, new RuntimeUpdaterLock(), $this->release_metadata_registry( target_factory: self::fixed_target_factory( new RuntimeUpdaterFacade( diagnostics: $diagnostics ) ) ) );
		$registrar->register();
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );

		return $this->build_facade( $plugins, store: $store, registrar: $registrar )->status( 'plugin', self::NATIVE_PLUGIN );
	}

	/**
	 * @param array<string, Package>                     $plugins
	 * @param array<string, Package>                     $themes
	 * @param array<string, ManagedReleaseConfiguration> $configs
	 */
	private function registered_registrar( array $plugins = array(), array $themes = array(), array $configs = array(), ?ProviderRegistry $providers = null, ?Package $single_plugin = null, ?Package $single_theme = null, ?\Throwable $plugin_list_failure = null ): ManagedReleaseTargetRegistrar {
		$registrar = $this->registrar( $this->stub_plugins( $plugin_list_failure ?? $plugins, $single_plugin ), $this->stub_themes( $themes, $single_theme ), new RuntimeReleaseStore( $configs ), new RuntimeUpdaterLock(), $providers ?? $this->release_metadata_registry() );
		$registrar->register();

		return $registrar;
	}

	/** @param 'plugin'|'theme' $type */
	private function real_package( string $type, string $identifier, PackageSource $source, ?string $adoption_token = null ): Package {
		$reflection = new \ReflectionClass( 'plugin' === $type ? \RAN\Plugin::class : \RAN\Theme::class );
		$package    = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty( 'plugin' === $type ? 'file' : 'stylesheet' )->setValue( $package, $identifier );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', '123456789', 'main' ) );
		if ( null !== $adoption_token ) {
			$package->set_adoption_token( $adoption_token );
		}
		$package->set_source( $source, 1 );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );

		return $package;
	}
}
