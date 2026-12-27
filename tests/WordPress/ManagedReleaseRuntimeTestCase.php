<?php
/**
 * Shared runtime integration test harness for ManagedReleaseTargetRegistrar and NativeReleaseTrackingFacade suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

require_once __DIR__ . '/ManagedReleaseRuntimeWordPressFunctions.php';
require_once __DIR__ . '/ReleaseRecheckWordPressFunctions.php';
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

use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/**
 * Provides WordPress test doubles, log capture lifecycle, and shared registrar/facade builders for managed release runtime tests.
 */
abstract class ManagedReleaseRuntimeTestCase extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog {
		captured_log_lines as protected;
	}

	/** @var array<string, \stdClass> Exact persistent rows represented by this test's packages. */
	protected array $repository_rows = array();

	/** @var list<string> Temporary header fixtures created by this test for Update URI reads. */
	private array $update_uri_fixtures = array();

	protected const NATIVE_PLUGIN = 'example/example.php';
	protected const NATIVE_EXTRA  = array(
		'plugin' => self::NATIVE_PLUGIN,
		'action' => 'update',
		'type'   => 'plugin',
	);

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		// Model the elected comparator; this suite stubs the rest of the updater runtime.
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$GLOBALS['ran_booster_runtime_actions']           = array();
		$GLOBALS['ran_booster_dashboard_test_filters']    = array();
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		$GLOBALS['ran_booster_recheck_transients']        = array();
		$GLOBALS['ran_booster_recheck_set']               = array();
		$GLOBALS['ran_booster_recheck_deleted']           = array();
		unset(
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_file_data_calls'],
			$GLOBALS['ran_booster_read_only_check'],
			$GLOBALS['ran_booster_recheck_read_failure'],
			$GLOBALS['ran_booster_recheck_write_failure'],
			$GLOBALS['ran_booster_recheck_write_result'],
			$GLOBALS['ran_booster_recheck_failure'],
			$GLOBALS['ran_booster_recheck_read_filter']
		);
		$this->start_log_capture();
		Recorder::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		foreach ( $this->update_uri_fixtures as $path ) {
			if ( is_file( $path ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort per-test temp header fixture cleanup.
			}
		}
		$this->update_uri_fixtures = array();
		unset(
			$GLOBALS['ran_booster_runtime_action'],
			$GLOBALS['ran_booster_runtime_actions'],
			$GLOBALS['ran_booster_wp_pusher_active_plugins'],
			$GLOBALS['ran_booster_dashboard_test_filters'],
			$GLOBALS['ran_booster_dashboard_test_transients'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_file_data_calls'],
			$GLOBALS['ran_booster_read_only_check'],
			$GLOBALS['ran_booster_recheck_transients'],
			$GLOBALS['ran_booster_recheck_set'],
			$GLOBALS['ran_booster_recheck_deleted'],
			$GLOBALS['ran_booster_recheck_read_failure'],
			$GLOBALS['ran_booster_recheck_write_failure'],
			$GLOBALS['ran_booster_recheck_write_result'],
			$GLOBALS['ran_booster_recheck_failure'],
			$GLOBALS['ran_booster_recheck_read_filter']
		);
		Recorder::reset();
	}

	protected function install_update_uri_fixture( string $type, string $identifier, string $update_uri = 'https://github.com/owner/example' ): string {
		$root      = 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root( $identifier );
		$path      = 'plugin' === $type
			? rtrim( $root, '/\\' ) . '/' . $identifier
			: rtrim( $root, '/\\' ) . '/' . $identifier . '/style.css';
		$directory = dirname( $path );
		if ( ! is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create per-test temp package fixture directory.
			mkdir( $directory, 0700, true );
		}
		$contents = 'plugin' === $type
			? "<?php\n/*\nPlugin Name: Fixture\nUpdate URI: {$update_uri}\n*/\n"
			: "/*\nTheme Name: Fixture\nUpdate URI: {$update_uri}\n*/\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write per-test temp header fixture.
		file_put_contents( $path, $contents );
		$this->update_uri_fixtures[] = $path;

		return $path;
	}

	protected function stub_filter( string $hook, callable $callback ): void {
		$GLOBALS['ran_booster_dashboard_test_filters'][ $hook ] = array( $callback );
	}

	protected function stub_exact_install( callable $handler ): void {
		$this->stub_filter(
			'ran_wp_release_updater_install_exact_release_v1',
			static function (
				mixed $value,
				string $type,
				string $identifier,
				string $release_identity,
				string $tag,
				string $version,
				bool $allow_older,
				?array $confirmation = null
			) use ( $handler ): mixed {
				unset( $value );
				$outcome = $handler( $type, $identifier, $release_identity, $tag, $allow_older, $version, $confirmation );

				return is_string( $outcome ) ? self::exact_install_report( $outcome ) : $outcome;
			}
		);
	}

	/** @return array<string, mixed>|null */
	protected static function exact_install_report( string $outcome ): ?array {
		return match ( $outcome ) {
			'installed' => array(
				'status'               => 'installed',
				'code'                 => 'update_completed',
				'finalization_pending' => false,
				'finalization'         => array(
					'commit'          => 'completed',
					'host_completion' => 'completed',
				),
			),
			'failed' => array(
				'status'               => 'failed',
				'code'                 => 'upgrader_failed',
				'finalization_pending' => false,
			),
			'uncertain' => array(
				'status'               => 'failed',
				'code'                 => 'unexpected_failure',
				'finalization_pending' => true,
			),
			'confirmation_changed', 'release_older', 'candidate_descriptor_mismatch', 'policy_disabled', 'policy_forced_off', 'maintenance_active', 'refused', 'candidate_not_eligible', 'runtime_busy' => array(
				'status'               => 'refused',
				'code'                 => $outcome,
				'finalization_pending' => false,
			),
			'unsupported' => null,
			default => throw new \InvalidArgumentException( sprintf( 'Unknown exact install outcome fixture: %s', $outcome ) ),
		};
	}

	protected function seed_update_transient( string $type, string $identifier, string $unrelated = 'other/other.php' ): void {
		$name = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$GLOBALS['ran_booster_recheck_transients'][ $name ] = (object) array(
			'last_checked' => 1700000000,
			'response'     => array(
				$identifier => (object) array( 'new_version' => '9.9.9' ),
				$unrelated  => (object) array( 'new_version' => '1.0.1' ),
			),
			'no_update'    => array(),
			'checked'      => array(
				$identifier => '1.0.0',
				$unrelated  => '1.0.0',
			),
		);
	}

	protected function assert_recheck_requested( string $type, string $identifier ): void {
		$name      = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$transient = $GLOBALS['ran_booster_recheck_transients'][ $name ] ?? null;
		self::assertIsObject( $transient );
		self::assertArrayNotHasKey( $identifier, $transient->response ?? array() );
		self::assertObjectNotHasProperty( 'last_checked', $transient );
	}

	protected function assert_recheck_not_requested( string $type, string $identifier ): void {
		$name      = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$transient = $GLOBALS['ran_booster_recheck_transients'][ $name ] ?? null;
		self::assertIsObject( $transient );
		self::assertArrayHasKey( $identifier, $transient->response ?? array() );
		self::assertSame( 1700000000, $transient->last_checked ?? null );
	}

	/**
	 * @param (callable(string, string, string, string, bool, string): string)|null $switch_install Null leaves any already-registered exact-install filter untouched.
	 * @param RuntimeReleaseStore|null                                              $store          Shared with an earlier request's facade.
	 * @return array{NativeReleaseTrackingFacade, RuntimeReleaseStore, ManagedReleaseTargetRegistrar, RuntimeUpdaterLock}
	 */
	protected function switch_facade( ?callable $switch_install = null, ?RuntimeReleaseStore $store = null ): array {
		$this->install_update_uri_fixture( 'plugin', 'example/example.php' );
		if ( null !== $switch_install ) {
			$this->stub_exact_install( $switch_install );
		}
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
			$providers
		);

		return array( $facade, $store, $registrar, $lock );
	}

	/** @return list<array{hook: string, callback: callable, priority: int, acceptedArgs: int}> */
	protected function shutdown_rechecks(): array {
		return array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'] ?? array(), static fn ( array $action ): bool => 'shutdown' === $action['hook'] && $action['callback'] instanceof \Closure ) );
	}

	/**
	 * @param callable(string, RepositoryReference, string): RepositoryReleaseCandidateList|null $list_releases
	 * @param callable(string, RepositoryReference, string, string, string): RepositoryReleaseInspection|null $inspect
	 */
	protected function release_metadata_registry(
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

	protected function metadata_only_registry( string $code = 'gh', string $base_url = 'https://github.com/' ): ProviderRegistry {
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

	/** @return array{0: ManagedReleaseTargetRegistrar, 1: \RAN\Activity\ActivityStore, 2: \RAN\Tests\Activity\InMemoryActivityConnection, 3: Package} */
	protected function recording_world(): array {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		$connection                                  = new \RAN\Tests\Activity\InMemoryActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar]                                 = $this->native_plugin_registrar( $package, activity: $activity );

		return array( $registrar, $activity, $connection, $package );
	}

	/**
	 * @param Package|callable(): Package|null $live
	 * @param \ArrayObject<string, string>|null $installed The installed version header, read when Booster reads the plugin.
	 * @return array{ManagedReleaseTargetRegistrar, RuntimeUpdaterLock, RuntimeUpdaterFacade, RuntimeReleaseStore}
	 */
	protected function native_plugin_registrar(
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

	protected function assert_native_authority_error( mixed $result ): void {
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'ran_booster_native_update_authority_changed', $result->get_error_code() );
	}

	protected function registrar( mixed ...$arguments ): ManagedReleaseTargetRegistrar {
		$merged = array_merge(
			$arguments,
			array( 'source_guard' => $this->repository_guard() )
		);
		if ( ! array_key_exists( 'release_bridge', $merged ) ) {
			$providers = $merged['providers'] ?? ( $merged[4] ?? null );
			if ( $providers instanceof ProviderRegistry ) {
				$merged['release_bridge'] = RuntimeReleaseProvider::bridge( $providers );
			}
		}

		return new ManagedReleaseTargetRegistrar( ...$merged );
	}

	protected function facade( mixed ...$arguments ): NativeReleaseTrackingFacade {
		$merged = array_merge( $arguments, array( 'source_guard' => $this->repository_guard() ) );
		if ( ! array_key_exists( 'release_bridge', $merged ) ) {
			$providers = $merged['providers'] ?? ( $merged[5] ?? null );
			if ( $providers instanceof ProviderRegistry ) {
				$merged['release_bridge'] = RuntimeReleaseProvider::bridge( $providers );
			}
		}

		return new NativeReleaseTrackingFacade( ...$merged );
	}

	protected function repository_guard(): RepositorySourceGuard {
		$database = new class( fn (): array => $this->repository_rows ) {
			public string $last_error = '';
			/** @param \Closure(): array<string, \stdClass> $rows */
			public function __construct( private \Closure $rows ) {}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- The fixture implementation of prepare retains the production method contract; these inputs do not affect this controlled result.
			public function prepare( string $query, mixed ...$arguments ): mixed {
				return $arguments;
			}
			public function get_results( mixed $arguments ): mixed {
				if ( ! is_array( $arguments ) ) {
					return array();
				}
				return array_values( array_filter( ( $this->rows )(), static fn ( \stdClass $row ): bool => $row->provider === $arguments[1] && $row->provider_repository_id === $arguments[2] ) );
			}
		};

		return new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
	}

	protected function package(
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
}
