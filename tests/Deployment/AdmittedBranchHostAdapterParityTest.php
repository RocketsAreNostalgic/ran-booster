<?php
/**
 * Parity tests for AdmittedBranchHostAdapter deployment lifecycle, failure ingestion, and logging.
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
require_once __DIR__ . '/../Support/PackageInstalledActionRecorder.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Support/WpThemeStub.php';

use ArrayAccess;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentFailureNotifier;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\DeploymentWorker;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\PackageOperation;
use RAN\PackageSource;
use RAN\Plugin;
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
use RAN\RepositoryProvider\StaleDeployment;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\RepositoryProvider\Support\RepositoryResolverSecretsStub;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Storage\StorageTestWpdb;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Tests\Support\PackageStorageTestRepository;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Theme;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;
use WP_Theme;
use ZipArchive;

final class AdmittedBranchHostAdapterParityTest extends TestCase {
	use AssertsExceptions;

	private const MAXIMUM_ARTIFACT_BYTES = 1048576;
	private const TOKEN_SENTINEL         = 'sntl-cred-7c1d';
	private const URL_SENTINEL           = 'sntl-token-9f3a';
	private const ADOPTION_TOKEN         = 'gh:R_example:11111111-1111-4111-8111-111111111111';
	private const COMMIT_A               = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const COMMIT_B               = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
	private const FIXED_NOW              = '2026-09-14 00:00:00 UTC';
	private const UPDATE_BASELINE        = array(
		'identifier' => 'example/example.php',
		'version'    => '1.0.0',
		'active'     => false,
	);

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private ParityPluginRepository $plugins;
	private ParityThemeRepository $themes;
	private RepositorySourceGuardDatabase $source_database;
	private RepositorySourceGuard $source_guard;
	private WordPressCorePackageExecutor $last_executor;
	private int $random_byte = 1;
	private mixed $previous_activity_options;
	private bool $had_activity_options;
	/** @var list<string> */
	private array $fixtures = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->had_activity_options                  = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$this->previous_activity_options             = $GLOBALS['ran_booster_activity_options'] ?? null;
		$GLOBALS['ran_booster_storage_test_options'] = array();
		unset( $GLOBALS['ran_booster_admitted_http_request_args'], $GLOBALS['ran_booster_admitted_http_guards'] );
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		$GLOBALS['ran_booster_worker_doing_cron']                = true;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_admitted_filesystem_method']       = 'direct';
		$GLOBALS['ran_booster_admitted_http_calls']              = array();
		$GLOBALS['ran_booster_admitted_sleeps']                  = array();
		$GLOBALS['ran_booster_admitted_http_responses']          = array( 200 );
		$GLOBALS['ran_booster_admitted_temp_root']               = sys_get_temp_dir() . '/ran-booster-admitted-parity-temp';
		$this->ensure_directory( ABSPATH . 'wp-admin/includes' );
		$this->ensure_directory( WP_CONTENT_DIR );
		$this->ensure_directory( WP_PLUGIN_DIR );
		$this->ensure_directory( (string) $GLOBALS['ran_booster_admitted_temp_root'] );
		$file = ABSPATH . 'wp-admin/includes/file.php';
		if ( ! file_exists( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			file_put_contents( $file, "<?php\n" );
		}

		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated test assigns the WordPress database double required by the updater lock.
		$GLOBALS['wpdb']        = $this->database;
		$this->attempts         = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( self::FIXED_NOW ),
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->createStub( Database::class )
		);
		$this->plugins          = new ParityPluginRepository();
		$this->themes           = new ParityThemeRepository();
		$this->source_database  = new RepositorySourceGuardDatabase();
		$this->source_guard     = new RepositorySourceGuard( $this->source_database, $this->createStub( Database::class ) );
		$this->plugins->managed = array( 'fixture' => $this->plugin() );
		Recorder::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		if ( $this->had_activity_options ) {
			$GLOBALS['ran_booster_activity_options'] = $this->previous_activity_options;
		} else {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
		foreach ( $this->fixtures as $fixture ) {
			if ( file_exists( $fixture ) || is_link( $fixture ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $fixture );
			}
		}
		$this->remove_tree( (string) ( $GLOBALS['ran_booster_admitted_temp_root'] ?? '' ) . '/ran-booster-branch-updater' );
		foreach ( array( 'new-branch', 'adopt-example' ) as $slug ) {
			$this->remove_tree( WP_PLUGIN_DIR . '/' . $slug );
		}
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['ran_booster_worker_doing_cron'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_admitted_filesystem_method'],
			$GLOBALS['ran_booster_admitted_http_calls'],
			$GLOBALS['ran_booster_admitted_http_responses'],
			$GLOBALS['ran_booster_admitted_download_fixture'],
			$GLOBALS['ran_booster_admitted_temp_root']
		);
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array() );
		Recorder::reset();
	}

	/** Construct a real Theme value object via WordPress's WP_Theme boundary without reflection. */
	public static function build_theme( string $stylesheet, string $version ): Theme {
		$had_data                                  = array_key_exists( 'ran_booster_wp_theme_stub_data', $GLOBALS );
		$previous_data                             = $GLOBALS['ran_booster_wp_theme_stub_data'] ?? null;
		$GLOBALS['ran_booster_wp_theme_stub_data'] = array(
			$stylesheet => array( 'headers' => array( 'Version' => $version ) ),
		);
		try {
			return Theme::from_wp_theme_object( new WP_Theme( $stylesheet ) );
		} finally {
			if ( $had_data ) {
				$GLOBALS['ran_booster_wp_theme_stub_data'] = $previous_data;
			} else {
				unset( $GLOBALS['ran_booster_wp_theme_stub_data'] );
			}
		}
	}

	#[DataProvider( 'overwrite_targets' )]
	public function test_target_directory_matches_word_press_destination( string $type, string $operation, bool $alternate ): void {
		$slug    = 'example';
		$request = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			$slug,
			null,
			DeploymentPolicy::AUTOMATIC,
			7,
			self::MAXIMUM_ARTIFACT_BYTES,
			installed_identifier: 'update' === $operation ? ( 'plugin' === $type ? 'example/example.php' : $slug ) : null,
			adoption_token: 'update' === $operation ? self::ADOPTION_TOKEN : null
		);
		if ( 'update' === $operation ) {
			$this->seed_management_row( (string) $request->installed_identifier );
		}
		$this->themes->managed = $this->theme( stylesheet: $slug );
		$root                  = $alternate ? sys_get_temp_dir() . '/alternate-theme-root' : \get_theme_root();
		$GLOBALS['ran_booster_parity_theme_roots'][ $slug ] = $root;
		try {
			$attempt = $this->attempts->admit_and_claim_manual( $operation, $type, 'gh', 'R_example', $request, 'main', 'branch', 'update' === $operation ? 1 : 0 );
			$adapter = $this->adapter( $attempt, new ParityRepositoryProvider( null ) );
			self::assertSame( ( 'plugin' === $type ? WP_PLUGIN_DIR : $root ) . '/' . $slug, $adapter->target_directory( $adapter->target() ) );
			self::assertTrue( $adapter->target()->allow_parent_vcs_checkout );
		} finally {
			unset( $GLOBALS['ran_booster_parity_theme_roots'] );
		}
	}

	/** @return iterable<string,array{string,string,bool}> */
	public static function overwrite_targets(): iterable {
		foreach ( array( 'install', 'update' ) as $operation ) {
			yield 'plugin ' . $operation => array( 'plugin', $operation, false );
			yield 'theme ' . $operation => array( 'theme', $operation, false );
			yield 'alternate theme ' . $operation => array( 'theme', $operation, true );
		}
	}

	#[DataProvider( 'working_copy_markers' )]
	public function test_working_copy_refuses_before_durable_mutation( string $marker, string $shape ): void {
		$this->enable_activity();
		$target = WP_PLUGIN_DIR . '/example';
		$this->ensure_directory( $target );
		$path = $target . '/' . $marker;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable target canary proves the real refusal leaves installed bytes alone.
		file_put_contents( $target . '/canary.txt', 'installed bytes remain' );
		try {
			if ( 'directory' === $shape ) {
				$this->ensure_directory( $path );
			} elseif ( 'link' === $shape ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- Deliberately dangling marker in this disposable target.
				self::assertTrue( symlink( $target . '/absent', $path ) );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable version-control marker fixture.
				file_put_contents( $path, 'gitdir: /unavailable' );
			}
			$archive  = new ParityProviderArchive( self::COMMIT_A );
			$executor = new ParityCoreExecutor();
			$adapter  = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ), executor: $executor );
			$this->download_fixture( 'example' );
			self::assertSame( DeploymentOutcome::CODE_POLICY_BLOCKED, $this->deploy( $adapter ) );
			self::assertSame( 0, $executor->calls );
			self::assertStringEqualsFile( $target . '/canary.txt', 'installed bytes remain' );
			self::assertSame( 1, $archive->cleanup_calls );
			self::assertNull( $adapter->terminal_attempt()->safe_data()['mutation_started_at'] );
			self::assertSame( DeploymentState::FAILED, $adapter->terminal_attempt()->get_state() );
			self::assertSame( 'target_is_working_copy', $this->activity_facts()['branch_refusal'] ?? null );
			self::assertStringNotContainsString( 'branch_refusal', $adapter->terminal_attempt()->get_request()->to_json() );
		} finally {
			$this->remove_tree( $target );
		}
	}

	/** @return iterable<string,array{string,string}> */
	public static function working_copy_markers(): iterable {
		foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $marker ) {
			foreach ( array( 'file', 'directory', 'link' ) as $shape ) {
				yield $marker . ' ' . $shape => array( $marker, $shape );
			}
		}
	}

	#[TestWith( array( 'plugin', 'example/example.php' ) )]
	#[TestWith( array( 'theme', 'example' ) )]
	public function test_an_update_reads_its_exact_installed_target_and_never_its_folder( string $type, string $identifier ): void {
		$adapter = $this->adapter( 'plugin' === $type ? $this->running_update() : $this->running_theme_update(), new ParityRepositoryProvider( null ) );
		$adapter->target();
		self::assertSame( $identifier, $adapter->read_target( 'installed' )['identifier'] ?? null );
		self::assertSame( 0, $this->plugins->folder_lookups + $this->themes->folder_lookups );
	}

	public function test_an_update_refuses_a_case_only_drift_of_its_installed_theme(): void {
		$adapter = $this->adapter( $this->running_theme_update(), new ParityRepositoryProvider( null ) );
		$adapter->target();
		// A case-insensitive filesystem answers the admitted stylesheet with the folder's other case.
		$this->themes->installed_case = 'Example';
		$this->expectException( RuntimeException::class );
		$adapter->read_target( 'installed' );
	}

	public function test_theme_working_copy_refusal_retains_the_same_closed_fact(): void {
		$this->enable_activity();
		$attempt = $this->running_theme_update();
		$target  = \get_theme_root() . '/example';
		$this->ensure_directory( $target . '/.git' );
		$this->download_theme_fixture();
		$adapter = $this->adapter( $attempt, $this->archive_provider() );
		try {
			self::assertSame( 'policy_blocked', $this->deploy( $adapter ) );
			$facts = json_decode( (string) $this->database->activity_rows[1]['facts'], true );
			self::assertSame( 'target_is_working_copy', $facts['branch_refusal'] ?? null );
			self::assertNull( $adapter->terminal_attempt()->safe_data()['mutation_started_at'] );
			self::assertDirectoryExists( $target . '/.git' );
		} finally {
			$this->remove_tree( $target );
		}
	}

	#[TestWith( array( true ) )]
	#[TestWith( array( false ) )]
	public function test_working_copy_observation_does_not_survive_ambiguous_lock_release( bool $storage ): void {
		$this->enable_activity();
		$target = WP_PLUGIN_DIR . '/example';
		$this->ensure_directory( $target . '/.git' );
		$adapter = $this->adapter( $this->running_update(), $this->archive_provider() );
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = $storage ? 'DELETE FROM `wp_options`' : null;
		$this->database->zero_query_contains = $storage ? null : 'DELETE FROM `wp_options`';
		try {
			$caught = self::assert_throws(
				BranchFailure::class,
				fn (): string => $this->deploy( $adapter ),
				'Ambiguous ownership cannot commit a working-copy refusal.'
			);
			self::assertTrue( $caught->ambiguous );
			self::assertSame( $storage ? FailureReason::LOCK_STORAGE : FailureReason::LOCK_RELEASE, $caught->reason );
			self::assertSame( 'running', $this->database->rows[0]['state'] );
			self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
			self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		} finally {
			$this->remove_tree( $target );
		}
	}

	#[TestWith( array( 'valid' ) )]
	#[TestWith( array( 'cleanup' ) )]
	#[TestWith( array( 'other' ) )]
	#[TestWith( array( 'success' ) )]
	#[TestWith( array( 'fenced' ) )]
	public function test_reason_journal_omits_superseded_other_and_post_fence_reasons( string $scenario ): void {
		$this->enable_activity();
		$attempt = $this->running_update();
		if ( 'fenced' === $scenario ) {
			$attempt = $this->attempts->mark_mutation_started( $attempt->get_id() );
			self::assertInstanceOf( DeploymentAttempt::class, $attempt );
		}
		$adapter = $this->adapter( $attempt, new ParityRepositoryProvider( null ) );
		$reason  = 'other' === $scenario ? FailureReason::LOCK_HELD : FailureReason::TARGET_IS_WORKING_COPY;
		$lines   = $this->captured_logs(
			static fn () => $adapter->finish(
				'success' === $scenario ? Outcome::DEPLOYED : Outcome::POLICY_BLOCKED,
				$reason,
				'Authorization: Bearer secret-canary',
				'cleanup' === $scenario
			)
		);
		$facts   = $this->activity_facts();
		self::assertSame( 'valid' === $scenario ? 'target_is_working_copy' : null, $facts['branch_refusal'] ?? null );
		self::assertSame( 'valid' === $scenario ? 1 : 0, substr_count( $lines, '"branch_refusal":"target_is_working_copy"' ) );
		self::assertArrayNotHasKey( 'branch_detail', $facts );
		self::assertStringNotContainsString( 'secret-canary', $lines );
		self::assertStringNotContainsString( 'branch_detail', $lines );
	}

	public function test_reasoned_finish_commit_failure_leaves_no_fact_or_finished_log(): void {
		$this->enable_activity();
		$adapter                     = $this->adapter( $this->running_update(), new ParityRepositoryProvider( null ) );
		$this->database->fail_commit = true;
		$lines                       = $this->captured_logs(
			static function () use ( $adapter ): void {
				$caught = self::assert_throws(
					BranchFailure::class,
					static fn () => $adapter->finish( Outcome::POLICY_BLOCKED, FailureReason::TARGET_IS_WORKING_COPY ),
					'Expected durability failure on commit error.'
				);
				self::assertTrue( $caught->ambiguous );
				self::assertSame( FailureReason::DURABILITY_UNCERTAIN, $caught->reason );
			}
		);
		self::assertSame( 'running', $this->database->rows[0]['state'] );
		self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
		self::assertStringNotContainsString( 'attempt finished', $lines );
	}

	#[TestWith( array( false ) )]
	#[TestWith( array( true ) )]
	public function test_manual_refinement_failure_uses_fresh_settlement_transaction( bool $settlement_fails ): void {
		$this->enable_activity();
		$target = WP_PLUGIN_DIR . '/example';
		$this->ensure_directory( $target . '/.git' );
		$this->download_fixture( 'example' );
		$archive                         = new ParityProviderArchive( self::COMMIT_A );
		$this->database->on_lock_release = function () use ( $settlement_fails, $archive ): void {
			self::assertSame( 1, $archive->cleanup_calls );
			self::assertSame( array(), glob( (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/ran-booster-branch-updater/*' ) );
			$this->database->queries                       = array();
			$this->database->deadlock_next_management_lock = true;
			$this->database->fail_commit                   = $settlement_fails;
		};
		$executor                        = new ParityCoreExecutor();
		$coordinator                     = $this->coordinator( new ParityRepositoryProvider( $archive ), executor: $executor );
		$this->seed_management_row( 'example/example.php' );
		$command = $this->manual_update_command();
		$result  = null;
		$caught  = null;
		try {
			$lines = $this->captured_logs(
				static function () use ( $coordinator, $command, $settlement_fails, &$result, &$caught ): void {
					if ( $settlement_fails ) {
						$caught = self::assert_throws(
							DeploymentStorageFailure::class,
							static fn () => $coordinator->execute_manual( $command ),
							'Settlement failure must throw DeploymentStorageFailure.'
						);
						return;
					}
					$result = $coordinator->execute_manual( $command );
				}
			);
			self::assertSame( 1, $this->database->automatic_rollbacks, $lines );
			$queries  = $this->database->queries;
			$rollback = array_search( 'ROLLBACK', $queries, true );
			self::assertIsInt( $rollback, implode( '\n', $queries ) . '\n' . $lines );
			self::assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), array_values( array_filter( array_slice( $queries, 0, $rollback + 1 ), static fn ( string $query ): bool => in_array( $query, array( 'START TRANSACTION', 'ROLLBACK', 'COMMIT' ), true ) ) ) );
			self::assertSame( array(), preg_grep( '/^UPDATE .*SET (?:state|status) =/', array_slice( $queries, 0, $rollback ) ) );
			$settlement = array_slice( $queries, $rollback + 1 );
			self::assertContains( 'START TRANSACTION', $settlement );
			self::assertContains( 'COMMIT', $settlement );
			self::assertSame( 1, preg_match_all( "/^UPDATE .*SET state = 'failed'/m", implode( "\n", $settlement ) ) );
			self::assertSame( 1, preg_match_all( "/^UPDATE .*SET status = 'failed'/m", implode( "\n", $settlement ) ) );
			self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
			self::assertStringNotContainsString( 'target_is_working_copy', $lines );
			self::assertNull( $this->database->rows[0]['mutation_started_at'] );
			self::assertSame( 0, $executor->calls );
			self::assertSame( 1, $archive->cleanup_calls );
			self::assertSame( array(), $this->database->option_rows );
			self::assertDirectoryExists( $target . '/.git' );
			self::assertStringNotContainsString( 'Deadlock', $lines );
			self::assertStringContainsString( '"exception_class":"RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure"', $lines );
			self::assertStringContainsString( '"exception_code":"0"', $lines );
			self::assertStringContainsString( $this->database->rows[0]['correlation_id'], $lines );
			if ( $settlement_fails ) {
				self::assertInstanceOf( DeploymentStorageFailure::class, $caught );
				self::assertTrue( $caught->is_left_running() );
				self::assertNull( $result );
				self::assertSame( 'running', $this->database->rows[0]['state'] );
				self::assertSame( 'running', $this->activity_facts()['deployment_state'] );
				self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
				self::assertStringNotContainsString( 'attempt reconciled as stopped', $lines );
				self::assertStringNotContainsString( 'attempt finished', $lines );
			} else {
				self::assertNull( $caught );
				self::assertIsArray( $result );
				self::assertSame( 'worker_stopped', $result['outcome_code'] );
				self::assertSame( 'failed', $this->database->rows[0]['state'] );
				self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] );
				self::assertSame( 1, substr_count( $lines, 'attempt reconciled as stopped' ) );
				self::assertStringNotContainsString( 'attempt finished', $lines );
				$this->database->on_lock_release = null;
				[ $healthy, $healthy_lines ]     = $this->capture_with_logs( static fn (): array => $coordinator->execute_manual( $command ) );
				self::assertSame( 'policy_blocked', $healthy['outcome_code'] );
				self::assertNotSame( $result['correlation_id'], $healthy['correlation_id'] );
				self::assertSame( 1, substr_count( $healthy_lines, 'attempt finished' ), $healthy_lines );
				self::assertSame( 1, preg_match( '/attempt finished \{[^\n]*"outcome_code":"policy_blocked"[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $healthy_lines ), $healthy_lines );
				$facts = json_decode( (string) $this->database->activity_rows[1]['facts'], true );
				self::assertSame( 'target_is_working_copy', $facts['branch_refusal'] ?? null );
			}
		} finally {
			$this->remove_tree( $target );
		}
	}

	public function test_cron_working_copy_refusal_keeps_one_fact_and_one_repository_log(): void {
		require_once __DIR__ . '/../Portability/WpPusherCoexistenceWordPressFunctions.php';
		$this->enable_activity();
		$target = WP_PLUGIN_DIR . '/example';
		$this->ensure_directory( $target . '/.git' );
		try {
			$this->download_fixture( 'example' );
			$attempt                          = $this->running_webhook_update( self::COMMIT_A );
			$this->database->rows[0]['state'] = 'queued';
			$executor                         = new ParityCoreExecutor();
			$coordinator                      = $this->coordinator( $this->archive_provider(), executor: $executor );
			$worker                           = new DeploymentWorker( $this->attempts, $coordinator, new WordPressWorkerWakeup( $this->attempts ) );
			$lines                            = $this->captured_logs(
				static function () use ( $worker ): void {
					self::assertSame( 'processed', $worker->run_once()['status'] );
				}
			);
			self::assertSame( 'target_is_working_copy', $this->activity_facts()['branch_refusal'] ?? null );
			self::assertSame( $attempt->get_id(), $this->activity_facts()['deployment_attempt_id'] ?? null );
			self::assertSame( 1, substr_count( $lines, '"branch_refusal":"target_is_working_copy"' ) );
			self::assertSame( 0, $executor->calls );
			self::assertSame( array(), Recorder::fired(), 'A working copy installs nothing, so nothing is announced.' );
			self::assertDirectoryExists( $target . '/.git' );
		} finally {
			$this->remove_tree( $target );
		}
	}

	public function test_missing_target_ancestor_marker_and_composer_metadata_do_not_refuse(): void {
		$target = WP_PLUGIN_DIR . '/example';
		$marker = WP_PLUGIN_DIR . '/.git';
		self::assertDirectoryDoesNotExist( $target );
		self::assertFileDoesNotExist( $marker );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Ancestor marker is deliberately outside the disposable package target.
		file_put_contents( $marker, 'ancestor' );
		try {
			foreach ( array( false, true ) as $metadata ) {
				if ( $metadata ) {
					$this->ensure_directory( $target );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Composer metadata alone is a negative working-copy control.
					file_put_contents( $target . '/composer.json', '{}' );
				}
				$executor                  = new ParityCoreExecutor();
				$executor->after_execution = function (): void {
					$this->plugins->managed['fixture'] = $this->plugin( version: '2.0.0' );
				};
				$adapter                   = $this->adapter( $this->running_update(), $this->archive_provider(), executor: $executor );
				$this->download_fixture( 'example' );
				self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->deploy( $adapter ) );
				self::assertSame( 1, $executor->calls );
				$this->plugins->managed['fixture'] = $this->plugin();
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test's ancestor marker.
			unlink( $marker );
			$this->remove_tree( $target );
		}
	}

	public function test_guarded_github_archive_retains_post_download_head_authority_until_runner_verification(): void {
		$commit = '0123456789abcdef0123456789abcdef01234567';
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( $this->github_repository_response(), $this->github_sha_response( $commit ) )
		);
		$this->download_fixture( 'example' );
		$executor = $this->upgrading_plugin_executor();
		$adapter  = $this->adapter( $this->running_update(), $this->guarded_github_provider(), executor: $executor );
		$outcome  = $this->deploy( $adapter );

		self::assertSame(
			DeploymentOutcome::CODE_DEPLOYED,
			$outcome,
			sprintf(
				'Expected post-cleanup head verification before mutation; got outcome=%s resolved_ref=%s mutation_started_at=%s executor_calls=%d.',
				$outcome,
				(string) ( $this->database->rows[0]['resolved_ref'] ?? '' ),
				null === ( $this->database->rows[0]['mutation_started_at'] ?? null ) ? 'null' : 'set',
				$executor->calls
			)
		);
		self::assertSame( 1, $executor->calls );
		self::assertSame( $commit, $this->database->rows[0]['resolved_ref'] );
		self::assertNotNull( $this->database->rows[0]['mutation_started_at'] );
	}

	public function test_guarded_private_manual_initial_install_rechecks_after_archive_cleanup(): void {
		$commit   = '1234567890abcdef1234567890abcdef12345678';
		$executor = $this->upgrading_plugin_executor();
		$adapter  = $this->private_github_install_adapter( $commit, 'github-resolution-token-canary', $executor );

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->deploy( $adapter ) );
		self::assertSame( $commit, $this->database->rows[0]['resolved_ref'] );
		self::assertSame( 1, $executor->calls );
		self::assertNotNull( $this->database->rows[0]['mutation_started_at'] );
	}

	/** @return iterable<string, array{list<int|array<string,mixed>>,list<bool>}> */
	public static function private_archive_requests(): iterable {
		$redirect = self::redirect_response( 'https://example.test/download.zip' );
		$limited  = self::status_with_retry_after( 429, '0' );
		yield 'initial retry' => array( array( $limited, 200 ), array( true, true ) );
		yield 'ordinary redirect' => array( array( $redirect, 200 ), array( true, false ) );
		yield 'redirect after initial retry' => array( array( $limited, $redirect, 200 ), array( true, true, false ) );
		yield 'transient on redirect' => array( array( $redirect, $limited, 200 ), array( true, false, false ) );
	}

	/**
	 * @param list<int|array<string,mixed>> $responses
	 * @param list<bool>                    $expected_auth
	 */
	#[DataProvider( 'private_archive_requests' )]
	public function test_guarded_github_archive_scopes_authorization_to_initial_request_and_retry( array $responses, array $expected_auth ): void {
		$adapter                                        = $this->private_github_install_adapter();
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
		$adapter->acquire_archive()->cleanup();

		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		$calls = $GLOBALS['ran_booster_admitted_http_calls'];
		self::assertCount( count( $expected_auth ), $calls );
		$expected_url = 'https://api.github.com/repos/owner/install-plugin/zipball/' . self::COMMIT_A;
		foreach ( $expected_auth as $index => $authenticated ) {
			self::assertSame( $authenticated, hash_equals( 'Bearer ' . self::TOKEN_SENTINEL, $calls[ $index ]['arguments']['headers']['Authorization'] ?? '' ) );
			self::assertSame( $expected_url, $calls[ $index ]['url'] );
			if ( is_array( $responses[ $index ] ) ) {
				$expected_url = $responses[ $index ]['headers']['location'] ?? $expected_url;
			}
			self::assertSame( $authenticated, isset( $calls[ $index ]['arguments']['headers']['Authorization'] ) );
		}
	}

	/** @return iterable<string, array{list<int|array<string,mixed>>,list<bool>,int}> */
	public static function refused_second_redirects(): iterable {
		$redirect = self::redirect_response( 'https://example.test/download.zip' );
		$back     = self::redirect_response( 'https://api.github.com/repos/owner/install-plugin/zipball/' . self::COMMIT_A, 307 );
		$limited  = self::status_with_retry_after( 429, '0' );
		yield 'anonymous redirect back to the initial URL' => array( array( $redirect, $back, 200 ), array( true, false ), 307 );
		yield 'second redirect after a retry of the first' => array( array( $redirect, $limited, $redirect, 200 ), array( true, false, false ), 302 );
	}

	/**
	 * @param list<int|array<string,mixed>> $responses
	 * @param list<bool>                    $expected_auth
	 */
	#[DataProvider( 'refused_second_redirects' )]
	public function test_guarded_github_archive_never_requests_a_second_redirect( array $responses, array $expected_auth, int $status ): void {
		$adapter                                        = $this->private_github_install_adapter();
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
		$lines = $this->captured_logs(
			fn () => $this->assert_prepare_fails(
				$adapter,
				null,
				DeploymentOutcome::from_provider_failure( new RuntimeException( '', $status ) )->get_code(),
				'A second archive redirect must be refused.'
			)
		);

		$calls = $GLOBALS['ran_booster_admitted_http_calls'];
		self::assertCount( count( $expected_auth ), $calls );
		foreach ( $expected_auth as $index => $authenticated ) {
			self::assertSame( $authenticated, isset( $calls[ $index ]['arguments']['headers']['Authorization'] ) );
		}
		self::assertStringContainsString( '"event":"archive_redirect_limit"', $lines );
		self::assertStringContainsString( '"http_status":"' . $status . '"', $lines );
		self::assertStringNotContainsString( 'example.test', $lines );
	}

	/** @return iterable<string, array{mixed, bool}> */
	public static function redirect_headers(): iterable {
		yield 'ordinary raw fields' => array( "Accept: application/zip\r\nX-Example: one\n two", true );
		yield 'ordinary map' => array( array( 'Accept' => 'application/zip' ), true );
		yield 'raw authorization field' => array( "Accept: application/zip\r\naUtHoRiZaTiOn: fixture", false );
		yield 'authorization map' => array( array( 'AUTHORIZATION' => 'fixture' ), false );
		yield 'repeated authorization field' => array( array( 'Authorization' => array( 'fixture', 'fixture' ) ), false );
		yield 'raw private-token field' => array( "Accept: application/zip\r\npRiVaTe-ToKeN: fixture", false );
		yield 'private-token map' => array( array( 'PRIVATE-TOKEN' => 'fixture' ), false );
		yield 'repeated private-token field' => array( array( 'Private-Token' => array( 'fixture', 'fixture' ) ), false );
		yield 'unsupported header representation' => array( new stdClass(), false );
	}

	#[DataProvider( 'redirect_headers' )]
	public function test_redirect_requires_inspectable_anonymous_headers( mixed $headers, bool $allowed ): void {
		$adapter = $this->adapter( $this->running_update(), $this->archive_provider() );
		$this->download_fixture( 'example' );
		$redirect = 'https://example.test/download.zip';
		\RAN\RepositoryProvider\add_filter(
			'http_request_args',
			static function ( array $arguments, string $url ) use ( $redirect, $headers ): array {
				if ( $url === $redirect ) {
					$arguments['headers'] = $headers;
				}
				return $arguments;
			}
		);
		$GLOBALS['ran_booster_admitted_http_responses'] = array( self::redirect_response( $redirect ), 200 );
		if ( $allowed ) {
			$adapter->acquire_archive()->cleanup();
		} else {
			$this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, DeploymentOutcome::CODE_ARCHIVE_URL_INVALID, 'Disallowed redirect headers must refuse.' );
		}
		self::assertCount( $allowed ? 2 : 1, $GLOBALS['ran_booster_admitted_http_calls'] );
	}

	/** @return iterable<string, array{string, mixed}> */
	public static function retry_stream_changes(): iterable {
		yield 'stream disabled' => array( 'stream', false );
		yield 'destination changed' => array( 'filename', 'other-fixture' );
		yield 'automatic redirects enabled' => array( 'redirection', 1 );
		yield 'request identity removed' => array( 'ran_booster_stream', null );
		yield 'byte limit changed' => array( 'limit_response_size', 1 );
	}

	#[DataProvider( 'retry_stream_changes' )]
	public function test_changed_retry_stream_preserves_the_transient_before_transport( string $field, mixed $value ): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		\RAN\RepositoryProvider\add_filter(
			'http_request_args',
			static function ( array $args ) use ( $field, $value ): array {
				if ( array() !== $GLOBALS['ran_booster_admitted_http_calls'] ) {
					$args[ $field ] = $value;
				}
				return $args;
			}
		);
		$GLOBALS['ran_booster_admitted_http_responses'] = array( self::status_with_retry_after( 429, '0' ), 404 );
		$this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, 'Changed stream configuration must refuse the retry.' );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_nested_request_with_matching_arguments_leaves_the_owned_retry_available(): void {
		$adapter = $this->private_github_install_adapter();
		$nested  = false;
		\RAN\RepositoryProvider\add_filter(
			'http_request_args',
			static function ( array $args, string $url ) use ( &$nested ): array {
				if ( ! $nested && 1 === count( $GLOBALS['ran_booster_admitted_http_calls'] ) ) {
					$nested = true;
					\RAN\Deployment\wp_safe_remote_get( $url, $args );
				}
				return $args;
			},
			5
		);
		$GLOBALS['ran_booster_admitted_http_responses'] = array( self::status_with_retry_after( 429, '0' ), 304, 200 );
		$adapter->acquire_archive()->cleanup();
		$calls = $GLOBALS['ran_booster_admitted_http_calls'];
		self::assertCount( 3, $calls );
		self::assertTrue( isset( $calls[0]['arguments']['headers']['Authorization'] ) );
		self::assertFalse( isset( $calls[1]['arguments']['headers']['Authorization'] ) );
		self::assertTrue( isset( $calls[2]['arguments']['headers']['Authorization'] ) );
	}

	public function test_private_archive_preserves_transient_when_retry_authorization_fails(): void {
		$adapter = $this->private_github_install_adapter();
		// A conflicting header prevents the one-use authorizer from signing the second request.
		$GLOBALS['ran_booster_admitted_http_request_args'] = static function (): void {
			\RAN\RepositoryProvider\add_filter(
				'http_request_args',
				static function ( array $arguments ): array {
					$arguments['headers']['Authorization'] = 'fixture-conflict';
					return $arguments;
				},
				5
			);
		};
		$GLOBALS['ran_booster_admitted_http_responses']    = array( self::status_with_retry_after( 429, '0' ), 404 );
		$this->assert_prepare_fails( $adapter, null, DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, 'The refused retry must preserve the original throttle.' );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_private_provider_without_retry_authority_stops_on_the_initial_transient(): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->adapter( $this->running_install( 'example', is_private: true, credential_id: 'fixture' ), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( self::status_with_retry_after( 503, '0' ), 404 );
		$this->assert_prepare_fails(
			$adapter,
			null,
			DeploymentOutcome::from_provider_failure( new RuntimeException( '', 503 ) )->get_code(),
			'Private archive without fresh authorization must retain the transient outcome.'
		);
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_sleeps'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	#[TestWith( array( 'abcdef0123456789abcdef0123456789abcdef01', DeploymentOutcome::CODE_DEPLOYED, 1 ), 'unchanged head deploys' )]
	#[TestWith( array( '1234567890abcdef1234567890abcdef12345678', DeploymentOutcome::CODE_STALE_EVENT, 0 ), 'stale head refuses before mutation' )]
	public function test_guarded_webhook_head_recheck_after_archive_cleanup( string $recheck_commit, string $expected_outcome, int $expected_executor_calls ): void {
		$commit = 'abcdef0123456789abcdef0123456789abcdef01';
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->github_repository_response(),
				$this->github_branch_response( $commit ),
				$this->github_repository_response(),
				$this->github_branch_response( $recheck_commit ),
			)
		);
		$this->download_fixture( 'example' );
		$executor = 1 === $expected_executor_calls ? $this->upgrading_plugin_executor() : new ParityCoreExecutor();
		$adapter  = $this->adapter( $this->running_webhook_update( $commit ), $this->guarded_github_provider(), executor: $executor );

		self::assertSame( $expected_outcome, $this->deploy( $adapter ) );
		self::assertCount( 4, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		self::assertSame( $expected_executor_calls, $executor->calls );
		self::assertSame( $commit, $this->database->rows[0]['resolved_ref'] );
		if ( 0 === $expected_executor_calls ) {
			self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		}
	}

	public function test_coordinator_preserves_initial_identity_and_refuses_wrong_archive_main(): void {
		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$provider = new ParityRepositoryProvider( $archive );
		$this->download_fixture( 'example' );
		$result = $this->coordinator( $provider )->execute_manual( $this->manual_install_command() );
		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'example/Main.php', DeploymentRequest::from_json( (string) $this->database->rows[0]['request_json'] )->expected_identifier );
		self::assertSame( 0, $this->plugins->adopt_calls );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_initial_identity_survives_admission_and_blocks_wrong_installed_main_file(): void {
		$attempt = $this->running_install( 'example', expected_identifier: 'example/Main.php' );
		self::assertSame( 'example/Main.php', $attempt->get_request()->expected_identifier );
		self::assertNull( $attempt->get_request()->installed_identifier );
		$adapter = $this->adapter( $attempt, new ParityRepositoryProvider( null ) );
		$target  = $adapter->target();
		self::assertSame( 'example/Main.php', $target->expected_identifier );
		$this->plugins->installed = $this->plugin();
		self::assert_throws(
			RuntimeException::class,
			static fn () => $adapter->read_target( 'installed' ),
			'A different installed main file must refuse.',
			'The installed package identity is unavailable.'
		);
		self::assertFalse( $adapter->adopt_managed( 'example/example.php' ) );
		self::assertSame( 0, $this->plugins->adopt_calls );
	}

	public function test_initial_identity_is_rechecked_when_it_changes_after_installed_observation(): void {
		$adapter = $this->adapter( $this->running_install( 'example', expected_identifier: 'example/Main.php' ), new ParityRepositoryProvider( null ) );
		$adapter->target();
		$this->plugins->installed = $this->plugin( identifier: 'example/Main.php' );
		self::assertSame( 'example/Main.php', $adapter->read_target( 'installed' )['identifier'] ?? null );
		$this->plugins->installed = $this->plugin( identifier: 'example/other.php' );
		self::assertFalse( $adapter->adopt_managed( 'example/Main.php' ) );
		self::assertSame( 0, $this->plugins->adopt_calls );
	}

	public function test_webhook_admission_rejects_explicit_historical_selection_without_acknowledgement(): void {
		$request = new DeploymentRequest( 'owner/repo', null, false, 'main', 'repo', null, DeploymentPolicy::AUTOMATIC, null, selected_commit: self::COMMIT_A );
		$before  = $this->database->rows;
		self::assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->attempts->admit_webhook_batch(
				'gh',
				'historical-delivery',
				str_repeat( 'b', 64 ),
				array(
					array(
						'operation'               => 'update',
						'package_type'            => 'plugin',
						'provider_repository_id'  => 'repo-id',
						'requested_ref'           => self::COMMIT_A,
						'package_source'          => 'branch',
						'package_source_revision' => 1,
						'request'                 => $request,
					),
				)
			),
			'Webhooks cannot request historical acquisition.'
		);
		self::assertSame( $before, $this->database->rows );
	}

	public function test_historical_mode_refuses_version_one_provider_before_preparation(): void {
		$provider = new ParityRepositoryProvider( null );
		$adapter  = $this->adapter( $this->running_update( self::COMMIT_A ), $provider );
		$failure  = self::assert_throws(
			BranchFailure::class,
			static fn () => $adapter->target(),
			'Unsupported historical acquisition must refuse.'
		);
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, $failure->outcome );
		self::assertSame( 0, $provider->prepare_calls );
	}

	public function test_historical_archive_keeps_tracking_branch_and_requires_exact_resolved_commit(): void {
		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$provider = new ParityRepositoryProvider( $archive, 2 );
		$attempt  = $this->running_update( self::COMMIT_A );
		self::assertSame( self::COMMIT_A, $attempt->get_request()->selected_commit );
		self::assertSame( 'main', $attempt->get_request()->configured_branch );
		$adapter = $this->adapter( $attempt, $provider );
		$this->download_fixture( 'example' );
		$target = $adapter->target();
		// Updates enforce exact selected_commit while keeping allow_downgrade disabled.
		self::assertSame( self::COMMIT_A, $target->selected_commit );
		self::assertFalse( $target->allow_downgrade );
		$artifact = $adapter->acquire_archive();
		self::assertNotNull( $provider->last_request );
		self::assertSame( self::COMMIT_A, $provider->last_request->selected_commit );
		self::assertSame( self::COMMIT_A, $provider->last_request->ref );
		self::assertNull( $provider->last_request->expected_branch );
		$artifact->cleanup();
	}

	#[TestWith( array( self::COMMIT_B, '0.0.1', DeploymentOutcome::CODE_DOWNGRADE_BLOCKED ), 'older selected commit refused as downgrade' )]
	#[TestWith( array( self::COMMIT_A, '2.0.0', 'installed_version_mismatch' ), 'historical selection checks installed postconditions' )]
	public function test_historical_selection_postconditions( string $commit, string $fixture_version, string $expected_outcome ): void {
		$archive  = new ParityProviderArchive( $commit );
		$provider = new ParityRepositoryProvider( $archive, 2 );
		$this->download_fixture( 'example', $fixture_version );
		$outcome = $this->coordinator( $provider )->execute_claimed( $this->running_update( $commit ) );
		self::assertSame( $expected_outcome, $outcome->get_code() );
		self::assertSame( $commit, $provider->last_request?->selected_commit );
		self::assertSame( 'main', (string) $this->plugins->managed['fixture']->get_branch() );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_historical_wrong_resolved_commit_cleans_before_download(): void {
		$archive = new ParityProviderArchive( self::COMMIT_B );
		$adapter = $this->adapter( $this->running_update( self::COMMIT_A ), new ParityRepositoryProvider( $archive, 2 ) );
		$this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID, 'A different resolved commit must refuse.' );
		self::assertSame( 1, $archive->cleanup_calls );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] );
	}

	public function test_concrete_provider_download_is_bounded_and_cleans_after_success(): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );

		$artifact = $adapter->acquire_archive();

		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		$arguments = $GLOBALS['ran_booster_admitted_http_calls'][0]['arguments'];
		self::assertTrue( $arguments['stream'] );
		self::assertTrue( $arguments['reject_unsafe_urls'] );
		self::assertSame( self::MAXIMUM_ARTIFACT_BYTES + 1, $arguments['limit_response_size'] );
		self::assertSame( 1, $archive->cleanup_calls );
		$artifact->cleanup();
	}

	public function test_the_download_guard_marks_its_request_arguments_sensitive(): void {
		$adapter = $this->adapter( $this->running_update(), $this->archive_provider() );
		$this->download_fixture( 'example' );
		$marked = array();
		$GLOBALS['ran_booster_admitted_http_request_args'] = static function () use ( &$marked ): void {
			// Irreducible parameter-attribute inspection: PHP exposes #[SensitiveParameter] on closures only via reflection.
			foreach ( $GLOBALS['ran_booster_admitted_http_guards'] ?? array() as $guard ) {
				$parameter = ( new \ReflectionFunction( $guard ) )->getParameters()[1];
				$marked[]  = array( $parameter->getName(), array() !== $parameter->getAttributes( SensitiveParameter::class ) );
			}
		};

		$adapter->acquire_archive()->cleanup();

		self::assertSame( array( array( 'arguments', true ) ), $marked );
	}

	#[TestWith( array( 503, '2' ) )]
	#[TestWith( array( 429, '5' ) )]
	public function test_concrete_provider_download_retries_transient_status_before_success( int $status, string $retry_after ): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( self::status_with_retry_after( $status, $retry_after ), 200 );

		$artifact = $adapter->acquire_archive();

		self::assertCount( 2, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( array( (int) $retry_after ), $GLOBALS['ran_booster_admitted_sleeps'] );
		self::assertSame( 1, $archive->cleanup_calls );
		$artifact->cleanup();
	}

	/** @return iterable<string, array{list<int|array<string, mixed>>, string, int, list<int>}> */
	public static function download_refusals(): iterable {
		$limited     = DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED;
		$unavailable = DeploymentOutcome::from_provider_failure( new RuntimeException( '', 503 ) )->get_code();
		yield 'rate limit: 403 with an exhausted quota' => array( array( self::http_response( 403, array( 'x-ratelimit-remaining' => '0' ) ) ), $limited, 1, array() );
		yield 'rate limit: 403 with Retry-After' => array( array( self::status_with_retry_after( 403, '30' ) ), $limited, 1, array() );
		yield 'plain 403 stays access denied' => array( array( self::http_response( 403, array( 'x-ratelimit-remaining' => '12' ) ) ), DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED, 1, array() );
		yield '429 beyond the cap is not waited for' => array( array( self::status_with_retry_after( 429, '60' ) ), $limited, 1, array() );
		yield '429 with no header is not retried' => array( array( 429 ), $limited, 1, array() );
		yield '503 with no header is not retried' => array( array( 503 ), $unavailable, 1, array() );
		yield '503 with a non-numeric Retry-After is not retried' => array( array( self::status_with_retry_after( 503, 'Wed, 21 Oct 2026 07:28:00 GMT' ) ), $unavailable, 1, array() );
		yield '429 retried once at the cap, then refused' => array( array( self::status_with_retry_after( 429, '5' ), self::status_with_retry_after( 429, '5' ) ), $limited, 2, array( 5 ) );
	}

	/**
	 * @param list<int|array<string, mixed>> $responses
	 * @param list<int>                      $sleeps
	 */
	#[DataProvider( 'download_refusals' )]
	public function test_concrete_provider_download_refuses_rate_limits_and_unbounded_retries( array $responses, string $code, int $calls, array $sleeps ): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;

		$this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, $code, 'The download must be refused.' );

		self::assertCount( $calls, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( $sleeps, $GLOBALS['ran_booster_admitted_sleeps'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	#[TestWith( array( self::MAXIMUM_ARTIFACT_BYTES + 1, DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE ), 'over the limit' )]
	#[TestWith( array( self::MAXIMUM_ARTIFACT_BYTES, DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID ), 'at the limit' )]
	public function test_concrete_provider_download_over_the_size_limit_is_too_large_not_corrupt( int $bytes, string $code ): void {
		$adapter = $this->adapter( $this->running_update(), $this->archive_provider() );
		$path    = $this->download_fixture( 'example' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		file_put_contents( $path, str_repeat( 'a', $bytes ) );

		// An at-limit file passes the size check and then fails as an invalid ZIP, never as too large.
		$this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, $code, 'Expected size-boundary refusal.' );
	}

	/** @return iterable<string, array{list<int|string>, ?string, string, int}> */
	public static function concrete_provider_download_failures(): iterable {
		yield 'wp_error transport failure' => array( array( 'wp_error' ), null, DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED, 1 );
		yield 'terminal 404 response' => array( array( 404 ), null, DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING, 1 );
		yield 'unsafe plain HTTP archive URL' => array( array( 200 ), 'http://example.test/archive.zip', DeploymentOutcome::CODE_ARCHIVE_URL_INVALID, 0 );
	}

	/** @param list<int|string> $responses */
	#[DataProvider( 'concrete_provider_download_failures' )]
	public function test_concrete_provider_download_maps_failures_and_cleans( array $responses, ?string $url, string $expected_outcome, int $expected_calls ): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		if ( null !== $url ) {
			$archive->url = $url;
		}
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;

		$this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, $expected_outcome, 'Admitted archive acquisition must fail.' );
		self::assertCount( $expected_calls, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	/** @return iterable<string, array{list<int|array<string, mixed>>, ?string, string}> */
	public static function credentialed_download_failures(): iterable {
		$signed    = 'https://cdn.example.test/signed.zip?token=' . self::URL_SENTINEL;
		$redirect  = self::redirect_response( $signed );
		$invalid   = DeploymentOutcome::CODE_ARCHIVE_URL_INVALID;
		$transport = array(
			'ran_booster_test_wp_error' => true,
			'response'                  => array( 'code' => 0 ),
			'message'                   => 'cURL error 6: could not resolve ' . $signed,
		);
		yield 'WP_Error message carrying the signed URL' => array( array( $transport ), null, DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED );
		yield '302 with a token query, then 404' => array( array( $redirect, 404 ), null, DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING );
		yield '302 with a token query, then 503' => array( array( $redirect, 503 ), null, DeploymentOutcome::from_provider_failure( new RuntimeException( '', 503 ) )->get_code() );
		yield 'a second redirect' => array( array( $redirect, $redirect, 200 ), null, DeploymentOutcome::from_provider_failure( new RuntimeException( '', 302 ) )->get_code() );
		yield 'redirect to plain HTTP with a token' => array( array( self::redirect_response( 'http://cdn.example.test/a.zip?token=' . self::URL_SENTINEL ) ), null, $invalid );
		yield 'redirect with userinfo' => array( array( self::redirect_response( 'https://user:' . self::URL_SENTINEL . '@cdn.example.test/a.zip' ) ), null, $invalid );
		yield 'initial URL with userinfo and a token' => array( array(), 'https://user:' . self::URL_SENTINEL . '@example.test/a.zip?token=' . self::URL_SENTINEL, $invalid );
		yield '403 whose body and headers carry the sentinel' => array(
			array(
				self::http_response(
					403,
					array(
						'x-ratelimit-remaining' => '12',
						'x-detail'              => $signed,
					),
					$signed
				),
			),
			null,
			DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED,
		);
	}

	/** @param list<int|array<string, mixed>> $responses */
	#[DataProvider( 'credentialed_download_failures' )]
	public function test_failed_download_keeps_credentialed_urls_out_of_every_sink( array $responses, ?string $url, string $code ): void {
		$this->enable_activity();
		$archive = new ParityProviderArchive( self::COMMIT_A );
		if ( null !== $url ) {
			$archive->url = $url;
		}
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
		[ $outcome, $lines ]                            = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $this->running_update() )
		);

		self::assertSame( $code, $outcome->get_code() );
		self::assertSame( $code, $this->database->rows[0]['outcome_code'] );
		$this->assert_sentinel_absent_from_sinks( self::URL_SENTINEL, $lines, $outcome );
	}

	/** @param list<int|array<string, mixed>> $responses */
	#[DataProvider( 'credentialed_download_failures' )]
	public function test_failed_download_exception_carries_only_the_closed_code( array $responses, ?string $url, string $code ): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		if ( null !== $url ) {
			$archive->url = $url;
		}
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;

		$failure = $this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, $code, 'The download must be refused.' );
		self::assertNull( $failure->getPrevious() );
		self::assertStringNotContainsString( self::URL_SENTINEL, $failure->getMessage() . $failure->getTraceAsString() );
	}

	/** @return array<string, array{?string, string, string, string}> */
	public static function validator_causes(): array {
		return array(
			'not a zip'        => array( "not a zip /private/path token=abc\n", DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID, '0', 'RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure' ),
			'no plugin header' => array( null, DeploymentOutcome::CODE_PACKAGE_PLUGIN_MISSING, '0', 'RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure' ),
		);
	}

	#[DataProvider( 'validator_causes' )]
	public function test_validator_causes_map_to_reserved_outcomes_and_log_only_class_and_code( ?string $bytes, string $outcome, string $code, string $logged_class ): void {
		$adapter = $this->adapter( $this->running_update(), $this->archive_provider() );
		if ( null === $bytes ) {
			$this->write_zip_fixture( array( 'example/example.php' => "<?php\n" ) );
		} else {
			$path = $this->download_fixture( 'example' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			file_put_contents( $path, $bytes );
		}
		$lines = $this->captured_logs(
			fn () => $this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, $outcome, 'The invalid archive must be refused.' )
		);
		self::assertStringContainsString( '"exception_class":"' . $logged_class . '","exception_code":"' . $code . '"', $lines );
		self::assertStringNotContainsString( 'private', $lines );
		self::assertStringNotContainsString( 'token=abc', $lines );
		self::assertStringNotContainsString( 'not a readable', $lines );
	}

	public function test_post_mutation_managed_snapshot_drift_finishes_interrupted(): void {
		$executor                 = new ParityCoreExecutor();
		$adapter                  = $this->adapter( $this->running_update(), $this->archive_provider(), executor: $executor );
		$this->plugins->installed = $this->plugin( version: '2.0.0' );
		$this->download_fixture( 'example' );
		$executor->after_execution = function (): void {
			$this->plugins->managed = array( 'fixture' => $this->plugin( repository: 'other/example' ) );
		};

		$code = $this->deploy( $adapter );

		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $code );
		self::assertSame( 1, $executor->calls );
		self::assertSame( DeploymentState::NEEDS_ATTENTION->value, $this->database->rows[0]['state'] );
		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $this->database->rows[0]['outcome_code'] );
	}

	public function test_repository_source_owner_appearing_after_preparation_blocks_mutation(): void {
		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$executor = new ParityCoreExecutor();
		$adapter  = $this->adapter( $this->running_install( 'new-branch' ), new ParityRepositoryProvider( $archive ), executor: $executor );
		$this->download_fixture( 'new-branch' );
		$archive->on_cleanup = function (): void {
			$this->source_database->rows[] = (object) array(
				'type'                   => '2',
				'package'                => 'release-theme',
				'source'                 => PackageSource::RELEASE_ASSET->value,
				'provider'               => 'gh',
				'provider_repository_id' => 'R_install_plugin',
			);
		};

		$code = $this->deploy( $adapter );

		self::assertSame( DeploymentOutcome::CODE_REPOSITORY_SOURCE_CONFLICT, $code );
		self::assertSame( 0, $executor->calls );
		self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_exact_replacement_lock_token_is_preserved_and_attempt_remains_running(): void {
		$adapter = $this->adapter( $this->running_update(), $this->archive_provider() );

		$caught = self::assert_throws(
			BranchFailure::class,
			fn () => $adapter->with_lock(
				function (): void {
					$this->database->option_rows['auto_updater.lock'] = '1777777777';
				}
			),
			'Replacing the exact updater-lock token must fail closed.'
		);
		self::assertTrue( $caught->ambiguous );
		self::assertSame( FailureReason::LOCK_RELEASE, $caught->reason );
		self::assertSame( '1777777777', $this->database->option_rows['auto_updater.lock'] );
		self::assertSame( DeploymentState::RUNNING->value, $this->database->rows[0]['state'] );
	}

	public function test_lock_release_storage_failure_leaves_attempt_running(): void {
		$adapter                             = $this->adapter( $this->running_update(), $this->archive_provider() );
		$this->database->fail_query_contains = 'DELETE FROM `wp_options`';

		$caught = self::assert_throws(
			BranchFailure::class,
			static fn () => $adapter->with_lock( static fn (): string => 'mutated' ),
			'A storage failure while releasing the updater lock must remain ambiguous.'
		);
		self::assertTrue( $caught->ambiguous );
		self::assertSame( FailureReason::LOCK_STORAGE, $caught->reason );
		self::assertSame( DeploymentState::RUNNING->value, $this->database->rows[0]['state'] );
		self::assertArrayHasKey( 'auto_updater.lock', $this->database->option_rows );
	}

	public function test_successful_coordinator_run_is_unchanged_and_logs_no_throw(): void {
		$executor = $this->upgrading_plugin_executor();
		$this->download_fixture( 'example' );
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $this->archive_provider(), executor: $executor )->execute_claimed( $this->running_update() )
		);

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome->get_code() );
		self::assertSame( DeploymentState::SUCCEEDED->value, $this->database->rows[0]['state'] );
		self::assertStringNotContainsString( 'deployment execution threw', $lines );
	}

	/** @return iterable<string, array{string}> */
	public static function deployed_branch_routes(): iterable {
		yield 'manual install' => array( 'manual' );
		yield 'reinstall from the queue' => array( 'reinstall' );
		yield 'push delivery' => array( 'push' );
	}

	#[DataProvider( 'deployed_branch_routes' )]
	public function test_a_deployed_branch_route_announces_one_install_after_the_updater_lock_is_released( string $route ): void {
		$lock_held = array();
		Recorder::listen(
			function () use ( &$lock_held ): void {
				$lock_held[] = array_key_exists( 'auto_updater.lock', $this->database->option_rows );
			}
		);
		$executor = $this->upgrading_plugin_executor();
		$this->download_fixture( 'example' );
		$coordinator = $this->coordinator( $this->archive_provider(), executor: $executor );

		$code = match ( $route ) {
			'manual' => $coordinator->execute_manual(
				$this->manual_install_command(
					array(
						'provider_repository_id' => 'R_install_plugin',
						'repository'             => 'owner/install-plugin',
						'expected_identifier'    => 'example/example.php',
						'credential_id'          => 'credential-token-sentinel',
					)
				)
			)['outcome_code'],
			'reinstall' => $coordinator->execute_claimed( $this->running_update() )->get_code(),
			default => $coordinator->execute_claimed( $this->running_webhook_update( self::COMMIT_A ) )->get_code(),
		};

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $code );
		self::assertSame( array( false ), $lock_held, 'The listener runs once, after the updater lock row is gone.' );
		self::assertSame(
			array(
				array(
					'package_type'     => 'plugin',
					'identifier'       => 'example/example.php',
					'slug'             => 'example',
					'path'             => rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example',
					'source'           => 'branch',
					'trigger'          => 'reinstall' === $route ? 'manual' : $route,
					'version'          => '2.0.0',
					'previous_version' => 'manual' === $route ? null : '1.0.0',
					'branch'           => 'main',
					'commit'           => self::COMMIT_A,
					'release_tag'      => null,
				),
			),
			Recorder::fired()
		);
		self::assertStringNotContainsString( 'credential-token-sentinel', (string) wp_json_encode( Recorder::fired() ) );
	}

	public function test_a_deployed_branch_theme_announces_its_theme_folder(): void {
		$attempt = $this->running_theme_update();
		$this->download_theme_fixture();
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->themes->managed = $this->theme( version: '2.0.0' );
		};

		$outcome = $this->coordinator( $this->archive_provider(), executor: $executor )->execute_claimed( $attempt );

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome->get_code() );
		$fired = Recorder::fired();
		self::assertCount( 1, $fired );
		self::assertSame( 'theme', $fired[0]['package_type'] );
		self::assertSame( 'example', $fired[0]['identifier'] );
		self::assertSame( rtrim( Recorder::theme_root( 'example' ), '/\\' ) . '/example', $fired[0]['path'] );
		self::assertSame( array( '1.0.0', '2.0.0', 'manual' ), array( $fired[0]['previous_version'], $fired[0]['version'], $fired[0]['trigger'] ) );
	}

	public function test_a_failed_or_unverified_branch_deployment_announces_nothing(): void {
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new RuntimeException( 'expired credential', 401 );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, $this->coordinator( $provider )->execute_claimed( $this->running_webhook_update() )->get_code() );
		self::assertSame( array(), Recorder::fired() );

		// The files were written, but the installed version is not the archive's, so the install is not a success.
		$this->database->rows = array();
		$this->download_fixture( 'example' );
		self::assertSame( DeploymentOutcome::CODE_INSTALLED_VERSION_MISMATCH, $this->coordinator( $this->archive_provider() )->execute_claimed( $this->running_update() )->get_code() );
		self::assertSame( array(), Recorder::fired() );
	}

	public function test_a_throwing_listener_leaves_the_branch_deployment_succeeded_and_is_logged(): void {
		Recorder::listen(
			static function (): never {
				throw new DomainException( 'token=listener-secret-sentinel' );
			}
		);
		$executor = $this->upgrading_plugin_executor();
		$this->download_fixture( 'example' );
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $this->archive_provider(), executor: $executor )->execute_claimed( $this->running_update() )
		);

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome->get_code() );
		self::assertSame( DeploymentState::SUCCEEDED->value, $this->database->rows[0]['state'] );
		self::assertArrayNotHasKey( 'auto_updater.lock', $this->database->option_rows );
		self::assertStringContainsString( 'package installed listener failed', $lines );
		self::assertStringNotContainsString( 'deployment execution threw', $lines );
		self::assertStringNotContainsString( 'listener-secret-sentinel', $lines );
	}

	/** @return iterable<string, array{string, string, DeploymentState, bool, ?string}> */
	public static function storage_throw_settlement_cases(): iterable {
		yield 'lock release storage failure settles interrupted' => array(
			'DELETE FROM `wp_options`',
			DeploymentOutcome::CODE_INTERRUPTED,
			DeploymentState::NEEDS_ATTENTION,
			true,
			'"exception_class":"RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure"',
		);
		yield 'mutation start record failure settles worker_stopped' => array(
			'SET mutation_started_at',
			DeploymentOutcome::CODE_WORKER_STOPPED,
			DeploymentState::FAILED,
			false,
			null,
		);
	}

	#[DataProvider( 'storage_throw_settlement_cases' )]
	public function test_storage_throw_during_execution_settles_and_logs_without_message_text(
		string $fail_query,
		string $expected_outcome,
		DeploymentState $expected_state,
		bool $mutation_started,
		?string $expected_class_fragment
	): void {
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = $fail_query;
		[ $outcome, $lines ]                 = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $this->archive_provider() )->execute_claimed( $this->running_update() )
		);

		self::assertSame( $expected_outcome, $outcome->get_code() );
		self::assertSame( $expected_state->value, $this->database->rows[0]['state'] );
		self::assertSame( $expected_outcome, $this->database->rows[0]['outcome_code'] );
		if ( ! $mutation_started ) {
			self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		}
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		self::assertStringContainsString( 'deployment execution threw', $lines );
		if ( null !== $expected_class_fragment ) {
			self::assertStringContainsString( $expected_class_fragment, $lines );
		}
		self::assertStringNotContainsString( 'database details must not escape', $lines );
	}

	public function test_webhook_attempt_settled_after_a_throw_is_notified_once(): void {
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
		$notifier                            = new ParityFailureNotifier( $this->database );

		$outcome = $this->coordinator( $this->archive_provider(), $notifier )->execute_claimed( $this->running_webhook_update( self::COMMIT_A ) );

		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $outcome->get_code(), (string) $this->database->rows[0]['outcome_code'] );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		self::assertCount( 1, $notifier->attempts );
		self::assertSame( 'needs_attention', $notifier->stored_states[0] );
	}

	public function test_unattended_cron_bulk_failure_notifies_but_interactive_manual_reinstall_does_not(): void {
		$this->enable_activity();
		$provider                  = $this->archive_provider();
		$provider->prepare_failure = new RuntimeException( 'upstream outage', 502 );
		$notifier                  = new ParityFailureNotifier( $this->database );
		$coordinator               = $this->coordinator( $provider, $notifier );

		// Queued bulk reinstall executed via cron (execute_claimed) notifies on failure.
		$bulk_outcome = $coordinator->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentState::FAILED, $bulk_outcome->get_state() );
		self::assertCount( 1, $notifier->attempts );
		self::assertSame( 'manual', $notifier->attempts[0]->safe_data()['source'] );

		// Single interactive manual reinstall (execute_manual) does not invoke the failure email notifier.
		$this->seed_management_row( 'example/example.php' );
		$manual = $coordinator->execute_manual( $this->manual_update_command() );
		self::assertSame( 'failed', $manual['status'] );
		self::assertCount( 1, $notifier->attempts, 'Single interactive manual Reinstall must not trigger failure emails.' );
	}

	public function test_reconcile_review_and_activity_failure_share_transaction(): void {
		$this->enable_activity();
		$attempt = $this->running_update();
		$this->attempts->mark_mutation_started( $attempt->get_id() );
		$attention = $this->attempts->reconcile_confirmed_stopped( $attempt->get_id(), runner_throw: true );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		$failure = self::assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->running_update(),
			'Unresolved automatic settlement must block another attempt.'
		);
		self::assertSame( $attention->get_id(), $failure->get_active_attempt()['id'] ?? null );
		$this->attempts->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
	}

	public function test_activity_write_failure_rolls_back_automatic_settlement(): void {
		$this->enable_activity();
		$attempt                             = $this->running_update();
		$this->database->fail_query_contains = "SET status = 'failed'";
		self::assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->attempts->reconcile_confirmed_stopped( $attempt->get_id(), runner_throw: true ),
			'Activity failure must roll back the attempt.'
		);
		self::assertSame( 'running', $this->database->rows[0]['state'] );
		self::assertSame( 'running', $this->activity_facts()['deployment_state'] ?? null );
		self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
	}

	public function test_manual_execution_records_throw_settlement_without_message(): void {
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = "SET state = 'failed'";
		$this->database->query_failure       = new ParityRunnerException( 'token=secret-shaped-private-value', 42 );
		$result                              = $this->coordinator( $this->archive_provider() )->execute_manual( $this->manual_install_command() );
		self::assertSame( 'worker_stopped', $result['outcome_code'] );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		self::assertStringNotContainsString( 'secret-shaped-private-value', implode( ' ', $result ) );
	}

	public function test_cron_worker_records_throw_settlement_for_queued_manual_attempt(): void {
		require_once __DIR__ . '/../Portability/WpPusherCoexistenceWordPressFunctions.php';
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->running_update();
		$this->database->rows[0]['state']    = 'queued';
		$this->database->fail_query_contains = 'SET mutation_started_at';
		$coordinator                         = $this->coordinator( $this->archive_provider() );
		$worker                              = new DeploymentWorker( $this->attempts, $coordinator, new WordPressWorkerWakeup( $this->attempts ) );
		$result                              = $worker->run_once();
		self::assertSame( 'processed', $result['status'] );
		self::assertSame( 'worker_stopped', $this->database->rows[0]['outcome_code'] );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
	}

	/** @return array<string,array{Throwable,bool}> */
	public static function thrown_classes(): array {
		return array(
			'namespaced' => array( new ParityRunnerException( 'token=secret-shaped-private-value', 42 ), true ),
			'anonymous'  => array( new class( 'token=secret-shaped-private-value', 42 ) extends RuntimeException {}, false ),
			'overlong'   => array( new LongExceptionXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX( 'token=secret-shaped-private-value', 42 ), false ),
		);
	}

	#[DataProvider( 'thrown_classes' )]
	public function test_throwing_runner_does_not_expose_message_or_prevent_settlement( Throwable $failure, bool $class_is_safe ): void {
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = "SET state = 'succeeded'";
		$this->database->query_failure       = $failure;
		$executor                            = $this->upgrading_plugin_executor();
		$attempt                             = $this->running_update();
		[ $outcome, $lines ]                 = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $this->archive_provider(), executor: $executor )->execute_claimed( $attempt )
		);
		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $outcome->get_code() );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null, $lines );
		self::assertStringNotContainsString( 'secret-shaped-private-value', $lines . (string) \RAN\Activity\wp_json_encode( $this->database->activity_rows ) );
		self::assertStringContainsString( $attempt->get_correlation_id(), $lines );
		self::assertStringContainsString( '"exception_code":"42"', $lines );
		if ( $class_is_safe ) {
			self::assertStringContainsString( '"exception_class":"RAN\\\\Tests\\\\Deployment\\\\ParityRunnerException"', $lines );
		}
	}

	public function test_row_already_settled_by_someone_else_keeps_the_original_failure(): void {
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
		$executor                            = new ParityCoreExecutor();
		$executor->after_execution           = function (): void {
			$this->database->rows[0]['state']        = DeploymentState::FAILED->value;
			$this->database->rows[0]['outcome_code'] = DeploymentOutcome::CODE_WORKER_STOPPED;
			$this->database->rows[0]['finished_at']  = '2026-09-14 00:00:00';
		};
		$coordinator                         = $this->coordinator( $this->archive_provider(), executor: $executor );
		$attempt                             = $this->running_update();
		$caught                              = self::assert_throws(
			BranchFailure::class,
			static fn () => $coordinator->execute_claimed( $attempt ),
			'Already-settled row must rethrow the original lock storage failure.'
		);
		self::assertTrue( $caught->ambiguous );
		self::assertSame( FailureReason::LOCK_STORAGE, $caught->reason );
		$before = $this->database->rows[0];
		self::assertSame( DeploymentOutcome::CODE_WORKER_STOPPED, $before['outcome_code'] );
		self::assertSame( DeploymentState::FAILED->value, $before['state'] );
	}

	public function test_unwritable_attempt_row_is_reported_left_running_with_fixed_text_only(): void {
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = 'UPDATE `wp_ran_booster_deployment_attempts`';
		$attempt                             = $this->running_update();
		$coordinator                         = $this->coordinator( $this->archive_provider() );
		[ $caught, $lines ]                  = $this->capture_with_logs(
			static fn (): DeploymentStorageFailure => self::assert_throws(
				DeploymentStorageFailure::class,
				static fn () => $coordinator->execute_claimed( $attempt ),
				'Unwritable attempt row must throw DeploymentStorageFailure.'
			)
		);

		self::assertTrue( $caught->is_left_running() );
		self::assertSame( $attempt->get_correlation_id(), $caught->get_active_correlation_id() );
		self::assertSame( DeploymentState::RUNNING->value, $this->database->rows[0]['state'] );
		self::assertStringContainsString( 'deployment attempt left running', $lines );
		self::assertStringNotContainsString( 'database details must not escape', $lines );
	}

	public function test_single_file_plugin_is_rejected_before_provider_contact(): void {
		$this->plugins->managed = array( 'fixture' => $this->plugin( identifier: 'example.php' ) );
		$provider               = $this->archive_provider();

		$outcome = $this->coordinator( $provider )->execute_claimed( $this->running_update() );

		self::assertSame( DeploymentOutcome::CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED, $outcome->get_code() );
		self::assertSame( 0, $provider->prepare_calls );
		self::assertSame( DeploymentState::FAILED->value, $this->database->rows[0]['state'] );
	}

	#[TestWith( array( true, DeploymentOutcome::CODE_DEPLOYED, DeploymentState::SUCCEEDED ), 'exact conflict remains verified success' )]
	#[TestWith( array( false, DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, DeploymentState::NEEDS_ATTENTION ), 'mismatched conflict becomes persistence uncertain' )]
	public function test_adoption_conflict_resolution( bool $exact, string $expected_outcome, DeploymentState $expected_state ): void {
		$slug    = 'adopt-example';
		$adapter = $this->adapter(
			$this->running_install( $slug, DeploymentPolicy::MANUAL ),
			$this->archive_provider(),
			executor: new ParityCoreExecutor()
		);
		$this->download_fixture( $slug );
		$this->plugins->installed       = $this->plugin(
			identifier: $slug . '/' . $slug . '.php',
			version: '2.0.0',
			repository: 'owner/install-plugin',
			repository_id: 'R_install_plugin',
			policy: DeploymentPolicy::MANUAL
		);
		$this->plugins->by_identifier   = $this->plugin(
			identifier: $slug . '/' . $slug . '.php',
			version: '2.0.0',
			repository: $exact ? 'owner/install-plugin' : 'owner/other',
			repository_id: $exact ? 'R_install_plugin' : 'R_other',
			policy: DeploymentPolicy::MANUAL
		);
		$this->plugins->adoption_result = PackageMutationResult::conflict(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_adoption_conflict',
			'Existing package management data was found.'
		);

		self::assertSame( $expected_outcome, $this->deploy( $adapter ) );
		self::assertSame( $expected_state->value, $this->database->rows[0]['state'] );
		self::assertSame( 1, $this->plugins->adopt_calls );
	}

	public function test_terminal_webhook_failure_notifies_only_after_durable_finish(): void {
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new RuntimeException( 'expired credential', 401 );
		$notifier                  = new ParityFailureNotifier( $this->database );

		$outcome = $this->coordinator( $provider, $notifier )->execute_claimed( $this->running_webhook_update() );

		self::assertSame( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, $outcome->get_code() );
		self::assertCount( 1, $notifier->attempts );
		self::assertSame( 'failed', $notifier->stored_states[0] );
		self::assertSame( DeploymentState::FAILED, $notifier->attempts[0]->get_state() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, $notifier->attempts[0]->get_outcome()?->get_code() );
	}

	/** @return iterable<string, array{RuntimeException, string, list<string>, list<string>}> */
	public static function provider_archive_failure_logging_cases(): iterable {
		yield 'raw runtime exception maps status and scrubs secrets' => array(
			new RuntimeException( 'sentinel-provider-message ghp_abcdefghijklmnop1234', 404 ),
			DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING,
			array(
				'branch provider archive request failed',
				'"reason":"repository_not_found_or_no_access","http_status":404',
				'"step":"prepare_archive"',
			),
			array( 'sentinel-provider-message', 'ghp_' ),
		);
		yield 'carried provider reason wins over exception code' => array(
			new ProviderRequestFailed( new ProviderFailure( 'rate_limited_secondary', 403, 30 ) ),
			DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
			array( '"reason":"rate_limited_secondary","http_status":403,"retry_after":30' ),
			array(),
		);
	}

	/**
	 * @param list<string> $expected_fragments
	 * @param list<string> $forbidden_fragments
	 */
	#[DataProvider( 'provider_archive_failure_logging_cases' )]
	public function test_a_provider_archive_failure_is_logged_by_reason_and_maps_to_the_closed_outcome(
		RuntimeException $exception,
		string $expected_outcome,
		array $expected_fragments,
		array $forbidden_fragments
	): void {
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = $exception;
		[ $outcome, $lines ]       = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $provider )->execute_claimed( $this->running_update() )
		);

		self::assertSame( $expected_outcome, $outcome->get_code() );
		foreach ( $expected_fragments as $fragment ) {
			self::assertStringContainsString( $fragment, $lines );
		}
		foreach ( $forbidden_fragments as $fragment ) {
			self::assertStringNotContainsString( $fragment, $lines );
		}
	}

	public function test_a_head_verification_failure_is_logged_by_reason_and_maps_to_the_closed_outcome(): void {
		$archive            = new ParityProviderArchive( self::COMMIT_A );
		$archive->on_verify = static function (): void {
			throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 500 ) );
		};
		$this->download_fixture( 'example' );
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $this->running_update() )
		);

		self::assertSame( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, $outcome->get_code() );
		self::assertStringContainsString( 'branch head verification failed', $lines );
		self::assertStringContainsString( '"reason":"http_5xx","http_status":500', $lines );
		self::assertStringContainsString( '"step":"verify_current_head"', $lines );
	}

	/** @return iterable<string, array{list<mixed>, string}> */
	public static function failed_private_provider_calls(): iterable {
		$private = self::http_response( 200, body: '{"id":"R_install_plugin","full_name":"owner/install-plugin","private":true,"default_branch":"main"}' );
		$failure = static fn ( int $status ): array => self::http_response(
			$status,
			array( 'x-detail' => self::TOKEN_SENTINEL ),
			'{"message":"' . self::TOKEN_SENTINEL . '"}'
		);
		yield 'identity rejected with 401' => array( array( $failure( 401 ) ), DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED );
		yield 'identity denied with 403' => array( array( $failure( 403 ) ), DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED );
		yield 'identity fails with 500' => array( array( $failure( 500 ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE );
		yield 'branch lookup fails with 502' => array( array( $private, $failure( 502 ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE );
		yield 'transport error' => array( array( new RepositoryResolverWpError( 'http_request_failed' ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE );
	}

	/** @param list<mixed> $responses */
	#[DataProvider( 'failed_private_provider_calls' )]
	public function test_failed_private_provider_call_keeps_the_token_out_of_every_sink( array $responses, string $code ): void {
		$this->enable_activity();
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( $responses );
		$provider            = $this->guarded_github_provider( array( 'private-profile' => self::TOKEN_SENTINEL ) );
		$notifier            = new ParityFailureNotifier( $this->database );
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $provider, $notifier )->execute_claimed( $this->running_install( 'example', is_private: true, credential_id: 'private-profile' ) )
		);

		self::assertSame( $code, $outcome->get_code() );
		self::assertSame( 'Bearer ' . self::TOKEN_SENTINEL, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests()[0]['arguments']['headers']['Authorization'] );
		$this->assert_sentinel_absent_from_sinks( self::TOKEN_SENTINEL, $lines, $outcome, $notifier->attempts );
	}

	/** @return iterable<string, array{bool, int}> */
	public static function throwing_provider_stages(): iterable {
		yield 'archive request, status 401' => array( false, 401 );
		yield 'archive request, no status' => array( false, 0 );
		yield 'head verification, status 502' => array( true, 502 );
	}

	#[DataProvider( 'throwing_provider_stages' )]
	public function test_a_provider_exception_message_never_reaches_a_sink( bool $at_verification, int $status ): void {
		$this->enable_activity();
		$message  = 'provider said ' . self::TOKEN_SENTINEL . ' and https://signed.example.test/a.zip?token=' . self::TOKEN_SENTINEL;
		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$provider = new ParityRepositoryProvider( $archive );
		if ( $at_verification ) {
			$archive->on_verify = static function () use ( $message, $status ): never {
				throw new RuntimeException( $message, $status );
			};
			$this->download_fixture( 'example' );
		} else {
			$provider->prepare_failure = new RuntimeException( $message, $status );
		}
		$notifier            = new ParityFailureNotifier( $this->database );
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $provider, $notifier )->execute_claimed( $this->running_update() )
		);

		self::assertSame( DeploymentState::FAILED, $outcome->get_state() );
		$this->assert_sentinel_absent_from_sinks( self::TOKEN_SENTINEL, $lines, $outcome, $notifier->attempts );
	}

	#[DataProvider( 'provider_source_cases' )]
	public function test_provider_archive_failure_records_original_code_in_atomic_activity( string $source, ?string $expected ): void {
		$this->enable_activity();
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: $source ) );
		$outcome                   = $this->coordinator( $provider )->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $outcome->get_code() );
		self::assertSame( $expected, $this->activity_facts()['source_code'] ?? null );
		self::assertStringNotContainsString( $source, (string) $this->database->rows[0]['request_json'] );
	}

	/** @return iterable<string,array{string,?string}> */
	public static function provider_source_cases(): iterable {
		yield 'valid' => array( 'abuse_detected', 'abuse_detected' );
		yield 'secret' => array( 'secret_orchid', null );
		yield 'control' => array( "api.error\n", null );
		yield 'encoded' => array( 'api%2eerror', null );
		yield 'oversized' => array( str_repeat( 'a', 64 ) . '_secret', null );
	}

	public function test_a_later_success_cannot_inherit_a_failed_provider_observation(): void {
		$this->enable_activity();
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) );
		$adapter                   = $this->adapter( $this->running_update(), $provider );
		$this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 'The provider must fail before the later terminal result.' );
		$adapter->finish( DeploymentOutcome::CODE_DEPLOYED );
		self::assertArrayNotHasKey( 'source_code', $this->activity_facts() );
		self::assertSame( 'deployed', $this->database->rows[0]['outcome_code'] );
	}

	public function test_armed_authority_read_failure_cannot_replace_the_provider_outcome(): void {
		$this->enable_activity();
		$provider                  = new ParityRepositoryProvider( null );
		$provider->on_prepare      = function (): void {
			$this->database->abort_authority_read = $this->database->authority_reads + 1;
		};
		$provider->prepare_failure = new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) );
		$outcome                   = $this->coordinator( $provider )->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $outcome->get_code() );
		self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
		self::assertSame( 'abuse_detected', $this->activity_facts()['source_code'] ?? null );
		self::assertNotNull( $this->database->abort_authority_read );
		self::assertSame( 0, $this->database->automatic_rollbacks );
	}

	#[TestWith( array( false ), 'normal cleanup' )]
	#[TestWith( array( true ), 'cleanup failure' )]
	public function test_head_failure_records_original_code_and_cleanup_supersession_drops_it( bool $cleanup_fails ): void {
		$this->enable_activity();
		$archive            = new ParityProviderArchive( self::COMMIT_A );
		$archive->on_verify = static function (): void {
			throw new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) );
		};
		if ( $cleanup_fails ) {
			$archive->on_cleanup = static function (): void {
				throw new RuntimeException( 'cleanup failed' );
			};
		}
		$this->download_fixture( 'example' );
		$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $this->running_update() );
		self::assertSame( $cleanup_fails ? DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED : DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $outcome->get_code() );
		$rows = $this->database->activity_rows;
		$row  = end( $rows );
		self::assertIsArray( $row );
		$facts = json_decode( (string) $row['facts'], true );
		self::assertSame( $cleanup_fails ? null : 'abuse_detected', $facts['source_code'] ?? null );
	}

	/** @return iterable<string, array{array<string, mixed>, ?int, string}> */
	public static function archive_rate_limit_log_cases(): iterable {
		$now = ( new DateTimeImmutable( self::FIXED_NOW ) )->getTimestamp();
		yield '429 Retry-After seconds' => array(
			self::http_response(
				429,
				array(
					'retry-after'   => '120',
					'authorization' => 'Bearer secret-token-canary',
				)
			),
			$now + 120,
			'"retry_after":120',
		);
		yield '403 x-ratelimit-reset' => array(
			self::http_response(
				403,
				array(
					'x-ratelimit-remaining' => '0',
					'x-ratelimit-reset'     => (string) ( $now + 900 ),
				)
			),
			$now + 900,
			'"http_status":403',
		);
		yield '403 HTTP-date Retry-After' => array(
			self::http_response( 403, array( 'retry-after' => gmdate( 'D, d M Y H:i:s', $now + 300 ) . ' GMT' ) ),
			$now + 300,
			'"http_status":403',
		);
		yield '429 without delay headers' => array(
			self::http_response( 429, array() ),
			null,
			'"http_status":429',
		);
	}

	/** @param array<string, mixed> $response */
	#[DataProvider( 'archive_rate_limit_log_cases' )]
	public function test_archive_download_rate_limit_attaches_retry_at_in_logs_and_activity_without_leaking_headers( array $response, ?int $expected_retry_at, string $expected_log_fragment ): void {
		$this->enable_activity();
		$GLOBALS['ran_booster_admitted_http_responses'] = array( $response );
		$this->download_fixture( 'example' );
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $this->archive_provider() )->execute_claimed( $this->running_update() )
		);
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $outcome->get_code() );
		self::assertSame( $expected_retry_at, $this->activity_facts()['retry_at'] ?? null );
		self::assertStringContainsString( '"reason":"rate_limited"', $lines );
		self::assertStringContainsString( $expected_log_fragment, $lines );
		self::assertStringNotContainsString( 'secret-token-canary', $lines );
		self::assertStringNotContainsString( 'secret-token-canary', $this->recorded_facts_json() );
	}

	public function test_finish_with_reason_preserves_carried_provider_failure_and_screened_detail(): void {
		$this->enable_activity();
		$fixed_now                 = new DateTimeImmutable( self::FIXED_NOW );
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new ProviderRequestFailed(
			new ProviderFailure( 'rate_limited', http_status: 429, retry_after: 600, source_code: 'api.secondary_limit' )
		);
		$adapter                   = $this->adapter( $this->running_update(), $provider );
		$this->assert_prepare_fails( $adapter, self::UPDATE_BASELINE, DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, 'Expected staged rate limit failure.' );
		$adapter->finish(
			DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
			FailureReason::CLEANUP_ALSO_FAILED,
			'detail_canary_value',
			true
		);
		$facts = $this->activity_facts();
		self::assertSame( 'api.secondary_limit', $facts['source_code'] ?? null );
		self::assertSame( $fixed_now->getTimestamp() + 600, $facts['retry_at'] ?? null );
		self::assertSame( 'cleanup_also_failed', $facts['branch_reason'] ?? null );
		self::assertSame( 'detail_canary_value', $facts['branch_detail'] ?? null );
		self::assertArrayNotHasKey( 'replaced_outcome', $facts );
	}

	/** @return iterable<string, array{string, FailureReason, ?string, bool, ?string, ?string}> */
	public static function finish_with_reason_direct_cases(): iterable {
		yield 'upgrader failure logs and stores closed reason while dropping secret-word detail' => array(
			DeploymentOutcome::CODE_UPGRADER_FAILED,
			FailureReason::CORE_WORDPRESS_FAILED,
			'secret_detail_canary',
			false,
			'core_wordpress_failed',
			null,
		);
		yield 'cleanup failure keeps closed reason and screened detail' => array(
			DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED,
			FailureReason::CORE_WORDPRESS_FAILED,
			'copy_failed',
			true,
			'core_wordpress_failed',
			'copy_failed',
		);
		yield 'needs-attention outcome persists and logs screened detail' => array(
			DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN,
			FailureReason::ADOPT_FAILED,
			'temp_backup_restore_failed',
			false,
			'adopt_failed',
			'temp_backup_restore_failed',
		);
		yield 'succeeded outcome omits cause facts, detail, and logs' => array(
			DeploymentOutcome::CODE_DEPLOYED,
			FailureReason::ADOPT_FAILED,
			'success_detail_canary',
			true,
			null,
			null,
		);
	}

	#[DataProvider( 'finish_with_reason_direct_cases' )]
	public function test_finish_with_reason_stores_and_logs_closed_cause_and_screened_detail(
		string $outcome_code,
		FailureReason $reason,
		?string $detail,
		bool $cleanup_failed,
		?string $expected_reason,
		?string $expected_detail
	): void {
		$this->enable_activity();
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( null ) );
		$lines   = $this->captured_logs( static fn () => $adapter->finish( $outcome_code, $reason, $detail, $cleanup_failed ) );
		$facts   = $this->activity_facts();
		if ( null === $expected_reason ) {
			self::assertArrayNotHasKey( 'branch_reason', $facts );
			self::assertArrayNotHasKey( 'branch_detail', $facts );
			self::assertArrayNotHasKey( 'replaced_outcome', $facts );
			self::assertArrayNotHasKey( 'retry_at', $facts );
			self::assertStringNotContainsString( 'branch_reason', $lines );
			self::assertStringNotContainsString( 'branch_detail', $lines );
		} else {
			self::assertSame( $expected_reason, $facts['branch_reason'] ?? null );
			self::assertStringContainsString( '"branch_reason":"' . $expected_reason . '"', $lines );
		}
		if ( null === $expected_detail ) {
			self::assertArrayNotHasKey( 'branch_detail', $facts );
			self::assertStringNotContainsString( 'branch_detail', $lines );
			if ( is_string( $detail ) ) {
				self::assertStringNotContainsString( $detail, $this->recorded_facts_json() );
				self::assertStringNotContainsString( $detail, $lines );
			}
		} else {
			self::assertSame( $expected_detail, $facts['branch_detail'] ?? null );
			self::assertStringContainsString( '"branch_detail":"' . $expected_detail . '"', $lines );
		}
	}

	/** @return iterable<string, array{FailureReason, ?string, bool, string, string, ?array{kind:string,code:string}, ?string}> */
	public static function resolve_needs_attention_cause_cases(): iterable {
		yield 'closed updater reason and screened detail survive operator resolution' => array(
			FailureReason::ADOPT_FAILED,
			'temp_backup_restore_failed',
			false,
			'adopt_failed',
			'adopt_failed',
			array(
				'kind' => 'code',
				'code' => 'adopt_failed',
			),
			'temp_backup_restore_failed',
		);
		yield 'cleanup-also-failed reason survives operator resolution' => array(
			FailureReason::CLEANUP_ALSO_FAILED,
			null,
			true,
			'cleanup_also_failed',
			'cleanup_also_failed',
			array(
				'kind' => 'code',
				'code' => 'cleanup_also_failed',
			),
			null,
		);
	}

	/** @param ?array{kind:string,code:string} $expected_branch_cause */
	#[DataProvider( 'resolve_needs_attention_cause_cases' )]
	public function test_resolve_needs_attention_preserves_branch_cause_and_screened_detail(
		FailureReason $reason,
		?string $detail,
		bool $cleanup_failed,
		string $expected_reason,
		string $expected_report_cause,
		?array $expected_branch_cause,
		?string $expected_detail
	): void {
		$this->enable_activity();
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( null ) );
		$adapter->finish( DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, $reason, $detail, $cleanup_failed );
		$finished = $adapter->terminal_attempt();
		$resolved = $this->attempts->resolve_needs_attention( $finished->get_id(), $finished->get_correlation_id(), 7 );
		self::assertFalse( $resolved->requires_operator_resolution() );

		$facts = $this->activity_facts();
		self::assertSame( $expected_reason, $facts['branch_reason'] ?? null );
		self::assertSame( $expected_detail, $facts['branch_detail'] ?? null );
		self::assertSame( '7', (string) ( $facts['deployment_resolved_by'] ?? '' ) );
		self::assertNotEmpty( $facts['deployment_resolved_at'] ?? null );
		if ( null !== $expected_branch_cause ) {
			self::assertSame( $expected_branch_cause, ActivityStore::branch_cause( $this->database->activity_rows[0] ) );
		}

		$report = $this->support_report_snapshot();
		self::assertSame( $expected_report_cause, $report['sections']['activity']['data']['records'][0]['cause'] ?? null );
		if ( null !== $expected_detail ) {
			self::assertStringNotContainsString( $expected_detail, (string) wp_json_encode( $report ) );
		}
	}

	public function test_branch_archive_validator_detail_flows_end_to_end_to_activity_and_logs(): void {
		$this->enable_activity();
		$this->write_zip_fixture(
			array( 'example/example.php' => "<?php\n/*\nPlugin Name: Example\n*/\n" )
		);
		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$provider = new ParityRepositoryProvider( $archive );
		$attempt  = $this->running_update();
		$adapter  = $this->adapter( $attempt, $provider );
		$runner   = new \RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner(
			new ParityCoreExecutor(),
			sys_get_temp_dir() . '/ran-booster-admitted-parity-maintenance',
			$adapter->target_directory( ... )
		);

		$lines   = $this->captured_logs( static fn () => $runner->run( $adapter->target(), $adapter ) );
		$facts   = $this->activity_facts();
		$attempt = $adapter->terminal_attempt();

		self::assertSame( DeploymentOutcome::CODE_PACKAGE_VERSION_MISSING, $attempt->get_outcome()?->get_code() );
		self::assertSame( FailureReason::VERSION_MISSING->value, $facts['branch_reason'] ?? null );
		self::assertSame( 'Version', $facts['branch_detail'] ?? null );
		self::assertStringContainsString( '"branch_reason":"version_missing"', $lines );
		self::assertStringContainsString( '"branch_detail":"Version"', $lines );
		self::assertSame(
			array( 'Branch detail' => 'Version' ),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( $this->recorded_facts_json() )
		);
	}

	public function test_post_fence_file_swap_failed_boundary_log_includes_screened_branch_detail(): void {
		$this->enable_activity();
		$attempt = $this->attempts->mark_mutation_started( $this->running_update()->get_id() );
		self::assertInstanceOf( DeploymentAttempt::class, $attempt );
		$adapter = $this->adapter( $attempt, new ParityRepositoryProvider( null ) );

		$lines     = $this->captured_logs(
			static fn () => $adapter->finish(
				DeploymentOutcome::CODE_UPGRADER_FAILED,
				FailureReason::CORE_WORDPRESS_FAILED,
				'copy_failed'
			)
		);
		$swap_line = null;
		foreach ( explode( "\n", $lines ) as $line ) {
			if ( str_contains( $line, 'branch update file-swap failed' ) ) {
				$swap_line = $line;
				break;
			}
		}

		self::assertNotNull( $swap_line, 'Expected branch update file-swap failed log line.' );
		self::assertStringContainsString( '"branch_reason":"core_wordpress_failed"', $swap_line );
		self::assertStringContainsString( '"branch_detail":"copy_failed"', $swap_line );
	}

	public function test_archive_cleanup_failure_omits_displaced_branch_detail(): void {
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$replaced_path                                     = null;
		$GLOBALS['ran_booster_admitted_http_request_args'] = static function ( string $url, array $arguments ) use ( &$replaced_path ): void {
			unset( $url );
			if ( is_string( $arguments['filename'] ?? null ) ) {
				$replaced_path = $arguments['filename'];
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Replace the staged file inode so custody and rejected-archive cleanup fail deterministically.
				unlink( $replaced_path );
			}
		};

		try {
			$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( new ParityProviderArchive( self::COMMIT_A ) ) );
			$runner  = new \RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner(
				new ParityCoreExecutor(),
				sys_get_temp_dir() . '/ran-booster-admitted-parity-maintenance',
				$adapter->target_directory( ... )
			);
			$lines   = $this->captured_logs( static fn () => $runner->run( $adapter->target(), $adapter ) );
		} finally {
			unset( $GLOBALS['ran_booster_admitted_http_request_args'] );
			if ( is_string( $replaced_path ) && is_file( $replaced_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the test-created replacement staging file.
				unlink( $replaced_path );
			}
		}

		$facts   = $this->activity_facts();
		$attempt = $adapter->terminal_attempt();
		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, $attempt->get_outcome()?->get_code() );
		self::assertSame( FailureReason::CLEANUP_ALSO_FAILED->value, $facts['branch_reason'] ?? null );
		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED, $facts['replaced_outcome'] ?? null );
		self::assertArrayNotHasKey( 'branch_detail', $facts );
		self::assertStringNotContainsString( 'branch_detail', $this->recorded_facts_json() );
		self::assertStringNotContainsString( '"branch_detail":"identity"', $lines );
	}

	/** @return iterable<string, array{string, string}> */
	public static function hostile_branch_detail_corpus(): iterable {
		yield 'github classic pat' => array( 'ghp_' . str_repeat( 'a', 36 ), 'ghp_aaaaaaaa' );
		yield 'github fine-grained pat' => array( 'github_pat_' . str_repeat( 'a', 12 ) . '_' . str_repeat( 'b', 16 ), 'github_pat_aaaa' );
		yield 'bitbucket app token' => array( 'ATBB' . str_repeat( 'a', 24 ), 'ATBBaaaaaaaa' );
		yield 'bitbucket api token' => array( 'ATCTT3' . str_repeat( 'a', 24 ), 'ATCTT3aaaaaa' );
		yield 'authorization bearer header' => array( 'Authorization: Bearer secret-bearer-canary-9876', 'secret-bearer-canary' );
		yield 'authorization basic header' => array( 'Authorization: Basic ' . str_repeat( 'QUJD', 4 ), 'QUJDQUJD' );
		yield 'basic token' => array( 'Basic ' . str_repeat( 'QUJD', 3 ), 'QUJDQUJD' );
		yield 'webhook whsec secret' => array( 'whsec_' . str_repeat( 'Ab12', 8 ), 'whsec_Ab12' );
		yield 'webhook prose secret' => array( 'webhook_secret_canary', 'webhook_secret_canary' );
		yield 'webhook signature header' => array( 'X-Hub-Signature-256: sha256=' . str_repeat( 'ab', 8 ), str_repeat( 'ab', 8 ) );
		yield '32-hex webhook secret' => array( str_repeat( '0123456789abcdef', 2 ), '0123456789abcdef' );
		yield 'github signed url query token' => array( 'https://codeload.github.com/org/repo/zip/main?token=signed-url-canary', 'signed-url-canary' );
		yield 'bitbucket signed url query token' => array( 'https://api.bitbucket.org/2.0/archive.zip?access_token=bb-signed-canary', 'bb-signed-canary' );
		yield 'html script injection' => array( '<script>alert(1)</script>', '<script>' );
		yield 'newline log injection' => array( "copy_failed\ninjected_line", 'injected_line' );
		yield 'overlong 65-char detail' => array( str_repeat( 'a', 65 ), str_repeat( 'a', 65 ) );
	}

	#[DataProvider( 'hostile_branch_detail_corpus' )]
	public function test_hostile_branch_detail_is_dropped_across_transfer_journal_logs_and_support_report( string $hostile_detail, string $canary ): void {
		$this->enable_activity();
		$staged = self::assert_throws(
			BranchFailure::class,
			static fn () => \RAN\Deployment\BranchArchiveTransfer::stage_outcome(
				DeploymentOutcome::CODE_UPGRADER_FAILED,
				FailureReason::CORE_WORDPRESS_FAILED,
				$hostile_detail
			),
			'Expected stage_outcome() to throw BranchFailure.'
		);
		self::assertNull( $staged->detail );

		$attempt = $this->running_update();
		$attempt = $this->attempts->mark_mutation_started( $attempt->get_id() );
		self::assertInstanceOf( DeploymentAttempt::class, $attempt );
		$adapter = $this->adapter( $attempt, new ParityRepositoryProvider( null ) );
		$lines   = $this->captured_logs(
			static fn () => $adapter->finish(
				DeploymentOutcome::CODE_UPGRADER_FAILED,
				FailureReason::CORE_WORDPRESS_FAILED,
				$hostile_detail
			)
		);

		$facts = $this->activity_facts();
		self::assertArrayNotHasKey( 'branch_detail', $facts );
		self::assertStringNotContainsString( 'branch_detail', $this->recorded_facts_json() );
		self::assertStringNotContainsString( $canary, $this->recorded_facts_json() );
		self::assertStringNotContainsString( 'branch_detail', $lines );
		self::assertStringNotContainsString( $canary, $lines );
		self::assertSame(
			array(),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( array( 'branch_detail' => $hostile_detail ) ) )
		);
		self::assertStringNotContainsString( $canary, (string) wp_json_encode( $this->support_report_snapshot() ) );

		$journal_facts = $this->attempts->activity_journal()->terminal_failure_facts(
			DeploymentOutcome::from_code( DeploymentOutcome::CODE_UPGRADER_FAILED ),
			new DateTimeImmutable( self::FIXED_NOW ),
			false,
			FailureReason::CORE_WORDPRESS_FAILED,
			null,
			$hostile_detail
		);
		self::assertArrayNotHasKey( 'branch_detail', $journal_facts );
	}

	public function test_branch_detail_parameters_carry_sensitive_parameter_attribute(): void {
		foreach ( array(
			array( \RAN\Deployment\BranchArchiveTransfer::class, 'stage_outcome', 'detail' ),
			array( AdmittedBranchHostAdapter::class, 'finish', 'detail' ),
			array( \RAN\Deployment\DeploymentAttemptRepository::class, 'finish', 'failure_detail' ),
			array( \RAN\Deployment\DeploymentActivityJournal::class, 'terminal_failure_facts', 'failure_detail' ),
		) as [ $class, $method, $parameter_name ] ) {
			$reflection = new \ReflectionMethod( $class, $method );
			$matched    = null;
			foreach ( $reflection->getParameters() as $parameter ) {
				if ( $parameter->getName() === $parameter_name ) {
					$matched = $parameter;
					break;
				}
			}
			self::assertNotNull( $matched, $class . '::' . $method . '::$' . $parameter_name . ' must exist.' );
			self::assertNotEmpty(
				$matched->getAttributes( \SensitiveParameter::class ),
				$class . '::' . $method . '::$' . $parameter_name . ' must carry #[\\SensitiveParameter].'
			);
		}
	}

	/** @return iterable<string, array{array<string, mixed>, int}> */
	public static function rate_limit_header_parsing_cases(): iterable {
		$now            = ( new DateTimeImmutable( self::FIXED_NOW ) )->getTimestamp();
		$future_reset   = $now + 900;
		$elapsed_reset  = $now - 600;
		$future_date_ts = $now + 420;
		$future_date    = gmdate( 'D, d M Y H:i:s', $future_date_ts ) . ' GMT';

		yield 'leading-zero Retry-After' => array(
			self::http_response( 429, new ParityRequestsHeaders( array( 'Retry-After' => array( '00120' ) ) ) ),
			$now + 120,
		);
		yield 'duplicate Retry-After via Requests' => array(
			self::http_response( 429, new ParityRequestsHeaders( array( 'Retry-After' => array( '120', '120' ) ) ) ),
			$now + 120,
		);
		yield 'comma-joined duplicate Retry-After' => array(
			self::http_response( 429, array( 'retry-after' => '120, 120' ) ),
			$now + 120,
		);
		yield 'duplicate X-RateLimit-Reset and Remaining' => array(
			self::http_response(
				403,
				new ParityRequestsHeaders(
					array(
						'X-RateLimit-Remaining' => array( '0', '0' ),
						'X-RateLimit-Reset'     => array( (string) $future_reset, (string) $future_reset ),
					)
				)
			),
			$future_reset,
		);
		yield 'elapsed reset with future HTTP-date' => array(
			self::http_response(
				429,
				new ParityRequestsHeaders(
					array(
						'X-RateLimit-Reset' => array( (string) $elapsed_reset ),
						'Retry-After'       => array( $future_date, $future_date ),
					)
				)
			),
			$future_date_ts,
		);
		yield 'elapsed reset with comma-joined HTTP-dates' => array(
			self::http_response(
				429,
				array(
					'x-ratelimit-reset' => (string) $elapsed_reset,
					'retry-after'       => $future_date . ', ' . $future_date,
				)
			),
			$future_date_ts,
		);
	}

	/** @param array<string, mixed> $response */
	#[DataProvider( 'rate_limit_header_parsing_cases' )]
	public function test_archive_download_rate_limit_parses_requests_headers_leading_zeros_duplicates_and_elapsed_reset( array $response, int $expected_retry_at ): void {
		$this->enable_activity();
		$GLOBALS['ran_booster_admitted_http_responses'] = array( $response );
		$this->download_fixture( 'example' );
		$outcome = $this->coordinator( $this->archive_provider() )->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $outcome->get_code() );
		self::assertSame( $expected_retry_at, $this->activity_facts()['retry_at'] ?? null );
	}

	public function test_archive_download_rate_limit_elapsed_reset_does_not_suppress_future_http_date_on_wall_clock(): void {
		$wall_now         = time();
		$wall_future_ts   = $wall_now + 600;
		$wall_future_date = gmdate( 'D, d M Y H:i:s', $wall_future_ts ) . ' GMT';
		$this->enable_activity( new DateTimeImmutable( '@' . $wall_now ) );
		$GLOBALS['ran_booster_admitted_http_responses'] = array(
			self::http_response(
				429,
				new ParityRequestsHeaders(
					array(
						'X-RateLimit-Reset' => array( (string) ( $wall_now - 120 ) ),
						'Retry-After'       => array( $wall_future_date ),
					)
				)
			),
		);
		$this->download_fixture( 'example' );
		$outcome = $this->coordinator( $this->archive_provider() )->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $outcome->get_code() );
		self::assertSame( $wall_future_ts, $this->activity_facts()['retry_at'] ?? null );
	}

	public function test_live_cleanup_failure_after_archive_rate_limit_records_displaced_outcome_and_renders_cause(): void {
		$this->enable_activity();
		$archive                                        = new ParityProviderArchive( self::COMMIT_A );
		$archive->on_cleanup                            = static function (): void {
			throw new RuntimeException( 'cleanup failed: secret-token-canary' );
		};
		$GLOBALS['ran_booster_admitted_http_responses'] = array(
			self::http_response(
				429,
				array(
					'retry-after'   => '120',
					'authorization' => 'Bearer secret-header-canary',
				)
			),
		);
		$this->download_fixture( 'example' );
		$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $this->running_update() );

		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, $outcome->get_code() );
		$facts = $this->activity_facts();
		self::assertSame( 'cleanup_also_failed', $facts['branch_reason'] ?? null );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $facts['replaced_outcome'] ?? null );
		self::assertArrayNotHasKey( 'retry_at', $facts );
		self::assertArrayNotHasKey( 'source_code', $facts );
		self::assertStringNotContainsString( 'secret-token-canary', $this->recorded_facts_json() );
		self::assertStringNotContainsString( 'secret-header-canary', $this->recorded_facts_json() );

		$cause = ActivityStore::branch_cause( $this->database->activity_rows[0] );
		self::assertSame(
			array(
				'kind' => 'outcome',
				'code' => DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
			),
			$cause
		);
		self::assertSame(
			DeploymentOutcomeMessage::for_code_html( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED ),
			DeploymentOutcomeMessage::for_code_html( $cause['code'] )
		);
		self::assertStringContainsString( 'rate limit', DeploymentOutcomeMessage::for_code_html( $cause['code'] ) );

		$report = $this->support_report_snapshot();
		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, $report['sections']['activity']['data']['records'][0]['reason'] ?? null );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $report['sections']['activity']['data']['records'][0]['cause'] ?? null );
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function archive_wp_error_transport_cases(): iterable {
		$secret_url = 'https://cdn.example.test/signed.zip?token=' . self::URL_SENTINEL;
		yield 'timeout' => array( 'http_request_failed', 'cURL error 28: Operation timed out on ' . $secret_url, 'http_timeout', 'wp_http.http_request_failed' );
		yield 'dns' => array( 'http_request_failed', 'cURL error 6: Could not resolve host ' . $secret_url, 'dns_failed', 'wp_http.http_request_failed' );
		yield 'tls' => array( 'http_request_failed', 'cURL error 60: SSL certificate problem for ' . $secret_url, 'tls_failed', 'wp_http.http_request_failed' );
		yield 'blocked site' => array( 'http_request_not_executed', 'User has blocked requests through HTTP. ' . $secret_url, 'blocked_by_site', 'wp_http.http_request_not_executed' );
	}

	#[DataProvider( 'archive_wp_error_transport_cases' )]
	public function test_archive_download_wp_error_classifies_and_logs_transport_reasons_secret_free(
		string $error_code,
		string $error_message,
		string $expected_reason,
		string $expected_source
	): void {
		$adapter = $this->adapter( $this->running_update(), $this->archive_provider() );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = array(
			array(
				'ran_booster_test_wp_error' => true,
				'code'                      => $error_code,
				'message'                   => $error_message,
			),
		);
		$lines = $this->captured_logs(
			fn () => $this->assert_prepare_fails( $adapter, null, DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED, 'Expected archive download failure.' )
		);
		self::assertStringContainsString( '"reason":"' . $expected_reason . '"', $lines );
		self::assertStringContainsString( '"source_code":"' . $expected_source . '"', $lines );
		self::assertStringNotContainsString( self::URL_SENTINEL, $lines );
		self::assertStringNotContainsString( 'cdn.example.test', $lines );
	}

	/** @return iterable<string, array{list<int|array<string, mixed>>, string, string}> */
	public static function archive_http_status_log_cases(): iterable {
		yield 'redirect 302' => array(
			array(
				self::redirect_response( 'https://cdn.example.test/hop1.zip' ),
				self::redirect_response( 'https://cdn.example.test/hop2.zip?token=' . self::URL_SENTINEL ),
			),
			DeploymentOutcome::CODE_PROVIDER_REDIRECTED,
			'redirect_blocked',
		);
		yield 'timeout 408' => array( array( 408 ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, 'http_timeout' );
		yield 'conflict 409' => array( array( 409 ), DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 'http_4xx_other' );
		yield 'legal 451' => array( array( 451 ), DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 'http_4xx_other' );
		yield 'server 500' => array( array( 500 ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, 'http_5xx' );
	}

	/** @param list<int|array<string, mixed>> $responses */
	#[DataProvider( 'archive_http_status_log_cases' )]
	public function test_archive_download_http_3xx_408_409_451_500_map_and_log_accurately( array $responses, string $expected_outcome, string $expected_reason ): void {
		$adapter = $this->adapter( $this->running_update(), $this->archive_provider() );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
		$lines = $this->captured_logs(
			fn () => $this->assert_prepare_fails( $adapter, null, $expected_outcome, 'Expected archive HTTP failure.' )
		);
		self::assertStringContainsString( '"reason":"' . $expected_reason . '"', $lines );
		self::assertStringNotContainsString( self::URL_SENTINEL, $lines );
	}

	public function test_live_prepared_archive_temp_directory_failure_maps_to_archive_temporary_file_failed(): void {
		$archive_root = (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/ran-booster-branch-updater';
		if ( is_dir( $archive_root ) ) {
			$this->remove_tree( $archive_root );
		}
		// Place a regular file where PreparedArchive expects its private staging directory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only staging collision fixture.
		file_put_contents( $archive_root, 'occupied' );
		try {
			$archive = new ParityProviderArchive( self::COMMIT_A );
			$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
			$this->download_fixture( 'example' );
			$this->assert_prepare_fails( $adapter, null, DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED, 'Unsafe archive staging directory must fail.' );
			self::assertSame( 1, $archive->cleanup_calls );
		} finally {
			if ( is_file( $archive_root ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only staging collision cleanup.
				unlink( $archive_root );
			}
		}
	}

	public function test_validator_reasoned_failure_propagates_branch_reason_into_activity_and_logs(): void {
		$this->enable_activity();
		// Supply non-ZIP bytes so ArchiveValidator throws ReasonedFailure(ZIP_INVALID, CODE_ZIP_INVALID).
		$corrupt = (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/corrupt-download.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only corrupt ZIP fixture.
		file_put_contents( $corrupt, 'not-a-zip-archive' );
		$this->fixtures[]                                 = $corrupt;
		$GLOBALS['ran_booster_admitted_download_fixture'] = $corrupt;
		$GLOBALS['ran_booster_admitted_http_responses']   = array( 200 );

		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $this->archive_provider() )->execute_claimed( $this->running_update() )
		);

		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID, $outcome->get_code() );
		self::assertSame( 'zip_invalid', $this->activity_facts()['branch_reason'] ?? null );
		self::assertStringContainsString( '"branch_reason":"zip_invalid"', $lines );
	}

	public function test_webhook_deployment_with_unchanged_head_and_intact_package_skips_download_and_disk_writes(): void {
		$this->seed_intact_plugin_file();
		$this->seed_prior_webhook_deploy( self::COMMIT_A, 'delivery-prior-noop' );

		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$provider = new ParityRepositoryProvider( $archive );
		$executor = new ParityCoreExecutor();
		$attempt  = $this->running_webhook_update( self::COMMIT_A, 'delivery-unchanged-head' );
		Recorder::reset();

		$outcome = $this->coordinator( $provider, executor: $executor )->execute_claimed( $attempt );

		self::assertSame( DeploymentOutcome::CODE_NO_CHANGE, $outcome->get_code() );
		self::assertSame( DeploymentState::SUCCEEDED, $outcome->get_state() );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $archive->cleanup_calls );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] ?? array(), 'Unchanged HEAD must skip archive download.' );
		self::assertSame( 0, $executor->calls, 'Unchanged HEAD must not rewrite files on disk.' );
		self::assertSame( array(), Recorder::fired(), 'No-op skip must not fire ran_booster_package_installed.' );
		$stored = $this->attempts->find_exact( $attempt->get_id() );
		self::assertNotNull( $stored );
		self::assertSame( self::COMMIT_A, $stored->safe_data()['resolved_ref'] );
		self::assertNull( $stored->safe_data()['mutation_started_at'] );

		// When pull-from-authority reports that remote HEAD moved, settle as stale_event with zero downloads.
		$stale_provider                  = new ParityRepositoryProvider( null );
		$stale_provider->prepare_failure = new StaleDeployment( 'Branch head moved.', 409 );
		$stale_outcome                   = $this->coordinator( $stale_provider, executor: $executor )->execute_claimed( $this->running_webhook_update( self::COMMIT_A, 'delivery-stale-head' ) );
		self::assertSame( DeploymentOutcome::CODE_STALE_EVENT, $stale_outcome->get_code() );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] ?? array() );
		self::assertSame( 0, $executor->calls );
	}

	public function test_webhook_deployment_reinstalls_when_package_missing_or_broken_on_disk_or_commit_is_new(): void {
		$plugin_dir  = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example';
		$plugin_file = $plugin_dir . '/example.php';
		$this->download_fixture( 'example' );
		$this->seed_prior_webhook_deploy( self::COMMIT_A, 'delivery-prior-base' );
		$executor = $this->upgrading_plugin_executor();

		// 1. Missing main plugin file on disk: unchanged SHA MUST download and reinstall.
		$this->remove_tree( $plugin_dir );
		$this->assert_webhook_reinstalls( $executor, self::COMMIT_A, 'delivery-missing-disk', 1 );

		// 2. Empty/corrupted main file on disk: unchanged SHA MUST download and reinstall.
		$this->ensure_directory( $plugin_dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O simulates a zero-byte broken plugin file.
		self::assertNotFalse( file_put_contents( $plugin_file, '' ) );
		$this->assert_webhook_reinstalls( $executor, self::COMMIT_A, 'delivery-broken-disk', 2 );

		// 3. Intact package on disk + NEW commit SHA: proceeds normally with exactly one prepare_archive call.
		$this->seed_intact_plugin_file( '2.0.0' );
		$this->assert_webhook_reinstalls( $executor, self::COMMIT_B, 'delivery-new-sha', 3 );
	}

	public function test_manual_reinstall_with_unchanged_commit_bypasses_noop_head_skip(): void {
		$this->seed_intact_plugin_file();
		$this->download_fixture( 'example' );
		$this->seed_prior_webhook_deploy( self::COMMIT_A, 'delivery-prior-manual-bypass' );

		$executor = $this->upgrading_plugin_executor();
		$provider = $this->archive_provider();

		// 1. Synchronous manual Reinstall (execute_manual) bypasses no-op SHA skip.
		$sync_manual = $this->coordinator( $provider, executor: $executor )->execute_manual( $this->manual_update_command( array( 'expected_private' => '0' ) ) );
		self::assertSame( 'succeeded', $sync_manual['status'] );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $sync_manual['outcome_code'] );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 1, $executor->calls );

		// 2. Queued manual Reinstall executed by worker also bypasses no-op SHA skip.
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$queued_manual                              = $this->coordinator( $provider, executor: $executor )->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $queued_manual->get_code() );
		self::assertSame( 2, $provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 2, $executor->calls );
	}

	public function test_webhook_noop_head_skip_reinstalls_after_later_mutation_or_package_config_drift(): void {
		$this->seed_intact_plugin_file();
		$this->download_fixture( 'example' );
		$executor = $this->upgrading_plugin_executor();

		// (a) Commit B mutated disk and ended in needs_attention + resolved: force-pushing back to Commit A MUST reinstall.
		$this->seed_prior_webhook_deploy( self::COMMIT_A, 'delivery-s2-a1', mark_mutation: true );
		$mutated_b = $this->running_webhook_update( self::COMMIT_B, 'delivery-s2-b-mutated' );
		$this->attempts->record_resolved_ref( $mutated_b->get_id(), self::COMMIT_B );
		$this->attempts->mark_mutation_started( $mutated_b->get_id() );
		$halted_b = $this->attempts->finish( $mutated_b->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) );
		$this->attempts->resolve_needs_attention( $halted_b->get_id(), $halted_b->get_correlation_id(), 7 );
		$this->assert_webhook_reinstalls( $executor, self::COMMIT_A, 'delivery-s2-a-revert', 1 );

		// (b) package_source_revision changed (e.g. Releases round-trip / Return-to-Branch): same Commit A MUST reinstall.
		$this->plugins->managed['fixture']->set_source( PackageSource::BRANCH, 3 );
		$this->assert_webhook_reinstalls( $executor, self::COMMIT_A, 'delivery-s2-source-rev', 2, source_revision: 3 );

		// (c) Configured branch changed (main -> release-1): same Commit A MUST reinstall.
		$this->plugins->managed['fixture']->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'release-1' ) );
		$this->assert_webhook_reinstalls( $executor, self::COMMIT_A, 'delivery-s2-branch', 3, branch: 'release-1', source_revision: 3 );

		// (d) Configured subdirectory changed (null -> packages/example): same Commit A MUST reinstall.
		$this->write_zip_fixture( array( 'repo-root/packages/example/example.php' => "<?php\n/*\nPlugin Name: Example\nVersion: 2.0.0\n*/\n" ) );
		$this->plugins->managed['fixture']->set_subdirectory( 'packages/example' );
		$this->assert_webhook_reinstalls( $executor, self::COMMIT_A, 'delivery-s2-subdir', 4, branch: 'release-1', subdirectory: 'packages/example', source_revision: 3 );
	}

	public function test_webhook_settings_policy_save_keeps_noop_head_skip(): void {
		$this->seed_intact_plugin_file();
		$this->seed_prior_webhook_deploy( self::COMMIT_A, 'delivery-2227-prior' );

		$storage_wpdb         = StorageTestWpdb::create();
		$storage_wpdb->rows[] = PackageStorageTestRepository::stored_row(
			array(
				'provider_repository_id' => 'R_example',
				'adoption_token'         => self::ADOPTION_TOKEN,
			)
		);
		$storage              = new PackageStorageTestRepository( $this->createStub( Database::class ) );
		$edit_input           = array(
			'repository'              => new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ),
			'subdirectory'            => null,
			'expected_source'         => PackageSource::BRANCH->value,
			'expected_adoption_token' => self::ADOPTION_TOKEN,
		);

		// Toggle Updates Automatic -> Manual -> Automatic through edit_package() (settings-page save path).
		$saved_wpdb = $GLOBALS['wpdb'];
		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporarily bind StorageTestWpdb to exercise AbstractPackageRepository::edit_package().
			$GLOBALS['wpdb'] = $storage_wpdb;
			foreach ( array( DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC ) as $policy ) {
				$saved = $storage->edit_for_test(
					'example/example.php',
					$edit_input + array(
						'deployment_policy'        => $policy->value,
						'expected_source_revision' => (int) $storage_wpdb->rows[0]['source_revision'],
					)
				);
				self::assertTrue( $saved->is_successful() );
			}
			$after_policy_rev = (int) $storage_wpdb->rows[0]['source_revision'];
			self::assertSame( 1, $after_policy_rev );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the parity database double.
			$GLOBALS['wpdb'] = $saved_wpdb;
		}

		$executor = new ParityCoreExecutor();
		$this->plugins->managed['fixture']->set_source( PackageSource::BRANCH, $after_policy_rev );
		$noop_outcome = $this->coordinator( $this->archive_provider(), executor: $executor )
			->execute_claimed( $this->running_webhook_update( self::COMMIT_A, 'delivery-2227-policy-save', source_revision: $after_policy_rev ) );
		self::assertSame( DeploymentOutcome::CODE_NO_CHANGE, $noop_outcome->get_code() );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 0, $executor->calls );
	}

	#[TestWith( array( 'install-plugin' ) )]
	#[TestWith( array( 'Install-Plugin' ) )]
	public function test_admission_refuses_an_install_into_a_managed_folder_with_its_own_signal_and_records_nothing( string $folder ): void {
		// The service answers a repeat install first; admission stays the atomic guard against a race.
		// A managed folder in another case could be the same folder (PackageDirectory::names_collide()).
		$this->seed_management_row(
			$folder . '/install-plugin.php',
			provider_repository_id: 'R_install_plugin',
			repository: 'owner/install-plugin',
			seed_token: false
		);

		$failure = self::assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->running_install( 'install-plugin' ),
			'Admission must refuse an install into a managed folder: ' . $folder,
			DeploymentStorageFailure::inconsistent()->getMessage()
		);
		self::assertTrue( $failure->is_folder_managed(), $folder );
		self::assertSame( array(), $this->database->rows );
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return array{0: T, 1: string}
	 */
	private function capture_with_logs( callable $operation ): array {
		$directory = sys_get_temp_dir() . '/ran-booster-left-running-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		mkdir( $directory, 0700 );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => strtotime( '2026-07-23T12:00:00Z' ) );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$result = $operation();
			return array( $result, implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) ) );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( array_filter( (array) glob( $directory . '/*' ), 'is_string' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			rmdir( $directory );
		}
	}

	/** @param callable(): mixed $operation */
	private function captured_logs( callable $operation ): string {
		return $this->capture_with_logs( $operation )[1];
	}

	/**
	 * @param ?array{identifier:string,version:string,active:bool} $baseline
	 */
	private function assert_prepare_fails( AdmittedBranchHostAdapter $adapter, ?array $baseline, string $expected_outcome, string $message ): BranchFailure {
		unset( $baseline );
		$failure = self::assert_throws(
			BranchFailure::class,
			static fn () => $adapter->acquire_archive(),
			$message
		);
		$code    = $failure->outcome instanceof Outcome ? $failure->outcome->value : $failure->outcome;
		self::assertSame( $expected_outcome, $code, $message );

		return $failure;
	}

	private function assert_sentinel_absent_from_sinks( string $sentinel, string $lines, mixed ...$extra ): void {
		$sinks = $lines . print_r( array( $this->database->rows, $this->database->activity_rows, $this->database->option_rows, $extra ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Collects every durable sink into one string for the leak assertion.
		self::assertStringNotContainsString( $sentinel, $sinks );
	}

	private function assert_webhook_reinstalls(
		ParityCoreExecutor $executor,
		string $commit,
		string $delivery_id,
		int $expected_calls,
		string $branch = 'main',
		?string $subdirectory = null,
		int $source_revision = 1
	): void {
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$provider                                   = $this->archive_provider( $commit );
		$outcome                                    = $this->coordinator( $provider, executor: $executor )->execute_claimed(
			$this->running_webhook_update( $commit, $delivery_id, branch: $branch, subdirectory: $subdirectory, source_revision: $source_revision )
		);
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome->get_code() );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( $expected_calls, $executor->calls );
	}

	private function deploy( AdmittedBranchHostAdapter $adapter ): string {
		$runner  = new BranchDeploymentRunner(
			$this->last_executor,
			sys_get_temp_dir() . '/ran-booster-admitted-parity-maintenance',
			$adapter->target_directory( ... )
		);
		$outcome = $runner->run( $adapter->target(), $adapter );

		return $outcome instanceof Outcome ? $outcome->value : $outcome;
	}

	private function enable_activity( ?DateTimeImmutable $now = null ): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$clock_time                              = $now ?? new DateTimeImmutable( self::FIXED_NOW );
		$this->attempts                          = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => $clock_time,
			fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ),
			$this->createStub( Database::class ),
			activity: new ActivityStore( $this->database, 'wp_ran_booster_activity' )
		);
	}

	/** @return array<string, mixed> */
	private function support_report_snapshot(): array {
		$report  = new SupportReport(
			new InstallationFacts( new ProviderRegistry( array() ) ),
			activity: new ActivityStore( $this->database, 'wp_ran_booster_activity' ),
			plugins: $this->plugins,
			themes: $this->themes
		);
		$decoded = json_decode( $report->generate( array() )['text'], true );
		self::assertIsArray( $decoded );

		return $decoded;
	}

	/**
	 * Read the first Activity row's stored facts again; each deployment writes them.
	 *
	 * @phpstan-impure
	 */
	private function recorded_facts_json(): string {
		return (string) $this->database->activity_rows[0]['facts'];
	}

	/** @return array<string,mixed> */
	private function activity_facts(): array {
		$facts = json_decode( $this->recorded_facts_json(), true );
		self::assertIsArray( $facts );
		return $facts;
	}

	private function coordinator( RepositoryProvider $provider, ?DeploymentFailureNotifier $notifier = null, ?WordPressCorePackageExecutor $executor = null ): DeploymentCoordinator {
		return new DeploymentCoordinator(
			$this->attempts,
			$this->plugins,
			$this->themes,
			new ProviderRegistry( array( $provider ) ),
			new WordPressWorkerWakeup( $this->attempts ),
			sys_get_temp_dir() . '/ran-booster-admitted-parity-maintenance',
			new WordPressUpdaterLock(),
			$notifier,
			$this->source_guard,
			$executor ?? new ParityCoreExecutor()
		);
	}

	private function adapter(
		DeploymentAttempt $attempt,
		RepositoryProvider $provider,
		?WordPressCorePackageExecutor $executor = null
	): AdmittedBranchHostAdapter {
		$this->last_executor = $executor ?? new ParityCoreExecutor();
		return new AdmittedBranchHostAdapter(
			$attempt,
			$this->attempts,
			$this->plugins,
			$this->themes,
			new ProviderRegistry( array( $provider ) ),
			$this->source_guard,
			new WordPressUpdaterLock()
		);
	}

	private function upgrading_plugin_executor(): ParityCoreExecutor {
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};

		return $executor;
	}

	private function private_github_install_adapter(
		string $commit = self::COMMIT_A,
		string $token = self::TOKEN_SENTINEL,
		?WordPressCorePackageExecutor $executor = null
	): AdmittedBranchHostAdapter {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->github_repository_response( true, 'owner/install-plugin', 'R_install_plugin' ),
				$this->github_sha_response( $commit ),
			)
		);
		$this->download_fixture( 'example' );

		return $this->adapter(
			$this->running_install( 'example', is_private: true, credential_id: 'private-profile' ),
			$this->guarded_github_provider( array( 'private-profile' => $token ) ),
			executor: $executor
		);
	}

	/** @param array<string, string> $tokens */
	private function guarded_github_provider( array $tokens = array() ): RepositoryProvider {
		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub( $tokens ),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => self::MAXIMUM_ARTIFACT_BYTES
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );
		return $provider;
	}

	/**
	 * @param array<string, string>|object|null $headers
	 * @return array<string, mixed>
	 */
	private static function http_response( int $code, array|object|null $headers = null, ?string $body = null ): array {
		$response = array( 'response' => array( 'code' => $code ) );
		if ( null !== $headers ) {
			$response['headers'] = $headers;
		}
		if ( null !== $body ) {
			$response['body'] = $body;
		}

		return $response;
	}

	/** @return array<string, mixed> */
	private static function redirect_response( string $location, int $code = 302 ): array {
		return self::http_response( $code, array( 'location' => $location ) );
	}

	/** @return array<string, mixed> */
	private static function status_with_retry_after( int $status, string $seconds ): array {
		return self::http_response( $status, array( 'retry-after' => $seconds ) );
	}

	private function archive_provider( string $commit = self::COMMIT_A ): ParityRepositoryProvider {
		return new ParityRepositoryProvider( new ParityProviderArchive( $commit ) );
	}

	/** @return array<string, mixed> */
	private function github_repository_response( bool $is_private = false, string $full_name = 'owner/example', string $repository_id = 'R_example' ): array {
		return self::http_response( 200, body: '{"id":"' . $repository_id . '","full_name":"' . $full_name . '","private":' . ( $is_private ? 'true' : 'false' ) . ',"default_branch":"main"}' );
	}

	/** @return array<string, mixed> */
	private function github_sha_response( string $commit ): array {
		return self::http_response( 200, body: $commit );
	}

	/** @return array<string, mixed> */
	private function github_branch_response( string $commit ): array {
		return self::http_response( 200, body: '{"name":"main","commit":{"sha":"' . $commit . '"}}' );
	}

	private function seed_management_row(
		string $identifier,
		string $provider_repository_id = 'R_example',
		string $repository = 'owner/example',
		string $branch = 'main',
		?string $subdirectory = null,
		int $source_revision = 1,
		bool $seed_token = true
	): void {
		if ( $seed_token ) {
			$this->database->management[ $identifier ] = self::ADOPTION_TOKEN;
		}
		$this->database->management_rows[ $identifier ] = array(
			'provider'               => 'gh',
			'provider_repository_id' => $provider_repository_id,
			'repository'             => $repository,
			'branch'                 => $branch,
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => $subdirectory,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => PackageSource::BRANCH->value,
			'source_revision'        => $source_revision,
		);
	}

	/** @param array<string, mixed> $overrides */
	private function manual_update_command( array $overrides = array() ): PackageOperation {
		return PackageOperation::from_input(
			'update-plugin',
			array_merge(
				array(
					'file'                            => 'example/example.php',
					'repository'                      => 'owner/example',
					'expected_provider'               => 'gh',
					'expected_provider_repository_id' => 'R_example',
					'expected_repository'             => 'owner/example',
					'expected_branch'                 => 'main',
					'expected_credential_id'          => '',
					'expected_subdirectory'           => '',
					'expected_private'                => false,
					'expected_package_slug'           => 'example',
					'expected_deployment_policy'      => 'automatic',
					'expected_source'                 => PackageSource::BRANCH->value,
					'expected_source_revision'        => '1',
					'expected_adoption_token'         => self::ADOPTION_TOKEN,
				),
				$overrides
			)
		);
	}

	/** @param array<string, mixed> $overrides */
	private function manual_install_command( array $overrides = array() ): PackageOperation {
		return PackageOperation::from_input(
			'install-plugin',
			array_merge(
				array(
					'provider'               => 'gh',
					'provider_repository_id' => 'repo-id',
					'repository'             => 'owner/example',
					'branch'                 => 'main',
					'package_slug'           => 'example',
					'expected_identifier'    => 'example/Main.php',
				),
				$overrides
			)
		);
	}

	private function seed_intact_plugin_file( string $version = '1.0.0' ): void {
		$plugin_dir = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example';
		$this->ensure_directory( $plugin_dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O seeds intact plugin file fixture.
		self::assertNotFalse( file_put_contents( $plugin_dir . '/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: {$version}\n*/\n" ) );
	}

	private function seed_prior_webhook_deploy( string $commit, string $delivery_id, bool $mark_mutation = false ): void {
		$prior = $this->running_webhook_update( $commit, $delivery_id );
		$this->attempts->record_resolved_ref( $prior->get_id(), $commit );
		if ( $mark_mutation ) {
			$this->attempts->mark_mutation_started( $prior->get_id() );
		}
		$this->attempts->finish( $prior->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
	}

	private function running_theme_update(): DeploymentAttempt {
		$this->running_update();
		$theme                 = $this->theme();
		$this->themes->managed = $theme;
		$this->seed_management_row( 'example' );
		$request = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::AUTOMATIC, 7, self::MAXIMUM_ARTIFACT_BYTES, 'example', $theme->get_adoption_token() );

		return $this->attempts->admit_and_claim_manual( 'update', 'theme', 'gh', 'R_example', $request, 'main', 'branch', 1 );
	}

	private function running_update( ?string $selected_commit = null ): DeploymentAttempt {
		$identifier = (string) $this->plugins->managed['fixture']->get_identifier();
		$this->seed_management_row( $identifier );
		$request = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::AUTOMATIC,
			7,
			self::MAXIMUM_ARTIFACT_BYTES,
			$identifier,
			self::ADOPTION_TOKEN,
			selected_commit: $selected_commit
		);

		return $this->attempts->admit_and_claim_manual(
			'update',
			'plugin',
			'gh',
			'R_example',
			$request,
			$selected_commit ?? 'main',
			PackageSource::BRANCH->value,
			1
		);
	}

	private function running_install( string $slug, DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC, ?string $expected_identifier = null, bool $is_private = false, ?string $credential_id = null ): DeploymentAttempt {
		$request = new DeploymentRequest(
			'owner/install-plugin',
			$credential_id,
			$is_private,
			'main',
			$slug,
			null,
			$policy,
			7,
			self::MAXIMUM_ARTIFACT_BYTES,
			expected_identifier: $expected_identifier
		);

		return $this->attempts->admit_and_claim_manual(
			'install',
			'plugin',
			'gh',
			'R_install_plugin',
			$request,
			'main',
			PackageSource::BRANCH->value,
			0
		);
	}

	private function running_webhook_update(
		string $commit = self::COMMIT_B,
		string $delivery_id = 'delivery-parity-failure',
		string $branch = 'main',
		?string $subdirectory = null,
		int $source_revision = 1
	): DeploymentAttempt {
		$identifier = (string) $this->plugins->managed['fixture']->get_identifier();
		$this->seed_management_row( $identifier, branch: $branch, subdirectory: $subdirectory, source_revision: $source_revision );
		$request = new DeploymentRequest(
			'owner/example',
			null,
			false,
			$branch,
			'example',
			$subdirectory,
			DeploymentPolicy::AUTOMATIC,
			null,
			self::MAXIMUM_ARTIFACT_BYTES,
			$identifier,
			self::ADOPTION_TOKEN
		);
		$this->attempts->admit_webhook_batch(
			'gh',
			$delivery_id,
			hash( 'sha256', $delivery_id ),
			array(
				array(
					'operation'               => 'update',
					'package_type'            => 'plugin',
					'provider_repository_id'  => 'R_example',
					'requested_ref'           => $commit,
					'package_source'          => PackageSource::BRANCH->value,
					'package_source_revision' => $source_revision,
					'request'                 => $request,
				),
			)
		);
		$attempt = $this->attempts->claim_next();
		return $attempt ?? throw new RuntimeException( 'Missing webhook attempt.' );
	}

	/** @param array<string, string> $entries */
	private function write_zip_fixture( array $entries ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-booster-parity-' );
		if ( false === $path ) {
			throw new RuntimeException( 'Unable to create ZIP fixture path.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		unlink( $path );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Unable to create ZIP fixture.' );
		}
		foreach ( $entries as $entry_path => $contents ) {
			$zip->addFromString( $entry_path, $contents );
		}
		$zip->close();
		$this->fixtures[]                                 = $path;
		$GLOBALS['ran_booster_admitted_download_fixture'] = $path;

		return $path;
	}

	private function download_fixture( string $slug, string $version = '2.0.0' ): string {
		return $this->write_zip_fixture(
			array( $slug . '/' . $slug . '.php' => "<?php\n/*\nPlugin Name: Example\nVersion: {$version}\n*/\n" )
		);
	}

	private function download_theme_fixture(): void {
		$this->write_zip_fixture(
			array( 'example/style.css' => "/*\nTheme Name: Example\nVersion: 2.0.0\n*/\n" )
		);
	}

	private function theme( string $stylesheet = 'example', string $version = '1.0.0' ): Theme {
		$theme = self::build_theme( $stylesheet, $version );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$theme->set_adoption_token( self::ADOPTION_TOKEN );
		$theme->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$theme->set_source( PackageSource::BRANCH, 1 );

		return $theme;
	}

	private function plugin(
		string $identifier = 'example/example.php',
		string $version = '1.0.0',
		string $repository = 'owner/example',
		string $repository_id = 'R_example',
		DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC
	): Plugin {
		$plugin = Plugin::from_wp_array(
			$identifier,
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => $version,
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$plugin->set_adoption_token( 'gh:' . rawurlencode( $repository_id ) . ':11111111-1111-4111-8111-111111111111' );
		$plugin->set_repository( new ManagedRepository( 'gh', $repository, $repository_id, 'main' ) );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_source( PackageSource::BRANCH, 1 );
		return $plugin;
	}

	private function ensure_directory( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		if ( ! is_dir( $path ) && ! mkdir( $path, 0777, true ) && ! is_dir( $path ) ) {
			throw new RuntimeException( 'Unable to create parity test directory.' );
		}
	}

	private function remove_tree( string $path ): void {
		if ( '' === $path || ! is_dir( $path ) ) {
			return;
		}
		$items = scandir( $path );
		if ( false === $items ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$child = $path . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $child ) && ! is_link( $child ) ) {
				$this->remove_tree( $child );
			} elseif ( file_exists( $child ) || is_link( $child ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $child );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		rmdir( $path );
	}
}

/** @implements ArrayAccess<string, string> */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityRequestsHeaders implements ArrayAccess {
	/** @var array<string, list<string>> */
	private array $values = array();

	/** @param array<string, list<string>> $map */
	public function __construct( array $map ) {
		foreach ( $map as $key => $list ) {
			$this->values[ strtolower( $key ) ] = $list;
		}
	}

	/** @return list<string>|null */
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Matches WpOrg\Requests\Utility\CaseInsensitiveDictionary::getValues().
	public function getValues( string $key ): ?array {
		return $this->values[ strtolower( $key ) ] ?? null;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHP ArrayAccess interface method name.
	public function offsetExists( mixed $offset ): bool {
		return is_string( $offset ) && isset( $this->values[ strtolower( $offset ) ] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHP ArrayAccess interface method name.
	public function offsetGet( mixed $offset ): mixed {
		if ( ! is_string( $offset ) || ! isset( $this->values[ strtolower( $offset ) ] ) ) {
			return null;
		}
		return implode( ',', $this->values[ strtolower( $offset ) ] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHP ArrayAccess interface method name.
	public function offsetSet( mixed $offset, mixed $value ): void {
		unset( $offset, $value );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHP ArrayAccess interface method name.
	public function offsetUnset( mixed $offset ): void {
		unset( $offset );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityPluginRepository extends PluginRepository {
	/** @var array<string, Plugin> */
	public array $managed                          = array();
	public ?Plugin $installed                      = null;
	public ?Plugin $by_identifier                  = null;
	public ?PackageMutationResult $adoption_result = null;
	public int $adopt_calls                        = 0;
	public int $folder_lookups                     = 0;

	public function __construct() {}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_plugins retains the production method contract; these inputs do not affect this controlled result.
	public function all_deployment_plugins( ?PackageSource $source = null ): array {
		return $this->managed;
	}

	public function from_slug( string $slug ): Plugin {
		++$this->folder_lookups;
		if ( null !== $this->installed ) {
			return $this->installed;
		}
		foreach ( $this->managed as $plugin ) {
			if ( (string) $plugin->get_slug() === $slug ) {
				return $plugin;
			}
		}
		throw new RuntimeException( 'Missing installed plugin.' );
	}

	public function booster_plugin_from_file( mixed $file ): Plugin {
		if ( null !== $this->by_identifier ) {
			return $this->by_identifier;
		}
		foreach ( $this->managed as $plugin ) {
			if ( (string) $plugin->get_identifier() === (string) $file ) {
				return $plugin;
			}
		}
		throw new RuntimeException( 'Missing managed plugin.' );
	}

	public function installed_plugin_from_file( string $file ): Plugin {
		if ( null !== $this->installed && (string) $this->installed->get_identifier() === $file ) {
			return $this->installed;
		}
		foreach ( $this->managed as $plugin ) {
			if ( (string) $plugin->get_identifier() === $file ) {
				return $plugin;
			}
		}
		throw new RuntimeException( 'Missing installed plugin.' );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of adopt retains the production method contract; these inputs do not affect this controlled result.
	public function adopt( Plugin $plugin ): PackageMutationResult {
		++$this->adopt_calls;
		return $this->adoption_result ?? PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityThemeRepository extends ThemeRepository {
	public ?Theme $managed     = null;
	public int $folder_lookups = 0;
	/** The stylesheet case a case-insensitive filesystem would answer with, when it differs. */
	public ?string $installed_case = null;

	public function __construct() {}

	public function from_slug( string $slug ): Theme {
		++$this->folder_lookups;
		return $this->managed ?? throw new RuntimeException( 'Missing installed theme: ' . $slug );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The SQL boundary fixture returns its one managed theme.
	public function all_deployment_themes( ?PackageSource $source = null ): array {
		return null === $this->managed ? array() : array( 'fixture' => $this->managed );
	}

	public function booster_theme_from_stylesheet( mixed $stylesheet ): Theme {
		return $this->managed ?? throw new RuntimeException( 'Missing managed theme: ' . $stylesheet );
	}

	public function installed_theme_from_stylesheet( string $stylesheet ): Theme {
		if ( null === $this->managed || (string) $this->managed->get_identifier() !== $stylesheet ) {
			throw new RuntimeException( 'Missing installed theme: ' . $stylesheet );
		}
		if ( null === $this->installed_case ) {
			return $this->managed;
		}
		$drifted    = AdmittedBranchHostAdapterParityTest::build_theme( $this->installed_case, $this->managed->get_version() );
		$repository = $this->managed->find_repository();
		if ( null !== $repository ) {
			$drifted->set_repository( $repository );
		}
		$token = $this->managed->get_adoption_token();
		if ( null !== $token ) {
			$drifted->set_adoption_token( $token );
		}
		$drifted->set_deployment_policy( $this->managed->get_deployment_policy() );
		$drifted->set_source( $this->managed->get_source(), $this->managed->get_source_revision() );
		if ( null !== $this->managed->get_subdirectory() ) {
			$drifted->set_subdirectory( $this->managed->get_subdirectory() );
		}

		return $drifted;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityProviderArchive implements ProviderPreparedArchive {
	public string $url        = 'https://example.test/archive.zip';
	public int $cleanup_calls = 0;
	/** @var null|callable(): void */
	public $on_cleanup = null;
	/** @var null|callable(): void */
	public $on_verify = null;

	public function __construct( private string $resolved_ref ) {}

	public function get_url(): string {
		return $this->url;
	}

	public function get_resolved_ref(): string {
		return $this->resolved_ref;
	}

	public function verify_current_head(): void {
		if ( null !== $this->on_verify ) {
			( $this->on_verify )();
		}
	}

	public function cleanup(): void {
		++$this->cleanup_calls;
		if ( null !== $this->on_cleanup ) {
			( $this->on_cleanup )();
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityRepositoryProvider implements RepositoryProvider {
	use SuppliesProviderDiagnostics;

	public int $prepare_calls                 = 0;
	public ?RuntimeException $prepare_failure = null;
	/** @var null|callable(): void */
	public $on_prepare = null;

	public ?ArchiveRequest $last_request = null;

	public function __construct( private ?ParityProviderArchive $archive, private int $archive_api_version = 1 ) {}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: $this->archive_api_version );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		throw new RuntimeException( 'Repository resolution is not part of admitted parity coverage.' );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- The fixture implementation of prepare_archive retains the production method contract; these inputs do not affect this controlled result.
	public function prepare_archive( ArchiveRequest $request ): ProviderPreparedArchive {
		$this->last_request = $request;
		++$this->prepare_calls;
		if ( null !== $this->on_prepare ) {
			( $this->on_prepare )();
		}
		if ( null !== $this->prepare_failure ) {
			throw $this->prepare_failure;
		}
		return $this->archive ?? throw new RuntimeException( 'Missing prepared archive.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityCoreExecutor extends WordPressCorePackageExecutor {
	public int $calls = 0;
	/** @var null|callable(): void */
	public $after_execution = null;

	public function preflight( \RAN\WPBranchUpdater\V1\Runtime\BranchTarget $target, PreparedPackageArtifact $artifact ): void {
		unset( $target, $artifact );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of update_plugin retains the production method contract; these inputs do not affect this controlled result.
	public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
		++$this->calls;
		if ( null !== $this->after_execution ) {
			( $this->after_execution )();
		}
		return CorePackageExecutionResult::succeeded();
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of update_theme retains the production method contract; these inputs do not affect this controlled result.
	public function update_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $stylesheet ): CorePackageExecutionResult {
		return $this->update_plugin( $artifact, $package_slug, $subdirectory, $stylesheet );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of install_plugin retains the production method contract; these inputs do not affect this controlled result.
	public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		++$this->calls;
		if ( null !== $this->after_execution ) {
			( $this->after_execution )();
		}
		return CorePackageExecutionResult::succeeded();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityFailureNotifier implements DeploymentFailureNotifier {
	/** @var list<DeploymentAttempt> */
	public array $attempts = array();
	/** @var list<string> */
	public array $stored_states = array();

	public function __construct( private AttemptRepositoryDatabase $database ) {}

	public function notify( DeploymentAttempt $attempt ): bool {
		$this->attempts[]      = $attempt;
		$this->stored_states[] = (string) ( $this->database->rows[0]['state'] ?? '' );
		return true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Exercises logger screening of an overlong exception class.
final class LongExceptionXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX extends RuntimeException {}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Exercises namespaced exception logging.
final class ParityRunnerException extends RuntimeException {}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound -- The adapter's WordPress function double stays with its destination tests.
namespace RAN\Deployment;

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- This bounded WordPress double supplies alternate theme roots for the real adapter.
function get_theme_root( string $stylesheet = '' ): string {
	return $GLOBALS['ran_booster_parity_theme_roots'][ $stylesheet ] ?? \get_theme_root();
}
