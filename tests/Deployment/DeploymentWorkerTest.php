<?php
/**
 * Contract tests for bounded-budget WP-Cron deployment worker draining and wakeup gating.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/DeploymentWorkerPhpFunctions.php';
require_once __DIR__ . '/WordPressWorkerWakeupCron.php';
require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';

use Closure;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\DeploymentWorker;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Storage\Database;
use RAN\Tests\Activity\ActivityConnection;
use RuntimeException;
use Throwable;

final class DeploymentWorkerTest extends TestCase {
	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	/** @var list<int> */
	private array $executed_attempt_ids     = array();
	private ?Throwable $coordinator_failure = null;
	/** @var (Closure(DeploymentAttempt): void)|null */
	private ?Closure $on_execute = null;
	/** @var (Closure(DeploymentAttempt): mixed)|null */
	private ?Closure $stores_outcome = null;
	private int $random_byte         = 1;

	#[Before]
	protected function set_up(): void {
		$GLOBALS['ran_booster_worker_doing_cron'] = true;
		WordPressWorkerWakeupCron::reset();
		$this->database = new AttemptRepositoryDatabase();
		$this->attempts = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-07-19 00:00:00 UTC' ),
			fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ),
			$this->createStub( Database::class )
		);
	}

	#[After]
	protected function tear_down(): void {
		unset(
			$GLOBALS['ran_booster_worker_doing_cron'],
			$GLOBALS['ran_booster_wp_pusher_active_plugins'],
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_activity_fired']
		);
		WordPressWorkerWakeupCron::reset();
	}

	/** @return array<string, array{0: bool, 1: list<string>}> */
	public static function provide_unavailable_guards(): array {
		return array(
			'non_cron'         => array( false, array() ),
			'active_wp_pusher' => array( true, array( 'wppusher/wppusher.php' ) ),
		);
	}

	/** @param list<string> $active_plugins */
	#[DataProvider( 'provide_unavailable_guards' )]
	public function test_unavailable_guard_does_not_claim_queued_work( bool $doing_cron, array $active_plugins ): void {
		$this->admit( 'first' );
		$GLOBALS['ran_booster_worker_doing_cron']        = $doing_cron;
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = $active_plugins;

		self::assert_worker_result( $this->worker()->run_once(), 'unavailable' );
		self::assertSame( array(), $this->executed_attempt_ids );
		self::assertSame( 'queued', $this->database->rows[0]['state'] );
	}

	/** @return array<string, array{0: list<string>, 1: float, 2: int, 3: string, 4: list<string>, 5: int}> */
	public static function provide_budget_drain_cases(): array {
		return array(
			'within_budget_drains_all'        => array( array( 'first', 'second', 'third' ), 4.0, 3, 'not_required', array( 'running', 'running', 'running' ), 0 ),
			'budget_reached_schedules_wakeup' => array( array( 'first', 'second', 'third' ), 8.0, 2, 'scheduled', array( 'running', 'running', 'queued' ), 1 ),
			'budget_reached_with_empty_queue' => array( array( 'first' ), 20.0, 1, 'not_required', array( 'running' ), 0 ),
		);
	}

	/**
	 * @param list<string> $slugs
	 * @param list<string> $expected_states
	 */
	#[DataProvider( 'provide_budget_drain_cases' )]
	public function test_cron_pass_enforces_time_budget_and_wakeup_scheduling( array $slugs, float $step_seconds, int $expected_count, string $expected_runner_status, array $expected_states, int $expected_wakeups ): void {
		$admitted = array_map( fn ( string $slug ): DeploymentAttempt => $this->admit( $slug ), $slugs );

		$result = $this->worker_with_step_clock( $step_seconds, 15.0 )->run_once();

		self::assert_worker_result( $result, 'processed', $expected_runner_status, $admitted[ $expected_count - 1 ]->get_correlation_id() );
		self::assertSame(
			array_map( static fn ( DeploymentAttempt $attempt ): int => $attempt->get_id(), array_slice( $admitted, 0, $expected_count ) ),
			$this->executed_attempt_ids
		);
		self::assertSame( $expected_states, array_column( $this->database->rows, 'state' ) );
		self::assertCount( $expected_wakeups, WordPressWorkerWakeupCron::$events );
	}

	public function test_cron_worker_selects_manual_and_webhook_attempts_in_fifo_order(): void {
		$this->attempts->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_manual', $this->request( 'manual' ), 'main', 'branch', 1 );
		$this->database->rows[0]['state'] = DeploymentState::QUEUED->value;
		$manual_correlation               = $this->database->rows[0]['correlation_id'];
		$webhook                          = $this->admit( 'webhook' );

		self::assert_worker_result( $this->worker()->run_once(), 'processed', 'not_required', $webhook->get_correlation_id() );
		self::assertSame( array( 1, 2 ), $this->executed_attempt_ids );
		self::assertSame( array( 'manual', 'webhook' ), array_column( $this->database->rows, 'source' ) );
		self::assertSame( array( 'running', 'running' ), array_column( $this->database->rows, 'state' ) );
		self::assertSame( $manual_correlation, $this->database->rows[0]['correlation_id'] );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_empty_cron_pass_returns_without_scheduling(): void {
		self::assert_worker_result( $this->worker()->run_once(), 'empty' );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_a_previously_running_attempt_does_not_hide_the_next_queued_attempt(): void {
		$this->admit( 'active' );
		$waiting                          = $this->admit( 'waiting' );
		$this->database->rows[0]['state'] = DeploymentState::RUNNING->value;

		self::assert_worker_result( $this->worker()->run_once(), 'processed', 'not_required', $waiting->get_correlation_id() );
		self::assertSame( array( $waiting->get_id() ), $this->executed_attempt_ids );
		self::assertSame( array( 'running', 'running' ), array_column( $this->database->rows, 'state' ) );
	}

	public function test_unresolved_needs_attention_blocks_same_package_claim_and_cron_wakeup(): void {
		$first = $this->admit( 'alpha', 'delivery-alpha-1' );
		self::assertNotNull( $this->attempts->claim_next() );
		$this->attempts->finish( $first->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_MAINTENANCE_REMAINING ) );

		// New webhook delivery for the halted package is skipped at admission (not queued).
		self::assertSame( array(), $this->admit_batch( 'alpha', 'delivery-alpha-2' ) );

		// Even if a pre-upgrade legacy queued row exists behind unresolved needs_attention, wakeup and claim stay fenced.
		$this->database->rows[] = array_merge(
			$this->database->rows[0],
			array(
				'id'             => 99,
				'correlation_id' => str_repeat( 'e', 32 ),
				'delivery_id'    => 'delivery-alpha-legacy',
				'state'          => DeploymentState::QUEUED->value,
				'outcome_code'   => null,
				'finished_at'    => null,
			)
		);

		self::assertSame( 'not_required', ( new WordPressWorkerWakeup( $this->attempts ) )->request() );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
		self::assert_worker_result( $this->worker()->run_once(), 'empty' );
		self::assertSame( array(), $this->executed_attempt_ids );
		self::assertSame( DeploymentState::QUEUED, $this->attempts->find_exact( 99 )?->get_state() );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_worker_serializes_rapid_same_package_webhooks_without_spin_scheduling(): void {
		$first  = $this->admit( 'alpha', 'delivery-alpha-1' );
		$second = $this->admit( 'alpha', 'delivery-alpha-2' );

		// While the first attempt remains running, cron must not spin-schedule and a second pass must not claim #2.
		self::assert_worker_result( $this->worker()->run_once(), 'processed', 'not_required', $first->get_correlation_id() );
		self::assertSame( array( $first->get_id() ), $this->executed_attempt_ids );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );

		self::assert_worker_result( $this->worker()->run_once(), 'empty' );
		self::assertSame( DeploymentState::QUEUED, $this->attempts->find_exact( $second->get_id() )?->get_state() );

		// Once #1 finishes cleanly, wakeup schedules #2 and the next worker pass claims it.
		$this->attempts->finish( $first->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
		self::assertSame( 'scheduled', ( new WordPressWorkerWakeup( $this->attempts ) )->request() );
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );

		self::assert_worker_result( $this->worker()->run_once(), 'processed', 'not_required', $second->get_correlation_id() );
		self::assertSame( array( $first->get_id(), $second->get_id() ), $this->executed_attempt_ids );
	}

	public function test_worker_processes_unblocked_package_without_scheduling_for_blocked_package(): void {
		$blocked_first  = $this->admit( 'blocked', 'delivery-blocked-1' );
		$blocked_queued = $this->admit( 'blocked', 'delivery-blocked-2' );
		$other          = $this->admit( 'other', 'delivery-other-1' );
		self::assertSame( $blocked_first->get_id(), $this->attempts->claim_next()?->get_id() );

		self::assert_worker_result( $this->worker()->run_once(), 'processed', 'not_required', $other->get_correlation_id() );
		self::assertSame( array( $other->get_id() ), $this->executed_attempt_ids );
		self::assertSame( DeploymentState::QUEUED, $this->attempts->find_exact( $blocked_queued->get_id() )?->get_state() );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_activity_listeners_run_after_the_next_worker_wakeup(): void {
		$this->admit( 'first' );
		$this->admit( 'second' );
		$connection           = $this->configure_activity_store(
			array( $this->activity_row( str_repeat( 'a', 32 ), 'first' ) ),
			static function (): never {
				throw new DomainException( 'Listener failure after ' . count( WordPressWorkerWakeupCron::$events ) . ' wakeup.' );
			}
		);
		$this->stores_outcome = static fn (): bool => ( new ActivityStore( $connection ) )->complete( 1, 'succeeded', 'deployed' );

		try {
			$this->worker_with_step_clock( 20.0, 15.0 )->run_once();
			self::fail( 'The listener exception must reach the cron caller.' );
		} catch ( DomainException $failure ) {
			self::assertSame( 'Listener failure after 1 wakeup.', $failure->getMessage() );
		}
	}

	public function test_multi_attempt_drain_announces_each_activity_outcome_in_order_after_the_loop(): void {
		$first                      = $this->admit( 'first' );
		$second                     = $this->admit( 'second' );
		$announced                  = array();
		$announced_during_execution = array();
		$connection                 = $this->configure_activity_store(
			array(
				$this->activity_row( $first->get_correlation_id(), 'first' ),
				$this->activity_row( $second->get_correlation_id(), 'second' ),
			),
			static function ( array $record ) use ( &$announced ): void {
				$announced[] = $record['subject_identity'];
			}
		);
		$this->stores_outcome       = static function ( DeploymentAttempt $attempt ) use ( $connection, &$announced, &$announced_during_execution ): bool {
			$announced_during_execution[] = count( $announced );

			return ( new ActivityStore( $connection ) )->complete( $attempt->get_id(), 'succeeded', 'deployed' );
		};

		$result = $this->worker_with_step_clock( 4.0, 15.0 )->run_once();

		self::assert_worker_result( $result, 'processed', 'not_required', $second->get_correlation_id() );
		self::assertSame( array( $first->get_id(), $second->get_id() ), $this->executed_attempt_ids );
		self::assertSame( array( 0, 0 ), $announced_during_execution );
		self::assertSame( array( 'first', 'second' ), $announced );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	/** @return array<string, array{0: bool, 1: string, 2: int}> */
	public static function provide_contention_wakeup_cases(): array {
		return array(
			'queued_work_remains'    => array( true, 'scheduled', 1 ),
			'no_unblocked_work_left' => array( false, 'not_required', 0 ),
		);
	}

	#[DataProvider( 'provide_contention_wakeup_cases' )]
	public function test_contention_wakeup_depends_on_remaining_unblocked_work( bool $admit_second, string $expected_runner_status, int $expected_wakeups ): void {
		$first = $this->admit( 'first' );
		if ( $admit_second ) {
			$this->admit( 'second' );
		}
		$this->coordinator_failure = DeploymentStorageFailure::contention(
			array(
				'id'             => $first->get_id(),
				'correlation_id' => $first->get_correlation_id(),
				'state'          => 'running',
				'package_type'   => 'plugin',
				'package_slug'   => 'first',
			)
		);

		self::assert_worker_result( $this->worker()->run_once(), 'contended', $expected_runner_status, $first->get_correlation_id() );
		self::assertCount( $expected_wakeups, WordPressWorkerWakeupCron::$events );
	}

	public function test_coordinator_throwable_leaves_the_running_attempt_protected(): void {
		$attempt                   = $this->admit( 'failure' );
		$this->coordinator_failure = new RuntimeException( 'sensitive execution failure' );

		self::assert_worker_result( $this->worker()->run_once(), 'unavailable' );
		self::assertSame( DeploymentState::RUNNING, $this->attempts->find_exact( $attempt->get_id() )?->get_state() );
	}

	/** @return array<string, array{0: Throwable, 1: string, 2: string, 3: list<string>}> */
	public static function provide_redacted_failure_log_cases(): array {
		return array(
			'throwable'       => array(
				new RuntimeException( 'https://user:token@example.com/private /var/www/secret', 42 ),
				'deployment worker failed',
				'"exception_class":"RuntimeException","exception_code":"42"',
				array( 'token', '/var/www' ),
			),
			'storage_failure' => array(
				DeploymentStorageFailure::unavailable(),
				'deployment worker storage failure',
				'"exception_class":"RAN\\\\Deployment\\\\DeploymentStorageFailure"',
				array( DeploymentStorageFailure::unavailable()->getMessage() ),
			),
		);
	}

	/** @param list<string> $forbidden */
	#[DataProvider( 'provide_redacted_failure_log_cases' )]
	public function test_failures_are_logged_by_class_without_leaking_messages( Throwable $failure, string $expected_message, string $expected_fragment, array $forbidden ): void {
		$this->admit( 'failure' );
		$this->coordinator_failure = $failure;

		$lines = $this->captured_log_lines();

		self::assertStringContainsString( $expected_message, $lines );
		self::assertStringContainsString( $expected_fragment, $lines );
		self::assertSame( 1, preg_match( '/' . preg_quote( $expected_message, '/' ) . ' \{[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
		foreach ( $forbidden as $substring ) {
			self::assertStringNotContainsString( $substring, $lines );
		}
	}

	/** @param array{status: string, runner_status: string, correlation_id?: string} $result */
	private static function assert_worker_result( array $result, string $status, string $runner_status = 'not_required', ?string $correlation_id = null ): void {
		$expected = array(
			'status'        => $status,
			'runner_status' => $runner_status,
		);
		if ( null !== $correlation_id ) {
			$expected['correlation_id'] = $correlation_id;
		}
		self::assertSame( $expected, $result );
	}

	private function captured_log_lines(): string {
		$directory = sys_get_temp_dir() . '/ran-booster-worker-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		mkdir( $directory, 0700 );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => strtotime( '2026-07-23T12:00:00Z' ) );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$this->worker()->run_once();

			return implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
		} finally {
			BoosterLogger::configure_capture( null );
			if ( ! is_link( $directory ) && is_dir( $directory ) ) {
				$entries = scandir( $directory );
				foreach ( is_array( $entries ) ? array_diff( $entries, array( '.', '..' ) ) : array() as $entry ) {
					$path = $directory . '/' . $entry;
					if ( is_link( $path ) || is_file( $path ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
						unlink( $path );
					}
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				rmdir( $directory );
			}
		}
	}

	private function worker(): DeploymentWorker {
		return new DeploymentWorker( $this->attempts, $this->coordinator(), new WordPressWorkerWakeup( $this->attempts ) );
	}

	private function worker_with_step_clock( float $step_seconds, float $budget_seconds ): DeploymentWorker {
		$now              = 100.0;
		$this->on_execute = static function () use ( &$now, $step_seconds ): void {
			$now += $step_seconds;
		};

		return new DeploymentWorker(
			$this->attempts,
			$this->coordinator(),
			new WordPressWorkerWakeup( $this->attempts ),
			static function () use ( &$now ): float {
				return $now;
			},
			$budget_seconds
		);
	}

	private function coordinator(): DeploymentCoordinator {
		$handler = fn ( DeploymentAttempt $attempt ): DeploymentOutcome => $this->execute_claimed( $attempt );

		return new class( $handler ) extends DeploymentCoordinator {
			/** @param Closure(DeploymentAttempt): DeploymentOutcome $handler */
			public function __construct( private readonly Closure $handler ) {
			}

			public function execute_claimed( DeploymentAttempt $attempt ): DeploymentOutcome {
				return ( $this->handler )( $attempt );
			}
		};
	}

	private function execute_claimed( DeploymentAttempt $attempt ): DeploymentOutcome {
		$this->executed_attempt_ids[] = $attempt->get_id();
		if ( null !== $this->on_execute ) {
			( $this->on_execute )( $attempt );
		}
		if ( null !== $this->stores_outcome ) {
			( $this->stores_outcome )( $attempt );
		}
		if ( null !== $this->coordinator_failure ) {
			throw $this->coordinator_failure;
		}

		return DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED );
	}

	/** @param list<object> $rows */
	private function configure_activity_store( array $rows, Closure $listener ): ActivityConnection {
		$GLOBALS['ran_booster_activity_options']                                    = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = $listener;

		$connection               = new ActivityConnection();
		$connection->read_results = array_map( static fn ( object $row ): array => array( $row ), $rows );

		return $connection;
	}

	private function activity_row( string $correlation, string $slug ): object {
		return (object) array(
			'correlation'      => $correlation,
			'operation'        => 'update',
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => $slug,
			'status'           => 'succeeded',
			'stage'            => '',
			'reason'           => 'deployed',
			'actor'            => '0',
			'started_at'       => '2026-07-19 00:00:00',
			'completed_at'     => ActivityConnection::WRITTEN,
			'facts'            => '[]',
			'provenance'       => 'core',
		);
	}

	private function admit( string $slug, ?string $delivery_id = null ): DeploymentAttempt {
		return $this->admit_batch( $slug, $delivery_id )[0];
	}

	/** @return list<DeploymentAttempt> */
	private function admit_batch( string $slug, ?string $delivery_id = null ): array {
		$delivery = $delivery_id ?? 'delivery-' . $slug;

		return $this->attempts->admit_webhook_batch(
			'gh',
			$delivery,
			hash( 'sha256', $delivery ),
			array(
				array(
					'operation'               => 'update',
					'package_type'            => 'plugin',
					'provider_repository_id'  => 'R_' . $slug,
					'requested_ref'           => 'main',
					'package_source'          => 'branch',
					'package_source_revision' => 1,
					'request'                 => $this->request( $slug ),
				),
			)
		);
	}

	private function request( string $slug ): DeploymentRequest {
		$token                                    = 'gh:R_' . $slug . ':11111111-1111-4111-8111-111111111111';
		$this->database->management[ $slug ]      = $token;
		$this->database->management_rows[ $slug ] = array(
			'provider'               => 'gh',
			'provider_repository_id' => 'R_' . $slug,
			'repository'             => 'org/' . $slug,
			'branch'                 => 'main',
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);

		return new DeploymentRequest( 'org/' . $slug, null, false, 'main', $slug, null, DeploymentPolicy::AUTOMATIC, 1, null, $slug, $token );
	}
}
