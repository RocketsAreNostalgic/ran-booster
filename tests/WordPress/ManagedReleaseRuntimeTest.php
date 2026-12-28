<?php
/**
 * Runtime integration tests for managed release configuration, registration, quarantine, neutral target offers, and status projection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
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

	/** @return array<string, array{?string, string, string}> */
	public static function provide_canonical_configurations(): array {
		return array(
			'default stable' => array(
				null,
				'stable',
				'{"channel":"stable","package_root":"example","metadata_file":"example.php"}',
			),
			'prerelease'     => array(
				'prerelease',
				'prerelease',
				'{"channel":"prerelease","package_root":"example","metadata_file":"example.php"}',
			),
		);
	}

	#[DataProvider( 'provide_canonical_configurations' )]
	public function test_configuration_uses_canonical_json_for_channel(
		?string $channel_arg,
		string $expected_channel,
		string $expected_json
	): void {
		$configuration = null === $channel_arg
			? new ManagedReleaseConfiguration( 'example', 'example.php' )
			: new ManagedReleaseConfiguration( 'example', 'example.php', $channel_arg );

		self::assertSame( $expected_json, $configuration->to_json() );
		self::assertSame( $configuration->to_array(), ManagedReleaseConfiguration::from_json( $expected_json )->to_array() );
		self::assertSame( $expected_channel, $configuration->channel() );
		self::assertSame( $expected_channel, ManagedReleaseConfiguration::from_json( $expected_json )->channel() );
	}

	/** @return array<string, array{string}> */
	public static function provide_invalid_configuration_json(): array {
		return array(
			'non-canonical whitespace'     => array( '{ "channel":"stable","package_root":"example","metadata_file":"example.php"}' ),
			'removed asset_prefix'         => array( '{"channel":"stable","package_root":"example","metadata_file":"example.php","asset_prefix":"example"}' ),
			'removed manifest_public_keys' => array( '{"channel":"stable","package_root":"example","metadata_file":"example.php","manifest_public_keys":{"current":"unused"}}' ),
		);
	}

	#[DataProvider( 'provide_invalid_configuration_json' )]
	public function test_configuration_rejects_non_canonical_and_removed_json( string $json ): void {
		$this->expectException( InvalidArgumentException::class );
		ManagedReleaseConfiguration::from_json( $json );
	}

	/** @return array<string, array{string, string, string}> */
	public static function provide_invalid_configuration_arguments(): array {
		return array(
			'package root traversal'  => array( '../example', 'example.php', 'stable' ),
			'metadata file traversal' => array( 'example', '../example.php', 'stable' ),
			'invalid channel'         => array( 'example', 'example.php', 'preview' ),
		);
	}

	#[DataProvider( 'provide_invalid_configuration_arguments' )]
	public function test_configuration_rejects_traversal_and_invalid_channel(
		string $package_root,
		string $metadata_file,
		string $channel
	): void {
		$this->expectException( InvalidArgumentException::class );
		new ManagedReleaseConfiguration( $package_root, $metadata_file, $channel );
	}

	public function test_eligibility_uses_the_selected_providers_release_metadata_facet(): void {
		$package   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, provider: 'vendor-fixture', source: PackageSource::BRANCH );
		$plugins   = $this->plugin_repo( single: $package );
		$themes    = $this->theme_repo();
		$store     = new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry( 'vendor-fixture', 'https://vendor.example/' );
		$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $providers );
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN, 'https://vendor.example/owner/example' );

		$status = $this->build_facade( $plugins, $themes, $store, $providers, registrar: $registrar )->status( 'plugin', self::NATIVE_PLUGIN );
		self::assertTrue( $status->eligible() );
		self::assertSame( 'https://vendor.example/owner/example', $status->eligibility()->expected_update_uri() );

		foreach ( array( new ProviderRegistry(), $this->metadata_only_registry( 'vendor-fixture', 'https://vendor.example/' ) ) as $registry ) {
			$rejected = $this->build_facade( $plugins, $themes, $store, $registry, registrar: $registrar )->status( 'plugin', self::NATIVE_PLUGIN );
			self::assertSame( ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER, $rejected->eligibility()->code() );
		}
	}

	public function test_invalid_installed_plugin_header_refuses_before_metadata_read(): void {
		$identifier = 'example/' . str_repeat( 'a', 101 ) . '.php';
		$package    = $this->real_package( 'plugin', $identifier, PackageSource::BRANCH );
		$lock       = new RuntimeUpdaterLock();

		$GLOBALS['ran_booster_test_file_data_calls'] = array();

		$status = $this->build_facade( $this->plugin_repo( single: $package ), $this->theme_repo(), new RuntimeReleaseStore(), lock: $lock )
			->status( 'plugin', $identifier );

		self::assertSame( ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY, $status->eligibility()->code() );
		self::assertSame( array(), $GLOBALS['ran_booster_test_file_data_calls'] );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_registrar_registers_provider_owned_plugin_and_theme_targets_with_mapped_policies(): void {
		$plugin   = $this->package( 'plugin', 'installed-example/example.php', 'installed-example', DeploymentPolicy::MANUAL, true, 'profile_1', repository_id: 'plugin-repository' );
		$disabled = $this->package( 'plugin', 'disabled/disabled.php', 'disabled', DeploymentPolicy::DISABLED, repository_id: 'disabled-repository' );
		$theme    = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::AUTOMATIC, repository_id: 'theme-repository' );
		$store    = new RuntimeReleaseStore(
			array(
				"plugin\0installed-example/example.php" => new ManagedReleaseConfiguration( 'installed-example', 'example.php' ),
				"plugin\0disabled/disabled.php"         => new ManagedReleaseConfiguration( 'disabled', 'disabled.php' ),
				"theme\0example-theme"                  => new ManagedReleaseConfiguration( 'example-theme', 'style.css', 'prerelease' ),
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
		$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry( target_factory: $factory ) );

		$registrar->register();

		self::assertCount( 3, $targets );
		self::assertSame( 'plugin', $targets[0]['targetType'] );
		self::assertSame( rtrim( WP_PLUGIN_DIR, '/\\' ) . '/installed-example/example.php', $targets[0]['plugin_file'] );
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

	public function test_registrar_keeps_preview_track_policy_active_on_production(): void {
		$had_env     = array_key_exists( 'ran_booster_test_environment_type', $GLOBALS );
		$prev_env    = $GLOBALS['ran_booster_test_environment_type'] ?? null;
		$had_home    = array_key_exists( 'ran_booster_test_home_url', $GLOBALS );
		$prev_home   = $GLOBALS['ran_booster_test_home_url'] ?? null;
		$had_options = array_key_exists( 'ran_booster_storage_test_options', $GLOBALS );
		$prev_opts   = $GLOBALS['ran_booster_storage_test_options'] ?? null;

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		$GLOBALS['ran_booster_storage_test_options']  = array();
		try {
			self::assertFalse( PackageSourceGate::is_development_site() );
			$plugin    = $this->package( 'plugin', 'stable/stable.php', 'stable', DeploymentPolicy::MANUAL, repository_id: 'stable-repository' );
			$theme     = $this->package( 'theme', 'preview-theme', 'preview-theme', DeploymentPolicy::AUTOMATIC, repository_id: 'preview-repository' );
			$store     = new RuntimeReleaseStore(
				array(
					"plugin\0stable/stable.php" => new ManagedReleaseConfiguration( 'stable', 'stable.php' ),
					"theme\0preview-theme"      => new ManagedReleaseConfiguration( 'preview-theme', 'style.css', 'prerelease' ),
				)
			);
			$targets   = array();
			$registrar = $this->registrar(
				$this->plugin_repo( array( 'stable/stable.php' => $plugin ) ),
				$this->theme_repo( array( 'preview-theme' => $theme ) ),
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
		} finally {
			if ( $had_env ) {
				$GLOBALS['ran_booster_test_environment_type'] = $prev_env;
			} else {
				unset( $GLOBALS['ran_booster_test_environment_type'] );
			}
			if ( $had_home ) {
				$GLOBALS['ran_booster_test_home_url'] = $prev_home;
			} else {
				unset( $GLOBALS['ran_booster_test_home_url'] );
			}
			if ( $had_options ) {
				$GLOBALS['ran_booster_storage_test_options'] = $prev_opts;
			} else {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			}
		}
	}

	public function test_registrar_quarantines_every_legacy_release_target_for_one_repository(): void {
		$plugin    = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		$theme     = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::DISABLED );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ),
				"theme\0example-theme"           => new ManagedReleaseConfiguration( 'example-theme', 'style.css', 'prerelease' ),
			)
		);
		$targets   = array();
		$registrar = $this->registrar(
			$this->plugin_repo( array( self::NATIVE_PLUGIN => $plugin ) ),
			$this->theme_repo( array( 'example-theme' => $theme ) ),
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
		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertNull( $registrar->target( 'theme', 'example-theme' ) );
		self::assertSame( 'repository_release_owner_exists', $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertSame( 'repository_release_owner_exists', $registrar->failure_code( 'theme', 'example-theme' ) );
	}

	// Isolated from CoreSelfUpdateCheckWordPressFunctions.php, which defines RAN\WordPress\add_action() in the shared process.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_keeps_fences_and_quarantines_conflicts_when_plugin_repository_read_fails(): void {
		$theme = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$this->package( 'plugin', 'branch/branch.php', 'branch', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$registrar = $this->registrar(
			$this->plugin_repo( list_failure: new \RuntimeException( 'read failed' ) ),
			$this->theme_repo( array( 'example-theme' => $theme ) ),
			new RuntimeReleaseStore( array( "theme\0example-theme" => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ) ) ),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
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

	public function test_registrar_quarantines_only_the_package_whose_repository_source_read_fails(): void {
		$available   = $this->package( 'plugin', 'available/available.php', 'available', DeploymentPolicy::MANUAL );
		$unavailable = $this->package( 'plugin', 'unavailable/unavailable.php', 'unavailable', DeploymentPolicy::MANUAL, provider_repository_id: 'unavailable' );
		$database    = new class() {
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
				if ( 'unavailable' === $arguments[2] ) {
					throw new \RuntimeException( 'repository source unavailable' );
				}

				return array();
			}
		};
		$providers   = $this->release_metadata_registry();
		$registrar   = new ManagedReleaseTargetRegistrar(
			$this->plugin_repo(
				array(
					'available/available.php'     => $available,
					'unavailable/unavailable.php' => $unavailable,
				)
			),
			$this->theme_repo(),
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
		$valid     = $this->package( 'plugin', 'valid/valid.php', 'valid', DeploymentPolicy::MANUAL );
		$invalid   = $this->package( 'plugin', 'invalid/invalid.php', 'invalid', DeploymentPolicy::MANUAL, provider: 'bb' );
		$registrar = $this->registrar(
			$this->plugin_repo(
				array(
					'valid/valid.php'     => $valid,
					'invalid/invalid.php' => $invalid,
				)
			),
			$this->theme_repo(),
			new RuntimeReleaseStore(
				array(
					"plugin\0valid/valid.php"     => new ManagedReleaseConfiguration( 'valid', 'valid.php' ),
					"plugin\0invalid/invalid.php" => new ManagedReleaseConfiguration( 'invalid', 'invalid.php' ),
				)
			),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		$registrar->register();

		self::assertNotNull( $registrar->target( 'plugin', 'valid/valid.php' ) );
		self::assertNull( $registrar->target( 'plugin', 'invalid/invalid.php' ) );
		self::assertSame( 'target_registration_failed', $registrar->failure_code( 'plugin', 'invalid/invalid.php' ) );
	}

	public function test_registrar_quarantines_nested_legacy_plugin_and_theme_and_suppresses_their_offers(): void {
		$plugin    = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, subdirectory: 'packages/example' );
		$theme     = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL, subdirectory: 'themes/example', repository_id: 'nested-theme-repository' );
		$registrar = $this->registrar(
			$this->plugin_repo( array( self::NATIVE_PLUGIN => $plugin ), $plugin ),
			$this->theme_repo( array( 'example-theme' => $theme ), $theme ),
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
		$target  = new RuntimeUpdaterFacade();
		$target->fail_registration();
		$registrar = $this->registrar(
			$this->plugin_repo( array( self::NATIVE_PLUGIN => $package ) ),
			$this->theme_repo(),
			new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) ),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry( target_factory: self::fixed_target_factory( $target ) )
		);

		$registrar->register();

		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertSame( 'target_registration_failed', $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ) );
	}

	/** @return array<string, array{'plugin'|'theme', string, string, string}> */
	public static function provide_installed_identity_targets(): array {
		return array(
			'plugin' => array( 'plugin', self::NATIVE_PLUGIN, 'example', 'example.php' ),
			'theme'  => array( 'theme', 'example-theme', 'example-theme', 'style.css' ),
		);
	}

	/** @param 'plugin'|'theme' $type */
	#[DataProvider( 'provide_installed_identity_targets' )]
	public function test_real_installed_identity_rejects_wrong_configuration_at_registration_and_fresh_fence(
		string $type,
		string $identifier,
		string $root,
		string $header
	): void {
		$this->package( $type, $identifier, $root, DeploymentPolicy::MANUAL ); // Seed the source guard's management row.
		$package = $this->real_package( $type, $identifier, PackageSource::RELEASE_ASSET, 'gh:123456789:11111111-1111-4111-8111-111111111111' );
		$plugins = 'plugin' === $type ? $this->plugin_repo( array( $identifier => $package ), $package ) : $this->plugin_repo();
		$themes  = 'theme' === $type ? $this->theme_repo( array( $identifier => $package ), $package ) : $this->theme_repo();
		$store   = new RuntimeReleaseStore( array( $type . "\0" . $identifier => new ManagedReleaseConfiguration( strtoupper( $root ), $header ) ) );
		$lock    = new RuntimeUpdaterLock();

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

	public function test_facade_projects_neutral_target_offers_and_validation_failures(): void {
		$package = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$plugins = $this->plugin_repo();
		$themes  = $this->theme_repo( array( 'example-theme' => $package ), $package );
		$store   = new RuntimeReleaseStore( array( "theme\0example-theme" => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ) ) );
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
		$target  = new ManagedReleaseNativeTarget(
			new ManagedReleaseUpdaterRegistrar(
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
		( new \ReflectionProperty( ManagedReleaseNativeTarget::class, 'updater' ) )->setValue( $target, $updater );
		self::assertTrue( $target->status()->active );

		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry( target_factory: self::fixed_target_factory( $target ) )
		);
		$registrar->register();
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'theme', 'example-theme' ), $registrar->failure_code( 'theme', 'example-theme' ) );
		$facade = $this->build_facade( $plugins, $themes, $store, registrar: $registrar );

		$offer = $facade->status( 'theme', 'example-theme' );
		self::assertSame( '2.0.0', $offer->latest_version() );
		self::assertTrue( $offer->update_available() );
		self::assertSame( '', $offer->failure_code() );

		$updater->current_status['native'] = array_replace(
			$native,
			array(
				'candidate_validation_code' => 'archive_header_missing',
				'candidate_header_version'  => null,
				'offered_release_identity'  => null,
				'offered_version'           => null,
			)
		);

		$failure = $facade->status( 'theme', 'example-theme' );
		self::assertSame( '2.0.0', $failure->latest_version() );
		self::assertFalse( $failure->update_available() );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_HEADER_MISSING, $failure->failure_code() );
	}

	public function test_refresh_reports_removed_release_configuration_without_running_the_updater(): void {
		$package = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$store   = new class() extends ManagedReleaseStore {
			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				unset( $type, $identifier );

				throw new InvalidArgumentException( 'Retired release configuration.' );
			}
		};

		$result = $this->build_facade( $this->plugin_repo(), $this->theme_repo( single: $package ), $store )
			->refresh( 'theme', 'example-theme', 1 );

		self::assertFalse( $result->successful() );
		self::assertSame( 'release_configuration_invalid', $result->code() );
	}

	public function test_refresh_rejects_missing_registered_target_before_running_the_updater(): void {
		$package = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$store   = new RuntimeReleaseStore( array( "theme\0example-theme" => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ) ) );

		$result = $this->build_facade( $this->plugin_repo(), $this->theme_repo( single: $package ), $store )
			->refresh( 'theme', 'example-theme', 1 );

		self::assertFalse( $result->successful() );
		self::assertSame( 'source_changed', $result->code() );
	}

	public function test_branch_statuses_project_safe_local_state_without_passive_preflight(): void {
		$package         = $this->package( 'plugin', 'branch/branch.php', 'branch', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$preflight_calls = 0;
		$lock            = new RuntimeUpdaterLock();
		$providers       = $this->release_metadata_registry(
			list_releases: static function () use ( &$preflight_calls ): RepositoryReleaseCandidateList {
				++$preflight_calls;

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		$this->install_update_uri_fixture( 'plugin', 'branch/branch.php' );
		$facade = $this->build_facade( $this->plugin_repo( single: $package ), $this->theme_repo(), new RuntimeReleaseStore(), $providers, $lock );

		$statuses = $facade->statuses( 'plugin', array( 'branch/branch.php' ) );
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
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$facade  = $this->build_facade( $this->plugin_repo( single: $package ), $this->theme_repo(), new RuntimeReleaseStore() );

		self::assertSame(
			'ran-booster-release-tracking-refresh-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111',
			$facade->nonce_action( 'refresh', 'plugin', self::NATIVE_PLUGIN, 1 )
		);
		self::assertNotSame(
			$facade->nonce_action( 'refresh', 'plugin', self::NATIVE_PLUGIN, 1 ),
			$facade->nonce_action( 'refresh', 'plugin', self::NATIVE_PLUGIN, 2 )
		);
		self::assertSame(
			'ran-booster-release-tracking-change_channel-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111',
			$facade->nonce_action( 'change_channel', 'plugin', self::NATIVE_PLUGIN, 1 )
		);
	}

	public function test_release_managed_status_projects_candidate_mismatch_without_offering_an_update(): void {
		$status = $this->release_status_for_diagnostics(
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

		self::assertSame( 'release_version_mismatch', $status->failure_code() );
		self::assertFalse( $status->update_available() );
		self::assertNotNull( $status->preflight() );
		self::assertSame( 'v2.1.0', $status->preflight()->release_tag() );
		self::assertSame( '2.0.0', $status->preflight()->package_header_version() );
	}

	/** @return array<string, array{string}> */
	public static function provide_non_newer_relationships(): array {
		return array(
			'same'  => array( 'same' ),
			'older' => array( 'older' ),
		);
	}

	#[DataProvider( 'provide_non_newer_relationships' )]
	public function test_release_managed_status_treats_a_candidate_that_is_not_newer_as_a_completed_check_with_nothing_to_offer(
		string $relationship
	): void {
		$status = $this->release_status_for_diagnostics( self::incompatible_candidate_diagnostics( $relationship, '2.0.0' ) );

		self::assertSame( '', $status->failure_code(), $relationship );
		self::assertFalse( $status->update_available(), $relationship );
		self::assertNull( $status->preflight(), $relationship );
		self::assertNotSame( '', $status->last_checked_at(), $relationship );
	}

	public function test_release_managed_status_still_reports_a_newer_candidate_that_failed_eligibility(): void {
		$status = $this->release_status_for_diagnostics( self::incompatible_candidate_diagnostics( 'newer', '3.0.0' ) );

		self::assertSame( 'release_unavailable', $status->failure_code() );
		self::assertNotNull( $status->preflight() );
		self::assertSame( 'release_incompatible', $status->preflight()->reason_code() );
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
		$plugins   = $this->plugin_repo( array( self::NATIVE_PLUGIN => $package ), $package );
		$themes    = $this->theme_repo();
		$store     = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry( target_factory: self::fixed_target_factory( new RuntimeUpdaterFacade( diagnostics: $diagnostics ) ) )
		);
		$registrar->register();
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );

		return $this->build_facade( $plugins, $themes, $store, registrar: $registrar )->status( 'plugin', self::NATIVE_PLUGIN );
	}

	/** @param array<string, Package> $deployment */
	private function plugin_repo(
		array $deployment = array(),
		?Package $single = null,
		?\Throwable $list_failure = null
	): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		if ( null !== $list_failure ) {
			$plugins->method( 'all_deployment_plugins' )->willThrowException( $list_failure );
		} else {
			$plugins->method( 'all_deployment_plugins' )->willReturn( $deployment );
		}
		if ( null !== $single ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $single );
		}

		return $plugins;
	}

	/** @param array<string, Package> $deployment */
	private function theme_repo( array $deployment = array(), ?Package $single = null ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( $deployment );
		if ( null !== $single ) {
			$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $single );
		}

		return $themes;
	}

	private function build_facade(
		PluginRepository $plugins,
		ThemeRepository $themes,
		ManagedReleaseStore $store,
		?ProviderRegistry $providers = null,
		?RuntimeUpdaterLock $lock = null,
		?ManagedReleaseTargetRegistrar $registrar = null
	): NativeReleaseTrackingFacade {
		$providers ??= $this->release_metadata_registry();
		$lock      ??= new RuntimeUpdaterLock();
		$registrar ??= $this->registrar( $plugins, $themes, $store, $lock, $providers );

		return $this->facade( $plugins, $themes, $store, $registrar, $lock, $providers );
	}

	/** @param 'plugin'|'theme' $type */
	private function real_package(
		string $type,
		string $identifier,
		PackageSource $source,
		?string $adoption_token = null
	): Package {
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

	/** @return \Closure(mixed ...): object */
	private static function fixed_target_factory( object $target ): \Closure {
		return static function ( mixed ...$options ) use ( $target ): object {
			unset( $options );

			return $target;
		};
	}
}
