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
use PHPUnit\Framework\Attributes\{After, Before, PreserveGlobalState, RunInSeparateProcess};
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
final class PostDeployRollbackGuardTest extends TestCase {
	use AssertsExceptions;
	use CapturesBoosterLog;

	private const ADOPTION_TOKEN = 'gh:R_example:11111111-1111-4111-8111-111111111111';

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

		$this->reset_scenario_state();
	}

	#[After]
	protected function clean_fixture(): void {
		$this->stop_log_capture();
		unset(
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_admitted_download_fixture'],
			$GLOBALS['wpdb']
		);
		$this->remove_tree( $this->directory );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_activity_listener_throwing_allowlisted_exception_after_deploy_preserves_stored_branch(): void {
		$scenarios = array(
			'listener throws DeploymentCheckFailure'  => array( 'check_failure', DeploymentCheckFailure::class ),
			'listener throws CredentialShapedRef'     => array( 'credential_ref', CredentialShapedRef::class ),
			'listener throws storage contention'      => array( 'contention', DeploymentStorageFailure::class ),
			're-entrant execute_manual pre-admission' => array( 'reentrant', DeploymentCheckFailure::class ),
		);

		foreach ( $scenarios as $label => [ $scenario, $expected_class ] ) {
			$this->reset_scenario_state();
			$this->archive();
			[ $coordinator, $service ] = $this->build_harness( $this->update_executor() );

			$listener_called = false;
			$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = function () use ( $scenario, $coordinator, &$listener_called ): never {
				$listener_called = true;
				match ( $scenario ) {
					'check_failure'  => throw new DeploymentCheckFailure(
						DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED,
						'The managed package changed after this form was opened.'
					),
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
				$stale_update = PackageOperation::from_input(
					'update-plugin',
					array(
						'file'                            => (string) $this->managed_plugin->get_identifier(),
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
						'expected_adoption_token'         => (string) AdoptionIdentity::of( $this->managed_plugin ),
					)
				);
				$coordinator->execute_manual( $stale_update );
				throw new LogicException( 'Expected re-entrant execute_manual() to fail pre-admission.' );
			};

			list( , $lines ) = $this->capture_throws(
				$expected_class,
				fn () => $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) ),
				$label . ': original listener exception must propagate.'
			);

			self::assertTrue( $listener_called, $label . ': activity listener must run after deploy.' );
			self::assertTrue( $coordinator->last_manual_attempt_admitted(), $label . ': coordinator must report the outer attempt was admitted.' );
			self::assertSame( 1, $this->edit_calls, $label . ': post-deploy throw must not trigger stored-branch rollback.' );
			self::assertSame( 'develop', $this->managed_plugin->get_branch(), $label . ': stored branch must remain on the deployed branch.' );
			self::assertSame( '2.0.0', $this->managed_plugin->get_version(), $label );
			self::assertSame( DeploymentState::SUCCEEDED->value, $this->database->rows[0]['state'] ?? null, $label );
			$skipped = array_values( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_skipped_uncertain' ) ) );
			self::assertCount( 1, $skipped, $label . ': rollback skip must be logged.' );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_pre_admission_and_mid_download_guards_enforce_rollback_and_pause_boundaries(): void {
		// 1. Pre-admission DeploymentCheckFailure (source paused) rolls back stored branch.
		// Pause branch sources right after the edit commits, before execute_manual() admits an attempt.
		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::never() )->method( self::anything() );
		[ $coordinator, $service ] = $this->build_harness(
			$executor,
			static function (): void {
				$GLOBALS['ran_booster_test_environment_type']  = 'production';
				$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
			}
		);

		list( $caught, $lines ) = $this->capture_throws(
			DeploymentCheckFailure::class,
			fn () => $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) ),
			'Paused branch sources must refuse deployment pre-admission.'
		);

		self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $caught->outcome_code );
		self::assertFalse( $coordinator->last_manual_attempt_admitted(), 'Pre-admission refusal must report admitted=false.' );
		self::assertSame( array(), $this->database->rows, 'No attempt row may be admitted.' );
		self::assertSame( 2, $this->edit_calls, 'Pre-admission DeploymentCheckFailure must roll back the stored branch.' );
		self::assertSame( 'main', $this->managed_plugin->get_branch() );
		self::assertNotEmpty( array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'branch_change_rollback_restored' ) ) );

		// 2. Pre-admission contention after a prior success resets admitted=false and rolls back stored branch.
		$this->reset_scenario_state();
		$this->archive();
		[ $coordinator, $service ] = $this->build_harness( $this->update_executor() );

		$first = $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) );
		self::assertSame( 'succeeded', $first['status'] );
		self::assertTrue( $coordinator->last_manual_attempt_admitted() );
		self::assertSame( 'develop', $this->managed_plugin->get_branch() );
		self::assertSame( 2, $this->managed_plugin->get_source_revision() );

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

		$contention = self::assert_throws(
			DeploymentStorageFailure::class,
			fn () => $service->execute( $this->branch_change_operation( 'develop', 'release', 2 ) ),
			'Active running attempt must refuse Call 2 with storage contention.'
		);
		self::assertSame( str_repeat( 'd', 32 ), $contention->get_active_correlation_id() );
		self::assertFalse( $coordinator->last_manual_attempt_admitted(), 'A subsequent pre-admission failure must reset admitted to false.' );
		self::assertSame( 'develop', $this->managed_plugin->get_branch(), 'Stored branch must roll back to develop after pre-admission contention.' );
		self::assertSame( 3, $this->edit_calls, 'Edit 1 (main->develop), Edit 2 (develop->release), Edit 3 (rollback->develop).' );

		// 3. Branch source paused mid-download refuses update before file mutation.
		$this->reset_scenario_state();
		$this->archive(
			'source-pause.zip',
			static function ( PreparedArchive $archive ): PreparedArchive {
				// Pause branch sources after target admission/construction, while the archive is downloading.
				$GLOBALS['ran_booster_test_environment_type']  = 'production';
				$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
				return $archive;
			}
		);

		$pause_executor = $this->createMock( WordPressCorePackageExecutor::class );
		$pause_executor->expects( self::never() )->method( 'update_plugin' );
		[ , $service ] = $this->build_harness( $pause_executor );
		$result        = $service->execute( $this->branch_change_operation( 'main', 'develop', 1 ) );

		self::assertSame( 'failed', $result['status'] );
		self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $result['outcome_code'] ?? null );
		self::assertNull( $this->database->rows[0]['mutation_started_at'] ?? null );
	}

	private function reset_scenario_state(): void {
		$GLOBALS['ran_booster_admitted_temp_root']      = $this->directory;
		$GLOBALS['ran_booster_storage_test_options']    = array();
		$GLOBALS['ran_booster_admitted_http_responses'] = array( 200 );
		$GLOBALS['ran_booster_activity_options']        = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		unset(
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_admitted_download_fixture']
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
				$this->managed_plugin = $this->bump_plugin_version( $this->managed_plugin, '2.0.0' );
				return CorePackageExecutionResult::succeeded();
			}
		);

		return $executor;
	}

	private function bump_plugin_version( Plugin $plugin, string $version ): Plugin {
		$updated = Plugin::from_wp_array( $plugin->get_identifier(), array( 'Version' => $version ) );
		$updated->set_repository( $plugin->get_repository() );
		$updated->set_deployment_policy( $plugin->get_deployment_policy() );
		$updated->set_subdirectory( $plugin->get_subdirectory() );
		$updated->set_source( $plugin->get_source(), $plugin->get_source_revision() );
		$token = $plugin->get_adoption_token();
		if ( null !== $token ) {
			$updated->set_adoption_token( $token );
		}

		return $updated;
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

	/** @param (callable(PreparedArchive): PreparedArchive)|null $on_prepare */
	private function archive( string $filename = 'source.zip', ?callable $on_prepare = null ): void {
		$path = $this->directory . '/' . $filename;
		$zip  = new ZipArchive();
		self::assertTrue( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$zip->addFromString( 'repository/example.php', "<?php\n/* Plugin Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();
		$GLOBALS['ran_booster_admitted_download_fixture'] = $path;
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
		$plugins      = $this->plugin_repository( $this->plugin( 'main' ), $after_first_edit );
		$themes       = new class() extends ThemeRepository {
			public function __construct() {
			}

			public function booster_theme_from_stylesheet( $stylesheet ): Theme {
				throw new ThemeNotFound( (string) $stylesheet );
			}
		};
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
		$service      = new PackageOperationService( $plugins, $themes, $coordinator, $removals, $lock, $source_guard );

		return array( $coordinator, $service );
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
				$package = ( $this->get_plugin )();
				if ( $file !== $package->get_identifier() ) {
					throw new PluginNotFound( $file );
				}
				return $package;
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
				$this->database->management_rows[ $identifier ] = array(
					'provider'               => (string) $package->get_provider_code(),
					'provider_repository_id' => (string) $package->get_provider_repository_id(),
					'repository'             => (string) $package->get_repository(),
					'branch'                 => (string) $package->get_branch(),
					'private'                => (int) $package->get_private(),
					'credential_id'          => '' === $package->get_credential_id() ? null : $package->get_credential_id(),
					'subdirectory'           => $package->get_subdirectory(),
					'deployment_policy'      => $package->get_deployment_policy()->value,
					'source'                 => $package->get_source()->value,
					'source_revision'        => $package->get_source_revision(),
				);
			}
		};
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
