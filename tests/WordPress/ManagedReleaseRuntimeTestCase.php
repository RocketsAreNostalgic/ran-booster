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
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingResult;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\RepositoryProvider\SelectionContextDatabase;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Tests\Support\TempDirectoryTrait;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

/** Provides WordPress test doubles, log capture lifecycle, and shared registrar/facade builders for managed release runtime tests. */
abstract class ManagedReleaseRuntimeTestCase extends TestCase {
	use AssertsExceptions {
		assert_throws as protected;
		assert_throws_exact as protected;
	}
	use TempDirectoryTrait;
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
		$this->reset_scenario_state();
		foreach ( self::RESET_UNSET_GLOBALS as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		$this->start_log_capture();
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

	protected function reset_scenario_state(): void {
		$this->repository_rows                            = array();
		$GLOBALS['ran_booster_runtime_actions']           = array();
		$GLOBALS['ran_booster_dashboard_test_filters']    = array();
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		$GLOBALS['ran_booster_recheck_transients']        = array();
		$GLOBALS['ran_booster_recheck_set']               = array();
		$GLOBALS['ran_booster_recheck_deleted']           = array();
		unset( $GLOBALS['ran_booster_read_only_check'] );
		Recorder::reset();
	}

	protected function install_update_uri_fixture( string $type, string $identifier, string $update_uri = 'https://github.com/owner/example' ): string {
		$root = 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root();
		$path = rtrim( $root, '/\\' ) . '/' . $identifier . ( 'plugin' === $type ? '' : '/style.css' );
		self::make_dir( dirname( $path ) );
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
	 * @return array{NativeReleaseTrackingFacade, RuntimeReleaseStore, ManagedReleaseTargetRegistrar, RuntimeUpdaterLock}
	 */
	protected function switch_facade( ?callable $switch_install = null, ?RuntimeReleaseStore $store = null ): array {
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		if ( null !== $switch_install ) {
			$this->stub_exact_install( $switch_install );
		}
		$plugins   = $this->stub_plugins( array(), $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH ) );
		$themes    = $this->stub_themes();
		$store   ??= new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry();
		$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $providers );
		$lock      = new RuntimeUpdaterLock();
		return array( $this->facade( $plugins, $themes, $store, $registrar, $lock, $providers ), $store, $registrar, $lock );
	}

	/** @return list<array{hook: string, callback: callable, priority: int, acceptedArgs: int}> */
	protected function shutdown_rechecks(): array {
		return array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'] ?? array(), static fn ( array $action ): bool => ( $action['callback'] instanceof \Closure ) && 'shutdown' === $action['hook'] ) );
	}

	protected function run_shutdown_rechecks(): void {
		foreach ( $this->shutdown_rechecks() as $action ) {
			( $action['callback'] )();
		}
	}

	/**
	 * @param callable(string, RepositoryReference, string): RepositoryReleaseCandidateList|null             $list_releases
	 * @param callable(string, RepositoryReference, string, string, string): RepositoryReleaseInspection|null $inspect
	 */
	protected function release_metadata_registry( string $code = 'gh', string $base_url = 'https://github.com/', ?callable $list_releases = null, ?callable $inspect = null, ?callable $target_factory = null, bool|\Throwable $collision = false ): ProviderRegistry {
		$registry = new ProviderRegistry( array( new RuntimeReleaseProvider( $code, $base_url, $list_releases, $inspect, $target_factory, $collision ) ) );
		$registry->seal();
		return $registry;
	}

	protected function metadata_only_registry( string $code = 'gh', string $base_url = 'https://github.com/', int $archive_api_version = 1 ): ProviderRegistry {
		$provider = new class( $code, $base_url, $archive_api_version ) implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
			public function __construct( private string $code, private string $base_url, private int $archive_api_version ) {}
			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( $this->code ), 'Non-release fixture', $this->base_url, 'Owner', archive_api_version: $this->archive_api_version );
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
	protected function recording_world( DeploymentPolicy $policy = DeploymentPolicy::DISABLED, ?Package $package = null, string $provider = 'gh' ): array {
		$package     ??= $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy, provider: $provider );
		$connection    = new InMemoryActivityConnection();
		$activity      = $this->activity_store( $connection );
		[ $registrar ] = $this->native_plugin_registrar( $package, activity: $activity, provider: $provider );
		return array( $registrar, $activity, $connection, $package );
	}

	/**
	 * @param Package|callable(): Package|null  $live
	 * @param \ArrayObject<string, string>|null $installed
	 * @return array{ManagedReleaseTargetRegistrar, RuntimeUpdaterLock, RuntimeUpdaterFacade, RuntimeReleaseStore}
	 */
	protected function native_plugin_registrar( Package $registered, Package|callable|null $live = null, ?ActivityStore $activity = null, ?DeploymentAttemptRepository $attempts = null, ?\ArrayObject $installed = null, string $provider = 'gh', ?RuntimeUpdaterFacade $facade = null ): array {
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
		$facade  ??= new RuntimeUpdaterFacade();
		$store     = self::release_store();
		$registrar = $this->registrar( $plugins, $this->stub_themes(), $store, $lock, $this->release_metadata_registry( $provider, target_factory: self::fixed_target_factory( $facade ) ), activity: $activity, attempts: $attempts );
		$registrar->register();
		return array( $registrar, $lock, $facade, $store );
	}

	/**
	 * @param array<string, Package>|callable|\Throwable $all
	 * @param Package|callable|\Throwable|null           $single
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
	 * @param array<string, Package>|callable|\Throwable $all
	 * @param Package|callable|\Throwable|null           $single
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

	/**
	 * @return array{0: PluginRepository, 1: \Closure(): Package, 2: \Closure(): list<array{0: array<mixed>, 1: DeploymentPolicy}>}
	 */
	protected function policy_updating_plugin_repo( Package $initial, int $source_revision = 3 ): array {
		$state   = new class( $initial ) {
			/** @var list<array{0: array<mixed>, 1: DeploymentPolicy}> */
			public array $saves = array();
			public function __construct( public Package $package ) {}
		};
		$plugins = $this->stub_plugins(
			single: static fn (): Package => $state->package
		);
		$plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback(
			function ( array $snapshots, DeploymentPolicy $policy ) use ( $state, $source_revision ): array {
				$state->saves[] = array( $snapshots, $policy );
				$state->package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy, source_revision: $source_revision );
				return array(
					'selected'  => count( $snapshots ),
					'changed'   => 1,
					'unchanged' => 0,
				);
			}
		);
		return array(
			$plugins,
			static fn (): Package => $state->package,
			static fn (): array => $state->saves,
		);
	}

	protected function runtime_plugin_facade( Package $package, ?ProviderRegistry $providers = null, ?RuntimeReleaseStore $store = null, ?callable $public_lookup_profile = null, ?ManagedReleaseSourceBridge $release_bridge = null ): NativeReleaseTrackingFacade {
		return $this->build_facade( $this->stub_plugins( single: $package ), $this->stub_themes(), $store, $providers, public_lookup_profile: $public_lookup_profile, release_bridge: $release_bridge );
	}

	protected function build_facade( PluginRepository $plugins, ?ThemeRepository $themes = null, ?ManagedReleaseStore $store = null, ?ProviderRegistry $providers = null, ?RuntimeUpdaterLock $lock = null, ?ManagedReleaseTargetRegistrar $registrar = null, ?string $maintenance_path = null, ?callable $public_lookup_profile = null, ?ManagedReleaseSourceBridge $release_bridge = null ): NativeReleaseTrackingFacade {
		$themes    ??= $this->stub_themes();
		$store     ??= new RuntimeReleaseStore();
		$providers ??= $this->release_metadata_registry();
		$lock      ??= new RuntimeUpdaterLock();
		$registrar ??= $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$args        = array( $plugins, $themes, $store, $registrar, $lock, $providers );
		foreach ( array(
			'public_lookup_profile' => $public_lookup_profile,
			'maintenance_path'      => $maintenance_path,
			'release_bridge'        => $release_bridge,
		) as $key => $value ) {
			if ( null !== $value ) {
				$args[ $key ] = $value;
			}
		}
		return $this->facade( ...$args );
	}

	/**
	 * @param (callable(): void)|null $on_list
	 * @param (callable(): void)|null $on_inspect
	 */
	protected function single_release_registry( string $slug = 'example', string $header_file = 'example.php', string $release_id = 'rel-1', string $version = '1.5.0', ?string $asset_name = null, ?callable $on_list = null, ?callable $on_inspect = null ): ProviderRegistry {
		$tag   = 'v' . $version;
		$asset = $asset_name ?? ( $slug . '-' . $version . '.zip' );
		return $this->release_metadata_registry(
			list_releases: static function () use ( $release_id, $tag, $version, $asset, $on_list ): RepositoryReleaseCandidateList {
				if ( null !== $on_list ) {
					$on_list();
				}
				return self::candidate_list( self::candidate( $release_id, $tag, $version, '2026-12-01T00:00:00Z', array( $asset ) ) );
			},
			inspect: static function () use ( $release_id, $tag, $version, $slug, $header_file, $on_inspect ): RepositoryReleaseInspection {
				if ( null !== $on_inspect ) {
					$on_inspect();
				}
				return self::inspection( $release_id, $tag, $version, $slug, $header_file );
			}
		);
	}

	/** @return array{DeploymentAttemptRepository, \Closure(bool): void} */
	protected function unresolved_attempts( Package $package, string $id = '7', string $correlation_char = 'a', ?string $installed_identifier = self::NATIVE_PLUGIN ): array {
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$attempt_row                                 = (object) array(
			'id'                      => $id,
			'correlation_id'          => str_repeat( $correlation_char, 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => '1',
			'provider'                => 'gh',
			'provider_repository_id'  => '123456789',
			'requested_ref'           => 'main',
			'state'                   => 'queued',
			'request_json'            => ( new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, null, $installed_identifier, (string) AdoptionIdentity::of( $package ) ) )->to_json(),
			'created_at'              => '2026-11-29 12:00:00',
		);
		$database                                    = new SelectionContextDatabase();
		$database->attempt_rows                      = array( $attempt_row );
		return array(
			new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) ),
			static function ( bool $active ) use ( $database, $attempt_row ): void {
				$database->attempt_rows = $active ? array( $attempt_row ) : array();
			},
		);
	}

	protected static function release_config( string $root = 'example', string $file = 'example.php', string $channel = 'stable' ): ManagedReleaseConfiguration {
		return new ManagedReleaseConfiguration( $root, $file, $channel );
	}

	protected static function release_store( string $type = 'plugin', string $identifier = self::NATIVE_PLUGIN, string $slug = 'example', string $main_file = 'example.php', string $channel = 'stable' ): RuntimeReleaseStore {
		return new RuntimeReleaseStore( array( $type . "\0" . $identifier => self::release_config( $slug, $main_file, $channel ) ) );
	}

	/** @return array{action: string, type: string, plugin: string} */
	protected static function plugin_update_extra( string $plugin = self::NATIVE_PLUGIN ): array {
		return array(
			'action' => 'update',
			'type'   => 'plugin',
			'plugin' => $plugin,
		);
	}

	/** @param array<string, mixed> $extra */
	protected static function bulk_upgrader( int|string $count, ?int $current = 1, array $extra = array() ): \stdClass {
		return (object) array_replace(
			array(
				'bulk'           => true,
				'update_count'   => $count,
				'update_current' => $current,
			),
			$extra
		);
	}

	/**
	 * @param list<string> $response
	 * @param list<string> $no_update
	 */
	protected static function filter_offers( ManagedReleaseTargetRegistrar $registrar, array $response, array $no_update = array(), string $type = 'plugin' ): \stdClass {
		$map    = static fn ( array $keys ): array => array_combine( $keys, array_map( static fn (): \stdClass => new \stdClass(), $keys ) );
		$offers = (object) ( array() === $no_update ? array( 'response' => $map( $response ) ) : array(
			'response'  => $map( $response ),
			'no_update' => $map( $no_update ),
		) );
		return 'plugin' === $type ? $registrar->suppress_unauthorized_plugin_offers( $offers ) : $registrar->suppress_unauthorized_theme_offers( $offers );
	}

	protected static function candidate_list( RepositoryReleaseCandidate ...$candidates ): RepositoryReleaseCandidateList {
		return new RepositoryReleaseCandidateList( array_values( $candidates ) );
	}

	/** @param list<string> $assets */
	protected static function candidate( string $id = '101', string $tag = 'v2.0.0', string $version = '2.0.0', string $published_at = '2026-08-17T12:00:00Z', array $assets = array( 'example.zip' ), bool $prerelease = false ): RepositoryReleaseCandidate {
		return new RepositoryReleaseCandidate( $id, $tag, $version, $prerelease, $published_at, $assets );
	}

	protected static function inspection( string $release_id = '101', string $tag = 'v2.0.0', string $version = '2.0.0', string $package_root = 'example', string $main_file = 'example.php', string $artifact_identity = '', string $artifact_sha256 = '' ): RepositoryReleaseInspection {
		return new RepositoryReleaseInspection( $release_id, $tag, $version, str_repeat( 'a', 40 ), $package_root, $main_file, 'v2:' . str_repeat( 'b', 64 ), $artifact_identity, $artifact_sha256 );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	protected static function scoped_report( string $status = 'succeeded', string $reason = 'update_available', array $overrides = array() ): array {
		return array_replace(
			array(
				'status'                    => $status,
				'reason'                    => $reason,
				'policy'                    => 'manual',
				'relationship'              => null,
				'installed_version'         => '1.0.0',
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'offered'                   => false,
			),
			$overrides
		);
	}

	/** @return \Closure(mixed ...): object */
	protected static function fixed_target_factory( object $target ): \Closure {
		return static function ( mixed ...$options ) use ( $target ): object {
			unset( $options );
			return $target;
		};
	}

	/**
	 * @return array{0: \Closure(mixed ...): object, 1: \ArrayObject<int, array<int|string, mixed>>}
	 */
	protected static function recording_target_factory(): array {
		/** @var \ArrayObject<int, array<int|string, mixed>> $targets */
		$targets = new \ArrayObject();
		return array(
			static function ( mixed ...$options ) use ( $targets ): object {
				$targets[] = $options;
				return new RuntimeUpdaterFacade();
			},
			$targets,
		);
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

	/** @param array<string, mixed> $overrides */
	protected static function emit_observed_check( ManagedReleaseTargetRegistrar $registrar, string $status, string $reason, string $check_id = '', ?string $relationship = null, ?string $candidate_version = null, bool $rate_limited = false, array $overrides = array() ): void {
		static $sequence = 0;
		$id              = '' !== $check_id ? $check_id : str_pad( dechex( ++$sequence ), 32, '0', STR_PAD_LEFT );
		self::record_native_check(
			$registrar,
			$id,
			array_replace(
				array(
					'status'            => $status,
					'reason'            => $reason,
					'relationship'      => $relationship,
					'candidate_version' => $candidate_version,
					'fault'             => $rate_limited ? array(
						'reason'      => 'rate_limited',
						'retry_after' => null,
						'http_status' => 429,
					) : null,
				),
				$overrides
			)
		);
	}

	protected static function assert_refused( ReleaseTrackingResult $result, string $code, string $message = '' ): void {
		self::assertSame( array( false, $code ), array( $result->successful(), $result->code() ), $message );
	}

	protected static function assert_preflight( ?ReleaseTrackingPreflight $preflight, string $code, string $reason, string $message = '' ): void {
		self::assertNotNull( $preflight, $message );
		self::assertSame( array( $code, $reason ), array( $preflight->code(), $preflight->reason_code() ), $message );
	}

	protected static function assert_wp_error_code( mixed $actual, string $expected_code, ?string $expected_message = null, string $message = '' ): void {
		self::assertInstanceOf( \WP_Error::class, $actual, $message );
		self::assertSame( $expected_code, $actual->get_error_code(), $message );
		if ( null !== $expected_message ) {
			self::assertSame( $expected_message, $actual->get_error_message(), $message );
		}
	}

	protected function assert_native_authority_error( mixed $result ): void {
		self::assert_wp_error_code( $result, 'ran_booster_native_update_authority_changed' );
	}

	/** @param array<string, mixed> $extra */
	protected static function download_native( ManagedReleaseTargetRegistrar $registrar, ?object $upgrader = null, array $extra = self::NATIVE_EXTRA ): mixed {
		return $registrar->authorize_native_download( false, 'package.zip', $upgrader ?? new \stdClass(), $extra );
	}

	/** @param array<string, mixed> $extra */
	protected static function admit_and_fence( ManagedReleaseTargetRegistrar $registrar, ?object $upgrader = null, array $extra = self::NATIVE_EXTRA ): void {
		self::assertSame( array( false, false ), array( self::download_native( $registrar, $upgrader, $extra ), $registrar->fence_native_mutation( false, $extra ) ) );
	}

	/** @param array<string, mixed> $extra */
	protected function assert_native_fenced( ManagedReleaseTargetRegistrar $registrar, array $extra = self::NATIVE_EXTRA ): void {
		$this->assert_native_authority_error( self::download_native( $registrar, null, $extra ) );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, $extra ) );
	}

	protected static function offer_release( RuntimeUpdaterFacade $facade, string $version = '2.0.0', ?string $tag = null, ?string $header_version = null ): void {
		$facade->replace_diagnostics(
			array(
				'candidate_validation' => array(
					'code'                   => 'release_identity_verified',
					'release_tag'            => $tag ?? ( 'v' . $version ),
					'release_version'        => $version,
					'package_header_version' => $header_version ?? $version,
				),
			)
		);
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
				return is_array( $arguments ) ? array_values( array_filter( ( $this->rows )(), static fn ( \stdClass $row ): bool => array( $row->provider, $row->provider_repository_id ) === array( $arguments[1], $arguments[2] ) ) ) : array();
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
