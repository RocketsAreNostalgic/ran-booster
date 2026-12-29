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

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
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
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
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

	private const array RESET_UNSET_GLOBALS    = array( 'ran_booster_test_capabilities', 'ran_booster_test_capability_checks', 'ran_booster_test_file_data_calls', 'ran_booster_read_only_check', 'ran_booster_recheck_read_failure', 'ran_booster_recheck_write_failure', 'ran_booster_recheck_write_result', 'ran_booster_recheck_failure', 'ran_booster_recheck_read_filter' );
	private const array TEARDOWN_EXTRA_GLOBALS = array( 'ran_booster_runtime_action', 'ran_booster_runtime_actions', 'ran_booster_wp_pusher_active_plugins', 'ran_booster_dashboard_test_filters', 'ran_booster_dashboard_test_transients', 'ran_booster_recheck_transients', 'ran_booster_recheck_set', 'ran_booster_recheck_deleted', 'ran_booster_activity_options', 'ran_booster_storage_test_options', 'ran_booster_activity_listeners', 'ran_booster_activity_fired' );

	#[Before]
	protected function reset_runtime_state(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$GLOBALS['ran_booster_runtime_actions']           = array();
		$GLOBALS['ran_booster_dashboard_test_filters']    = array();
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		$GLOBALS['ran_booster_recheck_transients']        = array();
		$GLOBALS['ran_booster_recheck_set']               = array();
		$GLOBALS['ran_booster_recheck_deleted']           = array();
		foreach ( self::RESET_UNSET_GLOBALS as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		$this->start_log_capture();
		Recorder::reset();
	}

	#[After]
	protected function cleanup_runtime_state(): void {
		$this->stop_log_capture();
		foreach ( $this->update_uri_fixtures as $path ) {
			if ( is_file( $path ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Best-effort per-test temp header fixture cleanup.
			}
		}
		$this->update_uri_fixtures = array();
		foreach ( array_merge( self::RESET_UNSET_GLOBALS, self::TEARDOWN_EXTRA_GLOBALS ) as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		Recorder::reset();
	}

	protected function install_update_uri_fixture( string $type, string $identifier, string $update_uri = 'https://github.com/owner/example' ): string {
		$root      = 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root( $identifier );
		$path      = rtrim( $root, '/\\' ) . '/' . $identifier . ( 'plugin' === $type ? '' : '/style.css' );
		$directory = dirname( $path );
		if ( ! is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create per-test temp package fixture directory.
			mkdir( $directory, 0700, true );
		}
		$contents = 'plugin' === $type ? "<?php\n/*\nPlugin Name: Fixture\nUpdate URI: {$update_uri}\n*/\n" : "/*\nTheme Name: Fixture\nUpdate URI: {$update_uri}\n*/\n";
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
			static function ( mixed $value, string $type, string $identifier, string $release_identity, string $tag, string $version, bool $allow_older, ?array $confirmation = null ) use ( $handler ): mixed {
				unset( $value );
				$outcome = $handler( $type, $identifier, $release_identity, $tag, $allow_older, $version, $confirmation );

				return is_string( $outcome ) ? self::exact_install_report( $outcome ) : $outcome;
			}
		);
	}

	/** @return array<string, mixed>|null */
	protected static function exact_install_report( string $outcome ): ?array {
		if ( 'unsupported' === $outcome ) {
			return null;
		}
		[ $status, $code, $pending ] = match ( $outcome ) {
			'installed' => array( 'installed', 'update_completed', false ),
			'failed'    => array( 'failed', 'upgrader_failed', false ),
			'uncertain' => array( 'failed', 'unexpected_failure', true ),
			'confirmation_changed', 'release_older', 'candidate_descriptor_mismatch', 'policy_disabled', 'policy_forced_off', 'maintenance_active', 'refused', 'candidate_not_eligible', 'runtime_busy' => array( 'refused', $outcome, false ),
			default     => throw new \InvalidArgumentException( sprintf( 'Unknown exact install outcome fixture: %s', $outcome ) ),
		};
		$report = array(
			'status'               => $status,
			'code'                 => $code,
			'finalization_pending' => $pending,
		);
		if ( 'installed' === $outcome ) {
			$report['finalization'] = array(
				'commit'          => 'completed',
				'host_completion' => 'completed',
			);
		}

		return $report;
	}

	protected function seed_update_transient( string $type, string $identifier, string $unrelated = 'other/other.php' ): void {
		$GLOBALS['ran_booster_recheck_transients'][ 'plugin' === $type ? 'update_plugins' : 'update_themes' ] = (object) array(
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
		$transient = $GLOBALS['ran_booster_recheck_transients'][ 'plugin' === $type ? 'update_plugins' : 'update_themes' ] ?? null;
		self::assertIsObject( $transient );
		self::assertArrayNotHasKey( $identifier, $transient->response ?? array() );
		self::assertObjectNotHasProperty( 'last_checked', $transient );
	}

	protected function assert_recheck_not_requested( string $type, string $identifier ): void {
		$transient = $GLOBALS['ran_booster_recheck_transients'][ 'plugin' === $type ? 'update_plugins' : 'update_themes' ] ?? null;
		self::assertIsObject( $transient );
		self::assertArrayHasKey( $identifier, $transient->response ?? array() );
		self::assertSame( 1700000000, $transient->last_checked ?? null );
	}

	/**
	 * @param (callable(string, string, string, string, bool, string): string)|null $switch_install
	 * @param RuntimeReleaseStore|null                                              $store
	 * @return array{NativeReleaseTrackingFacade, RuntimeReleaseStore, ManagedReleaseTargetRegistrar, RuntimeUpdaterLock}
	 */
	protected function switch_facade( ?callable $switch_install = null, ?RuntimeReleaseStore $store = null ): array {
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		if ( null !== $switch_install ) {
			$this->stub_exact_install( $switch_install );
		}
		$package   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins   = $this->stub_plugins( array(), $package );
		$themes    = $this->stub_themes();
		$store   ??= new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry();
		$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $providers );
		$lock      = new RuntimeUpdaterLock();

		return array( $this->facade( $plugins, $themes, $store, $registrar, $lock, $providers ), $store, $registrar, $lock );
	}

	/** @return list<array{hook: string, callback: callable, priority: int, acceptedArgs: int}> */
	protected function shutdown_rechecks(): array {
		return array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'] ?? array(), static fn ( array $action ): bool => 'shutdown' === $action['hook'] && $action['callback'] instanceof \Closure ) );
	}

	protected function run_shutdown_rechecks(): void {
		foreach ( $this->shutdown_rechecks() as $action ) {
			( $action['callback'] )();
		}
	}

	/**
	 * @param callable(string, RepositoryReference, string): RepositoryReleaseCandidateList|null $list_releases
	 * @param callable(string, RepositoryReference, string, string, string): RepositoryReleaseInspection|null $inspect
	 */
	protected function release_metadata_registry( string $code = 'gh', string $base_url = 'https://github.com/', ?callable $list_releases = null, ?callable $inspect = null, ?callable $target_factory = null, bool|\Throwable $collision = false ): ProviderRegistry {
		$registry = new ProviderRegistry( array( new RuntimeReleaseProvider( $code, $base_url, $list_releases, $inspect, $target_factory, $collision ) ) );
		$registry->seal();

		return $registry;
	}

	protected function metadata_only_registry( string $code = 'gh', string $base_url = 'https://github.com/' ): ProviderRegistry {
		$provider = new class( $code, $base_url ) implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
			public function __construct( private string $code, private string $base_url ) {}
			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( $this->code ), 'Non-release fixture', $this->base_url, 'Owner' );
			}
		};
		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();

		return $registry;
	}

	protected function activity_store( object $connection ): ActivityStore {
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		return new ActivityStore( $connection );
	}

	/** @return array{0: ManagedReleaseTargetRegistrar, 1: ActivityStore, 2: InMemoryActivityConnection, 3: Package} */
	protected function recording_world(): array {
		$package       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		$connection    = new InMemoryActivityConnection();
		$activity      = $this->activity_store( $connection );
		[ $registrar ] = $this->native_plugin_registrar( $package, activity: $activity );

		return array( $registrar, $activity, $connection, $package );
	}

	/**
	 * @param Package|callable(): Package|null  $live
	 * @param \ArrayObject<string, string>|null $installed
	 * @return array{ManagedReleaseTargetRegistrar, RuntimeUpdaterLock, RuntimeUpdaterFacade, RuntimeReleaseStore}
	 */
	protected function native_plugin_registrar( Package $registered, Package|callable|null $live = null, ?ActivityStore $activity = null, ?DeploymentAttemptRepository $attempts = null, ?\ArrayObject $installed = null, string $provider = 'gh' ): array {
		$plugins = $this->stub_plugins( array( self::NATIVE_PLUGIN => $registered ), $live ?? $registered );
		if ( null !== $installed ) {
			$plugins->method( 'installed_plugin_from_file' )->willReturnCallback(
				static fn ( string $file ): \RAN\Plugin => \RAN\Plugin::from_wp_array(
					$file,
					array(
						'Name'    => 'Example',
						'Version' => $installed['version'] ?? '',
					)
				)
			);
		}
		$lock      = new RuntimeUpdaterLock();
		$facade    = new RuntimeUpdaterFacade();
		$store     = new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$registrar = $this->registrar(
			$plugins,
			$this->stub_themes(),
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

	/**
	 * @param array<string, Package>|callable(): array<string, Package>|\Throwable $all
	 * @param Package|callable(): Package|\Throwable|null                          $single
	 * @return PluginRepository&Stub
	 */
	protected function stub_plugins( array|callable|\Throwable $all = array(), Package|callable|\Throwable|null $single = null ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		self::bind_stub( $plugins, 'all_deployment_plugins', $all );
		if ( null !== $single ) {
			self::bind_stub( $plugins, 'booster_plugin_from_file', $single );
		}

		return $plugins;
	}

	/**
	 * @param array<string, Package>|callable(): array<string, Package>|\Throwable $all
	 * @param Package|callable(): Package|\Throwable|null                          $single
	 * @return ThemeRepository&Stub
	 */
	protected function stub_themes( array|callable|\Throwable $all = array(), Package|callable|\Throwable|null $single = null ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		self::bind_stub( $themes, 'all_deployment_themes', $all );
		if ( null !== $single ) {
			self::bind_stub( $themes, 'booster_theme_from_stylesheet', $single );
		}

		return $themes;
	}

	private static function bind_stub( Stub $stub, string $method, mixed $behavior ): void {
		if ( $behavior instanceof \Throwable ) {
			$stub->method( $method )->willThrowException( $behavior );
		} elseif ( is_callable( $behavior ) ) {
			$stub->method( $method )->willReturnCallback( $behavior );
		} else {
			$stub->method( $method )->willReturn( $behavior );
		}
	}

	protected function runtime_plugin_facade( Package $package, ?ProviderRegistry $providers = null, ?RuntimeReleaseStore $store = null, ?callable $public_lookup_profile = null, ?ManagedReleaseSourceBridge $release_bridge = null ): NativeReleaseTrackingFacade {
		$plugins     = $this->stub_plugins( single: $package );
		$themes      = $this->stub_themes();
		$store     ??= new RuntimeReleaseStore();
		$providers ??= $this->release_metadata_registry();
		$lock        = new RuntimeUpdaterLock();
		$args        = array( $plugins, $themes, $store, $this->registrar( $plugins, $themes, $store, $lock, $providers ), $lock, $providers );
		if ( null !== $public_lookup_profile ) {
			$args['public_lookup_profile'] = $public_lookup_profile;
		}
		if ( null !== $release_bridge ) {
			$args['release_bridge'] = $release_bridge;
		}

		return $this->facade( ...$args );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	protected static function check_started_event( string $check_id, array $overrides = array() ): array {
		return array_replace(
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
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	protected static function check_completed_event( string $check_id, array $overrides = array() ): array {
		return array_replace(
			array(
				'check_id'                  => $check_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => null,
				'installed_version'         => '1.0.0',
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array(),
				'fault'                     => null,
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed> $completed
	 * @param array<string, mixed> $started
	 */
	protected static function record_native_check( ManagedReleaseTargetRegistrar $registrar, string $check_id, array $completed = array(), array $started = array() ): void {
		$registrar->activity_check_started( self::check_started_event( $check_id, $started ) );
		$registrar->activity_check_completed( self::check_completed_event( $check_id, $completed ) );
	}

	protected function assert_native_authority_error( mixed $result ): void {
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'ran_booster_native_update_authority_changed', $result->get_error_code() );
	}

	protected function registrar( mixed ...$arguments ): ManagedReleaseTargetRegistrar {
		return new ManagedReleaseTargetRegistrar( ...$this->with_runtime_defaults( $arguments, 4 ) );
	}

	protected function facade( mixed ...$arguments ): NativeReleaseTrackingFacade {
		return new NativeReleaseTrackingFacade( ...$this->with_runtime_defaults( $arguments, 5 ) );
	}

	/**
	 * @param array<int|string, mixed> $arguments
	 * @return array<int|string, mixed>
	 */
	private function with_runtime_defaults( array $arguments, int $providers_pos ): array {
		$merged = array_merge( $arguments, array( 'source_guard' => $this->repository_guard() ) );
		if ( ! array_key_exists( 'release_bridge', $merged ) ) {
			$providers = $merged['providers'] ?? ( $merged[ $providers_pos ] ?? null );
			if ( $providers instanceof ProviderRegistry ) {
				$merged['release_bridge'] = RuntimeReleaseProvider::bridge( $providers );
			}
		}

		return $merged;
	}

	protected function repository_guard(): RepositorySourceGuard {
		$database = new class( fn (): array => $this->repository_rows ) {
			public string $last_error = '';
			/** @param \Closure(): array<string, \stdClass> $rows */
			public function __construct( private \Closure $rows ) {}
			public function prepare( string $query, mixed ...$arguments ): mixed {
				unset( $query );

				return $arguments;
			}
			public function get_results( mixed $arguments ): mixed {
				return is_array( $arguments )
					? array_values( array_filter( ( $this->rows )(), static fn ( \stdClass $row ): bool => $row->provider === $arguments[1] && $row->provider_repository_id === $arguments[2] ) )
					: array();
			}
		};

		return new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
	}

	protected function package( string $type, string $identifier, string $slug, DeploymentPolicy $policy, bool $is_private = false, string $credential_id = '', string $provider = 'gh', PackageSource $source = PackageSource::RELEASE_ASSET, int $source_revision = 1, ?string $subdirectory = null, string $repository_id = '123456789', ?string $provider_repository_id = null, string $uuid = '11111111-1111-4111-8111-111111111111' ): Package {
		$package = $this->createStub( \RAN\AbstractPackage::class );
		foreach ( array(
			'get_adoption_token'         => $provider . ':' . rawurlencode( $provider_repository_id ?? $repository_id ) . ':' . $uuid,
			'get_identifier'             => $identifier,
			'get_slug'                   => $slug,
			'get_deployment_policy'      => $policy,
			'get_source'                 => $source,
			'get_source_revision'        => $source_revision,
			'get_provider_code'          => $provider,
			'get_repository'             => new ManagedRepository( $provider, 'owner/example', $repository_id, 'main', $is_private, $credential_id ),
			'get_provider_repository_id' => $provider_repository_id ?? $repository_id,
			'get_credential_id'          => $credential_id,
			'get_private'                => $is_private,
			'get_version'                => '1.0.0',
			'get_subdirectory'           => $subdirectory,
		) as $method => $value ) {
			$package->method( $method )->willReturn( $value );
		}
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
