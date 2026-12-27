<?php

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
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Support/PackageInstalledActionRecorder.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive as ProviderPreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Tests\WordPress\RuntimeReleaseStore;
use RAN\Theme;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use ZipArchive;

/** Contracts for Return to Branch preview, atomic execution, lock safety, cache eviction, and secret-free troubleshooting logs. */
final class ReturnToBranchExecutionTest extends TestCase {
	private const COMMIT_A = 'abcdef1234567890abcdef1234567890abcdef12';
	private const COMMIT_B = '1234567890abcdef1234567890abcdef12345678';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private RepositorySourceGuardDatabase $source_database;
	private RepositorySourceGuard $source_guard;
	private string $temp_root;
	/** @var list<string> */
	private array $fixtures                = array();
	private int $random_byte               = 1;
	private string $live_installed_version = '1.0.0';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->temp_root = sys_get_temp_dir() . '/ran-booster-return-test-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test temp directory.
		mkdir( $this->temp_root, 0700, true );
		foreach ( array( ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_CONTENT_DIR . '/themes', WP_PLUGIN_DIR, get_theme_root() ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test WP directory.
				mkdir( $dir, 0700, true );
			}
		}
		if ( ! file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated test WP file stub.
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
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test resets the WordPress hook stack between cases.
		$GLOBALS['wp_current_filter'] = array();
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		Recorder::reset();

		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test assigns the database double required by the updater lock.
		$GLOBALS['wpdb']       = $this->database;
		$this->attempts        = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-11-29 12:00:00 UTC' ),
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->createStub( Database::class )
		);
		$this->source_database = new RepositorySourceGuardDatabase();
		$this->source_guard    = new RepositorySourceGuard( $this->source_database, $this->createStub( Database::class ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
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
			$GLOBALS['ran_booster_admitted_http_responses']
		);
		Recorder::reset();
	}

	public function test_preview_resolves_default_branch_compares_versions_and_cleans_up_disposable_zip(): void {
		$seen_credentials = array();
		$provider         = $this->archive_provider(
			default_branch: 'trunk',
			on_prepare: static function ( ArchiveRequest $request ) use ( &$seen_credentials ): void {
				$seen_credentials[] = array( $request->ref, $request->repository->credential_id );
			}
		);
		$facade           = $this->build_facade(
			provider: $provider,
			public_profiles: static fn ( string $code ): ?string => 'gh' === $code ? 'pub-profile-1' : null
		);

		$expected_credentials = array();
		foreach ( array(
			array( '', 'trunk', '1.2.0', 'newer' ),
			array( 'develop', 'develop', '1.0.0', 'same' ),
			array( 'legacy', 'legacy', '0.9.0', 'older' ),
		) as list( $target_branch, $expected_branch, $zip_version, $expected_relationship ) ) {
			$this->stage_archive_download( $this->package_zip( 'plugin', $zip_version ) );
			$preview                = $facade->preview_return_to_branch( 'plugin', 'example/example.php', 1, $target_branch );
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
			$invalid = $facade->preview_return_to_branch( 'plugin', 'example/example.php', 1, $invalid_branch );
			self::assertFalse( $invalid['successful'] );
			self::assertSame( 'invalid_branch', $invalid['code'] );
		}
		self::assertSame( 0, $provider_calls );

		$mismatch = $this->build_facade( provider: $this->archive_provider( repository_id: 'different-repo-id' ) )
			->preview_return_to_branch( 'plugin', 'example/example.php', 1, '' );
		self::assertFalse( $mismatch['successful'] );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_REPOSITORY_CHANGED, $mismatch['code'] );
	}

	#[TestWith( array( 'plugin', 'example/example.php', 'example' ), 'plugin' )]
	#[TestWith( array( 'theme', 'example-theme', 'example-theme' ), 'theme' )]
	public function test_confirmed_return_installs_plugin_and_theme_commits_atomically_under_lock_and_creates_no_attempt_row(
		string $type,
		string $identifier,
		string $slug
	): void {
		$this->stage_archive_download( $this->package_zip( $type, '1.3.0' ) );
		$seen_execution_credentials = array();
		$provider                   = $this->archive_provider(
			on_prepare: static function ( ArchiveRequest $request ) use ( &$seen_execution_credentials ): void {
				$seen_execution_credentials[] = $request->repository->credential_id;
			}
		);
		$store                      = new RuntimeReleaseStore();
		$lock                       = new WordPressUpdaterLock();
		$lock_held_during_exec      = false;
		$executor                   = $this->succeeding_executor(
			static function () use ( $lock, &$lock_held_during_exec ): void {
				$lock_held_during_exec = null !== $lock->current_token();
			}
		);
		require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';
		$transient_name                               = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$GLOBALS['ran_booster_recheck_transients']    = array(
			$transient_name => (object) array(
				'last_checked' => 1700000000,
				'response'     => array( $identifier => (object) array( 'new_version' => '9.9.9' ) ),
			),
		);
		$GLOBALS['ran_booster_recheck_write_failure'] = true;
		$GLOBALS['ran_booster_recheck_deleted']       = array();
		$lock_held_when_announced                     = array();
		Recorder::listen(
			static function () use ( $lock, &$lock_held_when_announced ): void {
				$lock_held_when_announced[] = null !== $lock->current_token();
			}
		);
		$facade = $this->build_facade(
			package: $this->package( $type ),
			provider: $provider,
			store: $store,
			executor: $executor,
			public_profiles: static fn ( string $code ): ?string => 'gh' === $code ? 'pub-profile-1' : null,
			lock: $lock
		);

		try {
			$result             = $facade->return_to_branch( $type, $identifier, 1, $this->confirmation( 'develop' ) );
			$deleted_transients = $GLOBALS['ran_booster_recheck_deleted'];
		} finally {
			unset(
				$GLOBALS['ran_booster_recheck_transients'],
				$GLOBALS['ran_booster_recheck_write_failure'],
				$GLOBALS['ran_booster_recheck_deleted']
			);
		}

		self::assertTrue( $result->successful(), $type . ': ' . $result->code() );
		self::assertSame( 'branch_restored', $result->code() );
		self::assertTrue( $lock_held_during_exec );
		self::assertNull( $lock->current_token(), 'Lock must be released in finally.' );
		self::assertSame( array( null ), $seen_execution_credentials, 'Execution must NEVER use the public lookup profile.' );
		self::assertCount( 1, $store->transitions );
		self::assertSame( PackageSource::BRANCH, $store->transitions[0]['new_source'] );
		self::assertSame( 'develop', $store->transitions[0]['branch'] );
		self::assertSame( array( $transient_name ), $deleted_transients, 'Failed transient rewrite must fall back to deleting the update transient.' );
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
		$this->stage_archive_download( $this->package_zip( 'plugin', '1.3.0' ) );
		$facade = $this->build_facade( lock: $this->lock_failing_release( $throws ) );

		$result = $facade->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation( 'develop' ) );

		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertSame( array(), Recorder::fired(), 'The action fires only once the lock is released.' );
	}

	public function test_return_to_branch_fails_closed_when_lock_release_fails_after_early_refusal_and_logs_secret_free_exceptions(): void {
		$secret = 'ghp_returnsecretcanary12345678901234567890';
		$this->with_debug_capture(
			function ( TemporaryDebugCapture $capture ) use ( $secret ): void {
				// 1. Early failure under the lock still fails closed to management_state_uncertain when lock release fails.
				$this->stage_archive_download( $this->package_zip( 'plugin', '1.3.0' ) );
				$stuck_result = $this->build_facade( executor: $this->refusing_executor(), lock: $this->lock_failing_release() )
					->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation() );
				self::assertFalse( $stuck_result->successful() );
				self::assertSame( 'management_state_uncertain', $stuck_result->code() );

				// 2. Storage transition throw after deploy logs secret-free exception metadata.
				$this->stage_archive_download( $this->package_zip( 'plugin', '1.3.0' ) );
				$failing_store                     = new RuntimeReleaseStore();
				$failing_store->transition_failure = new RuntimeException( 'db failed with ' . $secret );
				$transition_result                 = $this->build_facade( store: $failing_store )
					->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation() );
				self::assertFalse( $transition_result->successful() );
				self::assertSame( 'management_state_uncertain', $transition_result->code() );

				// 3. Outer return_to_branch catch logs secret-free exception metadata when lock liveness read throws.
				$throwing_lock = new class( $secret ) extends WordPressUpdaterLock {
					public function __construct( private string $secret ) {
						parent::__construct();
					}

					public function current_token(): ?string {
						throw new RuntimeException( 'lock token read threw ' . $this->secret );
					}
				};
				$outer_result  = $this->build_facade( lock: $throwing_lock )
					->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation() );
				self::assertFalse( $outer_result->successful() );
				self::assertSame( 'branch_switch_unavailable', $outer_result->code() );

				// 4. Re-thrown BranchDeploymentLockStorageFailure inside execute_confirmed_return() logs step=return_to_branch_deploy secret-free.
				$this->stage_archive_download( $this->package_zip( 'plugin', '1.3.0' ) );
				$deploy_throw_lock = new class() extends WordPressUpdaterLock {
					private int $reads = 0;

					public function current_token(): ?string {
						++$this->reads;
						if ( $this->reads >= 4 ) {
							return 'stolen-token';
						}

						return parent::current_token();
					}
				};
				$deploy_result     = $this->build_facade( lock: $deploy_throw_lock )
					->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation() );
				self::assertFalse( $deploy_result->successful() );
				self::assertSame( 'branch_switch_unavailable', $deploy_result->code() );

				$logged = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
				foreach ( array(
					'"step":"return_to_branch_transition"',
					'"step":"return_to_branch"',
					'"step":"return_to_branch_deploy"',
					'"exception_class":"RuntimeException"',
					'BranchFailure',
				) as $needle ) {
					self::assertStringContainsString( $needle, $logged );
				}
				self::assertStringNotContainsString( $secret, $logged );
			}
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_return_to_branch_invalidates_only_target_once_without_double_invalidating_update_cache(): void {
		require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';
		$cleaned = array();

		foreach ( array(
			array( 'plugin', 'example/example.php', 'update_plugins', 'unrelated/unrelated.php' ),
			array( 'theme', 'example-theme', 'update_themes', 'unrelated-theme' ),
		) as list( $type, $identifier, $transient_name, $unrelated ) ) {
			$GLOBALS['ran_booster_recheck_deleted']                       = array();
			$GLOBALS['ran_booster_recheck_set']                           = array();
			$GLOBALS['ran_booster_return_clean_calls']                    = array();
			$GLOBALS['ran_booster_recheck_transients'][ $transient_name ] = (object) array(
				'last_checked'                           => 1700000000,
				'checked'                                => array(
					$identifier => '1.0.0',
					$unrelated  => '2.0.0',
				),
				'response'                               => array(
					$identifier => (object) array( 'new_version' => '2.0.0' ),
					$unrelated  => (object) array( 'new_version' => '2.5.0' ),
				),
				'no_update'                              => array(
					$identifier => (object) array( 'new_version' => '1.0.0' ),
					$unrelated  => (object) array( 'new_version' => '2.0.0' ),
				),
				'ran_wp_release_updater_metadata_offers' => array(
					$identifier => array( 'checked' => '1.0.0' ),
					$unrelated  => array( 'checked' => '2.0.0' ),
				),
			);
			$this->stage_archive_download( $this->package_zip( $type, '1.3.0' ) );

			$result = $this->build_facade( package: $this->package( $type ) )
				->return_to_branch( $type, $identifier, 1, $this->confirmation() );

			self::assertTrue( $result->successful(), $type . ': ' . $result->code() );
			self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'], 'Whole update transient must not be deleted.' );
			self::assertCount( 1, $GLOBALS['ran_booster_recheck_set'], 'Target eviction must write the update transient once.' );
			self::assertSame( array( array( $type, false ) ), $GLOBALS['ran_booster_return_clean_calls'], 'Package cache cleanup must pass clear_update_cache=false to avoid double invalidation.' );
			$stored = $GLOBALS['ran_booster_recheck_transients'][ $transient_name ];
			self::assertArrayNotHasKey( $identifier, $stored->response );
			self::assertArrayNotHasKey( $identifier, $stored->no_update );
			self::assertArrayNotHasKey( $identifier, $stored->ran_wp_release_updater_metadata_offers );
			self::assertArrayHasKey( $unrelated, $stored->response );
			self::assertArrayHasKey( $unrelated, $stored->no_update );
			self::assertArrayHasKey( $unrelated, $stored->ran_wp_release_updater_metadata_offers );
			self::assertSame( '1.0.0', $stored->checked[ $identifier ] );
			$cleaned[] = $type;
		}
		self::assertSame( array( 'plugin', 'theme' ), $cleaned );
	}

	public function test_confirmed_return_enforces_older_consent_commit_drift_and_direct_four_arg_call(): void {
		$older_zip = $this->package_zip( 'plugin', '0.8.0' );
		$store     = new RuntimeReleaseStore();
		$facade    = $this->build_facade( store: $store );

		// 1. Unconfirmed older branch is blocked before files change.
		$this->stage_archive_download( $older_zip );
		$blocked = $facade->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation( 'legacy', '0.8.0', false ) );
		self::assertFalse( $blocked->successful() );
		self::assertSame( DeploymentOutcome::CODE_DOWNGRADE_BLOCKED, $blocked->code() );
		self::assertSame( array(), $store->transitions );

		// 2. Direct 4-arg call previews retained branch with allow_older=false and blocks older builds.
		$this->stage_archive_download( $older_zip );
		$direct_blocked = $facade->return_to_branch( 'plugin', 'example/example.php', 1 );
		self::assertFalse( $direct_blocked->successful() );
		self::assertSame( DeploymentOutcome::CODE_DOWNGRADE_BLOCKED, $direct_blocked->code() );

		// 3. Confirmed older branch (allow_older: true) succeeds.
		$downgrade_store = new RuntimeReleaseStore();
		$this->stage_archive_download( $older_zip );
		$downgraded = $this->build_facade( store: $downgrade_store )
			->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation( 'legacy', '0.8.0', true ) );
		self::assertTrue( $downgraded->successful() );
		self::assertCount( 1, $downgrade_store->transitions );
		self::assertSame( 'legacy', $downgrade_store->transitions[0]['branch'] );

		// 4. Commit drift between confirmed commit and freshly prepared archive fails closed before executor runs.
		$exec_count  = 0;
		$drift_store = new RuntimeReleaseStore();
		$drift_fac   = $this->build_facade(
			provider: $this->archive_provider( resolved_commit: self::COMMIT_B ),
			store: $drift_store,
			executor: $this->succeeding_executor(
				static function () use ( &$exec_count ): void {
					++$exec_count;
				}
			)
		);
		$this->stage_archive_download( $this->package_zip( 'plugin', '1.2.0' ) );
		$drifted = $drift_fac->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation( 'main', '1.2.0' ) );
		self::assertFalse( $drifted->successful() );
		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID, $drifted->code() );
		self::assertSame( 0, $exec_count );
		self::assertSame( array(), $drift_store->transitions );
	}

	public function test_return_recovers_subdirectory_broken_release_config_and_handles_pre_and_post_mutation_failures(): void {
		// 1. Subdirectory release package with no valid release configuration still recovers via Use branch.
		$store  = new RuntimeReleaseStore();
		$facade = $this->build_facade( package: $this->package( 'plugin', 'packages/example' ), store: $store );
		$this->stage_archive_download( $this->package_zip( 'plugin', '1.1.0', 'packages/example' ), 2 );

		$preview = $facade->preview_return_to_branch( 'plugin', 'example/example.php', 1, 'main' );
		self::assertTrue( $preview['successful'] );
		self::assertSame( '1.1.0', $preview['branch_version'] ?? null );

		$recovered = $facade->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation( 'main', '1.1.0' ) );
		self::assertTrue( $recovered->successful() );
		self::assertCount( 1, $store->transitions );
		self::assertCount( 1, Recorder::fired() );
		Recorder::reset();

		// 2. Pre-mutation failure leaves Releases untouched.
		$fail_store = new RuntimeReleaseStore();
		$this->stage_archive_download( $this->package_zip( 'plugin', '1.1.0' ) );
		$pre_failed = $this->build_facade( store: $fail_store, executor: $this->refusing_executor() )
			->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation( 'main', '1.1.0' ) );
		self::assertFalse( $pre_failed->successful() );
		self::assertSame( array(), $fail_store->transitions );
		self::assertSame( array(), Recorder::fired() );

		// 3. Post-deploy DB transition failure returns 'management_state_uncertain' and releases the lock.
		$uncertain_store                     = new RuntimeReleaseStore();
		$uncertain_store->transition_failure = new RuntimeException( 'db commit lost' );
		$uncertain_lock                      = new WordPressUpdaterLock();
		$this->stage_archive_download( $this->package_zip( 'plugin', '1.1.0' ) );
		$uncertain = $this->build_facade( store: $uncertain_store, lock: $uncertain_lock )
			->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation( 'main', '1.1.0' ) );
		self::assertFalse( $uncertain->successful() );
		self::assertSame( 'management_state_uncertain', $uncertain->code() );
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
			store: $store,
			lock: new WordPressUpdaterLock()
		);

		$preview = $facade->preview_return_to_branch( 'plugin', 'example/example.php', 1, 'main' );
		self::assertFalse( $preview['successful'] );
		self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $preview['code'] );
		self::assertSame( 0, $provider_calls );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( $token, $this->database->option_rows['auto_updater.lock'] );

		$result = $facade->return_to_branch( 'plugin', 'example/example.php', 1 );
		self::assertFalse( $result->successful() );
		self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $result->code() );
		self::assertSame( 0, $provider_calls );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( $token, $this->database->option_rows['auto_updater.lock'] );
		self::assertSame( array(), $store->transitions );
	}

	public function test_return_preview_preserves_expired_lock_while_execution_reclaims_it_and_defers_locking_until_after_preview(): void {
		$lock    = new WordPressUpdaterLock();
		$expired = (string) ( time() - 7200 );
		$this->database->option_rows['auto_updater.lock'] = $expired;
		$reclaim_facade                                   = $this->build_facade( lock: $lock );

		// Read-only preview never reclaims an expired lock; execution reclaims a valid hour-old expired lock atomically.
		$expired_preview = $reclaim_facade->preview_return_to_branch( 'plugin', 'example/example.php', 1, 'main' );
		self::assertFalse( $expired_preview['successful'] );
		self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $expired_preview['code'] );
		self::assertSame( $expired, $this->database->option_rows['auto_updater.lock'] );

		$this->stage_archive_download( $this->package_zip( 'plugin', '1.2.0' ), 2 );
		$reclaim_result = $reclaim_facade->return_to_branch( 'plugin', 'example/example.php', 1 );
		self::assertTrue( $reclaim_result->successful(), $reclaim_result->code() );
		self::assertFalse( $lock->is_occupied() );
		unset( $this->database->option_rows['auto_updater.lock'] );

		// O1: Programmatic 4-arg return_to_branch() runs preview BEFORE acquiring auto_updater.lock, then holds the lock during execution.
		$lock_states_during_prepare = array();
		$o1_facade                  = $this->build_facade(
			provider: $this->archive_provider(
				on_prepare: static function () use ( $lock, &$lock_states_during_prepare ): void {
					$lock_states_during_prepare[] = $lock->is_occupied();
				}
			),
			lock: $lock
		);
		$this->stage_archive_download( $this->package_zip( 'plugin', '1.2.0' ), 2 );

		$o1_result = $o1_facade->return_to_branch( 'plugin', 'example/example.php', 1 );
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
					store: $store,
					lock: new WordPressUpdaterLock()
				);

				// 1. Expired lock blocks preview with zero provider calls and unchanged storage.
				$expired_token                                    = (string) ( time() - 7200 ) . '.' . str_repeat( '1', 27 );
				$this->database->option_rows['auto_updater.lock'] = $expired_token;
				$preview_refused                                  = $facade->preview_return_to_branch( 'plugin', 'example/example.php', 1, 'main' );
				self::assertFalse( $preview_refused['successful'] );
				self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $preview_refused['code'] );
				self::assertSame( 0, $provider_calls );
				self::assertSame( array(), $store->transitions );

				// 2. Live lock blocks execution before provider calls or file mutation.
				$live_token                                       = (string) time() . '.' . str_repeat( '2', 27 );
				$this->database->option_rows['auto_updater.lock'] = $live_token;
				$exec_refused                                     = $facade->return_to_branch( 'plugin', 'example/example.php', 1 );
				self::assertFalse( $exec_refused->successful() );
				self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $exec_refused->code() );
				self::assertSame( 0, $provider_calls );
				self::assertSame( array(), $store->transitions );

				// 3. Clearing the lock lets return_to_branch succeed and record completion.
				unset( $this->database->option_rows['auto_updater.lock'] );
				$this->stage_archive_download( $this->package_zip( 'plugin', '1.2.0' ), 2 );
				$restored = $facade->return_to_branch( 'plugin', 'example/example.php', 1 );
				self::assertTrue( $restored->successful(), $restored->code() );
				self::assertSame( 'branch_restored', $restored->code() );

				$plugins = $this->createStub( PluginRepository::class );
				$plugins->method( 'support_snapshot' )->willReturn(
					array(
						'available' => true,
						'truncated' => false,
						'records'   => array(
							array(
								'package'           => 'example/example.php',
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
				$report  = new SupportReport(
					new InstallationFacts( new ProviderRegistry() ),
					plugins: $plugins,
					themes: $themes,
					capture: $capture,
					clock: static fn (): float => 1700000000.0
				);
				$text    = $report->generate( array() )['text'];
				$logging = json_decode( $text, true, 512, JSON_THROW_ON_ERROR )['sections']['logging'];

				self::assertSame( 0, $logging['data']['omitted_by_sharing_policy'] );
				$entries = $logging['data']['entries'];
				self::assertCount( 3, $entries );
				$expected_entries = array(
					array(
						'message'   => 'return to branch refused',
						'operation' => 'return_to_branch_preview',
						'step'      => 'return_to_branch_preflight',
						'outcome'   => 'lock_unavailable',
						'package'   => 'Package 1',
						'provider'  => 'GitHub',
					),
					array(
						'message'   => 'return to branch refused',
						'operation' => 'return_to_branch',
						'step'      => 'return_to_branch_preflight',
						'outcome'   => 'lock_unavailable',
						'package'   => 'Package 1',
					),
					array(
						'message'   => 'return to branch completed',
						'operation' => 'return_to_branch',
						'step'      => 'return_to_branch_transition',
						'outcome'   => 'branch_restored',
						'package'   => 'Package 1',
						'provider'  => 'GitHub',
					),
				);
				foreach ( $expected_entries as $index => $expected ) {
					foreach ( $expected as $field => $value ) {
						self::assertSame( $value, $entries[ $index ][ $field ] ?? null, "Entry {$index} field {$field}" );
					}
				}

				self::assertStringNotContainsString( $expired_token, $text );
				self::assertStringNotContainsString( $live_token, $text );
				self::assertStringNotContainsString( 'example/example.php', $text );
			}
		);
	}

	private function stage_archive_download( string $zip, int $responses = 1 ): void {
		$GLOBALS['ran_booster_admitted_download_fixture'] = $zip;
		$GLOBALS['ran_booster_admitted_http_responses']   = array_fill( 0, $responses, 200 );
	}

	/** @return array{branch: string, commit: string, branch_version: string, installed_version: string, allow_older: bool} */
	private function confirmation(
		string $branch = 'main',
		string $branch_version = '1.3.0',
		bool $allow_older = false
	): array {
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
		$capture_dir = sys_get_temp_dir() . '/ran-booster-return-capture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $capture_dir, 0700, true ) );
		$capture = new TemporaryDebugCapture( $capture_dir . '/capture.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$callback( $capture );
		} finally {
			BoosterLogger::configure_capture( null );
			$this->remove_tree( $capture_dir );
		}
	}

	private function lock_failing_release( bool $throws = false ): WordPressUpdaterLock {
		return new class( $throws ) extends WordPressUpdaterLock {
			public function __construct( private bool $throws ) {
				parent::__construct();
			}

			public function release( string $token ): bool {
				parent::release( $token );
				if ( $this->throws ) {
					throw new RuntimeException( 'lock storage failed' );
				}

				return false;
			}
		};
	}

	private function refusing_executor(): WordPressCorePackageExecutor {
		return new class() extends WordPressCorePackageExecutor {
			public function preflight( \RAN\WPBranchUpdater\V1\Runtime\BranchTarget $target, PreparedPackageArtifact $artifact ): void {
				unset( $target, $artifact );
			}

			public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
				unset( $artifact, $package_slug, $subdirectory, $plugin_file );
				return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_REFUSED, 'fs_unavailable' );
			}
		};
	}

	public function test_return_to_branch_retains_lock_and_fails_closed_when_temp_backup_restore_fails(): void {
		$this->stage_archive_download( $this->package_zip( 'plugin', '1.3.0' ) );
		$lock     = new WordPressUpdaterLock();
		$executor = new class() extends WordPressCorePackageExecutor {
			public function preflight( \RAN\WPBranchUpdater\V1\Runtime\BranchTarget $target, PreparedPackageArtifact $artifact ): void {
				unset( $target, $artifact );
			}

			public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
				unset( $artifact, $package_slug, $subdirectory, $plugin_file );
				WordPressUpdaterLock::retain_lock();
				return CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN, 'temp_backup_restore_failed' );
			}
		};

		try {
			$result = $this->build_facade( executor: $executor, lock: $lock )
				->return_to_branch( 'plugin', 'example/example.php', 1, $this->confirmation() );

			self::assertFalse( $result->successful() );
			self::assertSame( 'management_state_uncertain', $result->code() );
			self::assertTrue( $lock->is_occupied(), 'Updater lock must stay retained after failed temp-backup restore.' );
		} finally {
			WordPressUpdaterLock::clear_retained_lock();
		}
	}

	/**
	 * @param (callable(string): ?string)|null $public_profiles
	 */
	private function build_facade(
		?Package $package = null,
		?RepositoryProvider $provider = null,
		?RuntimeReleaseStore $store = null,
		?WordPressCorePackageExecutor $executor = null,
		?callable $public_profiles = null,
		?WordPressUpdaterLock $lock = null
	): NativeReleaseTrackingFacade {
		$package                    ??= $this->package();
		$provider                   ??= $this->archive_provider();
		$store                      ??= new RuntimeReleaseStore();
		$executor                   ??= $this->succeeding_executor();
		$lock                       ??= new WordPressUpdaterLock();
		$this->live_installed_version = (string) $package->get_version();

		$plugins = $this->createStub( PluginRepository::class );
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
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugins,
			$themes,
			$store,
			$lock,
			$registry,
			attempts: $this->attempts,
			source_guard: $this->source_guard
		);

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

	private function installed_snapshot( Package $package ): Package {
		$snapshot = $this->createStub( $package instanceof Plugin ? Plugin::class : Theme::class );
		$snapshot->method( 'get_identifier' )->willReturn( $package->get_identifier() );
		$snapshot->method( 'get_slug' )->willReturn( $package->get_slug() );
		$snapshot->method( 'get_version' )->willReturn( $this->live_installed_version );

		return $snapshot;
	}

	private function succeeding_executor( ?callable $on_exec = null ): WordPressCorePackageExecutor {
		$on_version = function ( PreparedPackageArtifact $artifact ): void {
			$version = $artifact->get_expected_version();
			if ( '' !== $version ) {
				$this->live_installed_version = $version;
			}
		};

		return new class( $on_exec, $on_version ) extends WordPressCorePackageExecutor {
			/** @var \Closure():void|null */
			private ?\Closure $on_exec;
			/** @var \Closure(PreparedPackageArtifact):void */
			private \Closure $on_version;

			public function __construct( ?callable $on_exec, callable $on_version ) {
				parent::__construct();
				$this->on_exec    = null === $on_exec ? null : \Closure::fromCallable( $on_exec );
				$this->on_version = \Closure::fromCallable( $on_version );
			}

			public function preflight( \RAN\WPBranchUpdater\V1\Runtime\BranchTarget $target, PreparedPackageArtifact $artifact ): void {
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
				( $this->on_version )( $artifact );
				if ( null !== $this->on_exec ) {
					( $this->on_exec )();
				}

				return CorePackageExecutionResult::succeeded();
			}
		};
	}

	private function archive_provider(
		string $default_branch = 'main',
		string $resolved_commit = self::COMMIT_A,
		string $repository_id = '123456789',
		?callable $on_prepare = null
	): RepositoryProvider {
		return new class( $default_branch, $resolved_commit, $repository_id, $on_prepare ) implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			/** @var \Closure(ArchiveRequest):void|null */
			private ?\Closure $on_prepare;

			public function __construct(
				private string $default_branch,
				private string $resolved_commit,
				private string $repository_id,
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
					$this->repository_id,
					false,
					$this->default_branch,
					$request->credential_id
				);
			}

			public function prepare_archive( ArchiveRequest $request ): ProviderPreparedArchive {
				if ( null !== $this->on_prepare ) {
					( $this->on_prepare )( $request );
				}

				return new ExternalFixturePreparedArchive(
					'https://api.github.com/repos/owner/example/zipball/' . rawurlencode( $request->ref ),
					$this->resolved_commit
				);
			}
		};
	}

	private function package( string $type = 'plugin', ?string $subdirectory = null ): Package {
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$slug       = 'plugin' === $type ? 'example' : 'example-theme';
		$package    = $this->createStub( 'plugin' === $type ? Plugin::class : Theme::class );
		$package->method( 'get_adoption_token' )->willReturn( 'gh:123456789:11111111-1111-4111-8111-111111111111' );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_slug' )->willReturn( $slug );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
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
		$package->method( 'get_version' )->willReturn( '1.0.0' );
		$package->method( 'get_subdirectory' )->willReturn( $subdirectory );

		return $package;
	}

	private function package_zip( string $type, string $version, ?string $subdirectory = null ): string {
		$entry    = 'plugin' === $type
			? 'owner-example-abc1234/' . ( null !== $subdirectory ? trim( $subdirectory, '/' ) . '/' : '' ) . 'example.php'
			: 'owner-example-theme-abc1234/style.css';
		$contents = 'plugin' === $type
			? "<?php\n/**\n * Plugin Name: Example\n * Version: {$version}\n */\n"
			: "/*\nTheme Name: Example Theme\nVersion: {$version}\n*/\n";
		$path     = sys_get_temp_dir() . '/ran-ret-' . $type . '-' . bin2hex( random_bytes( 6 ) ) . '.zip';
		$zip      = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$zip->addFromString( $entry, $contents );
		$zip->close();
		$this->fixtures[] = $path;

		return $path;
	}

	/** @return list<string> */
	private function remaining_temp_files(): array {
		if ( ! is_dir( $this->temp_root ) ) {
			return array();
		}
		$found    = array();
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->temp_root, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $item ) {
			if ( $item instanceof \SplFileInfo && $item->isFile() ) {
				$found[] = $item->getPathname();
			}
		}

		return $found;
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
