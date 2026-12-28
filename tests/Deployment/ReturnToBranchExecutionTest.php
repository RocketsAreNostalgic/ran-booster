<?php
/**
 * Return-to-Branch preview, execution, lock safety, cache eviction, and troubleshooting log proofs.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';
require_once __DIR__ . '/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/DeploymentWorkerPhpFunctions.php';
require_once __DIR__ . '/../Storage/StorageTestEnvironment.php';
require_once __DIR__ . '/../RepositoryProvider/Support/RepositoryResolverWordPressFunctions.php';
require_once __DIR__ . '/../RepositoryProvider/AuthenticatedPreparedArchiveWordPressFunctions.php';
require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
require_once __DIR__ . '/../WordPress/RuntimeReleaseStore.php';
require_once __DIR__ . '/../WordPress/ReleaseRecheckWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Support/PackageInstalledActionRecorder.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use Closure;
use DateTimeImmutable;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\{After, Before, PreserveGlobalState, RunInSeparateProcess, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\{NativeReleaseTrackingFacade, ReleaseTrackingResult};
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentOutcome, DeploymentPolicy};
use RAN\Logging\{BoosterLogger, TemporaryDebugCapture};
use RAN\{ManagedRepository, Package, PackageSource, Plugin, Theme};
use RAN\RepositoryProvider\{ArchiveRequest, PreparedArchive as ProviderPreparedArchive, ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider};
use RAN\Storage\{Database, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\RepositoryProvider\Support\{ExternalFixturePreparedArchive, SuppliesProviderDiagnostics};
use RAN\Tests\Support\{PackageInstalledActionRecorder as Recorder, RepositorySourceGuardDatabase};
use RAN\Tests\WordPress\RuntimeReleaseStore;
use RAN\Troubleshooting\{InstallationFacts, SupportReport};
use RAN\WordPress\{ManagedReleaseTargetRegistrar, WordPressUpdaterLock};
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\{BranchTarget, FailureReason};
use RAN\WPBranchUpdater\V1\WordPress\{CorePackageExecutionResult, WordPressCorePackageExecutor};
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

/** Contracts for Return to Branch preview, atomic execution, lock safety, cache eviction, and secret-free troubleshooting logs. */
final class ReturnToBranchExecutionTest extends TestCase {
	private const string COMMIT_A  = 'abcdef1234567890abcdef1234567890abcdef12';
	private const string COMMIT_B  = '1234567890abcdef1234567890abcdef12345678';
	private const string PLUGIN_ID = 'example/example.php';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private RepositorySourceGuard $source_guard;
	private string $temp_root;
	private string $fixture_root;
	private string $capture_root;
	private int $random_byte               = 1;
	private string $live_installed_version = '1.0.0';

	#[Before]
	protected function prepare_fixture(): void {
		$work_root          = sys_get_temp_dir() . '/ran-booster-return-test-' . bin2hex( random_bytes( 6 ) );
		$this->temp_root    = $work_root . '/admitted';
		$this->fixture_root = $work_root . '/fixtures';
		$this->capture_root = $work_root . '/capture';
		foreach ( array( $this->temp_root, $this->fixture_root, $this->capture_root, ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_CONTENT_DIR . '/themes', WP_PLUGIN_DIR, get_theme_root() ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated per-test fixture and WordPress temp directories.
				mkdir( $dir, 0700, true );
			}
		}
		if ( ! file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Empty WordPress file.php stub for preflight require_once.
			file_put_contents( ABSPATH . 'wp-admin/includes/file.php', "<?php\n" );
		}

		$this->reset_global_state();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_admitted_temp_root']               = $this->temp_root;
		$GLOBALS['ran_booster_admitted_filesystem_method']       = 'direct';
		$GLOBALS['ran_booster_admitted_http_calls']              = array();
		$GLOBALS['ran_booster_storage_test_options']             = array();
		$GLOBALS['ran_booster_operation_test_options']           = array();
		$GLOBALS['ran_booster_authenticated_archive_hooks']      = array();

		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test assigns the database double required by the updater lock.
		$GLOBALS['wpdb']    = $this->database;
		$this->attempts     = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-11-29 12:00:00 UTC' ),
			fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ),
			$this->createStub( Database::class )
		);
		$this->source_guard = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
	}

	#[After]
	protected function reset_global_state(): void {
		foreach ( array_keys( $GLOBALS ) as $key ) {
			if ( in_array( $key, array( 'wpdb', 'wp_current_filter', 'ran_booster_return_clean_calls' ), true )
				|| str_starts_with( $key, 'ran_booster_activity_' )
				|| str_starts_with( $key, 'ran_booster_admitted_' )
				|| str_starts_with( $key, 'ran_booster_recheck_' ) ) {
				unset( $GLOBALS[ $key ] );
			}
		}
		BoosterLogger::configure_capture( null );
		WordPressUpdaterLock::clear_retained_lock();
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		Recorder::reset();
	}

	public function test_preview_resolves_default_branch_compares_versions_and_cleans_up_disposable_zip(): void {
		$seen_credentials     = array();
		$expected_credentials = array();
		$facade               = $this->build_facade(
			provider: $this->archive_provider(
				default_branch: 'trunk',
				on_prepare: static function ( ArchiveRequest $request ) use ( &$seen_credentials ): void {
					$seen_credentials[] = array( $request->ref, $request->repository->credential_id );
				}
			),
			public_profiles: static fn ( string $code ): ?string => 'gh' === $code ? 'pub-profile-1' : null
		);

		foreach ( array(
			array( '', 'trunk', '1.2.0', 'newer' ),
			array( 'develop', 'develop', '1.0.0', 'same' ),
			array( 'legacy', 'legacy', '0.9.0', 'older' ),
		) as list( $target_branch, $expected_branch, $zip_version, $expected_relationship ) ) {
			$this->stage_zip( $zip_version );
			$preview                = $facade->preview_return_to_branch( 'plugin', self::PLUGIN_ID, 1, $target_branch );
			$expected_credentials[] = array( $expected_branch, 'pub-profile-1' );

			self::assertTrue( $preview['successful'], 'preview failed with code: ' . $preview['code'] );
			self::assertSame( $expected_branch, $preview['branch'] ?? null );
			self::assertSame( self::COMMIT_A, $preview['commit'] ?? null );
			self::assertSame( $zip_version, $preview['branch_version'] ?? null );
			self::assertSame( '1.0.0', $preview['installed_version'] ?? null );
			self::assertSame( $expected_relationship, $preview['relationship'] ?? null );
			self::assertSame( $expected_credentials, $seen_credentials );
			self::assertSame( array(), $this->remaining_temp_files(), 'Preview must delete its disposable ZIP in finally (PU-024).' );
		}
	}

	public function test_preview_rejects_invalid_branches_and_repository_identity_mismatch(): void {
		$provider_calls = 0;
		$facade         = $this->build_facade(
			provider: $this->archive_provider(
				on_prepare: static function () use ( &$provider_calls ): void {
					++$provider_calls;
				}
			)
		);

		foreach ( array( 'bad..branch', 'token=secret' ) as $invalid_branch ) {
			self::assert_failed_outcome( $facade->preview_return_to_branch( 'plugin', self::PLUGIN_ID, 1, $invalid_branch ), 'invalid_branch' );
		}
		self::assertSame( 0, $provider_calls );

		self::assert_failed_outcome(
			$this->build_facade( provider: $this->archive_provider( repository_id: 'different-repo-id' ) )->preview_return_to_branch( 'plugin', self::PLUGIN_ID, 1, '' ),
			DeploymentOutcome::CODE_PROVIDER_REPOSITORY_CHANGED
		);
	}

	#[TestWith( array( 'plugin', self::PLUGIN_ID, 'example' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example-theme', 'example-theme' ), 'theme' )]
	public function test_confirmed_return_installs_plugin_and_theme_commits_atomically_under_lock_and_creates_no_attempt_row(
		string $type,
		string $identifier,
		string $slug
	): void {
		$this->stage_zip( '1.3.0', $type );
		$seen_execution_credentials = array();
		$store                      = new RuntimeReleaseStore();
		$lock                       = new WordPressUpdaterLock();
		$lock_held_during_exec      = false;
		$lock_held_when_announced   = array();
		$transient_name             = 'plugin' === $type ? 'update_plugins' : 'update_themes';

		$GLOBALS['ran_booster_recheck_transients']    = array(
			$transient_name => (object) array(
				'last_checked' => 1700000000,
				'response'     => array( $identifier => (object) array( 'new_version' => '9.9.9' ) ),
			),
		);
		$GLOBALS['ran_booster_recheck_write_failure'] = true;
		$GLOBALS['ran_booster_recheck_deleted']       = array();

		Recorder::listen(
			static function () use ( $lock, &$lock_held_when_announced ): void {
				$lock_held_when_announced[] = null !== $lock->current_token();
			}
		);
		$result = $this->build_facade(
			package: $this->package( $type ),
			provider: $this->archive_provider(
				on_prepare: static function ( ArchiveRequest $request ) use ( &$seen_execution_credentials ): void {
					$seen_execution_credentials[] = $request->repository->credential_id;
				}
			),
			store: $store,
			executor: $this->executor(
				on_exec: static function () use ( $lock, &$lock_held_during_exec ): void {
					$lock_held_during_exec = null !== $lock->current_token();
				}
			),
			public_profiles: static fn ( string $code ): ?string => 'gh' === $code ? 'pub-profile-1' : null,
			lock: $lock
		)->return_to_branch( $type, $identifier, 1, $this->confirmation( 'develop' ) );

		self::assertTrue( $result->successful(), $type . ': ' . $result->code() );
		self::assertSame( 'branch_restored', $result->code() );
		self::assertTrue( $lock_held_during_exec );
		self::assertNull( $lock->current_token(), 'Lock must be released in finally.' );
		self::assertSame( array( null ), $seen_execution_credentials, 'Execution must NEVER use the public lookup profile.' );
		self::assertCount( 1, $store->transitions );
		self::assertSame( PackageSource::BRANCH, $store->transitions[0]['new_source'] );
		self::assertSame( 'develop', $store->transitions[0]['branch'] );
		self::assertSame( array( $transient_name ), $GLOBALS['ran_booster_recheck_deleted'], 'Failed transient rewrite must fall back to deleting the update transient.' );
		self::assertSame( array(), $this->database->rows, 'Return to Branch must create NO DeploymentAttempt row (PU-003).' );
		self::assertSame( array(), $this->remaining_temp_files() );
		self::assertSame( array( false ), $lock_held_when_announced, $type . ': announced once, after the lock is released.' );
		self::assertSame(
			array(
				array(
					'package_type'     => $type,
					'identifier'       => $identifier,
					'slug'             => $slug,
					'path'             => rtrim( 'plugin' === $type ? WP_PLUGIN_DIR : Recorder::theme_root( $identifier ), '/\\' ) . '/' . $slug,
					'source'           => 'branch',
					'trigger'          => 'switch',
					'version'          => '1.3.0',
					'previous_version' => '1.0.0',
					'branch'           => 'develop',
					'commit'           => self::COMMIT_A,
					'release_tag'      => null,
				),
			),
			Recorder::fired()
		);
	}

	#[TestWith( array( false ), 'refused' )]
	#[TestWith( array( true ), 'thrown' )]
	public function test_a_return_whose_lock_release_is_refused_or_fails_announces_nothing( bool $throws ): void {
		$this->stage_zip();
		$result = $this->build_facade( lock: $this->lock_failing_release( $throws ) )
			->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation( 'develop' ) );

		self::assert_failed_outcome( $result, 'management_state_uncertain' );
		self::assertSame( array(), Recorder::fired(), 'The action fires only once the lock is released.' );
	}

	public function test_return_to_branch_fails_closed_when_lock_release_fails_after_early_refusal_and_logs_secret_free_exceptions(): void {
		$secret = 'ghp_returnsecretcanary12345678901234567890';
		$this->with_debug_capture(
			function ( TemporaryDebugCapture $capture ) use ( $secret ): void {
				$failing_store                     = new RuntimeReleaseStore();
				$failing_store->transition_failure = new RuntimeException( 'db failed with ' . $secret );

				foreach ( array(
					array( 'management_state_uncertain', true, fn (): ReleaseTrackingResult => $this->build_facade( executor: $this->refusing_executor(), lock: $this->lock_failing_release() )->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation() ) ),
					array( 'management_state_uncertain', true, fn (): ReleaseTrackingResult => $this->build_facade( store: $failing_store )->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation() ) ),
					array(
						'branch_switch_unavailable',
						false,
						fn (): ReleaseTrackingResult => $this->build_facade(
							lock: $this->updater_lock(
								on_token_read: static function () use ( $secret ): never {
									throw new RuntimeException( 'lock token read threw ' . $secret );
								}
							)
						)->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation() ),
					),
					array(
						'branch_switch_unavailable',
						true,
						fn (): ReleaseTrackingResult => $this->build_facade(
							lock: $this->updater_lock(
								on_token_read: static fn ( int $reads, Closure $read_parent ): ?string => $reads >= 4 ? 'stolen-token' : $read_parent()
							)
						)->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation() ),
					),
				) as list( $expected_code, $needs_archive, $run ) ) {
					if ( $needs_archive ) {
						$this->stage_zip();
					}
					self::assert_failed_outcome( $run(), $expected_code );
				}

				$logged = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
				foreach ( array( '"step":"return_to_branch_transition"', '"step":"return_to_branch"', '"step":"return_to_branch_deploy"', '"exception_class":"RuntimeException"', 'BranchFailure' ) as $needle ) {
					self::assertStringContainsString( $needle, $logged );
				}
				self::assertStringNotContainsString( $secret, $logged );
			}
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_return_to_branch_invalidates_only_target_once_without_double_invalidating_update_cache(): void {
		$cleaned = array();

		foreach ( array(
			array( 'plugin', self::PLUGIN_ID, 'update_plugins', 'unrelated/unrelated.php' ),
			array( 'theme', 'example-theme', 'update_themes', 'unrelated-theme' ),
		) as list( $type, $identifier, $transient_name, $unrelated ) ) {
			$pair = static fn ( mixed $target, mixed $other ): array => array(
				$identifier => $target,
				$unrelated  => $other,
			);

			$GLOBALS['ran_booster_recheck_deleted']                       = array();
			$GLOBALS['ran_booster_recheck_set']                           = array();
			$GLOBALS['ran_booster_return_clean_calls']                    = array();
			$GLOBALS['ran_booster_recheck_transients'][ $transient_name ] = (object) array(
				'last_checked'                           => 1700000000,
				'checked'                                => $pair( '1.0.0', '2.0.0' ),
				'response'                               => $pair( (object) array( 'new_version' => '2.0.0' ), (object) array( 'new_version' => '2.5.0' ) ),
				'no_update'                              => $pair( (object) array( 'new_version' => '1.0.0' ), (object) array( 'new_version' => '2.0.0' ) ),
				'ran_wp_release_updater_metadata_offers' => $pair( array( 'checked' => '1.0.0' ), array( 'checked' => '2.0.0' ) ),
			);
			$this->stage_zip( '1.3.0', $type );

			$result = $this->build_facade( package: $this->package( $type ) )
				->return_to_branch( $type, $identifier, 1, $this->confirmation() );

			self::assertTrue( $result->successful(), $type . ': ' . $result->code() );
			self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'], 'Whole update transient must not be deleted.' );
			self::assertCount( 1, $GLOBALS['ran_booster_recheck_set'], 'Target eviction must write the update transient once.' );
			self::assertSame( array( array( $type, false ) ), $GLOBALS['ran_booster_return_clean_calls'], 'Package cache cleanup must pass clear_update_cache=false to avoid double invalidation.' );
			$stored = $GLOBALS['ran_booster_recheck_transients'][ $transient_name ];
			foreach ( array( $stored->response, $stored->no_update, $stored->ran_wp_release_updater_metadata_offers ) as $bucket ) {
				self::assertArrayNotHasKey( $identifier, $bucket );
				self::assertArrayHasKey( $unrelated, $bucket );
			}
			self::assertSame( '1.0.0', $stored->checked[ $identifier ] );
			$cleaned[] = $type;
		}
		self::assertSame( array( 'plugin', 'theme' ), $cleaned );
	}

	public function test_confirmed_return_enforces_older_consent_commit_drift_and_direct_four_arg_call(): void {
		$older_zip = $this->package_zip( 'plugin', '0.8.0' );
		$store     = new RuntimeReleaseStore();
		$facade    = $this->build_facade( store: $store );

		// 1. Unconfirmed older branch is blocked before files change; 2. Direct 4-arg call blocks older builds.
		$this->stage_archive_download( $older_zip );
		self::assert_failed_outcome( $facade->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation( 'legacy', '0.8.0', false ) ), DeploymentOutcome::CODE_DOWNGRADE_BLOCKED );
		self::assertSame( array(), $store->transitions );

		$this->stage_archive_download( $older_zip );
		self::assert_failed_outcome( $facade->return_to_branch( 'plugin', self::PLUGIN_ID, 1 ), DeploymentOutcome::CODE_DOWNGRADE_BLOCKED );

		// 3. Confirmed older branch (allow_older: true) succeeds.
		$downgrade_store = new RuntimeReleaseStore();
		$this->stage_archive_download( $older_zip );
		$downgraded = $this->build_facade( store: $downgrade_store )->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation( 'legacy', '0.8.0', true ) );
		self::assertTrue( $downgraded->successful() );
		self::assertCount( 1, $downgrade_store->transitions );
		self::assertSame( 'legacy', $downgrade_store->transitions[0]['branch'] );

		// 4. Commit drift between confirmed commit and freshly prepared archive fails closed before executor runs.
		$exec_count  = 0;
		$drift_store = new RuntimeReleaseStore();
		$this->stage_zip( '1.2.0' );
		self::assert_failed_outcome(
			$this->build_facade(
				provider: $this->archive_provider( resolved_commit: self::COMMIT_B ),
				store: $drift_store,
				executor: $this->executor(
					on_exec: static function () use ( &$exec_count ): void {
						++$exec_count;
					}
				)
			)->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation( 'main', '1.2.0' ) ),
			DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID
		);
		self::assertSame( 0, $exec_count );
		self::assertSame( array(), $drift_store->transitions );
	}

	public function test_return_recovers_subdirectory_broken_release_config_and_handles_pre_and_post_mutation_failures(): void {
		// 1. Subdirectory release package with no valid release configuration still recovers via Use branch.
		$store  = new RuntimeReleaseStore();
		$facade = $this->build_facade( package: $this->package( 'plugin', 'packages/example' ), store: $store );
		$this->stage_zip( '1.1.0', 'plugin', 'packages/example', 2 );

		$preview = $facade->preview_return_to_branch( 'plugin', self::PLUGIN_ID, 1, 'main' );
		self::assertTrue( $preview['successful'] );
		self::assertSame( '1.1.0', $preview['branch_version'] ?? null );

		$recovered = $facade->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation( 'main', '1.1.0' ) );
		self::assertTrue( $recovered->successful() );
		self::assertCount( 1, $store->transitions );
		self::assertCount( 1, Recorder::fired() );
		Recorder::reset();

		// 2. Pre-mutation failure leaves Releases untouched.
		$fail_store = new RuntimeReleaseStore();
		$this->stage_zip( '1.1.0' );
		$pre_failed = $this->build_facade( store: $fail_store, executor: $this->refusing_executor() )
			->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation( 'main', '1.1.0' ) );
		self::assertFalse( $pre_failed->successful() );
		self::assertSame( array(), $fail_store->transitions );
		self::assertSame( array(), Recorder::fired() );

		// 3. Post-deploy DB transition failure returns 'management_state_uncertain' and releases the lock.
		$uncertain_store                     = new RuntimeReleaseStore();
		$uncertain_store->transition_failure = new RuntimeException( 'db commit lost' );
		$uncertain_lock                      = new WordPressUpdaterLock();
		$this->stage_zip( '1.1.0' );
		self::assert_failed_outcome(
			$this->build_facade( store: $uncertain_store, lock: $uncertain_lock )->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation( 'main', '1.1.0' ) ),
			'management_state_uncertain'
		);
		self::assertNull( $uncertain_lock->current_token() );
		self::assertSame( array(), Recorder::fired(), 'A return whose source change rolled back announces nothing.' );
	}

	#[TestWith( array( 0 ), 'live timestamp' )]
	#[TestWith( array( 'malformed' ), 'malformed token' )]
	#[TestWith( array( '' ), 'empty option value' )]
	public function test_return_refuses_live_malformed_and_empty_locks_before_provider_or_http_calls( string|int $token_spec ): void {
		$token = is_int( $token_spec ) ? (string) ( time() + $token_spec ) : $token_spec;
		$this->database->option_rows['auto_updater.lock'] = $token;
		if ( '' === $token ) {
			$lock_query = $this->database->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', 'wp_options', 'auto_updater.lock' );
			self::assertNull( $this->database->get_var( $lock_query ), 'WordPress wpdb::get_var() returns null for empty option_value.' );
			self::assertSame( array( 'option_value' => '' ), $this->database->get_row( $lock_query, 'ARRAY_A' ) );
		}

		$provider_calls = 0;
		$store          = new RuntimeReleaseStore();
		$facade         = $this->build_facade(
			provider: $this->archive_provider(
				on_prepare: static function () use ( &$provider_calls ): void {
					++$provider_calls;
				}
			),
			store: $store
		);

		foreach ( array(
			static fn (): array => $facade->preview_return_to_branch( 'plugin', self::PLUGIN_ID, 1, 'main' ),
			static fn (): ReleaseTrackingResult => $facade->return_to_branch( 'plugin', self::PLUGIN_ID, 1 ),
		) as $run ) {
			self::assert_failed_outcome( $run(), DeploymentOutcome::CODE_LOCK_UNAVAILABLE );
			self::assertSame( 0, $provider_calls );
			self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] );
			self::assertSame( $token, $this->database->option_rows['auto_updater.lock'] );
		}
		self::assertSame( array(), $store->transitions );
	}

	public function test_return_preview_preserves_expired_lock_while_execution_reclaims_it_and_defers_locking_until_after_preview(): void {
		$lock    = new WordPressUpdaterLock();
		$expired = (string) ( time() - 7200 );
		$this->database->option_rows['auto_updater.lock'] = $expired;
		$reclaim_facade                                   = $this->build_facade( lock: $lock );

		// Read-only preview never reclaims an expired lock; execution reclaims a valid hour-old expired lock atomically.
		self::assert_failed_outcome( $reclaim_facade->preview_return_to_branch( 'plugin', self::PLUGIN_ID, 1, 'main' ), DeploymentOutcome::CODE_LOCK_UNAVAILABLE );
		self::assertSame( $expired, $this->database->option_rows['auto_updater.lock'] );

		$this->stage_zip( '1.2.0', responses: 2 );
		$reclaim_result = $reclaim_facade->return_to_branch( 'plugin', self::PLUGIN_ID, 1 );
		self::assertTrue( $reclaim_result->successful(), $reclaim_result->code() );
		self::assertFalse( $lock->is_occupied() );
		unset( $this->database->option_rows['auto_updater.lock'] );

		// O1: Programmatic 4-arg return_to_branch() runs preview BEFORE acquiring auto_updater.lock, then holds the lock during execution.
		$lock_states_during_prepare = array();
		$this->stage_zip( '1.2.0', responses: 2 );
		$o1_result = $this->build_facade(
			provider: $this->archive_provider(
				on_prepare: static function () use ( $lock, &$lock_states_during_prepare ): void {
					$lock_states_during_prepare[] = $lock->is_occupied();
				}
			),
			lock: $lock
		)->return_to_branch( 'plugin', self::PLUGIN_ID, 1 );
		self::assertTrue( $o1_result->successful(), $o1_result->code() );
		self::assertSame( array( false, true ), $lock_states_during_prepare, 'Preview must run before acquiring auto_updater.lock; execution must hold it.' );
		self::assertFalse( $lock->is_occupied() );
	}

	public function test_return_to_branch_lock_refusal_and_completion_export_in_support_report(): void {
		$this->with_debug_capture(
			function ( TemporaryDebugCapture $capture ): void {
				$provider_calls = 0;
				$store          = new RuntimeReleaseStore();
				$facade         = $this->build_facade(
					provider: $this->archive_provider(
						on_prepare: static function () use ( &$provider_calls ): void {
							++$provider_calls;
						}
					),
					store: $store
				);

				$expired_token = (string) ( time() - 7200 ) . '.' . str_repeat( '1', 27 );
				$live_token    = (string) time() . '.' . str_repeat( '2', 27 );

				// 1. Expired lock blocks preview; 2. Live lock blocks execution before provider calls or storage mutations.
				foreach ( array(
					array( $expired_token, static fn (): array => $facade->preview_return_to_branch( 'plugin', self::PLUGIN_ID, 1, 'main' ) ),
					array( $live_token, static fn (): ReleaseTrackingResult => $facade->return_to_branch( 'plugin', self::PLUGIN_ID, 1 ) ),
				) as list( $token, $run ) ) {
					$this->database->option_rows['auto_updater.lock'] = $token;
					self::assert_failed_outcome( $run(), DeploymentOutcome::CODE_LOCK_UNAVAILABLE );
					self::assertSame( 0, $provider_calls );
					self::assertSame( array(), $store->transitions );
				}

				// 3. Clearing the lock lets return_to_branch succeed and record completion.
				unset( $this->database->option_rows['auto_updater.lock'] );
				$this->stage_zip( '1.2.0', responses: 2 );
				$restored = $facade->return_to_branch( 'plugin', self::PLUGIN_ID, 1 );
				self::assertTrue( $restored->successful(), $restored->code() );
				self::assertSame( 'branch_restored', $restored->code() );

				$plugins = $this->createStub( PluginRepository::class );
				$plugins->method( 'support_snapshot' )->willReturn(
					array(
						'available' => true,
						'truncated' => false,
						'records'   => array(
							array(
								'package'           => self::PLUGIN_ID,
								'repository'        => 'acme/example',
								'branch'            => 'main',
								'provider'          => 'gh',
								'deployment_policy' => 'manual',
								'source'            => 'branch',
							),
						),
					)
				);
				$themes = $this->createStub( ThemeRepository::class );
				$themes->method( 'support_snapshot' )->willReturn(
					array(
						'available' => true,
						'truncated' => false,
						'records'   => array(),
					)
				);

				$text    = ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), plugins: $plugins, themes: $themes, capture: $capture, clock: static fn (): float => 1700000000.0 ) )->generate( array() )['text'];
				$logging = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['logging'];

				self::assertSame( 0, $logging['data']['omitted_by_sharing_policy'] );
				$entries = $logging['data']['entries'];
				self::assertCount( 3, $entries );
				foreach ( array(
					array( 'return to branch refused', 'return_to_branch_preview', 'return_to_branch_preflight', 'lock_unavailable', 'Package 1', 'GitHub' ),
					array( 'return to branch refused', 'return_to_branch', 'return_to_branch_preflight', 'lock_unavailable', 'Package 1', null ),
					array( 'return to branch completed', 'return_to_branch', 'return_to_branch_transition', 'branch_restored', 'Package 1', 'GitHub' ),
				) as $index => list( $message, $operation, $step, $outcome, $pkg, $provider ) ) {
					$expected = array(
						'message'   => $message,
						'operation' => $operation,
						'step'      => $step,
						'outcome'   => $outcome,
						'package'   => $pkg,
					);
					if ( null !== $provider ) {
						$expected['provider'] = $provider;
					}
					foreach ( $expected as $field => $value ) {
						self::assertSame( $value, $entries[ $index ][ $field ] ?? null, "Entry {$index} field {$field}" );
					}
				}

				foreach ( array( $expired_token, $live_token, self::PLUGIN_ID ) as $redacted ) {
					self::assertStringNotContainsString( $redacted, $text );
				}
			}
		);
	}

	public function test_return_to_branch_retains_lock_and_fails_closed_when_temp_backup_restore_fails(): void {
		$this->stage_zip();
		$lock   = new WordPressUpdaterLock();
		$result = $this->build_facade(
			executor: $this->executor(
				on_exec: static fn () => WordPressUpdaterLock::retain_lock(),
				failure: CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN, 'temp_backup_restore_failed' )
			),
			lock: $lock
		)->return_to_branch( 'plugin', self::PLUGIN_ID, 1, $this->confirmation() );

		self::assert_failed_outcome( $result, 'management_state_uncertain' );
		self::assertTrue( $lock->is_occupied(), 'Updater lock must stay retained after failed temp-backup restore.' );
	}

	/** @param ReleaseTrackingResult|array{successful: bool, code: string} $outcome */
	private static function assert_failed_outcome( ReleaseTrackingResult|array $outcome, string $code ): void {
		self::assertFalse( is_array( $outcome ) ? $outcome['successful'] : $outcome->successful() );
		self::assertSame( $code, is_array( $outcome ) ? $outcome['code'] : $outcome->code() );
	}

	private function stage_zip( string $version = '1.3.0', string $type = 'plugin', ?string $subdirectory = null, int $responses = 1 ): string {
		$zip = $this->package_zip( $type, $version, $subdirectory );
		$this->stage_archive_download( $zip, $responses );

		return $zip;
	}

	private function stage_archive_download( string $zip, int $responses = 1 ): void {
		$GLOBALS['ran_booster_admitted_download_fixture'] = $zip;
		$GLOBALS['ran_booster_admitted_http_responses']   = array_fill( 0, $responses, 200 );
	}

	/** @return array{branch: string, commit: string, branch_version: string, installed_version: string, allow_older: bool} */
	private function confirmation( string $branch = 'main', string $branch_version = '1.3.0', bool $allow_older = false ): array {
		return array(
			'branch'            => $branch,
			'commit'            => self::COMMIT_A,
			'branch_version'    => $branch_version,
			'installed_version' => '1.0.0',
			'allow_older'       => $allow_older,
		);
	}

	/** @param callable(TemporaryDebugCapture): void $callback */
	private function with_debug_capture( callable $callback ): void {
		$capture = new TemporaryDebugCapture( $this->capture_root . '/capture.json' );
		$capture->start();
		self::assertSame( 'active', $capture->snapshot()['state'] );
		BoosterLogger::configure_capture( $capture );
		try {
			$callback( $capture );
		} finally {
			BoosterLogger::configure_capture( null );
		}
	}

	private function lock_failing_release( bool $throws = false ): WordPressUpdaterLock {
		return $this->updater_lock(
			on_release: static fn (): bool => $throws ? throw new RuntimeException( 'lock storage failed' ) : false
		);
	}

	/**
	 * @param (Closure(int, Closure(): ?string): ?string)|null $on_token_read
	 * @param (Closure(string): bool)|null                     $on_release
	 */
	private function updater_lock( ?Closure $on_token_read = null, ?Closure $on_release = null ): WordPressUpdaterLock {
		return new class( $on_token_read, $on_release ) extends WordPressUpdaterLock {
			private int $reads = 0;

			/**
			 * @param (Closure(int, Closure(): ?string): ?string)|null $on_token_read
			 * @param (Closure(string): bool)|null                     $on_release
			 */
			public function __construct( private ?Closure $on_token_read, private ?Closure $on_release ) {
				parent::__construct();
			}

			public function current_token(): ?string {
				return null === $this->on_token_read ? parent::current_token() : ( $this->on_token_read )( ++$this->reads, fn (): ?string => parent::current_token() );
			}

			public function release( string $token ): bool {
				$released = parent::release( $token );
				return null === $this->on_release ? $released : ( $this->on_release )( $token );
			}
		};
	}

	private function refusing_executor(): WordPressCorePackageExecutor {
		return $this->executor( failure: CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_REFUSED, 'fs_unavailable' ) );
	}

	/** @param (Closure(string): ?string)|null $public_profiles */
	private function build_facade(
		?Package $package = null,
		?RepositoryProvider $provider = null,
		?RuntimeReleaseStore $store = null,
		?WordPressCorePackageExecutor $executor = null,
		?Closure $public_profiles = null,
		?WordPressUpdaterLock $lock = null
	): NativeReleaseTrackingFacade {
		$package                    ??= $this->package();
		$provider                   ??= $this->archive_provider();
		$store                      ??= new RuntimeReleaseStore();
		$executor                   ??= $this->executor();
		$lock                       ??= new WordPressUpdaterLock();
		$this->live_installed_version = (string) $package->get_version();

		$installed = function () use ( $package ): Package {
			$snapshot = $this->createStub( $package instanceof Plugin ? Plugin::class : Theme::class );
			foreach ( array(
				'get_identifier' => $package->get_identifier(),
				'get_slug'       => $package->get_slug(),
				'get_version'    => $this->live_installed_version,
			) as $method => $value ) {
				$snapshot->method( $method )->willReturn( $value );
			}

			return $snapshot;
		};

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'installed_plugin_from_file' )->willReturnCallback( $installed );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturnCallback( $installed );

		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();
		$registrar = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $registry, attempts: $this->attempts, source_guard: $this->source_guard );

		return new NativeReleaseTrackingFacade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$registry,
			public_lookup_profile: $public_profiles,
			source_guard: $this->source_guard,
			branch_executor: $executor,
			maintenance_path: $this->temp_root . '/.maintenance'
		);
	}

	/** @param (Closure(): mixed)|null $on_exec */
	private function executor( ?Closure $on_exec = null, ?CorePackageExecutionResult $failure = null ): WordPressCorePackageExecutor {
		$on_version = function ( PreparedPackageArtifact $artifact ): void {
			$version = $artifact->get_expected_version();
			if ( '' !== $version ) {
				$this->live_installed_version = $version;
			}
		};

		return new class( $on_exec, $on_version, $failure ) extends WordPressCorePackageExecutor {
			/**
			 * @param (Closure(): mixed)|null               $on_exec
			 * @param Closure(PreparedPackageArtifact):void $on_version
			 */
			public function __construct( private ?Closure $on_exec, private Closure $on_version, private ?CorePackageExecutionResult $failure ) {
				parent::__construct();
			}

			public function preflight( BranchTarget $target, PreparedPackageArtifact $artifact ): void {
				unset( $target, $artifact );
			}

			public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
				unset( $package_slug, $subdirectory, $plugin_file );
				return $this->finish( $artifact );
			}

			public function update_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $stylesheet ): CorePackageExecutionResult {
				unset( $package_slug, $subdirectory, $stylesheet );
				return $this->finish( $artifact );
			}

			private function finish( PreparedPackageArtifact $artifact ): CorePackageExecutionResult {
				if ( null === $this->failure ) {
					( $this->on_version )( $artifact );
				}
				if ( null !== $this->on_exec ) {
					( $this->on_exec )();
				}

				return $this->failure ?? CorePackageExecutionResult::succeeded();
			}
		};
	}

	/** @param (Closure(ArchiveRequest): void)|null $on_prepare */
	private function archive_provider(
		string $default_branch = 'main',
		string $resolved_commit = self::COMMIT_A,
		string $repository_id = '123456789',
		?Closure $on_prepare = null
	): RepositoryProvider {
		return new class( $default_branch, $resolved_commit, $repository_id, $on_prepare ) implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			/** @param (Closure(ArchiveRequest): void)|null $on_prepare */
			public function __construct( private string $default_branch, private string $resolved_commit, private string $repository_id, private ?Closure $on_prepare ) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/example', 'example', $this->repository_id, false, $this->default_branch, $request->credential_id );
			}

			public function prepare_archive( ArchiveRequest $request ): ProviderPreparedArchive {
				if ( null !== $this->on_prepare ) {
					( $this->on_prepare )( $request );
				}

				return new ExternalFixturePreparedArchive( 'https://api.github.com/repos/owner/example/zipball/' . rawurlencode( $request->ref ), $this->resolved_commit );
			}
		};
	}

	private function package( string $type = 'plugin', ?string $subdirectory = null ): Package {
		$package = $this->createStub( 'plugin' === $type ? Plugin::class : Theme::class );
		foreach ( array(
			'get_adoption_token'         => 'gh:123456789:11111111-1111-4111-8111-111111111111',
			'get_identifier'             => 'plugin' === $type ? self::PLUGIN_ID : 'example-theme',
			'get_slug'                   => 'plugin' === $type ? 'example' : 'example-theme',
			'get_deployment_policy'      => DeploymentPolicy::MANUAL,
			'get_source'                 => PackageSource::RELEASE_ASSET,
			'get_source_revision'        => 1,
			'get_provider_code'          => 'gh',
			'get_branch'                 => 'main',
			'get_repository'             => new ManagedRepository( 'gh', 'owner/example', '123456789', 'main', false, '' ),
			'get_provider_repository_id' => '123456789',
			'get_credential_id'          => '',
			'get_private'                => false,
			'get_version'                => '1.0.0',
			'get_subdirectory'           => $subdirectory,
		) as $method => $value ) {
			$package->method( $method )->willReturn( $value );
		}

		return $package;
	}

	private function package_zip( string $type, string $version, ?string $subdirectory = null ): string {
		$entry    = 'plugin' === $type
			? 'owner-example-abc1234/' . ( null !== $subdirectory ? trim( $subdirectory, '/' ) . '/' : '' ) . 'example.php'
			: 'owner-example-theme-abc1234/style.css';
		$contents = 'plugin' === $type
			? "<?php\n/**\n * Plugin Name: Example\n * Version: {$version}\n */\n"
			: "/*\nTheme Name: Example Theme\nVersion: {$version}\n*/\n";
		$path     = $this->fixture_root . '/ran-ret-' . $type . '-' . bin2hex( random_bytes( 6 ) ) . '.zip';
		$zip      = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$zip->addFromString( $entry, $contents );
		$zip->close();

		return $path;
	}

	/** @return list<string> */
	private function remaining_temp_files(): array {
		$found = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->temp_root, FilesystemIterator::SKIP_DOTS ) ) as $item ) {
			if ( $item instanceof SplFileInfo && $item->isFile() ) {
				$found[] = $item->getPathname();
			}
		}

		return $found;
	}
}
