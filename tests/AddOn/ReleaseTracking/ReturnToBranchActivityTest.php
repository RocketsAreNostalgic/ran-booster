<?php
/**
 * Focused ActivityStore and announcement tests for Releases-to-Branch execution (#2123).
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ReleaseTracking;

require_once __DIR__ . '/../../Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/../../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../../Activity/InMemoryActivityConnection.php';
require_once __DIR__ . '/../../Deployment/AdmittedBranchHostAdapterWordPressFunctions.php';
require_once __DIR__ . '/../../Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../../Deployment/DeploymentWorkerPhpFunctions.php';
require_once __DIR__ . '/../../Storage/StorageTestEnvironment.php';
require_once __DIR__ . '/../../RepositoryProvider/Support/RepositoryResolverWordPressFunctions.php';
require_once __DIR__ . '/../../RepositoryProvider/AuthenticatedPreparedArchiveWordPressFunctions.php';
require_once __DIR__ . '/../../Deployment/DeploymentCoordinatorWordPressFunctions.php';
require_once __DIR__ . '/../../WordPress/RuntimeReleaseStore.php';
require_once __DIR__ . '/../../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../../Support/PackageInstalledActionRecorder.php';
require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingMutationService;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingReadService;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive as ProviderPreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Tests\WordPress\RuntimeReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use ZipArchive;

final class ReturnToBranchActivityTest extends TestCase {
	private const COMMIT = 'abcdef1234567890abcdef1234567890abcdef12';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private RepositorySourceGuard $source_guard;
	private InMemoryActivityConnection $activity_connection;
	private ActivityStore $activity;
	private string $temp_root;
	private int $random_byte               = 1;
	private string $live_installed_version = '1.0.0';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$this->temp_root = sys_get_temp_dir() . '/ran-booster-ret-act-' . bin2hex( random_bytes( 6 ) );
		foreach ( array( $this->temp_root, ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_CONTENT_DIR . '/themes', WP_PLUGIN_DIR, get_theme_root() ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test directory.
				mkdir( $dir, 0700, true );
			}
		}
		if ( ! file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated test WP stub.
			file_put_contents( ABSPATH . 'wp-admin/includes/file.php', "<?php\n" );
		}
		$zip_path = $this->temp_root . '/plugin.zip';
		$zip      = new ZipArchive();
		self::assertTrue( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$zip->addFromString( 'owner-example-abc1234/example.php', "<?php\n/**\n * Plugin Name: Example\n * Version: 1.3.0\n */\n" );
		$zip->close();

		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test assigns lock database double.
		$GLOBALS['wpdb'] = $this->database;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test resets hook stack.
		$GLOBALS['wp_current_filter']                            = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_admitted_temp_root']               = $this->temp_root;
		$GLOBALS['ran_booster_admitted_filesystem_method']       = 'direct';
		$GLOBALS['ran_booster_admitted_http_calls']              = array();
		$GLOBALS['ran_booster_admitted_http_guards']             = array();
		$GLOBALS['ran_booster_admitted_http_responses']          = array( 200 );
		$GLOBALS['ran_booster_admitted_download_fixture']        = $zip_path;
		$GLOBALS['ran_booster_admitted_disk_free_space']         = array();
		$GLOBALS['ran_booster_storage_test_options']             = array();
		$GLOBALS['ran_booster_operation_test_options']           = array();
		$GLOBALS['ran_booster_authenticated_archive_hooks']      = array();
		$GLOBALS['ran_booster_activity_options']                 = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_activity_fired']                   = array();
		$GLOBALS['ran_booster_activity_listeners']               = array();
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		Recorder::reset();

		$this->attempts               = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-11-29 12:00:00 UTC' ),
			fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ),
			$this->createStub( Database::class )
		);
		$this->source_guard           = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
		$this->activity_connection    = new InMemoryActivityConnection();
		$this->activity               = new ActivityStore( $this->activity_connection, 'wp_ran_booster_activity' );
		$this->live_installed_version = '1.0.0';
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$this->remove_tree( $this->temp_root );
		unset( $GLOBALS['wpdb'], $GLOBALS['ran_booster_admitted_temp_root'], $GLOBALS['ran_booster_admitted_download_fixture'], $GLOBALS['ran_booster_admitted_http_responses'], $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_fired'], $GLOBALS['ran_booster_activity_listeners'] );
		Recorder::reset();
	}

	/** @return iterable<string, array{string, string, string, string, string, string}> */
	public static function outcome_cases(): iterable {
		yield 'completed' => array( 'completed', 'branch_restored', 'succeeded', 'branch_restored', 'succeeded', 'branch_restored' );
		yield 'refused source_changed' => array( 'source_changed', 'source_changed', 'rejected', 'branch_switch_refused', 'rejected', 'branch_switch_refused' );
		yield 'refused downgrade_blocked' => array( 'downgrade_blocked', DeploymentOutcome::CODE_DOWNGRADE_BLOCKED, 'rejected', 'branch_switch_refused', 'rejected', 'branch_switch_refused' );
		yield 'refused policy_disabled' => array( 'policy_disabled', 'policy_disabled', 'rejected', 'branch_switch_refused', 'rejected', 'branch_switch_refused' );
		yield 'refused lock_unavailable' => array( 'lock_unavailable', DeploymentOutcome::CODE_LOCK_UNAVAILABLE, 'rejected', 'branch_switch_refused', 'rejected', 'branch_switch_refused' );
		yield 'failed upgrader_failed' => array( 'upgrader_failed', 'wordpress_failed', 'failed', DeploymentOutcome::CODE_UPGRADER_FAILED, 'failed', DeploymentOutcome::CODE_UPGRADER_FAILED );
		yield 'failed provider_unavailable' => array( 'provider_unavailable', DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, 'failed', 'branch_switch_failed', 'failed', 'branch_switch_failed' );
		yield 'unconfirmed needs_attention' => array( 'unconfirmed', 'management_state_uncertain', 'incomplete', '', 'needs_attention', 'branch_switch.unconfirmed' );
	}

	#[DataProvider( 'outcome_cases' )]
	public function test_return_outcomes_record_activity_and_fire_hook_after_lock_release(
		string $scenario,
		string $result_code,
		string $row_status,
		string $row_reason,
		string $hook_status,
		string $hook_reason
	): void {
		$policy   = 'policy_disabled' === $scenario ? DeploymentPolicy::DISABLED : DeploymentPolicy::MANUAL;
		$package  = $this->package( $policy );
		$store    = new RuntimeReleaseStore();
		$lock     = new WordPressUpdaterLock();
		$provider = $this->archive_provider( 'provider_unavailable' === $scenario );
		$executor = $this->executor( 'upgrader_failed' === $scenario );
		if ( 'lock_unavailable' === $scenario ) {
			$lock->acquire( 'other_operation' );
		}
		if ( 'unconfirmed' === $scenario ) {
			$store->transition_failure = new RuntimeException( 'transition storage failure' );
		}

		$timeline  = array();
		$announced = array();
		Recorder::listen(
			function () use ( &$timeline ): void {
				$timeline[] = array( 'installed_action', count( $this->activity_connection->rows ) );
			}
		);
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $lock, &$announced, &$timeline ): void {
			$timeline[]  = array( 'activity_hook', $record['status'] );
			$announced[] = array(
				'record'    => $record,
				'lock_held' => null !== $lock->current_token(),
			);
		};

		$result = $this->mutations( $package, $provider, $store, $executor, $lock )
			->execute_return( 'plugin', 'example/example.php', 'source_changed' === $scenario ? 99 : 1, $package, $this->confirmed( 'downgrade_blocked' === $scenario ? '0.9.0' : '1.3.0' ), 42 );

		self::assertSame( 'completed' === $scenario, $result->successful() );
		self::assertSame( $result_code, $result->code() );
		self::assertCount( 1, $this->activity_connection->rows );
		$row = $this->activity_connection->rows[0];
		self::assertSame( 'package.switch_to_branch', $row['operation'] );
		self::assertSame( $row_status, $row['status'] );
		self::assertSame( $row_reason, $row['reason'] );
		self::assertSame( 42, $row['actor'] );
		if ( 'unconfirmed' === $scenario ) {
			self::assertSame( 'branch_switch.unconfirmed', $row['stage'] );
			self::assertSame( 'Switch to branch could not be confirmed.', $row['message'] );
		}

		self::assertCount( 1, $announced );
		self::assertSame( 'lock_unavailable' === $scenario, $announced[0]['lock_held'] );
		self::assertSame( 'package.switch_to_branch', $announced[0]['record']['operation'] );
		self::assertSame( $hook_status, $announced[0]['record']['status'] );
		self::assertSame( $hook_reason, $announced[0]['record']['reason'] );
		if ( 'completed' === $scenario ) {
			// Activity row is persisted before PackageInstalledAction fires; ran_booster_activity_recorded runs after.
			self::assertSame( array( array( 'installed_action', 1 ), array( 'activity_hook', 'succeeded' ) ), $timeline );
		}
	}

	public function test_activity_storage_failure_never_alters_return_to_branch_result(): void {
		$this->activity_connection->fail_insert = true;
		$package                                = $this->package();
		$result                                 = $this->mutations( $package, $this->archive_provider( false ), new RuntimeReleaseStore(), $this->executor( false ), new WordPressUpdaterLock() )
			->execute_return( 'plugin', 'example/example.php', 1, $package, $this->confirmed(), 42 );
		self::assertTrue( $result->successful() );
		self::assertSame( 'branch_restored', $result->code() );
		self::assertSame( array(), $this->activity_connection->rows );
	}

	/** @return array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool} */
	private function confirmed( string $branch_version = '1.3.0' ): array {
		return array(
			'branch'            => 'develop',
			'commit'            => self::COMMIT,
			'branch_version'    => $branch_version,
			'installed_version' => '1.0.0',
			'allow_older'       => false,
		);
	}

	private function mutations( Package $package, RepositoryProvider $provider, RuntimeReleaseStore $store, WordPressCorePackageExecutor $executor, WordPressUpdaterLock $lock ): ReleaseTrackingMutationService {
		$this->live_installed_version = $package->get_version();
		$plugins                      = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'installed_plugin_from_file' )->willReturnCallback(
			function () use ( $package ): Package {
				$live = $this->createStub( \RAN\Plugin::class );
				$live->method( 'get_identifier' )->willReturn( $package->get_identifier() );
				$live->method( 'get_slug' )->willReturn( $package->get_slug() );
				$live->method( 'get_version' )->willReturn( $this->live_installed_version );
				return $live;
			}
		);
		$themes   = $this->createStub( ThemeRepository::class );
		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();
		$registrar = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $registry, attempts: $this->attempts, source_guard: $this->source_guard );
		$reader    = new ReleaseTrackingReadService( $plugins, $themes, $store, $registrar, $lock, $registry, $this->source_guard, $this->temp_root . '/.maintenance' );

		return new ReleaseTrackingMutationService( $plugins, $themes, $store, $registrar, $lock, $registry, $executor, $reader, invalidate_native: static function (): void {}, maintenance_path: $this->temp_root . '/.maintenance', activity: $this->activity );
	}

	private function executor( bool $fail_upgrader ): WordPressCorePackageExecutor {
		$on_version = function ( PreparedPackageArtifact $artifact ): void {
			$version = $artifact->get_expected_version();
			if ( '' !== $version ) {
				$this->live_installed_version = $version;
			}
		};
		return new class( $fail_upgrader, $on_version ) extends WordPressCorePackageExecutor {
			/** @var \Closure(PreparedPackageArtifact):void */
			private \Closure $on_version;
			public function __construct( private bool $fail_upgrader, callable $on_version ) {
				parent::__construct();
				$this->on_version = \Closure::fromCallable( $on_version );
			}
			public function preflight( \RAN\WPBranchUpdater\V1\Runtime\BranchTarget $target, PreparedPackageArtifact $artifact ): void {
				unset( $target, $artifact );
			}
			public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
				unset( $package_slug, $subdirectory, $plugin_file );
				if ( $this->fail_upgrader ) {
					return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED );
				}
				( $this->on_version )( $artifact );
				return CorePackageExecutionResult::succeeded();
			}
		};
	}

	private function archive_provider( bool $fail ): RepositoryProvider {
		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 ) );
		$provider->method( 'resolve_repository' )->willReturn( new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/example', 'example', '123456789', false, 'main', null ) );
		$provider->method( 'prepare_archive' )->willReturnCallback(
			function ( ArchiveRequest $request ) use ( $fail ): ProviderPreparedArchive {
				if ( $fail ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
				}
				$archive = $this->createStub( ProviderPreparedArchive::class );
				$archive->method( 'get_url' )->willReturn( 'https://api.github.com/repos/owner/example/zipball/' . rawurlencode( $request->ref ) );
				$archive->method( 'get_resolved_ref' )->willReturn( self::COMMIT );
				return $archive;
			}
		);
		return $provider;
	}

	private function package( DeploymentPolicy $policy = DeploymentPolicy::MANUAL ): Package {
		$package = $this->createStub( \RAN\Plugin::class );
		$methods = array(
			'get_adoption_token'         => 'gh:123456789:11111111-1111-4111-8111-111111111111',
			'get_identifier'             => 'example/example.php',
			'get_slug'                   => 'example',
			'get_deployment_policy'      => $policy,
			'get_source'                 => PackageSource::RELEASE_ASSET,
			'get_source_revision'        => 1,
			'get_provider_code'          => 'gh',
			'get_branch'                 => 'main',
			'get_repository'             => new ManagedRepository( 'gh', 'owner/example', '123456789', 'main', false, '' ),
			'get_provider_repository_id' => '123456789',
			'get_credential_id'          => '',
			'get_private'                => false,
			'get_version'                => '1.0.0',
			'get_subdirectory'           => null,
		);
		foreach ( $methods as $method => $value ) {
			$package->method( $method )->willReturn( $value );
		}
		return $package;
	}

	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			if ( file_exists( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
				unlink( $path );
			}
			return;
		}
		$entries = scandir( $path );
		foreach ( is_array( $entries ) ? array_diff( $entries, array( '.', '..' ) ) : array() as $entry ) {
			$this->remove_tree( $path . '/' . $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
		rmdir( $path );
	}
}
