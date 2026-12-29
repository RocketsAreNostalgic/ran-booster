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
use LogicException;
use PHPUnit\Framework\Attributes\{After, Before, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\{AdoptionIdentity, ManagedRepository, PackageOperation, PackageOperationService, PackageSource, Plugin, Theme};
use RAN\Deployment\{CredentialShapedRef, DeploymentAttemptRepository, DeploymentCheckFailure, DeploymentCoordinator, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentState, DeploymentStorageFailure, WordPressWorkerWakeup};
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\{PreparedArchive, ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryProvider};
use RAN\Storage\{Database, PackageMutationResult, PackageStorageOperation, PluginNotFound, PluginRepository, RepositorySourceGuard, ThemeNotFound, ThemeRepository};
use RAN\Tests\Support\{AssertsExceptions, CapturesBoosterLog, InMemoryWpdb, RepositorySourceGuardDatabase, TempDirectoryTrait};
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\{CorePackageExecutionResult, WordPressCorePackageExecutor};
use Throwable;

/**
 * End-to-end regression proofs for the real DeploymentCoordinator admission
 * boundary around branch-change rollback in PackageOperationService (#1511).
 */
final class PostDeployRollbackGuardTest extends TestCase {
	use AssertsExceptions;
	use CapturesBoosterLog;
	use TempDirectoryTrait;

	private const string ADOPTION_TOKEN = 'gh:R_example:' . DeploymentTestFixtures::FIXED_UUID;

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private ProviderRegistry $providers;
	/** @var RepositoryProvider&\PHPUnit\Framework\MockObject\MockObject */
	private RepositoryProvider $provider;
	private Plugin $managed_plugin;
	private int $edit_calls = 0;
	private string $directory;

	#[Before]
	protected function prepare_fixture(): void {
		foreach ( array(
			__DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php',
			__DIR__ . '/DeploymentCoordinatorWordPressFunctions.php',
			dirname( __DIR__ ) . '/Support/WordPressTestStubs.php',
			__DIR__ . '/PackageMutationGuardWordPressFunctions.php',
			__DIR__ . '/DeploymentWorkerPhpFunctions.php',
			__DIR__ . '/../Storage/StorageTestEnvironment.php',
			__DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php',
			__DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php',
			__DIR__ . '/../Activity/ActivityWordPressFunctions.php',
		) as $file ) {
			require_once $file;
		}

		$this->directory = $this->make_temp_dir( 'post-deploy-rollback-' );
		foreach ( array( ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root() ) as $path ) {
			self::make_dir( $path );
		}
		DeploymentTestFixtures::write_wp_admin_file_stub( ABSPATH );
		$this->reset_scenario_state();
	}

	#[After]
	protected function clean_fixture(): void {
		$this->stop_log_capture();
		$this->clear_globals();
		unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['wpdb'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_activity_listener_throwing_allowlisted_exception_after_deploy_preserves_stored_branch(): void {
		foreach ( array(
			'listener throws DeploymentCheckFailure'  => array( 'check_failure', DeploymentCheckFailure::class ),
			'listener throws CredentialShapedRef'     => array( 'credential_ref', CredentialShapedRef::class ),
			'listener throws storage contention'      => array( 'contention', DeploymentStorageFailure::class ),
			're-entrant execute_manual pre-admission' => array( 'reentrant', DeploymentCheckFailure::class ),
		) as $label => [ $scenario, $expected_class ] ) {
			$this->reset_scenario_state();
			$this->archive();
			[ $coordinator, $service ] = $this->build_harness( $this->update_executor() );

			$listener_called = false;
			$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = function () use ( $scenario, $coordinator, &$listener_called ): never {
				$listener_called = true;
				match ( $scenario ) {
					'check_failure'  => throw new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, 'The managed package changed after this form was opened.' ),
					'credential_ref' => throw new CredentialShapedRef(),
					'contention'     => throw DeploymentStorageFailure::contention(
						array(
							'id'             => 42,
							'correlation_id' => str_repeat( 'c', 32 ),
							'state'          => 'running',
							'package_type'   => 'plugin',
							'package_slug'   => 'example',
						)
					),
					default          => null,
				};

				// Re-enter execute_manual() on the same coordinator with a stale snapshot so the nested call fails pre-admission.
				$coordinator->execute_manual(
					PackageOperation::from_input(
						'update-plugin',
						array(
							'file'                    => (string) $this->managed_plugin->get_identifier(),
							'repository'              => 'owner/example',
							'expected_private'        => false,
							'expected_adoption_token' => (string) AdoptionIdentity::of( $this->managed_plugin ),
						) + $this->expected_operation_fields( 'stale-branch', 1 )
					)
				);
				throw new LogicException( 'Expected re-entrant execute_manual() to fail pre-admission.' );
			};

			list( , $lines ) = $this->capture_throws(
				$expected_class,
				fn () => $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) ),
				$label . ': original listener exception must propagate.'
			);

			self::assertSame(
				array( true, true, 1, 'develop', '2.0.0', DeploymentState::SUCCEEDED->value ),
				array(
					$listener_called,
					$coordinator->last_manual_attempt_admitted(),
					$this->edit_calls,
					$this->managed_plugin->get_branch(),
					$this->managed_plugin->get_version(),
					$this->database->rows[0]['state'] ?? null,
				),
				$label . ': post-deploy throw must preserve deployed branch and skip rollback.'
			);
			self::assertCount( 1, array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_skipped_uncertain' ) ), $label . ': rollback skip must be logged.' );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_pre_admission_and_mid_download_guards_enforce_rollback_and_pause_boundaries(): void {
		$pause_branch_sources = static function (): void {
			$GLOBALS['ran_booster_test_environment_type']  = 'production';
			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		};

		// 1. Pre-admission DeploymentCheckFailure (source paused) rolls back stored branch.
		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::never() )->method( self::anything() );
		[ $coordinator, $service ] = $this->build_harness( $executor, $pause_branch_sources );

		list( $caught, $lines ) = $this->capture_throws(
			DeploymentCheckFailure::class,
			fn () => $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) ),
			'Paused branch sources must refuse deployment pre-admission.'
		);
		self::assertSame(
			array( DeploymentOutcome::CODE_SOURCE_PAUSED, false, array(), 2, 'main' ),
			array( $caught->outcome_code, $coordinator->last_manual_attempt_admitted(), $this->database->rows, $this->edit_calls, $this->managed_plugin->get_branch() )
		);
		self::assertNotEmpty( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_restored' ) ) );

		// 2. Pre-admission contention after a prior success resets admitted=false and rolls back stored branch.
		$this->reset_scenario_state();
		$this->archive();
		[ $coordinator, $service ] = $this->build_harness( $this->update_executor() );

		$first = $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) );
		self::assertSame(
			array( 'succeeded', true, 'develop', 2 ),
			array( $first['status'], $coordinator->last_manual_attempt_admitted(), $this->managed_plugin->get_branch(), $this->managed_plugin->get_source_revision() )
		);

		$active_request         = new DeploymentRequest( 'owner/example', null, false, 'develop', 'example', null, DeploymentPolicy::MANUAL, 1, installed_identifier: 'example/example.php', adoption_token: self::ADOPTION_TOKEN );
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

		$contention = self::assert_throws(
			DeploymentStorageFailure::class,
			fn () => $service->execute( $this->branch_change_operation( 'develop', 'release', 2 ) ),
			'Active running attempt must refuse Call 2 with storage contention.'
		);
		self::assertSame(
			array( str_repeat( 'd', 32 ), false, 'develop', 3 ),
			array( $contention->get_active_correlation_id(), $coordinator->last_manual_attempt_admitted(), $this->managed_plugin->get_branch(), $this->edit_calls )
		);

		// 3. Branch source paused mid-download refuses update before file mutation.
		$this->reset_scenario_state();
		$this->archive(
			'source-pause.zip',
			static function ( PreparedArchive $archive ) use ( $pause_branch_sources ): PreparedArchive {
				$pause_branch_sources();
				return $archive;
			}
		);

		$pause_executor = $this->createMock( WordPressCorePackageExecutor::class );
		$pause_executor->expects( self::never() )->method( 'update_plugin' );
		[ , $service ] = $this->build_harness( $pause_executor );
		$result        = $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) );

		self::assertSame( array( 'failed', DeploymentOutcome::CODE_SOURCE_PAUSED, null ), array( $result['status'], $result['outcome_code'] ?? null, $this->database->rows[0]['mutation_started_at'] ?? null ) );
	}

	private function clear_globals(): void {
		unset(
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_admitted_download_fixture']
		);
	}

	private function reset_scenario_state(): void {
		$GLOBALS['ran_booster_admitted_temp_root']      = $this->directory;
		$GLOBALS['ran_booster_storage_test_options']    = array();
		$GLOBALS['ran_booster_admitted_http_responses'] = array( 200 );
		$GLOBALS['ran_booster_activity_options']        = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->clear_globals();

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

	private function update_executor(): WordPressCorePackageExecutor {
		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::once() )->method( 'update_plugin' )->willReturnCallback(
			function (): CorePackageExecutionResult {
				$this->managed_plugin = DeploymentTestFixtures::managed_plugin(
					'example',
					'2.0.0',
					(string) $this->managed_plugin->get_branch(),
					$this->managed_plugin->get_deployment_policy(),
					$this->managed_plugin->get_adoption_token(),
					$this->managed_plugin->get_subdirectory(),
					$this->managed_plugin->get_source_revision()
				);
				return CorePackageExecutionResult::succeeded();
			}
		);

		return $executor;
	}

	/** @return array<string, string> */
	private function expected_operation_fields( string $expected_branch, int $expected_revision ): array {
		return array(
			'expected_provider'               => 'gh',
			'expected_provider_repository_id' => 'R_example',
			'expected_repository'             => 'owner/example',
			'expected_branch'                 => $expected_branch,
			'expected_credential_id'          => '',
			'expected_subdirectory'           => '',
			'expected_package_slug'           => 'example',
			'expected_deployment_policy'      => DeploymentPolicy::MANUAL->value,
			'expected_source'                 => PackageSource::BRANCH->value,
			'expected_source_revision'        => (string) $expected_revision,
		);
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
				'expected_private'                    => '0',
				'expected_adoption_token'             => self::ADOPTION_TOKEN,
			) + $this->expected_operation_fields( $expected_branch, $expected_revision )
		);
	}

	/** @param (callable(PreparedArchive): PreparedArchive)|null $on_prepare */
	private function archive( string $filename = 'source.zip', ?callable $on_prepare = null ): void {
		$GLOBALS['ran_booster_admitted_download_fixture'] = DeploymentTestFixtures::write_zip(
			$this->directory . '/' . $filename,
			'repository/example.php',
			"<?php\n/* Plugin Name: Example\nVersion: 2.0.0\n*/\n"
		);
		$archive = $this->createStub( PreparedArchive::class );
		$archive->method( 'get_url' )->willReturn( 'https://example.test/source.zip' );
		$archive->method( 'get_resolved_ref' )->willReturn( str_repeat( 'a', 40 ) );
		$expectation = $this->provider->expects( self::once() )->method( 'prepare_archive' );
		if ( null === $on_prepare ) {
			$expectation->willReturn( $archive );
		} else {
			$expectation->willReturnCallback( static fn (): PreparedArchive => $on_prepare( $archive ) );
		}
	}

	/**
	 * @param (Closure(): void)|null $after_first_edit
	 * @return array{0: DeploymentCoordinator, 1: PackageOperationService}
	 */
	private function build_harness( WordPressCorePackageExecutor $executor, ?Closure $after_first_edit = null ): array {
		$plugins = $this->plugin_repository(
			DeploymentTestFixtures::managed_plugin( 'example', '1.0.0', 'main', DeploymentPolicy::MANUAL, self::ADOPTION_TOKEN ),
			$after_first_edit
		);
		$themes  = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback( static fn ( mixed $stylesheet ): Theme => throw new ThemeNotFound( (string) $stylesheet ) );

		$db           = new RepositorySourceGuardDatabase();
		$db->rows[]   = (object) array(
			'type'                   => 1,
			'package'                => (string) $this->managed_plugin->get_identifier(),
			'provider'               => (string) $this->managed_plugin->get_provider_code(),
			'provider_repository_id' => (string) $this->managed_plugin->get_provider_repository_id(),
			'source'                 => $this->managed_plugin->get_source()->value,
		);
		$source_guard = new RepositorySourceGuard( $db, $this->createStub( Database::class ) );
		$lock         = new WordPressUpdaterLock();
		$coordinator  = new DeploymentCoordinator(
			$this->attempts,
			$plugins,
			$themes,
			$this->providers,
			new WordPressWorkerWakeup( $this->attempts ),
			$this->directory . '/.maintenance',
			$lock,
			source_guard: $source_guard,
			branch_executor: $executor
		);
		$removals     = new PackageRemovalService( $plugins, $themes, $this->createMock( PackageRemovalGateway::class ), $this->attempts, $lock );

		return array( $coordinator, new PackageOperationService( $plugins, $themes, $coordinator, $removals, $lock, $source_guard ) );
	}

	/** @param (Closure(): void)|null $after_first_edit */
	private function plugin_repository( Plugin $plugin, ?Closure $after_first_edit = null ): PluginRepository {
		$this->managed_plugin = $plugin;
		$this->edit_calls     = 0;
		$get_plugin           = fn (): Plugin => $this->managed_plugin;
		$increment_edits      = fn (): int => ++$this->edit_calls;

		return new class( $get_plugin, $increment_edits, $this->database, $after_first_edit ) extends PluginRepository {
			/**
			 * @param Closure(): Plugin      $get_plugin
			 * @param Closure(): int         $increment_edits
			 * @param (Closure(): void)|null $after_first_edit
			 */
			public function __construct(
				private Closure $get_plugin,
				private Closure $increment_edits,
				private AttemptRepositoryDatabase $database,
				private ?Closure $after_first_edit
			) {
				$this->sync_management_row();
			}

			public function booster_plugin_from_file( $file ): Plugin {
				$package = ( $this->get_plugin )();
				if ( $file !== $package->get_identifier() ) {
					throw new PluginNotFound( (string) $file );
				}
				return $package;
			}

			public function installed_plugin_from_file( string $file ): Plugin {
				return $this->booster_plugin_from_file( $file );
			}

			/** @param array<string, mixed> $input */
			public function edit_plugin( $file, $input ): PackageMutationResult {
				unset( $file );
				$calls   = ( $this->increment_edits )();
				$package = ( $this->get_plugin )();
				if ( $input['repository'] instanceof ManagedRepository ) {
					$package->set_repository( $input['repository'] );
				}
				if ( is_string( $input['deployment_policy'] ?? null ) ) {
					$package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
				}
				$package->set_subdirectory( is_string( $input['subdirectory'] ?? null ) ? $input['subdirectory'] : null );
				$package->set_source( $package->get_source(), $package->get_source_revision() + 1 );
				$this->sync_management_row();
				if ( 1 === $calls && null !== $this->after_first_edit ) {
					( $this->after_first_edit )();
				}
				return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
			}

			private function sync_management_row(): void {
				$package                                        = ( $this->get_plugin )();
				$identifier                                     = (string) $package->get_identifier();
				$this->database->management[ $identifier ]      = (string) $package->get_adoption_token();
				$this->database->management_rows[ $identifier ] = DeploymentTestFixtures::management_row(
					(string) $package->get_provider_code(),
					(string) $package->get_provider_repository_id(),
					(string) $package->get_repository(),
					(string) $package->get_branch(),
					(int) $package->get_private(),
					'' === $package->get_credential_id() ? null : $package->get_credential_id(),
					$package->get_subdirectory(),
					$package->get_deployment_policy(),
					$package->get_source()->value,
					$package->get_source_revision()
				);
			}
		};
	}

	/** Serves ActivityStore's announcement read from AttemptRepositoryDatabase's stored activity rows. */
	private function activity_reading_connection(): \wpdb {
		$database                       = $this->database;
		$connection                     = new InMemoryWpdb();
		$connection->charset_collate    = $database->get_charset_collate();
		$connection->handle_prepare     = static fn ( string $query, array $args ): string => (string) $database->prepare( $query, ...$args );
		$connection->handle_get_var     = static fn ( string $query ): mixed => $database->get_var( $query );
		$connection->handle_get_row     = static fn ( string $query ): mixed => $database->get_row( $query );
		$connection->handle_query       = static fn ( string $query ): int|bool => $database->query( $query );
		$connection->handle_insert      = static fn ( string $table, array $data ): int|false => $database->insert( $table, $data );
		$connection->handle_get_results = static function ( string $query ) use ( $database ): mixed {
			if ( 1 !== preg_match( "/^SELECT correlation,operation,.* WHERE correlation = '([a-f0-9]{32})'$/", $query, $match ) ) {
				return $database->get_results( $query );
			}
			$rows = array_filter( $database->activity_rows, static fn ( array $row ): bool => $row['correlation'] === $match[1] );
			return array_map(
				static fn ( array $row ): object => (object) ( $row + array(
					'stage'        => '',
					'reason'       => '',
					'completed_at' => null,
				) ),
				array_values( $rows )
			);
		};

		return $connection;
	}
}
