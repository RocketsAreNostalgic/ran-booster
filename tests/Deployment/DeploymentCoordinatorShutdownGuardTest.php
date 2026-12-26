<?php
/**
 * Behavioral and real-subprocess tests for DeploymentCoordinator's scoped shutdown guard and peak_memory_mb logging.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentFailureNotifier;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use WeakReference;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
require_once __DIR__ . '/DeploymentWorkerPhpFunctions.php';
require_once __DIR__ . '/WordPressWorkerWakeupCron.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/**
 * Verifies scoped shutdown settlement, guard disarming / reference release, closed fatal classification,
 * lifecycle peak_memory_mb logging, and real PHP register_shutdown_function() settlement in subprocesses.
 */
final class DeploymentCoordinatorShutdownGuardTest extends TestCase {

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private string $capture_dir;
	private TemporaryDebugCapture $capture;
	private int $entropy = 1;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_worker_doing_cron'] = true;
		WordPressWorkerWakeupCron::reset();

		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test assigns the database double required by WordPressUpdaterLock.
		$GLOBALS['wpdb'] = $this->database;
		$this->attempts  = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-18 00:00:00 UTC' ),
			fn ( int $length ): string => str_repeat( chr( $this->entropy++ ), $length ),
			$this->createStub( Database::class )
		);

		$this->capture_dir = sys_get_temp_dir() . '/ran-booster-shutdown-guard-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture directory.
		mkdir( $this->capture_dir, 0700, true );
		$this->capture = new TemporaryDebugCapture(
			$this->capture_dir . '/secrets.json',
			static fn (): int => strtotime( '2026-12-18T00:00:00Z' )
		);
		$this->capture->start();
		BoosterLogger::configure_capture( $this->capture );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		BoosterLogger::configure_capture( null );
		( new ReflectionProperty( DeploymentCoordinator::class, 'active_shutdown_guard' ) )->setValue( null, null );
		( new ReflectionProperty( DeploymentCoordinator::class, 'shutdown_memory_reserve' ) )->setValue( null, null );
		( new ReflectionProperty( ActivityStore::class, 'finishing' ) )->setValue( null, false );
		( new ReflectionProperty( ActivityStore::class, 'held' ) )->setValue( null, array() );
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['ran_booster_worker_doing_cron'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_activity_fired']
		);
		WordPressWorkerWakeupCron::reset();
		$this->remove_tree( $this->capture_dir );
	}

	/** @return iterable<string, array{bool}> */
	public static function disarm_paths(): iterable {
		yield 'normal domain failure return' => array( false );
		yield 'caught throwable settlement' => array( true );
	}

	#[DataProvider( 'disarm_paths' )]
	public function test_normal_return_and_caught_throwable_disarm_guard_release_references_and_log_peak_memory( bool $throw_in_runner ): void {
		$run = function () use ( $throw_in_runner ): array {
			$attempt = $this->running_attempt( 'alpha', 'delivery-alpha-' . ( $throw_in_runner ? 'throw' : 'return' ) );
			if ( $throw_in_runner ) {
				// Call 1 satisfies target(); call 2 inside read_target('pre_lock') escapes run_attempt() into settle_after_throw().
				$plugin  = $this->matching_plugin( 'alpha', 'gh:R_alpha:11111111-1111-4111-8111-111111111111' );
				$calls   = 0;
				$plugins = $this->createStub( PluginRepository::class );
				$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
					static function () use ( &$calls, $plugin ): Plugin {
						if ( $calls++ < 1 ) {
							return $plugin;
						}
						throw BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN, 'Durability uncertain.', new RuntimeException( 'runner-boom-secret', 7 ) );
					}
				);
				$coordinator = $this->coordinator( $plugins );
			} else {
				// Mismatched adoption token returns a clean terminal domain failure without hitting the provider.
				$this->database->management['alpha/alpha.php'] = 'gh:R_alpha:22222222-2222-4222-8222-222222222222';
				$coordinator                                   = $this->coordinator( $this->plugin_repo( 'gh:R_alpha:22222222-2222-4222-8222-222222222222' ) );
			}

			$outcome = $coordinator->execute_claimed( $attempt );

			return array(
				$outcome,
				$attempt->get_id(),
				WeakReference::create( $coordinator ),
				WeakReference::create( $attempt ),
			);
		};

		list( $outcome, $attempt_id, $coordinator_ref, $attempt_ref ) = $run();
		gc_collect_cycles();

		self::assertSame(
			$throw_in_runner ? DeploymentOutcome::CODE_WORKER_STOPPED : DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED,
			$outcome->get_code()
		);
		self::assertNull( ( new ReflectionProperty( DeploymentCoordinator::class, 'active_shutdown_guard' ) )->getValue() );
		self::assertNull( ( new ReflectionProperty( DeploymentCoordinator::class, 'shutdown_memory_reserve' ) )->getValue(), 'Disarming the guard must release the emergency memory reserve.' );
		self::assertNull( $coordinator_ref->get(), 'Disarming the guard must release the coordinator reference.' );
		self::assertNull( $attempt_ref->get(), 'Disarming the guard must release the attempt reference.' );

		$queries_before_shutdown = count( $this->database->queries );
		$entries_before_shutdown = count( $this->capture->snapshot()['entries'] );
		$this->invoke_shutdown( null );

		self::assertCount( $queries_before_shutdown, $this->database->queries, 'Disarmed shutdown must not reconcile or query storage.' );
		self::assertCount( $entries_before_shutdown, $this->capture->snapshot()['entries'], 'Disarmed shutdown must not emit fatal logs.' );

		$lines = $this->captured_lines();
		if ( $throw_in_runner ) {
			self::assertSame( 1, preg_match( '/\[ran-booster\] attempt reconciled as stopped \{[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
			self::assertSame( 0, substr_count( $lines, 'attempt finished' ), $lines );
			self::assertSame( 1, preg_match( '/\[ran-booster\] deployment execution threw \{[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
		} else {
			self::assertSame( 1, substr_count( $lines, 'attempt finished' ), $lines );
			self::assertSame( 1, preg_match( '/\[ran-booster\] attempt finished \{[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
		}
		self::assertSame( DeploymentState::FAILED, $this->attempts->find_exact( $attempt_id )?->get_state() );
	}

	/** @return iterable<string, array{bool, DeploymentState, string}> */
	public static function mutation_states(): iterable {
		yield 'pre-mutation settles as worker_stopped' => array( false, DeploymentState::FAILED, DeploymentOutcome::CODE_WORKER_STOPPED );
		yield 'post-mutation settles as deployment_interrupted' => array( true, DeploymentState::NEEDS_ATTENTION, DeploymentOutcome::CODE_INTERRUPTED );
	}

	#[DataProvider( 'mutation_states' )]
	public function test_armed_shutdown_settles_running_attempt_preserving_pre_and_post_mutation_safety(
		bool $mutation_started,
		DeploymentState $expected_state,
		string $expected_code
	): void {
		$attempt  = $this->running_attempt( 'alpha', 'delivery-alpha-1' );
		$followup = $this->queue_attempt( 'alpha', 'delivery-alpha-2' );
		if ( $mutation_started ) {
			$this->attempts->mark_mutation_started( $attempt->get_id() );
		}

		$notified = array();
		$notifier = $this->createMock( DeploymentFailureNotifier::class );
		$notifier->expects( self::once() )
			->method( 'notify' )
			->willReturnCallback(
				static function ( DeploymentAttempt $notified_attempt ) use ( &$notified ): void {
					$notified[] = $notified_attempt->get_state()->value;
				}
			);

		$coordinator = $this->coordinator( $this->plugin_repo( 'gh:R_alpha:11111111-1111-4111-8111-111111111111' ), $notifier );
		$this->arm_guard( $coordinator, $attempt, true );

		$this->invoke_shutdown(
			array(
				'type'    => E_ERROR,
				'message' => 'Allowed memory size of 134217728 bytes exhausted in /var/www/private-site/wp-content/plugins/secret.php token=ghp_123456789012345678901234567890123456',
				'file'    => '/var/www/private-site/wp-content/plugins/secret.php',
				'line'    => 99,
			)
		);

		self::assertNull( ( new ReflectionProperty( DeploymentCoordinator::class, 'active_shutdown_guard' ) )->getValue() );
		self::assertNull( ( new ReflectionProperty( DeploymentCoordinator::class, 'shutdown_memory_reserve' ) )->getValue(), 'Shutdown settlement must release the emergency memory reserve.' );

		$settled = $this->attempts->find_exact( $attempt->get_id() );
		self::assertNotNull( $settled );
		self::assertSame( $expected_state, $settled->get_state() );
		self::assertSame( $expected_code, $settled->get_outcome()?->get_code() );
		self::assertSame( array( $expected_state->value ), $notified );
		self::assertSame(
			$mutation_started ? DeploymentState::FAILED : DeploymentState::QUEUED,
			$this->attempts->find_exact( $followup->get_id() )?->get_state()
		);

		$lines = $this->captured_lines();
		self::assertStringContainsString( 'deployment execution terminated unexpectedly', $lines );
		self::assertStringContainsString( '"reason":"fatal_memory_exhausted"', $lines );
		self::assertSame( 1, preg_match( '/deployment execution terminated unexpectedly \{[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
		self::assertSame( 1, preg_match( '/attempt reconciled as stopped \{[^\n]*"outcome_code":"' . $expected_code . '"[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
		self::assertStringNotContainsString( 'attempt finished', $lines );
		self::assertStringNotContainsString( '/var/www/private-site', $lines );
		self::assertStringNotContainsString( 'ghp_1234567890', $lines );
		self::assertStringNotContainsString( 'Allowed memory size', $lines );
	}

	/**
	 * @return iterable<string, array{array{type: int, message: string, file: string, line: int}|null, string}>
	 */
	public static function fatal_exit_classifications(): iterable {
		$path = '/srv/private-tenant/wp-content/plugins/ran-booster/file.php';
		yield 'null error means abrupt exit' => array( null, 'abrupt_exit' );
		yield 'prior warning before exit means abrupt exit' => array(
			array(
				'type'    => E_WARNING,
				'message' => 'Harmless warning with /secret/path and ghp_secret123456789012345678901234',
				'file'    => $path,
				'line'    => 10,
			),
			'abrupt_exit',
		);
		yield 'memory exhausted fatal error' => array(
			array(
				'type'    => E_ERROR,
				'message' => 'Allowed memory size of 67108864 bytes exhausted (tried to allocate 4096 bytes)',
				'file'    => $path,
				'line'    => 20,
			),
			'fatal_memory_exhausted',
		);
		yield 'max execution time fatal error' => array(
			array(
				'type'    => E_ERROR,
				'message' => 'Maximum execution time of 30 seconds exceeded',
				'file'    => $path,
				'line'    => 30,
			),
			'fatal_time_exceeded',
		);
		yield 'generic fatal error' => array(
			array(
				'type'    => E_ERROR,
				'message' => 'Fatal error with secret-canary-text',
				'file'    => $path,
				'line'    => 40,
			),
			'fatal_error',
		);
		yield 'parse error' => array(
			array(
				'type'    => E_PARSE,
				'message' => 'syntax error, unexpected token in secret-canary-text',
				'file'    => $path,
				'line'    => 50,
			),
			'fatal_parse_error',
		);
		yield 'compile error' => array(
			array(
				'type'    => E_COMPILE_ERROR,
				'message' => 'Cannot declare class in secret-canary-text',
				'file'    => $path,
				'line'    => 60,
			),
			'fatal_compile_error',
		);
		yield 'core error' => array(
			array(
				'type'    => E_CORE_ERROR,
				'message' => 'Core startup failure secret-canary-text',
				'file'    => $path,
				'line'    => 70,
			),
			'fatal_core_error',
		);
		yield 'user error' => array(
			array(
				'type'    => E_USER_ERROR,
				'message' => 'User fatal secret-canary-text',
				'file'    => $path,
				'line'    => 80,
			),
			'fatal_user_error',
		);
		yield 'recoverable error' => array(
			array(
				'type'    => E_RECOVERABLE_ERROR,
				'message' => 'Recoverable fatal secret-canary-text',
				'file'    => $path,
				'line'    => 90,
			),
			'fatal_recoverable_error',
		);
	}

	/**
	 * @param array{type: int, message: string, file: string, line: int}|null $last_error
	 */
	#[DataProvider( 'fatal_exit_classifications' )]
	public function test_armed_shutdown_maps_error_get_last_to_closed_reason_without_leaking_paths_or_messages(
		?array $last_error,
		string $expected_reason
	): void {
		$attempt     = $this->running_attempt( 'alpha', 'delivery-alpha-class' );
		$coordinator = $this->coordinator( $this->plugin_repo( 'gh:R_alpha:11111111-1111-4111-8111-111111111111' ) );
		$this->arm_guard( $coordinator, $attempt, false );

		$this->invoke_shutdown( $last_error );

		$lines = $this->captured_lines();
		self::assertStringContainsString( '"reason":"' . $expected_reason . '"', $lines );
		self::assertStringNotContainsString( 'private-tenant', $lines );
		self::assertStringNotContainsString( 'secret-canary-text', $lines );
		self::assertStringNotContainsString( 'ghp_secret', $lines );
	}

	public function test_armed_shutdown_skips_already_terminal_attempt_and_swallows_storage_failures(): void {
		$already_done = $this->running_attempt( 'alpha', 'delivery-alpha-done' );
		$this->attempts->finish( $already_done->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
		$coordinator = $this->coordinator( $this->plugin_repo( 'gh:R_alpha:11111111-1111-4111-8111-111111111111' ) );

		$this->arm_guard( $coordinator, $already_done, false );
		$this->invoke_shutdown( null );

		self::assertSame( DeploymentState::SUCCEEDED, $this->attempts->find_exact( $already_done->get_id() )?->get_state() );
		self::assertSame( 1, substr_count( $this->captured_lines(), 'attempt finished' ) );
		self::assertStringNotContainsString( 'attempt reconciled as stopped', $this->captured_lines() );

		$unwritable                          = $this->running_attempt( 'beta', 'delivery-beta-fail' );
		$this->database->fail_query_contains = "SET state = 'failed'";
		$this->arm_guard( $coordinator, $unwritable, false );
		$this->invoke_shutdown( null );

		$lines = $this->captured_lines();
		self::assertStringContainsString( 'deployment attempt left running', $lines );
		self::assertSame( 1, preg_match( '/deployment attempt left running \{[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
		self::assertSame( DeploymentState::RUNNING, $this->attempts->find_exact( $unwritable->get_id() )?->get_state() );
	}

	public function test_armed_shutdown_inside_announce_after_flushes_activity_recorded_after_failure_notification(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->attempts                          = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-18 00:00:00 UTC' ),
			fn ( int $length ): string => str_repeat( chr( $this->entropy++ ), $length ),
			$this->createStub( Database::class ),
			activity: new ActivityStore( $this->database, 'wp_ran_booster_activity' )
		);

		$attempt = $this->running_attempt( 'alpha', 'delivery-alpha-announce' );
		$events  = array();
		$records = array();

		$notifier = $this->createMock( DeploymentFailureNotifier::class );
		$notifier->expects( self::once() )
			->method( 'notify' )
			->willReturnCallback(
				static function () use ( &$events ): void {
					$events[] = 'failure_notifier';
				}
			);

		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$events, &$records ): void {
			$events[]  = 'activity_recorded';
			$records[] = array(
				'subject_identity' => $record['subject_identity'] ?? null,
				'status'           => $record['status'] ?? null,
				'reason'           => $record['reason'] ?? null,
			);
		};

		$coordinator = $this->coordinator( $this->plugin_repo( 'gh:R_alpha:11111111-1111-4111-8111-111111111111' ), $notifier );

		// Capture state before returning from announce_after() so this proves shutdown itself flushed the held announcement.
		list( $observed_events, $observed_records, $observed_reserve ) = ActivityStore::announce_after(
			function () use ( $coordinator, $attempt, &$events, &$records ): array {
				$this->arm_guard( $coordinator, $attempt, true );
				self::assertIsString( ( new ReflectionProperty( DeploymentCoordinator::class, 'shutdown_memory_reserve' ) )->getValue() );
				$this->invoke_shutdown( null );

				return array(
					$events,
					$records,
					( new ReflectionProperty( DeploymentCoordinator::class, 'shutdown_memory_reserve' ) )->getValue(),
				);
			}
		);

		self::assertNull( $observed_reserve );
		self::assertSame( array( 'failure_notifier', 'activity_recorded' ), $observed_events );
		self::assertSame(
			array(
				array(
					'subject_identity' => 'alpha/alpha.php',
					'status'           => 'failed',
					'reason'           => DeploymentOutcome::CODE_WORKER_STOPPED,
				),
			),
			$observed_records
		);
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function subprocess_fatal_modes(): iterable {
		yield 'abrupt exit settles pre-mutation attempt as worker_stopped' => array(
			'exit',
			'failed',
			DeploymentOutcome::CODE_WORKER_STOPPED,
			'abrupt_exit',
		);
		yield 'incremental oom fatal error settles post-mutation attempt as deployment_interrupted' => array(
			'oom',
			'needs_attention',
			DeploymentOutcome::CODE_INTERRUPTED,
			'fatal_memory_exhausted',
		);
	}

	#[DataProvider( 'subprocess_fatal_modes' )]
	public function test_real_php_shutdown_function_settles_attempt_in_isolated_subprocess(
		string $mode,
		string $expected_state,
		string $expected_outcome,
		string $expected_reason
	): void {
		$work_dir    = sys_get_temp_dir() . '/ran-booster-shutdown-subproc-' . bin2hex( random_bytes( 8 ) );
		$script_path = $work_dir . '/trigger.php';
		$result_path = $work_dir . '/result.json';
		$repo_root   = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated subprocess fixture directory.
		mkdir( $work_dir, 0700, true );

		$script = <<<'PHP'
<?php
declare(strict_types=1);

$repo_root   = $argv[1];
$work_dir    = $argv[2];
$result_path = $argv[3];
$mode        = $argv[4];

require_once $repo_root . '/vendor/autoload.php';
require_once $repo_root . '/tests/Support/PackageSourceGateWordPressFunctions.php';
require_once $repo_root . '/tests/Deployment/AttemptRepositoryDatabase.php';
require_once $repo_root . '/tests/Deployment/DeploymentCoordinatorWordPressFunctions.php';
require_once $repo_root . '/tests/Deployment/DeploymentWorkerPhpFunctions.php';
require_once $repo_root . '/tests/Deployment/WordPressWorkerWakeupCron.php';
require_once $repo_root . '/tests/Activity/ActivityWordPressFunctions.php';
require_once $repo_root . '/tests/Support/WordPressTestStubs.php';

$GLOBALS['ran_booster_worker_doing_cron'] = true;
$GLOBALS['ran_booster_activity_options']  = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
$database                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
$GLOBALS['wpdb']                          = $database;
$announced                                = array();
$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$announced ): void {
	$announced[] = array(
		'subject_identity' => $record['subject_identity'] ?? null,
		'status'           => $record['status'] ?? null,
		'reason'           => $record['reason'] ?? null,
	);
};

$capture = new \RAN\Logging\TemporaryDebugCapture(
	$work_dir . '/secrets.json',
	static fn (): int => strtotime( '2026-12-18T00:00:00Z' )
);
$capture->start();
\RAN\Logging\BoosterLogger::configure_capture( $capture );

$db_lifecycle = new class() extends \RAN\Storage\Database {
	public function __construct() {}
	public function require_supported(): void {}
	public function require_ready(): void {}
	public function is_supported(): bool {
		return true;
	}
	public function is_ready(): bool {
		return true;
	}
};

$attempts = new \RAN\Deployment\DeploymentAttemptRepository(
	$database,
	'wp_ran_booster_deployment_attempts',
	static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-12-18 00:00:00 UTC' ),
	static fn ( int $length ): string => str_repeat( "\x01", $length ),
	$db_lifecycle,
	activity: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' )
);

$identifier                            = 'alpha/alpha.php';
$token                                 = 'gh:R_alpha:11111111-1111-4111-8111-111111111111';
$database->management[ $identifier ]   = $token;
$database->management_rows[ $identifier ] = array(
	'provider'               => 'gh',
	'provider_repository_id' => 'R_alpha',
	'repository'             => 'owner/alpha',
	'branch'                 => 'main',
	'private'                => 0,
	'credential_id'          => null,
	'subdirectory'           => null,
	'deployment_policy'      => \RAN\Deployment\DeploymentPolicy::AUTOMATIC->value,
	'source'                 => 'branch',
	'source_revision'        => 1,
);

$request = new \RAN\Deployment\DeploymentRequest(
	'owner/alpha',
	null,
	false,
	'main',
	'alpha',
	null,
	\RAN\Deployment\DeploymentPolicy::AUTOMATIC,
	1,
	null,
	$identifier,
	$token
);
$attempts->admit_webhook_batch(
	'gh',
	'delivery-subproc-' . $mode,
	hash( 'sha256', 'delivery-subproc-' . $mode ),
	array(
		array(
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'provider_repository_id'  => 'R_alpha',
			'requested_ref'           => 'main',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'request'                 => $request,
		),
	)
);
$claimed = $attempts->claim_next();
if ( null === $claimed ) {
	exit( 2 );
}
if ( 'oom' === $mode ) {
	$attempts->mark_mutation_started( $claimed->get_id() );
}

$plugins = new class( $database, $attempts, $capture, $result_path, $mode, $announced ) extends \RAN\Storage\PluginRepository {
	/** @var array<int, array<string, mixed>> */
	private array $announced_ref;
	public function __construct(
		private \RAN\Tests\Deployment\AttemptRepositoryDatabase $database,
		private \RAN\Deployment\DeploymentAttemptRepository $attempts,
		private \RAN\Logging\TemporaryDebugCapture $capture,
		private string $result_path,
		private string $mode,
		array &$announced
	) {
		$this->announced_ref =& $announced;
	}

	public function booster_plugin_from_file( $file ): \RAN\Plugin {
		unset( $file );
		// Registered AFTER DeploymentCoordinator armed its shutdown callback, so FIFO order runs this second.
		register_shutdown_function(
			function (): void {
				$row          = $this->database->rows[0] ?? array();
				$activity_row = $this->database->activity_rows[0] ?? array();
				$entries      = array_column( $this->capture->snapshot()['entries'], 'line' );
				file_put_contents(
					$this->result_path,
					json_encode(
						array(
							'state'          => $row['state'] ?? null,
							'outcome_code'   => $row['outcome_code'] ?? null,
							'activity_stage' => $activity_row['stage'] ?? null,
							'announced'      => $this->announced_ref,
							'lines'          => $entries,
						)
					)
				);
			}
		);

		if ( 'oom' === $this->mode ) {
			// Retain small incremental chunks until memory_limit is truly exhausted so shutdown relies on the freed reserve.
			$retained = array();
			while ( true ) {
				$retained[] = str_repeat( 'x', 16384 );
			}
		}
		exit( 0 );
	}
};

$coordinator = new \RAN\Deployment\DeploymentCoordinator(
	$attempts,
	$plugins,
	new class() extends \RAN\Storage\ThemeRepository {
		public function __construct() {}
	},
	new \RAN\RepositoryProvider\ProviderRegistry(),
	new \RAN\Deployment\WordPressWorkerWakeup( $attempts ),
	$work_dir . '/.maintenance',
	new \RAN\WordPress\WordPressUpdaterLock(),
	source_guard: new \RAN\Storage\RepositorySourceGuard( $database, $db_lifecycle )
);

$coordinator->execute_claimed( $claimed );
PHP;

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated subprocess fixture script.
			file_put_contents( $script_path, $script );

			$command = array(
				PHP_BINARY,
				'-d',
				'display_errors=stderr',
				'-d',
				'log_errors=0',
				'-d',
				'memory_limit=32M',
				$script_path,
				$repo_root,
				$work_dir,
				$result_path,
				$mode,
			);
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolated PHP subprocess proves real register_shutdown_function() settlement end-to-end.
			$process = proc_open(
				$command,
				array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
			self::assertIsResource( $process );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close proc_open pipe streams for isolated subprocess proof.
			fclose( $pipes[0] );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close proc_open pipe streams for isolated subprocess proof.
			fclose( $pipes[1] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close proc_open pipe streams for isolated subprocess proof.
			fclose( $pipes[2] );
			proc_close( $process );

			self::assertFileExists( $result_path, 'Subprocess shutdown observer must write settlement state. stdout=' . (string) $stdout . ' stderr=' . (string) $stderr );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads isolated subprocess result fixture.
			$decoded = json_decode( (string) file_get_contents( $result_path ), true, 8, JSON_THROW_ON_ERROR );
			self::assertIsArray( $decoded );
			self::assertSame( $expected_state, $decoded['state'] );
			self::assertSame( $expected_outcome, $decoded['outcome_code'] );
			if ( 'failed' === $expected_state ) {
				self::assertSame(
					array(
						array(
							'subject_identity' => 'alpha/alpha.php',
							'status'           => $expected_state,
							'reason'           => $expected_outcome,
						),
					),
					$decoded['announced'] ?? null
				);
			} else {
				self::assertSame( 'deployment.needs_attention', $decoded['activity_stage'] ?? null );
				self::assertSame( array(), $decoded['announced'] ?? null );
			}

			$lines = implode( "\n", is_array( $decoded['lines'] ) ? $decoded['lines'] : array() );
			self::assertStringContainsString( 'deployment execution terminated unexpectedly', $lines );
			self::assertStringContainsString( '"reason":"' . $expected_reason . '"', $lines );
			self::assertSame( 1, preg_match( '/deployment execution terminated unexpectedly \{[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
			self::assertSame( 1, preg_match( '/attempt reconciled as stopped \{[^\n]*"outcome_code":"' . $expected_outcome . '"[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
			self::assertStringNotContainsString( 'attempt finished', $lines );
			self::assertStringNotContainsString( $script_path, $lines );
			self::assertStringNotContainsString( 'Allowed memory size', $lines );
		} finally {
			$this->remove_tree( $work_dir );
		}
	}

	private function arm_guard( DeploymentCoordinator $coordinator, DeploymentAttempt $attempt, bool $unattended ): void {
		( new ReflectionMethod( DeploymentCoordinator::class, 'arm_shutdown_guard' ) )->invoke( $coordinator, $attempt, $unattended );
	}

	/** @param array{type: int, message: string, file: string, line: int}|null $last_error */
	private function invoke_shutdown( ?array $last_error ): void {
		( new ReflectionMethod( DeploymentCoordinator::class, 'handle_fatal_shutdown' ) )->invoke( null, $last_error );
	}

	private function captured_lines(): string {
		return implode( "\n", array_column( $this->capture->snapshot()['entries'], 'line' ) );
	}

	private function coordinator( PluginRepository $plugins, ?DeploymentFailureNotifier $notifier = null ): DeploymentCoordinator {
		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'get_provider_diagnostics' )->willReturn( $this->createStub( ProviderDiagnostics::class ) );

		return new DeploymentCoordinator(
			$this->attempts,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			new ProviderRegistry( array( $provider ) ),
			new WordPressWorkerWakeup( $this->attempts ),
			$this->capture_dir . '/.maintenance',
			new WordPressUpdaterLock(),
			$notifier,
			source_guard: new RepositorySourceGuard( $this->database, $this->createStub( Database::class ) )
		);
	}

	private function plugin_repo( string $adoption_token ): PluginRepository {
		$plugin = $this->createStub( Plugin::class );
		$plugin->method( 'get_adoption_token' )->willReturn( $adoption_token );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $plugin );

		return $plugins;
	}

	private function matching_plugin( string $slug, string $adoption_token ): Plugin {
		$plugin = Plugin::from_wp_array(
			$slug . '/' . $slug . '.php',
			array(
				'Name'        => ucfirst( $slug ),
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => $slug,
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => ucfirst( $slug ),
				'AuthorName'  => '',
			)
		);
		$plugin->set_repository( new \RAN\ManagedRepository( 'gh', 'owner/' . $slug, 'R_' . $slug, 'main' ) );
		$plugin->set_adoption_token( $adoption_token );
		$plugin->set_source( \RAN\PackageSource::BRANCH, 1 );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		return $plugin;
	}

	private function running_attempt( string $slug, string $delivery_id ): DeploymentAttempt {
		$queued  = $this->queue_attempt( $slug, $delivery_id );
		$claimed = $this->attempts->claim_next();
		self::assertNotNull( $claimed );
		self::assertSame( $queued->get_id(), $claimed->get_id() );

		return $claimed;
	}

	private function queue_attempt( string $slug, string $delivery_id ): DeploymentAttempt {
		$identifier                                = $slug . '/' . $slug . '.php';
		$token                                     = 'gh:R_' . $slug . ':11111111-1111-4111-8111-111111111111';
		$this->database->management[ $identifier ] = $token;

		$this->database->management_rows[ $identifier ] = array(
			'provider'               => 'gh',
			'provider_repository_id' => 'R_' . $slug,
			'repository'             => 'owner/' . $slug,
			'branch'                 => 'main',
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);
		$request                                        = new DeploymentRequest(
			'owner/' . $slug,
			null,
			false,
			'main',
			$slug,
			null,
			DeploymentPolicy::AUTOMATIC,
			1,
			null,
			$identifier,
			$token
		);

		return $this->attempts->admit_webhook_batch(
			'gh',
			$delivery_id,
			hash( 'sha256', $delivery_id ),
			array(
				array(
					'operation'               => 'update',
					'package_type'            => 'plugin',
					'provider_repository_id'  => 'R_' . $slug,
					'requested_ref'           => str_repeat( 'a', 40 ),
					'package_source'          => 'branch',
					'package_source_revision' => 1,
					'request'                 => $request,
				),
			)
		)[0];
	}

	private function remove_tree( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		foreach ( array_filter( (array) glob( $directory . '/*' ), 'is_string' ) as $path ) {
			if ( is_file( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated test fixture cleanup.
				unlink( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated test fixture cleanup.
		rmdir( $directory );
	}
}
