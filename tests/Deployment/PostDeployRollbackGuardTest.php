<?php
/**
 * End-to-end admission-boundary rollback guard proofs for branch changes (#1511).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use Closure;
use DateTimeImmutable;
use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\{AdoptionIdentity, ManagedRepository, PackageOperation, PackageOperationService, PackageSource, Plugin, Theme};
use RAN\Deployment\{CredentialShapedRef, DeploymentAttemptRepository, DeploymentCheckFailure, DeploymentCoordinator, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentState, DeploymentStorageFailure, WordPressWorkerWakeup};
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\{PreparedArchive, ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryProvider};
use RAN\Storage\{Database, PackageMutationResult, PackageStorageOperation, PluginNotFound, PluginRepository, RepositorySourceGuard, ThemeNotFound, ThemeRepository};
use RAN\Tests\Support\{AssertsExceptions, CapturesBoosterLog, RepositorySourceGuardDatabase};
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use SplFileInfo;
use Throwable;
use ZipArchive;

/**
 * End-to-end regression proofs for the real DeploymentCoordinator admission
 * boundary around branch-change rollback in PackageOperationService (#1511).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class PostDeployRollbackGuardTest extends TestCase {
	use AssertsExceptions;
	use CapturesBoosterLog;

	private const ADOPTION_TOKEN = 'gh:R_example:11111111-1111-4111-8111-111111111111';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private ProviderRegistry $providers;
	/** @var RepositoryProvider&\PHPUnit\Framework\MockObject\MockObject */
	private RepositoryProvider $provider;
	private string $directory;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';
		require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/PackageMutationGuardWordPressFunctions.php';
		require_once __DIR__ . '/DeploymentWorkerPhpFunctions.php';
		require_once __DIR__ . '/../Storage/StorageTestEnvironment.php';
		require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
		require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';

		$this->directory = sys_get_temp_dir() . '/post-deploy-rollback-' . bin2hex( random_bytes( 8 ) );
		foreach ( array( $this->directory, ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root() ) as $path ) {
			if ( ! is_dir( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only isolated PHPUnit fixture directories.
				self::assertTrue( mkdir( $path, 0700, true ) );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated empty WordPress bootstrap fixture.
		file_put_contents( ABSPATH . 'wp-admin/includes/file.php', "<?php\n" );

		$GLOBALS['ran_booster_admitted_temp_root']      = $this->directory;
		$GLOBALS['ran_booster_storage_test_options']    = array();
		$GLOBALS['ran_booster_admitted_http_responses'] = array( 200 );
		$GLOBALS['ran_booster_activity_options']        = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		unset(
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option']
		);

		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double supplies the real updater lock.
		$GLOBALS['wpdb'] = $this->database;

		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$this->providers = new ProviderRegistry( array( $provider ) );
		$this->provider  = $provider;

		$activity       = new ActivityStore( $this->activity_reading_connection(), 'wp_ran_booster_activity' );
		$this->attempts = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			clock: static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-05 12:00:00 UTC' ),
			database_lifecycle: $this->createStub( Database::class ),
			activity: $activity
		);
		WordPressWorkerWakeupCron::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset(
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option']
		);
		$this->remove_tree( $this->directory );
	}

	/** @return array<string, array{string, class-string<Throwable>}> */
	public static function post_deploy_listener_scenarios(): array {
		return array(
			'listener throws DeploymentCheckFailure'  => array( 'check_failure', DeploymentCheckFailure::class ),
			'listener throws CredentialShapedRef'     => array( 'credential_ref', CredentialShapedRef::class ),
			'listener throws storage contention'      => array( 'contention', DeploymentStorageFailure::class ),
			're-entrant execute_manual pre-admission' => array( 'reentrant', DeploymentCheckFailure::class ),
		);
	}

	/** @param class-string<Throwable> $expected_class */
	#[DataProvider( 'post_deploy_listener_scenarios' )]
	public function test_activity_listener_throwing_allowlisted_exception_after_deploy_preserves_stored_branch(
		string $scenario,
		string $expected_class
	): void {
		$plugins = new PostDeployRollbackPluginRepository( $this->plugin( 'main' ), $this->database );
		$themes  = new PostDeployRollbackThemeRepository();
		$this->archive();

		$coordinator = $this->coordinator( $plugins, $themes, $this->update_executor( $plugins ) );
		$service     = $this->service( $plugins, $themes, $coordinator );

		$listener_called = false;
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function () use ( $scenario, $coordinator, $plugins, &$listener_called ): never {
			$listener_called = true;
			if ( 'check_failure' === $scenario ) {
				throw new DeploymentCheckFailure(
					DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED,
					'The managed package changed after this form was opened.'
				);
			}
			if ( 'credential_ref' === $scenario ) {
				throw new CredentialShapedRef();
			}
			if ( 'contention' === $scenario ) {
				throw DeploymentStorageFailure::contention(
					array(
						'id'             => 42,
						'correlation_id' => str_repeat( 'c', 32 ),
						'state'          => 'running',
						'package_type'   => 'plugin',
						'package_slug'   => 'example',
					)
				);
			}

			// Re-enter execute_manual() on the same coordinator with a stale snapshot so the nested call fails pre-admission.
			$stale_update = PackageOperation::from_input(
				'update-plugin',
				array(
					'file'                            => (string) $plugins->package->get_identifier(),
					'repository'                      => 'owner/example',
					'expected_provider'               => 'gh',
					'expected_provider_repository_id' => 'R_example',
					'expected_repository'             => 'owner/example',
					'expected_branch'                 => 'stale-branch',
					'expected_credential_id'          => '',
					'expected_subdirectory'           => '',
					'expected_private'                => false,
					'expected_package_slug'           => 'example',
					'expected_deployment_policy'      => DeploymentPolicy::MANUAL->value,
					'expected_source'                 => PackageSource::BRANCH->value,
					'expected_source_revision'        => '1',
					'expected_adoption_token'         => (string) AdoptionIdentity::of( $plugins->package ),
				)
			);
			$coordinator->execute_manual( $stale_update );
			throw new LogicException( 'Expected re-entrant execute_manual() to fail pre-admission.' );
		};

		list( , $lines ) = $this->capture_throws(
			$expected_class,
			fn () => $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) ),
			$scenario . ': original listener exception must propagate.'
		);

		self::assertTrue( $listener_called, $scenario . ': activity listener must run after deploy.' );
		self::assertTrue( $coordinator->last_manual_attempt_admitted(), $scenario . ': coordinator must report the outer attempt was admitted.' );
		self::assertSame( 1, $plugins->edit_calls, $scenario . ': post-deploy throw must not trigger stored-branch rollback.' );
		self::assertSame( 'develop', $plugins->package->get_branch(), $scenario . ': stored branch must remain on the deployed branch.' );
		self::assertSame( '2.0.0', $plugins->package->get_version() );
		self::assertSame( DeploymentState::SUCCEEDED->value, $this->database->rows[0]['state'] ?? null );
		$skipped = array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_skipped_uncertain' ) ) );
		self::assertCount( 1, $skipped, $scenario . ': rollback skip must be logged.' );
	}

	public function test_pre_admission_deployment_check_failure_still_rolls_back_stored_branch(): void {
		$plugins = new PostDeployRollbackPluginRepository( $this->plugin( 'main' ), $this->database );
		$themes  = new PostDeployRollbackThemeRepository();

		// Pause branch sources right after the edit commits, before execute_manual() admits an attempt.
		$plugins->after_first_edit = static function (): void {
			$GLOBALS['ran_booster_test_environment_type']  = 'production';
			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		};

		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::never() )->method( self::anything() );

		$coordinator = $this->coordinator( $plugins, $themes, $executor );
		$service     = $this->service( $plugins, $themes, $coordinator );

		list( $caught, $lines ) = $this->capture_throws(
			DeploymentCheckFailure::class,
			fn () => $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) ),
			'Paused branch sources must refuse deployment pre-admission.'
		);

		self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $caught->outcome_code );
		self::assertFalse( $coordinator->last_manual_attempt_admitted(), 'Pre-admission refusal must report admitted=false.' );
		self::assertSame( array(), $this->database->rows, 'No attempt row may be admitted.' );
		self::assertSame( 2, $plugins->edit_calls, 'Pre-admission DeploymentCheckFailure must roll back the stored branch.' );
		self::assertSame( 'main', $plugins->package->get_branch() );
		self::assertNotEmpty( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_restored' ) ) );
	}

	public function test_pre_admission_contention_and_subsequent_call_after_success_both_roll_back_cleanly(): void {
		$plugins = new PostDeployRollbackPluginRepository( $this->plugin( 'main' ), $this->database );
		$themes  = new PostDeployRollbackThemeRepository();
		$this->archive();

		$coordinator = $this->coordinator( $plugins, $themes, $this->update_executor( $plugins ) );
		$service     = $this->service( $plugins, $themes, $coordinator );

		// Call 1: succeeds and leaves last_manual_attempt_admitted() === true.
		$first = $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) );
		self::assertSame( 'succeeded', $first['status'] );
		self::assertTrue( $coordinator->last_manual_attempt_admitted() );
		self::assertSame( 'develop', $plugins->package->get_branch() );
		self::assertSame( 2, $plugins->package->get_source_revision() );

		// Seed an active running attempt for the same slug so Call 2 hits pre-admission contention on the same coordinator.
		$active_request         = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'develop',
			'example',
			null,
			DeploymentPolicy::MANUAL,
			1,
			installed_identifier: 'example/example.php',
			adoption_token: self::ADOPTION_TOKEN
		);
		$this->database->rows[] = array(
			'id'                      => 99,
			'correlation_id'          => str_repeat( 'd', 32 ),
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'source'                  => 'manual',
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'requested_ref'           => 'develop',
			'resolved_ref'            => null,
			'package_source'          => 'branch',
			'package_source_revision' => 2,
			'request_json'            => $active_request->to_json(),
			'state'                   => DeploymentState::RUNNING->value,
			'outcome_code'            => null,
			'created_at'              => '2026-12-05 12:01:00',
			'started_at'              => '2026-12-05 12:01:00',
			'mutation_started_at'     => null,
			'finished_at'             => null,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);

		$caught = self::assert_throws(
			DeploymentStorageFailure::class,
			fn () => $service->execute( $this->branch_change_operation( 'develop', 'release', 2 ) ),
			'Active running attempt must refuse Call 2 with storage contention.'
		);
		self::assertSame( str_repeat( 'd', 32 ), $caught->get_active_correlation_id() );
		self::assertFalse( $coordinator->last_manual_attempt_admitted(), 'A subsequent pre-admission failure must reset admitted to false.' );
		self::assertSame( 'develop', $plugins->package->get_branch(), 'Stored branch must roll back to develop after pre-admission contention.' );
		self::assertSame( 3, $plugins->edit_calls, 'Edit 1 (main->develop), Edit 2 (develop->release), Edit 3 (rollback->develop).' );
	}

	public function test_branch_source_paused_mid_download_refuses_update_before_file_mutation(): void {
		$plugins = new PostDeployRollbackPluginRepository( $this->plugin( 'main' ), $this->database );
		$themes  = new PostDeployRollbackThemeRepository();

		$path = $this->directory . '/source-pause.zip';
		$zip  = new ZipArchive();
		self::assertTrue( $zip->open( $path, ZipArchive::CREATE ) );
		$zip->addFromString( 'repository/example.php', "<?php\n/* Plugin Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();
		$GLOBALS['ran_booster_admitted_download_fixture'] = $path;
		$archive = $this->createStub( PreparedArchive::class );
		$archive->method( 'get_url' )->willReturn( 'https://example.test/source.zip' );
		$archive->method( 'get_resolved_ref' )->willReturn( str_repeat( 'a', 40 ) );
		$this->provider->expects( self::once() )->method( 'prepare_archive' )->willReturnCallback(
			static function () use ( $archive ): PreparedArchive {
				// Pause branch sources after target admission/construction, while the archive is downloading.
				$GLOBALS['ran_booster_test_environment_type']  = 'production';
				$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
				return $archive;
			}
		);

		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::never() )->method( 'update_plugin' );

		$coordinator = $this->coordinator( $plugins, $themes, $executor );
		$service     = $this->service( $plugins, $themes, $coordinator );
		$result      = $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) );

		self::assertSame( 'failed', $result['status'] );
		self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $result['outcome_code'] ?? null );
		self::assertNull( $this->database->rows[0]['mutation_started_at'] ?? null );
	}

	/**
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 * @return array{0: T, 1: list<string>}
	 */
	private function capture_throws( string $expected_class, callable $callback, string $message ): array {
		$this->start_log_capture();
		try {
			$caught = self::assert_throws( $expected_class, $callback, $message );
		} finally {
			$lines = $this->captured_log_lines();
			$this->stop_log_capture();
		}

		return array( $caught, $lines );
	}

	private function update_executor( PostDeployRollbackPluginRepository $plugins ): WordPressCorePackageExecutor {
		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::once() )->method( 'update_plugin' )->willReturnCallback(
			static function () use ( $plugins ): CorePackageExecutionResult {
				$plugins->set_installed_version( '2.0.0' );
				return CorePackageExecutionResult::succeeded();
			}
		);

		return $executor;
	}

	private function branch_change_operation( string $expected_branch, string $new_branch, int $expected_revision ): PackageOperation {
		return PackageOperation::from_input(
			'edit-plugin',
			array(
				'file'                                => 'example/example.php',
				'provider'                            => 'gh',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'repository'                          => 'owner/example',
				'branch'                              => $new_branch,
				'credential_id'                       => '',
				'subdirectory'                        => '',
				'private'                             => '0',
				'deployment_policy'                   => DeploymentPolicy::MANUAL->value,
				'expected_provider'                   => 'gh',
				'expected_provider_repository_id'     => 'R_example',
				'expected_repository'                 => 'owner/example',
				'expected_branch'                     => $expected_branch,
				'expected_credential_id'              => '',
				'expected_subdirectory'               => '',
				'expected_private'                    => '0',
				'expected_package_slug'               => 'example',
				'expected_deployment_policy'          => DeploymentPolicy::MANUAL->value,
				'expected_source'                     => PackageSource::BRANCH->value,
				'expected_adoption_token'             => self::ADOPTION_TOKEN,
				'expected_source_revision'            => (string) $expected_revision,
			)
		);
	}

	private function plugin( string $branch = 'main' ): Plugin {
		$plugin = Plugin::from_wp_array( 'example/example.php', array( 'Version' => '1.0.0' ) );
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', $branch ) );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );
		$plugin->set_source( PackageSource::BRANCH, 1 );
		$plugin->set_adoption_token( self::ADOPTION_TOKEN );
		return $plugin;
	}

	private function archive(): void {
		$path = $this->directory . '/source.zip';
		$zip  = new ZipArchive();
		self::assertTrue( $zip->open( $path, ZipArchive::CREATE ) );
		$zip->addFromString( 'repository/example.php', "<?php\n/* Plugin Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();
		$GLOBALS['ran_booster_admitted_download_fixture'] = $path;
		$archive = $this->createStub( PreparedArchive::class );
		$archive->method( 'get_url' )->willReturn( 'https://example.test/source.zip' );
		$archive->method( 'get_resolved_ref' )->willReturn( str_repeat( 'a', 40 ) );
		$this->provider->expects( self::once() )->method( 'prepare_archive' )->willReturn( $archive );
	}

	private function coordinator(
		PostDeployRollbackPluginRepository $plugins,
		PostDeployRollbackThemeRepository $themes,
		WordPressCorePackageExecutor $executor
	): DeploymentCoordinator {
		$source_guard = new RepositorySourceGuard( $this->source_guard_database( $plugins->package ), $this->createStub( Database::class ) );
		return new DeploymentCoordinator(
			$this->attempts,
			$plugins,
			$themes,
			$this->providers,
			new WordPressWorkerWakeup( $this->attempts ),
			$this->directory . '/.maintenance',
			new WordPressUpdaterLock(),
			source_guard: $source_guard,
			branch_executor: $executor
		);
	}

	private function service(
		PostDeployRollbackPluginRepository $plugins,
		PostDeployRollbackThemeRepository $themes,
		DeploymentCoordinator $coordinator
	): PackageOperationService {
		$lock     = new WordPressUpdaterLock();
		$removals = new PackageRemovalService( $plugins, $themes, $this->createMock( PackageRemovalGateway::class ), $this->attempts, $lock );
		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			$removals,
			$lock,
			new RepositorySourceGuard( $this->source_guard_database( $plugins->package ), $this->createStub( Database::class ) )
		);
	}

	private function source_guard_database( Plugin $plugin ): RepositorySourceGuardDatabase {
		$db         = new RepositorySourceGuardDatabase();
		$db->rows[] = (object) array(
			'type'                   => 1,
			'package'                => (string) $plugin->get_identifier(),
			'provider'               => (string) $plugin->get_provider_code(),
			'provider_repository_id' => (string) $plugin->get_provider_repository_id(),
			'source'                 => $plugin->get_source()->value,
		);
		return $db;
	}

	/** Serves ActivityStore's announcement read from AttemptRepositoryDatabase's stored activity rows. */
	private function activity_reading_connection(): \wpdb {
		return new class( $this->database ) extends \wpdb {
			public function __construct( private AttemptRepositoryDatabase $database ) {
			}

			public function get_charset_collate(): string {
				return $this->database->get_charset_collate();
			}

			/** @param string $text */
			public function esc_like( $text ): string {
				return $this->database->esc_like( $text );
			}

			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): mixed {
				return $this->database->prepare( $query, ...$args );
			}

			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): mixed {
				unset( $x, $y );
				return $this->database->get_var( $query );
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @param int         $y
			 */
			public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): mixed {
				unset( $output, $y );
				return $this->database->get_row( $query );
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): mixed {
				unset( $output );
				if ( ! is_string( $query ) || 1 !== preg_match( "/^SELECT correlation,operation,.* WHERE correlation = '([a-f0-9]{32})'$/", $query, $match ) ) {
					return $this->database->get_results( $query );
				}
				$rows = array_filter( $this->database->activity_rows, static fn ( array $row ): bool => $row['correlation'] === $match[1] );
				return array_map(
					static fn ( array $row ): object => (object) ( $row + array(
						'stage'        => '',
						'reason'       => '',
						'completed_at' => null,
					) ),
					array_values( $rows )
				);
			}

			/** @param string $query */
			public function query( $query ): int|bool {
				return $this->database->query( $query );
			}

			/**
			 * @param string               $table
			 * @param array<string, mixed> $data
			 * @param mixed                $format
			 */
			public function insert( $table, $data, $format = null ): mixed {
				unset( $format );
				return $this->database->insert( $table, $data );
			}
		};
	}

	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( new FilesystemIterator( $path ) as $item ) {
			self::assertInstanceOf( SplFileInfo::class, $item );
			if ( $item->isDir() && ! $item->isLink() ) {
				$this->remove_tree( $item->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test's private fixtures.
				unlink( $item->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test's private fixtures.
		rmdir( $path );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the tests that exercise it.
final class PostDeployRollbackPluginRepository extends PluginRepository {
	public int $edit_calls = 0;
	/** @var (Closure(): void)|null */
	public ?Closure $after_first_edit = null;

	public function __construct(
		public Plugin $package,
		private AttemptRepositoryDatabase $database
	) {
		$this->sync_management_row();
	}

	public function booster_plugin_from_file( $file ): Plugin {
		if ( $file !== $this->package->get_identifier() ) {
			throw new PluginNotFound( (string) $file );
		}
		return $this->package;
	}

	public function installed_plugin_from_file( string $file ): Plugin {
		if ( $file !== $this->package->get_identifier() ) {
			throw new PluginNotFound( $file );
		}
		return $this->package;
	}

	public function set_installed_version( string $version ): void {
		$updated = Plugin::from_wp_array( $this->package->get_identifier(), array( 'Version' => $version ) );
		$updated->set_repository( $this->package->get_repository() );
		$updated->set_deployment_policy( $this->package->get_deployment_policy() );
		$updated->set_subdirectory( $this->package->get_subdirectory() );
		$updated->set_source( $this->package->get_source(), $this->package->get_source_revision() );
		$token = $this->package->get_adoption_token();
		if ( null !== $token ) {
			$updated->set_adoption_token( $token );
		}
		$this->package = $updated;
	}

	/** @param array<string, mixed> $input */
	public function edit_plugin( $file, $input ): PackageMutationResult {
		unset( $file );
		++$this->edit_calls;
		if ( $input['repository'] instanceof ManagedRepository ) {
			$this->package->set_repository( $input['repository'] );
		}
		if ( is_string( $input['deployment_policy'] ?? null ) ) {
			$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		}
		$this->package->set_subdirectory( is_string( $input['subdirectory'] ?? null ) ? $input['subdirectory'] : null );
		$this->package->set_source( $this->package->get_source(), $this->package->get_source_revision() + 1 );
		$this->sync_management_row();
		if ( 1 === $this->edit_calls && null !== $this->after_first_edit ) {
			( $this->after_first_edit )();
		}
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	private function sync_management_row(): void {
		$identifier                                     = (string) $this->package->get_identifier();
		$this->database->management[ $identifier ]      = (string) $this->package->get_adoption_token();
		$this->database->management_rows[ $identifier ] = array(
			'provider'               => (string) $this->package->get_provider_code(),
			'provider_repository_id' => (string) $this->package->get_provider_repository_id(),
			'repository'             => (string) $this->package->get_repository(),
			'branch'                 => (string) $this->package->get_branch(),
			'private'                => (int) $this->package->get_private(),
			'credential_id'          => '' === $this->package->get_credential_id() ? null : $this->package->get_credential_id(),
			'subdirectory'           => $this->package->get_subdirectory(),
			'deployment_policy'      => $this->package->get_deployment_policy()->value,
			'source'                 => $this->package->get_source()->value,
			'source_revision'        => $this->package->get_source_revision(),
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the tests that exercise it.
final class PostDeployRollbackThemeRepository extends ThemeRepository {
	public function __construct() {
	}

	public function booster_theme_from_stylesheet( $stylesheet ): Theme {
		throw new ThemeNotFound( (string) $stylesheet );
	}
}
