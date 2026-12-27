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
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseRuntimeTest extends ManagedReleaseRuntimeTestCase {

	public function test_configuration_uses_canonical_stable_json(): void {
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php' );
		$json          = '{"channel":"stable","package_root":"example","metadata_file":"example.php"}';

		self::assertSame( $json, $configuration->to_json() );
		self::assertSame( $configuration->to_array(), ManagedReleaseConfiguration::from_json( $json )->to_array() );
		self::assertSame( 'stable', $configuration->channel() );

		$this->expectException( InvalidArgumentException::class );
		ManagedReleaseConfiguration::from_json( str_replace( '{"channel"', '{ "channel"', $json ) );
	}

	public function test_configuration_persists_canonical_prerelease_channel(): void {
		$configuration = new ManagedReleaseConfiguration(
			'example',
			'example.php',
			'prerelease'
		);
		$json          = '{"channel":"prerelease","package_root":"example","metadata_file":"example.php"}';

		self::assertSame( $json, $configuration->to_json() );
		self::assertSame( 'prerelease', ManagedReleaseConfiguration::from_json( $json )->channel() );
	}

	public function test_configuration_rejects_removed_artifact_authority(): void {
		foreach (
			array(
				'{"channel":"stable","package_root":"example","metadata_file":"example.php","asset_prefix":"example"}',
				'{"channel":"stable","package_root":"example","metadata_file":"example.php","manifest_public_keys":{"current":"unused"}}',
			) as $json
		) {
			try {
				ManagedReleaseConfiguration::from_json( $json );
				self::fail( 'Removed artifact authority must not remain readable.' );
			} catch ( InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	public function test_eligibility_uses_the_selected_providers_release_metadata_facet(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			provider: 'vendor-fixture',
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry( 'vendor-fixture', 'https://vendor.example/' )
		);
		$this->install_update_uri_fixture( 'plugin', 'example/example.php', 'https://vendor.example/owner/example' );
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry( 'vendor-fixture', 'https://vendor.example/' )
		);

		$status = $facade->status( 'plugin', 'example/example.php' );

		self::assertTrue( $status->eligible() );
		self::assertSame( 'https://vendor.example/owner/example', $status->eligibility()->expected_update_uri() );

		$unsupported = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			new ProviderRegistry()
		);
		self::assertSame(
			ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER,
			$unsupported->status( 'plugin', 'example/example.php' )->eligibility()->code()
		);
		$metadata_only = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->metadata_only_registry( 'vendor-fixture', 'https://vendor.example/' )
		);
		self::assertSame(
			ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER,
			$metadata_only->status( 'plugin', 'example/example.php' )->eligibility()->code()
		);
	}

	public function test_invalid_installed_plugin_header_refuses_before_metadata_read(): void {
		$identifier = 'example/' . str_repeat( 'a', 101 ) . '.php';
		$reflection = new \ReflectionClass( \RAN\Plugin::class );
		$package    = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty( 'file' )->setValue( $package, $identifier );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', '123456789', 'main' ) );
		$package->set_source( PackageSource::BRANCH, 1 );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes                                      = $this->createStub( ThemeRepository::class );
		$store                                       = new RuntimeReleaseStore();
		$lock                                        = new RuntimeUpdaterLock();
		$providers                                   = $this->release_metadata_registry();
		$registrar                                   = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$GLOBALS['ran_booster_test_file_data_calls'] = array();
		$facade                                      = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers
		);
		$status                                      = $facade->status( 'plugin', $identifier );
		self::assertSame( ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY, $status->eligibility()->code() );
		self::assertSame( array(), $GLOBALS['ran_booster_test_file_data_calls'] );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_configuration_rejects_traversal_and_invalid_channel(): void {
		foreach (
			array(
				static fn () => new ManagedReleaseConfiguration( '../example', 'example.php' ),
				static fn () => new ManagedReleaseConfiguration( 'example', '../example.php' ),
				static fn () => new ManagedReleaseConfiguration( 'example', 'example.php', 'preview' ),
			) as $invalid
		) {
			try {
				$invalid();
				self::fail( 'Invalid release configuration must fail closed.' );
			} catch ( InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_registers_provider_owned_plugin_and_theme_targets_with_mapped_policies(): void {
		$plugin   = $this->package(
			'plugin',
			'installed-example/example.php',
			'installed-example',
			DeploymentPolicy::MANUAL,
			true,
			'profile_1',
			'gh',
			PackageSource::RELEASE_ASSET,
			1,
			null,
			'plugin-repository'
		);
		$disabled = $this->package(
			'plugin',
			'disabled/disabled.php',
			'disabled',
			DeploymentPolicy::DISABLED,
			false,
			'',
			'gh',
			PackageSource::RELEASE_ASSET,
			1,
			null,
			'disabled-repository'
		);
		$theme    = $this->package(
			'theme',
			'example-theme',
			'example-theme',
			DeploymentPolicy::AUTOMATIC,
			false,
			'',
			'gh',
			PackageSource::RELEASE_ASSET,
			1,
			null,
			'theme-repository'
		);
		$store    = new RuntimeReleaseStore(
			array(
				"plugin\0installed-example/example.php" => new ManagedReleaseConfiguration( 'installed-example', 'example.php' ),
				"plugin\0disabled/disabled.php"         => new ManagedReleaseConfiguration( 'disabled', 'disabled.php' ),
				"theme\0example-theme"                  => new ManagedReleaseConfiguration(
					'example-theme',
					'style.css',
					'prerelease'
				),
			)
		);
		$plugins  = $this->createMock( PluginRepository::class );
		$plugins->expects( self::once() )
			->method( 'all_deployment_plugins' )
			->with( PackageSource::RELEASE_ASSET )
			->willReturn(
				array(
					'installed-example/example.php' => $plugin,
					'disabled/disabled.php'         => $disabled,
				)
			);
		$themes = $this->createMock( ThemeRepository::class );
		$themes->expects( self::once() )
			->method( 'all_deployment_themes' )
			->with( PackageSource::RELEASE_ASSET )
			->willReturn( array( 'example-theme' => $theme ) );
		$targets   = array();
		$factory   = static function ( mixed ...$options ) use ( &$targets ): object {
			$targets[] = $options;

			return new RuntimeUpdaterFacade();
		};
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry( target_factory: $factory )
		);

		$registrar->register();

		self::assertCount( 3, $targets );
		self::assertSame( 'plugin', $targets[0]['targetType'] );
			self::assertSame(
				rtrim( WP_PLUGIN_DIR, '/\\' ) . '/installed-example/example.php',
				$targets[0]['plugin_file']
			);
			self::assertSame( 'installed-example', $targets[0]['pluginSlug'] );
			self::assertSame( 'manual', $targets[0]['autoUpdatePolicy'] );
			self::assertSame( 'stable', $targets[0]['channel'] );
			self::assertSame( 'disabled', $targets[1]['autoUpdatePolicy'] );
			self::assertSame( 'theme', $targets[2]['targetType'] );
			self::assertSame( 'example-theme', $targets[2]['stylesheet'] );
			self::assertSame( 'automatic', $targets[2]['autoUpdatePolicy'] );
			self::assertSame( 'prerelease', $targets[2]['channel'] );
		self::assertArrayNotHasKey( 'nativeUpdateObserver', $targets[0] );
		self::assertArrayNotHasKey( 'nativeUpdateObserver', $targets[2] );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'plugin', 'installed-example/example.php' ) );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'theme', 'example-theme' ) );
		$pre_download = array_values(
			array_filter(
				$GLOBALS['ran_booster_runtime_actions'],
				static fn ( array $registration ): bool => 'upgrader_pre_download' === ( $registration['hook'] ?? null )
					&& is_array( $registration['callback'] ?? null )
					&& 'authorize_native_download' === ( $registration['callback'][1] ?? null )
			)
		);
		self::assertCount( 1, $pre_download );
		self::assertSame( PHP_INT_MIN, $pre_download[0]['priority'] );
		self::assertSame( 4, $pre_download[0]['acceptedArgs'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_keeps_preview_track_policy_active_on_production(): void {
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		$GLOBALS['ran_booster_storage_test_options']  = array();
		$plugin                                       = $this->package( 'plugin', 'stable/stable.php', 'stable', DeploymentPolicy::MANUAL, repository_id: 'stable-repository' );
		$theme                                        = $this->package( 'theme', 'preview-theme', 'preview-theme', DeploymentPolicy::AUTOMATIC, repository_id: 'preview-repository' );
		$plugins                                      = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'stable/stable.php' => $plugin ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'preview-theme' => $theme ) );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0stable/stable.php" => new ManagedReleaseConfiguration( 'stable', 'stable.php' ),
				"theme\0preview-theme"      => new ManagedReleaseConfiguration( 'preview-theme', 'style.css', 'prerelease' ),
			)
		);
		$targets   = array();
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				target_factory: static function ( mixed ...$options ) use ( &$targets ): object {
					$targets[] = $options;

					return new RuntimeUpdaterFacade();
				}
			)
		);

		$registrar->register();

		self::assertSame( '', $registrar->failure_code( 'theme', 'preview-theme' ) );
		self::assertSame( array( 'manual', 'automatic' ), array_column( $targets, 'autoUpdatePolicy' ) );
		self::assertSame( array( 'stable', 'prerelease' ), array_column( $targets, 'channel' ) );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $theme->get_deployment_policy(), 'The saved policy is untouched.' );
	}

	public function test_registrar_quarantines_every_legacy_release_target_for_one_repository(): void {
		$plugin  = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED );
		$theme   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::DISABLED );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $plugin ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $theme ) );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ),
				"theme\0example-theme"        => new ManagedReleaseConfiguration( 'example-theme', 'style.css', 'prerelease' ),
			)
		);
		$targets   = array();
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				target_factory: static function ( mixed ...$options ) use ( &$targets ): object {
					$targets[] = $options;

					return new RuntimeUpdaterFacade();
				}
			)
		);

		$registrar->register();

		self::assertSame( array(), $targets );
		self::assertNull( $registrar->target( 'plugin', 'example/example.php' ) );
		self::assertNull( $registrar->target( 'theme', 'example-theme' ) );
		self::assertSame( 'repository_release_owner_exists', $registrar->failure_code( 'plugin', 'example/example.php' ) );
		self::assertSame( 'repository_release_owner_exists', $registrar->failure_code( 'theme', 'example-theme' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_keeps_fences_and_quarantines_conflicts_when_plugin_repository_read_fails(): void {
		$theme = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$this->package(
			'plugin',
			'branch/branch.php',
			'branch',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willThrowException( new \RuntimeException( 'read failed' ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $theme ) );
		$store     = new RuntimeReleaseStore(
			array(
				"theme\0example-theme" => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ),
			)
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				target_factory: static fn ( mixed ...$options ): object => new RuntimeUpdaterFacade( $options )
			)
		);

		$registrar->register();

		self::assertNull( $registrar->target( 'theme', 'example-theme' ) );
		self::assertSame( 'repository_read_failed', $registrar->failure_code( 'plugin', 'unavailable/unavailable.php' ) );
		self::assertSame( 'repository_release_owner_exists', $registrar->failure_code( 'theme', 'example-theme' ) );
		self::assertCount( 14, $GLOBALS['ran_booster_runtime_actions'] );
		self::assertSame(
			array(
				'ran_wp_release_updater_check_started_v1',
				'ran_wp_release_updater_check_completed_v1',
				'pre_set_site_transient_update_plugins',
				'set_site_transient_update_plugins',
				'pre_set_site_transient_update_themes',
				'set_site_transient_update_themes',
				'shutdown',
				'upgrader_pre_download',
				'upgrader_pre_install',
				'site_transient_update_plugins',
				'site_transient_update_themes',
				'auto_update_plugin',
				'auto_update_theme',
				'upgrader_process_complete',
			),
			array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' )
		);
		$offers   = (object) array(
			'response' => array(
				'example-theme'         => (object) array(),
				'unmanaged-other-theme' => (object) array(),
			),
		);
		$filtered = $registrar->suppress_unauthorized_theme_offers( $offers );
		self::assertArrayNotHasKey( 'example-theme', $filtered->response );
		self::assertArrayHasKey( 'unmanaged-other-theme', $filtered->response );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_quarantines_only_the_package_whose_repository_source_read_fails(): void {
		$available   = $this->package( 'plugin', 'available/available.php', 'available', DeploymentPolicy::MANUAL );
		$unavailable = $this->package(
			'plugin',
			'unavailable/unavailable.php',
			'unavailable',
			DeploymentPolicy::MANUAL,
			provider_repository_id: 'unavailable'
		);
		$plugins     = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'available/available.php'     => $available,
				'unavailable/unavailable.php' => $unavailable,
			)
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$database  = new class() {
			public string $last_error = '';

			/** @return array<array-key, mixed> */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- The fixture implementation of prepare retains the production method contract; these inputs do not affect this controlled result.
			public function prepare( string $query, mixed ...$arguments ): array {
				return $arguments;
			}

			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				if ( 'unavailable' === $arguments[2] ) {
					throw new \RuntimeException( 'repository source unavailable' );
				}

				return array();
			}
		};
		$providers = $this->release_metadata_registry(
			target_factory: static fn ( mixed ...$options ): object => new RuntimeUpdaterFacade( $options )
		);
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(
				array(
					"plugin\0available/available.php"     => new ManagedReleaseConfiguration( 'available', 'available.php' ),
					"plugin\0unavailable/unavailable.php" => new ManagedReleaseConfiguration( 'unavailable', 'unavailable.php' ),
				)
			),
			new RuntimeUpdaterLock(),
			$providers,
			new RepositorySourceGuard( $database, $this->createStub( Database::class ) ),
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);

		$registrar->register();

		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'plugin', 'available/available.php' ) );
		self::assertNull( $registrar->target( 'plugin', 'unavailable/unavailable.php' ) );
		self::assertSame( 'repository_source_unavailable', $registrar->failure_code( 'plugin', 'unavailable/unavailable.php' ) );
	}

	public function test_registrar_isolates_an_invalid_target(): void {
		$valid   = $this->package( 'plugin', 'valid/valid.php', 'valid', DeploymentPolicy::MANUAL );
		$invalid = $this->package( 'plugin', 'invalid/invalid.php', 'invalid', DeploymentPolicy::MANUAL, provider: 'bb' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'valid/valid.php'     => $valid,
				'invalid/invalid.php' => $invalid,
			)
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0valid/valid.php"     => new ManagedReleaseConfiguration( 'valid', 'valid.php' ),
				"plugin\0invalid/invalid.php" => new ManagedReleaseConfiguration( 'invalid', 'invalid.php' ),
			)
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				target_factory: static fn ( mixed ...$options ): object => new RuntimeUpdaterFacade( $options )
			)
		);

		$registrar->register();

		self::assertNotNull( $registrar->target( 'plugin', 'valid/valid.php' ) );
		self::assertNull( $registrar->target( 'plugin', 'invalid/invalid.php' ) );
		self::assertSame( 'target_registration_failed', $registrar->failure_code( 'plugin', 'invalid/invalid.php' ) );
	}

	public function test_registrar_quarantines_nested_legacy_plugin_and_theme_and_suppresses_their_offers(): void {
		$plugin  = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			subdirectory: 'packages/example'
		);
		$theme   = $this->package(
			'theme',
			'example-theme',
			'example-theme',
			DeploymentPolicy::MANUAL,
			subdirectory: 'themes/example',
			repository_id: 'nested-theme-repository'
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $plugin ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $plugin );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $theme ) );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $theme );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(
				array(
					"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ),
					"theme\0example-theme"           => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ),
				)
			),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		$registrar->register();
		$plugin_offers = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array() ) );
		$theme_offers  = (object) array( 'response' => array( 'example-theme' => (object) array() ) );

		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertNull( $registrar->target( 'theme', 'example-theme' ) );
		self::assertSame( 'subdirectory_not_supported', $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertSame( 'subdirectory_not_supported', $registrar->failure_code( 'theme', 'example-theme' ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $plugin_offers )->response );
		self::assertArrayNotHasKey( 'example-theme', $registrar->suppress_unauthorized_theme_offers( $theme_offers )->response );
	}

	public function test_registrar_rejects_aprovider_target_that_returns_false(): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$target = new RuntimeUpdaterFacade();
		$target->fail_registration();
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(
				array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
				target_factory: static fn ( mixed ...$options ): RuntimeUpdaterFacade => $target
			)
		);
		$registrar->register();

		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertSame( 'target_registration_failed', $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ) );
	}

	public function test_real_installed_identity_rejects_wrong_configuration_at_registration_and_fresh_fence(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$this->repository_rows = array();
			$identifier            = 'plugin' === $type ? 'example/example.php' : 'example-theme';
			$root                  = 'plugin' === $type ? 'example' : 'example-theme';
			$header                = 'plugin' === $type ? 'example.php' : 'style.css';
			$this->package( $type, $identifier, $root, DeploymentPolicy::MANUAL ); // Seed the source guard's management row.
			$reflection = new \ReflectionClass( 'plugin' === $type ? \RAN\Plugin::class : \RAN\Theme::class );
			$package    = $reflection->newInstanceWithoutConstructor();
			$reflection->getProperty( 'plugin' === $type ? 'file' : 'stylesheet' )->setValue( $package, $identifier );
			$package->set_repository( new ManagedRepository( 'gh', 'owner/example', '123456789', 'main' ) );
			$package->set_adoption_token( 'gh:123456789:11111111-1111-4111-8111-111111111111' );
			$package->set_source( PackageSource::RELEASE_ASSET, 1 );
			$package->set_deployment_policy( DeploymentPolicy::MANUAL );
			$plugins = $this->createStub( PluginRepository::class );
			$themes  = $this->createStub( ThemeRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( 'plugin' === $type ? array( $identifier => $package ) : array() );
			$themes->method( 'all_deployment_themes' )->willReturn( 'theme' === $type ? array( $identifier => $package ) : array() );
			if ( 'plugin' === $type ) {
				$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			} else {
				$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
			}
			$store     = new RuntimeReleaseStore( array( $type . "\0" . $identifier => new ManagedReleaseConfiguration( strtoupper( $root ), $header ) ) );
			$lock      = new RuntimeUpdaterLock();
			$registrar = $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() );
			$registrar->register();
			self::assertNull( $registrar->target( $type, $identifier ) );
			$store->replace_configuration( $type, $identifier, new ManagedReleaseConfiguration( $root, $header ) );
			$registrar = $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() );
			$registrar->register();
			self::assertNotNull( $registrar->target( $type, $identifier ) );
			$extra = array(
				$type    => $identifier,
				'action' => 'update',
				'type'   => $type,
			);
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
			$store->replace_configuration( $type, $identifier, new ManagedReleaseConfiguration( 'different', $header ) );
			$this->assert_native_authority_error( $registrar->fence_native_mutation( false, $extra ) );
			self::assertSame( array( '1700000002' ), $lock->releases );
		}
	}

	public function test_facade_projects_neutral_target_offers_and_validation_failures(): void {
		$package = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $package ) );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$store   = new RuntimeReleaseStore(
			array(
				"theme\0example-theme" => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ),
			)
		);
		$updater = new class() {
			public function register(): bool {
				return true;
			}

			/** @var array<string, mixed> */
			public array $current_status = array(
				'state'                => 'active',
				'declaration_accepted' => true,
				'hooks_registered'     => true,
				'code'                 => 'target_active',
				'native'               => array(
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
				),
			);

			/** @return array<string, int|string|null> */
			public function status(): array {
				return $this->current_status;
			}
		};
		$target  = new \RAN\WordPress\ManagedReleaseNativeTarget(
			new \RAN\WordPress\ManagedReleaseUpdaterRegistrar(
				new class() {
					public function theme( mixed ...$arguments ): object {
						unset( $arguments );

						return new \stdClass();
					}
				}
			),
			'github',
			'theme',
			'/wordpress/wp-content/themes/example-theme/style.css',
			'owner/example-theme',
			'123456789',
			'stable',
			'manual'
		);
		( new \ReflectionProperty( \RAN\WordPress\ManagedReleaseNativeTarget::class, 'updater' ) )->setValue( $target, $updater );
		self::assertTrue( $target->status()->active );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			$this->release_metadata_registry( target_factory: static fn ( mixed ...$options ): object => $target )
		);
		$registrar->register();
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'theme', 'example-theme' ), $registrar->failure_code( 'theme', 'example-theme' ) );
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		$offer = $facade->status( 'theme', 'example-theme' );

		self::assertSame( '2.0.0', $offer->latest_version() );
		self::assertTrue( $offer->update_available() );
		self::assertSame( '', $offer->failure_code() );

		$updater->current_status = array(
			'state'                => 'active',
			'declaration_accepted' => true,
			'hooks_registered'     => true,
			'code'                 => 'target_active',
			'native'               => array(
				'candidate_tag'             => 'v2.0.0',
				'candidate_validation_code' => 'archive_header_missing',
				'candidate_version'         => '2.0.0',
				'candidate_header_version'  => null,
				'failure_code'              => null,
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
				'last_native_outcome'       => null,
				'offered_release_identity'  => null,
				'offered_version'           => null,
				'relationship'              => 'newer',
			),
		);

		$failure = $facade->status( 'theme', 'example-theme' );

		self::assertSame( '2.0.0', $failure->latest_version() );
		self::assertFalse( $failure->update_available() );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_HEADER_MISSING, $failure->failure_code() );
	}

	public function test_refresh_reports_removed_release_configuration_without_running_the_updater(): void {
		$package = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$store     = new class() extends ManagedReleaseStore {
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of configuration retains the production method contract; these inputs do not affect this controlled result.
			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				throw new InvalidArgumentException( 'Retired release configuration.' );
			}
		};
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		$result = $facade->refresh( 'theme', 'example-theme', 1 );

		self::assertFalse( $result->successful() );
		self::assertSame( 'release_configuration_invalid', $result->code() );
	}

	public function test_refresh_rejects_missing_registered_target_before_running_the_updater(): void {
		$package = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$store     = new RuntimeReleaseStore(
			array( "theme\0example-theme" => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ) )
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		$result = $facade->refresh( 'theme', 'example-theme', 1 );

		self::assertFalse( $result->successful() );
		self::assertSame( 'source_changed', $result->code() );
	}

	public function test_branch_statuses_project_safe_local_state_without_passive_preflight(): void {
		$package = $this->package(
			'plugin',
			'branch/branch.php',
			'branch',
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
			$this->release_metadata_registry()
		);
		$preflight_calls = 0;
		$lock            = new RuntimeUpdaterLock();
		$providers       = $this->release_metadata_registry(
			list_releases: static function () use ( &$preflight_calls ): RepositoryReleaseCandidateList {
				++$preflight_calls;

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		$this->install_update_uri_fixture( 'plugin', 'branch/branch.php' );
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers
		);

		$statuses = $facade->statuses(
			'plugin',
			array( 'branch/branch.php' )
		);
		$status   = $facade->status( 'plugin', 'branch/branch.php' );

		self::assertSame( 0, $preflight_calls );
		self::assertSame( 'branch', $statuses['branch/branch.php']->source() );
		self::assertSame( 'stable', $statuses['branch/branch.php']->channel() );
		self::assertTrue( $statuses['branch/branch.php']->eligible() );
		self::assertNull( $statuses['branch/branch.php']->preflight() );
		self::assertSame( 'branch', $statuses['branch/branch.php']->package_root() );
		self::assertSame( '1.0.0', $statuses['branch/branch.php']->installed_version() );
		self::assertSame( '', $statuses['branch/branch.php']->latest_version() );
		self::assertFalse( $statuses['branch/branch.php']->update_available() );
		self::assertNull( $status->preflight() );
		self::assertSame( '', $status->latest_version() );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
	}

	public function test_release_action_nonces_are_bound_to_the_source_revision(): void {
		$facade = $this->nonce_facade();

		self::assertSame(
			'ran-booster-release-tracking-refresh-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111',
			$facade->nonce_action( 'refresh', 'plugin', 'example/example.php', 1 )
		);
		self::assertNotSame(
			$facade->nonce_action( 'refresh', 'plugin', 'example/example.php', 1 ),
			$facade->nonce_action( 'refresh', 'plugin', 'example/example.php', 2 )
		);
		self::assertSame(
			'ran-booster-release-tracking-change_channel-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111',
			$facade->nonce_action( 'change_channel', 'plugin', 'example/example.php', 1 )
		);
	}

	public function test_release_managed_status_projects_candidate_mismatch_without_offering_an_update(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
				target_factory: static fn ( mixed ...$options ): object => new RuntimeUpdaterFacade(
					diagnostics: array(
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
				)
			)
		);
		$registrar->register();
		$this->install_update_uri_fixture( 'plugin', 'example/example.php' );
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		$status = $facade->status( 'plugin', 'example/example.php' );

		self::assertSame( 'release_version_mismatch', $status->failure_code() );
		self::assertFalse( $status->update_available() );
		self::assertNotNull( $status->preflight() );
		self::assertSame( 'v2.1.0', $status->preflight()->release_tag() );
		self::assertSame( '2.0.0', $status->preflight()->package_header_version() );
	}

	/** @param array<string, mixed> $diagnostics */
	private function release_status_for_diagnostics( array $diagnostics ): \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
				target_factory: static fn ( mixed ...$options ): object => new RuntimeUpdaterFacade( diagnostics: $diagnostics )
			)
		);
		$registrar->register();
		$this->install_update_uri_fixture( 'plugin', 'example/example.php' );
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		return $facade->status( 'plugin', 'example/example.php' );
	}

	public function test_release_managed_status_treats_a_candidate_that_is_not_newer_as_a_completed_check_with_nothing_to_offer(): void {
		foreach ( array( 'same', 'older' ) as $relationship ) {
			$status = $this->release_status_for_diagnostics(
				array(
					'state'                => 'ready',
					'code'                 => 'release_available',
					'offered_version'      => null,
					'last_check'           => 1790000000,
					'version_relationship' => $relationship,
					'candidate_validation' => array(
						'code'                   => 'github_updater_release_incompatible',
						'release_tag'            => 'v2.0.0',
						'release_version'        => '2.0.0',
						'package_header_version' => '',
					),
				)
			);

			self::assertSame( '', $status->failure_code(), $relationship );
			self::assertFalse( $status->update_available(), $relationship );
			self::assertNull( $status->preflight(), $relationship );
			self::assertNotSame( '', $status->last_checked_at(), $relationship );
		}
	}

	public function test_release_managed_status_still_reports_a_newer_candidate_that_failed_eligibility(): void {
		$status = $this->release_status_for_diagnostics(
			array(
				'state'                => 'ready',
				'code'                 => 'release_available',
				'offered_version'      => null,
				'last_check'           => 1790000000,
				'version_relationship' => 'newer',
				'candidate_validation' => array(
					'code'                   => 'github_updater_release_incompatible',
					'release_tag'            => 'v3.0.0',
					'release_version'        => '3.0.0',
					'package_header_version' => '',
				),
			)
		);

		self::assertSame( 'release_unavailable', $status->failure_code() );
		self::assertNotNull( $status->preflight() );
		self::assertSame( 'release_incompatible', $status->preflight()->reason_code() );
	}

	private function nonce_facade(): NativeReleaseTrackingFacade {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL ) );
		$themes = $this->createStub( ThemeRepository::class );
		$store  = new RuntimeReleaseStore();

		return $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar(
				$plugins,
				$themes,
				$store,
				new RuntimeUpdaterLock(),
				$this->release_metadata_registry()
			),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
	}
}
