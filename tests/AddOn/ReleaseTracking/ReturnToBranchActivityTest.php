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
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Tests\WordPress\RuntimeReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use ZipArchive;

final class ReturnToBranchActivityTest extends TestCase {
	private const COMMIT_A = 'abcdef1234567890abcdef1234567890abcdef12';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private RepositorySourceGuard $source_guard;
	private InMemoryActivityConnection $activity_connection;
	private ActivityStore $activity;
	private string $temp_root;
	/** @var list<string> */
	private array $fixtures                = array();
	private int $random_byte               = 1;
	private string $live_installed_version = '1.0.0';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$this->temp_root = sys_get_temp_dir() . '/ran-booster-return-activity-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test directory.
		mkdir( $this->temp_root, 0700, true );
		foreach ( array( ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_CONTENT_DIR . '/themes', WP_PLUGIN_DIR, get_theme_root() ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test WP directory.
				mkdir( $dir, 0700, true );
			}
		}
		if ( ! file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated test WP stub.
			file_put_contents( ABSPATH . 'wp-admin/includes/file.php', "<?php\n" );
		}

		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_admitted_temp_root']               = $this->temp_root;
		$GLOBALS['ran_booster_admitted_filesystem_method']       = 'direct';
		$GLOBALS['ran_booster_admitted_http_calls']              = array();
		$GLOBALS['ran_booster_admitted_http_guards']             = array();
		$GLOBALS['ran_booster_admitted_http_responses']          = array();
		$GLOBALS['ran_booster_admitted_download_fixture']        = null;
		$GLOBALS['ran_booster_admitted_disk_free_space']         = array();
		$GLOBALS['ran_booster_storage_test_options']             = array();
		$GLOBALS['ran_booster_operation_test_options']           = array();
		$GLOBALS['ran_booster_authenticated_archive_hooks']      = array();
		$GLOBALS['ran_booster_activity_options']                 = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_activity_fired']                   = array();
		$GLOBALS['ran_booster_activity_listeners']               = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test resets hook stack between cases.
		$GLOBALS['wp_current_filter'] = array();
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		Recorder::reset();

		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test assigns updater lock database double.
		$GLOBALS['wpdb']              = $this->database;
		$this->attempts               = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-11-29 12:00:00 UTC' ),
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->createStub( Database::class )
		);
		$this->source_guard           = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
		$this->activity_connection    = new InMemoryActivityConnection();
		$this->activity               = new ActivityStore( $this->activity_connection, 'wp_ran_booster_activity' );
		$this->live_installed_version = '1.0.0';
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		foreach ( $this->fixtures as $path ) {
			if ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
				unlink( $path );
			}
		}
		$this->fixtures = array();
		$this->remove_tree( $this->temp_root );
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['ran_booster_admitted_temp_root'],
			$GLOBALS['ran_booster_admitted_download_fixture'],
			$GLOBALS['ran_booster_admitted_http_responses'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_activity_fired'],
			$GLOBALS['ran_booster_activity_listeners']
		);
		Recorder::reset();
	}

	public function test_completed_return_records_switch_to_branch_activity_and_fires_hook_after_lock_release(): void {
		$GLOBALS['ran_booster_admitted_download_fixture'] = $this->plugin_zip( 'example', 'example.php', '1.3.0' );
		$GLOBALS['ran_booster_admitted_http_responses']   = array( 200 );

		$package   = $this->package( 'plugin', 'example/example.php', 'example', '1.0.0' );
		$lock      = new WordPressUpdaterLock();
		$mutations = $this->build_mutations( $package, $this->archive_provider(), new RuntimeReleaseStore(), $this->succeeding_executor(), $lock );

		$announced = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $lock, &$announced ): void {
			$announced[] = array(
				'record'    => $record,
				'lock_held' => null !== $lock->current_token(),
			);
		};

		$result = $mutations->execute_return( 'plugin', 'example/example.php', 1, $package, $this->confirmed( '1.3.0', '1.0.0' ), 42 );

		self::assertTrue( $result->successful(), $result->code() );
		self::assertSame( 'branch_restored', $result->code() );
		self::assertCount( 1, $this->activity_connection->rows );
		self::assertSame( 'package.switch_to_branch', $this->activity_connection->rows[0]['operation'] );
		self::assertSame( 'succeeded', $this->activity_connection->rows[0]['status'] );
		self::assertSame( 'branch_restored', $this->activity_connection->rows[0]['reason'] );
		self::assertSame( 'gh', $this->activity_connection->rows[0]['provider'] );
		self::assertSame( 'plugin', $this->activity_connection->rows[0]['subject_type'] );
		self::assertSame( 'example/example.php', $this->activity_connection->rows[0]['subject_identity'] );
		self::assertSame( 42, $this->activity_connection->rows[0]['actor'] );

		self::assertCount( 1, $announced );
		self::assertFalse( $announced[0]['lock_held'], 'ran_booster_activity_recorded must fire only after the updater lock is released.' );
		self::assertSame( 'package.switch_to_branch', $announced[0]['record']['operation'] );
		self::assertSame( 'succeeded', $announced[0]['record']['status'] );
		self::assertSame( 'branch_restored', $announced[0]['record']['reason'] );
		self::assertSame( 42, $announced[0]['record']['actor'] );
	}

	public function test_refused_returns_record_rejected_activity_for_preflight_and_lock_refusals(): void {
		$announced = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$announced ): void {
			$announced[] = $record;
		};

		// 1. Preflight source_changed refusal (revision mismatch).
		$package   = $this->package( 'plugin', 'example/example.php', 'example', '1.0.0' );
		$mutations = $this->build_mutations( $package, $this->archive_provider(), new RuntimeReleaseStore(), $this->succeeding_executor() );
		$stale     = $mutations->execute_return( 'plugin', 'example/example.php', 99, $package, $this->confirmed( '1.3.0', '1.0.0' ), 7 );
		self::assertFalse( $stale->successful() );
		self::assertSame( 'source_changed', $stale->code() );

		// 2. Preflight downgrade_blocked refusal.
		$downgrade = $mutations->execute_return( 'plugin', 'example/example.php', 1, $package, $this->confirmed( '0.9.0', '1.0.0', false ), 8 );
		self::assertFalse( $downgrade->successful() );
		self::assertSame( DeploymentOutcome::CODE_DOWNGRADE_BLOCKED, $downgrade->code() );

		// 3. Preflight policy_disabled refusal.
		$disabled_package   = $this->package( 'plugin', 'example/example.php', 'example', '1.0.0', policy: DeploymentPolicy::DISABLED );
		$disabled_mutations = $this->build_mutations( $disabled_package, $this->archive_provider(), new RuntimeReleaseStore(), $this->succeeding_executor() );
		$policy_refused     = $disabled_mutations->execute_return( 'plugin', 'example/example.php', 1, $disabled_package, $this->confirmed( '1.3.0', '1.0.0' ), 9 );
		self::assertFalse( $policy_refused->successful() );
		self::assertSame( 'policy_disabled', $policy_refused->code() );

		// 4. In-lock lock_unavailable refusal.
		$lock = new WordPressUpdaterLock();
		$lock->acquire( 'other_operation' );
		$locked_mutations = $this->build_mutations( $package, $this->archive_provider(), new RuntimeReleaseStore(), $this->succeeding_executor(), $lock );
		$lock_refused     = $locked_mutations->execute_return( 'plugin', 'example/example.php', 1, $package, $this->confirmed( '1.3.0', '1.0.0' ), 10 );
		self::assertFalse( $lock_refused->successful() );
		self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $lock_refused->code() );

		self::assertCount( 4, $this->activity_connection->rows );
		self::assertCount( 4, $announced );
		foreach ( $this->activity_connection->rows as $index => $row ) {
			self::assertSame( 'package.switch_to_branch', $row['operation'] );
			self::assertSame( 'rejected', $row['status'] );
			self::assertSame( 'branch_switch_refused', $row['reason'] );
			self::assertSame( 7 + $index, $row['actor'] );
			self::assertSame( 'package.switch_to_branch', $announced[ $index ]['operation'] );
			self::assertSame( 'rejected', $announced[ $index ]['status'] );
			self::assertSame( 'branch_switch_refused', $announced[ $index ]['reason'] );
		}
	}

	public function test_failed_returns_record_failed_activity_for_upgrader_and_provider_failures(): void {
		$announced = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$announced ): void {
			$announced[] = $record;
		};

		// 1. WordPress upgrader failure -> reason upgrader_failed.
		$GLOBALS['ran_booster_admitted_download_fixture'] = $this->plugin_zip( 'example', 'example.php', '1.3.0' );
		$GLOBALS['ran_booster_admitted_http_responses']   = array( 200 );
		$package       = $this->package( 'plugin', 'example/example.php', 'example', '1.0.0' );
		$failing_exec  = new class() extends WordPressCorePackageExecutor {
			public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
				unset( $artifact, $package_slug, $subdirectory, $plugin_file );
				return CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
			}
		};
		$upgrader_fail = $this->build_mutations( $package, $this->archive_provider(), new RuntimeReleaseStore(), $failing_exec )
			->execute_return( 'plugin', 'example/example.php', 1, $package, $this->confirmed( '1.3.0', '1.0.0' ), 11 );
		self::assertFalse( $upgrader_fail->successful() );
		self::assertSame( 'wordpress_failed', $upgrader_fail->code() );

		// 2. Provider archive failure -> reason branch_switch_failed.
		$failing_provider = $this->archive_provider(
			on_prepare: static function (): void {
				throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
			}
		);
		$provider_fail    = $this->build_mutations( $package, $failing_provider, new RuntimeReleaseStore(), $this->succeeding_executor() )
			->execute_return( 'plugin', 'example/example.php', 1, $package, $this->confirmed( '1.3.0', '1.0.0' ), 12 );
		self::assertFalse( $provider_fail->successful() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, $provider_fail->code() );

		self::assertCount( 2, $this->activity_connection->rows );
		self::assertCount( 2, $announced );
		self::assertSame( 'package.switch_to_branch', $this->activity_connection->rows[0]['operation'] );
		self::assertSame( 'failed', $this->activity_connection->rows[0]['status'] );
		self::assertSame( DeploymentOutcome::CODE_UPGRADER_FAILED, $this->activity_connection->rows[0]['reason'] );
		self::assertSame( 'failed', $announced[0]['status'] );
		self::assertSame( DeploymentOutcome::CODE_UPGRADER_FAILED, $announced[0]['reason'] );

		self::assertSame( 'package.switch_to_branch', $this->activity_connection->rows[1]['operation'] );
		self::assertSame( 'failed', $this->activity_connection->rows[1]['status'] );
		self::assertSame( 'branch_switch_failed', $this->activity_connection->rows[1]['reason'] );
		self::assertSame( 'failed', $announced[1]['status'] );
		self::assertSame( 'branch_switch_failed', $announced[1]['reason'] );
	}

	public function test_unconfirmed_return_records_needs_attention_and_renders_incident_in_activity_view(): void {
		$GLOBALS['ran_booster_admitted_download_fixture'] = $this->plugin_zip( 'example', 'example.php', '1.3.0' );
		$GLOBALS['ran_booster_admitted_http_responses']   = array( 200 );

		$announced = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$announced ): void {
			$announced[] = $record;
		};

		$store                     = new RuntimeReleaseStore();
		$store->transition_failure = new RuntimeException( 'transition storage failure' );
		$package                   = $this->package( 'plugin', 'example/example.php', 'example', '1.0.0' );
		$mutations                 = $this->build_mutations( $package, $this->archive_provider(), $store, $this->succeeding_executor() );

		$result = $mutations->execute_return( 'plugin', 'example/example.php', 1, $package, $this->confirmed( '1.3.0', '1.0.0' ), 21 );

		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertCount( 1, $this->activity_connection->rows );
		self::assertSame( 'package.switch_to_branch', $this->activity_connection->rows[0]['operation'] );
		self::assertSame( 'incomplete', $this->activity_connection->rows[0]['status'] );
		self::assertSame( 'branch_switch.unconfirmed', $this->activity_connection->rows[0]['stage'] );
		self::assertSame( 'Switch to branch could not be confirmed.', $this->activity_connection->rows[0]['message'] );

		self::assertCount( 1, $announced );
		self::assertSame( 'package.switch_to_branch', $announced[0]['operation'] );
		self::assertSame( 'needs_attention', $announced[0]['status'] );
		self::assertSame( 'branch_switch.unconfirmed', $announced[0]['reason'] );

		// Render Activity table row for both completed and unconfirmed package.switch_to_branch records.
		$deployment_activity     = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 1,
					'created_at'         => '2026-11-29 12:00:00',
					'package_type'       => 'plugin',
					'package_slug'       => 'example',
					'subject_identity'   => 'example/example.php',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'operation'          => 'package.switch_to_branch',
					'state'              => 'succeeded',
					'reason'             => 'branch_restored',
					'message'            => 'Switched package to branch.',
					'provenance'         => 'core',
					'correlation'        => str_repeat( 'a', 32 ),
					'completed_at'       => '2026-11-29 12:00:01',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 2,
					'created_at'         => '2026-11-29 12:01:00',
					'package_type'       => 'plugin',
					'package_slug'       => 'example',
					'subject_identity'   => 'example/example.php',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'operation'          => 'package.switch_to_branch',
					'state'              => 'incomplete',
					'stage'              => 'branch_switch.unconfirmed',
					'reason'             => '',
					'message'            => 'Switch to branch could not be confirmed.',
					'provenance'         => 'core',
					'correlation'        => str_repeat( 'b', 32 ),
				),
			),
		);
		$deployment_action_error = null;
		$troubleshooting_base    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<span>Switch to branch</span>', $html );
		self::assertStringContainsString( 'Switched package to branch.', $html );
		self::assertStringContainsString( 'branch_switch.unconfirmed', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-incident-guidance', $html );
		self::assertStringNotContainsString( 'published releases', $html );
	}

	public function test_activity_storage_failure_never_alters_return_to_branch_result(): void {
		$GLOBALS['ran_booster_admitted_download_fixture'] = $this->plugin_zip( 'example', 'example.php', '1.3.0' );
		$GLOBALS['ran_booster_admitted_http_responses']   = array( 200 );
		$this->activity_connection->fail_insert           = true;

		$package   = $this->package( 'plugin', 'example/example.php', 'example', '1.0.0' );
		$mutations = $this->build_mutations( $package, $this->archive_provider(), new RuntimeReleaseStore(), $this->succeeding_executor() );

		$result = $mutations->execute_return( 'plugin', 'example/example.php', 1, $package, $this->confirmed( '1.3.0', '1.0.0' ), 42 );

		self::assertTrue( $result->successful() );
		self::assertSame( 'branch_restored', $result->code() );
		self::assertSame( array(), $this->activity_connection->rows );
	}

	/** @return array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool} */
	private function confirmed( string $branch_version, string $installed_version, bool $allow_older = false ): array {
		return array(
			'branch'            => 'develop',
			'commit'            => self::COMMIT_A,
			'branch_version'    => $branch_version,
			'installed_version' => $installed_version,
			'allow_older'       => $allow_older,
		);
	}

	private function build_mutations(
		Package $package,
		RepositoryProvider $provider,
		RuntimeReleaseStore $store,
		WordPressCorePackageExecutor $executor,
		?WordPressUpdaterLock $lock = null
	): ReleaseTrackingMutationService {
		$this->live_installed_version = $package->get_version();
		$plugins                      = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'installed_plugin_from_file' )->willReturnCallback(
			fn (): Package => $this->installed_snapshot( $package )
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturnCallback(
			fn (): Package => $this->installed_snapshot( $package )
		);

		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();
		$lock    ??= new WordPressUpdaterLock();
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugins,
			$themes,
			$store,
			$lock,
			$registry,
			attempts: $this->attempts,
			source_guard: $this->source_guard
		);
		$reader    = new ReleaseTrackingReadService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$registry,
			$this->source_guard,
			$this->temp_root . '/.maintenance'
		);

		return new ReleaseTrackingMutationService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$registry,
			$executor,
			$reader,
			invalidate_native: static function (): void {},
			maintenance_path: $this->temp_root . '/.maintenance',
			activity: $this->activity
		);
	}

	private function installed_snapshot( Package $package ): Package {
		$snapshot = $this->createStub( \RAN\Plugin::class );
		$snapshot->method( 'get_identifier' )->willReturn( $package->get_identifier() );
		$snapshot->method( 'get_slug' )->willReturn( $package->get_slug() );
		$snapshot->method( 'get_version' )->willReturn( $this->live_installed_version );

		return $snapshot;
	}

	private function succeeding_executor(): WordPressCorePackageExecutor {
		$on_version = function ( PreparedPackageArtifact $artifact ): void {
			if ( method_exists( $artifact, 'expected_version' ) ) {
				$version = $artifact->expected_version();
				if ( is_string( $version ) && '' !== $version ) {
					$this->live_installed_version = $version;
				}
			}
		};

		return new class( $on_version ) extends WordPressCorePackageExecutor {
			/** @var \Closure(PreparedPackageArtifact):void */
			private \Closure $on_version;

			public function __construct( callable $on_version ) {
				parent::__construct();
				$this->on_version = \Closure::fromCallable( $on_version );
			}

			public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
				unset( $package_slug, $subdirectory, $plugin_file );
				( $this->on_version )( $artifact );
				return CorePackageExecutionResult::succeeded();
			}
		};
	}

	private function archive_provider( ?callable $on_prepare = null ): RepositoryProvider {
		return new class( self::COMMIT_A, $on_prepare ) implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			/** @var \Closure(ArchiveRequest):void|null */
			private ?\Closure $on_prepare;

			public function __construct(
				private string $resolved_commit,
				?callable $on_prepare = null
			) {
				$this->on_prepare = null === $on_prepare ? null : \Closure::fromCallable( $on_prepare );
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return new RepositoryDescriptor(
					ProviderCode::parse( 'gh' ),
					'owner/example',
					'example',
					'123456789',
					false,
					'main',
					$request->credential_id
				);
			}

			public function prepare_archive( ArchiveRequest $request ): ProviderPreparedArchive {
				if ( null !== $this->on_prepare ) {
					( $this->on_prepare )( $request );
				}

				$url = 'https://api.github.com/repos/owner/example/zipball/' . rawurlencode( $request->ref );
				$ref = $this->resolved_commit;

				return new class( $url, $ref ) implements ProviderPreparedArchive {
					public function __construct(
						private string $url,
						private string $ref
					) {
					}

					public function get_url(): string {
						return $this->url;
					}

					public function get_resolved_ref(): string {
						return $this->ref;
					}

					public function verify_current_head(): void {
					}

					public function cleanup(): void {
					}
				};
			}
		};
	}

	private function package(
		string $type,
		string $identifier,
		string $slug,
		string $version,
		DeploymentPolicy $policy = DeploymentPolicy::MANUAL
	): Package {
		$package = $this->createStub( 'plugin' === $type ? \RAN\Plugin::class : \RAN\Theme::class );
		$package->method( 'get_adoption_token' )->willReturn( 'gh:123456789:11111111-1111-4111-8111-111111111111' );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_slug' )->willReturn( $slug );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'get_repository' )->willReturn(
			new ManagedRepository( 'gh', 'owner/example', '123456789', 'main', false, '' )
		);
		$package->method( 'get_provider_repository_id' )->willReturn( '123456789' );
		$package->method( 'get_credential_id' )->willReturn( '' );
		$package->method( 'get_private' )->willReturn( false );
		$package->method( 'get_version' )->willReturn( $version );
		$package->method( 'get_subdirectory' )->willReturn( null );

		return $package;
	}

	private function plugin_zip( string $subdir, string $file, string $version ): string {
		$path = sys_get_temp_dir() . '/ran-ret-act-' . bin2hex( random_bytes( 6 ) ) . '.zip';
		$zip  = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$prefix = 'owner-example-abc1234/' . ( str_contains( $subdir, '/' ) ? trim( $subdir, '/' ) . '/' : '' );
		$zip->addFromString( $prefix . $file, "<?php\n/**\n * Plugin Name: Example\n * Version: {$version}\n */\n" );
		$zip->close();
		$this->fixtures[] = $path;

		return $path;
	}

	private function remove_tree( string $path ): void {
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return;
		}
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
			unlink( $path );
			return;
		}
		$entries = scandir( $path );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					$this->remove_tree( $path . '/' . $entry );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
		rmdir( $path );
	}
}
