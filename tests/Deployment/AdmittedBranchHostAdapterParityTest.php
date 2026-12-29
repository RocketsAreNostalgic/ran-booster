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
use PHPUnit\Framework\Attributes\{DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\{ManagedRepository, PackageOperation, PackageSource, Plugin, Theme};
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\BoosterGitHubProvider\V1\{GitHubProvider, RepositoryResolverWpError};
use RAN\Deployment\{AdmittedBranchHostAdapter, BranchArchiveTransfer, DeploymentActivityJournal, DeploymentAttempt, DeploymentAttemptRepository, DeploymentCoordinator, DeploymentFailureNotifier, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentState, DeploymentStorageFailure, DeploymentWorker, WordPressWorkerWakeup};
use RAN\RepositoryProvider\{ArchiveRequest, PreparedArchive as ProviderPreparedArchive, ProviderCode, ProviderFailure, ProviderMetadata, ProviderRegistry, ProviderRequestFailed, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider, StaleDeployment};
use RAN\Storage\{Database, PackageMutationResult, PackageStorageOperation, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\RepositoryProvider\Support\{EmptyAuthenticatedWebhookDeliveryEvidenceReader, RepositoryResolverSecretsStub, SuppliesProviderDiagnostics};
use RAN\Tests\Storage\StorageTestWpdb;
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, CapturesBoosterLog, PackageInstalledActionRecorder as Recorder, PackageStorageTestRepository, RepositorySourceGuardDatabase};
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\{BranchDeploymentRunner, BranchFailure, BranchTarget, FailureReason, Outcome};
use RAN\WPBranchUpdater\V1\WordPress\{CorePackageExecutionResult, WordPressCorePackageExecutor};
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
		unset( $GLOBALS['ran_booster_admitted_http_request_args'], $GLOBALS['ran_booster_admitted_http_guards'] );
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		foreach ( array( ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_PLUGIN_DIR, \get_theme_root(), (string) $GLOBALS['ran_booster_admitted_temp_root'] ) as $dir ) {
			$this->ensure_directory( $dir );
		}
		if ( ! file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			$this->write_file( ABSPATH . 'wp-admin/includes/file.php', "<?php\n" );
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
		array_map( $this->delete_file( ... ), array_merge( $this->fixtures, array( WP_PLUGIN_DIR . '/.git' ) ) );
		array_map( $this->remove_tree( ... ), array( (string) ( $GLOBALS['ran_booster_admitted_temp_root'] ?? '' ) . '/ran-booster-branch-updater', \get_theme_root() . '/example', WP_PLUGIN_DIR . '/example', WP_PLUGIN_DIR . '/new-branch' ) );
		unset( $GLOBALS['wpdb'], $GLOBALS['ran_booster_worker_doing_cron'], $GLOBALS['ran_booster_package_mutation_guard_multisite'], $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_admitted_filesystem_method'], $GLOBALS['ran_booster_admitted_http_calls'], $GLOBALS['ran_booster_admitted_sleeps'], $GLOBALS['ran_booster_admitted_http_responses'], $GLOBALS['ran_booster_admitted_http_request_args'], $GLOBALS['ran_booster_admitted_http_guards'], $GLOBALS['ran_booster_admitted_download_fixture'], $GLOBALS['ran_booster_admitted_temp_root'] );
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array() );
		Recorder::reset();
	}

	/** Construct a real Theme value object via WordPress's WP_Theme boundary without reflection. */
	public static function build_theme( string $stylesheet, string $version ): Theme {
		$had                                       = array_key_exists( 'ran_booster_wp_theme_stub_data', $GLOBALS );
		$previous                                  = $GLOBALS['ran_booster_wp_theme_stub_data'] ?? null;
		$GLOBALS['ran_booster_wp_theme_stub_data'] = array( $stylesheet => array( 'headers' => array( 'Version' => $version ) ) );
		try {
			return Theme::from_wp_theme_object( new WP_Theme( $stylesheet ) );
		} finally {
			if ( $had ) {
				$GLOBALS['ran_booster_wp_theme_stub_data'] = $previous;
			} else {
				unset( $GLOBALS['ran_booster_wp_theme_stub_data'] );
			}
		}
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
		$this->themes->installed_case = 'Example';
		$this->expectException( RuntimeException::class );
		$adapter->read_target( 'installed' );
	}

	#[TestWith( array( 'lock_storage' ) )]
	#[TestWith( array( 'lock_release' ) )]
	#[TestWith( array( 'commit_failure' ) )]
	#[TestWith( array( 'journal_valid' ) )]
	#[TestWith( array( 'journal_cleanup' ) )]
	#[TestWith( array( 'journal_other' ) )]
	#[TestWith( array( 'journal_success' ) )]
	#[TestWith( array( 'journal_fenced' ) )]
	public function test_working_copy_refusal_lock_commit_and_journal_boundaries( string $scenario ): void {
		$this->enable_activity();
		if ( 'lock_storage' === $scenario || 'lock_release' === $scenario ) {
			$this->ensure_directory( WP_PLUGIN_DIR . '/example/.git' );
			$adapter                             = $this->update_adapter( $this->archive_provider(), with_fixture: true );
			$is_storage                          = 'lock_storage' === $scenario;
			$this->database->fail_query_contains = $is_storage ? 'DELETE FROM `wp_options`' : null;
			$this->database->zero_query_contains = $is_storage ? null : 'DELETE FROM `wp_options`';
			$caught                              = self::assert_throws( BranchFailure::class, fn (): string => $this->deploy( $adapter ), 'Ambiguous ownership cannot commit working-copy refusal.' );
			self::assertTrue( $caught->ambiguous && ( $is_storage ? FailureReason::LOCK_STORAGE : FailureReason::LOCK_RELEASE ) === $caught->reason );
			self::assertSame( 'running', $this->database->rows[0]['state'] );
			self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
			self::assertNull( $this->database->rows[0]['mutation_started_at'] );
			return;
		}
		if ( 'commit_failure' === $scenario ) {
			$adapter                     = $this->update_adapter();
			$this->database->fail_commit = true;
			$lines                       = $this->capture_with_logs(
				static function () use ( $adapter ): void {
					$caught = self::assert_throws( BranchFailure::class, static fn () => $adapter->finish( Outcome::POLICY_BLOCKED, FailureReason::TARGET_IS_WORKING_COPY ), 'Expected commit failure.' );
					self::assertTrue( $caught->ambiguous && FailureReason::DURABILITY_UNCERTAIN === $caught->reason );
				}
			)[1];
			self::assertSame( 'running', $this->database->rows[0]['state'] );
			self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
			self::assertStringNotContainsString( 'attempt finished', $lines );
			return;
		}
		$attempt = 'journal_fenced' === $scenario ? $this->attempts->mark_mutation_started( $this->running_update()->get_id() ) : $this->running_update();
		self::assertInstanceOf( DeploymentAttempt::class, $attempt );
		$adapter = $this->adapter( $attempt );
		$reason  = 'journal_other' === $scenario ? FailureReason::LOCK_HELD : FailureReason::TARGET_IS_WORKING_COPY;
		$lines   = $this->capture_with_logs( static fn () => $adapter->finish( 'journal_success' === $scenario ? Outcome::DEPLOYED : Outcome::POLICY_BLOCKED, $reason, 'Authorization: Bearer secret-canary', 'journal_cleanup' === $scenario ) )[1];
		$facts   = $this->activity_facts();
		self::assertSame( 'journal_valid' === $scenario ? 'target_is_working_copy' : null, $facts['branch_refusal'] ?? null );
		self::assertSame( 'journal_valid' === $scenario ? 1 : 0, substr_count( $lines, '"branch_refusal":"target_is_working_copy"' ) );
		self::assertArrayNotHasKey( 'branch_detail', $facts );
		self::assert_omits_all( $lines, array( 'secret-canary', 'branch_detail' ) );
	}

	#[TestWith( array( 'manual_recovers' ) )]
	#[TestWith( array( 'manual_settlement_fails' ) )]
	#[TestWith( array( 'cron_webhook' ) )]
	public function test_working_copy_refusal_manual_deadlock_rollback_and_cron_settlement( string $mode ): void {
		$this->enable_activity();
		$this->ensure_directory( WP_PLUGIN_DIR . '/example/.git' );
		$this->download_fixture( 'example' );
		$executor = new ParityCoreExecutor();
		if ( 'cron_webhook' === $mode ) {
			require_once __DIR__ . '/../Portability/WpPusherCoexistenceWordPressFunctions.php';
			$attempt                          = $this->running_webhook_update( self::COMMIT_A );
			$this->database->rows[0]['state'] = 'queued';
			$worker                           = new DeploymentWorker( $this->attempts, $this->coordinator( $this->archive_provider(), executor: $executor ), new WordPressWorkerWakeup( $this->attempts ) );
			[ $res, $lines ]                  = $this->capture_with_logs( static fn (): array => $worker->run_once() );
			self::assertSame( array( 'processed', 'target_is_working_copy', $attempt->get_id(), 0 ), array( $res['status'], $this->activity_facts()['branch_refusal'] ?? null, $this->activity_facts()['deployment_attempt_id'] ?? null, $executor->calls ) );
			self::assertSame( 1, substr_count( $lines, '"branch_refusal":"target_is_working_copy"' ) );
			self::assertSame( array(), Recorder::fired() );
			return;
		}
		$settlement_fails                = 'manual_settlement_fails' === $mode;
		$archive                         = new ParityProviderArchive( self::COMMIT_A );
		$this->database->on_lock_release = function () use ( $settlement_fails, $archive ): void {
			self::assertSame( 1, $archive->cleanup_calls );
			self::assertSame( array(), glob( (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/ran-booster-branch-updater/*' ) );
			$this->database->queries                       = array();
			$this->database->deadlock_next_management_lock = true;
			$this->database->fail_commit                   = $settlement_fails;
		};
		$coordinator                     = $this->coordinator( new ParityRepositoryProvider( $archive ), executor: $executor );
		$this->seed_management_row( 'example/example.php' );
		$command  = $this->manual_update_command();
		$result   = null;
		$caught   = null;
		$lines    = $this->capture_with_logs(
			static function () use ( $coordinator, $command, $settlement_fails, &$result, &$caught ): void {
				if ( $settlement_fails ) {
					$caught = self::assert_throws( DeploymentStorageFailure::class, static fn () => $coordinator->execute_manual( $command ), 'Settlement failure must throw.' );
					return;
				}
				$result = $coordinator->execute_manual( $command );
			}
		)[1];
		$rollback = array_search( 'ROLLBACK', $this->database->queries, true );
		self::assertSame( 1, $this->database->automatic_rollbacks, $lines );
		self::assertIsInt( $rollback );
		self::assertSame( array(), preg_grep( '/^UPDATE .*SET (?:state|status) =/', array_slice( $this->database->queries, 0, $rollback ) ) );
		self::assertContains( 'START TRANSACTION', array_slice( $this->database->queries, $rollback + 1 ) );
		self::assertContains( 'COMMIT', array_slice( $this->database->queries, $rollback + 1 ) );
		self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
		self::assertSame( 0, $executor->calls );
		self::assert_contains_all( $lines, array( '"exception_class":"RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure"', '"exception_code":"0"', $this->database->rows[0]['correlation_id'] ) );
		self::assert_omits_all( $lines, array( 'target_is_working_copy', 'Deadlock', 'attempt finished' ) );
		if ( $settlement_fails ) {
			self::assertTrue( $caught instanceof DeploymentStorageFailure && $caught->is_left_running() );
			self::assertSame( 'running', $this->database->rows[0]['state'] );
			self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
		} else {
			self::assertSame( array( 'worker_stopped', 'runner_throw', 1 ), array( $result['outcome_code'] ?? null, $this->activity_facts()['deployment_settled_by'] ?? null, substr_count( $lines, 'attempt reconciled as stopped' ) ) );
			$this->database->on_lock_release = null;
			[ $healthy, $healthy_lines ]     = $this->capture_with_logs( static fn (): array => $coordinator->execute_manual( $command ) );
			self::assertSame( 'policy_blocked', $healthy['outcome_code'] );
			self::assertSame( 1, preg_match( '/attempt finished \{[^\n]*"outcome_code":"policy_blocked"[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $healthy_lines ) );
			self::assertSame( 'target_is_working_copy', json_decode( (string) $this->database->activity_rows[1]['facts'], true )['branch_refusal'] ?? null );
		}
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
		\RAN\RepositoryProvider\add_filter( 'http_request_args', static fn ( array $args, string $url ): array => $url === $redirect ? array_merge( $args, array( 'headers' => $headers ) ) : $args );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( self::http_response( 302, array( 'location' => $redirect ) ), 200 );
		if ( $allowed ) {
			$adapter->acquire_archive()->cleanup();
		} else {
			$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_ARCHIVE_URL_INVALID, 'Disallowed redirect headers must refuse.' );
		}
		self::assertCount( $allowed ? 2 : 1, $this->http_calls() );
	}

	#[TestWith( array( 'stream', false ) )]
	#[TestWith( array( 'filename', 'other-fixture' ) )]
	#[TestWith( array( 'redirection', 1 ) )]
	#[TestWith( array( 'ran_booster_stream', null ) )]
	#[TestWith( array( 'limit_response_size', 1 ) )]
	public function test_changed_retry_stream_preserves_the_transient_before_transport( string $field, mixed $value ): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true );
		\RAN\RepositoryProvider\add_filter( 'http_request_args', static fn ( array $args ): array => array() !== $GLOBALS['ran_booster_admitted_http_calls'] ? array_merge( $args, array( $field => $value ) ) : $args );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( self::http_response( 429, array( 'retry-after' => '0' ) ), 404 );
		$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, 'Changed stream configuration must refuse retry.' );
		self::assertCount( 1, $this->http_calls() );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_private_provider_without_retry_authority_stops_on_the_initial_transient(): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->adapter( $this->running_install( 'example', is_private: true, credential_id: 'fixture' ), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( self::http_response( 503, array( 'retry-after' => '0' ) ), 404 );
		$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, 'Private archive without retry authority must stop.' );
		self::assertCount( 1, $this->http_calls() );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_sleeps'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_coordinator_preserves_initial_identity_and_refuses_wrong_archive_main(): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$this->download_fixture( 'example' );
		$result = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_manual( $this->manual_install_command() );
		self::assertSame( array( 'failed', 'example/Main.php', 0, 1 ), array( $result['status'], DeploymentRequest::from_json( (string) $this->database->rows[0]['request_json'] )->expected_identifier, $this->plugins->adopt_calls, $archive->cleanup_calls ) );
	}

	public function test_initial_identity_survives_admission_and_blocks_wrong_or_drifted_installed_main_file(): void {
		$attempt = $this->running_install( 'example', expected_identifier: 'example/Main.php' );
		$adapter = $this->adapter( $attempt );
		self::assertSame( array( 'example/Main.php', null, 'example/Main.php' ), array( $attempt->get_request()->expected_identifier, $attempt->get_request()->installed_identifier, $adapter->target()->expected_identifier ) );

		$this->plugins->installed = $this->plugin();
		self::assert_throws( RuntimeException::class, static fn () => $adapter->read_target( 'installed' ), 'Wrong installed main file must refuse.', 'The installed package identity is unavailable.' );
		self::assertFalse( $adapter->adopt_managed( 'example/example.php' ) );

		$this->plugins->installed = $this->plugin( identifier: 'example/Main.php' );
		self::assertSame( 'example/Main.php', $adapter->read_target( 'installed' )['identifier'] ?? null );
		$this->plugins->installed = $this->plugin( identifier: 'example/other.php' );
		self::assertFalse( $adapter->adopt_managed( 'example/Main.php' ) );
		self::assertSame( 0, $this->plugins->adopt_calls );
	}

	public function test_historical_selection_wiring_refuses_v1_provider_and_passes_selected_commit(): void {
		$v1      = new ParityRepositoryProvider( null );
		$failure = self::assert_throws( BranchFailure::class, fn () => $this->adapter( $this->running_update( self::COMMIT_A ), $v1 )->target(), 'v1 provider must refuse historical selection.' );
		self::assertSame( array( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, 0 ), array( $failure->outcome, $v1->prepare_calls ) );

		$this->database->rows = array();
		$v2                   = new ParityRepositoryProvider( new ParityProviderArchive( self::COMMIT_A ), 2 );
		$adapter              = $this->adapter( $this->running_update( self::COMMIT_A ), $v2 );
		$this->download_fixture( 'example' );
		self::assertSame( array( self::COMMIT_A, false ), array( $adapter->target()->selected_commit, $adapter->target()->allow_downgrade ) );
		$adapter->acquire_archive()->cleanup();
		self::assertSame( array( self::COMMIT_A, self::COMMIT_A, null ), array( $v2->last_request?->selected_commit, $v2->last_request?->ref, $v2->last_request?->expected_branch ) );

		$before = $this->database->rows;
		self::assert_throws( DeploymentStorageFailure::class, fn () => $this->attempts->admit_webhook_batch( 'gh', 'historical-delivery', str_repeat( 'b', 64 ), array( $this->webhook_target( self::COMMIT_A, $this->deployment_request( actor_user_id: null, selected_commit: self::COMMIT_A ) ) ) ), 'Webhooks cannot request historical acquisition.' );
		self::assertSame( $before, $this->database->rows );
	}

	public function test_the_download_guard_marks_its_request_arguments_sensitive(): void {
		$archive = new ParityProviderArchive( self::COMMIT_A );
		$adapter = $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true );
		$marked  = array();

		$GLOBALS['ran_booster_admitted_http_request_args'] = static function () use ( &$marked ): void {
			foreach ( $GLOBALS['ran_booster_admitted_http_guards'] ?? array() as $guard ) {
				$parameter = ( new ReflectionFunction( $guard ) )->getParameters()[1];
				$marked[]  = array( $parameter->getName(), array() !== $parameter->getAttributes( SensitiveParameter::class ) );
			}
		};
		$adapter->acquire_archive()->cleanup();
		$args = $this->http_calls()[0]['arguments'];
		self::assertSame( array( array( 'arguments', true ) ), $marked );
		self::assertTrue( $args['stream'] && $args['reject_unsafe_urls'] );
		self::assertSame( array( self::MAXIMUM_ARTIFACT_BYTES + 1, 1 ), array( $args['limit_response_size'], $archive->cleanup_calls ) );
	}

	#[TestWith( array( 503, '2' ) )]
	#[TestWith( array( 429, '5' ) )]
	public function test_concrete_provider_download_retries_transient_status_before_success( int $status, string $retry_after ): void {
		$archive                                        = new ParityProviderArchive( self::COMMIT_A );
		$adapter                                        = $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( self::http_response( $status, array( 'retry-after' => $retry_after ) ), 200 );
		$adapter->acquire_archive()->cleanup();
		self::assertCount( 2, $this->http_calls() );
		self::assertSame( array( array( (int) $retry_after ), 1 ), array( $GLOBALS['ran_booster_admitted_sleeps'], $archive->cleanup_calls ) );
	}

	/** @return iterable<string, array{0: list<int|string|array<string, mixed>>, 1: string, 2?: int, 3?: list<int>, 4?: ?string, 5?: ?string, 6?: ?string, 7?: bool}> */
	public static function archive_download_failure_cases(): iterable {
		$limited     = DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED;
		$unavailable = DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE;
		$download    = DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED;
		$invalid     = DeploymentOutcome::CODE_ARCHIVE_URL_INVALID;
		$signed      = 'https://cdn.example.test/signed.zip?token=' . self::URL_SENTINEL;
		$redirect    = self::http_response( 302, array( 'location' => $signed ) );
		$wp_error    = static fn ( string $code, string $msg ): array => self::pairs( 'ran_booster_test_wp_error', true, 'code', $code, 'message', $msg . $signed );

		yield '403 exhausted quota' => array( array( self::http_response( 403, array( 'x-ratelimit-remaining' => '0' ) ) ), $limited );
		yield '403 Retry-After' => array( array( self::http_response( 403, array( 'retry-after' => '30' ) ) ), $limited );
		yield '403 remaining quota + signed sentinel' => array( array( self::http_response( 403, self::pairs( 'x-ratelimit-remaining', '12', 'x-detail', $signed ), $signed ) ), DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED, 1, array(), null, null, null, true );
		yield '429 beyond cap' => array( array( self::http_response( 429, array( 'retry-after' => '60' ) ) ), $limited );
		yield '429 no header' => array( array( 429 ), $limited );
		yield '503 no header' => array( array( 503 ), $unavailable );
		yield '503 HTTP-date Retry-After' => array( array( self::http_response( 503, array( 'retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT' ) ) ), $unavailable );
		yield '429 retried once at cap' => array( array( self::http_response( 429, array( 'retry-after' => '5' ) ), self::http_response( 429, array( 'retry-after' => '5' ) ) ), $limited, 2, array( 5 ) );
		yield 'plain wp_error' => array( array( 'wp_error' ), $download );
		yield 'terminal 404' => array( array( 404 ), DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING );
		yield 'plain HTTP URL' => array( array( 200 ), $invalid, 0, array(), 'http://example.test/archive.zip' );
		yield 'initial URL userinfo+token' => array( array(), $invalid, 0, array(), 'https://user:' . self::URL_SENTINEL . '@example.test/a.zip?token=' . self::URL_SENTINEL, null, null, true );
		yield 'redirect plain HTTP+token' => array( array( self::http_response( 302, array( 'location' => 'http://cdn.example.test/a.zip?token=' . self::URL_SENTINEL ) ) ), $invalid, 1, array(), null, null, null, true );
		yield 'redirect userinfo' => array( array( self::http_response( 302, array( 'location' => 'https://user:' . self::URL_SENTINEL . '@cdn.example.test/a.zip' ) ) ), $invalid, 1, array(), null, null, null, true );
		yield '302 token then 404' => array( array( $redirect, 404 ), DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING, 2, array(), null, null, null, true );
		yield '302 token then 503' => array( array( $redirect, 503 ), $unavailable, 2, array(), null, null, null, true );
		yield 'second redirect with token' => array( array( $redirect, $redirect, 200 ), DeploymentOutcome::CODE_PROVIDER_REDIRECTED, 2, array(), null, 'redirect_blocked', null, true );
		yield 'timeout 408' => array( array( 408 ), $unavailable, 1, array(), null, 'http_timeout' );
		yield 'conflict 409' => array( array( 409 ), DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 1, array(), null, 'http_4xx_other' );
		yield 'legal 451' => array( array( 451 ), DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 1, array(), null, 'http_4xx_other' );
		yield 'server 500' => array( array( 500 ), $unavailable, 1, array(), null, 'http_5xx' );
		yield 'wp_error timeout' => array( array( $wp_error( 'http_request_failed', 'cURL error 28: Operation timed out on ' ) ), $download, 1, array(), null, 'http_timeout', 'wp_http.http_request_failed', true );
		yield 'wp_error dns' => array( array( $wp_error( 'http_request_failed', 'cURL error 6: Could not resolve host ' ) ), $download, 1, array(), null, 'dns_failed', 'wp_http.http_request_failed', true );
		yield 'wp_error tls' => array( array( $wp_error( 'http_request_failed', 'cURL error 60: SSL certificate problem for ' ) ), $download, 1, array(), null, 'tls_failed', 'wp_http.http_request_failed' );
		yield 'wp_error blocked site' => array( array( $wp_error( 'http_request_not_executed', 'User has blocked requests through HTTP. ' ) ), $download, 1, array(), null, 'blocked_by_site', 'wp_http.http_request_not_executed' );
	}

	/**
	 * @param list<int|string|array<string, mixed>> $responses
	 * @param list<int>                             $sleeps
	 */
	#[DataProvider( 'archive_download_failure_cases' )]
	public function test_archive_download_failures_map_log_clean_and_redact_credentialed_urls( array $responses, string $code, int $calls = 1, array $sleeps = array(), ?string $url = null, ?string $expected_reason = null, ?string $expected_source = null, bool $verify_sinks = false ): void {
		$archive                                        = new ParityProviderArchive( self::COMMIT_A );
		$archive->url                                   = $url ?? $archive->url;
		$adapter                                        = $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true );
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
		[ $failure, $lines ]                            = $this->capture_with_logs( fn (): BranchFailure => $this->assert_prepare_fails( $adapter, $code, 'Archive download must refuse.' ) );
		self::assertSame( array( $calls, $sleeps, 1, null ), array( count( $this->http_calls() ), $GLOBALS['ran_booster_admitted_sleeps'], $archive->cleanup_calls, $failure->getPrevious() ) );
		self::assertStringNotContainsString( self::URL_SENTINEL, $failure->getMessage() . $failure->getTraceAsString() );
		if ( null !== $expected_reason ) {
			self::assertStringContainsString( '"reason":"' . $expected_reason . '"', $lines );
			self::assert_omits_all( $lines, array( self::URL_SENTINEL, 'cdn.example.test' ) );
		}
		if ( null !== $expected_source ) {
			self::assertStringContainsString( '"source_code":"' . $expected_source . '"', $lines );
		}
		if ( $verify_sinks ) {
			$this->enable_activity();
			$this->reset_attempt_rows();
			$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
			$notifier                                       = new ParityFailureNotifier( $this->database );
			[ $outcome, $coord_lines ]                      = $this->capture_with_logs( fn (): DeploymentOutcome => $this->execute_claimed_update( new ParityRepositoryProvider( $archive ), $notifier, with_fixture: false ) );
			self::assertSame( array( $code, $code ), array( $outcome->get_code(), $this->database->rows[0]['outcome_code'] ) );
			$this->assert_sentinel_absent_from_sinks( self::URL_SENTINEL, $coord_lines, $outcome, $notifier->attempts );
		}
	}

	#[TestWith( array( self::MAXIMUM_ARTIFACT_BYTES + 1, DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE ), 'over the limit' )]
	#[TestWith( array( self::MAXIMUM_ARTIFACT_BYTES, DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID ), 'at the limit' )]
	public function test_concrete_provider_download_over_the_size_limit_is_too_large_not_corrupt( int $bytes, string $code ): void {
		$adapter = $this->update_adapter( $this->archive_provider() );
		$this->write_file( $this->download_fixture( 'example' ), str_repeat( 'a', $bytes ) );
		$this->assert_prepare_fails( $adapter, $code, 'Expected size-boundary refusal.' );
	}

	public function test_post_mutation_managed_snapshot_drift_finishes_interrupted(): void {
		$executor                  = new ParityCoreExecutor();
		$adapter                   = $this->update_adapter( $this->archive_provider(), $executor, with_fixture: true );
		$this->plugins->installed  = $this->plugin( version: '2.0.0' );
		$executor->after_execution = function (): void {
			$this->plugins->managed = array( 'fixture' => $this->plugin( repository: 'other/example' ) );
		};
		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $this->deploy( $adapter ) );
		self::assertSame( array( 1, DeploymentState::NEEDS_ATTENTION->value, DeploymentOutcome::CODE_INTERRUPTED ), array( $executor->calls, $this->database->rows[0]['state'], $this->database->rows[0]['outcome_code'] ) );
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
		self::assertSame( array( 0, null, 1 ), array( $executor->calls, $this->database->rows[0]['mutation_started_at'], $archive->cleanup_calls ) );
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
		self::assertTrue( $caught->ambiguous && ( $storage_failure ? FailureReason::LOCK_STORAGE : FailureReason::LOCK_RELEASE ) === $caught->reason );
		self::assertSame( DeploymentState::RUNNING->value, $this->database->rows[0]['state'] );
		self::assertSame( $storage_failure ? true : '1777777777', $storage_failure ? array_key_exists( 'auto_updater.lock', $this->database->option_rows ) : ( $this->database->option_rows['auto_updater.lock'] ?? null ) );
	}

	public function test_deployed_branch_announces_package_installed_after_lock_release(): void {
		$lock_held = array();
		Recorder::listen(
			function () use ( &$lock_held ): void {
				$lock_held[] = array_key_exists( 'auto_updater.lock', $this->database->option_rows );
			}
		);
		$this->download_fixture( 'example' );
		$result = $this->coordinator( $this->archive_provider(), executor: $this->upgrading_plugin_executor() )->execute_manual( $this->manual_install_command( 'R_install_plugin', 'owner/install-plugin', 'example/example.php', 'credential-token-sentinel' ) );
		self::assertSame( array( DeploymentOutcome::CODE_DEPLOYED, array( false ), 1, 'example/example.php' ), array( $result['outcome_code'], $lock_held, count( Recorder::fired() ), Recorder::fired()[0]['identifier'] ?? null ) );
		self::assertStringNotContainsString( 'credential-token-sentinel', (string) wp_json_encode( Recorder::fired() ) );
	}

	/** @return iterable<string, array{string, string, DeploymentState, bool, ?Throwable, ?string, bool}> */
	public static function execution_throw_cases(): iterable {
		yield 'lock release storage failure' => array( 'DELETE FROM `wp_options`', DeploymentOutcome::CODE_INTERRUPTED, DeploymentState::NEEDS_ATTENTION, true, null, '"exception_class":"RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure"', false );
		yield 'mutation start failure' => array( 'SET mutation_started_at', DeploymentOutcome::CODE_WORKER_STOPPED, DeploymentState::FAILED, false, null, null, false );
		yield 'namespaced runner exception' => array( "SET state = 'succeeded'", DeploymentOutcome::CODE_INTERRUPTED, DeploymentState::NEEDS_ATTENTION, true, new ParityRunnerException( 'token=secret-shaped-private-value', 42 ), '"exception_class":"RAN\\\\Tests\\\\Deployment\\\\ParityRunnerException"', false );
		yield 'anonymous runner exception' => array( "SET state = 'succeeded'", DeploymentOutcome::CODE_INTERRUPTED, DeploymentState::NEEDS_ATTENTION, true, new class( 'token=secret-shaped-private-value', 42 ) extends RuntimeException {}, null, false );
		yield 'overlong runner exception class' => array( "SET state = 'succeeded'", DeploymentOutcome::CODE_INTERRUPTED, DeploymentState::NEEDS_ATTENTION, true, new LongExceptionXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX( 'token=secret-shaped-private-value', 42 ), null, false );
		yield 'manual install throw without message' => array( "SET state = 'failed'", DeploymentOutcome::CODE_WORKER_STOPPED, DeploymentState::FAILED, false, new ParityRunnerException( 'token=secret-shaped-private-value', 42 ), null, true );
	}

	#[DataProvider( 'execution_throw_cases' )]
	public function test_execution_throw_settlement_and_exception_class_screening( string $fail_query, string $expected_outcome, DeploymentState $expected_state, bool $mutation_started, ?Throwable $failure, ?string $expected_class, bool $manual_install ): void {
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = $fail_query;
		$this->database->query_failure       = $failure;
		if ( $manual_install ) {
			$result = $this->coordinator( $this->archive_provider() )->execute_manual( $this->manual_install_command() );
			self::assertSame( array( $expected_outcome, 'runner_throw' ), array( $result['outcome_code'], $this->activity_facts()['deployment_settled_by'] ?? null ) );
			self::assertStringNotContainsString( 'secret-shaped-private-value', implode( ' ', $result ) );
			return;
		}
		[ $outcome, $lines ] = $this->capture_with_logs( fn (): DeploymentOutcome => $this->execute_claimed_update( executor: null !== $failure ? $this->upgrading_plugin_executor() : null, with_fixture: false ) );
		self::assertSame( array( $expected_outcome, $expected_state->value, $expected_outcome, 'runner_throw' ), array( $outcome->get_code(), $this->database->rows[0]['state'], $this->database->rows[0]['outcome_code'], $this->activity_facts()['deployment_settled_by'] ?? null ) );
		self::assertStringContainsString( 'deployment execution threw', $lines );
		if ( ! $mutation_started ) {
			self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		}
		if ( null !== $expected_class ) {
			self::assertStringContainsString( $expected_class, $lines );
		}
		if ( null !== $failure ) {
			self::assert_contains_all( $lines, array( $this->database->rows[0]['correlation_id'], '"exception_code":"42"' ) );
		}
		self::assert_omits_all( $lines . $this->recorded_facts_json(), array( 'database details must not escape', 'secret-shaped-private-value' ) );
	}

	#[TestWith( array( 'webhook_provider', DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED ) )]
	#[TestWith( array( 'webhook_throw', DeploymentOutcome::CODE_INTERRUPTED, DeploymentState::NEEDS_ATTENTION ) )]
	#[TestWith( array( 'cron_bulk_manual', DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, DeploymentState::FAILED ) )]
	public function test_unattended_failure_notifies_once_after_durable_finish_while_interactive_manual_does_not( string $mode, string $expected_code, DeploymentState $expected_state ): void {
		$this->enable_activity();
		$notifier = new ParityFailureNotifier( $this->database );
		if ( 'webhook_throw' === $mode ) {
			$this->download_fixture( 'example' );
			$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
			$provider                            = $this->archive_provider();
			$attempt                             = $this->running_webhook_update( self::COMMIT_A );
		} else {
			$provider = $this->failing_provider( new RuntimeException( 'upstream', 'webhook_provider' === $mode ? 401 : 502 ) );
			$attempt  = 'webhook_provider' === $mode ? $this->running_webhook_update() : $this->running_update();
		}
		$coordinator = $this->coordinator( $provider, $notifier );
		self::assertSame( $expected_code, $coordinator->execute_claimed( $attempt )->get_code() );
		self::assertSame( array( 1, $expected_state->value, $expected_code ), array( count( $notifier->attempts ), $notifier->stored_states[0] ?? null, $notifier->attempts[0]->get_outcome()?->get_code() ) );
		if ( 'cron_bulk_manual' === $mode ) {
			$this->seed_management_row( 'example/example.php' );
			self::assertSame( 'failed', $coordinator->execute_manual( $this->manual_update_command() )['status'] );
			self::assertCount( 1, $notifier->attempts );
		}
	}

	public function test_already_settled_and_unwritable_attempt_rows_fail_closed(): void {
		$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
		$executor                            = new ParityCoreExecutor();
		$executor->after_execution           = function (): void {
			$this->database->rows[0]['state']        = DeploymentState::FAILED->value;
			$this->database->rows[0]['outcome_code'] = DeploymentOutcome::CODE_WORKER_STOPPED;
			$this->database->rows[0]['finished_at']  = '2026-09-14 00:00:00';
		};
		$caught                              = self::assert_throws( BranchFailure::class, fn () => $this->execute_claimed_update( executor: $executor ), 'Already-settled row must rethrow lock failure.' );
		self::assertTrue( $caught->ambiguous && FailureReason::LOCK_STORAGE === $caught->reason );
		self::assertSame( DeploymentOutcome::CODE_WORKER_STOPPED, $this->database->rows[0]['outcome_code'] );

		$this->reset_attempt_rows();
		$this->database->fail_query_contains = 'UPDATE `wp_ran_booster_deployment_attempts`';
		$attempt                             = $this->running_update();
		$coordinator                         = $this->coordinator( $this->archive_provider() );
		[ $storage_failure, $lines ]         = $this->capture_with_logs( static fn (): DeploymentStorageFailure => self::assert_throws( DeploymentStorageFailure::class, static fn () => $coordinator->execute_claimed( $attempt ), 'Unwritable attempt must throw.' ) );
		self::assertTrue( $storage_failure->is_left_running() );
		self::assertSame( array( $attempt->get_correlation_id(), DeploymentState::RUNNING->value ), array( $storage_failure->get_active_correlation_id(), $this->attempt_row()['state'] ) );
		self::assertStringContainsString( 'deployment attempt left running', $lines );
		self::assertStringNotContainsString( 'database details must not escape', $lines );
	}

	public function test_single_file_plugin_is_rejected_before_provider_contact(): void {
		$this->plugins->managed = array( 'fixture' => $this->plugin( identifier: 'example.php' ) );
		$provider               = $this->archive_provider();
		self::assertSame( array( DeploymentOutcome::CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED, 0, DeploymentState::FAILED->value ), array( $this->execute_claimed_update( $provider, with_fixture: false )->get_code(), $provider->prepare_calls, $this->database->rows[0]['state'] ) );
	}

	/** @return iterable<string, array{string, RuntimeException|list<mixed>, string, list<string>, list<string>, ?string}> */
	public static function provider_failure_cases(): iterable {
		$private = self::http_response( 200, body: '{"id":"R_install_plugin","full_name":"owner/install-plugin","private":true,"default_branch":"main"}' );
		$gh_fail = static fn ( int $status ): array => self::http_response( $status, array( 'x-detail' => self::TOKEN_SENTINEL ), '{"message":"' . self::TOKEN_SENTINEL . '"}' );
		$secret  = 'provider said ' . self::TOKEN_SENTINEL . ' and https://signed.example.test/a.zip?token=' . self::TOKEN_SENTINEL;

		yield 'raw runtime 404 scrubs ghp token' => array( 'prepare', new RuntimeException( 'sentinel-provider-message ghp_abcdefghijklmnop1234', 404 ), DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING, array( 'branch provider archive request failed', '"reason":"repository_not_found_or_no_access","http_status":404', '"step":"prepare_archive"' ), array( 'sentinel-provider-message', 'ghp_' ), null );
		yield 'carried secondary rate limit wins' => array( 'prepare', new ProviderRequestFailed( new ProviderFailure( 'rate_limited_secondary', 403, 30 ) ), DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, array( '"reason":"rate_limited_secondary","http_status":403,"retry_after":30' ), array(), null );
		yield 'head verification 500 logs by reason' => array( 'verify', new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 500 ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, array( 'branch head verification failed', '"reason":"http_5xx","http_status":500', '"step":"verify_current_head"' ), array(), null );
		yield 'archive exception message redacted (401)' => array( 'prepare', new RuntimeException( $secret, 401 ), DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, array(), array(), self::TOKEN_SENTINEL );
		yield 'archive exception message redacted (0)' => array( 'prepare', new RuntimeException( $secret, 0 ), DeploymentOutcome::CODE_PROVIDER_FAILED, array(), array(), self::TOKEN_SENTINEL );
		yield 'head exception message redacted (502)' => array( 'verify', new RuntimeException( $secret, 502 ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, array(), array(), self::TOKEN_SENTINEL );
		yield 'private GitHub 401 redacts token' => array( 'github_private', array( $gh_fail( 401 ) ), DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, array(), array(), self::TOKEN_SENTINEL );
		yield 'private GitHub 403 redacts token' => array( 'github_private', array( $gh_fail( 403 ) ), DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED, array(), array(), self::TOKEN_SENTINEL );
		yield 'private GitHub 500 redacts token' => array( 'github_private', array( $gh_fail( 500 ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, array(), array(), self::TOKEN_SENTINEL );
		yield 'private GitHub branch 502 redacts token' => array( 'github_private', array( $private, $gh_fail( 502 ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, array(), array(), self::TOKEN_SENTINEL );
		yield 'private GitHub transport error redacts token' => array( 'github_private', array( new RepositoryResolverWpError( 'http_request_failed' ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, array(), array(), self::TOKEN_SENTINEL );
	}

	/**
	 * @param RuntimeException|list<mixed> $input
	 * @param list<string>                 $expected_fragments
	 * @param list<string>                 $forbidden_fragments
	 */
	#[DataProvider( 'provider_failure_cases' )]
	public function test_provider_failures_map_log_and_keep_credentials_out_of_all_sinks( string $mode, RuntimeException|array $input, string $expected_outcome, array $expected_fragments, array $forbidden_fragments, ?string $sink_sentinel ): void {
		$this->enable_activity();
		$notifier = new ParityFailureNotifier( $this->database );
		if ( 'github_private' === $mode ) {
			self::assertIsArray( $input );
			\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( $input );
			$provider = GitHubProvider::create( new RepositoryResolverSecretsStub( array( 'private-profile' => self::TOKEN_SENTINEL ) ), new EmptyAuthenticatedWebhookDeliveryEvidenceReader(), static fn (): bool => true, static fn (): int => self::MAXIMUM_ARTIFACT_BYTES );
			self::assertInstanceOf( GitHubProvider::class, $provider );
			[ $outcome, $lines ] = $this->capture_with_logs( fn (): DeploymentOutcome => $this->coordinator( $provider, $notifier )->execute_claimed( $this->running_install( 'example', is_private: true, credential_id: 'private-profile' ) ) );
			self::assertSame( 'Bearer ' . self::TOKEN_SENTINEL, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests()[0]['arguments']['headers']['Authorization'] );
		} else {
			self::assertInstanceOf( RuntimeException::class, $input );
			$at_verification = 'verify' === $mode;
			if ( $at_verification ) {
				$archive            = new ParityProviderArchive( self::COMMIT_A );
				$archive->on_verify = static fn () => throw $input;
				$provider           = new ParityRepositoryProvider( $archive );
			} else {
				$provider = $this->failing_provider( $input );
			}
			[ $outcome, $lines ] = $this->capture_with_logs( fn (): DeploymentOutcome => $this->execute_claimed_update( $provider, $notifier, with_fixture: $at_verification ) );
		}
		self::assertSame( $expected_outcome, $outcome->get_code() );
		self::assert_contains_all( $lines, $expected_fragments );
		self::assert_omits_all( $lines, $forbidden_fragments );
		if ( null !== $sink_sentinel ) {
			$this->assert_sentinel_absent_from_sinks( $sink_sentinel, $lines, $outcome, $notifier->attempts );
		}
	}

	#[TestWith( array( 'abuse_detected', 'abuse_detected' ) )]
	#[TestWith( array( 'secret_orchid', null ) )]
	#[TestWith( array( "api.error\n", null ) )]
	#[TestWith( array( 'api%2eerror', null ) )]
	#[TestWith( array( 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa_secret', null ) )]
	public function test_provider_source_code_screening_isolation_and_cleanup_supersession( string $source, ?string $expected ): void {
		$this->enable_activity();
		$provider = $this->failing_provider( new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: $source ) ) );
		self::assertSame( array( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $expected ), array( $this->execute_claimed_update( $provider, with_fixture: false )->get_code(), $this->activity_facts()['source_code'] ?? null ) );
		self::assertStringNotContainsString( $source, (string) $this->database->rows[0]['request_json'] );
		if ( 'abuse_detected' !== $source ) {
			return;
		}
		$this->reset_attempt_rows();
		$adapter = $this->update_adapter( $provider );
		$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 'Expected provider failure.' );
		$adapter->finish( DeploymentOutcome::CODE_DEPLOYED );
		self::assertArrayNotHasKey( 'source_code', $this->activity_facts() );

		$this->reset_attempt_rows();
		$armed = $this->failing_provider(
			new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) ),
			function (): void {
				$this->database->abort_authority_read = $this->database->authority_reads + 1;
			}
		);
		self::assertSame( array( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 'abuse_detected', 0 ), array( $this->execute_claimed_update( $armed, with_fixture: false )->get_code(), $this->activity_facts()['source_code'] ?? null, $this->database->automatic_rollbacks ) );

		foreach ( array( false, true ) as $cleanup_fails ) {
			$this->reset_attempt_rows();
			$archive            = new ParityProviderArchive( self::COMMIT_A );
			$archive->on_verify = static fn () => throw new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) );
			if ( $cleanup_fails ) {
				$archive->on_cleanup = static fn () => throw new RuntimeException( 'cleanup failed' );
			}
			self::assertSame( array( $cleanup_fails ? DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED : DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $cleanup_fails ? null : 'abuse_detected' ), array( $this->execute_claimed_update( new ParityRepositoryProvider( $archive ) )->get_code(), $this->activity_facts()['source_code'] ?? null ) );
		}
	}

	/** @return iterable<string, array{0: array<string, mixed>, 1: ?int, 2?: ?string, 3?: bool}> */
	public static function archive_rate_limit_cases(): iterable {
		$now   = ( new DateTimeImmutable( self::FIXED_NOW ) )->getTimestamp();
		$date  = gmdate( 'D, d M Y H:i:s', $now + 420 ) . ' GMT';
		$reset = (string) ( $now + 900 );
		$past  = (string) ( $now - 600 );

		yield '429 Retry-After + auth redaction' => array( self::http_response( 429, self::pairs( 'retry-after', '120', 'authorization', 'Bearer secret-token-canary' ) ), $now + 120, '"retry_after":120' );
		yield '403 x-ratelimit-reset' => array( self::http_response( 403, self::pairs( 'x-ratelimit-remaining', '0', 'x-ratelimit-reset', $reset ) ), $now + 900, '"http_status":403' );
		yield '403 HTTP-date Retry-After' => array( self::http_response( 403, array( 'retry-after' => gmdate( 'D, d M Y H:i:s', $now + 300 ) . ' GMT' ) ), $now + 300, '"http_status":403' );
		yield '429 without delay headers' => array( self::http_response( 429, array() ), null, '"http_status":429' );
		yield 'leading-zero Retry-After via Requests' => array( self::http_response( 429, new ParityRequestsHeaders( array( 'Retry-After' => array( '00120' ) ) ) ), $now + 120 );
		yield 'duplicate Retry-After via Requests' => array( self::http_response( 429, new ParityRequestsHeaders( array( 'Retry-After' => array( '120', '120' ) ) ) ), $now + 120 );
		yield 'comma-joined duplicate Retry-After' => array( self::http_response( 429, array( 'retry-after' => '120, 120' ) ), $now + 120 );
		yield 'duplicate X-RateLimit-Reset and Remaining' => array( self::http_response( 403, new ParityRequestsHeaders( self::list_pairs( 'X-RateLimit-Remaining', array( '0', '0' ), 'X-RateLimit-Reset', array( $reset, $reset ) ) ) ), $now + 900 );
		yield 'elapsed reset + future HTTP-date via Requests' => array( self::http_response( 429, new ParityRequestsHeaders( self::list_pairs( 'X-RateLimit-Reset', array( $past ), 'Retry-After', array( $date, $date ) ) ) ), $now + 420 );
		yield 'elapsed reset + comma-joined HTTP-dates' => array( self::http_response( 429, self::pairs( 'x-ratelimit-reset', $past, 'retry-after', $date . ', ' . $date ) ), $now + 420 );
		yield 'elapsed reset + future HTTP-date on wall clock' => array( array(), null, null, true );
	}

	/** @param array<string, mixed> $response */
	#[DataProvider( 'archive_rate_limit_cases' )]
	public function test_archive_download_rate_limit_parses_headers_and_redacts_secrets( array $response, ?int $expected_retry_at, ?string $expected_log = null, bool $use_wall_clock = false ): void {
		if ( $use_wall_clock ) {
			$wall_now          = time();
			$expected_retry_at = $wall_now + 600;
			$response          = self::http_response( 429, new ParityRequestsHeaders( self::list_pairs( 'X-RateLimit-Reset', array( (string) ( $wall_now - 120 ) ), 'Retry-After', array( gmdate( 'D, d M Y H:i:s', $expected_retry_at ) . ' GMT' ) ) ) );
			$this->enable_activity( new DateTimeImmutable( '@' . $wall_now ) );
		} else {
			$this->enable_activity();
		}
		$GLOBALS['ran_booster_admitted_http_responses'] = array( $response );
		[ $outcome, $lines ]                            = $this->capture_with_logs( fn (): DeploymentOutcome => $this->execute_claimed_update() );
		self::assertSame( array( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $expected_retry_at ), array( $outcome->get_code(), $this->activity_facts()['retry_at'] ?? null ) );
		self::assertStringContainsString( '"reason":"rate_limited"', $lines );
		if ( null !== $expected_log ) {
			self::assertStringContainsString( $expected_log, $lines );
		}
		self::assertStringNotContainsString( 'secret-token-canary', $lines . $this->recorded_facts_json() );
	}

	#[TestWith( array( DeploymentOutcome::CODE_UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED, 'secret_detail_canary', false, false, 'core_wordpress_failed', null, null ) )]
	#[TestWith( array( DeploymentOutcome::CODE_UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed', false, true, 'core_wordpress_failed', 'copy_failed', 'branch update file-swap failed' ) )]
	#[TestWith( array( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed', true, false, 'core_wordpress_failed', 'copy_failed', null ) )]
	#[TestWith( array( DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, FailureReason::ADOPT_FAILED, 'temp_backup_restore_failed', false, false, 'adopt_failed', 'temp_backup_restore_failed', null ) )]
	#[TestWith( array( DeploymentOutcome::CODE_DEPLOYED, FailureReason::ADOPT_FAILED, 'success_detail_canary', true, false, null, null, null ) )]
	#[TestWith( array( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, FailureReason::CLEANUP_ALSO_FAILED, 'detail_canary_value', true, false, 'cleanup_also_failed', 'detail_canary_value', null, true ) )]
	public function test_finish_with_reason_preserves_provider_facts_and_screens_branch_detail( string $outcome_code, FailureReason $reason, ?string $detail, bool $cleanup_failed, bool $mutation_started, ?string $expected_reason, ?string $expected_detail, ?string $expected_boundary, bool $carried_provider = false ): void {
		$this->enable_activity();
		$attempt = $mutation_started ? $this->attempts->mark_mutation_started( $this->running_update()->get_id() ) : $this->running_update();
		self::assertInstanceOf( DeploymentAttempt::class, $attempt );
		$adapter = $this->adapter( $attempt, $carried_provider ? $this->failing_provider( new ProviderRequestFailed( new ProviderFailure( 'rate_limited', http_status: 429, retry_after: 600, source_code: 'api.secondary_limit' ) ) ) : null );
		if ( $carried_provider ) {
			$this->assert_prepare_fails( $adapter, DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, 'Expected staged rate limit.' );
		}
		$lines = $this->capture_with_logs( static fn () => $adapter->finish( $outcome_code, $reason, $detail, $cleanup_failed ) )[1];
		$facts = $this->activity_facts();
		if ( $carried_provider ) {
			self::assertSame( array( 'api.secondary_limit', ( new DateTimeImmutable( self::FIXED_NOW ) )->getTimestamp() + 600 ), array( $facts['source_code'] ?? null, $facts['retry_at'] ?? null ) );
			self::assertArrayNotHasKey( 'replaced_outcome', $facts );
		}
		if ( null === $expected_reason ) {
			self::assertSame( array(), array_intersect( array( 'branch_reason', 'branch_detail', 'replaced_outcome', 'retry_at' ), array_keys( $facts ) ) );
			self::assert_omits_all( $lines, array( 'branch_reason', 'branch_detail' ) );
		} else {
			self::assertSame( $expected_reason, $facts['branch_reason'] ?? null );
			self::assertStringContainsString( '"branch_reason":"' . $expected_reason . '"', $lines );
		}
		if ( null === $expected_detail ) {
			self::assertArrayNotHasKey( 'branch_detail', $facts );
			self::assert_omits_all( $lines . $this->recorded_facts_json(), is_string( $detail ) ? array( 'branch_detail', $detail ) : array( 'branch_detail' ) );
		} else {
			self::assertSame( $expected_detail, $facts['branch_detail'] ?? null );
			self::assertStringContainsString( '"branch_detail":"' . $expected_detail . '"', $lines );
		}
		if ( null !== $expected_boundary ) {
			$matched = array_values( array_filter( explode( "\n", $lines ), static fn ( string $line ): bool => str_contains( $line, $expected_boundary ) ) );
			self::assertNotSame( array(), $matched );
			self::assert_contains_all( $matched[0], array( '"branch_reason":"' . $expected_reason . '"', '"branch_detail":"' . $expected_detail . '"' ) );
		}
	}

	#[TestWith( array( 'validator_version_missing' ) )]
	#[TestWith( array( 'validator_corrupt_zip' ) )]
	#[TestWith( array( 'cleanup_displaces_detail' ) )]
	#[TestWith( array( 'cleanup_displaces_rate_limit' ) )]
	public function test_validator_and_cleanup_failures_propagate_or_displace_branch_detail_and_cause( string $scenario ): void {
		$this->enable_activity();
		if ( 'cleanup_displaces_rate_limit' === $scenario ) {
			$archive                                        = new ParityProviderArchive( self::COMMIT_A );
			$archive->on_cleanup                            = static fn () => throw new RuntimeException( 'cleanup failed: secret-token-canary' );
			$GLOBALS['ran_booster_admitted_http_responses'] = array( self::http_response( 429, self::pairs( 'retry-after', '120', 'authorization', 'Bearer secret-header-canary' ) ) );
			self::assertSame( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, $this->execute_claimed_update( new ParityRepositoryProvider( $archive ) )->get_code() );
			$facts = $this->activity_facts();
			self::assertSame( array( 'cleanup_also_failed', DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED ), array( $facts['branch_reason'] ?? null, $facts['replaced_outcome'] ?? null ) );
			self::assertSame( array(), array_intersect( array( 'retry_at', 'source_code' ), array_keys( $facts ) ) );
			self::assert_omits_all( $this->recorded_facts_json(), array( 'secret-token-canary', 'secret-header-canary' ) );
			$cause = ActivityStore::branch_cause( $this->database->activity_rows[0] );
			self::assertSame( array( 'outcome', DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED ), array( $cause['kind'] ?? null, $cause['code'] ?? null ) );
			self::assertStringContainsString( 'rate limit', DeploymentOutcomeMessage::for_code_html( (string) ( $cause['code'] ?? '' ) ) );
			return;
		}
		$replaced_path = null;
		if ( 'validator_version_missing' === $scenario ) {
			$this->write_zip_fixture( array( 'example/example.php' => "<?php\n/*\nPlugin Name: Example\n*/\n" ) );
		} elseif ( 'validator_corrupt_zip' === $scenario ) {
			$this->write_file( $this->download_fixture( 'example' ), "not a zip /private/path token=abc\n" );
		} else {
			$this->download_fixture( 'example' );
			$GLOBALS['ran_booster_admitted_http_request_args'] = function ( string $url, array $arguments ) use ( &$replaced_path ): void {
				unset( $url );
				if ( is_string( $arguments['filename'] ?? null ) ) {
					$replaced_path = $arguments['filename'];
					$this->delete_file( $replaced_path );
				}
			};
		}
		try {
			$adapter = $this->update_adapter( $this->archive_provider() );
			$lines   = $this->capture_with_logs( fn (): string => $this->deploy( $adapter ) )[1];
		} finally {
			if ( is_string( $replaced_path ) ) {
				$this->delete_file( $replaced_path );
			}
		}
		$facts   = $this->activity_facts();
		$outcome = $adapter->terminal_attempt()->get_outcome()?->get_code();
		if ( 'validator_version_missing' === $scenario ) {
			self::assertSame( array( DeploymentOutcome::CODE_PACKAGE_VERSION_MISSING, FailureReason::VERSION_MISSING->value, 'Version' ), array( $outcome, $facts['branch_reason'] ?? null, $facts['branch_detail'] ?? null ) );
			self::assertSame( array( 'Branch detail' => 'Version' ), DeploymentOutcomeMessage::activity_facts( $this->recorded_facts_json() ) );
			self::assert_contains_all( $lines, array( '"branch_reason":"version_missing"', '"branch_detail":"Version"' ) );
		} elseif ( 'validator_corrupt_zip' === $scenario ) {
			self::assertSame( array( DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID, FailureReason::ZIP_INVALID->value ), array( $outcome, $facts['branch_reason'] ?? null ) );
			self::assert_contains_all( $lines, array( '"branch_reason":"zip_invalid"', '"exception_class":"RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchFailure","exception_code":"0"' ) );
			self::assert_omits_all( $lines, array( 'private', 'token=abc', 'not a readable' ) );
		} else {
			self::assertSame( array( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, FailureReason::CLEANUP_ALSO_FAILED->value, DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED ), array( $outcome, $facts['branch_reason'] ?? null, $facts['replaced_outcome'] ?? null ) );
			self::assertArrayNotHasKey( 'branch_detail', $facts );
			self::assertStringNotContainsString( 'branch_detail', $this->recorded_facts_json() );
			self::assertStringNotContainsString( '"branch_detail":"identity"', $lines );
		}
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
	public function test_hostile_branch_detail_is_dropped_across_transfer_journal_activity_and_logs( #[SensitiveParameter] string $hostile_detail, #[SensitiveParameter] string $canary ): void {
		$this->enable_activity();
		$staged = self::assert_throws( BranchFailure::class, static fn () => BranchArchiveTransfer::stage_outcome( DeploymentOutcome::CODE_UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED, $hostile_detail ), 'Expected BranchFailure.' );
		self::assertNull( $staged->detail );
		$attempt = $this->attempts->mark_mutation_started( $this->running_update()->get_id() );
		self::assertInstanceOf( DeploymentAttempt::class, $attempt );
		$adapter = $this->adapter( $attempt );
		$lines   = $this->capture_with_logs( static fn () => $adapter->finish( DeploymentOutcome::CODE_UPGRADER_FAILED, FailureReason::CORE_WORDPRESS_FAILED, $hostile_detail ) )[1];
		self::assertArrayNotHasKey( 'branch_detail', $this->activity_facts() );
		self::assert_omits_all( $this->recorded_facts_json() . $lines, array( 'branch_detail', $canary ) );
		self::assertSame( array(), DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( array( 'branch_detail' => $hostile_detail ) ) ) );
		self::assertArrayNotHasKey( 'branch_detail', $this->attempts->activity_journal()->terminal_failure_facts( DeploymentOutcome::from_code( DeploymentOutcome::CODE_UPGRADER_FAILED ), new DateTimeImmutable( self::FIXED_NOW ), false, FailureReason::CORE_WORDPRESS_FAILED, null, $hostile_detail ) );
	}

	public function test_branch_detail_parameters_carry_sensitive_parameter_attribute(): void {
		foreach ( array(
			array( BranchArchiveTransfer::class, 'stage_outcome', 'detail' ),
			array( AdmittedBranchHostAdapter::class, 'finish', 'detail' ),
			array( DeploymentAttemptRepository::class, 'finish', 'failure_detail' ),
			array( DeploymentActivityJournal::class, 'terminal_failure_facts', 'failure_detail' ),
		) as [ $class, $method, $parameter_name ] ) {
			$matched = array_values( array_filter( ( new ReflectionMethod( $class, $method ) )->getParameters(), static fn ( $p ): bool => $p->getName() === $parameter_name ) );
			self::assertCount( 1, $matched, $class . '::' . $method . '::$' . $parameter_name . ' must exist.' );
			self::assertNotEmpty( $matched[0]->getAttributes( SensitiveParameter::class ), $class . '::' . $method . '::$' . $parameter_name . ' must carry #[\\SensitiveParameter].' );
		}
	}

	public function test_live_prepared_archive_temp_directory_failure_maps_to_archive_temporary_file_failed(): void {
		$archive_root = (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/ran-booster-branch-updater';
		$this->remove_tree( $archive_root );
		$this->write_file( $archive_root, 'occupied' );
		try {
			$archive = new ParityProviderArchive( self::COMMIT_A );
			$this->assert_prepare_fails( $this->update_adapter( new ParityRepositoryProvider( $archive ), with_fixture: true ), DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED, 'Unsafe staging dir must fail.' );
			self::assertSame( 1, $archive->cleanup_calls );
		} finally {
			$this->delete_file( $archive_root );
		}
	}

	public function test_webhook_noop_head_skip_stale_manual_bypass_and_policy_save(): void {
		$this->seed_intact_plugin_file();
		$this->download_fixture( 'example' );
		$this->seed_prior_webhook_deploy( self::COMMIT_A, 'delivery-prior-noop' );

		// 1. Unchanged HEAD + intact package skips download, disk writes, and package_installed action.
		$archive  = new ParityProviderArchive( self::COMMIT_A );
		$provider = new ParityRepositoryProvider( $archive );
		$executor = new ParityCoreExecutor();
		$attempt  = $this->running_webhook_update( self::COMMIT_A, 'delivery-unchanged-head' );
		Recorder::reset();
		$outcome = $this->coordinator( $provider, executor: $executor )->execute_claimed( $attempt );
		$stored  = $this->attempts->find_exact( $attempt->get_id() );
		self::assertSame( array( DeploymentOutcome::CODE_NO_CHANGE, DeploymentState::SUCCEEDED, 1, 1, 0, self::COMMIT_A, null ), array( $outcome->get_code(), $outcome->get_state(), $provider->prepare_calls, $archive->cleanup_calls, $executor->calls, $stored?->safe_data()['resolved_ref'], $stored?->safe_data()['mutation_started_at'] ) );
		self::assertSame( array(), $this->http_calls() );
		self::assertSame( array(), Recorder::fired() );

		// 2. Stale remote HEAD settles as stale_event with zero downloads.
		self::assertSame( DeploymentOutcome::CODE_STALE_EVENT, $this->coordinator( $this->failing_provider( new StaleDeployment( 'Branch head moved.', 409 ) ), executor: $executor )->execute_claimed( $this->running_webhook_update( self::COMMIT_A, 'delivery-stale-head' ) )->get_code() );
		self::assertSame( array(), $this->http_calls() );

		// 3. Policy-only settings save keeps source_revision=1 and preserves no-op skip.
		$storage_wpdb         = StorageTestWpdb::create();
		$storage_wpdb->rows[] = PackageStorageTestRepository::stored_row( self::pairs( 'provider_repository_id', 'R_example', 'adoption_token', self::ADOPTION_TOKEN ) );
		$storage              = new PackageStorageTestRepository( $this->createStub( Database::class ) );
		$edit_input           = self::pairs( 'repository', new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ), 'subdirectory', null, 'expected_source', PackageSource::BRANCH->value, 'expected_adoption_token', self::ADOPTION_TOKEN );
		$saved_wpdb           = $GLOBALS['wpdb'];
		try {
			$this->bind_wpdb( $storage_wpdb );
			foreach ( array( DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC ) as $policy ) {
				self::assertTrue( $storage->edit_for_test( 'example/example.php', $edit_input + self::pairs( 'deployment_policy', $policy->value, 'expected_source_revision', (int) $storage_wpdb->rows[0]['source_revision'] ) )->is_successful() );
			}
			$after_policy_rev = (int) $storage_wpdb->rows[0]['source_revision'];
			self::assertSame( 1, $after_policy_rev );
		} finally {
			$this->bind_wpdb( $saved_wpdb );
		}
		$this->plugins->managed['fixture']->set_source( PackageSource::BRANCH, $after_policy_rev );
		self::assertSame( DeploymentOutcome::CODE_NO_CHANGE, $this->coordinator( $this->archive_provider(), executor: $executor )->execute_claimed( $this->running_webhook_update( self::COMMIT_A, 'delivery-policy-save', source_revision: $after_policy_rev ) )->get_code() );
		self::assertSame( 0, $executor->calls );

		// 4. Both sync and queued manual reinstalls bypass no-op skip.
		$upgrader    = $this->upgrading_plugin_executor();
		$manual_prov = $this->archive_provider();
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->coordinator( $manual_prov, executor: $upgrader )->execute_manual( $this->manual_update_command( array( 'expected_private' => '0' ) ) )['outcome_code'] );
		self::assertCount( 1, $this->http_calls() );
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->coordinator( $manual_prov, executor: $upgrader )->execute_claimed( $this->running_update() )->get_code() );
		self::assertSame( array( 1, 2 ), array( count( $this->http_calls() ), $upgrader->calls ) );
	}

	#[TestWith( array( 'missing_disk' ) )]
	#[TestWith( array( 'broken_disk' ) )]
	#[TestWith( array( 'new_commit' ) )]
	#[TestWith( array( 'after_needs_attention' ) )]
	#[TestWith( array( 'source_revision_drift' ) )]
	#[TestWith( array( 'branch_drift' ) )]
	#[TestWith( array( 'subdirectory_drift' ) )]
	public function test_webhook_noop_head_skip_reinstalls_on_disk_sha_mutation_or_config_drift( string $trigger ): void {
		$plugin_dir = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example';
		$this->seed_intact_plugin_file();
		$this->download_fixture( 'example' );
		$this->seed_prior_webhook_deploy( self::COMMIT_A, 'delivery-prior-' . $trigger, mark_mutation: 'after_needs_attention' === $trigger );
		$executor        = $this->upgrading_plugin_executor();
		$commit          = self::COMMIT_A;
		$branch          = 'main';
		$subdirectory    = null;
		$source_revision = 1;
		if ( 'missing_disk' === $trigger ) {
			$this->remove_tree( $plugin_dir );
		} elseif ( 'broken_disk' === $trigger ) {
			$this->write_file( $plugin_dir . '/example.php', '' );
		} elseif ( 'new_commit' === $trigger ) {
			$commit = self::COMMIT_B;
		} elseif ( 'after_needs_attention' === $trigger ) {
			$mutated = $this->running_webhook_update( self::COMMIT_B, 'delivery-b-mutated' );
			$this->attempts->record_resolved_ref( $mutated->get_id(), self::COMMIT_B );
			$this->attempts->mark_mutation_started( $mutated->get_id() );
			$halted = $this->attempts->finish( $mutated->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) );
			$this->attempts->resolve_needs_attention( $halted->get_id(), $halted->get_correlation_id(), 7 );
		} elseif ( 'source_revision_drift' === $trigger ) {
			$source_revision = 3;
			$this->plugins->managed['fixture']->set_source( PackageSource::BRANCH, 3 );
		} elseif ( 'branch_drift' === $trigger ) {
			$branch = 'release-1';
			$this->plugins->managed['fixture']->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'release-1' ) );
		} else {
			$subdirectory = 'packages/example';
			$this->write_zip_fixture( array( 'repo-root/packages/example/example.php' => "<?php\n/*\nPlugin Name: Example\nVersion: 2.0.0\n*/\n" ) );
			$this->plugins->managed['fixture']->set_subdirectory( 'packages/example' );
		}
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$provider                                   = $this->archive_provider( $commit );
		$outcome                                    = $this->coordinator( $provider, executor: $executor )->execute_claimed( $this->running_webhook_update( $commit, 'delivery-reinstall-' . $trigger, $branch, $subdirectory, $source_revision ) );
		self::assertSame( array( DeploymentOutcome::CODE_DEPLOYED, 1, 1, 1 ), array( $outcome->get_code(), $provider->prepare_calls, count( $this->http_calls() ), $executor->calls ) );
	}

	#[TestWith( array( 'install-plugin' ) )]
	#[TestWith( array( 'Install-Plugin' ) )]
	public function test_admission_refuses_an_install_into_a_managed_folder_with_its_own_signal( string $folder ): void {
		$this->seed_management_row( $folder . '/install-plugin.php', 'R_install_plugin', 'owner/install-plugin', seed_token: false );
		$failure = self::assert_throws( DeploymentStorageFailure::class, fn () => $this->running_install( 'install-plugin' ), 'Admission must refuse install into managed folder.', DeploymentStorageFailure::inconsistent()->getMessage() );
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
			return array( $operation(), implode( "\n", $this->captured_log_lines() ) );
		} finally {
			$this->stop_log_capture();
		}
	}

	/** @return list<array{url: string, arguments: array<string, mixed>}> */
	private function http_calls(): array {
		return $GLOBALS['ran_booster_admitted_http_calls'] ?? array();
	}

	/** @return array<string, mixed> */
	private function attempt_row(): array {
		return $this->database->rows[0];
	}

	private function reset_attempt_rows(): void {
		$this->database->rows          = array();
		$this->database->activity_rows = array();
	}

	private function assert_prepare_fails( AdmittedBranchHostAdapter $adapter, string $expected_outcome, string $message ): BranchFailure {
		$failure = self::assert_throws( BranchFailure::class, static fn () => $adapter->acquire_archive(), $message );
		self::assertSame( $expected_outcome, $failure->outcome instanceof Outcome ? $failure->outcome->value : $failure->outcome, $message );
		return $failure;
	}

	private function assert_sentinel_absent_from_sinks( #[SensitiveParameter] string $sentinel, string $lines, mixed ...$extra ): void {
		$sinks = $lines . print_r( array( $this->database->rows, $this->database->activity_rows, $this->database->option_rows, $extra ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Collects every durable sink into one string for the leak assertion.
		self::assertStringNotContainsString( $sentinel, $sinks );
	}

	private function deploy( AdmittedBranchHostAdapter $adapter ): string {
		$outcome = ( new BranchDeploymentRunner( $this->last_executor, sys_get_temp_dir() . '/ran-booster-admitted-parity-maintenance', $adapter->target_directory( ... ) ) )->run( $adapter->target(), $adapter );
		return $outcome instanceof Outcome ? $outcome->value : $outcome;
	}

	private function attempt_repository( ?DateTimeImmutable $now = null, ?ActivityStore $activity = null ): DeploymentAttemptRepository {
		$clock = $now ?? new DateTimeImmutable( self::FIXED_NOW );
		return new DeploymentAttemptRepository( $this->database, 'wp_ran_booster_deployment_attempts', static fn (): DateTimeImmutable => $clock, fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ), $this->createStub( Database::class ), activity: $activity );
	}

	private function enable_activity( ?DateTimeImmutable $now = null ): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->attempts                          = $this->attempt_repository( $now, new ActivityStore( $this->database, 'wp_ran_booster_activity' ) );
	}

	/** @phpstan-impure */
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
		return new DeploymentCoordinator( $this->attempts, $this->plugins, $this->themes, new ProviderRegistry( array( $provider ) ), new WordPressWorkerWakeup( $this->attempts ), sys_get_temp_dir() . '/ran-booster-admitted-parity-maintenance', new WordPressUpdaterLock(), $notifier, $this->source_guard, $executor ?? new ParityCoreExecutor() );
	}

	private function adapter( DeploymentAttempt $attempt, ?RepositoryProvider $provider = null, ?WordPressCorePackageExecutor $executor = null ): AdmittedBranchHostAdapter {
		$this->last_executor = $executor ?? new ParityCoreExecutor();
		return new AdmittedBranchHostAdapter( $attempt, $this->attempts, $this->plugins, $this->themes, new ProviderRegistry( array( $provider ?? new ParityRepositoryProvider( null ) ) ), $this->source_guard, new WordPressUpdaterLock() );
	}

	private function update_adapter( ?RepositoryProvider $provider = null, ?WordPressCorePackageExecutor $executor = null, bool $with_fixture = false ): AdmittedBranchHostAdapter {
		if ( $with_fixture ) {
			$this->download_fixture( 'example' );
		}
		return $this->adapter( $this->running_update(), $provider, $executor );
	}

	private function execute_claimed_update( ?RepositoryProvider $provider = null, ?DeploymentFailureNotifier $notifier = null, ?WordPressCorePackageExecutor $executor = null, bool $with_fixture = true ): DeploymentOutcome {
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

	/**
	 * @param array<string, mixed>|object|null $headers
	 * @return array<string, mixed>
	 */
	private static function http_response( int $code, array|object|null $headers = null, ?string $body = null ): array {
		return array_filter( self::pairs( 'response', array( 'code' => $code ), 'headers', $headers, 'body', $body ), static fn ( mixed $v ): bool => null !== $v );
	}

	/** @return array<string, mixed> */
	private static function pairs( mixed ...$items ): array {
		$map   = array();
		$count = count( $items );
		for ( $i = 0; $i + 1 < $count; $i += 2 ) {
			$map[ (string) $items[ $i ] ] = $items[ $i + 1 ];
		}
		return $map;
	}

	/**
	 * @param string|list<string> ...$items
	 * @return array<string, list<string>>
	 */
	private static function list_pairs( string|array ...$items ): array {
		$map   = array();
		$count = count( $items );
		for ( $i = 0; $i + 1 < $count; $i += 2 ) {
			if ( is_string( $items[ $i ] ) && is_array( $items[ $i + 1 ] ) ) {
				$map[ $items[ $i ] ] = $items[ $i + 1 ];
			}
		}
		return $map;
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

	private function seed_management_row( string $identifier, string $provider_repository_id = 'R_example', string $repository = 'owner/example', string $branch = 'main', ?string $subdirectory = null, int $source_revision = 1, bool $seed_token = true ): void {
		if ( $seed_token ) {
			$this->database->management[ $identifier ] = self::ADOPTION_TOKEN;
		}
		$this->database->management_rows[ $identifier ] = self::pairs( 'provider', 'gh', 'provider_repository_id', $provider_repository_id, 'repository', $repository, 'branch', $branch, 'private', 0, 'credential_id', null, 'subdirectory', $subdirectory, 'deployment_policy', DeploymentPolicy::AUTOMATIC->value, 'source', PackageSource::BRANCH->value, 'source_revision', $source_revision );
	}

	/** @param array<string, mixed> $overrides */
	private function manual_update_command( array $overrides = array() ): PackageOperation {
		return PackageOperation::from_input( 'update-plugin', array_merge( self::pairs( 'file', 'example/example.php', 'repository', 'owner/example', 'expected_provider', 'gh', 'expected_provider_repository_id', 'R_example', 'expected_repository', 'owner/example', 'expected_branch', 'main', 'expected_credential_id', '', 'expected_subdirectory', '', 'expected_private', false, 'expected_package_slug', 'example', 'expected_deployment_policy', 'automatic', 'expected_source', PackageSource::BRANCH->value, 'expected_source_revision', '1', 'expected_adoption_token', self::ADOPTION_TOKEN ), $overrides ) );
	}

	private function manual_install_command( string $repo_id = 'repo-id', string $repository = 'owner/example', string $expected_identifier = 'example/Main.php', ?string $credential_id = null ): PackageOperation {
		$input = self::pairs( 'provider', 'gh', 'provider_repository_id', $repo_id, 'repository', $repository, 'branch', 'main', 'package_slug', 'example', 'expected_identifier', $expected_identifier );
		if ( null !== $credential_id ) {
			$input['credential_id'] = $credential_id;
		}
		return PackageOperation::from_input( 'install-plugin', $input );
	}

	private function seed_intact_plugin_file(): void {
		$dir = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example';
		$this->ensure_directory( $dir );
		$this->write_file( $dir . '/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\n*/\n" );
	}

	private function seed_prior_webhook_deploy( string $commit, string $delivery_id, bool $mark_mutation = false ): void {
		$prior = $this->running_webhook_update( $commit, $delivery_id );
		$this->attempts->record_resolved_ref( $prior->get_id(), $commit );
		if ( $mark_mutation ) {
			$this->attempts->mark_mutation_started( $prior->get_id() );
		}
		$this->attempts->finish( $prior->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
	}

	private function deployment_request( string $repository = 'owner/example', ?string $credential_id = null, bool $is_private = false, string $branch = 'main', string $slug = 'example', ?string $subdirectory = null, ?int $actor_user_id = 7, ?string $installed_identifier = null, ?string $adoption_token = null, ?string $expected_identifier = null, ?string $selected_commit = null ): DeploymentRequest {
		return new DeploymentRequest( $repository, $credential_id, $is_private, $branch, $slug, $subdirectory, DeploymentPolicy::AUTOMATIC, $actor_user_id, self::MAXIMUM_ARTIFACT_BYTES, $installed_identifier, $adoption_token, expected_identifier: $expected_identifier, selected_commit: $selected_commit );
	}

	/** @return array{operation: string, package_type: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest} */
	private function webhook_target( string $commit, DeploymentRequest $request, int $source_revision = 1 ): array {
		return array(
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => $commit,
			'package_source'          => PackageSource::BRANCH->value,
			'package_source_revision' => $source_revision,
			'request'                 => $request,
		);
	}

	private function running_theme_update(): DeploymentAttempt {
		$theme                 = self::build_theme( 'example', '1.0.0' );
		$this->themes->managed = $this->configure_managed( $theme, 'owner/example', 'R_example' );
		$this->seed_management_row( 'example' );
		return $this->attempts->admit_and_claim_manual( 'update', 'theme', 'gh', 'R_example', $this->deployment_request( installed_identifier: 'example', adoption_token: $theme->get_adoption_token() ), 'main', PackageSource::BRANCH->value, 1 );
	}

	private function running_update( ?string $selected_commit = null ): DeploymentAttempt {
		$identifier = (string) $this->plugins->managed['fixture']->get_identifier();
		$this->seed_management_row( $identifier );
		return $this->attempts->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_example', $this->deployment_request( installed_identifier: $identifier, adoption_token: self::ADOPTION_TOKEN, selected_commit: $selected_commit ), $selected_commit ?? 'main', PackageSource::BRANCH->value, 1 );
	}

	private function running_install( string $slug, ?string $expected_identifier = null, bool $is_private = false, ?string $credential_id = null ): DeploymentAttempt {
		return $this->attempts->admit_and_claim_manual( 'install', 'plugin', 'gh', 'R_install_plugin', $this->deployment_request( repository: 'owner/install-plugin', credential_id: $credential_id, is_private: $is_private, slug: $slug, expected_identifier: $expected_identifier ), 'main', PackageSource::BRANCH->value, 0 );
	}

	private function running_webhook_update( string $commit = self::COMMIT_B, string $delivery_id = 'delivery-parity-failure', string $branch = 'main', ?string $subdirectory = null, int $source_revision = 1 ): DeploymentAttempt {
		$identifier = (string) $this->plugins->managed['fixture']->get_identifier();
		$this->seed_management_row( $identifier, branch: $branch, subdirectory: $subdirectory, source_revision: $source_revision );
		$request = $this->deployment_request( branch: $branch, subdirectory: $subdirectory, actor_user_id: null, installed_identifier: $identifier, adoption_token: self::ADOPTION_TOKEN );
		$this->attempts->admit_webhook_batch( 'gh', $delivery_id, hash( 'sha256', $delivery_id ), array( $this->webhook_target( $commit, $request, $source_revision ) ) );
		return $this->attempts->claim_next() ?? throw new RuntimeException( 'Missing webhook attempt.' );
	}

	/** @param array<string, string> $entries */
	private function write_zip_fixture( array $entries ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-booster-parity-' );
		self::assertIsString( $path );
		$this->delete_file( $path );
		$zip = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		foreach ( $entries as $entry_path => $contents ) {
			$zip->addFromString( $entry_path, $contents );
		}
		$zip->close();
		$this->fixtures[]                                 = $path;
		$GLOBALS['ran_booster_admitted_download_fixture'] = $path;
		return $path;
	}

	private function download_fixture( string $slug ): string {
		return $this->write_zip_fixture( array( $slug . '/' . $slug . '.php' => "<?php\n/*\nPlugin Name: Example\nVersion: 2.0.0\n*/\n" ) );
	}

	private function plugin( string $identifier = 'example/example.php', string $version = '1.0.0', string $repository = 'owner/example' ): Plugin {
		return $this->configure_managed( Plugin::from_wp_array( $identifier, self::pairs( 'Name', 'Example', 'Version', $version ) ), $repository, 'R_example' );
	}

	/**
	 * @template T of Plugin|Theme
	 * @param T $package
	 * @return T
	 */
	private function configure_managed( Plugin|Theme $package, string $repository, string $repository_id ): Plugin|Theme {
		$package->set_adoption_token( 'gh:' . rawurlencode( $repository_id ) . ':11111111-1111-4111-8111-111111111111' );
		$package->set_repository( new ManagedRepository( 'gh', $repository, $repository_id, 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$package->set_source( PackageSource::BRANCH, 1 );
		return $package;
	}

	private function bind_wpdb( object $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Assigns the WordPress database double for isolated tests.
		$GLOBALS['wpdb'] = $database;
	}

	private function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O seeds isolated test fixtures.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
	}

	private function delete_file( string $path ): void {
		if ( is_link( $path ) || file_exists( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O removes isolated test fixtures.
			unlink( $path );
		}
	}

	private function ensure_directory( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O creates isolated test directories.
		if ( ! is_dir( $path ) && ! mkdir( $path, 0777, true ) && ! is_dir( $path ) ) {
			throw new RuntimeException( 'Unable to create parity test directory.' );
		}
	}

	private function remove_tree( string $path ): void {
		if ( '' === $path ) {
			return;
		}
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			$this->delete_file( $path );
			return;
		}
		$items = scandir( $path );
		if ( false !== $items ) {
			foreach ( $items as $item ) {
				if ( '.' !== $item && '..' !== $item ) {
					$this->remove_tree( $path . DIRECTORY_SEPARATOR . $item );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O cleans isolated test directories.
		rmdir( $path );
	}
}

/** @implements ArrayAccess<string, string> */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the only test that uses it.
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the only test that uses it.
final class ParityPluginRepository extends PluginRepository {
	/** @var array<string, Plugin> */
	public array $managed      = array();
	public ?Plugin $installed  = null;
	public int $adopt_calls    = 0;
	public int $folder_lookups = 0;
	public function __construct() {}
	public function all_deployment_plugins( ?PackageSource $source = null ): array {
		unset( $source );
		return $this->managed;
	}
	public function from_slug( string $slug ): Plugin {
		++$this->folder_lookups;
		return $this->installed ?? $this->find_managed( static fn ( Plugin $p ): bool => (string) $p->get_slug() === $slug );
	}
	public function booster_plugin_from_file( mixed $file ): Plugin {
		return $this->find_managed( static fn ( Plugin $p ): bool => (string) $p->get_identifier() === (string) $file );
	}
	public function installed_plugin_from_file( string $file ): Plugin {
		return null !== $this->installed && (string) $this->installed->get_identifier() === $file ? $this->installed : $this->find_managed( static fn ( Plugin $p ): bool => (string) $p->get_identifier() === $file );
	}
	public function adopt( Plugin $plugin ): PackageMutationResult {
		unset( $plugin );
		++$this->adopt_calls;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
	/** @param callable(Plugin): bool $predicate */
	private function find_managed( callable $predicate ): Plugin {
		foreach ( $this->managed as $plugin ) {
			if ( $predicate( $plugin ) ) {
				return $plugin;
			}
		}
		throw new RuntimeException( 'Missing plugin.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the only test that uses it.
final class ParityThemeRepository extends ThemeRepository {
	public ?Theme $managed         = null;
	public int $folder_lookups     = 0;
	public ?string $installed_case = null;
	public function __construct() {}
	public function from_slug( string $slug ): Theme {
		++$this->folder_lookups;
		return $this->managed ?? throw new RuntimeException( 'Missing theme: ' . $slug );
	}
	public function all_deployment_themes( ?PackageSource $source = null ): array {
		unset( $source );
		return null === $this->managed ? array() : array( 'fixture' => $this->managed );
	}
	public function booster_theme_from_stylesheet( mixed $stylesheet ): Theme {
		return $this->managed ?? throw new RuntimeException( 'Missing theme: ' . $stylesheet );
	}
	public function installed_theme_from_stylesheet( string $stylesheet ): Theme {
		if ( null === $this->managed || (string) $this->managed->get_identifier() !== $stylesheet ) {
			throw new RuntimeException( 'Missing theme: ' . $stylesheet );
		}
		return null === $this->installed_case ? $this->managed : AdmittedBranchHostAdapterParityTest::build_theme( $this->installed_case, $this->managed->get_version() );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the only test that uses it.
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the only test that uses it.
final class ParityRepositoryProvider implements RepositoryProvider {
	use SuppliesProviderDiagnostics;

	public int $prepare_calls                 = 0;
	public ?RuntimeException $prepare_failure = null;
	/** @var null|callable(): void */
	public $on_prepare                   = null;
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the only test that uses it.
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the only test that uses it.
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
