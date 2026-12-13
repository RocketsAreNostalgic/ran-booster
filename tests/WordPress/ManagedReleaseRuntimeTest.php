<?php
/**
 * Runtime integration tests for ManagedReleaseTargetRegistrar and release check Activity rows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

require_once __DIR__ . '/ManagedReleaseRuntimeWordPressFunctions.php';
require_once __DIR__ . '/RuntimeReleaseStore.php';
require_once __DIR__ . '/RuntimeUpdaterFacade.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';
require_once __DIR__ . '/../Activity/InMemoryActivityConnection.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Storage/StorageTestEnvironment.php';
require_once __DIR__ . '/RuntimeReleaseProvider.php';
require_once __DIR__ . '/../Support/WPError.php';
require_once __DIR__ . '/../Support/WordPressUpgraderSkins.php';
require_once __DIR__ . '/../Support/InMemoryPublicRepositoryLookupProfileStore.php';
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Portability/WpPusherCoexistenceWordPressFunctions.php';
require_once __DIR__ . '/../Support/PackageInstalledActionRecorder.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\BoosterGitHubProvider\V1\GitHubReleaseNativeTarget;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\Database;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseRepositorySourceUnavailable;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseSubdirectoryNotSupported;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ManagedReleaseRuntimeTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;


	/** @var array<string, \stdClass> Exact persistent rows represented by this test's packages. */
	private array $repository_rows = array();

	private const NATIVE_PLUGIN = 'example/example.php';
	private const NATIVE_EXTRA  = array(
		'plugin' => self::NATIVE_PLUGIN,
		'action' => 'update',
		'type'   => 'plugin',
	);

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		// Model the elected comparator; this suite stubs the rest of the updater runtime.
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$this->start_log_capture();
		Recorder::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset( $GLOBALS['ran_booster_runtime_action'], $GLOBALS['ran_booster_runtime_actions'], $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
		Recorder::reset();
	}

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
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry( 'vendor-fixture', 'https://vendor.example/' ),
			metadata_eligible: static fn (): bool => true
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
			new ProviderRegistry(),
			metadata_eligible: static fn (): bool => true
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
			$this->metadata_only_registry( 'vendor-fixture', 'https://vendor.example/' ),
			metadata_eligible: static fn (): bool => true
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
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->release_metadata_registry();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$reads     = 0;
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			metadata_eligible: static function () use ( &$reads ): bool {
				++$reads;
				return true;
			}
		);
		$status    = $facade->status( 'plugin', $identifier );
		self::assertSame( ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY, $status->eligibility()->code() );
		self::assertSame( 0, $reads );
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
		self::assertInstanceOf( RuntimeUpdaterFacade::class, $registrar->target( 'plugin', 'installed-example/example.php' ) );
		self::assertInstanceOf( RuntimeUpdaterFacade::class, $registrar->target( 'theme', 'example-theme' ) );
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
			$this->release_metadata_registry(
				target_factory: static fn ( mixed ...$options ): object => new RuntimeUpdaterFacade( $options )
			),
			new RepositorySourceGuard( $database, $this->createStub( Database::class ) )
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

	public function test_manual_native_update_holds_existing_lock_through_completion(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL )
		);
		$upgrader             = new \stdClass();

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertSame( 1, $lock->acquires );

		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		// Ownership is read before and after the authority reads.
		self::assertSame( 2, $lock->token_reads );
		$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );

		self::assertSame( array(), $lock->releases );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_manual_native_update_holds_lock_until_after_shutdown_restoration(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL )
		);
		$extra                = array_merge(
			self::NATIVE_EXTRA,
			array(
				'temp_backup' => array( 'slug' => 'example' ),
			)
		);
		$upgrader             = (object) array(
			'result' => array(),
			'skin'   => (object) array(
				'result' => new \WP_Error( 'install_failed', 'failed' ),
			),
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, $extra ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $extra ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$registrar->complete_native_mutation( $upgrader, $extra );

		self::assertSame( array(), $lock->releases );
		// Only Release's private finalization after restoration may complete ownership.
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_booster_shutdown_work_finishes_before_a_held_activity_listener_can_throw(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		$extra                = array_merge( self::NATIVE_EXTRA, array( 'temp_backup' => array( 'slug' => 'example' ) ) );
		$upgrader             = (object) array(
			'result' => array(),
			'skin'   => (object) array( 'result' => new \WP_Error( 'install_failed', 'failed' ) ),
		);
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, $extra ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $extra ) );
		// WordPress may still restore a failed update, so its lock is released at shutdown.
		$registrar->complete_native_mutation( $upgrader, $extra );
		self::assertSame( array(), $lock->releases );
		$invalidated = new \ArrayObject();
		[ $facade ]  = $this->switch_facade(
			static fn (): string => 'failed',
			invalidate_native: static function ( string $type, string $identifier = '' ) use ( $invalidated ): void {
				$invalidated->append( "{$type} {$identifier}" );
			}
		);
		self::assertFalse( $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' )->successful() );
		// An outcome still held at shutdown, whose listener throws.
		$seen = new \ArrayObject();
		( new \ReflectionProperty( \RAN\Activity\ActivityStore::class, 'held' ) )->setValue(
			null,
			array(
				static function () use ( $seen, $lock, $invalidated ): never {
					$seen->exchangeArray( array( $lock->releases, $invalidated->getArrayCopy() ) );
					throw new \DomainException( 'Listener failure.' );
				},
			)
		);

		// Ordinary shutdown callbacks write the theme check's transient and finish other Booster work first.
		$GLOBALS['ran_booster_runtime_actions'][] = array(
			'hook'     => 'shutdown',
			'callback' => static fn () => \RAN\WordPress\ManagedReleaseTargetRegistrar::announce_update_checks( 'update_themes' ),
			'priority' => 10,
		);
		$GLOBALS['ran_booster_runtime_actions'][] = array(
			'hook'     => 'shutdown',
			'callback' => static fn () => \RAN\Activity\ActivityStore::announce_after( static fn (): null => null ),
			'priority' => 10,
		);

		// WordPress runs shutdown callbacks by priority, then in the order they were added, until one throws.
		$shutdown = array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'], static fn ( array $action ): bool => 'shutdown' === $action['hook'] ) );
		usort( $shutdown, static fn ( array $first, array $second ): int => $first['priority'] <=> $second['priority'] );
		$GLOBALS['ran_booster_runtime_action'] = 'shutdown';
		try {
			foreach ( $shutdown as $action ) {
				( $action['callback'] )();
			}
			self::fail( 'The held listener must throw.' );
		} catch ( \DomainException $exception ) {
			self::assertSame( 'Listener failure.', $exception->getMessage() );
		}
		self::assertSame( array( array( '1700000002' ), array( 'plugin example/example.php' ) ), $seen->getArrayCopy() );
	}

	public function test_native_begin_refuses_a_second_owner_and_keeps_the_first(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'A second begin replaced the native owner.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'GitHub native mutation already has an owner.', $exception->getMessage() );
		}
		self::assertSame( array(), $lock->releases );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	public function test_native_completion_rejects_an_unknown_outcome_before_releasing_the_lock(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		try {
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'succeeded' );
			self::fail( 'An unknown outcome completed the native mutation.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'GitHub native completion outcome is invalid.', $exception->getMessage() );
		}
		self::assertSame( array(), $lock->releases );
		// State is kept, so the owner can still finish with a known outcome.
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	public function test_native_completion_rejects_wrong_owner_and_releases_the_lock_only_after_completion(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		try {
			$registrar->complete_provider_native_mutation( 'wrong', 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
			self::fail( 'Wrong owner released the lock.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'GitHub native completion owner changed.', $exception->getMessage() );
			self::assertSame( array(), $lock->releases );
		}
		$lock->release_succeeds = false;
		try {
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
			self::fail( 'Failed exact release was not reported.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'GitHub native lock release failed.', $failure->getMessage() );
		}
	}

	public function test_switch_permit_admits_one_branch_package_for_this_request_only(): void {
		$branch        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' );
		[ $registrar ] = $this->native_plugin_registrar( $branch );
		$offers        = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array( 'new_version' => '1.0.0' ) ) );

		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertNotSame( '', $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ) );
	}

	public function test_switch_refuses_a_deferred_target_and_leaves_its_refusal_fence(): void {
		$package                   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		[ $registrar, , $updater ] = $this->native_plugin_registrar( $package );
		$updater->replace_diagnostics( array( 'state' => 'inactive' ) );
		self::assertFalse( $registrar->admit_switch( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	public function test_branch_attempt_blocks_switch_registration_and_native_custody(): void {
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$database                                    = new \RAN\Tests\RepositoryProvider\SelectionContextDatabase();
		$attempts                                    = new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$request                                     = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 7, installed_identifier: 'example/other.php', adoption_token: (string) \RAN\AdoptionIdentity::of( $package ) );
		$row                    = (object) array(
			'id'                      => 1,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => '123456789',
			'requested_ref'           => 'main',
			'state'                   => 'queued',
			'request_json'            => $request->to_json(),
			'created_at'              => '2026-11-25 00:00:00',
		);
		$configuration          = new ManagedReleaseConfiguration( 'example', 'example.php' );
		[ $registrar, $lock ]   = $this->native_plugin_registrar( $package, attempts: $attempts );
		$database->attempt_rows = array( $row );
		self::assertFalse( $registrar->admit_switch( 'plugin', $package, $configuration, 7 ) );
		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

		$database->attempt_rows = array();
		self::assertTrue( $registrar->admit_switch( 'plugin', $package, $configuration, 7 ) );
		$upgrader = new \stdClass();
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$database->attempt_rows = array( $row );
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'A Branch attempt queued before custody must prevent the filesystem mutation.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'A deployment attempt still owns the switched package.', $failure->getMessage() );
		}
		$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_switch_owns_one_lock_before_unpack_and_releases_only_its_invocation(): void {
		$package              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		self::assertTrue( $registrar->admit_switch( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );

		$upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => 1,
			'update_current' => 1,
		);
		$other    = clone $upgrader;
		// Plugin_Upgrader's per-item bulk hook omits the operation action and type.
		$download = array(
			'plugin'      => self::NATIVE_PLUGIN,
			'temp_backup' => array( 'slug' => 'example' ),
		);
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, $download ) );
		self::assertSame( 1, $lock->acquires );
		self::assertInstanceOf( \WP_Error::class, $registrar->authorize_native_download( false, 'package.zip', $other, $download ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $download ) );
		self::assertSame( 1, $lock->acquires );

		$registrar->complete_native_mutation( $other, self::NATIVE_EXTRA );
		self::assertSame( array(), $lock->releases );
		$fallback = $this->shutdown_rechecks();
		self::assertCount( 1, $fallback );
		( $fallback[0]['callback'] )();
		self::assertSame( array( '1700000002' ), $lock->releases, 'The admitted invocation releases its lock even without a completion event.' );
		$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	public function test_switch_permit_refuses_release_subdirectory_and_reserved_packages(): void {
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php' );
		foreach ( array(
			'release'      => $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ),
			'subdirectory' => $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, subdirectory: 'packages/example' ),
			'reserved'     => $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH ),
		) as $case => $package ) {
			[ $registrar ] = $this->native_plugin_registrar( $package );
			if ( 'reserved' === $case ) {
				$registrar->reserve_core_self_update_target( self::NATIVE_PLUGIN );
			}
			self::assertFalse( $registrar->admit_switch( 'plugin', $package, $configuration, 7 ), $case );
		}
	}

	public function test_withdrawn_or_changed_switch_refuses_the_download_and_the_offer(): void {
		$branch        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		$changed       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 4 );
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php' );
		$offers        = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array( 'new_version' => '1.0.0' ) ) );

		[ $registrar ] = $this->native_plugin_registrar( $branch );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		$registrar->withdraw_switch( 'plugin', self::NATIVE_PLUGIN );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

		$current       = $branch;
		[ $registrar ] = $this->native_plugin_registrar(
			$branch,
			static function () use ( &$current ): Package {
				return $current;
			}
		);
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		$current = $changed;
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	public function test_switch_source_changes_only_with_verified_native_completion(): void {
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' );
		foreach ( array( 'verified_success', 'uncertain' ) as $outcome ) {
			$branch                         = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC, source: PackageSource::BRANCH, source_revision: 3 );
			[ $registrar, $lock, , $store ] = $this->native_plugin_registrar( $branch );
			self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
			self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
			$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::assertSame( array(), $store->transitions );
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, $outcome );
			self::assertSame( array( '1700000002' ), $lock->releases );
			if ( 'uncertain' === $outcome ) {
				self::assertSame( array(), $store->transitions );
				$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
				continue;
			}
			self::assertSame(
				array(
					array(
						'type'              => 'plugin',
						'identifier'        => self::NATIVE_PLUGIN,
						'expected_source'   => PackageSource::BRANCH,
						'expected_revision' => 3,
						'new_source'        => PackageSource::RELEASE_ASSET,
						'configuration'     => $configuration,
						'user_id'           => 7,
						'adoption_token'    => (string) \RAN\AdoptionIdentity::of( $branch ),
						'branch'            => null,
					),
				),
				$store->transitions
			);
			// The permit ends with the request's one completion.
			$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		}
	}

	public function test_switch_completion_releases_manual_lock_and_keeps_branch_source_when_commit_fails(): void {
		$configuration                  = new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' );
		$branch                         = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		[ $registrar, $lock, , $store ] = $this->native_plugin_registrar( $branch );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );

		$store->transition_failure = new \RuntimeException( 'Source commit failed.' );
		$lock->release_succeeds    = false;
		try {
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
			self::fail( 'A failed source commit must throw.' );
		} catch ( \RuntimeException $failure ) {
			// The commit failure is reported, not the failed lock release behind it.
			self::assertSame( 'Source commit failed.', $failure->getMessage() );
		}

		self::assertSame( array(), $store->transitions );
		self::assertSame( array( '1700000002' ), $lock->releases );
		self::assertSame( array(), Recorder::fired(), 'A switch whose source change rolled back announces nothing.' );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	/** @return array<string, mixed> The context a managed release install announces for the native plugin. */
	private static function installed_release_context( string $trigger, ?string $tag, string $version = '2.0.0' ): array {
		return array(
			'package_type'     => 'plugin',
			'identifier'       => self::NATIVE_PLUGIN,
			'slug'             => 'example',
			'path'             => rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example',
			'source'           => 'releases',
			'trigger'          => $trigger,
			'version'          => $version,
			'previous_version' => '1.0.0',
			'branch'           => null,
			'commit'           => null,
			'release_tag'      => $tag,
		);
	}

	private static function offer_release( RuntimeUpdaterFacade $facade, string $version = '2.0.0' ): void {
		$facade->replace_diagnostics(
			array(
				'candidate_validation' => array(
					'code'                   => 'release_identity_verified',
					'release_tag'            => 'v' . $version,
					'release_version'        => $version,
					'package_header_version' => $version,
				),
			)
		);
	}

	public function test_a_native_release_update_announces_once_after_its_lock_is_released(): void {
		$installed                     = new \ArrayObject( array( 'version' => '1.0.0' ) );
		$package                       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, credential_id: 'credential-token-sentinel' );
		[ $registrar, $lock, $facade ] = $this->native_plugin_registrar( $package, installed: $installed );
		$released                      = array();
		$upgrader                      = new \stdClass();
		self::offer_release( $facade );
		Recorder::listen(
			static function () use ( $lock, &$released ): void {
				$released[] = $lock->releases;
			}
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );
		self::assertSame( array(), Recorder::fired(), 'WordPress completion is not the GitHub install result.' );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

		self::assertSame( array( array( '1700000002' ) ), $released );
		self::assertSame( array( self::installed_release_context( 'update', 'v2.0.0' ) ), Recorder::fired() );
		self::assertStringNotContainsString( 'credential-token-sentinel', (string) json_encode( Recorder::fired() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test inspection of the fired context.
	}

	public function test_an_uncertain_or_unmanaged_native_update_announces_nothing(): void {
		[ $registrar ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );

		// A plugin Booster does not manage updates through WordPress alone.
		$registrar->complete_native_mutation(
			new \stdClass(),
			array(
				'plugin' => 'unmanaged/unmanaged.php',
				'action' => 'update',
				'type'   => 'plugin',
			)
		);

		self::assertSame( array(), Recorder::fired() );
	}

	public function test_an_automatic_release_update_announces_only_after_wordpress_releases_its_lock(): void {
		$installed                             = new \ArrayObject( array( 'version' => '1.0.0' ) );
		[ $registrar, $lock, $facade ]         = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC ), installed: $installed );
		$upgrader                              = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );
		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		self::offer_release( $facade );

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

		self::assertSame( array(), $lock->releases );
		self::assertSame( array(), Recorder::fired(), 'WordPress still holds its automatic-update lock.' );
		Recorder::delete_option( 'auto_updater.lock' );
		Recorder::delete_option( 'auto_updater.lock' );
		self::assertSame( array( self::installed_release_context( 'update', 'v2.0.0' ) ), Recorder::fired() );
	}

	public function test_an_automatic_update_that_wordpress_rolls_back_before_releasing_its_lock_announces_nothing(): void {
		$installed                             = new \ArrayObject( array( 'version' => '1.0.0' ) );
		[ $registrar, , $facade ]              = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC ), installed: $installed );
		$upgrader                              = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );
		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		self::offer_release( $facade );

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
		// WordPress's fatal-error check restores the earlier files before it deletes its lock.
		$installed['version'] = '1.0.0';
		Recorder::delete_option( 'auto_updater.lock' );

		self::assertSame( array(), Recorder::fired() );
		self::assertStringContainsString( '"outcome_code":"install_not_kept"', implode( "\n", $this->captured_log_lines() ) );
	}

	public function test_a_provider_without_private_finalization_announces_after_its_lock_release_and_never_on_failure(): void {
		foreach ( array( 'succeeded', 'failed', 'release_failed' ) as $case ) {
			Recorder::reset();
			$installed              = new \ArrayObject( array( 'version' => '1.0.0' ) );
			[ $registrar, $lock ]   = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, provider: 'xp' ), installed: $installed, provider: 'xp' );
			$lock->release_succeeds = 'release_failed' !== $case;
			$released               = array();
			$upgrader               = 'failed' === $case ? (object) array( 'result' => new \WP_Error( 'install_failed', 'failed' ) ) : (object) array( 'result' => array() );
			Recorder::listen(
				static function () use ( $lock, &$released ): void {
					$released[] = $lock->releases;
				}
			);

			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ), $case );
			// Another update lands before this one takes the updater lock; the replaced version is the one under the lock.
			$installed['version'] = '1.1.0';
			self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ), $case );
			$installed['version'] = '2.0.0';
			$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );

			self::assertSame( array( '1700000002' ), $lock->releases, $case );
			if ( 'succeeded' !== $case ) {
				self::assertSame( array(), Recorder::fired(), $case );
				continue;
			}
			self::assertSame( array( array( '1700000002' ) ), $released );
			self::assertSame( array( array_replace( self::installed_release_context( 'update', null ), array( 'previous_version' => '1.1.0' ) ) ), Recorder::fired() );
		}
	}

	public function test_a_registrar_switch_announces_its_committed_source_change_once(): void {
		$installed                     = new \ArrayObject( array( 'version' => '1.0.0' ) );
		$branch                        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		[ $registrar, $lock, $facade ] = $this->native_plugin_registrar( $branch, installed: $installed );
		self::offer_release( $facade );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = '2.0.0';
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

		self::assertSame( array( '1700000002' ), $lock->releases );
		self::assertSame( array( self::installed_release_context( 'switch', 'v2.0.0' ) ), Recorder::fired() );
	}

	/** @return iterable<string, array{bool, string, int}> */
	public static function exact_release_installs(): iterable {
		yield 'chosen release installed' => array( false, 'update_completed', 1 );
		yield 'switch installed' => array( true, 'update_completed', 1 );
		yield 'chosen release with uncertain finalization' => array( false, 'lease_release_failed', 0 );
		yield 'switch with uncertain finalization' => array( true, 'lease_release_failed', 0 );
	}

	#[DataProvider( 'exact_release_installs' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_exact_release_install_announces_once_only_when_the_updater_reports_it_installed( bool $switching, string $code, int $announced ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$installed                     = new \ArrayObject( array( 'version' => '1.0.0' ) );
		$package                       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: $switching ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET, source_revision: 3 );
		[ $registrar, $lock, $facade ] = $this->native_plugin_registrar( $package, installed: $installed );
		self::offer_release( $facade );
		if ( $switching ) {
			self::assertTrue( $registrar->admit_switch( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );
		}
		$during                                 = new \ArrayObject();
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => static function () use ( $registrar, $installed, $during, $code ): array {
				$upgrader = new \stdClass();
				$registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA );
				$registrar->fence_native_mutation( false, self::NATIVE_EXTRA );
				$owner                 = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
				$installed['version'] = '1.5.0';
				$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
				$during->append( Recorder::fired() );

				return array(
					'status'               => 'update_completed' === $code ? 'installed' : 'failed',
					'code'                 => $code,
					'finalization_pending' => false,
					'finalization'         => array(
						'commit'          => 'completed',
						'host_completion' => 'completed',
					),
				);
			},
		);

		$outcome = ManagedReleaseTargetRegistrar::install_release( 'plugin', self::NATIVE_PLUGIN, '101', 'v1.5.0', true, '1.5.0' );

		self::assertSame( 1 === $announced ? 'installed' : 'uncertain', $outcome );
		self::assertSame( array( array() ), $during->getArrayCopy(), 'The install waits for the updater result.' );
		self::assertSame( array( '1700000002' ), $lock->releases );
		self::assertSame( 1 === $announced ? array( self::installed_release_context( $switching ? 'switch' : 'manual', 'v1.5.0', '1.5.0' ) ) : array(), Recorder::fired() );
	}

	public function test_staging_authority_or_policy_change_refuses_native_begin(): void {
		foreach ( array( 'source_revision', 'disabled' ) as $change ) {
			$first                = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
			$changed              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', 'disabled' === $change ? DeploymentPolicy::DISABLED : DeploymentPolicy::MANUAL, source_revision: 'source_revision' === $change ? 2 : 1 );
			$current              = $first;
			[ $registrar, $lock ] = $this->native_plugin_registrar(
				$first,
				static function () use ( &$current ): Package {
					return $current;
				}
			);
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
			self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
			$current = $changed;
			try {
				$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
				self::fail( 'Staging changed captured authority.' );
			} catch ( \RuntimeException $exception ) {
				self::assertSame( 'The managed release authority changed after staging.', $exception->getMessage() );
				self::assertSame( array(), $lock->releases );
			}
		}
	}

	public function test_staging_mutation_guard_change_refuses_native_begin(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'Revoked mutation permission admitted.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'Booster package mutations are unavailable while WP Pusher is active. Deactivate WP Pusher before continuing.', $exception->getMessage() );
			self::assertSame( array(), $lock->releases );
		}
	}

	public function test_staging_target_unavailability_refuses_native_begin(): void {
		[ $registrar, $lock, $target ] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$target->fail_diagnostics();
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'Unavailable target admitted.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'The managed release authority changed after staging.', $exception->getMessage() );
			self::assertSame( array(), $lock->releases );
		}
	}

	public function test_final_authority_read_cannot_replace_lock_then_admit_native_mutation(): void {
		$package              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$race                 = new class() {
			public bool $after_staging       = false;
			public ?RuntimeUpdaterLock $lock = null;
		};
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$package,
			static function () use ( $package, $race ): Package {
				if ( $race->after_staging && null !== $race->lock ) {
					$race->lock->token = '1700000003';
				}
				return $package;
			}
		);
		$race->lock           = $lock;
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$race->after_staging = true;
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'Foreign authority read replaced the lock.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'GitHub native lock ownership changed before mutation.', $exception->getMessage() );
			self::assertSame( array(), $lock->releases );
		}
	}

	public function test_native_update_rejects_authority_change_and_releases_manual_lock(): void {
		$first                = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		$changed              = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source_revision: 2 );
		$reads                = 0;
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$first,
			static function () use ( &$reads, $first, $changed ): Package {
				return 0 === $reads++ ? $first : $changed;
			}
		);
		$upgrader             = new \stdClass();

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		$result = $registrar->fence_native_mutation( false, self::NATIVE_EXTRA );

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'ran_booster_native_update_authority_changed', $result->get_error_code() );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	public function test_native_update_rejects_authority_changed_after_registration(): void {
		$registered           = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		$changed              = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source_revision: 2 );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $registered, $changed );

		$result = $registrar->authorize_native_download(
			false,
			'package.zip',
			new \stdClass(),
			self::NATIVE_EXTRA
		);

		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'ran_booster_native_update_authority_changed', $result->get_error_code() );
		self::assertSame( 0, $lock->acquires );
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

	public function test_stale_managed_offers_fail_closed_when_target_registration_fails(): void {
		$plugin  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$theme   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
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
			$this->release_metadata_registry(
				target_factory: static function (): never {
					throw new \RuntimeException( 'target rejected' );
				}
			)
		);
		$registrar->register();
		$incoming = new \WP_Error( 'download_failed', 'Download already failed.' );
		self::assertSame(
			$incoming,
			$registrar->authorize_native_download( $incoming, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);

		foreach (
			array(
				self::NATIVE_EXTRA,
				array(
					'theme'  => 'example-theme',
					'action' => 'update',
					'type'   => 'theme',
				),
			) as $extra
		) {
			$this->assert_native_authority_error(
				$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra )
			);
			$this->assert_native_authority_error( $registrar->fence_native_mutation( false, $extra ) );
		}
	}

	public function test_stale_offer_fails_closed_after_package_returns_to_branch(): void {
		$release       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$branch        = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		[ $registrar ] = $this->native_plugin_registrar( $release, $branch );

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_registered_release_target_fails_closed_when_abranch_companion_is_recorded(): void {
		$release       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar ] = $this->native_plugin_registrar( $release );
		$this->package(
			'theme',
			'branch-theme',
			'branch-theme',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_branch_managed_target_never_enters_native_release_mutation_fence(): void {
		$branch               = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		[ $registrar, $lock ] = $this->native_plugin_registrar( $branch );
		$incoming             = '/tmp/branch-artifact.zip';

		self::assertSame(
			$incoming,
			$registrar->authorize_native_download( $incoming, $incoming, new \stdClass(), self::NATIVE_EXTRA )
		);
		self::assertSame( $incoming, $registrar->fence_native_mutation( $incoming, self::NATIVE_EXTRA ) );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
	}

	public function test_registered_target_fails_closed_when_its_management_row_disappears(): void {
		$release       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar ] = $this->native_plugin_registrar(
			$release,
			static function (): Package {
				throw new PluginNotFound();
			}
		);

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_unmanaged_plugin_and_theme_offers_remain_word_press_owned(): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$plugins->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound() );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$themes->method( 'booster_theme_from_stylesheet' )->willThrowException( new ThemeNotFound() );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$registrar->register();

		foreach (
			array(
				self::NATIVE_EXTRA,
				array(
					'theme'  => 'example-theme',
					'action' => 'update',
					'type'   => 'theme',
				),
			) as $extra
		) {
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
			self::assertFalse( $registrar->fence_native_mutation( false, $extra ) );
		}
	}

	public function test_managed_offer_fails_closed_when_repository_read_is_uncertain(): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$plugins->method( 'booster_plugin_from_file' )->willThrowException( new \RuntimeException( 'read failed' ) );
		$registrar = $this->registrar(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$registrar->register();

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_inactive_or_throwing_target_diagnostics_fence_native_update(): void {
		$package                  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		$facade->replace_diagnostics( array( 'state' => 'inactive' ) );

		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		self::assertFalse(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$facade->replace_diagnostics( array( 'state' => 'inactive' ) );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		$facade->fail_diagnostics();
		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		self::assertFalse(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$facade->fail_diagnostics();
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_selected_target_with_unavailable_release_state_still_owns_its_offer(): void {
		$package                  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		$facade->replace_diagnostics( array( 'state' => 'unavailable' ) );

		self::assertFalse(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
	}

	public function test_persisted_managed_offer_requires_an_active_exact_native_target(): void {
		$package                  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar, , $target ] = $this->native_plugin_registrar( $package );
		$active                   = (object) array(
			'response'  => array( self::NATIVE_PLUGIN => (object) array() ),
			'no_update' => array( self::NATIVE_PLUGIN => (object) array() ),
		);
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $active )->response );

		$target->replace_diagnostics( array( 'state' => 'inactive' ) );
		$inactive = (object) array(
			'response'  => array( self::NATIVE_PLUGIN => (object) array() ),
			'no_update' => array( self::NATIVE_PLUGIN => (object) array() ),
		);
		$filtered = $registrar->suppress_unauthorized_plugin_offers( $inactive );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );

		$target->fail_diagnostics();
		$throwing = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array() ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $throwing )->response );
	}

	public function test_persisted_plugin_and_theme_offers_are_suppressed_without_native_capability(): void {
		$plugin  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$theme   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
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
			$this->metadata_only_registry()
		);
		$registrar->register();
		$plugin_offers = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array() ) );
		$theme_offers  = (object) array( 'response' => array( 'example-theme' => (object) array() ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $plugin_offers )->response );
		self::assertArrayNotHasKey( 'example-theme', $registrar->suppress_unauthorized_theme_offers( $theme_offers )->response );
	}

	public function test_persisted_managed_offers_fail_closed_after_source_change_or_repository_failure(): void {
		$branch  = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $branch ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$offers    = (object) array(
			'response'  => array(
				self::NATIVE_PLUGIN   => (object) array(),
				'unmanaged/other.php' => (object) array(),
			),
			'no_update' => array( self::NATIVE_PLUGIN => (object) array() ),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $offers );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );

		$unavailable = $this->createStub( PluginRepository::class );
		$unavailable->method( 'all_deployment_plugins' )->willThrowException( new \RuntimeException( 'read failed' ) );
		$registrar = $this->registrar(
			$unavailable,
			$themes,
			new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$offers    = (object) array(
			'response'  => array(
				self::NATIVE_PLUGIN   => (object) array(),
				'unmanaged/other.php' => (object) array(),
			),
			'no_update' => array( self::NATIVE_PLUGIN => (object) array() ),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $offers );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );
	}

	public function test_absent_offer_costs_no_authority_read_but_present_unauthorized_offer_is_removed(): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$reads   = 0;
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$reads, $package ): Package {
				++$reads;

				return $package;
			}
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		// No managed release configuration, so the package has no authority and its offer is unauthorized.
		$registrar = $this->registrar( $plugins, $themes, new RuntimeReleaseStore(), new RuntimeUpdaterLock(), $this->release_metadata_registry() );

		$absent = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( 'unmanaged/other.php' => (object) array() ) ) );
		self::assertSame( 0, $reads );
		self::assertArrayHasKey( 'unmanaged/other.php', $absent->response );

		$present = $registrar->suppress_unauthorized_plugin_offers(
			(object) array(
				'response' => array(
					self::NATIVE_PLUGIN   => (object) array(),
					'unmanaged/other.php' => (object) array(),
				),
			)
		);
		self::assertSame( 1, $reads );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $present->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $present->response );
	}

	public function test_repository_failure_suppresses_only_targets_registered_by_core_this_request(): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$reads   = 0;
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturnCallback(
			static function () use ( &$reads, $package ): array {
				if ( 0 < $reads++ ) {
					throw new \RuntimeException( 'read failed' );
				}

				return array( self::NATIVE_PLUGIN => $package );
			}
		);
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(
				array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$registrar->register();
		$offers = (object) array(
			'response' => array(
				self::NATIVE_PLUGIN   => (object) array(),
				'unmanaged/other.php' => (object) array(),
			),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $offers );

		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
	}

	public function test_repository_failure_still_suppresses_aquarantined_legacy_release_offer(): void {
		$nested  = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			subdirectory: 'packages/example'
		);
		$reads   = 0;
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturnCallback(
			static function () use ( &$reads, $nested ): array {
				if ( 0 < $reads++ ) {
					throw new \RuntimeException( 'read failed' );
				}

				return array( self::NATIVE_PLUGIN => $nested );
			}
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(
				array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$registrar->register();
		$offers = (object) array(
			'response' => array(
				self::NATIVE_PLUGIN   => (object) array(),
				'unmanaged/other.php' => (object) array(),
			),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $offers );

		self::assertSame( 'subdirectory_not_supported', $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
	}

	public function test_previously_registered_target_becoming_nested_loses_its_offer_and_native_mutation_authority(): void {
		$registered    = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$nested        = $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			subdirectory: 'packages/example'
		);
		$live          = $registered;
		[ $registrar ] = $this->native_plugin_registrar(
			$registered,
			static function () use ( &$live ): Package {
				return $live;
			}
		);
		$live          = $nested;
		$offers        = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array() ) );

		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $offers )->response );
		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
	}

	public function test_runtime_release_provider_default_target_accepts_the_named_contract_arguments(): void {
		$target = ( new RuntimeReleaseProvider() )->create_native_target(
			'plugin',
			new RepositoryReference( 'owner/example', '123456789', false, null ),
			'/tmp/example.php',
			'example',
			'example/example.php',
			'stable',
			'manual'
		);

		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $target );
		self::assertTrue( $target->register() );
	}

	public function test_native_update_rechecks_wp_pusher_conflict_before_download_and_mutation(): void {
		$package              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );

		$blocked = $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA );
		self::assertInstanceOf( \WP_Error::class, $blocked );
		self::assertSame( 'ran_booster_native_update_authority_changed', $blocked->get_error_code() );
		self::assertSame( 0, $lock->acquires );

		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );

		$blocked = $registrar->fence_native_mutation( false, self::NATIVE_EXTRA );
		self::assertInstanceOf( \WP_Error::class, $blocked );
		self::assertSame( 'ran_booster_native_update_authority_changed', $blocked->get_error_code() );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
	}

	public function test_automatic_native_update_requires_supported_action_and_fresh_outer_lock(): void {
		$package              = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::AUTOMATIC );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		$upgrader             = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );

		$unsupported = $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA );
		self::assertInstanceOf( \WP_Error::class, $unsupported );
		self::assertSame( 'ran_booster_native_update_unsupported_context', $unsupported->get_error_code() );

		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertSame( 2, $lock->token_reads );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_automatic_native_update_never_releases_the_wordpress_lock(): void {
		$package                               = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC );
		[ $registrar, $lock ]                  = $this->native_plugin_registrar( $package );
		$upgrader                              = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );
		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );

		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array(), $lock->releases );
		self::assertSame( '1700000001', $lock->token );
	}

	public function test_automatic_native_update_rejects_a_missing_or_replaced_outer_token_without_releasing_it(): void {
		$package                               = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::AUTOMATIC );
		$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
		foreach ( array( null, 'replacement-outer-lock' ) as $replacement ) {
			[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
			$upgrader             = (object) array( 'skin' => new \Automatic_Upgrader_Skin() );
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
			$lock->token = $replacement;
			$blocked     = $registrar->fence_native_mutation( false, self::NATIVE_EXTRA );
			self::assertInstanceOf( \WP_Error::class, $blocked );
			self::assertSame( 'ran_booster_native_update_authority_changed', $blocked->get_error_code() );
			self::assertSame( 2, $lock->token_reads );
			self::assertSame( 0, $lock->acquires );
			self::assertSame( array(), $lock->releases );
			self::assertSame( $replacement, $lock->token );
		}
	}

	public function test_ajax_updater_skin_is_not_classified_as_an_automatic_update(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar(
			$this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL )
		);
		$upgrader             = (object) array( 'skin' => new \WP_Ajax_Upgrader_Skin() );

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertSame( 1, $lock->acquires );
	}

	public function test_managed_native_multi_target_and_malformed_bulk_updates_fail_closed(): void {
		$package       = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		[ $registrar ] = $this->native_plugin_registrar( $package );

		foreach ( array( array( 2, 1 ), array( '1', 1 ), array( 1, null ) ) as $state ) {
			$result = $registrar->authorize_native_download(
				false,
				'package.zip',
				(object) array(
					'bulk'           => true,
					'update_count'   => $state[0],
					'update_current' => $state[1],
				),
				array( 'plugin' => self::NATIVE_PLUGIN )
			);

			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $result->get_error_code() );
		}
	}

	public function test_self_update_succeeds_for_plugins_screen_ajax_and_single_upgrade_and_blocks_repeat_in_same_request(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(),
			$lock  = new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			self_plugin_identifier: 'ran-booster/ran-booster.php'
		);

		// Single-plugin upgrade (update.php?action=upgrade-plugin) passes through before replacement.
		$single_extra = array(
			'plugin' => 'ran-booster/ran-booster.php',
			'action' => 'update',
			'type'   => 'plugin',
		);
		self::assertFalse( $registrar->authorize_native_download( false, 'ran-wp-release-updater:token', new \stdClass(), $single_extra ) );

		// Single-plugin plugins.php AJAX Update now (Plugin_Upgrader::bulk_upgrade([booster]), WP_Ajax_Upgrader_Skin).
		$ajax_upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => 1,
			'update_current' => 1,
			'skin'           => new \WP_Ajax_Upgrader_Skin(),
		);
		$bulk_extra    = array(
			'plugin'      => 'ran-booster/ran-booster.php',
			'temp_backup' => array(
				'slug' => 'ran-booster',
				'dir'  => 'plugins',
			),
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'ran-wp-release-updater:token', $ajax_upgrader, $bulk_extra ) );
		self::assertTrue( $registrar->fence_native_mutation( true, $bulk_extra ) );
		$registrar->complete_native_mutation(
			$ajax_upgrader,
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'bulk'    => true,
				'plugins' => array( 'ran-booster/ran-booster.php' ),
			)
		);
		self::assertSame( 0, $lock->token_reads );
		self::assertSame( 0, $lock->acquires );

		// A second Booster self-update in the same PHP request fails closed immediately.
		$repeat_download = $registrar->authorize_native_download( false, 'ran-wp-release-updater:token', $ajax_upgrader, $bulk_extra );
		$repeat_install  = $registrar->fence_native_mutation( true, $bulk_extra );
		self::assertInstanceOf( \WP_Error::class, $repeat_download );
		self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_download->get_error_code() );
		self::assertInstanceOf( \WP_Error::class, $repeat_install );
		self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_install->get_error_code() );
	}

	/** @return iterable<string, array{list<string>}> */
	public static function self_update_bulk_position_provider(): iterable {
		yield 'booster first' => array(
			array( 'ran-booster/ran-booster.php', 'ordinary-a/ordinary-a.php', 'ordinary-b/ordinary-b.php' ),
		);
		yield 'booster middle' => array(
			array( 'ordinary-a/ordinary-a.php', 'ran-booster/ran-booster.php', 'ordinary-b/ordinary-b.php' ),
		);
		yield 'booster last' => array(
			array( 'ordinary-a/ordinary-a.php', 'ordinary-b/ordinary-b.php', 'ran-booster/ran-booster.php' ),
		);
	}

	/** @param list<string> $order */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'self_update_bulk_position_provider' )]
	public function test_self_update_in_multi_item_bulk_with_ordinary_plugins_succeeds_without_post_replacement_ran_autoloads( array $order ): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$plugins->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound( 'Not managed' ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$lock      = new RuntimeUpdaterLock();
		$registrar = $this->registrar(
			$plugins,
			$themes,
			new RuntimeReleaseStore(),
			$lock,
			$this->release_metadata_registry(),
			self_plugin_identifier: 'ran-booster/ran-booster.php'
		);
		$registrar->register();

		$autoloaded_after_replace = array();
		$spy                      = static function ( string $class_name ) use ( &$autoloaded_after_replace ): void {
			if ( str_starts_with( $class_name, 'RAN\\' ) ) {
				$autoloaded_after_replace[] = $class_name;
			}
		};
		$spy_active               = false;

		$upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => count( $order ),
			'update_current' => 0,
		);

		try {
			foreach ( $order as $plugin ) {
				++$upgrader->update_current;
				$hook_extra = array(
					'plugin'      => $plugin,
					'temp_backup' => array(
						'slug' => dirname( $plugin ),
						'dir'  => 'plugins',
					),
				);
				self::assertFalse(
					$registrar->authorize_native_download( false, 'package.zip', $upgrader, $hook_extra ),
					'Download must be admitted for ' . $plugin
				);
				self::assertTrue(
					$registrar->fence_native_mutation( true, $hook_extra ),
					'Pre-install fence must allow ' . $plugin
				);
				if ( 'ran-booster/ran-booster.php' === $plugin ) {
					// Arm the tripwire at the exact moment WordPress replaces ran-booster/ on disk.
					self::assertFalse( class_exists( \RAN\Deployment\PackageMutationGuard::class, false ) );
					self::assertFalse( class_exists( \RAN\Deployment\PackageInstalledAction::class, false ) );
					spl_autoload_register( $spy, true, true );
					$spy_active = true;
				}
			}

			// Exercise every post-replacement hook WordPress may fire during/after bulk_upgrade().
			$registrar->complete_native_mutation(
				$upgrader,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'bulk'    => true,
					'plugins' => $order,
				)
			);
			$offers = $registrar->suppress_unauthorized_plugin_offers(
				(object) array(
					'response' => array(
						'ordinary-c/ordinary-c.php' => (object) array( 'plugin' => 'ordinary-c/ordinary-c.php' ),
					),
				)
			);
			self::assertArrayHasKey( 'ordinary-c/ordinary-c.php', $offers->response );
			self::assertTrue(
				$registrar->block_working_copy_plugin_auto_update(
					true,
					(object) array( 'plugin' => 'ordinary-c/ordinary-c.php' )
				)
			);
			self::assertFalse(
				$registrar->block_working_copy_plugin_auto_update(
					true,
					(object) array( 'plugin' => 'ran-booster/ran-booster.php' )
				)
			);
			foreach ( $GLOBALS['ran_booster_runtime_actions'] as $entry ) {
				if ( 'pre_set_site_transient_update_plugins' === $entry['hook'] ) {
					$transient = (object) array( 'response' => array() );
					self::assertSame( $transient, $entry['callback']( $transient ) );
				} elseif ( 'set_site_transient_update_plugins' === $entry['hook'] ) {
					$entry['callback']();
				} elseif ( 'shutdown' === $entry['hook'] ) {
					$entry['callback']();
				}
			}
			// A second self-update after replacement must fail closed with zero RAN\* autoloads.
			$repeat = $registrar->authorize_native_download(
				false,
				'package.zip',
				$upgrader,
				array( 'plugin' => 'ran-booster/ran-booster.php' )
			);
			self::assertInstanceOf( \WP_Error::class, $repeat );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat->get_error_code() );
		} finally {
			if ( $spy_active ) {
				spl_autoload_unregister( $spy );
			}
		}

		self::assertSame( array(), $autoloaded_after_replace, 'No uncached RAN\\* class may be autoloaded after Booster replaces itself.' );
		self::assertSame( 0, $lock->acquires );
	}

	/** @return iterable<string, array{list<string>}> */
	public static function mixed_bulk_order_provider(): iterable {
		yield 'booster before managed release' => array(
			array( 'ran-booster/ran-booster.php', self::NATIVE_PLUGIN ),
		);
		yield 'managed release before booster' => array(
			array( self::NATIVE_PLUGIN, 'ran-booster/ran-booster.php' ),
		);
	}

	/** @param list<string> $order */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'mixed_bulk_order_provider' )]
	public function test_mixed_bulk_with_booster_and_managed_release_succeeds_for_booster_and_fails_closed_for_managed( array $order ): void {
		$managed_release = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$managed_branch  = $this->package( 'plugin', 'branch/branch.php', 'branch', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, repository_id: '987654321' );
		$lookup_count    = 0;
		$plugins         = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( $managed_release, $managed_branch ): array {
				if ( PackageSource::RELEASE_ASSET === $source ) {
					return array( self::NATIVE_PLUGIN => $managed_release );
				}

				return array(
					self::NATIVE_PLUGIN => $managed_release,
					'branch/branch.php' => $managed_branch,
				);
			}
		);
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function ( string $file ) use ( &$lookup_count, $managed_release, $managed_branch ): Package {
				++$lookup_count;
				if ( self::NATIVE_PLUGIN === $file ) {
					return $managed_release;
				}
				if ( 'branch/branch.php' === $file ) {
					return $managed_branch;
				}
				throw new PluginNotFound( 'Not managed' );
			}
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$lock      = new RuntimeUpdaterLock();
		$facade    = new RuntimeUpdaterFacade();
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			$lock,
			$this->release_metadata_registry(
				target_factory: static function ( mixed ...$options ) use ( $facade ): object {
					unset( $options );

					return $facade;
				}
			),
			self_plugin_identifier: 'ran-booster/ran-booster.php'
		);
		$registrar->register();

		$autoloaded_after_replace = array();
		$spy                      = static function ( string $class_name ) use ( &$autoloaded_after_replace ): void {
			if ( str_starts_with( $class_name, 'RAN\\' ) ) {
				$autoloaded_after_replace[] = $class_name;
			}
		};
		$spy_active               = false;
		$lookups_at_replace       = null;

		$upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => count( $order ),
			'update_current' => 0,
		);

		try {
			foreach ( $order as $plugin ) {
				++$upgrader->update_current;
				$hook_extra = array(
					'plugin'      => $plugin,
					'temp_backup' => array(
						'slug' => dirname( $plugin ),
						'dir'  => 'plugins',
					),
				);
				$download   = $registrar->authorize_native_download( false, 'package.zip', $upgrader, $hook_extra );
				if ( 'ran-booster/ran-booster.php' === $plugin ) {
					self::assertFalse( $download, 'Booster self-update must be admitted in mixed bulk runs.' );
					self::assertTrue( $registrar->fence_native_mutation( true, $hook_extra ) );
					$lookups_at_replace = $lookup_count;
					spl_autoload_register( $spy, true, true );
					$spy_active = true;
				} else {
					self::assertInstanceOf( \WP_Error::class, $download, 'Managed Releases package must fail closed in mixed bulk runs.' );
					self::assertSame( 'ran_booster_native_update_unsupported_context', $download->get_error_code() );
				}
			}

			// After Booster self-update, even a non-bulk managed release or branch package attempt fails closed with zero DB/autoload work.
			$single_managed = $registrar->authorize_native_download(
				false,
				'package.zip',
				new \stdClass(),
				array(
					'action' => 'update',
					'type'   => 'plugin',
					'plugin' => self::NATIVE_PLUGIN,
				)
			);
			$single_branch  = $registrar->authorize_native_download(
				false,
				'package.zip',
				new \stdClass(),
				array(
					'action' => 'update',
					'type'   => 'plugin',
					'plugin' => 'branch/branch.php',
				)
			);
			$pre_install    = $registrar->fence_native_mutation(
				true,
				array(
					'action' => 'update',
					'type'   => 'plugin',
					'plugin' => self::NATIVE_PLUGIN,
				)
			);
			self::assertInstanceOf( \WP_Error::class, $single_managed );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $single_managed->get_error_code() );
			self::assertInstanceOf( \WP_Error::class, $single_branch );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $single_branch->get_error_code() );
			self::assertInstanceOf( \WP_Error::class, $pre_install );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $pre_install->get_error_code() );

			// Offer suppression strips managed packages without DB reads while leaving ordinary plugins untouched.
			$offers = $registrar->suppress_unauthorized_plugin_offers(
				(object) array(
					'response' => array(
						self::NATIVE_PLUGIN     => (object) array( 'plugin' => self::NATIVE_PLUGIN ),
						'branch/branch.php'     => (object) array( 'plugin' => 'branch/branch.php' ),
						'ordinary/ordinary.php' => (object) array( 'plugin' => 'ordinary/ordinary.php' ),
					),
				)
			);
			self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $offers->response );
			self::assertArrayNotHasKey( 'branch/branch.php', $offers->response );
			self::assertArrayHasKey( 'ordinary/ordinary.php', $offers->response );
			self::assertFalse(
				$registrar->block_working_copy_plugin_auto_update( true, (object) array( 'plugin' => self::NATIVE_PLUGIN ) )
			);
		} finally {
			if ( $spy_active ) {
				spl_autoload_unregister( $spy );
			}
		}

		self::assertSame( array(), $autoloaded_after_replace );
		self::assertSame( $lookups_at_replace, $lookup_count, 'No managed repository lookups may run after Booster replaces itself.' );
		self::assertSame( 0, $lock->acquires );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_one_target_word_press_bulk_update_uses_manual_fence_and_defers_failed_restore_release(): void {
		$package              = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		$upgrader             = (object) array(
			'bulk'           => true,
			'update_count'   => 1,
			'update_current' => 1,
			'result'         => array(),
			'skin'           => (object) array(
				'result' => new \WP_Error( 'install_failed', 'failed' ),
			),
		);
		$item_extra           = array(
			'plugin'      => self::NATIVE_PLUGIN,
			'temp_backup' => array( 'slug' => 'example' ),
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, $item_extra ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $item_extra ) );
		self::assertSame( 1, $lock->acquires );

		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$registrar->complete_native_mutation(
			$upgrader,
			array(
				'action'  => 'update',
				'type'    => 'plugin',
				'bulk'    => true,
				'plugins' => array( self::NATIVE_PLUGIN ),
			)
		);

		self::assertSame( array(), $lock->releases );
		// Only Release's private finalization after restoration may complete ownership.
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enable_installs_the_confirmed_release_without_selecting_the_newest_again(): void {
		$expected_action                       = 'ran-booster-release-tracking-enable-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111';
		$installs                              = array();
		[ $facade, $store, $registrar, $lock ] = $this->switch_facade(
			static function ( string $type, string $identifier, string $identity, string $tag, bool $allow_older, string $version ) use ( &$installs ): string {
				$installs[] = array( $type, $identifier, $identity, $tag, $allow_older, $version );

				return 'installed';
			},
			static fn ( string $nonce, string $action ): bool => 'valid' === $nonce && $expected_action === $action
		);

		self::assertSame( $expected_action, $facade->nonce_action( 'enable', 'plugin', 'example/example.php', 1 ) );
		$denied = $facade->enable( 'plugin', 'example/example.php', 1, 'prerelease', 'wrong' );
		self::assertSame( 'forbidden', $denied->code() );
		self::assertCount( 0, $installs );

		$stale = $facade->enable(
			'plugin',
			'example/example.php',
			1,
			'prerelease',
			'valid',
			confirmed_release: array(
				'identity'          => '99',
				'tag'               => 'v1.0.0',
				'version'           => '1.0.0',
				'installed_version' => 'different-header',
			)
		);
		self::assertSame( 'release_selection_changed', $stale->code() );
		self::assertCount( 0, $installs );
		self::assertCount( 0, $store->transitions );

		$result = $facade->enable(
			'plugin',
			'example/example.php',
			1,
			'prerelease',
			'valid',
			confirmed_release: array(
				'identity' => '99',
				'tag'      => 'v1.0.0',
				'version'  => '1.0.0',
			)
		);
		self::assertTrue( $result->successful() );
		self::assertSame( 'release_enabled', $result->code() );
		self::assertSame( array( array( 'plugin', 'example/example.php', '99', 'v1.0.0', false, '1.0.0' ) ), $installs );
		// The injected updater stands in for the native completion that owns the source write.
		self::assertCount( 0, $store->transitions );
		self::assertSame( 0, $lock->acquires );
		self::assertNotNull( $registrar->target( 'plugin', 'example/example.php' ) );
		self::assertCount( 0, $this->shutdown_rechecks() );
	}

	/** @return iterable<string, array{string, string}> */
	public static function clean_refused_switches(): iterable {
		yield 'older release' => array( 'release_older', 'release_older' );
		yield 'updates off' => array( 'policy_disabled', 'policy_disabled' );
		yield 'forced off' => array( 'policy_forced_off', 'policy_forced_off' );
		yield 'updater refusal' => array( 'candidate_not_eligible', 'release_unavailable' );
		yield 'older updater copy' => array( 'unsupported', 'service_unavailable' );
		yield 'updater busy' => array( 'runtime_busy', 'service_unavailable' );
		yield 'confirmation changed' => array( 'confirmation_changed', 'release_selection_changed' );
		yield 'pre-install refusal' => array( 'refused', 'switch_refused' );
	}

	#[DataProvider( 'clean_refused_switches' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_clean_refused_switch_withdraws_without_invalidating_unrelated_offers( string $install, string $code ): void {
		$invalidated                    = array();
		[ $facade, $store, $registrar ] = $this->switch_facade(
			static fn (): string => $install,
			invalidate_native: static function ( string $type, string $identifier = '' ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			}
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $result->successful() );
		self::assertSame( $code, $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( array(), $invalidated );
		self::assertSame( array(), $this->shutdown_rechecks() );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function failed_or_uncertain_switches(): iterable {
		yield 'install failed' => array( 'failed', 'wordpress_failed' );
		yield 'install uncertain' => array( 'uncertain', 'management_state_uncertain' );
	}

	#[DataProvider( 'failed_or_uncertain_switches' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_or_uncertain_switch_schedules_single_target_invalidation_at_shutdown( string $install, string $code ): void {
		$invalidated                    = array();
		[ $facade, $store, $registrar ] = $this->switch_facade(
			static fn (): string => $install,
			invalidate_native: static function ( string $type, string $identifier = '' ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			}
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $result->successful() );
		self::assertSame( $code, $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( array(), $invalidated );
		$rechecks = $this->shutdown_rechecks();
		self::assertCount( 1, $rechecks );
		self::assertSame( PHP_INT_MAX - 1, $rechecks[0]['priority'] );
		( $rechecks[0]['callback'] )();
		self::assertSame( array( array( 'plugin', 'example/example.php' ) ), $invalidated );
		if ( 'failed' === $install ) {
			$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_throw_during_the_install_leaves_the_source_to_shutdown_verification(): void {
		[ $facade, $store, $registrar ] = $this->switch_facade(
			static function (): string {
				throw new \RuntimeException( 'A hook threw after the upgrader ran.' );
			}
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertCount( 1, $this->shutdown_rechecks() );
		// The permit stays: WordPress may have installed, and only a verified install commits the source.
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	/** @return iterable<string, array{mixed, string}> */
	public static function exact_install_answers(): iterable {
		yield 'older updater copy' => array( null, 'service_unavailable' );
		yield 'refusal' => array(
			array(
				'status'               => 'refused',
				'code'                 => 'release_older',
				'finalization_pending' => false,
			),
			'release_older',
		);
		yield 'verified pre-install refusal' => array(
			array(
				'status'               => 'refused',
				'code'                 => 'candidate_not_eligible',
				'finalization_pending' => false,
			),
			'switch_refused',
		);
		yield 'refusal spelled as an outcome' => array(
			array(
				'status' => 'refused',
				'code'   => 'installed',
			),
			'service_unavailable',
		);
		foreach ( array( 'not_applicable', 'failed', null ) as $host ) {
			yield 'unconfirmed host ' . ( $host ?? 'missing' ) => array(
				array(
					'status'               => 'installed',
					'code'                 => 'update_completed',
					'finalization_pending' => false,
					'finalization'         => array(
						'commit'          => 'completed',
						'host_completion' => $host,
					),
				),
				'management_state_uncertain',
			);
		}
		yield 'shutdown pending' => array(
			array(
				'status'               => 'pending',
				'code'                 => 'backup_restore_pending',
				'finalization_pending' => true,
			),
			'management_state_uncertain',
		);
		yield 'host callback threw' => array(
			array(
				'status' => 'failed',
				'code'   => 'host_completion_failed',
			),
			'management_state_uncertain',
		);
	}

	#[DataProvider( 'exact_install_answers' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_default_install_requires_finalized_host_completion( mixed $answer, string $code ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => $answer,
		);
		[ $facade, $store ]                     = $this->switch_facade( null );

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $result->successful() );
		self::assertSame( $code, $result->code() );
		self::assertSame( array(), $store->transitions );
		// One exact-install call, with its listed version and downgrade consent.
		self::assertSame( array( array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', 'example/example.php', '101', 'v2.0.0', '2.0.0', false ) ), $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	/** @return array<string,array{string,string}> */
	public static function late_confirmation_cleanup(): array {
		return array(
			'clean'  => array( 'clean', 'release_selection_changed' ),
			'failed' => array( 'failed', 'management_state_uncertain' ),
		);
	}

	#[DataProvider( 'late_confirmation_cleanup' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_switch_surfaces_late_confirmation_change_after_verified_cleanup( string $cleanup, string $expected ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'  => array(),
			'answer' => array(
				'status'               => 'failed',
				'code'                 => 'confirmation_changed',
				'finalization_pending' => false,
				'finalization'         => array(
					'commit'          => 'not_attempted',
					'host_completion' => 'completed',
					'lease'           => 'released',
					'archive_cleanup' => $cleanup,
				),
			),
		);
		[ $facade, $store ]                     = $this->switch_facade( null );
		$result                                 = $facade->enable(
			'plugin',
			'example/example.php',
			1,
			'stable',
			'valid',
			confirmed_release: array(
				'identity'          => '101',
				'tag'               => 'v2.0.0',
				'version'           => '2.0.0',
				'installed_version' => '1.0.0',
				'confirmation'      => array(
					'artifact_identity' => '77',
					'artifact_sha256'   => str_repeat( 'a', 64 ),
					'installed_version' => '1.0.0',
				),
			)
		);
		self::assertSame( $expected, $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( array( 'ran_wp_release_updater_install_confirmed_release_v1' ), array_column( $GLOBALS['ran_booster_read_only_check']['calls'], 0 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_install_rechecks_chosen_permission_under_lock_and_reports_replaced_assets(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		[ $registrar, $lock ]                   = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		$allowed                                = true;
		$confirmation                           = array(
			'artifact_identity' => '77',
			'artifact_sha256'   => str_repeat( 'a', 64 ),
			'installed_version' => '1.0.0',
		);
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'  => array(),
			'answer' => function () use ( $registrar, &$allowed ): array {
				self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
				$allowed = false;
				$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
				return array(
					'status'               => 'refused',
					'code'                 => 'confirmation_changed',
					'finalization_pending' => false,
				);
			},
		);
		$result                                 = ManagedReleaseTargetRegistrar::install_release(
			'plugin',
			self::NATIVE_PLUGIN,
			'101',
			'v2.0.0',
			false,
			'2.0.0',
			$confirmation,
			static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);
		self::assertSame( 'confirmation_changed', $result );
		self::assertSame( 1, $lock->acquires );
		self::assertSame( array( array( 'ran_wp_release_updater_install_confirmed_release_v1', null, 'plugin', self::NATIVE_PLUGIN, '101', 'v2.0.0', '2.0.0', false, $confirmation ) ), $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	/** @return iterable<string, array{string}> */
	public static function unfinished_switches(): iterable {
		yield 'install failed' => array( 'failed' );
		yield 'updater refused' => array( 'release_older' );
	}

	#[DataProvider( 'unfinished_switches' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unfinished_switch_blocks_a_second_attempt_in_its_request_and_leaves_the_next_request_clean( string $install ): void {
		$installs                       = 0;
		[ $facade, $store, $registrar ] = $this->switch_facade(
			static function () use ( &$installs, $install ): string {
				++$installs;

				return $install;
			}
		);
		self::assertFalse( $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' )->successful() );
		$again = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $again->successful() );
		self::assertSame( 'release_unavailable', $again->code() );
		self::assertSame( 1, $installs );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertSame( array(), $store->transitions );

		// Nothing about the switch is stored, so the next request admits it again.
		[ $next ] = $this->switch_facade(
			static function () use ( &$installs ): string {
				++$installs;

				return 'installed';
			},
			store: $store
		);
		self::assertSame( 'release_enabled', $next->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' )->code() );
		self::assertSame( 2, $installs );
	}

	/**
	 * @param (callable(string, string, string, string, bool, string): string)|null $switch_install Null uses the published exact-install filter.
	 * @param (callable(string, string): bool)|null            $verify_nonce
	 * @param (callable(string, string): void)|null            $invalidate_native
	 * @param RuntimeReleaseStore|null                         $store             Shared with an earlier request's facade.
	 * @return array{NativeReleaseTrackingFacade, RuntimeReleaseStore, ManagedReleaseTargetRegistrar, RuntimeUpdaterLock}
	 */
	private function switch_facade( ?callable $switch_install, ?callable $verify_nonce = null, ?callable $invalidate_native = null, ?RuntimeReleaseStore $store = null ): array {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes    = $this->createStub( ThemeRepository::class );
		$store   ??= new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry();
		$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $providers );
		$lock      = new RuntimeUpdaterLock();
		$facade    = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			static fn ( string $type ): bool => 'plugin' === $type,
			$verify_nonce ?? static fn ( string $nonce ): bool => 'valid' === $nonce,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: $invalidate_native ?? static function (): void {
			},
			switch_install: $switch_install
		);

		return array( $facade, $store, $registrar, $lock );
	}

	/** @return list<array{hook: string, callback: callable, priority: int, acceptedArgs: int}> */
	private function shutdown_rechecks(): array {
		return array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'] ?? array(), static fn ( array $action ): bool => 'shutdown' === $action['hook'] && $action['callback'] instanceof \Closure ) );
	}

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
					'v1:' . str_repeat( 'b', 64 )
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
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type ) use ( &$invalidations ): void {
				$invalidations[] = $type;
			}
		);

		$plugin_nonce = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'prerelease' );
		$theme_nonce  = $facade->nonce_action( 'preflight', 'theme', 'example-theme', 1, 'stable' );
		self::assertSame( 'ran-booster-release-tracking-preflight-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111-prerelease', $plugin_nonce );
		self::assertTrue( $facade->preflight( 'plugin', 'example/example.php', 1, 'prerelease', $plugin_nonce )?->ready() );
		self::assertTrue( $facade->preflight( 'theme', 'example-theme', 1, 'stable', $theme_nonce )?->ready() );

		$stale_nonce = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 2, 'stable' );
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 2, 'stable', $stale_nonce ) );
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $plugin_nonce ) );
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'preview', 'nonce' ) );
		$allowed = false;
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'prerelease', $plugin_nonce ) );
		$allowed = true;

		$plugin = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::RELEASE_ASSET
		);
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $plugin_nonce ) );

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
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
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
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true
			);

			$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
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

	public function test_managed_release_reads_without_secret_authority_skip_the_default_lookup_profile(): void {
		$packages = array(
			'public'   => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL ),
			'explicit' => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, credential_id: 'package-profile' ),
		);
		$current  = 'public';
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$packages, &$current ): Package {
				return $packages[ $current ];
			}
		);
		$themes     = $this->createStub( ThemeRepository::class );
		$store      = new RuntimeReleaseStore( array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$lock       = new RuntimeUpdaterLock();
		$references = array();
		$providers  = $this->release_metadata_registry(
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered provider callable signature while returning a controlled result.
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( &$references ): RepositoryReleaseCandidateList {
				$references[] = $repository->credential_id;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
				}
				return new RepositoryReleaseCandidateList( array() );
			},
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered provider callable signature while returning a controlled result.
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( &$references ): RepositoryReleaseInspection {
				$references[] = $repository->credential_id;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
				}
				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v1:' . str_repeat( 'b', 64 ) );
			}
		);
		$facade                                   = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn (): string => 'public-profile'
		);
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		try {
			$nonce = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
			$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertTrue( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce )?->ready() );

			// A failed read under the package's own credential never falls back to the default lookup profile.
			$current = 'explicit';
			$nonce   = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
			$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertNull( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
		}

		self::assertSame( array( null, null, 'package-profile', 'package-profile' ), $references );
	}

	public function test_managed_release_reads_use_the_configured_public_lookup_profile_without_replacing_package_credentials(): void {
		$packages = array(
			'public'         => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL ),
			'explicit'       => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, credential_id: 'package-profile' ),
			'private'        => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, is_private: true, credential_id: 'private-profile' ),
			'private_lookup' => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, is_private: true ),
		);
		$current  = 'public';
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$packages, &$current ): Package {
				return $packages[ $current ];
			}
		);
		$themes             = $this->createStub( ThemeRepository::class );
		$store              = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock               = new RuntimeUpdaterLock();
		$profiles           = new InMemoryPublicRepositoryLookupProfileStore();
		$profiles->profiles = array( 'gh' => 'public-profile' );
		$references         = array();
		$failure_mode       = new class() {
			public string $value = 'typed';
		};
		$providers          = $this->release_metadata_registry(
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( &$references, &$failure_mode ): RepositoryReleaseCandidateList {
				$references[] = $repository;
				if ( in_array( $repository->credential_id, array( 'package-profile', 'private-profile' ), true ) ) {
					if ( 'typed' === $failure_mode->value ) {
						throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
					}
					if ( 'domain' === $failure_mode->value ) {
						throw new \RuntimeException( 'Fixture domain failure.' );
					}
				}

				return new RepositoryReleaseCandidateList( array() );
			},
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( &$references, &$failure_mode ): RepositoryReleaseInspection {
				$references[] = $repository;
				if ( in_array( $failure_mode->value, array( 'digest_missing', 'release_incompatible' ), true ) ) {
					throw RepositoryReleaseRejected::for_reason( $failure_mode->value );
				}
				if ( in_array( $repository->credential_id, array( 'package-profile', 'private-profile' ), true ) ) {
					if ( 'typed' === $failure_mode->value ) {
						throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
					}
					if ( 'domain' === $failure_mode->value ) {
						throw new \RuntimeException( 'Fixture domain failure.' );
					}
				}

				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v1:' . str_repeat( 'b', 64 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider )
		);

		foreach ( array( 'public', 'explicit' ) as $current ) {
			$nonce = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
			$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertTrue( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce )?->ready() );
		}

		self::assertSame( array( 'public-profile', 'public-profile', 'package-profile', 'public-profile', 'package-profile', 'public-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
		self::assertSame( array( false, false, false, false, false, false ), array_map( static fn ( RepositoryReference $reference ): bool => $reference->private, $references ) );

		foreach ( array( 'digest_missing', 'release_incompatible' ) as $mode ) {
			$failure_mode->value = $mode;
			$inspection          = $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '102', 'v2.0.0', 'stable', $nonce );
			if ( 'digest_missing' === $mode ) {
				self::assertInstanceOf( ReleaseTrackingPreflight::class, $inspection );
				self::assertSame( 'digest_missing', $inspection->reason_code() );
				self::assertFalse( $inspection->ready() );
			} else {
				self::assertNull( $inspection );
			}
		}
		$failure_mode->value = 'typed';

		$current    = 'private';
		$references = array();
		$nonce      = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce ) );
		self::assertSame( array( 'private-profile', 'private-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
		self::assertSame( array( true, true ), array_map( static fn ( RepositoryReference $reference ): bool => $reference->private, $references ) );

		// Every unreadable release read was logged by operation with the exception class and code only, never its message.
		$lines = $this->captured_log_lines();
		self::assertNotSame( array(), $lines );
		foreach ( $lines as $line ) {
			self::assertStringStartsWith( '[ran-booster] release read failed ', $line );
			self::assertStringContainsString( '"operation":"', $line );
			self::assertStringContainsString( '"provider":"gh"', $line );
			self::assertStringContainsString( 'ProviderRequestFailed', $line );
			self::assertStringNotContainsString( 'Fixture access failure', $line );
		}
		self::assertSame( array( 'list_release_candidates', 'inspect_release' ), array_slice( array_map( static fn ( string $line ): string => (string) preg_replace( '/\A.*"operation":"([a-z_]+)".*\z/', '$1', $line ), $lines ), -2 ) );

		$failure_mode->value = 'none';
		$current             = 'explicit';
		$references          = array();
		$nonce               = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertTrue( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce )?->ready() );
		self::assertSame( array( 'package-profile', 'package-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );

		$failure_mode->value = 'domain';
		$references          = array();
		$nonce               = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		self::assertSame( array( 'package-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );

		$failure_mode->value = 'none';
		$current             = 'private_lookup';
		$references          = array();
		$nonce               = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce ) );
		self::assertSame( array(), $references );
		self::assertNull( $packages['private_lookup']->get_repository()->reference->credential_id );

		$packages['branch_public'] = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$current                   = 'branch_public';
		$profiles->profiles        = array( 'gh' => 'public-profile' );
		$references                = array();
		$nonce                     = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );
		$preflight                 = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code() );
		self::assertSame( array( 'public-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
		self::assertNull( $packages['branch_public']->get_repository()->reference->credential_id );

		$packages['branch_explicit'] = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			credential_id: 'package-profile',
			source: PackageSource::BRANCH
		);
		$current                     = 'branch_explicit';
		$references                  = array();
		$failure_mode->value         = 'typed';
		$nonce                       = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );
		$preflight                   = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code() );
		self::assertSame( array( 'package-profile', 'public-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
		self::assertSame( 'package-profile', $packages['branch_explicit']->get_repository()->reference->credential_id );

		$references = array();
		$nonce      = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', 'invalid' ) );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 2, 'stable', $nonce ) );
		self::assertSame( array(), $references );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		self::assertSame( array( 'package-profile', 'public-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
		self::assertSame( PackageSource::BRANCH, $packages['branch_explicit']->get_source() );
	}

	public function test_only_an_anonymous_rate_limited_public_listing_reports_a_lookup_hint_provider(): void {
		$packages = array(
			'public'   => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL ),
			'explicit' => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, credential_id: 'package-profile' ),
		);
		$current  = 'public';
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$packages, &$current ): Package {
				return $packages[ $current ];
			}
		);
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock      = new RuntimeUpdaterLock();
		$profiles  = new InMemoryPublicRepositoryLookupProfileStore();
		$reason    = new class() {
			public string $value     = 'rate_limited';
			public int $inspections  = 0;
			public ?string $fallback = null;
		};
		$providers = $this->release_metadata_registry(
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( $reason ): RepositoryReleaseCandidateList {
				if ( 'none' === $reason->value ) {
					return new RepositoryReleaseCandidateList( array() );
				}
				if ( 'status_only' === $reason->value ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429 ) );
				}

				throw new ProviderRequestFailed( new ProviderFailure( $reason->value, 'http_5xx' === $reason->value ? 502 : 429 ) );
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $reason ): RepositoryReleaseInspection {
				++$reason->inspections;
				$failure = 'public-profile' === $repository->credential_id ? $reason->fallback ?? $reason->value : $reason->value;
				if ( 'none' === $failure && 'plugin' === $type ) {
					return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v1:' . str_repeat( 'b', 64 ) );
				}
				throw new ProviderRequestFailed( new ProviderFailure( $failure, 'http_5xx' === $failure ? 502 : 429 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider )
		);
		$list   = static function () use ( $facade ): ?RepositoryReleaseCandidateList {
			return $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' ) );
		};

		// Anonymous public lookup that was rate-limited: the provider is reported, secondary throttling included.
		self::assertNull( $list() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		$reason->value = 'rate_limited_secondary';
		self::assertNull( $list() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		// A limit reported only by its HTTP status still names the provider, with no time.
		$reason->value = 'status_only';
		self::assertNull( $list() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		self::assertSame(
			array(
				'provider' => $providers->metadata()['gh']->label,
				'retry_at' => null,
			),
			$facade->lookup_rate_limit()
		);
		$reason->value = 'rate_limited_secondary';

		// An unrelated outage is not helped by a lookup credential.
		$reason->value = 'http_5xx';
		self::assertNull( $list() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );

		// A selected lookup credential, or a package credential, is already in use.
		$reason->value      = 'rate_limited';
		$profiles->profiles = array( 'gh' => 'public-profile' );
		self::assertNull( $list() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		$profiles->profiles = array();
		$current            = 'explicit';
		self::assertNull( $list() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );

		self::assertNotNull( $facade->lookup_rate_limit() );

		// A successful listing clears the previous report.
		$current = 'public';
		self::assertNull( $list() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		$reason->value = 'none';
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $list() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		$inspect = static fn (): ?ReleaseTrackingPreflight => $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' ) );
		$results = array();
		foreach ( array( 'rate_limited', 'rate_limited_secondary' ) as $rate_limit ) {
			$reason->value = $rate_limit;
			$results[]     = $inspect()?->reason_code();
			self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		}
		$reason->value = 'http_5xx';
		$results[]     = $inspect();
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		$current            = 'explicit';
		$profiles->profiles = array( 'gh' => 'public-profile' );
		$reason->value      = 'rate_limited';
		$results[]          = $inspect()?->reason_code();
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		self::assertSame( 5, $reason->inspections );

		$reason->fallback = 'none';
		$results[]        = $inspect()?->ready();
		self::assertNull( $facade->lookup_rate_limit() );
		$reason->fallback = 'http_5xx';
		$results[]        = $inspect();
		self::assertNull( $facade->lookup_rate_limit() );
		self::assertSame( 9, $reason->inspections );
		self::assertSame( array( 'rate_limited', 'rate_limited', null, 'rate_limited', true, null ), $results );
	}

	public function test_an_anonymous_rate_limit_with_a_retry_time_pauses_anonymous_lookups_only(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		$plugins                                    = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL ) );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock      = new RuntimeUpdaterLock();
		$profiles  = new InMemoryPublicRepositoryLookupProfileStore();
		$calls     = new class() {
			/** @var list<?string> */
			public array $credentials = array();
		};
		$providers = $this->release_metadata_registry(
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered provider callable signature while returning a controlled result.
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( $calls ): RepositoryReleaseCandidateList {
				$calls->credentials[] = $repository->credential_id;

				throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 3540 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider )
		);
		$list   = static fn (): ?RepositoryReleaseCandidateList => $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' ) );

		$before = time();
		self::assertNull( $list() );
		$retry_at = $facade->lookup_rate_limit()['retry_at'] ?? null;
		self::assertIsInt( $retry_at );
		self::assertGreaterThanOrEqual( $before + 3540, $retry_at );
		self::assertSame( $retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );

		// While it lasts, an anonymous lookup is not sent and reports the same limit and retry time.
		self::assertNull( $list() );
		self::assertSame( array( null ), $calls->credentials );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		self::assertSame( $retry_at, $facade->lookup_rate_limit()['retry_at'] ?? null );

		// A lookup credential is never paused by the anonymous cooldown.
		$profiles->profiles = array( 'gh' => 'public-profile' );
		self::assertNull( $list() );
		self::assertSame( array( null, 'public-profile' ), $calls->credentials );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		unset( $GLOBALS['ran_booster_cooldown_transients'] );
	}

	public function test_private_enable_preflight_uses_only_the_saved_package_credential(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			is_private: true,
			credential_id: 'package-profile',
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes     = $this->createStub( ThemeRepository::class );
		$store      = new RuntimeReleaseStore();
		$lock       = new RuntimeUpdaterLock();
		$references = array();
		$providers  = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( &$references ): RepositoryReleaseCandidateList {
				unset( $type, $channel );
				$references[] = $repository;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
				}

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		$facade     = $this->facade(
			$plugins,
			$themes,
			$store,
			new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn (): string => 'public-profile'
		);

		$preflight_nonce = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );
		$preflight       = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $preflight_nonce );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $preflight->code() );
		self::assertSame(
			array( 'package-profile' ),
			array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references )
		);

		$references   = array();
		$enable_nonce = $facade->nonce_action( 'enable', 'plugin', 'example/example.php', 1 );
		$result       = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', $enable_nonce );

		self::assertFalse( $result->successful() );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $result->code() );
		self::assertSame(
			array( 'package-profile' ),
			array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references )
		);
		self::assertSame( array(), $store->transitions );
	}

	public function test_provider_preflight_fails_closed_across_identity_channel_and_operational_boundaries(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes           = $this->createStub( ThemeRepository::class );
		$store            = new RuntimeReleaseStore();
		$lock             = new RuntimeUpdaterLock();
		$mode             = new class() {
			public string $value = 'release_id';
		};
		$inspection_calls = 0;
		$providers        = $this->release_metadata_registry(
			list_releases: static function () use ( &$mode ): RepositoryReleaseCandidateList {
				if ( 'operational' === $mode->value ) {
					throw new \RuntimeException( 'token=must-not-escape' );
				}
				if ( 'none' === $mode->value ) {
					return new RepositoryReleaseCandidateList( array() );
				}
				if ( 'fallback' === $mode->value ) {
					return new RepositoryReleaseCandidateList(
						array(
							new RepositoryReleaseCandidate( '101', 'v3.0.0', '3.0.0', false, '2026-08-17T12:00:00Z', array() ),
							new RepositoryReleaseCandidate( '102', 'v2.0.0', '2.0.0', false, '2026-08-16T12:00:00Z', array( 'example.zip' ) ),
						)
					);
				}
				if ( 'incompatible_budget' === $mode->value ) {
					return new RepositoryReleaseCandidateList(
						array(
							new RepositoryReleaseCandidate( '101', 'v3.0.0', '3.0.0', false, '2026-08-17T12:00:00Z', array( 'example.zip' ) ),
							new RepositoryReleaseCandidate( '102', 'v2.5.0', '2.5.0', false, '2026-08-16T12:00:00Z', array( 'example.zip' ) ),
							new RepositoryReleaseCandidate( '103', 'v2.0.0', '2.0.0', false, '2026-08-15T12:00:00Z', array( 'example.zip' ) ),
						)
					);
				}

				$prerelease = 'channel' === $mode->value;
				$version    = 'hyphenated_stable' === $mode->value ? '2026-08' : ( $prerelease ? '2.0.0-beta' : '2.0.0' );
				return new RepositoryReleaseCandidateList(
					array(
						new RepositoryReleaseCandidate(
							'101',
							$prerelease ? 'v2.0.0-beta' : ( 'hyphenated_stable' === $mode->value ? 'v2026-08' : 'v2.0.0' ),
							$version,
							$prerelease,
							'2026-08-17T12:00:00Z',
							array( 'example.zip' )
						),
					)
				);
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( &$mode, &$inspection_calls ): RepositoryReleaseInspection {
				++$inspection_calls;
				unset( $type, $repository, $channel );
				if ( 'incompatible_budget' === $mode->value || ( 'fallback' === $mode->value && '101' === $release_id ) ) {
					throw RepositoryReleaseRejected::for_reason( 'fallback' === $mode->value ? 'package_asset_missing' : 'release_incompatible' );
				}

				return new RepositoryReleaseInspection(
					'release_id' === $mode->value ? '999' : $release_id,
					'tag' === $mode->value ? 'v2.0.1' : $tag,
					'version' === $mode->value ? '2.0.1' : ( 'hyphenated_stable' === $mode->value ? '2026-08' : '2.0.0' ),
					str_repeat( 'a', 40 ),
					'package_root' === $mode->value ? 'other' : 'example',
					'main_file' === $mode->value ? 'other.php' : 'example.php',
					'v1:' . str_repeat( 'b', 64 )
				);
			}
		);
		$facade           = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar(
				$plugins,
				$themes,
				$store,
				$lock,
				$providers
			),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);
		$nonce            = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );

		foreach ( array( 'release_id', 'tag', 'version', 'package_root', 'main_file' ) as $mode->value ) {
			$result = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
			self::assertNotNull( $result );
			self::assertSame( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $result->code(), $mode->value );
			self::assertSame( 'release_identity_mismatch', $result->reason_code(), $mode->value );
			// The ZIP's layout is named only when that is what differs.
			self::assertSame(
				array(
					'package_root' => 'other/example.php',
					'main_file'    => 'example/other.php',
				)[ $mode->value ] ?? '',
				$result->detail_text(),
				$mode->value
			);
		}

		$calls_before_fallback = $inspection_calls;
		$mode->value           = 'fallback';
		$result                = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::READY, $result->code() );
		self::assertSame( 'v2.0.0', $result->release_tag() );
		self::assertSame( '3.0.0', $result->detail_text() );
		self::assertSame( 'package_asset_missing', $result->reason_code() );
		self::assertSame( 2, $inspection_calls - $calls_before_fallback );

		$mode->value = 'channel';
		$result      = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $result->code() );
		self::assertSame( 'invalid_release', $result->reason_code() );

		$mode->value = 'none';
		$result      = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $result->code() );
		self::assertSame( 'no_releases', $result->reason_code() );

		$mode->value = 'operational';
		$result      = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $result->code() );
		self::assertSame( 'provider_unavailable', $result->reason_code() );
		self::assertStringNotContainsString( 'token', $result->reason_code() );

		$mode->value = 'hyphenated_stable';
		$result      = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $result->code() );

		$calls_before_budget = $inspection_calls;
		$mode->value         = 'incompatible_budget';
		$result              = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $result->code() );
		self::assertSame( 'release_incompatible', $result->reason_code() );
		self::assertSame( 'v3.0.0', $result->detail_text() );
		self::assertSame( 2, $inspection_calls - $calls_before_budget );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_preflight_looks_past_one_release_built_for_another_folder_or_main_file(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$plan      = new \stdClass();
		$inspected = array();
		$providers = $this->release_metadata_registry(
			list_releases: static fn (): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
				array_slice(
					array(
						new RepositoryReleaseCandidate( '101', 'v3.0.0', '3.0.0', false, '2026-08-17T12:00:00Z', array( 'example.zip' ) ),
						new RepositoryReleaseCandidate( '102', 'v2.5.0', '2.5.0', false, '2026-08-16T12:00:00Z', array( 'example.zip' ) ),
						new RepositoryReleaseCandidate( '103', 'v2.0.0', '2.0.0', false, '2026-08-15T12:00:00Z', array( 'example.zip' ) ),
					),
					0,
					$plan->releases ?? 3
				)
			),
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( $plan, &$inspected ): RepositoryReleaseInspection {
				unset( $type, $repository, $channel );
				$inspected[] = $release_id;
				$shape       = $plan->value[ $release_id ] ?? 'ok';
				if ( 'incompatible' === $shape ) {
					throw RepositoryReleaseRejected::for_reason( 'release_incompatible' );
				}

				return new RepositoryReleaseInspection(
					'id' === $shape ? '999' : $release_id,
					'tag' === $shape ? 'v9.9.9' : $tag,
					'version' === $shape ? '9.9.9' : ltrim( $tag, 'v' ),
					str_repeat( 'a', 40 ),
					match ( $shape ) {
						'root' => 'other',
						// A valid folder whose layout is too long to show as detail.
						'long' => str_repeat( 'a', 150 ),
						default => 'example',
					},
					'main' === $shape ? 'other.php' : 'example.php',
					'v1:' . str_repeat( 'b', 64 )
				);
			}
		);
		$facade    = $this->facade( $plugins, $this->createStub( ThemeRepository::class ), $store, $this->registrar( $plugins, $this->createStub( ThemeRepository::class ), $store, $lock, $providers ), $lock, $providers, static fn (): bool => true, static fn (): bool => true, metadata_eligible: static fn (): bool => true );
		$nonce     = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );
		$run       = static function ( array $shapes, int $releases = 3 ) use ( $facade, $nonce, $plan, &$inspected ): ReleaseTrackingPreflight {
			$plan->value    = $shapes;
			$plan->releases = $releases;
			$inspected      = array();
			$result         = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
			self::assertNotNull( $result );

			return $result;
		};

		$directory = sys_get_temp_dir() . '/ran-booster-layout-skip-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/capture.json', static fn (): int => strtotime( '2026-11-28T12:00:00Z' ) );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			// A newest release built for another folder or main file is skipped; the next compatible release is offered.
			foreach ( array( 'root', 'main' ) as $shape ) {
				$result = $run( array( '101' => $shape ) );
				self::assertSame( ReleaseTrackingPreflight::READY, $result->code(), $shape );
				self::assertSame( array( 'v2.5.0', '102', 'release_identity_mismatch', '3.0.0' ), array( $result->release_tag(), $result->release_identity(), $result->reason_code(), $result->detail_text() ), $shape );
				self::assertSame( array( '101', '102' ), $inspected, $shape );
			}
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
		// Each skip writes one line holding only its codes.
		self::assertSame( array_fill( 0, 2, '[ran-booster] release layout mismatch {"event":"release_layout_mismatch","outcome_code":"release_identity_mismatch"}' ), $entries );

		// After a layout skip, a listing-versus-inspection disagreement still stops the check, without naming a layout.
		foreach ( array( 'id', 'tag', 'version' ) as $shape ) {
			$result = $run(
				array(
					'101' => 'root',
					'102' => $shape,
				)
			);
			self::assertSame( array( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '' ), array( $result->code(), $result->reason_code(), $result->detail_text() ), $shape );
		}

		// Within the two-inspection bound, the newest release names the failure: its layout ...
		foreach ( array( 'main', 'incompatible' ) as $second ) {
			$result = $run(
				array(
					'101' => 'root',
					'102' => $second,
				)
			);
			self::assertSame( array( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', 'other/example.php' ), array( $result->code(), $result->reason_code(), $result->detail_text() ), $second );
			self::assertSame( array( '101', '102' ), $inspected, $second );
		}

		// A layout too long to show is still a layout rejection, never a provider-shaped result that workflow setup accepts.
		foreach ( array(
			'single release'           => array( array( '101' => 'long' ), 1, array( '101' ) ),
			'exhausted fallback'       => array(
				array(
					'101' => 'long',
					'102' => 'root',
				),
				3,
				array( '101', '102' ),
			),
			'before a provider reject' => array(
				array(
					'101' => 'long',
					'102' => 'incompatible',
				),
				3,
				array( '101', '102' ),
			),
		) as $case => [ $shapes, $releases, $expected ] ) {
			$result = $run( $shapes, $releases );
			self::assertSame( array( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '' ), array( $result->code(), $result->reason_code(), $result->detail_text() ), $case );
			self::assertSame( $expected, $inspected, $case );
		}

		// ... or the provider's rejection, as before.
		$result = $run(
			array(
				'101' => 'incompatible',
				'102' => 'root',
			)
		);
		self::assertSame( array( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'release_incompatible', 'v3.0.0' ), array( $result->code(), $result->reason_code(), $result->detail_text() ) );
		self::assertSame( array( '101', '102' ), $inspected );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_enable_reports_why_no_release_was_eligible_and_inspects_zip_less_releases(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes      = $this->createStub( ThemeRepository::class );
		$store       = new RuntimeReleaseStore();
		$lock        = new RuntimeUpdaterLock();
		$mode        = new class() {
			public string $value = 'none';
		};
		$inspections = 0;
		$providers   = $this->release_metadata_registry(
			list_releases: static function () use ( &$mode ): RepositoryReleaseCandidateList {
				// The asset names the listing shows for the newest release and for the one before it.
				$names = array(
					'no_zip'           => array( array(), array() ),
					'two_zips'         => array( array( 'a.zip', 'b.zip' ), array( 'a.zip', 'b.zip' ) ),
					'incompatible'     => array( array( 'example.zip' ), array( 'example.zip' ) ),
					'newest_one'       => array( array( 'example.zip' ), array() ),
					'newest_none'      => array( array(), array( 'a.zip', 'b.zip' ) ),
					'detail_known'     => array( array( 'example.zip' ), array() ),
					'detail_explained' => array( array( 'example.zip' ), array() ),
					'plus_tag'         => array( array(), array() ),
					'detail_other'     => array( array( 'example.zip' ), array() ),
					'detail_bad'       => array( array( 'a.zip', 'b.zip' ), array() ),
					'failure_missing'  => array( array( 'a.zip', 'b.zip' ), array() ),
					'failure_generic'  => array( array( 'a.zip', 'b.zip' ), array() ),
					'failure_wins'     => array( array( 'example.zip' ), array() ),
					'failure_other'    => array( array( 'a.zip', 'b.zip' ), array() ),
				)[ $mode->value ] ?? array( array(), array() );
				return new RepositoryReleaseCandidateList(
					'none' === $mode->value
						? array()
						: array(
							new RepositoryReleaseCandidate( '101', 'plus_tag' === $mode->value ? 'v3.0.0+build.1' : 'v3.0.0', '3.0.0', false, '2026-08-17T12:00:00Z', $names[0] ),
							new RepositoryReleaseCandidate( '102', 'v2.0.0', '2.0.0', false, '2026-08-16T12:00:00Z', $names[1] ),
							new RepositoryReleaseCandidate( '103', 'v1.0.0', '1.0.0', false, '2026-08-15T12:00:00Z', $names[0] ),
						)
				);
			},
			inspect: static function () use ( &$inspections, &$mode ): RepositoryReleaseInspection {
				++$inspections;
				throw RepositoryReleaseRejected::for_reason(
					array(
						'no_zip'              => 'package_asset_missing',
						'two_zips'            => 'package_asset_ambiguous',
						'newest_none'         => 'package_asset_missing',
						'plus_tag'            => 'package_asset_missing',
						'detail_known'        => 'package_header_missing',
						'detail_explained'    => 'package_asset_ambiguous',
						'digest_missing'      => 'digest_missing',
						'digest_failure_wins' => 'release_incompatible',
						'detail_other'        => 'release_incompatible',
						'detail_bad'          => 'package_asset_ambiguous',
						'failure_missing'     => 'package_asset_missing',
						'failure_generic'     => 'release_incompatible',
						'failure_wins'        => 'package_asset_missing',
						'failure_other'       => 'package_asset_ambiguous',
					)[ $mode->value ] ?? 'release_incompatible'
				);
			}
		);
		$facade      = fn (): NativeReleaseTrackingFacade => $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		foreach ( array(
			'none'                => array( 'no_releases', 0, '' ),
			// The listing's asset names are not trusted to be complete, so a release listed without a ZIP is still inspected.
			// They only choose the wording after inspection has rejected the release.
			'no_zip'              => array( 'package_asset_missing', 2, 'v3.0.0' ),
			'two_zips'            => array( 'package_asset_ambiguous', 2, 'v3.0.0' ),
			'incompatible'        => array( 'release_incompatible', 2, 'v3.0.0' ),
			// The newest release names the reason even when the one before it was rejected differently.
			'newest_one'          => array( 'release_incompatible', 2, 'v3.0.0' ),
			'newest_none'         => array( 'package_asset_missing', 2, 'v3.0.0' ),
			// A provider's own reason wins only when Core has copy for it; a known code without copy, an unknown
			// one and a malformed one fall back to the reason the listing shows.
			'detail_explained'    => array( 'package_asset_ambiguous', 2, 'v3.0.0' ),
			'digest_missing'      => array( 'digest_missing', 2, 'v3.0.0' ),
			'digest_failure_wins' => array( 'release_incompatible', 2, 'v3.0.0' ),
			'detail_known'        => array( 'release_incompatible', 2, 'v3.0.0' ),
			// A tag with a character a redirect cannot carry gives no detail, so the generic copy is used.
			'plus_tag'            => array( 'package_asset_missing', 2, '' ),
			'detail_other'        => array( 'release_incompatible', 2, 'v3.0.0' ),
			'detail_bad'          => array( 'package_asset_ambiguous', 2, 'v3.0.0' ),
			// A failure the provider carries wins over its legacy detail and over the listing's ZIP count; one Core has
			// no wording for falls back to the listing.
			'failure_missing'     => array( 'package_asset_missing', 2, 'v3.0.0' ),
			'failure_generic'     => array( 'release_incompatible', 2, 'v3.0.0' ),
			'failure_wins'        => array( 'package_asset_missing', 2, 'v3.0.0' ),
			'failure_other'       => array( 'package_asset_ambiguous', 2, 'v3.0.0' ),
		) as $case => $expected ) {
			$mode->value                                = $case;
			[ $reason, $expected_inspections, $detail ] = $expected;
			$inspections                                = 0;
			$result                                     = $facade()->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );

			self::assertFalse( $result->successful(), $case );
			self::assertSame( 'release_unavailable', $result->code(), $case );
			self::assertSame( $reason, $result->reason(), $case );
			self::assertSame( $detail, $result->detail(), $case );
			self::assertSame( $expected_inspections, $inspections, $case );
		}
		self::assertSame( array(), $store->transitions );

		$this->repository_rows["plugin\0example/example.php"]->source = 'unknown';
		$guard = $facade()->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertSame( 'release_unavailable', $guard->code() );
		self::assertSame( '', $guard->reason() );
	}

	public function test_provider_preflight_requires_the_complete_read_facet_set_before_remote_work(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			provider: 'partial',
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$provider  = new class() implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'partial' ), 'Non-release fixture', 'https://partial.example/', 'Owner' );
			}
		};
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$providers = new ProviderRegistry( array( $provider ) );
		$providers->seal();
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar(
				$plugins,
				$themes,
				$store,
				$lock,
				$providers
			),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);
		$nonce  = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );

		self::assertSame(
			ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER,
			$facade->status( 'plugin', 'example/example.php' )->eligibility()->code()
		);
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_complete_external_provider_can_preflight_after_native_target_ownership_lands(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			provider: 'bb',
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes     = $this->createStub( ThemeRepository::class );
		$list_calls = 0;
		$store      = new RuntimeReleaseStore();
		$lock       = new RuntimeUpdaterLock();
		$facade     = $this->facade(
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
			$this->release_metadata_registry(
				'bb',
				'https://bitbucket.example/',
				static function () use ( &$list_calls ): RepositoryReleaseCandidateList {
					++$list_calls;

					return new RepositoryReleaseCandidateList( array() );
				}
			),
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);
		$nonce      = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );

		$result = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );

		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $result->code() );
		self::assertSame( 'no_releases', $result->reason_code() );
		self::assertSame( 1, $list_calls );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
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
			static fn ( string $nonce, string $action ): bool => 'valid' === $nonce && $expected_action === $action,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'plugin', $identifier );
		$result = $facade->enable( 'plugin', $identifier, 1, 'stable', 'valid' );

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
			static fn ( string $nonce, string $action ): bool => 'valid' === $nonce && $expected_action === $action,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'plugin', 'example/example.php' );
		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );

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
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );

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
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'plugin', 'example/example.php' );
		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'nonce' );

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
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'theme', 'example-theme' );
		$result = $facade->enable( 'theme', 'example-theme', 1, 'prerelease', 'nonce' );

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
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		$status = $facade->status( 'plugin', 'example/example.php' );
		foreach ( array( 'stable', 'prerelease' ) as $channel ) {
			$result = $facade->change_channel( 'plugin', 'example/example.php', 1, $channel, 'nonce' );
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
					$facade->return_to_branch( 'plugin', 'example/example.php', 1, 'nonce' )->code(),
					$facade->change_channel( 'plugin', 'example/example.php', 1, 'prerelease', 'nonce' )->code(),
					$facade->enable( 'plugin', 'example/example.php', 1, 'prerelease', 'nonce' )->code(),
					$facade->change_channel( 'plugin', 'example/example.php', 1, 'stable', 'nonce' )->code(),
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

	public function test_facade_projects_native_diagnostics_and_refreshes_only_exact_release_revision(): void {
		$package = $this->package(
			'theme',
			'example-theme',
			'example-theme',
			DeploymentPolicy::AUTOMATIC
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $package ) );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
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
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
				target_factory: static fn ( mixed ...$options ): object => new RuntimeUpdaterFacade(
					diagnostics: array(
						'state'                => 'ready',
						'code'                 => 'release_available',
						'offered_version'      => '2.0.0',
						'last_check'           => 1_700_000_000,
						'next_check'           => 1_700_003_600,
						'installed_version'    => '1.0.0',
						'version_relationship' => 'newer',
					)
				)
			),
		);
		$registrar->register();
		$refreshes     = array();
		$answer        = new \stdClass();
		$answer->value = self::scoped_report();
		$lock          = new RuntimeUpdaterLock();
		$facade        = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			static function ( string $type, string $identifier ) use ( &$refreshes, $answer ): mixed {
				$refreshes[] = array( $type, $identifier );
				return $answer->value;
			},
			null,
			static fn (): bool => true
		);

		$status = $facade->status( 'theme', 'example-theme' );

		self::assertSame( '123456789', $status->provider_repository_id() );
		self::assertSame( '2.0.0', $status->latest_version() );
		self::assertSame( 'stable', $status->channel() );
		self::assertTrue( $status->update_available() );
		// This fixture's updater emits no observation, so even its success report is not a completed check.
		self::assertSame( 'refresh_unchecked', $facade->refresh( 'theme', 'example-theme', 1, 'nonce' )->code() );
		self::assertSame( array( array( 'theme', 'example-theme' ) ), $refreshes );
		$target = $registrar->target( 'theme', 'example-theme' );
		self::assertInstanceOf( RuntimeUpdaterFacade::class, $target );
		// The scoped filter resets only its own target, so the whole-type target refresh never runs.
		self::assertSame( 0, $target->refreshes() );
		// An updater that does not answer, or answers without a report, fails with no type-wide fallback.
		foreach ( array( null, 'yes', array( 'status' => 'succeeded' ), array( 'reason' => 'update_available' ) ) as $unanswered ) {
			$answer->value = $unanswered;
			self::assertSame( 'refresh_failed', $facade->refresh( 'theme', 'example-theme', 1, 'nonce' )->code() );
		}
		self::assertCount( 5, $refreshes );
		self::assertFalse( $facade->refresh( 'theme', 'example-theme', 2, 'nonce' )->successful() );
		self::assertCount( 5, $refreshes );
		self::assertSame( 0, $target->refreshes() );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
	}

	/** @return array<string, mixed> A scoped refresh report as the updater's refresh_target_v1 filter answers. */
	private static function scoped_report( string $status = 'succeeded', string $reason = 'update_available' ): array {
		return array(
			'status'                    => $status,
			'reason'                    => $reason,
			'policy'                    => 'manual',
			'relationship'              => null,
			'installed_version'         => '1.0.0',
			'candidate_version'         => null,
			'offered_version'           => null,
			'candidate_validation_code' => null,
			'offered'                   => false,
		);
	}

	/**
	 * A scoped refresh as the updater runs it: it emits its check observation, then answers its report.
	 *
	 * @return \Closure(): array<string, mixed>
	 */
	private static function observed_refresh( ManagedReleaseTargetRegistrar $registrar, string $status = 'succeeded', string $reason = 'no_newer_candidate' ): \Closure {
		return static function () use ( $registrar, $status, $reason ): array {
			$check_id = str_repeat( 'f', 32 );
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
					'relationship'              => null,
					'installed_version'         => '1.0.0',
					'candidate_version'         => null,
					'offered_version'           => null,
					'candidate_validation_code' => null,
				)
			);

			return self::scoped_report( $status, $reason );
		};
	}

	/** @return array<string, array{0:string, 1:string, 2:string, 3?:bool}> */
	public static function observed_check_outcomes(): array {
		return array(
			'disabled'      => array( 'skipped', 'policy_disabled', 'refresh_skipped_disabled' ),
			'forced off'    => array( 'skipped', 'policy_forced_off', 'refresh_skipped_forced_off' ),
			'not admitted'  => array( 'skipped', 'discovery_not_admitted', 'refresh_unchecked' ),
			'rejected'      => array( 'rejected', 'candidate_rejected', 'refresh_rejected' ),
			'failed'        => array( 'failed', 'release_list_failed', 'refresh_check_failed' ),
			'rate limited'  => array( 'failed', 'release_list_failed', 'refresh_rate_limited', true ),
			'inspect limit' => array( 'failed', 'candidate_inspection_failed', 'refresh_rate_limited', true ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'observed_check_outcomes' )]
	public function test_refresh_never_reports_success_for_a_check_that_did_not_succeed( string $status, string $reason, string $code, bool $rate_limited = false ): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		// No Activity store: the outcome must not depend on Activity recording.
		[$registrar] = $this->native_plugin_registrar( $package );
		$plugins     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store  = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$facade = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			static function () use ( $registrar, $status, $reason, $rate_limited ): array {
				$check_id = str_repeat( 'c', 32 );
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
						'relationship'              => null,
						'installed_version'         => '1.0.0',
						'candidate_version'         => null,
						'offered_version'           => null,
						'candidate_validation_code' => null,
					),
					$rate_limited
				);

				return self::scoped_report( $status, $reason );
			},
			null,
			static fn (): bool => true
		);

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( $code, $result->code() );
		self::assertSame( $rate_limited ? 'rate_limited' : $reason, $result->check_reason() );
	}

	public function test_a_refresh_that_observes_no_check_does_not_reuse_the_previous_outcome(): void {
		$package     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[$registrar] = $this->native_plugin_registrar( $package );
		$plugins     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store             = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$updater           = new \stdClass();
		$updater->observed = array( 'skipped', 'policy_disabled' );
		$updater->report   = self::scoped_report( 'skipped', 'policy_disabled' );
		$facade            = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			static function () use ( $registrar, $updater ): array {
				if ( null === $updater->observed ) {
					return $updater->report;
				}
				$check_id = str_repeat( 'd', 32 );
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
						'status'                    => $updater->observed[0],
						'reason'                    => $updater->observed[1],
						'relationship'              => null,
						'installed_version'         => '1.0.0',
						'candidate_version'         => null,
						'offered_version'           => null,
						'candidate_validation_code' => null,
					)
				);

				return $updater->report;
			},
			null,
			static fn (): bool => true
		);

		self::assertSame( 'refresh_skipped_disabled', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code() );

		// A success the updater observed completes the check.
		foreach ( array( 'update_available', 'no_newer_candidate', 'no_candidates' ) as $success ) {
			$updater->observed = array( 'succeeded', $success );
			$updater->report   = self::scoped_report( 'succeeded', $success );
			self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code(), $success );
		}

		// An unobserved, mismatched or unknown success never reads as a completed check, and the previous outcome is not reused.
		foreach ( array(
			'unobserved' => array( null, 'update_available' ),
			'mismatched' => array( array( 'succeeded', 'no_candidates' ), 'update_available' ),
			'unknown'    => array( array( 'succeeded', 'something_new' ), 'something_new' ),
		) as $case => [ $observed, $reported ] ) {
			$updater->observed = $observed;
			$updater->report   = self::scoped_report( 'succeeded', $reported );
			$unchecked         = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );
			self::assertSame( array( 'refresh_unchecked', 'check_not_observed' ), array( $unchecked->code(), $unchecked->check_reason() ), $case );
		}
		$updater->observed = null;

		// A busy runtime emits no observation; its report is the answer.
		$updater->report = self::scoped_report( 'failed', 'runtime_busy' );
		$busy            = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );
		self::assertSame( array( 'refresh_check_failed', 'runtime_busy' ), array( $busy->code(), $busy->check_reason() ) );

		// A runtime displaced after observing a success reports the loss, which wins.
		$updater->observed = array( 'succeeded', 'no_newer_candidate' );
		$updater->report   = self::scoped_report( 'failed', 'runtime_liveness_lost' );
		$lost              = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );
		self::assertSame( array( 'refresh_check_failed', 'runtime_liveness_lost' ), array( $lost->code(), $lost->check_reason() ) );
	}

	/** @return array<string, array{0:DeploymentPolicy, 1:?array<string, mixed>, 2:string, 3:string, 4:bool, 5?:bool}> */
	public static function read_only_check_answers(): array {
		$report = static fn ( string $status, string $reason, ?string $candidate = null ): array => array(
			'status'                    => $status,
			'reason'                    => $reason,
			'policy'                    => 'disabled',
			'relationship'              => null === $candidate ? null : 'newer',
			'installed_version'         => '1.0.0',
			'candidate_version'         => $candidate,
			'candidate_validation_code' => null,
			'offered'                   => false,
		);

		return array(
			'newer release'          => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'refresh_newer_while_off', 'newer_release_observed', true ),
			'no newer release'       => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_newer_candidate' ), 'refresh_current_while_off', 'no_newer_candidate', true ),
			'no candidates'          => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_candidates' ), 'refresh_current_while_off', 'no_candidates', true ),
			'rejected'               => array( DeploymentPolicy::DISABLED, $report( 'rejected', 'candidate_rejected' ), 'refresh_rejected', 'candidate_rejected', true ),
			'failed'                 => array( DeploymentPolicy::DISABLED, $report( 'failed', 'release_list_failed' ), 'refresh_check_failed', 'release_list_failed', true ),
			'rate limited'           => array( DeploymentPolicy::DISABLED, $report( 'failed', 'release_list_failed' ), 'refresh_rate_limited', 'rate_limited', true, true ),
			'inspect limit'          => array( DeploymentPolicy::DISABLED, $report( 'failed', 'candidate_inspection_failed' ), 'refresh_rate_limited', 'rate_limited', true, true ),
			'busy'                   => array( DeploymentPolicy::DISABLED, $report( 'failed', 'runtime_busy' ), 'refresh_check_failed', 'runtime_busy', true ),
			'forced off'             => array( DeploymentPolicy::DISABLED, $report( 'skipped', 'policy_forced_off' ), 'refresh_skipped_forced_off', 'policy_forced_off', true ),
			'older runtime'          => array( DeploymentPolicy::DISABLED, null, 'release_refreshed', '', false ),
			'offer claimed'          => array( DeploymentPolicy::DISABLED, array_replace( $report( 'succeeded', 'newer_release_observed', '2.0.0' ), array( 'offered' => true ) ), 'release_refreshed', '', false ),
			'not an array'           => array( DeploymentPolicy::DISABLED, null, 'release_refreshed', '', false ),
			'unobserved claim'       => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_newer_candidate' ) + array( 'unobserved' => true ), 'refresh_unchecked', 'check_not_observed', true ),
			'bad reason'             => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'Bad Reason' ), 'release_refreshed', '', false ),
			'unknown reason'         => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'something_new' ), 'refresh_unchecked', 'something_new', true ),
			'manual is not asked'    => array( DeploymentPolicy::MANUAL, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
			'automatic is not asked' => array( DeploymentPolicy::AUTOMATIC, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
		);
	}

	/**
	 * @param array<string, mixed>|null $report What the updater's read-only check filter answered.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'read_only_check_answers' )]
	public function test_check_releases_asks_the_read_only_check_only_while_updates_are_off( DeploymentPolicy $policy, ?array $report, string $code, string $check_reason, bool $answered, bool $rate_limited = false ): void {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy );
		$connection                                  = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar, , $target]                      = $this->native_plugin_registrar( $package, activity: $activity );
		$plugins                                     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store       = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$asked       = 0;
		$native      = 0;
		$invalidated = 0;
		$identity    = array(
			'network_id'          => 1,
			'blog_id'             => 1,
			'target_type'         => 'plugin',
			'installed_identity'  => self::NATIVE_PLUGIN,
			'provider_code'       => 'github',
			'repository_identity' => '123456789',
			'channel'             => 'stable',
			'binding_hash'        => str_repeat( 'b', 64 ),
		);
		$facade      = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			static function () use ( &$native, $registrar, $identity ): array {
				++$native;
				// The scoped refresh emits its own observation, as a native check does.
				$registrar->activity_check_started( array( 'check_id' => str_repeat( 'f', 32 ) ) + $identity );
				$registrar->activity_check_completed(
					array(
						'check_id'                  => str_repeat( 'f', 32 ),
						'status'                    => 'succeeded',
						'reason'                    => 'no_newer_candidate',
						'relationship'              => null,
						'installed_version'         => '1.0.0',
						'candidate_version'         => null,
						'offered_version'           => null,
						'candidate_validation_code' => null,
					)
				);
				return self::scoped_report( 'succeeded', 'no_newer_candidate' );
			},
			null,
			static function () use ( &$invalidated ): void {
				++$invalidated;
			},
			check_without_offer: static function () use ( &$asked, $registrar, $report, $identity, $rate_limited ): ?array {
				++$asked;
				// The updater emits the same observation actions as a native check.
				if ( null !== $report && ! isset( $report['unobserved'] ) && ! in_array( $report['reason'], array( 'policy_forced_off', 'runtime_busy', 'Bad Reason', 'something_new' ), true ) ) {
					$registrar->activity_check_started( array( 'check_id' => str_repeat( 'e', 32 ) ) + $identity );
					$registrar->activity_check_completed(
						array(
							'check_id'                  => str_repeat( 'e', 32 ),
							'status'                    => $report['status'],
							'reason'                    => $report['reason'],
							'relationship'              => $report['relationship'],
							'installed_version'         => $report['installed_version'],
							'candidate_version'         => $report['candidate_version'],
							'offered_version'           => null,
							'candidate_validation_code' => null,
						),
						$rate_limited
					);
				}

				return $report;
			}
		);

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );

		self::assertSame( $code, $result->code() );
		self::assertSame( $check_reason, $result->check_reason() );
		self::assertSame( DeploymentPolicy::DISABLED === $policy ? 1 : 0, $asked );
		// An answered check never also runs the scoped refresh, so Activity records it once.
		self::assertSame( $answered ? 0 : 1, $native );
		// Check releases never refreshes the whole target, whose refresh clears WordPress's cached
		// update check, nor uses the facade's own cache invalidation on any path.
		self::assertSame( 0, $target->refreshes() );
		self::assertSame( 0, $invalidated );
		if ( 'release_refreshed' === $code ) {
			// Nothing answered, or updates are on: the scoped refresh, never an up-to-date claim.
			self::assertTrue( $result->successful() );
			return;
		}
		self::assertFalse( $result->successful(), 'A check made while updates are off is never a success.' );
		self::assertSame( 'refresh_newer_while_off' === $code ? '2.0.0' : '', $result->detail() );
		if ( 'newer_release_observed' !== $check_reason ) {
			return;
		}
		$completions = array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE' ) ) );
		self::assertCount( 1, $completions );
		self::assertSame( 'succeeded', $completions[0]['args'][0] );
		self::assertSame( 'newer_release_observed', $completions[0]['args'][1] );
		self::assertSame( 'established', $completions[0]['args'][5] );
		// The Activity facts feed the past-observation row, which is never an offer.
		self::assertSame(
			array(
				'version' => '2.0.0',
				'at'      => '2026-11-13 10:00:00',
			),
			\RAN\Admin\PastReleaseObservation::from_record(
				array(
					'facts'   => $completions[0]['args'][4],
					'sort_at' => '2026-11-13 10:00:00',
				)
			)
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_the_default_read_only_check_calls_the_updater_filter_once_a_minute_per_package(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$report                                 = array(
			'status'            => 'succeeded',
			'reason'            => 'no_newer_candidate',
			'offered'           => false,
			'candidate_version' => null,
		);
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => null,
		);
		$package                                = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		[$registrar]                            = $this->native_plugin_registrar( $package );
		$plugins                                = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store  = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$facade = $this->facade( $plugins, $this->createStub( ThemeRepository::class ), $store, $registrar, new RuntimeUpdaterLock(), $this->release_metadata_registry(), static fn (): bool => true, static fn (): bool => true, self::observed_refresh( $registrar ), null, static fn (): bool => true );
		$state  = &$GLOBALS['ran_booster_read_only_check'];

		// An updater that does not answer, or answers with something that is not a report, is not
		// throttled, and falls back to the scoped refresh.
		$unanswered = array(
			null,
			'yes',
			true,
			array(
				'reason'  => 'no_newer_candidate',
				'offered' => false,
			),
		);
		foreach ( $unanswered as $answer ) {
			$state['answer'] = $answer;
			self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code() );
		}
		self::assertCount( 4, $state['calls'] );
		self::assertSame( array(), $state['transients'] );
		self::assertSame( array( 'ran_wp_release_updater_check_releases_v1', null, 'plugin', self::NATIVE_PLUGIN ), $state['calls'][0] );

		// A failed, unadmitted, unobserved or forced-off check starts no cooldown, so each retry reaches the updater again.
		$retried = array(
			array( 'failed', 'release_list_failed', 'refresh_check_failed' ),
			array( 'skipped', 'discovery_not_admitted', 'refresh_unchecked' ),
			array( 'succeeded', 'no_newer_candidate', 'refresh_unchecked' ),
			array( 'skipped', 'policy_forced_off', 'refresh_skipped_forced_off' ),
		);
		foreach ( $retried as [$status, $reason, $code] ) {
			$state['answer'] = array_replace(
				$report,
				array(
					'status' => $status,
					'reason' => $reason,
				)
			);

			$failed = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );
			$retry  = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );
			self::assertSame( $code, $failed->code() );
			self::assertSame( $code, $retry->code() );
		}
		self::assertCount( 12, $state['calls'] );
		self::assertSame( array(), $state['transients'] );

		// Each completed check, observed as the updater observes it, starts the cooldown.
		$completed = array(
			array( 'succeeded', 'newer_release_observed', 'newer', '2.0.0', 'refresh_newer_while_off' ),
			array( 'succeeded', 'no_newer_candidate', null, null, 'refresh_current_while_off' ),
			array( 'rejected', 'candidate_rejected', null, null, 'refresh_rejected' ),
		);
		foreach ( $completed as $index => [$status, $reason, $relationship, $candidate, $code] ) {
			$state['transients'] = array();
			$state['answer']     = static function () use ( $registrar, $report, $status, $reason, $relationship, $candidate ): array {
				$check_id = str_repeat( 'e', 32 );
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
						'offered_version'           => null,
						'candidate_validation_code' => null,
					)
				);

				return array_replace(
					$report,
					array(
						'status'            => $status,
						'reason'            => $reason,
						'candidate_version' => $candidate,
					)
				);
			};

			$first  = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );
			$second = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );

			self::assertSame( $code, $first->code() );
			self::assertCount( 13 + ( 2 * $index ), $state['calls'], 'The second click inside the minute never reaches the updater.' );
			self::assertCount( 1, $state['transients'] );
			self::assertSame( 60, current( $state['transients'] ) );
			self::assertSame( 'refresh_recent', $second->code() );
			self::assertSame( 'cooldown_active', $second->check_reason() );

			// A non-skipped settings save bypasses the standalone cooldown to verify its saved inputs, then keeps the standalone cooldown active.
			$after_save  = $facade->refresh_after_save( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );
			$third_click = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );

			self::assertSame( $code, $after_save->code() );
			self::assertCount( 14 + ( 2 * $index ), $state['calls'], 'A post-save refresh must bypass the updates-off cooldown and reach the updater.' );
			self::assertSame( 'refresh_recent', $third_click->code() );
			self::assertSame( 'cooldown_active', $third_click->check_reason() );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_the_default_check_releases_asks_the_updater_to_refresh_only_its_target(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$package                                = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[$registrar]                            = $this->native_plugin_registrar( $package );
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => self::observed_refresh( $registrar ),
		);
		$plugins                                = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store  = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$facade = $this->facade( $plugins, $this->createStub( ThemeRepository::class ), $store, $registrar, new RuntimeUpdaterLock(), $this->release_metadata_registry(), static fn (): bool => true, static fn (): bool => true, metadata_eligible: static fn (): bool => true );

		self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code() );
		self::assertSame( array( array( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', self::NATIVE_PLUGIN ) ), $GLOBALS['ran_booster_read_only_check']['calls'] );

		// An older or absent updater leaves the filter unanswered: a failure, never a whole-type check.
		$GLOBALS['ran_booster_read_only_check']['answer'] = null;
		self::assertSame( 'refresh_failed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code() );
		self::assertCount( 2, $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	public function test_check_releases_fails_closed_on_a_malformed_refresh_report(): void {
		$package     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		[$registrar] = $this->native_plugin_registrar( $package );
		$plugins     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store   = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$answer  = new \stdClass();
		$facade  = $this->facade( $plugins, $this->createStub( ThemeRepository::class ), $store, $registrar, new RuntimeUpdaterLock(), $this->release_metadata_registry(), static fn (): bool => true, static fn (): bool => true, static fn (): mixed => $answer->value, null, static fn (): bool => true );
		$reports = array(
			'empty reason'        => array_replace( self::scoped_report( 'failed' ), array( 'reason' => '' ) ),
			'empty success'       => array_replace( self::scoped_report(), array( 'reason' => '' ) ),
			'non-identifier'      => self::scoped_report( 'failed', 'Bad Reason' ),
			'unknown status'      => self::scoped_report( 'bogus', 'bogus' ),
			'missing offered'     => array_diff_key( self::scoped_report(), array( 'offered' => true ) ),
			'non-boolean offered' => array_replace( self::scoped_report(), array( 'offered' => 'yes' ) ),
		);

		$directory = sys_get_temp_dir() . '/ran-booster-refresh-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/capture.json', static fn (): int => strtotime( '2026-11-28T12:00:00Z' ) );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			foreach ( $reports as $case => $report ) {
				$answer->value = $report;
				self::assertSame( 'refresh_failed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code(), $case );
			}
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
		// Each refusal writes one line holding only its code.
		self::assertSame( array_fill( 0, count( $reports ), '[ran-booster] scoped release refresh unanswered {"event":"release_refresh_unanswered"}' ), $entries );
	}

	public function test_a_refused_read_only_answer_never_vouches_for_the_refresh(): void {
		$package     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		[$registrar] = $this->native_plugin_registrar( $package );
		$plugins     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store  = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$facade = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			// The scoped refresh claims the same success but emits no observation of its own.
			static fn (): array => self::scoped_report( 'succeeded', 'no_newer_candidate' ),
			null,
			static fn (): bool => true,
			// The read-only check is observed, but its answer claims an offer, so it is refused.
			check_without_offer: static fn (): array => array_replace( ( self::observed_refresh( $registrar ) )(), array( 'offered' => true ) )
		);

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );

		self::assertSame( array( 'refresh_unchecked', 'check_not_observed' ), array( $result->code(), $result->check_reason() ) );
	}

	public function test_the_vendored_updater_still_registers_the_read_only_check_this_adoption_consumes(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a vendored local source file, not a remote URL.
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/WordPress/NativePackageUpdater.php' );

		self::assertStringContainsString( "add_filter( 'ran_wp_release_updater_check_releases_v1'", $source );
		foreach ( array( 'status', 'reason', 'policy', 'relationship', 'installed_version', 'candidate_version', 'candidate_validation_code' ) as $key ) {
			self::assertStringContainsString( "'$key'", $source );
		}
		self::assertStringContainsString( '$report[\'offered\']', $source );
		foreach ( array( 'newer_release_observed', 'runtime_busy', 'policy_forced_off', 'runtime_liveness_lost' ) as $reason ) {
			self::assertStringContainsString( "'$reason'", $source );
		}
		// Check releases on an enabled target uses the scoped refresh (#1267).
		self::assertStringContainsString( "add_filter( 'ran_wp_release_updater_refresh_target_v1'", $source );
		self::assertStringContainsString( "'offered_version'", $source );
		// Only the whole target refresh clears WordPress's cached update check, so a Check releases
		// that never calls it leaves the other packages' offers alone.
		if ( 1 !== preg_match( '/public function refresh\(\): bool \{.*?\n\t\}/s', $source, $refresh ) ) {
			self::fail( 'The vendored updater no longer declares refresh().' );
		}
		self::assertSame( 1, substr_count( $refresh[0], 'delete_site_transient(' ) );
		self::assertSame( 1, substr_count( $source, 'delete_site_transient(' ) );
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
		$target  = new GitHubReleaseNativeTarget(
			new class() {
				public function theme( mixed ...$arguments ): object {
					unset( $arguments );

					return new \stdClass();
				}
			},
			'theme',
			'/wordpress/wp-content/themes/example-theme/style.css',
			'owner/example-theme',
			'123456789',
			null,
			'stable',
			'manual'
		);
		( new \ReflectionProperty( GitHubReleaseNativeTarget::class, 'updater' ) )->setValue( $target, $updater );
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
		self::assertSame( $target, $registrar->target( 'theme', 'example-theme' ), $registrar->failure_code( 'theme', 'example-theme' ) );
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true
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
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true
		);

		$result = $facade->refresh( 'theme', 'example-theme', 1, 'nonce' );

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
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true
		);

		$result = $facade->refresh( 'theme', 'example-theme', 1, 'nonce' );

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
		$facade          = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			metadata_eligible: static fn (): bool => true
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
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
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
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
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

	public function test_returning_to_branch_fails_closed_when_native_release_target_is_registered(): void {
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
		$provider  = new class() extends \stdClass implements RepositoryProvider, RepositoryReleaseSupport {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'Release fixture', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}

			public function expected_update_uri( RepositoryReference $repository ): string {
				return 'https://github.com/' . $repository->locator;
			}

			public function release_details_url( RepositoryReference $repository, string $tag ): string {
				return '' === $tag ? '' : $this->expected_update_uri( $repository ) . '/releases/tag/' . rawurlencode( $tag );
			}

			public function list_release_candidates( string $package_type, RepositoryReference $repository, string $channel ): RepositoryReleaseCandidateList {
				unset( $package_type, $repository, $channel );
				return new RepositoryReleaseCandidateList( array() );
			}

			public function inspect_release( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $channel ): RepositoryReleaseInspection {
				unset( $package_type, $repository, $provider_release_id, $tag, $channel );
				throw RepositoryReleaseRejected::for_reason( 'no_releases' );
			}

			public function acquire_release( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $expected_fingerprint, string $channel ): RepositoryReleaseArtifact {
				unset( $package_type, $repository, $provider_release_id, $tag, $expected_fingerprint, $channel );
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}

			public function acquire_release_one_shot( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $channel ): RepositoryReleaseOneShotAcquisition {
				unset( $package_type, $repository, $provider_release_id, $tag, $channel );
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}

			public function has_registered_native_target( string $package_type, string $installed_identifier ): bool {
				unset( $package_type, $installed_identifier );
				return false;
			}

			public function create_native_target(
				string $package_type,
				RepositoryReference $repository,
				string $metadata_file,
				string $package_root,
				string $installed_identifier,
				string $channel,
				string $deployment_policy
			): RepositoryReleaseNativeTarget {
				return new RuntimeUpdaterFacade(
					array(
						'targetType'        => $package_type,
						'repository'        => $repository,
						'plugin_file'       => $metadata_file,
						'pluginSlug'        => $package_root,
						'installedIdentity' => $installed_identifier,
						'channel'           => $channel,
						'autoUpdatePolicy'  => $deployment_policy,
					)
				);
			}
		};
		$providers = new ProviderRegistry( array( $provider ) );
		$providers->seal();
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$providers
		);
		$registrar->register();
		$target = $registrar->target( 'plugin', 'example/example.php' );
		self::assertInstanceOf( RuntimeUpdaterFacade::class, $target );
		$invalidated = array();
		$lock        = new RuntimeUpdaterLock();
		$facade      = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type ) use ( &$invalidated ): void {
				$invalidated[] = $type;
			}
		);

		$result = $facade->return_to_branch( 'plugin', 'example/example.php', 1, 'nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( 'branch_switch_unavailable', $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( array(), $invalidated );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_changing_release_channel_uses_same_source_cas_and_only_invalidates_native_state(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::AUTOMATIC
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration(
					'example',
					'example.php',
					'prerelease'
				),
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
		$invalidated    = array();
		$expected_nonce = 'ran-booster-release-tracking-change_channel-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111';
		$lock           = new RuntimeUpdaterLock();
		$facade         = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool =>
				'valid' === $nonce && $expected_nonce === $action,
			invalidate_native: static function ( string $type, string $identifier = '' ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			},
			metadata_eligible: static fn (): bool => true
		);

		self::assertSame( 'prerelease', $facade->status( 'plugin', 'example/example.php' )->channel() );
		$result = $facade->change_channel(
			'plugin',
			'example/example.php',
			1,
			'stable',
			'valid'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'release_channel_changed', $result->code() );
		$expected_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		self::assertSame(
			array(
				array(
					'type'              => 'plugin',
					'identifier'        => 'example/example.php',
					'expected_revision' => 1,
					'channel'           => 'stable',
					'user_id'           => $expected_user_id,
					'adoption_token'    => 'gh:123456789:11111111-1111-4111-8111-111111111111',
				),
			),
			$store->channel_changes
		);
		self::assertSame( array( array( 'plugin', 'example/example.php' ) ), $invalidated );
		$target = $registrar->target( 'plugin', 'example/example.php' );
		self::assertInstanceOf( RuntimeUpdaterFacade::class, $target );
		self::assertSame( 0, $target->refreshes() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 1, $lock->acquires );
		self::assertSame( array( '1700000002' ), $lock->releases );

		$store->channel_change_failure = new ManagedReleaseSubdirectoryNotSupported();
		$store->replace_configuration(
			'plugin',
			'example/example.php',
			new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' )
		);
		$preview_rejected = $facade->change_channel( 'plugin', 'example/example.php', 1, 'prerelease', 'valid' );
		self::assertFalse( $preview_rejected->successful() );
		self::assertSame( 'subdirectory_not_supported', $preview_rejected->code() );
		$store->replace_configuration(
			'plugin',
			'example/example.php',
			new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' )
		);
		$stable_rejected = $facade->change_channel( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $stable_rejected->successful() );
		self::assertSame( 'subdirectory_not_supported', $stable_rejected->code() );
		self::assertCount( 1, $store->channel_changes );
		$store->channel_change_failure = null;

		$store->channel_change_failure = new ManagedReleaseRepositorySourceUnavailable();
		$unavailable                   = $facade->change_channel( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $unavailable->successful() );
		self::assertSame( 'release_unavailable', $unavailable->code() );
		self::assertCount( 1, $store->channel_changes );
		$store->channel_change_failure = null;

		$lock->release_succeeds = false;
		$release_failed         = $facade->change_channel(
			'plugin',
			'example/example.php',
			1,
			'stable',
			'valid'
		);
		// Lock release failure leaves auto_updater.lock occupied and must fail closed as uncertain.
		self::assertFalse( $release_failed->successful() );
		self::assertSame( 'management_state_uncertain', $release_failed->code() );
		self::assertCount( 2, $store->channel_changes );
		self::assertSame( 5, $lock->acquires );
		self::assertSame( array( '1700000002', '1700000002', '1700000002', '1700000002', '1700000002' ), $lock->releases );

		$store->replace_configuration(
			'plugin',
			'example/example.php',
			new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' )
		);
		$lock->release_succeeds = true;
		$lock->on_release       = static function (): void {
			throw new \RuntimeException( 'lock release threw' );
		};
		$release_threw          = $facade->change_channel(
			'plugin',
			'example/example.php',
			1,
			'stable',
			'valid'
		);
		self::assertFalse( $release_threw->successful() );
		self::assertSame( 'management_state_uncertain', $release_threw->code() );
		$lock->on_release = null;
		self::assertCount( 3, $store->channel_changes );
		self::assertSame( 6, $lock->acquires );

		$invalid = $facade->change_channel(
			'plugin',
			'example/example.php',
			1,
			'preview',
			'valid'
		);
		self::assertFalse( $invalid->successful() );
		self::assertSame( 'forbidden', $invalid->code() );
		self::assertCount( 3, $store->channel_changes );
	}

	public function test_changing_to_current_release_channel_is_anoop_but_stale_revision_still_fails(): void {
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
		$store       = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$lock        = new RuntimeUpdaterLock();
		$invalidated = array();
		$registrar   = $this->registrar(
			$plugins,
			$themes,
			$store,
			$lock,
			$this->release_metadata_registry()
		);
		$facade      = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type ) use ( &$invalidated ): void {
				$invalidated[] = $type;
			}
		);

		$current = $facade->change_channel( 'plugin', 'example/example.php', 1, 'stable', 'valid' );

		self::assertTrue( $current->successful() );
		self::assertSame( 'release_channel_current', $current->code() );
		self::assertSame( 'Stable is already the active release track. No settings were changed.', $current->message() );
		self::assertSame( array(), $store->channel_changes );
		self::assertSame( array(), $invalidated );
		self::assertSame( 0, $lock->acquires );

		$stale = $facade->change_channel( 'plugin', 'example/example.php', 2, 'prerelease', 'valid' );

		self::assertFalse( $stale->successful() );
		self::assertSame( 'source_changed', $stale->code() );
		self::assertStringContainsString( 'Refresh this browser page', $stale->message() );
		self::assertSame( array(), $store->channel_changes );
		self::assertSame( array(), $invalidated );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_recreated_native_adoption_rejects_registration_and_pending_download_for_both_types(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( false, true ) as $download_started ) {
				$this->repository_rows = array();
				$identifier            = 'plugin' === $type ? self::NATIVE_PLUGIN : 'example-theme';
				$registered            = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL );
				$replacement           = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL, uuid: '22222222-2222-4222-8222-222222222222' );
				$live                  = $registered;
				$plugins               = $this->createStub( PluginRepository::class );
				$themes                = $this->createStub( ThemeRepository::class );
				$plugins->method( 'all_deployment_plugins' )->willReturn( 'plugin' === $type ? array( $identifier => $registered ) : array() );
				$themes->method( 'all_deployment_themes' )->willReturn( 'theme' === $type ? array( $identifier => $registered ) : array() );
				$read = static function () use ( &$live ): Package {
					return $live;
				};
				$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( $read );
				$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback( $read );
				$store     = new RuntimeReleaseStore( array( $type . "\0" . $identifier => new ManagedReleaseConfiguration( 'plugin' === $type ? 'example' : 'example-theme', 'plugin' === $type ? 'example.php' : 'style.css' ) ) );
				$lock      = new RuntimeUpdaterLock();
				$registrar = $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() );
				$registrar->register();
				$extra = array(
					$type    => $identifier,
					'action' => 'update',
					'type'   => $type,
				);
				if ( $download_started ) {
					self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
				}
				$live = $replacement;
				$this->assert_native_authority_error(
					$download_started
					? $registrar->fence_native_mutation( false, $extra )
					: $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra )
				);
				self::assertSame( $download_started ? 1 : 0, $lock->acquires );
				self::assertSame( $download_started ? array( '1700000002' ) : array(), $lock->releases );
			}
		}
	}

	public function test_recreated_adoption_rejects_old_release_settings_forms_and_replacement_during_authorization(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ) as $source ) {
				foreach ( array( false, true ) as $replace_after_nonce ) {
					$this->repository_rows = array();
					$identifier            = 'plugin' === $type ? self::NATIVE_PLUGIN : 'example-theme';
					$old                   = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL, source: $source );
					$new                   = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL, source: $source, uuid: '22222222-2222-4222-8222-222222222222' );
					$live                  = $old;
					$plugins               = $this->createStub( PluginRepository::class );
					$themes                = $this->createStub( ThemeRepository::class );
					$read                  = static function () use ( &$live ): Package {
						return $live;
					};
					$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( $read );
					$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback( $read );
					$store     = new RuntimeReleaseStore( array( $type . "\0" . $identifier => new ManagedReleaseConfiguration( 'plugin' === $type ? 'example' : 'example-theme', 'plugin' === $type ? 'example.php' : 'style.css' ) ) );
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
						static function ( string $nonce, string $action ) use ( &$live, $new, $replace_after_nonce ): bool {
							$valid = $nonce === $action;
							if ( $valid && $replace_after_nonce ) {
								$live = $new;
							}
							return $valid;
						},
						metadata_eligible: static fn (): bool => true
					);
					$operation = PackageSource::BRANCH === $source ? 'enable' : 'return_to_branch';
					$nonce     = $facade->nonce_action( $operation, $type, $identifier, 1 );
					$run       = static fn () => PackageSource::BRANCH === $source
					? $facade->enable( $type, $identifier, 1, 'stable', $nonce )
					: $facade->return_to_branch( $type, $identifier, 1, $nonce );
					$live      = $replace_after_nonce ? $old : $new;
					self::assertSame( $replace_after_nonce ? 'source_changed' : 'forbidden', $run()->code() );
					self::assertSame( array(), $store->transitions );
				}
			}
		}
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

	/**
	 * @param callable(string, RepositoryReference, string): RepositoryReleaseCandidateList|null $list_releases
	 * @param callable(string, RepositoryReference, string, string, string): RepositoryReleaseInspection|null $inspect
	 */
	private function release_metadata_registry(
		string $code = 'gh',
		string $base_url = 'https://github.com/',
		?callable $list_releases = null,
		?callable $inspect = null,
		?callable $target_factory = null,
		bool|\Throwable $collision = false
	): ProviderRegistry {
		$registry = new ProviderRegistry(
			array( new RuntimeReleaseProvider( $code, $base_url, $list_releases, $inspect, $target_factory, $collision ) )
		);
		$registry->seal();

		return $registry;
	}

	private function metadata_only_registry( string $code = 'gh', string $base_url = 'https://github.com/' ): ProviderRegistry {
		$provider = new class( $code, $base_url ) implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private string $code, private string $base_url ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( $this->code ), 'Non-release fixture', $this->base_url, 'Owner' );
			}
		};
		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();

		return $registry;
	}

	public function test_native_check_envelopes_capture_before_work_and_reject_foreign_or_malformed_reports(): void {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$connection                                  = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar]                                 = $this->native_plugin_registrar( $package, activity: $activity );
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		$context = ( new \RAN\Admin\RepositoryBranchCheckEvidenceStore() )->activity_context( 'plugin', $package, 'release.check' );
		self::assertNotNull( $context['adoption_token'] );
		$started = array(
			'check_id'            => str_repeat( 'a', 32 ),
			'network_id'          => 1,
			'blog_id'             => 1,
			'target_type'         => 'plugin',
			'installed_identity'  => self::NATIVE_PLUGIN,
			'provider_code'       => 'github',
			'repository_identity' => '123456789',
			'channel'             => 'stable',
			'binding_hash'        => str_repeat( 'b', 64 ),
		);
		foreach ( array( array( 'blog_id' => 2 ), array( 'repository_identity' => 'foreign' ), array( 'channel' => 'prerelease' ), array( 'binding_hash' => 'bad' ) ) as $wrong ) {
			$registrar->activity_check_started( array_replace( $started, $wrong ) );
		}
		self::assertCount( 0, $connection->inserted );
		$registrar->activity_check_started( $started );
		$registrar->activity_check_started( $started );
		self::assertCount( 1, $connection->inserted );
		self::assertSame( \RAN\AdoptionIdentity::of( $package ), $connection->inserted[0]['adoption_token'] );
		$completed = array(
			'check_id'                  => $started['check_id'],
			'status'                    => 'succeeded',
			'reason'                    => 'candidate_rejected',
			'relationship'              => 'newer',
			'installed_version'         => '1.0.0',
			'candidate_version'         => '2.0.0',
			'offered_version'           => null,
			'candidate_validation_code' => 'candidate_validation_failed',
		);
		$count     = count( $connection->queries );
		$registrar->activity_check_completed( $completed );
		self::assertCount( $count, $connection->queries );
		$completed['status'] = 'rejected';
		$registrar->activity_check_completed( $completed );
		$completion = end( $connection->prepared );
		self::assertIsArray( $completion );
		self::assertSame( 'rejected', $completion['args'][0] );
		self::assertSame( 'none', $completion['args'][5] );
		self::assertSame( 1, $completion['args'][7] );
		$missing = $completed;
		unset( $missing['offered_version'] );
		$missing['extra'] = null;
		$count            = count( $connection->queries );
		$registrar->activity_check_completed( $missing );
		self::assertCount( $count, $connection->queries );
	}

	public function test_producer_shaped_candidate_validation_codes_complete_activity_and_project_into_messages_and_support_report(): void {
		[$registrar, , $connection] = $this->recording_world();
		$cases                      = array(
			array(
				'check_id'                  => str_repeat( '1', 32 ),
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => 'newer',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '2.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => 'candidate_admission_rejected',
				'expected_reason'           => 'candidate_admission_rejected',
				'expected_message'          => 'The release candidate was not admitted for installation.',
				'expected_check_code'       => 'refresh_rejected',
			),
			array(
				'check_id'                  => str_repeat( '2', 32 ),
				'status'                    => 'failed',
				'reason'                    => 'candidate_invalid',
				'relationship'              => null,
				'installed_version'         => '1.0.0',
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => 'candidate_list_invalid',
				'expected_reason'           => 'candidate_list_invalid',
				'expected_message'          => 'The available release list could not be validated.',
				'expected_check_code'       => 'refresh_check_failed',
			),
			array(
				'check_id'                  => str_repeat( '3', 32 ),
				'status'                    => 'succeeded',
				'reason'                    => 'no_newer_candidate',
				'relationship'              => 'same',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '1.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => 'candidate_not_newer',
				'expected_reason'           => 'candidate_not_newer',
				'expected_message'          => 'The release candidate is not newer than the installed version.',
				'expected_check_code'       => 'release_current',
			),
		);

		foreach ( $cases as $index => $case ) {
			$registrar->activity_check_started(
				array(
					'check_id'            => $case['check_id'],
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
					'check_id'                  => $case['check_id'],
					'status'                    => $case['status'],
					'reason'                    => $case['reason'],
					'relationship'              => $case['relationship'],
					'installed_version'         => $case['installed_version'],
					'candidate_version'         => $case['candidate_version'],
					'offered_version'           => $case['offered_version'],
					'candidate_validation_code' => $case['candidate_validation_code'],
				)
			);

			self::assertSame(
				array(
					'status' => $case['status'],
					'reason' => $case['expected_reason'],
				),
				$registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN )
			);
			$row = $connection->rows[ $index ];
			self::assertSame( $case['status'], $row['status'] );
			self::assertSame( $case['expected_reason'], $row['reason'] );
			self::assertSame( $case['expected_message'], \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) $row['status'], (string) $row['reason'] ) );
			self::assertSame(
				$case['expected_check_code'],
				\RAN\Admin\ReleaseManagement\ReleaseTrackingOperations::check_code(
					array(
						'status' => (string) $row['status'],
						'reason' => (string) $row['reason'],
					)
				)
			);
		}

		$read_connection               = new \RAN\Tests\Activity\ActivityConnection();
		$read_connection->read_results = array(
			array_map( static fn ( array $row ): object => (object) $row, $connection->rows ),
		);
		$report                        = new \RAN\Troubleshooting\SupportReport(
			new \RAN\Troubleshooting\InstallationFacts( new \RAN\RepositoryProvider\ProviderRegistry() ),
			activity: new \RAN\Activity\ActivityStore( $read_connection )
		);
		$decoded                       = json_decode( $report->generate( array() )['text'], true, 512, JSON_THROW_ON_ERROR );
		$records                       = $decoded['sections']['activity']['data']['records'];
		self::assertSame(
			array( 'candidate_admission_rejected', 'candidate_list_invalid', 'candidate_not_newer' ),
			array_column( $records, 'reason' )
		);
		self::assertSame(
			array( 'rejected', 'failed', 'succeeded' ),
			array_column( $records, 'status' )
		);
	}

	public function test_direct_candidate_admission_rejected_reason_completes_activity_and_records_outcome(): void {
		[$registrar, , $connection] = $this->recording_world();
		$check_id                   = str_repeat( '4', 32 );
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
				'status'                    => 'rejected',
				'reason'                    => 'candidate_admission_rejected',
				'relationship'              => 'newer',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '2.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => 'candidate_admission_rejected',
			)
		);

		self::assertSame(
			array(
				'status' => 'rejected',
				'reason' => 'candidate_admission_rejected',
			),
			$registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN )
		);
		self::assertCount( 1, $connection->rows );
		self::assertSame( 'rejected', $connection->rows[0]['status'] );
		self::assertSame( 'candidate_admission_rejected', $connection->rows[0]['reason'] );
	}

	public function test_inspect_candidate_preserves_all_20_concrete_rejection_details_and_provider_failures(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$lock      = new RuntimeUpdaterLock();
		$rejection = new class() {
			public ?\Throwable $throwable = null;
		};
		$providers = $this->release_metadata_registry(
			list_releases: static function () use ( $rejection ): RepositoryReleaseCandidateList {
				if ( $rejection->throwable instanceof \Throwable ) {
					throw $rejection->throwable;
				}
				return new RepositoryReleaseCandidateList(
					array(
						new RepositoryReleaseCandidate( '101', 'v2.0.0', '2.0.0', false, '2026-01-01T00:00:00Z', array( 'example.zip' ) ),
					)
				);
			},
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The release-runtime fixture callback retains the registered inspect callable signature.
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $rejection ): RepositoryReleaseInspection {
				unset( $type, $repository );
				if ( $rejection->throwable instanceof \Throwable ) {
					throw $rejection->throwable;
				}
				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true
		);
		$nonce  = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );

		$details = array(
			'digest_missing',
			'download_digest_mismatch',
			'package_asset_missing',
			'package_asset_ambiguous',
			'package_type_mismatch',
			'package_header_missing',
			'package_header_invalid',
			'package_header_ambiguous',
			'release_version_mismatch',
			'release_version_invalid',
			'package_update_uri_missing',
			'package_update_uri_invalid',
			'package_compatibility_invalid',
			'package_archive_too_large',
			'package_archive_size_invalid',
			'package_archive_unreadable',
			'package_archive_entry_limit',
			'package_archive_path_unsafe',
			'package_archive_path_duplicate',
			'package_archive_root_invalid',
		);
		self::assertCount( 20, $details );

		foreach ( $details as $detail ) {
			$rejection->throwable = RepositoryReleaseRejected::for_reason( $detail );
			$preflight            = $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce );

			self::assertNotNull( $preflight, $detail );
			self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code(), $detail );
			self::assertSame( $detail, $preflight->reason_code(), $detail );
		}

		// Generic release_incompatible without a gate-specific code still fails closed to null.
		$rejection->throwable = RepositoryReleaseRejected::for_reason( 'release_incompatible' );
		self::assertNull( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '102', 'v2.0.0', 'stable', $nonce ) );

		// PHP-only and WordPress-only incompatibility stay distinct through both inspect_candidate() and ManagedReleaseBrowserOperations::inspect().
		$operations = new \RAN\Admin\ReleaseManagement\ManagedReleaseBrowserOperations(
			new \RAN\Admin\ReleaseManagement\NativeManagedReleaseBrowser( $facade ),
			$facade
		);
		foreach ( array( 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ) as $compat_reason ) {
			$rejection->throwable = RepositoryReleaseRejected::for_reason( $compat_reason );

			$preflight = $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '104', 'v2.0.0', 'stable', $nonce );
			self::assertNotNull( $preflight, $compat_reason );
			self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code(), $compat_reason );
			self::assertSame( $compat_reason, $preflight->reason_code(), $compat_reason );

			$inspected = $operations->inspect( 'plugin', 'example/example.php', 1, '104', 'v2.0.0', 'stable', $nonce, $nonce );
			self::assertFalse( $inspected['successful'], $compat_reason );
			self::assertSame( 'unable_to_check', $inspected['code'], $compat_reason );
			self::assertSame( array( 'rejection_reason' => $compat_reason ), $inspected['data'], $compat_reason );
		}

		// Non-rate-limit ProviderFailure reasons are preserved across managed list, inspect, and browser operations.
		$list_nonce = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		foreach ( array( 'credential_expired', 'permission_denied', 'http_5xx' ) as $reason ) {
			$rejection->throwable = new \RAN\RepositoryProvider\ProviderRequestFailed( new ProviderFailure( $reason ) );

			$listed = $operations->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $list_nonce );
			self::assertSame( 'unable_to_check', $listed['code'], $reason );
			self::assertSame( array( 'provider_failure' => $reason ), $listed['data'], $reason );
			self::assertSame( $reason, $facade->lookup_provider_failure(), $reason );

			$inspected = $operations->inspect( 'plugin', 'example/example.php', 1, '103', 'v2.0.0', 'stable', $nonce, $nonce );
			self::assertSame( 'unable_to_check', $inspected['code'], $reason );
			self::assertSame( array( 'provider_failure' => $reason ), $inspected['data'], $reason );
			self::assertSame( $reason, $facade->lookup_provider_failure(), $reason );
		}

		// Branch preflight also preserves closed non-rate-limit ProviderFailure reasons.
		$branch_package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 2 );
		$branch_plugins = $this->createStub( PluginRepository::class );
		$branch_plugins->method( 'booster_plugin_from_file' )->willReturn( $branch_package );
		$branch_facade        = $this->facade(
			$branch_plugins,
			$themes,
			$store,
			$this->registrar( $branch_plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce_value, string $action ): bool => hash_equals( $action, $nonce_value ),
			metadata_eligible: static fn (): bool => true
		);
		$preflight_nonce      = $branch_facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 2, 'stable' );
		$rejection->throwable = new \RAN\RepositoryProvider\ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) );
		$branch_preflight     = $branch_facade->preflight( 'plugin', 'example/example.php', 2, 'stable', $preflight_nonce );
		self::assertNotNull( $branch_preflight );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $branch_preflight->code() );
		self::assertSame( 'credential_expired', $branch_preflight->reason_code() );
		self::assertSame( 'credential_expired', $branch_facade->lookup_provider_failure() );

		// ProviderRequestFailed with rate_limited preserves cooldown metadata and returns rate_limited preflight.
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$rejection->throwable = new \RAN\RepositoryProvider\ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 180 ) );
			$rate_limited         = $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '103', 'v2.0.0', 'stable', $nonce );

			self::assertNotNull( $rate_limited );
			self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $rate_limited->code() );
			self::assertSame( 'rate_limited', $rate_limited->reason_code() );
			self::assertSame( 'rate_limited', $facade->lookup_provider_failure() );
			self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
			self::assertIsInt( $facade->lookup_rate_limit()['retry_at'] ?? null );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}

		// Plain legacy provider exceptions (e.g., locked GitHub provider RuntimeException with HTTP status code 502/503)
		// preserve closed ProviderFailure reasons across managed list, inspect, and branch preflight without synthesizing cooldowns.
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			foreach ( array(
				401 => 'credential_rejected',
				403 => 'permission_denied',
				404 => 'repository_not_found_or_no_access',
				502 => 'http_5xx',
				503 => 'http_5xx',
			) as $status_code => $expected_reason ) {
				$rejection->throwable = new \RuntimeException( 'Upstream failed', $status_code );

				$listed = $operations->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $list_nonce );
				self::assertSame( 'unable_to_check', $listed['code'], (string) $status_code );
				self::assertSame( array( 'provider_failure' => $expected_reason ), $listed['data'], (string) $status_code );
				self::assertSame( $expected_reason, $facade->lookup_provider_failure(), (string) $status_code );
				self::assertNull( $facade->lookup_rate_limit(), (string) $status_code );
				self::assertNull( $facade->anonymous_rate_limit_provider(), (string) $status_code );
				self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'], (string) $status_code );

				$inspected = $operations->inspect( 'plugin', 'example/example.php', 1, '103', 'v2.0.0', 'stable', $nonce, $nonce );
				self::assertSame( 'unable_to_check', $inspected['code'], (string) $status_code );
				self::assertSame( array( 'provider_failure' => $expected_reason ), $inspected['data'], (string) $status_code );
				self::assertSame( $expected_reason, $facade->lookup_provider_failure(), (string) $status_code );
				self::assertNull( $facade->lookup_rate_limit(), (string) $status_code );
				self::assertNull( $facade->anonymous_rate_limit_provider(), (string) $status_code );
				self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'], (string) $status_code );

				$legacy_preflight = $branch_facade->preflight( 'plugin', 'example/example.php', 2, 'stable', $preflight_nonce );
				self::assertNotNull( $legacy_preflight, (string) $status_code );
				self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $legacy_preflight->code(), (string) $status_code );
				self::assertSame( $expected_reason, $legacy_preflight->reason_code(), (string) $status_code );
				self::assertSame( $expected_reason, $branch_facade->lookup_provider_failure(), (string) $status_code );
				self::assertNull( $branch_facade->lookup_rate_limit(), (string) $status_code );
				self::assertNull( $branch_facade->anonymous_rate_limit_provider(), (string) $status_code );
				self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'], (string) $status_code );
			}

			// Plain legacy 429 RuntimeException classifies as rate_limited without inventing a cooldown timestamp.
			$rejection->throwable = new \RuntimeException( 'Rate limited', 429 );
			$listed_429           = $operations->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $list_nonce );
			self::assertSame( 'unable_to_check', $listed_429['code'] );
			self::assertSame( 'rate_limited', $listed_429['data']['provider_failure'] ?? null );
			self::assertSame( 'rate_limited', $listed_429['data']['rejection_reason'] ?? null );
			self::assertSame( 'gh', $listed_429['data']['rate_limited_provider'] ?? null );
			$rate_limit_429 = $listed_429['data']['rate_limit'] ?? null;
			self::assertIsArray( $rate_limit_429 );
			self::assertNull( $rate_limit_429['retry_at'] );
			self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'] );

			// Unrecognized plain RuntimeException (code 0) is never misclassified as a provider failure.
			$rejection->throwable = new \RuntimeException( 'Unexpected internal error', 0 );
			$listed_unrecognized  = $operations->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $list_nonce );
			self::assertSame( 'unable_to_check', $listed_unrecognized['code'] );
			self::assertSame( array(), $listed_unrecognized['data'] );
			self::assertNull( $facade->lookup_provider_failure() );

			$inspected_unrecognized = $operations->inspect( 'plugin', 'example/example.php', 1, '103', 'v2.0.0', 'stable', $nonce, $nonce );
			self::assertSame( 'unable_to_check', $inspected_unrecognized['code'] );
			self::assertSame( array(), $inspected_unrecognized['data'] );
			self::assertNull( $facade->lookup_provider_failure() );

			$preflight_unrecognized = $branch_facade->preflight( 'plugin', 'example/example.php', 2, 'stable', $preflight_nonce );
			self::assertNotNull( $preflight_unrecognized );
			self::assertSame( 'provider_unavailable', $preflight_unrecognized->reason_code() );
			self::assertNull( $branch_facade->lookup_provider_failure() );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_two_credential_branch_preflight_resets_lookup_failure_before_each_attempt(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			credential_id: 'package-profile',
			source: PackageSource::BRANCH,
			source_revision: 2
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$store  = new RuntimeReleaseStore();
		$lock   = new RuntimeUpdaterLock();
		$state  = new class() {
			/** @var list<string|null> */
			public array $attempts             = array();
			public bool $succeed_second_lookup = false;
		};

		$providers = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( $state ): RepositoryReleaseCandidateList {
				unset( $type, $channel );
				$state->attempts[] = $repository->credential_id;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new \RuntimeException( 'Upstream', 503 );
				}
				if ( ! $state->succeed_second_lookup ) {
					throw new \RuntimeException( 'Unexpected', 0 );
				}
				return new RepositoryReleaseCandidateList(
					array(
						new RepositoryReleaseCandidate( '101', 'v2.0.0', '2.0.0', false, '2026-01-01T00:00:00Z', array( 'example.zip' ) ),
					)
				);
			},
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The release-runtime fixture callback retains the registered inspect callable signature.
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ): RepositoryReleaseInspection {
				unset( $type, $repository );
				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce_value, string $action ): bool => hash_equals( $action, $nonce_value ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn (): string => 'public-profile'
		);
		$nonce  = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 2, 'stable' );

		// Attempt 1 fails with legacy HTTP 503, Attempt 2 fails with unclassified code-0 exception -> lookup_provider_failure() is cleared to null.
		$preflight = $facade->preflight( 'plugin', 'example/example.php', 2, 'stable', $nonce );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $preflight->code() );
		self::assertSame( 'provider_unavailable', $preflight->reason_code() );
		self::assertNull( $facade->lookup_provider_failure() );
		self::assertNull( $facade->lookup_rate_limit() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		self::assertSame( array( 'package-profile', 'public-profile' ), $state->attempts );

		// Attempt 1 fails with legacy HTTP 503, Attempt 2 succeeds -> READY with cleared lookup failure state.
		$state->attempts              = array();
		$state->succeed_second_lookup = true;
		$recovered                    = $facade->preflight( 'plugin', 'example/example.php', 2, 'stable', $nonce );
		self::assertNotNull( $recovered );
		self::assertTrue( $recovered->ready() );
		self::assertNull( $facade->lookup_provider_failure() );
		self::assertNull( $facade->lookup_rate_limit() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		self::assertSame( array( 'package-profile', 'public-profile' ), $state->attempts );
	}

	public function test_native_download_and_mutation_fence_catches_log_secret_free_exceptions(): void {
		$directory = sys_get_temp_dir() . '/ran-registrar-catches-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$throwing_plugins = $this->createStub( PluginRepository::class );
			$throwing_plugins->method( 'booster_plugin_from_file' )->willThrowException( new \RuntimeException( 'ghp_secret_snapshot_failure_1234567890' ) );
			$registrar  = new ManagedReleaseTargetRegistrar(
				$throwing_plugins,
				$this->createStub( ThemeRepository::class ),
				new RuntimeReleaseStore(),
				new RuntimeUpdaterLock(),
				new ProviderRegistry()
			);
			$hook_extra = array(
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => self::NATIVE_PLUGIN,
			);

			$download_reply = $registrar->authorize_native_download( false, 'token', new \stdClass(), $hook_extra );
			$fence_reply    = $registrar->fence_native_mutation( true, $hook_extra );

			self::assertInstanceOf( \WP_Error::class, $download_reply );
			self::assertSame( 'ran_booster_native_update_authority_changed', $download_reply->get_error_code() );
			self::assertInstanceOf( \WP_Error::class, $fence_reply );
			self::assertSame( 'ran_booster_native_update_authority_changed', $fence_reply->get_error_code() );

			$lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertCount( 2, $lines );
			self::assertStringContainsString( '"step":"authorize_native_download"', $lines[0] );
			self::assertStringContainsString( '"step":"fence_native_mutation"', $lines[1] );
			foreach ( $lines as $line ) {
				self::assertStringContainsString( '"operation":"plugin"', $line );
				self::assertStringContainsString( '"exception_class":"RuntimeException"', $line );
				self::assertStringNotContainsString( 'ghp_secret_snapshot_failure', $line );
			}
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	public function test_unmanaged_and_removed_targets_do_not_create_native_check_history(): void {
		$package                                 = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$connection                              = new \RAN\Tests\Activity\ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$removed                                 = false;
		$reads                                   = 0;
		[$registrar]                             = $this->native_plugin_registrar(
			$package,
			static function () use ( $package, &$removed, &$reads ): Package {
				++$reads;
				// @phpstan-ignore if.alwaysFalse (This callback runs again after the captured flag changes below.)
				if ( $removed ) {
					throw new \RAN\Storage\PluginNotFound();
				}
				return $package;
			},
			new \RAN\Activity\ActivityStore( $connection )
		);
		$event                                   = array(
			'check_id'            => str_repeat( 'a', 32 ),
			'network_id'          => 1,
			'blog_id'             => 1,
			'target_type'         => 'plugin',
			'installed_identity'  => 'unmanaged/plugin.php',
			'provider_code'       => 'github',
			'repository_identity' => '123456789',
			'channel'             => 'stable',
			'binding_hash'        => str_repeat( 'b', 64 ),
		);
		$before                                  = $reads;
		$registrar->activity_check_started( $event );
		self::assertSame( $before, $reads );
		$removed                     = true;
		$event['installed_identity'] = self::NATIVE_PLUGIN;
		$registrar->activity_check_started( $event );
		self::assertSame( array(), $connection->inserted );
	}

	public function test_native_refresh_and_stale_registration_do_not_invent_check_history(): void {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$replacement                                 = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, uuid: '22222222-2222-4222-8222-222222222222' );
		$connection                                  = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar, , $target]                      = $this->native_plugin_registrar( $package, $replacement, $activity );
		$target->refresh();
		$registrar->activity_check_started(
			array(
				'check_id'            => str_repeat( 'a', 32 ),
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
		self::assertSame( array(), $connection->inserted );
	}

	public function test_activity_check_completed_persists_multi_rejections_and_replays_readiness_without_provider_calls(): void {
		[$registrar, , $connection, $package] = $this->recording_world();
		$check_id                             = str_repeat( 'c', 32 );
		$start_event                          = array(
			'check_id'            => $check_id,
			'network_id'          => 1,
			'blog_id'             => 1,
			'target_type'         => 'plugin',
			'installed_identity'  => self::NATIVE_PLUGIN,
			'provider_code'       => 'github',
			'repository_identity' => '123456789',
			'channel'             => 'stable',
			'binding_hash'        => str_repeat( 'b', 64 ),
		);
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $check_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => 'newer',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '2.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => null,
			),
			false,
			array(
				'header_update_uri_mismatch',
				'header_version_mismatch',
				'header_requires_php_unmet',
				'header_requires_wp_unmet',
				'header_update_uri_mismatch',
				'unclosed_ignored_code',
				42,
			)
		);

		$expected_reasons = array(
			'package_update_uri_invalid',
			'release_version_mismatch',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
		);

		$last_check = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $last_check );
		self::assertSame( 'rejected', $last_check['status'] );
		self::assertSame( 'candidate_rejected', $last_check['reason'] );
		self::assertSame( $expected_reasons, $last_check['rejections'] ?? null );

		// Fresh package-page readiness projection reads every stored rejection with zero provider calls.
		$status    = new \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus(
			'plugin',
			self::NATIVE_PLUGIN,
			'release_asset',
			1,
			'123456789',
			'manual',
			new \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility(
				\RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility::ELIGIBLE,
				'https://github.com/example/example',
				'example'
			),
			null,
			'example',
			'1.0.0',
			'',
			false,
			'',
			'',
			'',
			'stable'
		);
		$readiness = \RAN\Admin\PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			$last_check,
			DeploymentPolicy::MANUAL
		);
		self::assertFalse( $readiness['is_ready'] );
		self::assertSame( '4 of 8 ready', $readiness['badge_label'] );
		self::assertSame( 'is-pending', $readiness['gates'][4]['state'] );
		self::assertFalse( $readiness['gates'][4]['passed'] );
		self::assertSame( 'is-error', $readiness['gates'][5]['state'] );
		self::assertSame( 'is-error', $readiness['gates'][6]['state'] );
		self::assertSame( 'is-error', $readiness['gates'][7]['state'] );
		self::assertSame( 'The release ZIP requires a different WordPress and PHP version.', $readiness['gates'][7]['message'] );

		// Negative control 1: non-rejected status ignores any passed rejections list.
		$ok_check_id             = str_repeat( 'd', 32 );
		$start_event['check_id'] = $ok_check_id;
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $ok_check_id,
				'status'                    => 'succeeded',
				'reason'                    => 'no_newer_candidate',
				'relationship'              => 'same',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '1.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => null,
			),
			false,
			array( 'header_update_uri_mismatch', 'digest_missing' )
		);
		$ok_last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $ok_last );
		self::assertSame( 'succeeded', $ok_last['status'] );
		self::assertArrayNotHasKey( 'rejections', $ok_last );
		$ok_row = end( $connection->rows );
		self::assertIsArray( $ok_row );
		$ok_facts = json_decode( (string) $ok_row['facts'], true );
		self::assertIsArray( $ok_facts );
		self::assertArrayNotHasKey( 'rejections', $ok_facts );

		// Negative control 2: malformed / unclosed rejections are never stored.
		$bad_check_id            = str_repeat( 'e', 32 );
		$start_event['check_id'] = $bad_check_id;
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $bad_check_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => 'newer',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '2.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => null,
			),
			false,
			array( 'not_a_closed_code', '<script>alert(1)</script>', '' )
		);
		$bad_last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $bad_last );
		self::assertSame( 'rejected', $bad_last['status'] );
		self::assertArrayNotHasKey( 'rejections', $bad_last );

		// Negative control 3: already-mapped Core preflight codes persist and deduplicate cleanly alongside updater codes.
		$mapped_id               = str_repeat( '0', 31 ) . '9';
		$start_event['check_id'] = $mapped_id;
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $mapped_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => null,
				'installed_version'         => null,
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => null,
			),
			false,
			array( 'package_update_uri_invalid', 'header_update_uri_mismatch', 'digest_missing' )
		);
		$mapped_last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $mapped_last );
		self::assertSame( array( 'package_update_uri_invalid', 'digest_missing' ), $mapped_last['rejections'] ?? null );

		// Negative control 4: 1-arg and 2-arg invocations remain green.
		$one_arg_id              = str_repeat( 'f', 32 );
		$start_event['check_id'] = $one_arg_id;
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $one_arg_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => null,
				'installed_version'         => null,
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => null,
			)
		);
		$one_arg_last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $one_arg_last );
		self::assertSame( 'rejected', $one_arg_last['status'] );
		self::assertArrayNotHasKey( 'rejections', $one_arg_last );
		unset( $package );
	}

	/** @return array{0: ManagedReleaseTargetRegistrar, 1: \RAN\Activity\ActivityStore, 2: \RAN\Tests\Activity\InMemoryActivityConnection, 3: Package} */
	private function recording_world(): array {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		$connection                                  = new \RAN\Tests\Activity\InMemoryActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar]                                 = $this->native_plugin_registrar( $package, activity: $activity );

		return array( $registrar, $activity, $connection, $package );
	}

	/** Emits the updater's start and completion actions for one check. */
	private function emit_check( ManagedReleaseTargetRegistrar $registrar, string $status, string $reason, bool $rate_limited = false ): void {
		static $sequence = 0;
		$check_id        = str_pad( dechex( ++$sequence ), 32, '0', STR_PAD_LEFT );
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
				'relationship'              => null,
				'installed_version'         => null,
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => null,
			),
			$rate_limited
		);
	}

	/** @return list<string> status:reason of every stored row, oldest first. */
	private function recorded( \RAN\Tests\Activity\InMemoryActivityConnection $connection ): array {
		return array_map( static fn ( array $row ): string => $row['status'] . ':' . $row['reason'], $connection->rows );
	}

	private function latest_check_row( \RAN\Activity\ActivityStore $activity, Package $package ): string {
		$context = ( new \RAN\Admin\RepositoryBranchCheckEvidenceStore() )->activity_context( 'plugin', $package, 'release.check' );
		self::assertNotNull( $context['adoption_token'] );
		$latest = $activity->summary( 'plugin', $context['subject_identity'], $context['adoption_token'], $context['context'], 'release.check' )['latest'];

		return null === $latest ? 'none' : $latest['status'] . ':' . $latest['reason'];
	}

	/**
	 * Prepares this separate process for WordPress's update calls: global doubles of wp_update_plugins(),
	 * wp_update_themes() and set_site_transient(), and a listener recording each announcement's reason, the
	 * rows stored and the saves made by then. Checks run through check().
	 *
	 * @return \ArrayObject<int, array{string, int, list<string>}>
	 */
	private function update_call_world( bool $throwing = true ): \ArrayObject {
		require_once __DIR__ . '/UpdateCallWordPressFunctions.php';
		[$registrar, , $connection] = $this->recording_world();
		/** @var \ArrayObject<int, array{string, int, list<string>}> $heard */
		$heard = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard, $connection, $throwing ): void {
			$heard->append( array( $record['reason'], count( $connection->rows ), $GLOBALS['ran_booster_saves'] ?? array() ) );
			if ( $throwing ) {
				throw new \RuntimeException( 'listener ' . count( $heard ) );
			}
		};
		$GLOBALS['ran_booster_check'] = fn ( string $reason ) => $this->emit_check( $registrar, 'release_list_failed' === $reason ? 'failed' : 'succeeded', $reason );
		return $heard;
	}

	/**
	 * One package's check, as the update call's hostname filter runs it.
	 *
	 * @return \Closure(): null
	 */
	private static function check( string $reason ): \Closure {
		return static function () use ( $reason ): null {
			$GLOBALS['ran_booster_check']( $reason );
			return null;
		};
	}

	/** Starts WordPress's update call for the transient, which takes the next queued package list. */
	private static function update( string $transient ): \Closure {
		return static fn () => 'update_plugins' === $transient ? wp_update_plugins() : wp_update_themes();
	}

	/** Runs an update call whose first announcement's listener throws, as WordPress lets it propagate. */
	private static function first_listener_throws( \Closure $run ): void {
		try {
			$run();
			self::fail( 'The listener exception must propagate.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'listener 1', $exception->getMessage() );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function update_calls(): iterable {
		yield 'plugins' => array( 'update_plugins' );
		yield 'themes' => array( 'update_themes' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_word_press_update_call_announces_its_checks_only_once_its_own_save_is_written( string $transient ): void {
		$heard                               = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls'] = array( array( self::check( 'no_newer_candidate' ), self::check( 'release_list_failed' ), self::check( 'update_available' ) ) );
		self::first_listener_throws( self::update( $transient ) );

		// The first listener ran once every package was checked and the call's own second save was written.
		self::assertSame( array( array( 'no_newer_candidate', 3, array( "{$transient}=preliminary", "{$transient}=checked" ) ) ), $heard->getArrayCopy() );
		// The rest stay queued until Booster next announces.
		try {
			\RAN\Activity\ActivityStore::announce_after( static fn (): null => null );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'listener 2', $exception->getMessage() );
		}
		self::assertSame( array( 'no_newer_candidate', 'release_list_failed' ), array_column( $heard->getArrayCopy(), 0 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_changed_final_save_announces_even_when_the_preliminary_save_was_unchanged( string $transient ): void {
		$heard = $this->update_call_world( false );
		// WordPress skips the preliminary write when last_checked already holds the current second.
		$GLOBALS['ran_booster_transients'][ $transient ] = 'preliminary';
		$GLOBALS['ran_booster_update_calls']             = array( array( self::check( 'no_newer_candidate' ), self::check( 'update_available' ) ) );
		self::update( $transient )();

		// Both checks were announced before the call returned.
		self::assertSame( array( "{$transient}=preliminary unchanged", "{$transient}=checked" ), $GLOBALS['ran_booster_saves'] );
		self::assertSame( array( 'no_newer_candidate', 'update_available' ), array_column( $heard->getArrayCopy(), 0 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_an_update_call_started_from_another_transient_save_announces_before_it_returns( string $transient ): void {
		$heard = $this->update_call_world( false );
		$GLOBALS['ran_booster_transients'][ $transient ] = 'preliminary';
		$GLOBALS['ran_booster_update_calls']             = array( array( self::check( 'no_newer_candidate' ), self::check( 'update_available' ) ) );
		/** @var \ArrayObject<int, array{string, int, list<string>}> $returned */
		$returned = new \ArrayObject();
		// A pre-save callback for an unrelated transient starts WordPress's update call.
		$GLOBALS['ran_booster_pre_set_filters'] = array(
			static function ( string $saving ) use ( $transient, $heard, $returned ): void {
				if ( 'unrelated' === $saving ) {
					self::update( $transient )();
					$returned->exchangeArray( $heard->getArrayCopy() );
				}
			},
		);
		set_site_transient( 'unrelated', 'value' );

		// Both checks were announced after the call's changed final save and before wp_update_*() returned.
		$saves = array( "{$transient}=preliminary unchanged", "{$transient}=checked" );
		self::assertSame(
			array(
				array( 'no_newer_candidate', 2, $saves ),
				array( 'update_available', 2, $saves ),
			),
			$returned->getArrayCopy()
		);
		self::assertSame( array_merge( $saves, array( 'unrelated=value' ) ), $GLOBALS['ran_booster_saves'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_an_outcome_stored_in_the_final_pre_save_filter_announces_after_that_save( string $transient ): void {
		$heard                                  = $this->update_call_world( false );
		$GLOBALS['ran_booster_update_calls']    = array( array() );
		$GLOBALS['ran_booster_pre_set_filters'] = array(
			static function ( string $saving, mixed $value ) use ( $transient ): void {
				if ( $transient === $saving && 'checked' === $value ) {
					$GLOBALS['ran_booster_check']( 'update_available' );
				}
			},
		);
		self::update( $transient )();

		$saves = array( "{$transient}=preliminary", "{$transient}=checked" );
		self::assertSame( array( array( 'update_available', 1, $saves ) ), $heard->getArrayCopy() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_second_update_call_announces_an_outcome_held_from_an_earlier_unchanged_final_pre_save_filter( string $transient ): void {
		$heard                                        = $this->update_call_world( false );
		$GLOBALS['ran_booster_checked'][ $transient ] = 'preliminary';
		$GLOBALS['ran_booster_update_calls']          = array( array(), array( self::check( 'update_available' ) ) );
		$pre_save_calls                               = 0;
		$GLOBALS['ran_booster_pre_set_filters']       = array(
			static function ( string $saving ) use ( $transient, &$pre_save_calls ): void {
				if ( $transient === $saving && 2 === ++$pre_save_calls ) {
					$GLOBALS['ran_booster_check']( 'no_newer_candidate' );
				}
			},
		);
		// Check 1 holds an outcome from its final pre-save filter and skips the unchanged write.
		self::update( $transient )();
		self::assertSame( array(), $heard->getArrayCopy() );

		// Check 2 writes changed data; its preliminary save does not release early, and its final save announces both.
		unset( $GLOBALS['ran_booster_checked'][ $transient ], $GLOBALS['ran_booster_transients'][ $transient ] );
		self::update( $transient )();

		$saves = array( "{$transient}=preliminary", "{$transient}=preliminary unchanged", "{$transient}=preliminary", "{$transient}=checked" );
		self::assertSame(
			array(
				array( 'no_newer_candidate', 2, $saves ),
				array( 'update_available', 2, $saves ),
			),
			$heard->getArrayCopy()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_generic_post_save_action_outcome_announces_before_the_update_call_returns( string $transient ): void {
		$heard                                   = $this->update_call_world( false );
		$GLOBALS['ran_booster_update_calls']     = array( array( self::check( 'no_newer_candidate' ) ) );
		$GLOBALS['ran_booster_post_set_actions'] = array(
			static function ( string $saved, mixed $value ) use ( $transient ): void {
				if ( $transient === $saved && 'checked' === $value ) {
					$GLOBALS['ran_booster_check']( 'update_available' );
				}
			},
		);
		self::update( $transient )();

		$saves = array( "{$transient}=preliminary", "{$transient}=checked" );
		self::assertSame(
			array(
				array( 'no_newer_candidate', 1, $saves ),
				array( 'update_available', 2, $saves ),
			),
			$heard->getArrayCopy()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_same_type_update_started_from_the_generic_post_save_action_announces_before_returning( string $transient ): void {
		$heard                               = $this->update_call_world( false );
		$GLOBALS['ran_booster_update_calls'] = array(
			array( self::check( 'no_newer_candidate' ) ),
			array( self::check( 'update_available' ) ),
		);
		/** @var \ArrayObject<int, array{string, int, list<string>}> $after_nested */
		$after_nested = new \ArrayObject();
		/** @var \ArrayObject<int, array{string, int, list<string>}> $after_post_save */
		$after_post_save                         = new \ArrayObject();
		$started                                 = false;
		$GLOBALS['ran_booster_post_set_actions'] = array(
			static function ( string $saved, mixed $value ) use ( $transient, $heard, $after_nested, $after_post_save, &$started ): void {
				if ( $transient === $saved && 'checked' === $value && ! $started ) {
					$started = true;
					// Reset the transient so the nested call's preliminary and final saves both write.
					unset( $GLOBALS['ran_booster_transients'][ $transient ] );
					self::update( $transient )();
					$after_nested->exchangeArray( $heard->getArrayCopy() );
					// An outcome stored after the nested call returns also announces before the outer call returns.
					$GLOBALS['ran_booster_check']( 'no_candidates' );
					$after_post_save->exchangeArray( $heard->getArrayCopy() );
				}
			},
		);
		self::update( $transient )();

		$outer_saves  = array( "{$transient}=preliminary", "{$transient}=checked" );
		$nested_saves = array_merge( $outer_saves, $outer_saves );
		self::assertSame(
			array(
				array( 'no_newer_candidate', 1, $outer_saves ),
				array( 'update_available', 2, $nested_saves ),
			),
			$after_nested->getArrayCopy()
		);
		self::assertSame(
			array(
				array( 'no_newer_candidate', 1, $outer_saves ),
				array( 'update_available', 2, $nested_saves ),
				array( 'no_candidates', 3, $nested_saves ),
			),
			$after_post_save->getArrayCopy()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_an_unchanged_update_save_announces_at_the_next_announcement_or_the_request_end( string $transient ): void {
		$heard                                        = $this->update_call_world( false );
		$GLOBALS['ran_booster_checked'][ $transient ] = 'preliminary';
		$GLOBALS['ran_booster_update_calls']          = array( array( self::check( 'no_newer_candidate' ), self::check( 'update_available' ) ) );
		self::update( $transient )();

		// WordPress decided after every filter that the value needs no write, and fired nothing.
		self::assertSame( array( "{$transient}=preliminary", "{$transient}=preliminary unchanged" ), $GLOBALS['ran_booster_saves'] );
		self::assertSame( array(), $heard->getArrayCopy() );
		// Booster's last shutdown callback delivers them, as the next Booster announcement would.
		\RAN\Activity\ActivityStore::announce_at_shutdown();
		self::assertSame( array( 'no_newer_candidate', 'update_available' ), array_column( $heard->getArrayCopy(), 0 ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function nested_update_calls(): iterable {
		yield 'a theme check started inside the plugin check' => array( 'update_plugins', 'update_themes' );
		yield 'a plugin check started inside the theme check' => array( 'update_themes', 'update_plugins' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'nested_update_calls' )]
	public function test_saves_inside_an_update_call_never_announce_it_before_its_own_save( string $outer, string $inner ): void {
		$heard                               = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls'] = array(
			array(
				self::check( 'no_newer_candidate' ),
				// A package's filter starts the other call, then the same call again.
				self::update( $inner ),
				self::update( $outer ),
				// Another hook saves the outer transient.
				static fn () => set_site_transient( $outer, 'other' ),
				self::check( 'no_candidates' ),
			),
			array( self::check( 'release_list_failed' ) ),
			array( self::check( 'update_available' ) ),
		);
		self::first_listener_throws( self::update( $outer ) );

		// Only the outer call's own last save announced, after every package was checked.
		self::assertSame( array( array( 'no_newer_candidate', 4, $GLOBALS['ran_booster_saves'] ) ), $heard->getArrayCopy() );
		self::assertSame( "{$outer}=checked", end( $GLOBALS['ran_booster_saves'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_write_nested_in_the_final_pre_save_filter_never_announces_the_call( string $transient ): void {
		$heard                                  = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls']    = array( array( self::check( 'no_newer_candidate' ), self::check( 'release_list_failed' ), self::check( 'update_available' ) ) );
		$GLOBALS['ran_booster_pre_set_filters'] = array(
			static function ( string $saving, mixed $value ): void {
				if ( 'checked' === $value && ! isset( $GLOBALS['ran_booster_nested'] ) ) {
					$GLOBALS['ran_booster_nested'] = true;
					set_site_transient( $saving, 'nested' );
				}
			},
		);
		self::first_listener_throws( self::update( $transient ) );

		self::assertSame( array( array( 'no_newer_candidate', 3, array( "{$transient}=preliminary", "{$transient}=nested", "{$transient}=checked" ) ) ), $heard->getArrayCopy() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_call_started_from_the_preliminary_save_never_lets_that_save_announce( string $transient ): void {
		$heard                                  = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls']    = array(
			array( self::check( 'no_newer_candidate' ), self::check( 'release_list_failed' ), self::check( 'update_available' ) ),
			array( self::check( 'no_candidates' ), self::check( 'no_candidates' ), self::check( 'no_candidates' ) ),
		);
		$GLOBALS['ran_booster_pre_set_filters'] = array(
			static function ( string $saving, mixed $value ): void {
				if ( 'preliminary' === $value && ! isset( $GLOBALS['ran_booster_started'] ) ) {
					$GLOBALS['ran_booster_started'] = true;
					self::update( $saving )();
				}
			},
		);
		self::first_listener_throws( self::update( $transient ) );

		// The inner call's checks are held through the outer preliminary save; all six run before any announcement.
		self::assertSame( array( array( 'no_candidates', 6, $GLOBALS['ran_booster_saves'] ) ), $heard->getArrayCopy() );
		self::assertSame( "{$transient}=checked", end( $GLOBALS['ran_booster_saves'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_a_call_started_from_the_initial_read_never_lets_the_preliminary_save_announce( string $transient ): void {
		$heard                               = $this->update_call_world();
		$GLOBALS['ran_booster_update_calls'] = array(
			array( self::check( 'no_newer_candidate' ), self::check( 'release_list_failed' ), self::check( 'update_available' ) ),
			array( self::check( 'no_candidates' ), self::check( 'no_candidates' ), self::check( 'no_candidates' ) ),
		);
		// A site_transient_{$transient} filter on the call's first read starts the same check again.
		$GLOBALS['ran_booster_read_filters'] = array(
			static function ( string $reading ): void {
				if ( ! isset( $GLOBALS['ran_booster_started'] ) ) {
					$GLOBALS['ran_booster_started'] = true;
					self::update( $reading )();
				}
			},
		);
		self::first_listener_throws( self::update( $transient ) );

		// The outer preliminary save released nothing; every inner and outer package ran before the outer final save.
		self::assertSame( array( array( 'no_candidates', 6, $GLOBALS['ran_booster_saves'] ) ), $heard->getArrayCopy() );
		self::assertSame( array( "{$transient}=preliminary", "{$transient}=checked", "{$transient}=preliminary", "{$transient}=checked" ), $GLOBALS['ran_booster_saves'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'update_calls' )]
	public function test_booster_work_between_packages_or_before_a_save_never_announces_the_call_early( string $transient ): void {
		$heard                                  = $this->update_call_world( false );
		$GLOBALS['ran_booster_update_calls']    = array(
			array(
				self::check( 'no_newer_candidate' ),
				// Booster work in another filter between packages, such as clean_url, storing an outcome of its own.
				static fn () => \RAN\Activity\ActivityStore::announce_after( self::check( 'release_list_failed' ) ),
				static fn () => \RAN\Activity\ActivityStore::announce_after( static fn (): null => null ),
				self::check( 'update_available' ),
			),
		);
		$GLOBALS['ran_booster_pre_set_filters'] = array( static fn () => \RAN\Activity\ActivityStore::announce_after( static fn (): null => null ) );
		self::update( $transient )();

		// Every listener ran after all three checks and the call's own second save.
		$saves = array( "{$transient}=preliminary", "{$transient}=checked" );
		self::assertSame( array( array( 'no_newer_candidate', 3, $saves ), array( 'release_list_failed', 3, $saves ), array( 'update_available', 3, $saves ) ), $heard->getArrayCopy() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_update_call_an_exception_unwound_releases_its_outcomes_at_the_next_announcement(): void {
		$heard                               = $this->update_call_world( false );
		$failure                             = new \LogicException( 'Package filter failed.' );
		$GLOBALS['ran_booster_update_calls'] = array(
			array(
				self::check( 'no_newer_candidate' ),
				static function () use ( $failure ): never {
					throw $failure;
				},
			),
		);
		// WordPress pops no hook an exception unwinds, so its hostname filter stays on the current-filter list.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This separate process models the hook WordPress leaves behind.
		$GLOBALS['wp_current_filter'][] = 'update_plugins_github.com';
		try {
			wp_update_plugins();
		} catch ( \LogicException $caught ) {
			self::assertSame( $failure, $caught );
		}
		self::assertSame( array(), $heard->getArrayCopy() );

		// The next Booster operation delivers the stranded outcome and its own, each once.
		\RAN\Activity\ActivityStore::announce_after( self::check( 'update_available' ) );
		self::assertSame( array( 'no_newer_candidate', 'update_available' ), array_column( $heard->getArrayCopy(), 0 ) );
		\RAN\Activity\ActivityStore::announce_held();
		self::assertCount( 2, $heard );
	}

	public function test_a_method_named_like_an_update_call_holds_nothing(): void {
		[$registrar] = $this->recording_world();
		$fired       = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $fired ): void {
			$fired->append( $record['reason'] );
		};
		$wrapper = new class() {
			public function wp_update_plugins( \Closure $check ): void {
				$check();
			}

			public function wp_update_themes( \Closure $check ): void {
				$check();
			}
		};
		try {
			// Only WordPress's global functions hold: a check inside a method of the same name announces at once.
			$wrapper->wp_update_plugins( fn () => $this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' ) );
			self::assertSame( array( 'no_newer_candidate' ), $fired->getArrayCopy() );
			$wrapper->wp_update_themes( fn () => $this->emit_check( $registrar, 'succeeded', 'update_available' ) );
			self::assertCount( 2, $fired );
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'] );
			\RAN\Activity\ActivityStore::announce_held();
		}
	}

	public function test_last_check_reads_the_stored_row_the_notice_and_the_status_row_share(): void {
		[$registrar, , $connection] = $this->recording_world();
		self::assertNull( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) );

		$this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' );
		$check = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $check );
		self::assertSame( array( 1, 'succeeded', 'no_newer_candidate' ), array( $check['id'], $check['status'], $check['reason'] ) );
		self::assertSame( strtotime( $connection->rows[0]['started_at'] . ' UTC' ), $check['checked_at'] );

		// A rate-limited check stores the same qualified reason the request observed.
		$this->emit_check( $registrar, 'failed', 'release_list_failed', true );
		self::assertSame( 'failed:rate_limited', $this->recorded( $connection )[1] );
		self::assertSame(
			array(
				'status' => 'failed',
				'reason' => 'rate_limited',
			),
			$registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN )
		);
		self::assertSame( array( 2, 'failed', 'rate_limited' ), array_slice( array_values( (array) $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) ), 0, 3 ) );
		// Without the rate limit, the listing failure keeps its own reason.
		$this->emit_check( $registrar, 'failed', 'release_list_failed' );
		self::assertSame( 'failed:release_list_failed', $this->recorded( $connection )[2] );

		// A later skip leaves the earlier dated result readable.
		$this->emit_check( $registrar, 'skipped', 'discovery_not_admitted' );
		$latest = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $latest );
		self::assertSame( 3, $latest['id'] );

		// An unreadable store is never read as an empty history.
		$connection->fail_reads = true;
		self::assertFalse( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) );
	}

	public function test_last_check_never_reads_a_missing_or_malformed_time_as_now(): void {
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' );
		$connection->rows[0]['started_at']   = '';
		$connection->rows[0]['completed_at'] = '2026-11-18 11:06:40';
		$dated                               = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $dated );
		self::assertSame( 1795000000, $dated['checked_at'] );
		self::assertFalse( $registrar->last_check( 'widget', self::NATIVE_PLUGIN ) );
		foreach ( array( '', '2026-11-18', 'not a time', '2026-11-18 11:06:40 UTC' ) as $time ) {
			$connection->rows[0]['completed_at'] = null;
			$connection->rows[0]['started_at']   = $time;
			self::assertFalse( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ), $time );
		}
	}

	public function test_last_check_never_returns_a_check_for_an_earlier_track_or_settings_revision(): void {
		[$registrar, $activity] = $this->recording_world();
		$this->emit_check( $registrar, 'succeeded', 'update_available' );
		self::assertIsArray( $registrar->last_check( 'plugin', self::NATIVE_PLUGIN ) );

		// A track change commits a new source revision, which starts a new check context.
		$changed     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source_revision: 2 );
		[$after]     = $this->native_plugin_registrar( $changed, activity: $activity );
		[$no_record] = $this->native_plugin_registrar( $changed );
		self::assertNull( $after->last_check( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $no_record->last_check( 'plugin', self::NATIVE_PLUGIN ) );
		$branch      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source: PackageSource::BRANCH );
		[$on_branch] = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED ), $branch, $activity );
		self::assertNull( $on_branch->last_check( 'plugin', self::NATIVE_PLUGIN ) );
	}

	public function test_background_skipped_checks_record_once_per_kind_inside_the_heartbeat(): void {
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'succeeded', 'no_newer_candidate' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array( 'succeeded:no_newer_candidate', 'skipped:policy_disabled' ), $this->recorded( $connection ) );
		// A different skip reason is a different fact; the repeat of it is dropped in turn.
		$this->emit_check( $registrar, 'skipped', 'policy_forced_off' );
		$this->emit_check( $registrar, 'skipped', 'policy_forced_off' );
		self::assertSame( array( 'succeeded:no_newer_candidate', 'skipped:policy_disabled', 'skipped:policy_forced_off' ), $this->recorded( $connection ) );
		// Nothing is left unfinished by a dropped repeat.
		self::assertNotContains( 'incomplete', array_column( $connection->rows, 'status' ) );
	}

	public function test_a_repeated_skip_older_than_the_heartbeat_records_one_more_row(): void {
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$connection->rows[0]['started_at'] = gmdate( 'Y-m-d H:i:s', time() - \RAN\Activity\ActivityStore::SKIPPED_HEARTBEAT - 60 );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array( 'skipped:policy_disabled', 'skipped:policy_disabled' ), $this->recorded( $connection ) );
		$connection->rows[1]['started_at'] = gmdate( 'Y-m-d H:i:s', time() - \RAN\Activity\ActivityStore::SKIPPED_HEARTBEAT + 120 );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertCount( 2, $connection->rows, 'Just inside the interval is still a repeat.' );
	}

	public function test_a_manual_check_records_every_row_and_never_reads_history_first(): void {
		[$registrar, , $connection] = $this->recording_world();
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$registrar->mark_manual_check( 'plugin', self::NATIVE_PLUGIN );
		$connection->fail_reads = true;
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array( 'skipped:policy_disabled', 'skipped:policy_disabled', 'skipped:policy_disabled' ), $this->recorded( $connection ) );
	}

	public function test_an_unreadable_history_drops_a_background_skip_instead_of_recording_blind(): void {
		[$registrar, , $connection] = $this->recording_world();
		$connection->fail_reads     = true;
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( array(), $this->recorded( $connection ) );
		// Only the policy skips are thinned: a real check result is never dropped by this rule.
		$this->emit_check( $registrar, 'failed', 'release_list_failed' );
		self::assertSame( array( 'failed:release_list_failed' ), $this->recorded( $connection ) );
	}

	public function test_last_recorded_check_leads_with_the_latest_established_result(): void {
		[$registrar, $activity, $connection, $package] = $this->recording_world();
		self::assertSame( 'none', $this->latest_check_row( $activity, $package ) );
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertSame( 'skipped:policy_disabled', $this->latest_check_row( $activity, $package ), 'With nothing established the skip is shown.' );
		$registrar->mark_manual_check( 'plugin', self::NATIVE_PLUGIN );
		$this->emit_check( $registrar, 'succeeded', 'newer_release_observed' );
		// A later background skip of another kind is recorded, yet the manual result still leads.
		$this->emit_check( $registrar, 'skipped', 'policy_forced_off' );
		self::assertSame( array( 'skipped:policy_disabled', 'succeeded:newer_release_observed', 'skipped:policy_forced_off' ), $this->recorded( $connection ) );
		self::assertSame( 'succeeded:newer_release_observed', $this->latest_check_row( $activity, $package ) );
		$this->emit_check( $registrar, 'rejected', 'candidate_rejected' );
		self::assertSame( 'rejected:candidate_rejected', $this->latest_check_row( $activity, $package ), 'A newer rejected or failed result leads over the older one and over skips.' );
	}

	public function test_each_package_context_thins_its_skips_independently(): void {
		$connection                              = new \RAN\Tests\Activity\InMemoryActivityConnection();
		$store                                   = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$kept                                    = array();
		$tokens                                  = array(
			'one/one.php' => \RAN\AdoptionIdentity::create( 'gh', '123' ),
			'two/two.php' => \RAN\AdoptionIdentity::create( 'gh', '123' ),
		);
		foreach ( array( 'one/one.php', 'two/two.php', 'one/one.php', 'two/two.php' ) as $identity ) {
			$capture = array(
				'subject_type'     => 'plugin',
				'subject_identity' => $identity,
				'adoption_token'   => $tokens[ $identity ],
				'context'          => 'source/access',
				'purpose'          => 'release.check',
				'provenance'       => 'core',
			);
			$id      = $store->begin( 'gh', new \RAN\Activity\ActivityRequest( 'release.check', new RepositoryReference( 'owner/repository', '123', false, null ), 'plugin', $identity ), $capture );
			self::assertNotNull( $id );
			if ( ! $store->discard_repeated_skip( $id, 'policy_disabled' ) ) {
				$store->complete( $id, 'skipped', 'policy_disabled' );
				$kept[] = $identity;
			}
		}
		self::assertSame( array( 'one/one.php', 'two/two.php' ), $kept );
	}

	public function test_manual_check_releases_records_after_background_skips_and_repeats_inside_the_cooldown(): void {
		[$registrar, $activity, $connection, $package] = $this->recording_world();
		$plugins                                       = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store  = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$facade = $this->facade(
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			static function (): void {},
			null,
			static fn (): bool => true,
			check_without_offer: function () use ( $registrar ): array {
				$this->emit_check( $registrar, 'skipped', 'policy_disabled' );

				return array(
					'status'  => 'skipped',
					'reason'  => 'policy_disabled',
					'offered' => false,
				);
			}
		);
		$this->emit_check( $registrar, 'skipped', 'policy_disabled' );
		self::assertCount( 1, $connection->rows );
		$codes = array(
			$facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code(),
			$facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code(),
		);
		self::assertSame( array( 'refresh_skipped_disabled', 'refresh_skipped_disabled' ), $codes );
		self::assertCount( 3, $connection->rows, 'Both manual checks that ran are recorded next to the earlier background skip.' );
		self::assertSame( 'skipped:policy_disabled', $this->latest_check_row( $activity, $package ) );
	}

	/**
	 * @param Package|callable(): Package|null $live
	 * @param \ArrayObject<string, string>|null $installed The installed version header, read when Booster reads the plugin.
	 * @return array{ManagedReleaseTargetRegistrar, RuntimeUpdaterLock, RuntimeUpdaterFacade, RuntimeReleaseStore}
	 */
	private function native_plugin_registrar(
		Package $registered,
		Package|callable|null $live = null,
		?\RAN\Activity\ActivityStore $activity = null,
		?DeploymentAttemptRepository $attempts = null,
		?\ArrayObject $installed = null,
		string $provider = 'gh'
	): array {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $registered ) );
		if ( null !== $installed ) {
			// The header version on disk, which the test changes when the install writes the new release.
			$plugins->method( 'installed_plugin_from_file' )->willReturnCallback(
				static fn ( string $file ): \RAN\Plugin => \RAN\Plugin::from_wp_array(
					$file,
					array(
						'Name'        => 'Example',
						'PluginURI'   => '',
						'Version'     => $installed['version'] ?? '',
						'Description' => '',
						'Author'      => '',
						'AuthorURI'   => '',
						'TextDomain'  => '',
						'DomainPath'  => '',
						'Network'     => false,
						'Title'       => 'Example',
						'AuthorName'  => '',
					)
				)
			);
		}
		$live = $live ?? $registered;
		if ( is_callable( $live ) ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( $live );
		} else {
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $live );
		}
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$lock      = new RuntimeUpdaterLock();
		$facade    = new RuntimeUpdaterFacade();
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			$lock,
			$this->release_metadata_registry(
				$provider,
				target_factory: static function ( mixed ...$options ) use ( $facade ): object {
					unset( $options );

					return $facade;
				}
			),
			activity: $activity,
			attempts: $attempts
		);
		$registrar->register();

		return array( $registrar, $lock, $facade, $store );
	}

	private function assert_native_authority_error( mixed $result ): void {
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'ran_booster_native_update_authority_changed', $result->get_error_code() );
	}

	private function registrar( mixed ...$arguments ): ManagedReleaseTargetRegistrar {
		return new ManagedReleaseTargetRegistrar(
			...array_merge(
				$arguments,
				array( 'source_guard' => $this->repository_guard() )
			)
		);
	}

	private function facade( mixed ...$arguments ): NativeReleaseTrackingFacade {
		return new NativeReleaseTrackingFacade( ...array_merge( $arguments, array( 'source_guard' => $this->repository_guard() ) ) );
	}

	private function repository_guard(): RepositorySourceGuard {
		$database = new class( fn (): array => $this->repository_rows ) {
			public string $last_error = '';
			/** @param \Closure(): array<string, \stdClass> $rows */
			public function __construct( private \Closure $rows ) {}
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
				return array_values( array_filter( ( $this->rows )(), static fn ( \stdClass $row ): bool => $row->provider === $arguments[1] && $row->provider_repository_id === $arguments[2] ) );
			}
		};

		return new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
	}

	private function package(
		string $type,
		string $identifier,
		string $slug,
		DeploymentPolicy $policy,
		bool $is_private = false,
		string $credential_id = '',
		string $provider = 'gh',
		PackageSource $source = PackageSource::RELEASE_ASSET,
		int $source_revision = 1,
		?string $subdirectory = null,
		string $repository_id = '123456789',
		?string $provider_repository_id = null,
		string $uuid = '11111111-1111-4111-8111-111111111111'
	): Package {
		$package = $this->createStub( \RAN\AbstractPackage::class );
		$package->method( 'get_adoption_token' )->willReturn( $provider . ':' . rawurlencode( $provider_repository_id ?? $repository_id ) . ':' . $uuid );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_slug' )->willReturn( $slug );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_source_revision' )->willReturn( $source_revision );
		$package->method( 'get_provider_code' )->willReturn( $provider );
		$package->method( 'get_repository' )->willReturn(
			new ManagedRepository( $provider, 'owner/example', $repository_id, 'main', $is_private, $credential_id )
		);
		$package->method( 'get_provider_repository_id' )->willReturn( $provider_repository_id ?? $repository_id );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );
		$package->method( 'get_private' )->willReturn( $is_private );
		$package->method( 'get_version' )->willReturn( '1.0.0' );
		$package->method( 'get_subdirectory' )->willReturn( $subdirectory );
		$this->repository_rows[ $type . "\0" . $identifier ] = (object) array(
			'type'                   => 'plugin' === $type ? '1' : '2',
			'package'                => $identifier,
			'source'                 => $source->value,
			'provider'               => $provider,
			'provider_repository_id' => $repository_id,
		);

		return $package;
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

		$refused = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $refused->successful() );
		self::assertSame( 'release_older', $refused->code() );
		self::assertSame( array(), $this->shutdown_rechecks() );
		$GLOBALS['ran_booster_runtime_actions'] = array();

		// Mismatched older identity or tag fails closed before admission or updater offer.
		[ $mismatched_facade ] = $this->switch_facade( null );
		$mismatched            = $mismatched_facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid', 'wrong-id', 'v2.0.0' );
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
		$allowed              = $confirmed_facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid', '101', 'v2.0.0' );
		self::assertFalse( $allowed->successful() );

		self::assertSame(
			array(
				array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', 'example/example.php', '101', 'v2.0.0', '2.0.0', false ),
				array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', 'example/example.php', '101', 'v2.0.0', '2.0.0', true ),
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
			static fn ( string $nonce ): bool => 'valid' === $nonce,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type ) use ( &$invalidated ): void {
				$invalidated[] = $type;
			},
			switch_install: static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			}
		);
		$disabled_result = $disabled_facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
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
		$result      = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $result->successful() );
		self::assertSame( 'policy_forced_off', $result->code() );
		self::assertSame( 0, $installs );
		self::assertSame( array(), $this->shutdown_rechecks() );
		self::assertSame( array(), $invalidated );
	}

	public function test_registrar_skips_target_registration_on_return_to_branch_post_requests(): void {
		$original_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$original_script = $_SERVER['SCRIPT_NAME'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_request = $_REQUEST;

		try {
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$store = new RuntimeReleaseStore(
				array( 'plugin' . "\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			);

			// POST admin-post.php?action=ran_booster_release_return_to_branch skips native target registration.
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_SERVER['SCRIPT_NAME']    = '/wp-admin/admin-post.php';
			$_POST                     = array( 'action' => 'ran_booster_release_return_to_branch' );
			$_REQUEST                  = array();

			$post_registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
			$post_registrar->register();
			self::assertNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

			// GET requests and other admin-post actions still register targets normally.
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$get_registrar             = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
			$get_registrar->register();
			self::assertNotNull( $get_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array( 'action' => 'ran_booster_release_enable' );
			$other_registrar           = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
			$other_registrar->register();
			self::assertNotNull( $other_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		} finally {
			if ( null === $original_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $original_method;
			}
			if ( null === $original_script ) {
				unset( $_SERVER['SCRIPT_NAME'] );
			} else {
				$_SERVER['SCRIPT_NAME'] = $original_script;
			}
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}
	}

	public function test_registrar_return_admission_passes_native_hooks_only_with_matching_lock_token_and_no_registered_target(): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store = new RuntimeReleaseStore(
			array( 'plugin' . "\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock  = new RuntimeUpdaterLock();

		// Registered native target cannot be admitted for return-to-branch (PU-007).
		$registered = $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() );
		$registered->register();
		self::assertNotNull( $registered->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $registered->admit_return_to_branch( 'plugin', self::NATIVE_PLUGIN, (string) $lock->token ) );

		// Unregistered target admits ONLY for the exact live lock token.
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() );
		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $registrar->admit_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 'wrong-token' ) );
		self::assertTrue( $registrar->admit_return_to_branch( 'plugin', self::NATIVE_PLUGIN, (string) $lock->token ) );

		// While admitted with matching lock token, both native download & mutation hooks pass $reply through.
		$staged = '/tmp/ran-branch-return.zip';
		self::assertSame( $staged, $registrar->authorize_native_download( $staged, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertSame( false, $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );

		// Bulk actions are never passed through via return admission.
		$bulk_upgrader       = new \stdClass();
		$bulk_upgrader->bulk = true;
		$this->assert_native_authority_error( $registrar->authorize_native_download( $staged, 'package.zip', $bulk_upgrader, self::NATIVE_EXTRA ) );

		// Token change or withdrawal immediately restores strict fencing.
		$lock->token = 'different-token';
		$this->assert_native_authority_error( $registrar->authorize_native_download( $staged, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );

		$lock->token = '1700000001';
		$registrar->withdraw_return_to_branch( 'plugin', self::NATIVE_PLUGIN );
		$this->assert_native_authority_error( $registrar->authorize_native_download( $staged, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	public function test_return_to_branch_and_preview_refuse_disabled_v1_provider_unresolved_attempt_and_busy_lock(): void {
		$disabled = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		$manual   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$store    = new RuntimeReleaseStore(
			array( 'plugin' . "\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);

		$v2_provider = new class() implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}
		};
		$v2_registry = new ProviderRegistry( array( $v2_provider ) );
		$v2_registry->seal();

		// 1. Disabled policy is refused by both preview and return_to_branch (Option A).
		$plugins_disabled = $this->createStub( PluginRepository::class );
		$plugins_disabled->method( 'booster_plugin_from_file' )->willReturn( $disabled );
		$themes        = $this->createStub( ThemeRepository::class );
		$lock_disabled = new RuntimeUpdaterLock();
		$facade_dis    = $this->facade(
			$plugins_disabled,
			$themes,
			$store,
			$this->registrar( $plugins_disabled, $themes, $store, $lock_disabled, $v2_registry ),
			$lock_disabled,
			$v2_registry,
			static fn (): bool => true,
			static fn (): bool => true
		);
		$preview_dis   = $facade_dis->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main', 'nonce' );
		self::assertFalse( $preview_dis['successful'] );
		self::assertSame( 'policy_disabled', $preview_dis['code'] );
		$return_dis = $facade_dis->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );
		self::assertFalse( $return_dis->successful() );
		self::assertSame( 'policy_disabled', $return_dis->code() );
		self::assertSame( 0, $lock_disabled->acquires );

		// 2. Provider with archive_api_version < 2 is refused.
		$plugins_manual = $this->createStub( PluginRepository::class );
		$plugins_manual->method( 'booster_plugin_from_file' )->willReturn( $manual );
		$v1_registry = $this->release_metadata_registry();
		$lock_v1     = new RuntimeUpdaterLock();
		$facade_v1   = $this->facade(
			$plugins_manual,
			$themes,
			$store,
			$this->registrar( $plugins_manual, $themes, $store, $lock_v1, $v1_registry ),
			$lock_v1,
			$v1_registry,
			static fn (): bool => true,
			static fn (): bool => true
		);
		self::assertFalse( $facade_v1->return_provider_available( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertSame( 'provider_unavailable', $facade_v1->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main', 'nonce' )['code'] );
		self::assertSame( 'provider_unavailable', $facade_v1->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code() );

		// 3. Unresolved deployment attempt is refused.
		$request_json   = ( new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::MANUAL,
			1,
			null,
			self::NATIVE_PLUGIN,
			(string) \RAN\AdoptionIdentity::of( $manual )
		) )->to_json();
		$attempt_row    = (object) array(
			'id'                      => '7',
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => '1',
			'provider'                => 'gh',
			'provider_repository_id'  => '123456789',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'queued',
			'mutation_started_at'     => null,
			'outcome_code'            => null,
			'request_json'            => $request_json,
			'created_at'              => '2026-11-29 12:00:00',
			'finished_at'             => null,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
		$attempt_db     = new class( $attempt_row ) implements \RAN\Storage\SqlReadConnection {
			public string $last_error = '';
			public function __construct( private object $row ) {
			}
			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}
			public function get_row( string $query, string $output = 'OBJECT', int $y = 0 ): object {
				unset( $query, $output, $y );
				return $this->row;
			}
			/** @return list<object> */
			public function get_results( string $query, string $output = 'OBJECT' ): array {
				unset( $query, $output );
				return array( $this->row );
			}
			public function get_var( ?string $query = null, int $x = 0, int $y = 0 ): string {
				unset( $query, $x, $y );
				return 'wp_ran_booster_deployment_attempts';
			}
		};
		$attempts       = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			null,
			null,
			$this->createStub( Database::class )
		);
		$registrar_busy = new ManagedReleaseTargetRegistrar(
			$plugins_manual,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$v2_registry,
			attempts: $attempts,
			source_guard: $this->repository_guard()
		);
		self::assertTrue( $registrar_busy->has_unresolved_attempt( 'plugin', self::NATIVE_PLUGIN ) );
		$facade_busy = $this->facade(
			$plugins_manual,
			$themes,
			$store,
			$registrar_busy,
			new RuntimeUpdaterLock(),
			$v2_registry,
			static fn (): bool => true,
			static fn (): bool => true
		);
		self::assertSame( 'operation_in_progress', $facade_busy->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main', 'nonce' )['code'] );
		self::assertSame( 'operation_in_progress', $facade_busy->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' )->code() );

		// 4. Busy updater lock fails closed on both preview and execution without reclaiming (R1).
		$busy_lock                   = new RuntimeUpdaterLock();
		$busy_lock->try_acquire_busy = true;
		$facade_lock                 = $this->facade(
			$plugins_manual,
			$themes,
			$store,
			$this->registrar( $plugins_manual, $themes, $store, $busy_lock, $v2_registry ),
			$busy_lock,
			$v2_registry,
			static fn (): bool => true,
			static fn (): bool => true
		);
		$lock_preview                = $facade_lock->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main', 'nonce' );
		self::assertFalse( $lock_preview['successful'] );
		self::assertSame( 'lock_unavailable', $lock_preview['code'] );
		$lock_res = $facade_lock->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'nonce' );
		self::assertFalse( $lock_res->successful() );
		self::assertSame( 'lock_unavailable', $lock_res->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $busy_lock->acquires );
	}

	public function test_preflight_blocks_zip_inspection_on_unresolved_branch_attempt_and_mutation_boundary_rechecks(): void {
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$branch                                      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins                                     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $branch );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes       = $this->createStub( ThemeRepository::class );
		$store        = new RuntimeReleaseStore();
		$listings     = 0;
		$inspections  = 0;
		$installs     = 0;
		$invalidated  = array();
		$providers    = $this->release_metadata_registry(
			list_releases: static function () use ( &$listings ): RepositoryReleaseCandidateList {
				++$listings;

				return new RepositoryReleaseCandidateList(
					array(
						new RepositoryReleaseCandidate(
							'101',
							'v2.0.0',
							'2.0.0',
							false,
							'2026-08-17T12:00:00Z',
							array( 'example.zip' )
						),
					)
				);
			},
			inspect: static function () use ( &$inspections ): RepositoryReleaseInspection {
				++$inspections;

				return new RepositoryReleaseInspection(
					'101',
					'v2.0.0',
					'2.0.0',
					str_repeat( 'a', 40 ),
					'example',
					'example.php',
					'v1:' . str_repeat( 'b', 64 )
				);
			}
		);
		$request_json = ( new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::MANUAL,
			1,
			null,
			self::NATIVE_PLUGIN,
			(string) \RAN\AdoptionIdentity::of( $branch )
		) )->to_json();
		$attempt_row  = (object) array(
			'id'                      => '9',
			'correlation_id'          => str_repeat( 'b', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => '1',
			'provider'                => 'gh',
			'provider_repository_id'  => '123456789',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'queued',
			'mutation_started_at'     => null,
			'outcome_code'            => null,
			'request_json'            => $request_json,
			'created_at'              => '2026-11-29 12:00:00',
			'finished_at'             => null,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
		$has_attempt  = true;
		$attempt_db   = new class( $attempt_row, $has_attempt ) implements \RAN\Storage\SqlReadConnection {
			public string $last_error = '';
			public function __construct( private object $row, private bool &$active ) {
			}
			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}
			public function get_row( string $query, string $output = 'OBJECT', int $y = 0 ): ?object {
				unset( $query, $output, $y );
				return $this->active ? $this->row : null;
			}
			/** @return list<object> */
			public function get_results( string $query, string $output = 'OBJECT' ): array {
				unset( $query, $output );
				return $this->active ? array( $this->row ) : array();
			}
			public function get_var( ?string $query = null, int $x = 0, int $y = 0 ): string {
				unset( $query, $x, $y );
				return 'wp_ran_booster_deployment_attempts';
			}
		};
		$attempts     = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			null,
			null,
			$this->createStub( Database::class )
		);
		$registrar    = new ManagedReleaseTargetRegistrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$providers,
			attempts: $attempts,
			source_guard: $this->repository_guard()
		);
		$facade       = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$providers,
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type, string $identifier = '' ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			},
			switch_install: static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			}
		);

		// 1. Known unresolved Branch attempt blocks preflight before any release listing or ZIP inspection.
		$blocked = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable', 'nonce' );
		self::assertNotNull( $blocked );
		self::assertFalse( $blocked->ready() );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $blocked->code() );
		self::assertSame( 'operation_in_progress', $blocked->reason_code() );
		self::assertSame( 0, $listings );
		self::assertSame( 0, $inspections );

		// 2. When no attempt exists at preflight, inspection succeeds; an attempt admitted afterwards is still refused at the mutation boundary.
		$has_attempt = false;
		$ready       = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable', 'nonce' );
		self::assertNotNull( $ready );
		self::assertTrue( $ready->ready() );
		self::assertSame( 1, $listings );
		self::assertSame( 1, $inspections );

		$has_attempt = true;
		$enable      = $facade->enable(
			'plugin',
			self::NATIVE_PLUGIN,
			1,
			'stable',
			'nonce',
			confirmed_release: array(
				'identity' => '101',
				'tag'      => 'v2.0.0',
				'version'  => '2.0.0',
			)
		);
		self::assertFalse( $enable->successful() );
		self::assertSame( 'operation_in_progress', $enable->code() );
		self::assertSame( 0, $installs );
		self::assertSame( array(), $invalidated );
		self::assertSame( array(), $this->shutdown_rechecks() );
		self::assertFalse( $registrar->admit_switch( 'plugin', $branch, new ManagedReleaseConfiguration( 'example', 'example.php' ), 1 ) );
	}

	public function test_stale_release_offer_cannot_be_used_after_return_to_branch_even_if_cache_cleanup_fails(): void {
		$returned = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $returned ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $returned );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore();
		$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
		$registrar->register();

		// Stale release offer survived in the update transient after return_to_branch cache cleanup failed.
		$transient = (object) array(
			'checked'  => array(
				self::NATIVE_PLUGIN       => '2.1.0',
				'unrelated/unrelated.php' => '1.0.0',
			),
			'response' => array(
				self::NATIVE_PLUGIN       => (object) array(
					'plugin'      => self::NATIVE_PLUGIN,
					'new_version' => '3.0.0',
					'package'     => 'ran-wp-release-updater:v1:stale-token',
				),
				'unrelated/unrelated.php' => (object) array(
					'plugin'      => 'unrelated/unrelated.php',
					'new_version' => '1.5.0',
					'package'     => 'https://downloads.wordpress.org/plugin/unrelated.1.5.0.zip',
				),
			),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $transient );

		self::assertInstanceOf( \stdClass::class, $filtered );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $filtered->response );
		self::assertSame( '2.1.0', $filtered->checked[ self::NATIVE_PLUGIN ] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_skips_target_registration_on_switch_to_manual_chosen_install_post_requests(): void {
		$original_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$original_script = $_SERVER['SCRIPT_NAME'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_request = $_REQUEST;

		try {
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturnCallback(
				static function () use ( &$package ): array {
					return array( self::NATIVE_PLUGIN => $package );
				}
			);
			$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
				static function () use ( &$package ): Package {
					return $package;
				}
			);
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$store = new RuntimeReleaseStore(
				array( 'plugin' . "\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			);

			// POST admin-post.php?action=ran_booster_release_install_chosen with switch_to_manual=1 skips eager
			// target registration while keeping all mutation-boundary fences registered.
			$_SERVER['REQUEST_METHOD']              = 'POST';
			$_SERVER['SCRIPT_NAME']                 = '/wp-admin/admin-post.php';
			$_POST                                  = array(
				'action'           => 'ran_booster_release_install_chosen',
				'switch_to_manual' => '1',
			);
			$_REQUEST                               = array();
			$GLOBALS['ran_booster_runtime_actions'] = array();

			$post_registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
			$post_registrar->register();
			self::assertNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
			$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
			self::assertContains( 'upgrader_pre_download', $hooks );
			self::assertContains( 'upgrader_pre_install', $hooks );
			self::assertContains( 'upgrader_process_complete', $hooks );
			self::assertContains( 'site_transient_update_plugins', $hooks );
			self::assertContains( 'site_transient_update_themes', $hooks );

			// Transient offer filters also avoid eager target registration during the switch_to_manual POST.
			foreach ( $GLOBALS['ran_booster_runtime_actions'] as $entry ) {
				if ( 'site_transient_update_plugins' === $entry['hook'] && PHP_INT_MIN === $entry['priority'] ) {
					( $entry['callback'] )( new \stdClass() );
				}
			}
			self::assertNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

			// Once policy is saved as Manual, register_manual_target() succeeds on the deferred registrar.
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
			self::assertTrue( $post_registrar->register_manual_target( 'plugin', self::NATIVE_PLUGIN ) );
			self::assertNotNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

			// Without switch_to_manual=1 (or with switch_to_manual=0), install_chosen still registers targets eagerly.
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
			foreach ( array(
				array( 'action' => 'ran_booster_release_install_chosen' ),
				array(
					'action'           => 'ran_booster_release_install_chosen',
					'switch_to_manual' => '0',
				),
			) as $post_body ) {
				$_POST                = $post_body;
				$non_switch_registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
				$non_switch_registrar->register();
				self::assertNotNull( $non_switch_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
			}

			// When a non-Manual target was already registered on the registrar, register_manual_target() refuses (returns false).
			$_POST              = array( 'action' => 'ran_booster_release_install_chosen' );
			$already_registered = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
			$already_registered->register();
			self::assertNotNull( $already_registered->target( 'plugin', self::NATIVE_PLUGIN ) );
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
			self::assertFalse( $already_registered->register_manual_target( 'plugin', self::NATIVE_PLUGIN ) );
		} finally {
			if ( null === $original_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $original_method;
			}
			if ( null === $original_script ) {
				unset( $_SERVER['SCRIPT_NAME'] );
			} else {
				$_SERVER['SCRIPT_NAME'] = $original_script;
			}
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}
	}

	public function test_set_deployment_policy_manual_enforces_lock_saves_policy_and_registers_manual_target(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
		$spy     = new class() {
			/** @var list<array{0: array<mixed>, 1: DeploymentPolicy}> */
			private array $saved_policies = array();

			/** @var list<array<int|string, mixed>> */
			private array $registered = array();

			/** @param array<mixed> $snapshots */
			public function record_policy( array $snapshots, DeploymentPolicy $policy ): void {
				$this->saved_policies[] = array( $snapshots, $policy );
			}

			/** @param array<int|string, mixed> $options */
			public function record_target( array $options ): void {
				$this->registered[] = $options;
			}

			/** @return list<array{0: array<mixed>, 1: DeploymentPolicy}> */
			public function saved_policies(): array {
				return $this->saved_policies;
			}

			/** @return list<array<int|string, mixed>> */
			public function registered(): array {
				return $this->registered;
			}
		};
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$package ): Package {
				return $package;
			}
		);
		$plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback(
			function ( array $snapshots, DeploymentPolicy $policy ) use ( &$package, $spy ): array {
				$spy->record_policy( $snapshots, $policy );
				$package = $this->package( 'plugin', 'example/example.php', 'example', $policy, source_revision: 3 );

				return array(
					'selected'  => 1,
					'changed'   => 1,
					'unchanged' => 0,
				);
			}
		);
		$themes      = $this->createStub( ThemeRepository::class );
		$store       = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock        = new RuntimeUpdaterLock();
		$providers   = $this->release_metadata_registry(
			target_factory: static function ( mixed ...$options ) use ( $spy ): object {
				$spy->record_target( $options );

				return new RuntimeUpdaterFacade();
			}
		);
		$registrar   = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$invalidated = array();
		$facade      = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type, string $identifier ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			}
		);

		// Busy updater lock refuses without saving policy or registering a target.
		$lock->try_acquire_busy = true;
		self::assertSame( 'lock_unavailable', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertSame( array(), $spy->saved_policies() );
		self::assertSame( array(), $spy->registered() );
		self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );

		// Revision mismatch, channel drift, and invalid channel refuse without saving policy.
		$lock->try_acquire_busy = false;
		self::assertSame( 'source_changed', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 2, 'stable' ) );
		self::assertSame( 'source_changed', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'prerelease' ) );
		self::assertSame( 'failed', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'invalid' ) );
		self::assertSame( array(), $spy->saved_policies() );
		self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );

		// Valid call saves only deployment_policy=manual under the lock, invalidates cache, and registers the manual target.
		self::assertSame( 'changed', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertSame( array( DeploymentPolicy::MANUAL ), array_column( $spy->saved_policies(), 1 ) );
		self::assertSame( DeploymentPolicy::MANUAL, $package->get_deployment_policy() );
		self::assertSame( array( array( 'plugin', 'example/example.php' ) ), $invalidated );
		self::assertSame( array( 'plugin' ), array_column( $spy->registered(), 'targetType' ) );
		self::assertSame( array( 'manual' ), array_column( $spy->registered(), 'autoUpdatePolicy' ) );
		self::assertSame( 'unchanged', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertCount( 1, $spy->registered(), 'Already-registered manual target is not registered twice.' );

		// If register_manual_target() fails after saving Manual, report registration_failed so callers refuse honestly.
		$failing_package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
		$failing_plugins = $this->createStub( PluginRepository::class );
		$failing_plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$failing_package ): Package {
				return $failing_package;
			}
		);
		$failing_plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback(
			function ( array $snapshots, DeploymentPolicy $policy ) use ( &$failing_package ): array {
				$failing_package = $this->package( 'plugin', 'example/example.php', 'example', $policy, source_revision: 3 );

				return array(
					'selected'  => count( $snapshots ),
					'changed'   => 1,
					'unchanged' => 0,
				);
			}
		);
		$failing_providers = $this->release_metadata_registry(
			target_factory: static function (): object {
				throw new \RuntimeException( 'target registration failed' );
			}
		);
		$failing_registrar = $this->registrar( $failing_plugins, $themes, $store, $lock, $failing_providers );
		$failing_facade    = $this->facade(
			$failing_plugins,
			$themes,
			$store,
			$failing_registrar,
			$lock,
			$failing_providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true
		);
		self::assertSame( 'registration_failed', $failing_facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertSame( DeploymentPolicy::MANUAL, $failing_package->get_deployment_policy() );

		// If lock release returns false or throws after mutating policy, fail closed without registering a target.
		foreach ( array( 'refused', 'thrown' ) as $release_mode ) {
			$uncertain_lock                   = new RuntimeUpdaterLock();
			$uncertain_lock->release_succeeds = 'refused' !== $release_mode;
			$uncertain_lock->on_release       = 'thrown' === $release_mode
				? static function (): void {
					throw new \RuntimeException( 'lock release failed' );
				}
				: null;
			$uncertain_package                = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
			$uncertain_plugins                = $this->createStub( PluginRepository::class );
			$uncertain_plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
				static function () use ( &$uncertain_package ): Package {
					return $uncertain_package;
				}
			);
			$uncertain_plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback(
				function ( array $snapshots, DeploymentPolicy $policy ) use ( &$uncertain_package ): array {
					$uncertain_package = $this->package( 'plugin', 'example/example.php', 'example', $policy, source_revision: 3 );

					return array(
						'selected'  => count( $snapshots ),
						'changed'   => 1,
						'unchanged' => 0,
					);
				}
			);
			$registered_calls    = 0;
			$uncertain_providers = $this->release_metadata_registry(
				target_factory: static function () use ( &$registered_calls ): RuntimeUpdaterFacade {
					++$registered_calls;
					return new RuntimeUpdaterFacade();
				}
			);
			$uncertain_registrar = $this->registrar( $uncertain_plugins, $themes, $store, $uncertain_lock, $uncertain_providers );
			$uncertain_facade    = $this->facade(
				$uncertain_plugins,
				$themes,
				$store,
				$uncertain_registrar,
				$uncertain_lock,
				$uncertain_providers,
				static fn (): bool => true,
				static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
				metadata_eligible: static fn (): bool => true
			);
			self::assertSame( 'management_state_uncertain', $uncertain_facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ), $release_mode );
			self::assertSame( 0, $registered_calls, $release_mode . ': must not register manual target when lock release fails.' );
			self::assertNull( $uncertain_registrar->target( 'plugin', 'example/example.php' ), $release_mode );
		}
	}

	public function test_release_mutation_boundaries_log_secret_free_exceptions(): void {
		$secret    = 'ghp_facadeboundarysecret12345678901234567890';
		$directory = sys_get_temp_dir() . '/ran-booster-facade-logs-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700, true ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/capture.json', static fn (): int => strtotime( '2026-11-28T12:00:00Z' ) );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$themes    = $this->createStub( ThemeRepository::class );
			$providers = $this->release_metadata_registry();

			// 1. enable() switch_install catch logs step=release_switch_install.
			$branch_pkg = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 1 );
			$plugins_1  = $this->createStub( PluginRepository::class );
			$plugins_1->method( 'booster_plugin_from_file' )->willReturn( $branch_pkg );
			$store_1              = new RuntimeReleaseStore();
			$registrar_1          = $this->registrar( $plugins_1, $themes, $store_1, new RuntimeUpdaterLock(), $providers );
			$facade_1             = $this->facade(
				$plugins_1,
				$themes,
				$store_1,
				$registrar_1,
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true,
				switch_install: static function () use ( $secret ): string {
					throw new \RuntimeException( 'switch install threw ' . $secret );
				}
			);
			$enable_switch_result = $facade_1->enable(
				'plugin',
				'example/example.php',
				1,
				'stable',
				'valid',
				confirmed_release: array(
					'identity'          => '42',
					'tag'               => 'v2.0.0',
					'version'           => '2.0.0',
					'installed_version' => '1.0.0',
				)
			);
			self::assertFalse( $enable_switch_result->successful() );
			self::assertSame( 'management_state_uncertain', $enable_switch_result->code() );

			// 2. enable() outer catch logs step=release_switch when live package lookup throws inside try.
			$enable_read_count = 0;
			$plugins_2         = $this->createStub( PluginRepository::class );
			$plugins_2->method( 'booster_plugin_from_file' )->willReturnCallback(
				static function () use ( &$enable_read_count, $branch_pkg, $secret ): Package {
					++$enable_read_count;
					if ( 1 === $enable_read_count ) {
						return $branch_pkg;
					}
					throw new \RuntimeException( 'enable outer threw ' . $secret );
				}
			);
			$registrar_2         = $this->registrar( $plugins_2, $themes, $store_1, new RuntimeUpdaterLock(), $providers );
			$facade_2            = $this->facade(
				$plugins_2,
				$themes,
				$store_1,
				$registrar_2,
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true
			);
			$enable_outer_result = $facade_2->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
			self::assertFalse( $enable_outer_result->successful() );
			self::assertSame( 'release_unavailable', $enable_outer_result->code() );

			// 3. change_channel() outer catch logs step=release_change_channel and mutate_with_updater_lock logs step=managed_release_mutation.
			$release_pkg = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 1 );
			$plugins_3   = $this->createStub( PluginRepository::class );
			$plugins_3->method( 'booster_plugin_from_file' )->willReturn( $release_pkg );
			$throwing_config_store = new class( $secret ) extends \RAN\WordPress\ManagedReleaseStore {
				public function __construct( private string $secret ) {}

				public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
					unset( $type, $identifier );
					throw new \RuntimeException( 'config threw ' . $this->secret );
				}
			};
			$facade_3              = $this->facade(
				$plugins_3,
				$themes,
				$throwing_config_store,
				$this->registrar( $plugins_3, $themes, $throwing_config_store, new RuntimeUpdaterLock(), $providers ),
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true
			);
			self::assertSame( 'release_unavailable', $facade_3->change_channel( 'plugin', 'example/example.php', 1, 'stable', 'valid' )->code() );

			$store_4 = new RuntimeReleaseStore();
			$store_4->replace_configuration( 'plugin', 'example/example.php', new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' ) );
			$store_4->channel_change_failure = new \RuntimeException( 'channel mutation threw ' . $secret );
			$facade_4                        = $this->facade(
				$plugins_3,
				$themes,
				$store_4,
				$this->registrar( $plugins_3, $themes, $store_4, new RuntimeUpdaterLock(), $providers ),
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true
			);
			self::assertSame( 'release_unavailable', $facade_4->change_channel( 'plugin', 'example/example.php', 1, 'stable', 'valid' )->code() );

			// 4. refresh() outer catch logs step=release_refresh.
			$plugins_5 = $this->createStub( PluginRepository::class );
			$plugins_5->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $release_pkg ) );
			$plugins_5->method( 'booster_plugin_from_file' )->willReturn( $release_pkg );
			$registrar_5 = $this->registrar( $plugins_5, $themes, $store_4, new RuntimeUpdaterLock(), $providers );
			$registrar_5->register();
			$facade_5 = $this->facade(
				$plugins_5,
				$themes,
				$store_4,
				$registrar_5,
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true,
				refresh_target: static function () use ( $secret ): ?array {
					throw new \RuntimeException( 'refresh threw ' . $secret );
				}
			);
			self::assertSame( 'refresh_failed', $facade_5->refresh( 'plugin', 'example/example.php', 1, 'valid' )->code() );

			// 5. check_switch_readiness() outer catch logs step=release_switch_check.
			$facade_6  = $this->facade(
				$plugins_1,
				$themes,
				$store_1,
				$this->registrar( $plugins_1, $themes, $store_1, new RuntimeUpdaterLock(), $providers ),
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				static fn (): bool => true,
				metadata_eligible: static function () use ( $secret ): bool {
					throw new \RuntimeException( 'readiness check threw ' . $secret );
				}
			);
			$readiness = $facade_6->check_switch_readiness( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
			self::assertSame( 'unable_to_check', $readiness['failure_reason'] );

			$logged = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
			foreach ( array( 'release_switch_install', 'release_switch', 'release_change_channel', 'managed_release_mutation', 'release_refresh', 'release_switch_check' ) as $step ) {
				self::assertStringContainsString( '"step":"' . $step . '"', $logged, 'Missing log for step ' . $step );
			}
			self::assertStringContainsString( '"exception_class":"RuntimeException"', $logged );
			self::assertStringNotContainsString( $secret, $logged );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $path );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	public function test_enable_refuses_unreserved_booster_folder_and_active_maintenance_via_shared_guard(): void {
		$store     = new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry();
		$themes    = $this->createStub( ThemeRepository::class );

		$booster_id      = 'RAN-Booster/other.php';
		$booster_package = $this->package( 'plugin', $booster_id, 'RAN-Booster', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$booster_plugins = $this->createStub( PluginRepository::class );
		$booster_plugins->method( 'booster_plugin_from_file' )->willReturn( $booster_package );
		$booster_registrar = $this->registrar( $booster_plugins, $themes, $store, new RuntimeUpdaterLock(), $providers );
		$switch_calls      = 0;
		$booster_facade    = $this->facade(
			$booster_plugins,
			$themes,
			$store,
			$booster_registrar,
			new RuntimeUpdaterLock(),
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			switch_install: static function () use ( &$switch_calls ): string {
				++$switch_calls;
				return 'installed';
			}
		);
		$booster_nonce     = $booster_facade->nonce_action( 'enable', 'plugin', $booster_id, 1 );
		$booster_result    = $booster_facade->enable( 'plugin', $booster_id, 1, 'stable', $booster_nonce );
		self::assertFalse( $booster_result->successful() );
		self::assertSame( 'forbidden', $booster_result->code() );
		self::assertSame( 0, $switch_calls );

		$this->repository_rows = array();
		$maintenance           = sys_get_temp_dir() . '/ran-booster-switch-maint-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable maintenance fixture owned by this test.
		file_put_contents( $maintenance, '<?php $upgrading = time();' );
		try {
			$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $providers );
			$facade    = $this->facade(
				$plugins,
				$themes,
				$store,
				$registrar,
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
				metadata_eligible: static fn (): bool => true,
				switch_install: static function () use ( &$switch_calls ): string {
					++$switch_calls;
					return 'installed';
				},
				maintenance_path: $maintenance
			);
			$nonce     = $facade->nonce_action( 'enable', 'plugin', 'example/example.php', 1 );
			$result    = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', $nonce );

			self::assertFalse( $result->successful() );
			self::assertSame( 'operation_in_progress', $result->code() );
			self::assertSame( 0, $switch_calls );
			self::assertSame( array(), $store->transitions );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable maintenance fixture owned by this test.
			unlink( $maintenance );
		}
	}

	public function test_switch_rechecks_maintenance_before_upgrader_and_allows_wordpress_owned_maintenance(): void {
		$maintenance = sys_get_temp_dir() . '/ran-booster-switch-late-maint-' . bin2hex( random_bytes( 6 ) );
		try {
			// Part A: external .maintenance appearing after release discovery/inspection refuses before WP_Upgrader runs.
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$themes       = $this->createStub( ThemeRepository::class );
			$store        = new RuntimeReleaseStore();
			$lock         = new RuntimeUpdaterLock();
			$switch_calls = 0;
			$providers    = $this->release_metadata_registry(
				list_releases: static fn (): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
					array( new RepositoryReleaseCandidate( 'rel-1', 'v1.5.0', '1.5.0', false, '2026-12-01T00:00:00Z', array( 'example-1.5.0.zip' ) ) )
				),
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Fixture callback retains provider inspect signature.
				inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( $maintenance ): RepositoryReleaseInspection {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate external .maintenance appearing after inspection and before WP_Upgrader.
					file_put_contents( $maintenance, '<?php $upgrading = time();' );

					return new RepositoryReleaseInspection( $release_id, $tag, '1.5.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) );
				}
			);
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
				metadata_eligible: static fn (): bool => true,
				switch_install: static function () use ( &$switch_calls ): string {
					++$switch_calls;
					return 'installed';
				},
				maintenance_path: $maintenance
			);
			$nonce     = $facade->nonce_action( 'enable', 'plugin', self::NATIVE_PLUGIN, 1 );
			$result    = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable', $nonce );

			self::assertFalse( $result->successful() );
			self::assertSame( 'operation_in_progress', $result->code() );
			self::assertSame( 0, $switch_calls );
			self::assertSame( 0, $lock->acquires );
			self::assertSame( array(), $store->transitions );
			self::assertInstanceOf( \WP_Error::class, $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

			// Part B: once WP_Upgrader owns .maintenance for an active plugin (bulk_upgrade) or active theme (current_before),
			// fence_native_mutation() and begin_provider_native_mutation() must not falsely reject WordPress's own upgrade.
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				if ( file_exists( $maintenance ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clear disposable fixture between active-package cases.
					unlink( $maintenance );
				}
				$this->repository_rows = array();
				$identifier            = 'plugin' === $type ? self::NATIVE_PLUGIN : 'example-theme';
				$slug                  = 'plugin' === $type ? 'example' : 'example-theme';
				$header_file           = 'plugin' === $type ? 'example.php' : 'style.css';
				$active_package        = $this->package( $type, $identifier, $slug, DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
				$active_plugins        = $this->createStub( PluginRepository::class );
				$active_themes         = $this->createStub( ThemeRepository::class );
				if ( 'plugin' === $type ) {
					$active_plugins->method( 'booster_plugin_from_file' )->willReturn( $active_package );
					$active_plugins->method( 'all_deployment_plugins' )->willReturn( array() );
				} else {
					$active_themes->method( 'booster_theme_from_stylesheet' )->willReturn( $active_package );
					$active_themes->method( 'all_deployment_themes' )->willReturn( array() );
				}
				$active_store     = new RuntimeReleaseStore();
				$active_lock      = new RuntimeUpdaterLock();
				$active_providers = $this->release_metadata_registry(
					list_releases: static fn (): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
						array( new RepositoryReleaseCandidate( 'rel-1', 'v1.5.0', '1.5.0', false, '2026-12-01T00:00:00Z', array( $slug . '-1.5.0.zip' ) ) )
					),
					// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Fixture callback retains provider inspect signature.
					inspect: static fn ( string $pkg_type, RepositoryReference $repository, string $release_id, string $tag, string $channel ): RepositoryReleaseInspection => new RepositoryReleaseInspection( $release_id, $tag, '1.5.0', str_repeat( 'a', 40 ), $slug, $header_file, 'v2:' . str_repeat( 'b', 64 ) )
				);
				$active_registrar = $this->registrar( $active_plugins, $active_themes, $active_store, $active_lock, $active_providers );
				$extra            = array(
					'action' => 'update',
					'type'   => $type,
					$type    => $identifier,
				);
				$active_facade    = $this->facade(
					$active_plugins,
					$active_themes,
					$active_store,
					$active_registrar,
					$active_lock,
					$active_providers,
					static fn (): bool => true,
					static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
					metadata_eligible: static fn (): bool => true,
					switch_install: static function () use ( $active_registrar, $type, $identifier, $extra, $maintenance ): string {
						self::assertFalse( $active_registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
						if ( 'plugin' === $type ) {
							// Active plugin: Plugin_Upgrader::bulk_upgrade() enters maintenance before fence_native_mutation().
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate WP Core entering maintenance for an active plugin upgrade.
							file_put_contents( $maintenance, '<?php $upgrading = time();' );
						}
						self::assertFalse( $active_registrar->fence_native_mutation( false, $extra ) );
						if ( 'theme' === $type ) {
							// Active theme: Theme_Upgrader::current_before() enters maintenance between fence_native_mutation() and begin_provider_native_mutation().
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate WP Core entering maintenance for an active theme upgrade.
							file_put_contents( $maintenance, '<?php $upgrading = time();' );
						}
						$owner = $active_registrar->begin_provider_native_mutation( $type, $identifier );
						self::assertNotSame( '', $owner );
						$active_registrar->complete_provider_native_mutation( $owner, $type, $identifier, 'verified_success' );

						return 'installed';
					},
					maintenance_path: $maintenance
				);
				$active_nonce     = $active_facade->nonce_action( 'enable', $type, $identifier, 1 );
				$active_result    = $active_facade->enable( $type, $identifier, 1, 'stable', $active_nonce );

				self::assertTrue( $active_result->successful() );
				self::assertCount( 1, $active_store->transitions );
				self::assertSame( array( '1700000002' ), $active_lock->releases );
			}
		} finally {
			if ( file_exists( $maintenance ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable maintenance fixture owned by this test.
				unlink( $maintenance );
			}
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This exact fixture spy remains beside the contract it exercises; its existing class identity and load order are intentional.
final class RuntimeUpdaterLock extends WordPressUpdaterLock {

	public int $acquires          = 0;
	public int $token_reads       = 0;
	public bool $acquire_fails    = false;
	public bool $try_acquire_busy = false;
	public bool $release_succeeds = true;
	public ?\Closure $on_release  = null;

	/** @var list<string> */
	public array $releases = array();

	public ?string $token = '1700000001';

	public function is_occupied( bool $include_expired = true ): bool {
		unset( $include_expired );
		return $this->try_acquire_busy;
	}

	public function current_token(): ?string {
		++$this->token_reads;

		return $this->token;
	}

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		++$this->acquires;
		if ( $this->acquire_fails || $this->try_acquire_busy ) {
			throw new \RuntimeException( 'busy' );
		}

		$this->token = '1700000002';
		return '1700000002';
	}

	public function try_acquire_without_reclaim( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): ?string {
		if ( $this->try_acquire_busy ) {
			return null;
		}

		return $this->acquire( $owner_operation );
	}

	public function release( string $token ): bool {
		if ( null !== $this->on_release ) {
			( $this->on_release )( $token );
		}
		$this->releases[] = $token;

		return $this->release_succeeds;
	}
}
