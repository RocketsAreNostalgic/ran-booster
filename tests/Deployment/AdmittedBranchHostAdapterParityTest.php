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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\BranchArchiveTransfer;
use RAN\Deployment\DeploymentActivityJournal;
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
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\CapturesBoosterLog;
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
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use ReflectionFunction;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;
use WP_Theme;
use ZipArchive;

final class AdmittedBranchHostAdapterParityTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;
	use CapturesBoosterLog;

	private const MAXIMUM_ARTIFACT_BYTES = 1048576;
	private const TOKEN_SENTINEL         = 'sntl-cred-7c1d';
	private const URL_SENTINEL           = 'sntl-token-9f3a';
	private const ADOPTION_TOKEN         = 'gh:R_example:11111111-1111-4111-8111-111111111111';
	private const COMMIT_A               = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const COMMIT_B               = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
	private const FIXED_NOW              = '2026-09-14 00:00:00 UTC';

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
		$this->had_activity_options                              = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$this->previous_activity_options                         = $GLOBALS['ran_booster_activity_options'] ?? null;
		$GLOBALS['ran_booster_storage_test_options']             = array();
		$GLOBALS['ran_booster_worker_doing_cron']                = true;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_admitted_filesystem_method']       = 'direct';
		$GLOBALS['ran_booster_admitted_http_calls']              = array();
		$GLOBALS['ran_booster_admitted_sleeps']                  = array();
		$GLOBALS['ran_booster_admitted_http_responses']          = array( 200 );
		$GLOBALS['ran_booster_admitted_temp_root']               = sys_get_temp_dir() . '/ran-booster-admitted-parity-temp';
		unset( $GLOBALS['ran_booster_admitted_http_request_args'], $GLOBALS['ran_booster_admitted_http_guards'], $GLOBALS['ran_booster_parity_theme_roots'] );
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		foreach ( array( ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_PLUGIN_DIR, \get_theme_root(), (string) $GLOBALS['ran_booster_admitted_temp_root'] ) as $directory ) {
			$this->ensure_directory( $directory );
		}
		$file = ABSPATH . 'wp-admin/includes/file.php';
		if ( ! file_exists( $file ) ) {
			$this->write_file( $file, "<?php\n" );
		}

		$this->database = new AttemptRepositoryDatabase();
		$this->bind_wpdb( $this->database );
		$this->attempts         = $this->attempt_repository();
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
			$this->delete_file( $fixture );
		}
		$this->delete_file( WP_PLUGIN_DIR . '/.git' );
		$this->remove_tree( (string) ( $GLOBALS['ran_booster_admitted_temp_root'] ?? '' ) . '/ran-booster-branch-updater' );
		$this->remove_tree( \get_theme_root() . '/example' );
		foreach ( array( 'example', 'new-branch', 'adopt-example' ) as $slug ) {
			$this->remove_tree( WP_PLUGIN_DIR . '/' . $slug );
		}
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['ran_booster_worker_doing_cron'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_admitted_filesystem_method'],
			$GLOBALS['ran_booster_admitted_http_calls'],
			$GLOBALS['ran_booster_admitted_sleeps'],
			$GLOBALS['ran_booster_admitted_http_responses'],
			$GLOBALS['ran_booster_admitted_http_request_args'],
			$GLOBALS['ran_booster_admitted_http_guards'],
			$GLOBALS['ran_booster_admitted_download_fixture'],
			$GLOBALS['ran_booster_admitted_temp_root'],
			$GLOBALS['ran_booster_parity_theme_roots']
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
		$request = $this->deployment_request(
			slug: $slug,
			installed_identifier: 'update' === $operation ? ( 'plugin' === $type ? 'example/example.php' : $slug ) : null,
			adoption_token: 'update' === $operation ? self::ADOPTION_TOKEN : null
		);
		if ( 'update' === $operation ) {
			$this->seed_management_row( (string) $request->installed_identifier );
		}
		$this->themes->managed = $this->theme( stylesheet: $slug );
		$root                  = $alternate ? sys_get_temp_dir() . '/alternate-theme-root' : \get_theme_root();
		$GLOBALS['ran_booster_parity_theme_roots'][ $slug ] = $root;

		$attempt = $this->attempts->admit_and_claim_manual( $operation, $type, 'gh', 'R_example', $request, 'main', 'branch', 'update' === $operation ? 1 : 0 );
		$adapter = $this->adapter( $attempt );

		self::assertSame( ( 'plugin' === $type ? WP_PLUGIN_DIR : $root ) . '/' . $slug, $adapter->target_directory( $adapter->target() ) );
		self::assertTrue( $adapter->target()->allow_parent_vcs_checkout );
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
	public function test_working_copy_refuses_before_durable_mutation( string $marker, string $shape, string $type = 'plugin' ): void {
		$this->enable_activity();
		$target = ( 'theme' === $type ? \get_theme_root() : WP_PLUGIN_DIR ) . '/example';
		$this->ensure_directory( $target );
		$path = $target . '/' . $marker;
		$this->write_file( $target . '/canary.txt', 'installed bytes remain' );
		if ( 'directory' === $shape ) {
			$this->ensure_directory( $path );
		} elseif ( 'link' === $shape ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- Deliberately dangling marker in this disposable target.
			self::assertTrue( symlink( $target . '/absent', $path ) );
		} else {
			$this->write_file( $path, 'gitdir: /unavailable' );
		}
		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$executor = new ParityCoreExecutor();
		$attempt  = 'theme' === $type ? $this->running_theme_update() : $this->running_update();
		$adapter  = $this->adapter( $attempt, new ParityRepositoryProvider( $archive ), $executor );
		if ( 'theme' === $type ) {
			$this->download_theme_fixture();
		} else {
			$this->download_fixture( 'example' );
		}

		self::assertSame( DeploymentOutcome::CODE_POLICY_BLOCKED, $this->deploy( $adapter ) );
		self::assertSame( 0, $executor->calls );
		self::assertStringEqualsFile( $target . '/canary.txt', 'installed bytes remain' );
		if ( 'directory' === $shape ) {
			self::assertDirectoryExists( $path );
		}
		self::assertSame( 1, $archive->cleanup_calls );
		self::assertNull( $adapter->terminal_attempt()->safe_data()['mutation_started_at'] );
		self::assertSame( DeploymentState::FAILED, $adapter->terminal_attempt()->get_state() );
		self::assertSame( 'target_is_working_copy', $this->activity_facts()['branch_refusal'] ?? null );
		self::assertStringNotContainsString( 'branch_refusal', $adapter->terminal_attempt()->get_request()->to_json() );
	}

	/** @return iterable<string,array{string,string,string}> */
	public static function working_copy_markers(): iterable {
		foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $marker ) {
			foreach ( array( 'file', 'directory', 'link' ) as $shape ) {
				yield $marker . ' ' . $shape => array( $marker, $shape, 'plugin' );
			}
		}
		yield 'theme .git directory' => array( '.git', 'directory', 'theme' );
	}

	#[TestWith( array( 'plugin', 'example/example.php' ) )]
	#[TestWith( array( 'theme', 'example' ) )]
	public function test_an_update_reads_its_exact_installed_target_and_never_its_folder( string $type, string $identifier ): void {
		$adapter = $this->adapter( 'plugin' === $type ? $this->running_update() : $this->running_theme_update() );
		$adapter->target();
		self::assertSame( $identifier, $adapter->read_target( 'installed' )['identifier'] ?? null );
		self::assertSame( 0, $this->plugins->folder_lookups + $this->themes->folder_lookups );
	}

	public function test_an_update_refuses_a_case_only_drift_of_its_installed_theme(): void {
		$adapter = $this->adapter( $this->running_theme_update() );
		$adapter->target();
		// A case-insensitive filesystem answers the admitted stylesheet with the folder's other case.
		$this->themes->installed_case = 'Example';
		$this->expectException( RuntimeException::class );
		$adapter->read_target( 'installed' );
	}

	#[TestWith( array( true ) )]
	#[TestWith( array( false ) )]
	public function test_working_copy_observation_does_not_survive_ambiguous_lock_release( bool $storage ): void {
		$this->enable_activity();
		$this->ensure_directory( WP_PLUGIN_DIR . '/example/.git' );
		$adapter                             = $this->update_adapter( $this->archive_provider(), with_fixture: true );
		$this->database->fail_query_contains = $storage ? 'DELETE FROM `wp_options`' : null;
		$this->database->zero_query_contains = $storage ? null : 'DELETE FROM `wp_options`';

		$caught = self::assert_throws(
			BranchFailure::class,
			fn (): string => $this->deploy( $adapter ),
			'Ambiguous ownership cannot commit a working-copy refusal.'
		);
		self::assertTrue( $caught->ambiguous );
		self::assertSame( $storage ? FailureReason::LOCK_STORAGE : FailureReason::LOCK_RELEASE, $caught->reason );
		self::assertSame( 'running', $this->attempt_row()['state'] );
		self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
		self::assertNull( $this->attempt_row()['mutation_started_at'] );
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
		$adapter = $this->adapter( $attempt );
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
		self::assert_omits_all( $lines, array( 'secret-canary', 'branch_detail' ) );
	}

	public function test_reasoned_finish_commit_failure_leaves_no_fact_or_finished_log(): void {
		$this->enable_activity();
		$adapter                     = $this->update_adapter();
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
		self::assertSame( 'running', $this->attempt_row()['state'] );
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
		$lines   = $this->captured_logs(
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
		self::assertIsInt( $rollback, implode( "\n", $queries ) . "\n" . $lines );
		self::assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), array_values( array_filter( array_slice( $queries, 0, $rollback + 1 ), static fn ( string $query ): bool => in_array( $query, array( 'START TRANSACTION', 'ROLLBACK', 'COMMIT' ), true ) ) ) );
		self::assertSame( array(), preg_grep( '/^UPDATE .*SET (?:state|status) =/', array_slice( $queries, 0, $rollback ) ) );
		$settlement = array_slice( $queries, $rollback + 1 );
		self::assertContains( 'START TRANSACTION', $settlement );
		self::assertContains( 'COMMIT', $settlement );
		self::assertSame( 1, preg_match_all( "/^UPDATE .*SET state = 'failed'/m", implode( "\n", $settlement ) ) );
		self::assertSame( 1, preg_match_all( "/^UPDATE .*SET status = 'failed'/m", implode( "\n", $settlement ) ) );
		self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
		self::assertNull( $this->attempt_row()['mutation_started_at'] );
		self::assertSame( 0, $executor->calls );
		self::assertSame( 1, $archive->cleanup_calls );
		self::assertSame( array(), $this->database->option_rows );
		self::assertDirectoryExists( $target . '/.git' );
		self::assert_contains_all(
			$lines,
			array(
				'"exception_class":"RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure"',
				'"exception_code":"0"',
				$this->attempt_row()['correlation_id'],
			)
		);
		self::assert_omits_all( $lines, array( 'target_is_working_copy', 'Deadlock', 'attempt finished' ) );
		if ( $settlement_fails ) {
			self::assertInstanceOf( DeploymentStorageFailure::class, $caught );
			self::assertTrue( $caught->is_left_running() );
			self::assertNull( $result );
			self::assertSame( 'running', $this->attempt_row()['state'] );
			self::assertSame( 'running', $this->activity_facts()['deployment_state'] );
			self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
			self::assertStringNotContainsString( 'attempt reconciled as stopped', $lines );
		} else {
			self::assertNull( $caught );
			self::assertIsArray( $result );
			self::assertSame( 'worker_stopped', $result['outcome_code'] );
			self::assertSame( 'failed', $this->attempt_row()['state'] );
			self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] );
			self::assertSame( 1, substr_count( $lines, 'attempt reconciled as stopped' ) );
			$this->database->on_lock_release = null;
			[ $healthy, $healthy_lines ]     = $this->capture_with_logs( static fn (): array => $coordinator->execute_manual( $command ) );
			self::assertSame( 'policy_blocked', $healthy['outcome_code'] );
			self::assertNotSame( $result['correlation_id'], $healthy['correlation_id'] );
			self::assertSame( 1, substr_count( $healthy_lines, 'attempt finished' ), $healthy_lines );
			self::assertSame( 1, preg_match( '/attempt finished \{[^\n]*"outcome_code":"policy_blocked"[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $healthy_lines ), $healthy_lines );
			$facts = json_decode( (string) $this->database->activity_rows[1]['facts'], true );
			self::assertSame( 'target_is_working_copy', $facts['branch_refusal'] ?? null );
		}
	}

	public function test_cron_working_copy_refusal_keeps_one_fact_and_one_repository_log(): void {
		$this->enable_activity();
		$target = WP_PLUGIN_DIR . '/example';
		$this->ensure_directory( $target . '/.git' );
		$this->download_fixture( 'example' );
		$attempt  = $this->running_webhook_update( self::COMMIT_A );
		$executor = new ParityCoreExecutor();
		$lines    = $this->captured_logs(
			function () use ( $executor ): void {
				self::assertSame( 'processed', $this->run_queued_worker_once( $this->archive_provider(), $executor )['status'] );
			}
		);

		self::assertSame( 'target_is_working_copy', $this->activity_facts()['branch_refusal'] ?? null );
		self::assertSame( $attempt->get_id(), $this->activity_facts()['deployment_attempt_id'] ?? null );
		self::assertSame( 1, substr_count( $lines, '"branch_refusal":"target_is_working_copy"' ) );
		self::assertSame( 0, $executor->calls );
		self::assertSame( array(), Recorder::fired(), 'A working copy installs nothing, so nothing is announced.' );
		self::assertDirectoryExists( $target . '/.git' );
	}

	public function test_missing_target_ancestor_marker_and_composer_metadata_do_not_refuse(): void {
		$target = WP_PLUGIN_DIR . '/example';
		$marker = WP_PLUGIN_DIR . '/.git';
		self::assertDirectoryDoesNotExist( $target );
		self::assertFileDoesNotExist( $marker );
		$this->write_file( $marker, 'ancestor' );
		foreach ( array(
			'missing target with ancestor marker' => false,
			'composer metadata only'              => true,
		) as $case => $metadata ) {
			if ( $metadata ) {
				$this->ensure_directory( $target );
				$this->write_file( $target . '/composer.json', '{}' );
			}
			$executor                  = new ParityCoreExecutor();
			$executor->after_execution = function (): void {
				$this->plugins->managed['fixture'] = $this->plugin( version: '2.0.0' );
			};
			$adapter                   = $this->update_adapter( $this->archive_provider(), $executor, with_fixture: true );
			self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->deploy( $adapter ), $case );
			self::assertSame( 1, $executor->calls, $case );
			$this->plugins->managed['fixture'] = $this->plugin();
		}
	}

	#[TestWith( array( false, '0123456789abcdef0123456789abcdef01234567' ), 'public update' )]
	#[TestWith( array( true, '1234567890abcdef1234567890abcdef12345678' ), 'private manual install' )]
	public function test_guarded_github_archive_retains_post_download_head_authority_until_runner_verification( bool $private_install, string $commit ): void {
		$executor = $this->upgrading_plugin_executor();
		if ( $private_install ) {
			$adapter = $this->private_github_install_adapter( $commit, 'github-resolution-token-canary', $executor );
		} else {
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
				array( $this->github_repository_response(), $this->github_sha_response( $commit ) )
			);
			$adapter = $this->update_adapter( $this->guarded_github_provider(), $executor, with_fixture: true );
		}

		$outcome = $this->deploy( $adapter );

		self::assertSame(
			DeploymentOutcome::CODE_DEPLOYED,
			$outcome,
			sprintf(
				'Expected post-cleanup head verification before mutation; got outcome=%s resolved_ref=%s mutation_started_at=%s executor_calls=%d.',
				$outcome,
				(string) ( $this->attempt_row()['resolved_ref'] ?? '' ),
				null === ( $this->attempt_row()['mutation_started_at'] ?? null ) ? 'null' : 'set',
				$executor->calls
			)
		);
		self::assertSame( 1, $executor->calls );
		self::assertSame( $commit, $this->attempt_row()['resolved_ref'] );
		self::assertNotNull( $this->attempt_row()['mutation_started_at'] );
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
		$adapter = $this->private_github_install_adapter();
		$this->queue_http( $responses );
		$adapter->acquire_archive()->cleanup();

		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		$calls = $this->http_calls();
		self::assertCount( count( $expected_auth ), $calls );
		$expected_url = 'https://api.github.com/repos/owner/install-plugin/zipball/' . self::COMMIT_A;
		foreach ( $expected_auth as $index => $authenticated ) {
			$label = 'request #' . $index;
			self::assertSame( $authenticated, hash_equals( 'Bearer ' . self::TOKEN_SENTINEL, $calls[ $index ]['arguments']['headers']['Authorization'] ?? '' ), $label );
			self::assertSame( $expected_url, $calls[ $index ]['url'], $label );
			if ( is_array( $responses[ $index ] ) ) {
				$expected_url = $responses[ $index ]['headers']['location'] ?? $expected_url;
			}
			self::assertSame( $authenticated, isset( $calls[ $index ]['arguments']['headers']['Authorization'] ), $label );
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
		$adapter = $this->private_github_install_adapter();
		$this->queue_http( $responses );
		$lines = $this->captured_logs(
			fn () => $this->assert_prepare_fails(
				$adapter,
				DeploymentOutcome::from_provider_failure( new RuntimeException( '', $status ) )->get_code(),
				'A second archive redirect must be refused.'
			)
		);

		$calls = $this->http_calls();
		self::assertCount( count( $expected_auth ), $calls );
		foreach ( $expected_auth as $index => $authenticated ) {
			self::assertSame( $authenticated, isset( $calls[ $index ]['arguments']['headers']['Authorization'] ), 'request #' . $index );
		}
		self::assert_contains_all( $lines, array( '"event":"archive_redirect_limit"', '"http_status":"' . $status . '"' ) );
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
		$adapter  = $this->update_adapter( $this->archive_provider(), with_fixture: true );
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
		$this->queue_http( array( self::redirect_response( $redirect ), 200 ) );
		if ( $allowed ) {
			$adapter->acquire_archive()->cleanup();
		} else {
			$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_ARCHIVE_URL_INVALID, 'Disallowed redirect headers must refuse.' );
		}
		self::assertCount( $allowed ? 2 : 1, $this->http_calls() );
	}

	#[TestWith( array( 'stream', false ), 'stream disabled' )]
	#[TestWith( array( 'filename', 'other-fixture' ), 'destination changed' )]
	#[TestWith( array( 'redirection', 1 ), 'automatic redirects enabled' )]
	#[TestWith( array( 'ran_booster_stream', null ), 'request identity removed' )]
	#[TestWith( array( 'limit_response_size', 1 ), 'byte limit changed' )]
	public function test_changed_retry_stream_preserves_the_transient_before_transport( string $field, mixed $value ): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true );
		\RAN\RepositoryProvider\add_filter(
			'http_request_args',
			static function ( array $args ) use ( $field, $value ): array {
				if ( array() !== $GLOBALS['ran_booster_admitted_http_calls'] ) {
					$args[ $field ] = $value;
				}
				return $args;
			}
		);
		$this->queue_http( array( self::status_with_retry_after( 429, '0' ), 404 ) );
		$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, 'Changed stream configuration must refuse the retry.' );
		self::assertCount( 1, $this->http_calls() );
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
		$this->queue_http( array( self::status_with_retry_after( 429, '0' ), 304, 200 ) );
		$adapter->acquire_archive()->cleanup();
		$calls = $this->http_calls();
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
		$this->queue_http( array( self::status_with_retry_after( 429, '0' ), 404 ) );
		$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, 'The refused retry must preserve the original throttle.' );
		self::assertCount( 1, $this->http_calls() );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_private_provider_without_retry_authority_stops_on_the_initial_transient(): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->adapter( $this->running_install( 'example', is_private: true, credential_id: 'fixture' ), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$this->queue_http( array( self::status_with_retry_after( 503, '0' ), 404 ) );
		$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, 'Private archive without fresh authorization must retain the transient outcome.' );
		self::assertCount( 1, $this->http_calls() );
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
		$adapter  = $this->adapter( $this->running_webhook_update( $commit ), $this->guarded_github_provider(), $executor );

		self::assertSame( $expected_outcome, $this->deploy( $adapter ) );
		self::assertCount( 4, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		self::assertSame( $expected_executor_calls, $executor->calls );
		self::assertSame( $commit, $this->attempt_row()['resolved_ref'] );
		if ( 0 === $expected_executor_calls ) {
			self::assertNull( $this->attempt_row()['mutation_started_at'] );
		}
	}

	public function test_coordinator_preserves_initial_identity_and_refuses_wrong_archive_main(): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$this->download_fixture( 'example' );
		$result = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_manual( $this->manual_install_command() );
		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'example/Main.php', DeploymentRequest::from_json( (string) $this->attempt_row()['request_json'] )->expected_identifier );
		self::assertSame( 0, $this->plugins->adopt_calls );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_initial_identity_survives_admission_and_blocks_wrong_or_drifted_installed_main_file(): void {
		$attempt = $this->running_install( 'example', expected_identifier: 'example/Main.php' );
		self::assertSame( 'example/Main.php', $attempt->get_request()->expected_identifier );
		self::assertNull( $attempt->get_request()->installed_identifier );
		$adapter = $this->adapter( $attempt );
		self::assertSame( 'example/Main.php', $adapter->target()->expected_identifier );

		// Wrong main file present on disk refuses read_target() and adopt_managed().
		$this->plugins->installed = $this->plugin();
		self::assert_throws(
			RuntimeException::class,
			static fn () => $adapter->read_target( 'installed' ),
			'A different installed main file must refuse.',
			'The installed package identity is unavailable.'
		);
		self::assertFalse( $adapter->adopt_managed( 'example/example.php' ) );

		// Matching read_target() followed by post-observation drift still refuses adopt_managed().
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
		$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID, 'A different resolved commit must refuse.' );
		self::assertSame( 1, $archive->cleanup_calls );
		self::assertSame( array(), $this->http_calls() );
	}

	public function test_concrete_provider_download_is_bounded_and_cleans_after_success(): void {
		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$adapter  = $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true );
		$artifact = $adapter->acquire_archive();

		self::assertCount( 1, $this->http_calls() );
		$arguments = $this->http_calls()[0]['arguments'];
		self::assertTrue( $arguments['stream'] );
		self::assertTrue( $arguments['reject_unsafe_urls'] );
		self::assertSame( self::MAXIMUM_ARTIFACT_BYTES + 1, $arguments['limit_response_size'] );
		self::assertSame( 1, $archive->cleanup_calls );
		$artifact->cleanup();
	}

	public function test_the_download_guard_marks_its_request_arguments_sensitive(): void {
		$adapter = $this->update_adapter( $this->archive_provider(), with_fixture: true );
		$marked  = array();
		$GLOBALS['ran_booster_admitted_http_request_args'] = static function () use ( &$marked ): void {
			// Irreducible parameter-attribute inspection: PHP exposes #[SensitiveParameter] on closures only via reflection.
			foreach ( $GLOBALS['ran_booster_admitted_http_guards'] ?? array() as $guard ) {
				$parameter = ( new ReflectionFunction( $guard ) )->getParameters()[1];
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
		$adapter = $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true );
		$this->queue_http( array( self::status_with_retry_after( $status, $retry_after ), 200 ) );

		$artifact = $adapter->acquire_archive();

		self::assertCount( 2, $this->http_calls() );
		self::assertSame( array( (int) $retry_after ), $GLOBALS['ran_booster_admitted_sleeps'] );
		self::assertSame( 1, $archive->cleanup_calls );
		$artifact->cleanup();
	}

	/** @return iterable<string, array{0: list<int|string|array<string, mixed>>, 1: string, 2?: int, 3?: list<int>, 4?: ?string, 5?: ?string, 6?: ?string}> */
	public static function archive_download_failure_cases(): iterable {
		$limited     = DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED;
		$unavailable = DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE;
		$download    = DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED;
		$secret_url  = 'https://cdn.example.test/signed.zip?token=' . self::URL_SENTINEL;
		$wp_error    = static fn ( string $code, string $message ): array => array(
			'ran_booster_test_wp_error' => true,
			'code'                      => $code,
			'message'                   => $message . $secret_url,
		);

		yield 'rate limit: 403 with an exhausted quota' => array( array( self::http_response( 403, array( 'x-ratelimit-remaining' => '0' ) ) ), $limited );
		yield 'rate limit: 403 with Retry-After' => array( array( self::status_with_retry_after( 403, '30' ) ), $limited );
		yield 'plain 403 stays access denied' => array( array( self::http_response( 403, array( 'x-ratelimit-remaining' => '12' ) ) ), DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED );
		yield '429 beyond the cap is not waited for' => array( array( self::status_with_retry_after( 429, '60' ) ), $limited );
		yield '429 with no header is not retried' => array( array( 429 ), $limited );
		yield '503 with no header is not retried' => array( array( 503 ), $unavailable );
		yield '503 with a non-numeric Retry-After is not retried' => array( array( self::status_with_retry_after( 503, 'Wed, 21 Oct 2026 07:28:00 GMT' ) ), $unavailable );
		yield '429 retried once at the cap, then refused' => array( array( self::status_with_retry_after( 429, '5' ), self::status_with_retry_after( 429, '5' ) ), $limited, 2, array( 5 ) );
		yield 'wp_error transport failure' => array( array( 'wp_error' ), $download );
		yield 'terminal 404 response' => array( array( 404 ), DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING );
		yield 'unsafe plain HTTP archive URL' => array( array( 200 ), DeploymentOutcome::CODE_ARCHIVE_URL_INVALID, 0, array(), 'http://example.test/archive.zip' );
		yield 'redirect 302' => array(
			array(
				self::redirect_response( 'https://cdn.example.test/hop1.zip' ),
				self::redirect_response( 'https://cdn.example.test/hop2.zip?token=' . self::URL_SENTINEL ),
			),
			DeploymentOutcome::CODE_PROVIDER_REDIRECTED,
			2,
			array(),
			null,
			'redirect_blocked',
		);
		yield 'timeout 408' => array( array( 408 ), $unavailable, 1, array(), null, 'http_timeout' );
		yield 'conflict 409' => array( array( 409 ), DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 1, array(), null, 'http_4xx_other' );
		yield 'legal 451' => array( array( 451 ), DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 1, array(), null, 'http_4xx_other' );
		yield 'server 500' => array( array( 500 ), $unavailable, 1, array(), null, 'http_5xx' );
		yield 'wp_error timeout' => array( array( $wp_error( 'http_request_failed', 'cURL error 28: Operation timed out on ' ) ), $download, 1, array(), null, 'http_timeout', 'wp_http.http_request_failed' );
		yield 'wp_error dns' => array( array( $wp_error( 'http_request_failed', 'cURL error 6: Could not resolve host ' ) ), $download, 1, array(), null, 'dns_failed', 'wp_http.http_request_failed' );
		yield 'wp_error tls' => array( array( $wp_error( 'http_request_failed', 'cURL error 60: SSL certificate problem for ' ) ), $download, 1, array(), null, 'tls_failed', 'wp_http.http_request_failed' );
		yield 'wp_error blocked site' => array( array( $wp_error( 'http_request_not_executed', 'User has blocked requests through HTTP. ' ) ), $download, 1, array(), null, 'blocked_by_site', 'wp_http.http_request_not_executed' );
	}

	/**
	 * @param list<int|string|array<string, mixed>> $responses
	 * @param list<int>                             $sleeps
	 */
	#[DataProvider( 'archive_download_failure_cases' )]
	public function test_concrete_provider_download_failures_map_log_and_clean(
		array $responses,
		string $code,
		int $calls = 1,
		array $sleeps = array(),
		?string $url = null,
		?string $expected_log_reason = null,
		?string $expected_source_code = null
	): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		if ( null !== $url ) {
			$archive->url = $url;
		}
		$adapter = $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true );
		$this->queue_http( $responses );

		$lines = $this->captured_logs(
			fn () => $this->assert_prepare_fails( $adapter, $code, 'Admitted archive download must be refused.' )
		);

		self::assertCount( $calls, $this->http_calls() );
		self::assertSame( $sleeps, $GLOBALS['ran_booster_admitted_sleeps'] );
		self::assertSame( 1, $archive->cleanup_calls );
		if ( null !== $expected_log_reason ) {
			self::assertStringContainsString( '"reason":"' . $expected_log_reason . '"', $lines );
			self::assert_omits_all( $lines, array( self::URL_SENTINEL, 'cdn.example.test' ) );
		}
		if ( null !== $expected_source_code ) {
			self::assertStringContainsString( '"source_code":"' . $expected_source_code . '"', $lines );
		}
	}

	#[TestWith( array( self::MAXIMUM_ARTIFACT_BYTES + 1, DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE ), 'over the limit' )]
	#[TestWith( array( self::MAXIMUM_ARTIFACT_BYTES, DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID ), 'at the limit' )]
	public function test_concrete_provider_download_over_the_size_limit_is_too_large_not_corrupt( int $bytes, string $code ): void {
		$adapter = $this->update_adapter( $this->archive_provider() );
		$this->write_file( $this->download_fixture( 'example' ), str_repeat( 'a', $bytes ) );

		// An at-limit file passes the size check and then fails as an invalid ZIP, never as too large.
		$this->assert_prepare_fails( $adapter, $code, 'Expected size-boundary refusal.' );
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
		yield '302 with a token query, then 503' => array( array( $redirect, 503 ), null, DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE );
		yield 'a second redirect' => array( array( $redirect, $redirect, 200 ), null, DeploymentOutcome::CODE_PROVIDER_REDIRECTED );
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
	public function test_failed_download_keeps_credentialed_urls_out_of_exceptions_and_sinks( array $responses, ?string $url, string $code ): void {
		$this->enable_activity();
		$archive = new ParityProviderArchive( self::COMMIT_A );
		if ( null !== $url ) {
			$archive->url = $url;
		}
		$this->download_fixture( 'example' );

		// 1. Direct adapter boundary throws only the closed code with no previous exception or URL trace leak.
		$this->queue_http( $responses );
		$adapter = $this->update_adapter( new ParityRepositoryProvider( $archive ) );
		$failure = $this->assert_prepare_fails( $adapter, $code, 'The download must be refused.' );
		self::assertNull( $failure->getPrevious() );
		self::assertStringNotContainsString( self::URL_SENTINEL, $failure->getMessage() . $failure->getTraceAsString() );

		// 2. End-to-end coordinator run keeps the signed URL sentinel out of logs, DB, activity, and outcome.
		$this->database->rows          = array();
		$this->database->activity_rows = array();
		$this->queue_http( $responses );
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->execute_claimed_update( new ParityRepositoryProvider( $archive ), with_fixture: false )
		);
		self::assertSame( $code, $outcome->get_code() );
		self::assertSame( $code, $this->attempt_row()['outcome_code'] );
		$this->assert_sentinel_absent_from_sinks( self::URL_SENTINEL, $lines, $outcome );
	}

	#[TestWith( array( "not a zip /private/path token=abc\n", DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID, '0', 'RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure' ), 'not a zip' )]
	#[TestWith( array( null, DeploymentOutcome::CODE_PACKAGE_PLUGIN_MISSING, '0', 'RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure' ), 'no plugin header' )]
	public function test_validator_causes_map_to_reserved_outcomes_and_log_only_class_and_code( ?string $bytes, string $outcome, string $code, string $logged_class ): void {
		$adapter = $this->update_adapter( $this->archive_provider() );
		if ( null === $bytes ) {
			$this->write_zip_fixture( array( 'example/example.php' => "<?php\n" ) );
		} else {
			$this->write_file( $this->download_fixture( 'example' ), $bytes );
		}
		$lines = $this->captured_logs(
			fn () => $this->assert_prepare_fails( $adapter, $outcome, 'The invalid archive must be refused.' )
		);
		self::assertStringContainsString( '"exception_class":"' . $logged_class . '","exception_code":"' . $code . '"', $lines );
		self::assert_omits_all( $lines, array( 'private', 'token=abc', 'not a readable' ) );
	}

	public function test_post_mutation_managed_snapshot_drift_finishes_interrupted(): void {
		$executor                  = new ParityCoreExecutor();
		$adapter                   = $this->update_adapter( $this->archive_provider(), $executor, with_fixture: true );
		$this->plugins->installed  = $this->plugin( version: '2.0.0' );
		$executor->after_execution = function (): void {
			$this->plugins->managed = array( 'fixture' => $this->plugin( repository: 'other/example' ) );
		};

		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $this->deploy( $adapter ) );
		self::assertSame( 1, $executor->calls );
		self::assertSame( DeploymentState::NEEDS_ATTENTION->value, $this->attempt_row()['state'] );
		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $this->attempt_row()['outcome_code'] );
	}

	public function test_repository_source_owner_appearing_after_preparation_blocks_mutation(): void {
		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$executor = new ParityCoreExecutor();
		$adapter  = $this->adapter( $this->running_install( 'new-branch' ), new ParityRepositoryProvider( $archive ), $executor );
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

		self::assertSame( DeploymentOutcome::CODE_REPOSITORY_SOURCE_CONFLICT, $this->deploy( $adapter ) );
		self::assertSame( 0, $executor->calls );
		self::assertNull( $this->attempt_row()['mutation_started_at'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	#[TestWith( array( false ), 'exact replacement lock token preserved' )]
	#[TestWith( array( true ), 'lock release storage failure leaves attempt running' )]
	public function test_lock_release_failure_leaves_attempt_running( bool $storage_failure ): void {
		$adapter = $this->update_adapter( $this->archive_provider() );
		if ( $storage_failure ) {
			$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
		}

		$caught = self::assert_throws(
			BranchFailure::class,
			fn () => $adapter->with_lock(
				function () use ( $storage_failure ): string {
					if ( ! $storage_failure ) {
						$this->database->option_rows['auto_updater.lock'] = '1777777777';
					}
					return 'mutated';
				}
			),
			'Ambiguous lock release must fail closed.'
		);
		self::assertTrue( $caught->ambiguous );
		self::assertSame( $storage_failure ? FailureReason::LOCK_STORAGE : FailureReason::LOCK_RELEASE, $caught->reason );
		self::assertSame( DeploymentState::RUNNING->value, $this->attempt_row()['state'] );
		if ( $storage_failure ) {
			self::assertArrayHasKey( 'auto_updater.lock', $this->database->option_rows );
		} else {
			self::assertSame( '1777777777', $this->database->option_rows['auto_updater.lock'] );
		}
	}

	public function test_successful_coordinator_run_is_unchanged_and_logs_no_throw(): void {
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->execute_claimed_update( executor: $this->upgrading_plugin_executor() )
		);

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome->get_code() );
		self::assertSame( DeploymentState::SUCCEEDED->value, $this->attempt_row()['state'] );
		self::assertStringNotContainsString( 'deployment execution threw', $lines );
	}

	#[TestWith( array( 'manual' ), 'manual install' )]
	#[TestWith( array( 'reinstall' ), 'reinstall from the queue' )]
	#[TestWith( array( 'push' ), 'push delivery' )]
	public function test_a_deployed_branch_route_announces_one_install_after_the_updater_lock_is_released( string $route ): void {
		$lock_held = array();
		Recorder::listen(
			function () use ( &$lock_held ): void {
				$lock_held[] = array_key_exists( 'auto_updater.lock', $this->database->option_rows );
			}
		);
		$this->download_fixture( 'example' );
		$coordinator = $this->coordinator( $this->archive_provider(), executor: $this->upgrading_plugin_executor() );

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
		$provider = $this->failing_provider( new RuntimeException( 'expired credential', 401 ) );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, $this->coordinator( $provider )->execute_claimed( $this->running_webhook_update() )->get_code() );
		self::assertSame( array(), Recorder::fired() );

		// The files were written, but the installed version is not the archive's, so the install is not a success.
		$this->database->rows = array();
		self::assertSame( DeploymentOutcome::CODE_INSTALLED_VERSION_MISMATCH, $this->execute_claimed_update()->get_code() );
		self::assertSame( array(), Recorder::fired() );
	}

	public function test_a_throwing_listener_leaves_the_branch_deployment_succeeded_and_is_logged(): void {
		Recorder::listen(
			static function (): never {
				throw new DomainException( 'token=listener-secret-sentinel' );
			}
		);
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->execute_claimed_update( executor: $this->upgrading_plugin_executor() )
		);

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome->get_code() );
		self::assertSame( DeploymentState::SUCCEEDED->value, $this->attempt_row()['state'] );
		self::assertArrayNotHasKey( 'auto_updater.lock', $this->database->option_rows );
		self::assertStringContainsString( 'package installed listener failed', $lines );
		self::assert_omits_all( $lines, array( 'deployment execution threw', 'listener-secret-sentinel' ) );
	}

	#[TestWith( array( 'DELETE FROM `wp_options`', DeploymentOutcome::CODE_INTERRUPTED, DeploymentState::NEEDS_ATTENTION, true, '"exception_class":"RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure"' ), 'lock release storage failure settles interrupted' )]
	#[TestWith( array( 'SET mutation_started_at', DeploymentOutcome::CODE_WORKER_STOPPED, DeploymentState::FAILED, false, null ), 'mutation start record failure settles worker_stopped' )]
	public function test_storage_throw_during_execution_settles_and_logs_without_message_text(
		string $fail_query,
		string $expected_outcome,
		DeploymentState $expected_state,
		bool $mutation_started,
		?string $expected_class_fragment
	): void {
		$this->enable_activity();
		$this->database->fail_query_contains = $fail_query;
		[ $outcome, $lines ]                 = $this->capture_with_logs( fn (): DeploymentOutcome => $this->execute_claimed_update() );

		self::assertSame( $expected_outcome, $outcome->get_code() );
		self::assertSame( $expected_state->value, $this->attempt_row()['state'] );
		self::assertSame( $expected_outcome, $this->attempt_row()['outcome_code'] );
		if ( ! $mutation_started ) {
			self::assertNull( $this->attempt_row()['mutation_started_at'] );
		}
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		self::assertStringContainsString( 'deployment execution threw', $lines );
		if ( null !== $expected_class_fragment ) {
			self::assertStringContainsString( $expected_class_fragment, $lines );
		}
		self::assertStringNotContainsString( 'database details must not escape', $lines );
	}

	#[TestWith( array( false, DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED ), 'terminal provider failure notifies after durable finish' )]
	#[TestWith( array( true, DeploymentOutcome::CODE_INTERRUPTED, DeploymentState::NEEDS_ATTENTION ), 'throw settlement notifies once after durable finish' )]
	public function test_webhook_failure_notifies_once_after_durable_finish( bool $via_throw, string $expected_code, DeploymentState $expected_state ): void {
		$this->enable_activity();
		$notifier = new ParityFailureNotifier( $this->database );
		if ( $via_throw ) {
			$this->download_fixture( 'example' );
			$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
			$provider                            = $this->archive_provider();
			$attempt                             = $this->running_webhook_update( self::COMMIT_A );
		} else {
			$provider = $this->failing_provider( new RuntimeException( 'expired credential', 401 ) );
			$attempt  = $this->running_webhook_update();
		}

		$outcome = $this->coordinator( $provider, $notifier )->execute_claimed( $attempt );

		self::assertSame( $expected_code, $outcome->get_code(), (string) $this->attempt_row()['outcome_code'] );
		self::assertCount( 1, $notifier->attempts );
		self::assertSame( $expected_state->value, $notifier->stored_states[0] );
		self::assertSame( $expected_state, $notifier->attempts[0]->get_state() );
		self::assertSame( $expected_code, $notifier->attempts[0]->get_outcome()?->get_code() );
		if ( $via_throw ) {
			self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		}
	}

	public function test_unattended_cron_bulk_failure_notifies_but_interactive_manual_reinstall_does_not(): void {
		$this->enable_activity();
		$provider    = $this->failing_provider( new RuntimeException( 'upstream outage', 502 ) );
		$notifier    = new ParityFailureNotifier( $this->database );
		$coordinator = $this->coordinator( $provider, $notifier );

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
		self::assertSame( 'running', $this->attempt_row()['state'] );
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
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->running_update();
		$this->database->fail_query_contains = 'SET mutation_started_at';
		$result                              = $this->run_queued_worker_once( $this->archive_provider() );
		self::assertSame( 'processed', $result['status'] );
		self::assertSame( 'worker_stopped', $this->attempt_row()['outcome_code'] );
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
		$attempt                             = $this->running_update();
		[ $outcome, $lines ]                 = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->coordinator( $this->archive_provider(), executor: $this->upgrading_plugin_executor() )->execute_claimed( $attempt )
		);
		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $outcome->get_code() );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null, $lines );
		self::assertStringNotContainsString( 'secret-shaped-private-value', $lines . (string) \RAN\Activity\wp_json_encode( $this->database->activity_rows ) );
		self::assert_contains_all( $lines, array( $attempt->get_correlation_id(), '"exception_code":"42"' ) );
		if ( $class_is_safe ) {
			self::assertStringContainsString( '"exception_class":"RAN\\\\Tests\\\\Deployment\\\\ParityRunnerException"', $lines );
		}
	}

	public function test_row_already_settled_by_someone_else_keeps_the_original_failure(): void {
		$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
		$executor                            = new ParityCoreExecutor();
		$executor->after_execution           = function (): void {
			$this->database->rows[0]['state']        = DeploymentState::FAILED->value;
			$this->database->rows[0]['outcome_code'] = DeploymentOutcome::CODE_WORKER_STOPPED;
			$this->database->rows[0]['finished_at']  = '2026-09-14 00:00:00';
		};
		$caught                              = self::assert_throws(
			BranchFailure::class,
			fn () => $this->execute_claimed_update( executor: $executor ),
			'Already-settled row must rethrow the original lock storage failure.'
		);
		self::assertTrue( $caught->ambiguous );
		self::assertSame( FailureReason::LOCK_STORAGE, $caught->reason );
		self::assertSame( DeploymentOutcome::CODE_WORKER_STOPPED, $this->attempt_row()['outcome_code'] );
		self::assertSame( DeploymentState::FAILED->value, $this->attempt_row()['state'] );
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
		self::assertSame( DeploymentState::RUNNING->value, $this->attempt_row()['state'] );
		self::assertStringContainsString( 'deployment attempt left running', $lines );
		self::assertStringNotContainsString( 'database details must not escape', $lines );
	}

	public function test_single_file_plugin_is_rejected_before_provider_contact(): void {
		$this->plugins->managed = array( 'fixture' => $this->plugin( identifier: 'example.php' ) );
		$provider               = $this->archive_provider();

		$outcome = $this->execute_claimed_update( $provider, with_fixture: false );

		self::assertSame( DeploymentOutcome::CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED, $outcome->get_code() );
		self::assertSame( 0, $provider->prepare_calls );
		self::assertSame( DeploymentState::FAILED->value, $this->attempt_row()['state'] );
	}

	#[TestWith( array( true, DeploymentOutcome::CODE_DEPLOYED, DeploymentState::SUCCEEDED ), 'exact conflict remains verified success' )]
	#[TestWith( array( false, DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, DeploymentState::NEEDS_ATTENTION ), 'mismatched conflict becomes persistence uncertain' )]
	public function test_adoption_conflict_resolution( bool $exact, string $expected_outcome, DeploymentState $expected_state ): void {
		$slug    = 'adopt-example';
		$adapter = $this->adapter( $this->running_install( $slug, DeploymentPolicy::MANUAL ), $this->archive_provider() );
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
		self::assertSame( $expected_state->value, $this->attempt_row()['state'] );
		self::assertSame( 1, $this->plugins->adopt_calls );
	}

	/** @return iterable<string, array{bool, RuntimeException, string, list<string>, list<string>}> */
	public static function provider_failure_logging_cases(): iterable {
		yield 'raw runtime exception maps status and scrubs secrets' => array(
			false,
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
			false,
			new ProviderRequestFailed( new ProviderFailure( 'rate_limited_secondary', 403, 30 ) ),
			DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
			array( '"reason":"rate_limited_secondary","http_status":403,"retry_after":30' ),
			array(),
		);
		yield 'head verification failure logs by reason and maps to closed outcome' => array(
			true,
			new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 500 ) ),
			DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE,
			array(
				'branch head verification failed',
				'"reason":"http_5xx","http_status":500',
				'"step":"verify_current_head"',
			),
			array(),
		);
	}

	/**
	 * @param list<string> $expected_fragments
	 * @param list<string> $forbidden_fragments
	 */
	#[DataProvider( 'provider_failure_logging_cases' )]
	public function test_a_provider_failure_is_logged_by_reason_and_maps_to_the_closed_outcome(
		bool $at_verification,
		RuntimeException $exception,
		string $expected_outcome,
		array $expected_fragments,
		array $forbidden_fragments
	): void {
		$provider            = $this->provider_failing_at( $at_verification, $exception );
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->execute_claimed_update( $provider, with_fixture: $at_verification )
		);

		self::assertSame( $expected_outcome, $outcome->get_code() );
		self::assert_contains_all( $lines, $expected_fragments );
		self::assert_omits_all( $lines, $forbidden_fragments );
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

	#[TestWith( array( false, 401 ), 'archive request, status 401' )]
	#[TestWith( array( false, 0 ), 'archive request, no status' )]
	#[TestWith( array( true, 502 ), 'head verification, status 502' )]
	public function test_a_provider_exception_message_never_reaches_a_sink( bool $at_verification, int $status ): void {
		$this->enable_activity();
		$message             = 'provider said ' . self::TOKEN_SENTINEL . ' and https://signed.example.test/a.zip?token=' . self::TOKEN_SENTINEL;
		$provider            = $this->provider_failing_at( $at_verification, new RuntimeException( $message, $status ) );
		$notifier            = new ParityFailureNotifier( $this->database );
		[ $outcome, $lines ] = $this->capture_with_logs(
			fn (): DeploymentOutcome => $this->execute_claimed_update( $provider, $notifier, with_fixture: $at_verification )
		);

		self::assertSame( DeploymentState::FAILED, $outcome->get_state() );
		$this->assert_sentinel_absent_from_sinks( self::TOKEN_SENTINEL, $lines, $outcome, $notifier->attempts );
	}

	#[DataProvider( 'provider_source_cases' )]
	public function test_provider_archive_failure_records_original_code_in_atomic_activity( string $source, ?string $expected ): void {
		$this->enable_activity();
		$provider = $this->failing_provider( new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: $source ) ) );
		$outcome  = $this->execute_claimed_update( $provider, with_fixture: false );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $outcome->get_code() );
		self::assertSame( $expected, $this->activity_facts()['source_code'] ?? null );
		self::assertStringNotContainsString( $source, (string) $this->attempt_row()['request_json'] );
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
		$provider = $this->failing_provider( new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) ) );
		$adapter  = $this->update_adapter( $provider );
		$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 'The provider must fail before the later terminal result.' );
		$adapter->finish( DeploymentOutcome::CODE_DEPLOYED );
		self::assertArrayNotHasKey( 'source_code', $this->activity_facts() );
		self::assertSame( 'deployed', $this->attempt_row()['outcome_code'] );
	}

	public function test_armed_authority_read_failure_cannot_replace_the_provider_outcome(): void {
		$this->enable_activity();
		$provider = $this->failing_provider(
			new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) ),
			function (): void {
				$this->database->abort_authority_read = $this->database->authority_reads + 1;
			}
		);
		$outcome  = $this->execute_claimed_update( $provider, with_fixture: false );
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
		$outcome = $this->execute_claimed_update( new ParityRepositoryProvider( $archive ) );
		self::assertSame( $cleanup_fails ? DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED : DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $outcome->get_code() );
		$rows = $this->database->activity_rows;
		$row  = end( $rows );
		self::assertIsArray( $row );
		$facts = json_decode( (string) $row['facts'], true );
		self::assertSame( $cleanup_fails ? null : 'abuse_detected', $facts['source_code'] ?? null );
	}

	/** @return iterable<string, array{0: array<string, mixed>, 1: ?int, 2?: ?string}> */
	public static function archive_rate_limit_cases(): iterable {
		$now            = ( new DateTimeImmutable( self::FIXED_NOW ) )->getTimestamp();
		$future_reset   = $now + 900;
		$elapsed_reset  = $now - 600;
		$future_date_ts = $now + 420;
		$future_date    = gmdate( 'D, d M Y H:i:s', $future_date_ts ) . ' GMT';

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
					'x-ratelimit-reset'     => (string) $future_reset,
				)
			),
			$future_reset,
			'"http_status":403',
		);
		yield '403 HTTP-date Retry-After' => array( self::http_response( 403, array( 'retry-after' => gmdate( 'D, d M Y H:i:s', $now + 300 ) . ' GMT' ) ), $now + 300, '"http_status":403' );
		yield '429 without delay headers' => array( self::http_response( 429, array() ), null, '"http_status":429' );
		yield 'leading-zero Retry-After' => array( self::requests_response( 429, array( 'Retry-After' => array( '00120' ) ) ), $now + 120 );
		yield 'duplicate Retry-After via Requests' => array( self::requests_response( 429, array( 'Retry-After' => array( '120', '120' ) ) ), $now + 120 );
		yield 'comma-joined duplicate Retry-After' => array( self::http_response( 429, array( 'retry-after' => '120, 120' ) ), $now + 120 );
		yield 'duplicate X-RateLimit-Reset and Remaining' => array(
			self::requests_response(
				403,
				array(
					'X-RateLimit-Remaining' => array( '0', '0' ),
					'X-RateLimit-Reset'     => array( (string) $future_reset, (string) $future_reset ),
				)
			),
			$future_reset,
		);
		yield 'elapsed reset with future HTTP-date' => array(
			self::requests_response(
				429,
				array(
					'X-RateLimit-Reset' => array( (string) $elapsed_reset ),
					'Retry-After'       => array( $future_date, $future_date ),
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
	#[DataProvider( 'archive_rate_limit_cases' )]
	public function test_archive_download_rate_limit_parses_headers_attaches_retry_at_and_redacts_secrets(
		array $response,
		?int $expected_retry_at,
		?string $expected_log_fragment = null
	): void {
		$this->enable_activity();
		$this->queue_http( array( $response ) );
		[ $outcome, $lines ] = $this->capture_with_logs( fn (): DeploymentOutcome => $this->execute_claimed_update() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $outcome->get_code() );
		self::assertSame( $expected_retry_at, $this->activity_facts()['retry_at'] ?? null );
		self::assertStringContainsString( '"reason":"rate_limited"', $lines );
		if ( null !== $expected_log_fragment ) {
			self::assertStringContainsString( $expected_log_fragment, $lines );
		}
		self::assertStringNotContainsString( 'secret-token-canary', $lines );
		self::assertStringNotContainsString( 'secret-token-canary', $this->recorded_facts_json() );
	}

	public function test_archive_download_rate_limit_elapsed_reset_does_not_suppress_future_http_date_on_wall_clock(): void {
		$wall_now         = time();
		$wall_future_ts   = $wall_now + 600;
		$wall_future_date = gmdate( 'D, d M Y H:i:s', $wall_future_ts ) . ' GMT';
		$this->enable_activity( new DateTimeImmutable( '@' . $wall_now ) );
		$this->queue_http(
			array(
				self::requests_response(
					429,
					array(
						'X-RateLimit-Reset' => array( (string) ( $wall_now - 120 ) ),
						'Retry-After'       => array( $wall_future_date ),
					)
				),
			)
		);
		$outcome = $this->execute_claimed_update();
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $outcome->get_code() );
		self::assertSame( $wall_future_ts, $this->activity_facts()['retry_at'] ?? null );
	}

	public function test_finish_with_reason_preserves_carried_provider_failure_and_screened_detail(): void {
		$this->enable_activity();
		$fixed_now = new DateTimeImmutable( self::FIXED_NOW );
		$provider  = $this->failing_provider(
			new ProviderRequestFailed(
				new ProviderFailure( 'rate_limited', http_status: 429, retry_after: 600, source_code: 'api.secondary_limit' )
			)
		);
		$adapter   = $this->update_adapter( $provider );
		$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, 'Expected staged rate limit failure.' );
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

	#[TestWith( array( DeploymentOutcome::CODE_UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED, 'secret_detail_canary', false, false, 'core_wordpress_failed', null, null ), 'upgrader failure logs and stores closed reason while dropping secret-word detail' )]
	#[TestWith( array( DeploymentOutcome::CODE_UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed', false, true, 'core_wordpress_failed', 'copy_failed', 'branch update file-swap failed' ), 'post-fence file-swap failure boundary log includes screened detail' )]
	#[TestWith( array( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed', true, false, 'core_wordpress_failed', 'copy_failed', null ), 'cleanup failure keeps closed reason and screened detail' )]
	#[TestWith( array( DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, FailureReason::ADOPT_FAILED, 'temp_backup_restore_failed', false, false, 'adopt_failed', 'temp_backup_restore_failed', null ), 'needs-attention outcome persists and logs screened detail' )]
	#[TestWith( array( DeploymentOutcome::CODE_DEPLOYED, FailureReason::ADOPT_FAILED, 'success_detail_canary', true, false, null, null, null ), 'succeeded outcome omits cause facts, detail, and logs' )]
	public function test_finish_with_reason_stores_and_logs_closed_cause_and_screened_detail(
		string $outcome_code,
		FailureReason $reason,
		?string $detail,
		bool $cleanup_failed,
		bool $mutation_started,
		?string $expected_reason,
		?string $expected_detail,
		?string $expected_boundary_line
	): void {
		$this->enable_activity();
		$attempt = $this->running_update();
		if ( $mutation_started ) {
			$attempt = $this->attempts->mark_mutation_started( $attempt->get_id() );
			self::assertInstanceOf( DeploymentAttempt::class, $attempt );
		}
		$adapter = $this->adapter( $attempt );
		$lines   = $this->captured_logs( static fn () => $adapter->finish( $outcome_code, $reason, $detail, $cleanup_failed ) );
		$facts   = $this->activity_facts();
		if ( null === $expected_reason ) {
			foreach ( array( 'branch_reason', 'branch_detail', 'replaced_outcome', 'retry_at' ) as $omitted_key ) {
				self::assertArrayNotHasKey( $omitted_key, $facts, $omitted_key );
			}
			self::assert_omits_all( $lines, array( 'branch_reason', 'branch_detail' ) );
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
		if ( null !== $expected_boundary_line ) {
			$matched_lines = array_values( array_filter( explode( "\n", $lines ), static fn ( string $line ): bool => str_contains( $line, $expected_boundary_line ) ) );
			self::assertNotSame( array(), $matched_lines, 'Expected boundary log line: ' . $expected_boundary_line );
			self::assert_contains_all( $matched_lines[0], array( '"branch_reason":"' . $expected_reason . '"', '"branch_detail":"' . $expected_detail . '"' ) );
		}
	}

	#[TestWith( array( FailureReason::ADOPT_FAILED, 'temp_backup_restore_failed', false, 'adopt_failed', 'temp_backup_restore_failed' ), 'closed updater reason and screened detail survive operator resolution' )]
	#[TestWith( array( FailureReason::CLEANUP_ALSO_FAILED, null, true, 'cleanup_also_failed', null ), 'cleanup-also-failed reason survives operator resolution' )]
	public function test_resolve_needs_attention_preserves_branch_cause_and_screened_detail(
		FailureReason $reason,
		?string $detail,
		bool $cleanup_failed,
		string $expected_reason,
		?string $expected_detail
	): void {
		$this->enable_activity();
		$adapter = $this->update_adapter();
		$adapter->finish( DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, $reason, $detail, $cleanup_failed );
		$finished = $adapter->terminal_attempt();
		$resolved = $this->attempts->resolve_needs_attention( $finished->get_id(), $finished->get_correlation_id(), 7 );
		self::assertFalse( $resolved->requires_operator_resolution() );

		$facts = $this->activity_facts();
		self::assertSame( $expected_reason, $facts['branch_reason'] ?? null );
		self::assertSame( $expected_detail, $facts['branch_detail'] ?? null );
		self::assertSame( '7', (string) ( $facts['deployment_resolved_by'] ?? '' ) );
		self::assertNotEmpty( $facts['deployment_resolved_at'] ?? null );
		self::assertSame(
			array(
				'kind' => 'code',
				'code' => $expected_reason,
			),
			ActivityStore::branch_cause( $this->database->activity_rows[0] )
		);

		$report = $this->support_report_snapshot();
		self::assertSame( $expected_reason, $report['sections']['activity']['data']['records'][0]['cause'] ?? null );
		if ( null !== $expected_detail ) {
			self::assertStringNotContainsString( $expected_detail, (string) wp_json_encode( $report ) );
		}
	}

	/** @return iterable<string, array{?array<string, string>, ?string, string, string, ?string}> */
	public static function validator_reasoned_failure_cases(): iterable {
		yield 'missing plugin Version propagates reason and detail' => array(
			array( 'example/example.php' => "<?php\n/*\nPlugin Name: Example\n*/\n" ),
			null,
			DeploymentOutcome::CODE_PACKAGE_VERSION_MISSING,
			FailureReason::VERSION_MISSING->value,
			'Version',
		);
		yield 'corrupt non-ZIP archive propagates zip_invalid reason' => array(
			null,
			'not-a-zip-archive',
			DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID,
			FailureReason::ZIP_INVALID->value,
			null,
		);
	}

	/** @param ?array<string, string> $zip_entries */
	#[DataProvider( 'validator_reasoned_failure_cases' )]
	public function test_validator_reasoned_failure_propagates_branch_reason_and_detail_into_activity_and_logs(
		?array $zip_entries,
		?string $raw_bytes,
		string $expected_outcome,
		string $expected_reason,
		?string $expected_detail
	): void {
		$this->enable_activity();
		if ( null !== $zip_entries ) {
			$this->write_zip_fixture( $zip_entries );
		} else {
			$corrupt = (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/corrupt-download.zip';
			$this->write_file( $corrupt, (string) $raw_bytes );
			$this->fixtures[]                                 = $corrupt;
			$GLOBALS['ran_booster_admitted_download_fixture'] = $corrupt;
		}
		$adapter = $this->update_adapter( $this->archive_provider() );

		$lines   = $this->captured_logs( fn (): string => $this->deploy( $adapter ) );
		$facts   = $this->activity_facts();
		$attempt = $adapter->terminal_attempt();

		self::assertSame( $expected_outcome, $attempt->get_outcome()?->get_code() );
		self::assertSame( $expected_reason, $facts['branch_reason'] ?? null );
		self::assertStringContainsString( '"branch_reason":"' . $expected_reason . '"', $lines );
		if ( null !== $expected_detail ) {
			self::assertSame( $expected_detail, $facts['branch_detail'] ?? null );
			self::assertStringContainsString( '"branch_detail":"' . $expected_detail . '"', $lines );
			self::assertSame(
				array( 'Branch detail' => $expected_detail ),
				DeploymentOutcomeMessage::activity_facts( $this->recorded_facts_json() )
			);
		}
	}

	public function test_archive_cleanup_failure_omits_displaced_branch_detail(): void {
		$this->enable_activity();
		$replaced_path                                     = null;
		$GLOBALS['ran_booster_admitted_http_request_args'] = function ( string $url, array $arguments ) use ( &$replaced_path ): void {
			unset( $url );
			if ( is_string( $arguments['filename'] ?? null ) ) {
				$replaced_path = $arguments['filename'];
				$this->delete_file( $replaced_path );
			}
		};

		try {
			$adapter = $this->update_adapter( $this->archive_provider(), with_fixture: true );
			$lines   = $this->captured_logs( fn (): string => $this->deploy( $adapter ) );
		} finally {
			if ( is_string( $replaced_path ) ) {
				$this->delete_file( $replaced_path );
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
			static fn () => BranchArchiveTransfer::stage_outcome(
				DeploymentOutcome::CODE_UPGRADER_FAILED,
				FailureReason::CORE_WORDPRESS_FAILED,
				$hostile_detail
			),
			'Expected stage_outcome() to throw BranchFailure.'
		);
		self::assertNull( $staged->detail );

		$attempt = $this->attempts->mark_mutation_started( $this->running_update()->get_id() );
		self::assertInstanceOf( DeploymentAttempt::class, $attempt );
		$adapter = $this->adapter( $attempt );
		$lines   = $this->captured_logs(
			static fn () => $adapter->finish(
				DeploymentOutcome::CODE_UPGRADER_FAILED,
				FailureReason::CORE_WORDPRESS_FAILED,
				$hostile_detail
			)
		);

		self::assertArrayNotHasKey( 'branch_detail', $this->activity_facts() );
		self::assert_omits_all( $this->recorded_facts_json(), array( 'branch_detail', $canary ) );
		self::assert_omits_all( $lines, array( 'branch_detail', $canary ) );
		self::assertSame(
			array(),
			DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( array( 'branch_detail' => $hostile_detail ) ) )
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
			array( BranchArchiveTransfer::class, 'stage_outcome', 'detail' ),
			array( AdmittedBranchHostAdapter::class, 'finish', 'detail' ),
			array( DeploymentAttemptRepository::class, 'finish', 'failure_detail' ),
			array( DeploymentActivityJournal::class, 'terminal_failure_facts', 'failure_detail' ),
		) as [ $class, $method, $parameter_name ] ) {
			$matched = null;
			foreach ( ( new ReflectionMethod( $class, $method ) )->getParameters() as $parameter ) {
				if ( $parameter->getName() === $parameter_name ) {
					$matched = $parameter;
					break;
				}
			}
			self::assertNotNull( $matched, $class . '::' . $method . '::$' . $parameter_name . ' must exist.' );
			self::assertNotEmpty(
				$matched->getAttributes( SensitiveParameter::class ),
				$class . '::' . $method . '::$' . $parameter_name . ' must carry #[\\SensitiveParameter].'
			);
		}
	}

	public function test_live_cleanup_failure_after_archive_rate_limit_records_displaced_outcome_and_renders_cause(): void {
		$this->enable_activity();
		$archive             = new ParityProviderArchive( self::COMMIT_A );
		$archive->on_cleanup = static function (): void {
			throw new RuntimeException( 'cleanup failed: secret-token-canary' );
		};
		$this->queue_http(
			array(
				self::http_response(
					429,
					array(
						'retry-after'   => '120',
						'authorization' => 'Bearer secret-header-canary',
					)
				),
			)
		);
		$outcome = $this->execute_claimed_update( new ParityRepositoryProvider( $archive ) );

		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, $outcome->get_code() );
		$facts = $this->activity_facts();
		self::assertSame( 'cleanup_also_failed', $facts['branch_reason'] ?? null );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $facts['replaced_outcome'] ?? null );
		self::assertArrayNotHasKey( 'retry_at', $facts );
		self::assertArrayNotHasKey( 'source_code', $facts );
		self::assert_omits_all( $this->recorded_facts_json(), array( 'secret-token-canary', 'secret-header-canary' ) );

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

	public function test_live_prepared_archive_temp_directory_failure_maps_to_archive_temporary_file_failed(): void {
		$archive_root = (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/ran-booster-branch-updater';
		$this->remove_tree( $archive_root );
		// Place a regular file where PreparedArchive expects its private staging directory.
		$this->write_file( $archive_root, 'occupied' );
		try {
			$archive = new ParityProviderArchive( self::COMMIT_A );
			$adapter = $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true );
			$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED, 'Unsafe archive staging directory must fail.' );
			self::assertSame( 1, $archive->cleanup_calls );
		} finally {
			$this->delete_file( $archive_root );
		}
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
		self::assertSame( array(), $this->http_calls(), 'Unchanged HEAD must skip archive download.' );
		self::assertSame( 0, $executor->calls, 'Unchanged HEAD must not rewrite files on disk.' );
		self::assertSame( array(), Recorder::fired(), 'No-op skip must not fire ran_booster_package_installed.' );
		$stored = $this->attempts->find_exact( $attempt->get_id() );
		self::assertNotNull( $stored );
		self::assertSame( self::COMMIT_A, $stored->safe_data()['resolved_ref'] );
		self::assertNull( $stored->safe_data()['mutation_started_at'] );

		// When pull-from-authority reports that remote HEAD moved, settle as stale_event with zero downloads.
		$stale_provider = $this->failing_provider( new StaleDeployment( 'Branch head moved.', 409 ) );
		$stale_outcome  = $this->coordinator( $stale_provider, executor: $executor )->execute_claimed( $this->running_webhook_update( self::COMMIT_A, 'delivery-stale-head' ) );
		self::assertSame( DeploymentOutcome::CODE_STALE_EVENT, $stale_outcome->get_code() );
		self::assertSame( array(), $this->http_calls() );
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
		$this->write_file( $plugin_file, '' );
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
		self::assertCount( 1, $this->http_calls() );
		self::assertSame( 1, $executor->calls );

		// 2. Queued manual Reinstall executed by worker also bypasses no-op SHA skip.
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$queued_manual                              = $this->coordinator( $provider, executor: $executor )->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $queued_manual->get_code() );
		self::assertSame( 2, $provider->prepare_calls );
		self::assertCount( 1, $this->http_calls() );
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
			$this->bind_wpdb( $storage_wpdb );
			foreach ( array( DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC ) as $policy ) {
				$saved = $storage->edit_for_test(
					'example/example.php',
					$edit_input + array(
						'deployment_policy'        => $policy->value,
						'expected_source_revision' => (int) $storage_wpdb->rows[0]['source_revision'],
					)
				);
				self::assertTrue( $saved->is_successful(), $policy->value );
			}
			$after_policy_rev = (int) $storage_wpdb->rows[0]['source_revision'];
			self::assertSame( 1, $after_policy_rev );
		} finally {
			$this->bind_wpdb( $saved_wpdb );
		}

		$executor = new ParityCoreExecutor();
		$this->plugins->managed['fixture']->set_source( PackageSource::BRANCH, $after_policy_rev );
		$noop_outcome = $this->coordinator( $this->archive_provider(), executor: $executor )
			->execute_claimed( $this->running_webhook_update( self::COMMIT_A, 'delivery-2227-policy-save', source_revision: $after_policy_rev ) );
		self::assertSame( DeploymentOutcome::CODE_NO_CHANGE, $noop_outcome->get_code() );
		self::assertSame( array(), $this->http_calls() );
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
		$this->start_log_capture();
		try {
			$result = $operation();
			return array( $result, implode( "\n", $this->captured_log_lines() ) );
		} finally {
			$this->stop_log_capture();
		}
	}

	/** @param callable(): mixed $operation */
	private function captured_logs( callable $operation ): string {
		return $this->capture_with_logs( $operation )[1];
	}

	/** @param list<int|string|array<string, mixed>> $responses */
	private function queue_http( array $responses ): void {
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
	}

	/** @return list<array{url: string, arguments: array<string, mixed>}> */
	private function http_calls(): array {
		return $GLOBALS['ran_booster_admitted_http_calls'] ?? array();
	}

	/** @return array<string, mixed> */
	private function attempt_row( int $index = 0 ): array {
		return $this->database->rows[ $index ];
	}

	private function assert_prepare_fails( AdmittedBranchHostAdapter $adapter, string $expected_outcome, string $message ): BranchFailure {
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
		self::assertCount( 1, $this->http_calls() );
		self::assertSame( $expected_calls, $executor->calls );
	}

	/** @return array<string, mixed> */
	private function run_queued_worker_once( RepositoryProvider $provider, ?WordPressCorePackageExecutor $executor = null ): array {
		require_once __DIR__ . '/../Portability/WpPusherCoexistenceWordPressFunctions.php';
		$this->database->rows[0]['state'] = 'queued';
		$worker                           = new DeploymentWorker( $this->attempts, $this->coordinator( $provider, executor: $executor ), new WordPressWorkerWakeup( $this->attempts ) );

		return $worker->run_once();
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

	private function attempt_repository( ?DateTimeImmutable $now = null, ?ActivityStore $activity = null ): DeploymentAttemptRepository {
		$clock_time = $now ?? new DateTimeImmutable( self::FIXED_NOW );

		return new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => $clock_time,
			fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ),
			$this->createStub( Database::class ),
			activity: $activity
		);
	}

	private function enable_activity( ?DateTimeImmutable $now = null ): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->attempts                          = $this->attempt_repository( $now, new ActivityStore( $this->database, 'wp_ran_booster_activity' ) );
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
		?RepositoryProvider $provider = null,
		?WordPressCorePackageExecutor $executor = null
	): AdmittedBranchHostAdapter {
		$this->last_executor = $executor ?? new ParityCoreExecutor();
		return new AdmittedBranchHostAdapter(
			$attempt,
			$this->attempts,
			$this->plugins,
			$this->themes,
			new ProviderRegistry( array( $provider ?? new ParityRepositoryProvider( null ) ) ),
			$this->source_guard,
			new WordPressUpdaterLock()
		);
	}

	private function update_adapter(
		?RepositoryProvider $provider = null,
		?WordPressCorePackageExecutor $executor = null,
		bool $with_fixture = false
	): AdmittedBranchHostAdapter {
		if ( $with_fixture ) {
			$this->download_fixture( 'example' );
		}

		return $this->adapter( $this->running_update(), $provider, $executor );
	}

	private function execute_claimed_update(
		?RepositoryProvider $provider = null,
		?DeploymentFailureNotifier $notifier = null,
		?WordPressCorePackageExecutor $executor = null,
		bool $with_fixture = true
	): DeploymentOutcome {
		if ( $with_fixture ) {
			$this->download_fixture( 'example' );
		}

		return $this->coordinator( $provider ?? $this->archive_provider(), $notifier, $executor )->execute_claimed( $this->running_update() );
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
			$executor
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

	/**
	 * @param array<string, list<string>> $headers
	 * @return array<string, mixed>
	 */
	private static function requests_response( int $code, array $headers ): array {
		return self::http_response( $code, new ParityRequestsHeaders( $headers ) );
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

	/** @param null|callable(): void $on_prepare */
	private function failing_provider( RuntimeException $failure, ?callable $on_prepare = null ): ParityRepositoryProvider {
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = $failure;
		$provider->on_prepare      = $on_prepare;

		return $provider;
	}

	private function provider_failing_at( bool $at_verification, RuntimeException $failure ): ParityRepositoryProvider {
		if ( ! $at_verification ) {
			return $this->failing_provider( $failure );
		}
		$archive            = new ParityProviderArchive( self::COMMIT_A );
		$archive->on_verify = static function () use ( $failure ): never {
			throw $failure;
		};

		return new ParityRepositoryProvider( $archive );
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
		$this->write_file( $plugin_dir . '/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: {$version}\n*/\n" );
	}

	private function seed_prior_webhook_deploy( string $commit, string $delivery_id, bool $mark_mutation = false ): void {
		$prior = $this->running_webhook_update( $commit, $delivery_id );
		$this->attempts->record_resolved_ref( $prior->get_id(), $commit );
		if ( $mark_mutation ) {
			$this->attempts->mark_mutation_started( $prior->get_id() );
		}
		$this->attempts->finish( $prior->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
	}

	private function deployment_request(
		string $repository = 'owner/example',
		?string $credential_id = null,
		bool $is_private = false,
		string $branch = 'main',
		string $slug = 'example',
		?string $subdirectory = null,
		DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC,
		?int $actor_user_id = 7,
		?string $installed_identifier = null,
		?string $adoption_token = null,
		?string $expected_identifier = null,
		?string $selected_commit = null
	): DeploymentRequest {
		return new DeploymentRequest(
			$repository,
			$credential_id,
			$is_private,
			$branch,
			$slug,
			$subdirectory,
			$policy,
			$actor_user_id,
			self::MAXIMUM_ARTIFACT_BYTES,
			$installed_identifier,
			$adoption_token,
			expected_identifier: $expected_identifier,
			selected_commit: $selected_commit
		);
	}

	private function running_theme_update(): DeploymentAttempt {
		$theme                 = $this->theme();
		$this->themes->managed = $theme;
		$this->seed_management_row( 'example' );
		$request = $this->deployment_request( installed_identifier: 'example', adoption_token: $theme->get_adoption_token() );

		return $this->attempts->admit_and_claim_manual( 'update', 'theme', 'gh', 'R_example', $request, 'main', PackageSource::BRANCH->value, 1 );
	}

	private function running_update( ?string $selected_commit = null ): DeploymentAttempt {
		$identifier = (string) $this->plugins->managed['fixture']->get_identifier();
		$this->seed_management_row( $identifier );
		$request = $this->deployment_request(
			installed_identifier: $identifier,
			adoption_token: self::ADOPTION_TOKEN,
			selected_commit: $selected_commit
		);

		return $this->attempts->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_example', $request, $selected_commit ?? 'main', PackageSource::BRANCH->value, 1 );
	}

	private function running_install( string $slug, DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC, ?string $expected_identifier = null, bool $is_private = false, ?string $credential_id = null ): DeploymentAttempt {
		$request = $this->deployment_request(
			repository: 'owner/install-plugin',
			credential_id: $credential_id,
			is_private: $is_private,
			slug: $slug,
			policy: $policy,
			expected_identifier: $expected_identifier
		);

		return $this->attempts->admit_and_claim_manual( 'install', 'plugin', 'gh', 'R_install_plugin', $request, 'main', PackageSource::BRANCH->value, 0 );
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
		$request = $this->deployment_request(
			branch: $branch,
			subdirectory: $subdirectory,
			actor_user_id: null,
			installed_identifier: $identifier,
			adoption_token: self::ADOPTION_TOKEN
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
		$this->delete_file( $path );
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
				'Name'    => 'Example',
				'Version' => $version,
			)
		);
		$plugin->set_adoption_token( 'gh:' . rawurlencode( $repository_id ) . ':11111111-1111-4111-8111-111111111111' );
		$plugin->set_repository( new ManagedRepository( 'gh', $repository, $repository_id, 'main' ) );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_source( PackageSource::BRANCH, 1 );
		return $plugin;
	}

	private function bind_wpdb( object $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated test assigns the WordPress database double required by the updater lock and storage repository.
		$GLOBALS['wpdb'] = $database;
	}

	private function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls isolated test fixtures without requiring WordPress filesystem bootstrap.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
	}

	private function delete_file( string $path ): void {
		if ( file_exists( $path ) || is_link( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O removes isolated test fixtures without requiring WordPress filesystem bootstrap.
			unlink( $path );
		}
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
			} else {
				$this->delete_file( $child );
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
		return is_string( $offset ) && isset( $this->values[ strtolower( $offset ) ] ) ? implode( ',', $this->values[ strtolower( $offset ) ] ) : null;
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

	public function all_deployment_plugins( ?PackageSource $source = null ): array {
		unset( $source );
		return $this->managed;
	}

	public function from_slug( string $slug ): Plugin {
		++$this->folder_lookups;
		return $this->installed ?? $this->find_managed( static fn ( Plugin $plugin ): bool => (string) $plugin->get_slug() === $slug, 'Missing installed plugin.' );
	}

	public function booster_plugin_from_file( mixed $file ): Plugin {
		return $this->by_identifier ?? $this->find_managed( static fn ( Plugin $plugin ): bool => (string) $plugin->get_identifier() === (string) $file, 'Missing managed plugin.' );
	}

	public function installed_plugin_from_file( string $file ): Plugin {
		if ( null !== $this->installed && (string) $this->installed->get_identifier() === $file ) {
			return $this->installed;
		}
		return $this->find_managed( static fn ( Plugin $plugin ): bool => (string) $plugin->get_identifier() === $file, 'Missing installed plugin.' );
	}

	public function adopt( Plugin $plugin ): PackageMutationResult {
		unset( $plugin );
		++$this->adopt_calls;
		return $this->adoption_result ?? PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	/** @param callable(Plugin): bool $predicate */
	private function find_managed( callable $predicate, string $missing ): Plugin {
		foreach ( $this->managed as $plugin ) {
			if ( $predicate( $plugin ) ) {
				return $plugin;
			}
		}
		throw new RuntimeException( $missing );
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

	public function all_deployment_themes( ?PackageSource $source = null ): array {
		unset( $source );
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
		unset( $request );
		throw new RuntimeException( 'Repository resolution is not part of admitted parity coverage.' );
	}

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

	public function preflight( BranchTarget $target, PreparedPackageArtifact $artifact ): void {
		unset( $target, $artifact );
	}

	public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
		unset( $artifact, $package_slug, $subdirectory, $plugin_file );
		return $this->record_execution();
	}

	public function update_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $stylesheet ): CorePackageExecutionResult {
		unset( $artifact, $package_slug, $subdirectory, $stylesheet );
		return $this->record_execution();
	}

	public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		unset( $artifact, $package_slug, $subdirectory );
		return $this->record_execution();
	}

	private function record_execution(): CorePackageExecutionResult {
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
