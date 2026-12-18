<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/DeploymentWorkerPhpFunctions.php';
require_once __DIR__ . '/WordPressWorkerWakeupCron.php';
require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\DeploymentWorker;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Deployment\DeploymentStorageFailure;
use RuntimeException;

/** Contract tests for bounded-budget WP-Cron deployment worker draining and wakeup gating. */
final class DeploymentWorkerTest extends TestCase {
	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private WorkerCoordinator $coordinator;
	private int $random_byte = 1;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_worker_doing_cron'] = true;
		WordPressWorkerWakeupCron::reset();
		$this->database    = new AttemptRepositoryDatabase();
		$this->attempts    = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-07-19 00:00:00 UTC' ),
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->createStub( \RAN\Storage\Database::class )
		);
		$this->coordinator = new WorkerCoordinator();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_worker_doing_cron'],
			$GLOBALS['ran_booster_wp_pusher_active_plugins']
		);
		WordPressWorkerWakeupCron::reset();
	}

	public function test_non_cron_invocation_does_not_claim_work(): void {
		$GLOBALS['ran_booster_worker_doing_cron'] = false;
		$this->admit( 'first' );

		self::assertSame( 'unavailable', $this->worker()->run_once()['status'] );
		self::assertSame( 0, $this->coordinator->calls );
		self::assertSame( 'queued', $this->database->rows[0]['state'] );
	}

	public function test_active_wp_pusher_does_not_claim_queued_work(): void {
		$this->admit( 'first' );
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );

		self::assertSame( 'unavailable', $this->worker()->run_once()['status'] );
		self::assertSame( 'queued', $this->database->rows[0]['state'] );
		self::assertSame( 0, $this->coordinator->calls );
	}

	public function test_one_cron_pass_drains_multiple_queued_attempts_within_budget_without_scheduling_wakeup(): void {
		$first  = $this->admit( 'first' );
		$second = $this->admit( 'second' );
		$third  = $this->admit( 'third' );

		$result = $this->worker_with_step_clock( 4.0, 15.0 )->run_once();

		self::assertSame( 'processed', $result['status'] );
		if ( ! array_key_exists( 'correlation_id', $result ) ) {
			self::fail( 'Expected correlation_id in the successful result.' );
		}
		self::assertSame( $third->get_correlation_id(), $result['correlation_id'] );
		self::assertSame( 'not_required', $result['runner_status'] );
		self::assertSame( array( $first->get_id(), $second->get_id(), $third->get_id() ), $this->coordinator->attempt_ids );
		self::assertSame( 'running', $this->database->rows[0]['state'] );
		self::assertSame( 'running', $this->database->rows[1]['state'] );
		self::assertSame( 'running', $this->database->rows[2]['state'] );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_cron_pass_stops_before_claiming_when_budget_is_reached_and_schedules_one_wakeup(): void {
		$first  = $this->admit( 'first' );
		$second = $this->admit( 'second' );
		$this->admit( 'third' );

		$result = $this->worker_with_step_clock( 8.0, 15.0 )->run_once();

		self::assertSame( 'processed', $result['status'] );
		if ( ! array_key_exists( 'correlation_id', $result ) ) {
			self::fail( 'Expected correlation_id in the successful result.' );
		}
		self::assertSame( $second->get_correlation_id(), $result['correlation_id'] );
		self::assertSame( 'scheduled', $result['runner_status'] );
		self::assertSame( array( $first->get_id(), $second->get_id() ), $this->coordinator->attempt_ids );
		self::assertSame( 'running', $this->database->rows[0]['state'] );
		self::assertSame( 'running', $this->database->rows[1]['state'] );
		self::assertSame( 'queued', $this->database->rows[2]['state'] );
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );
	}

	public function test_cron_pass_does_not_schedule_wakeup_when_budget_is_reached_with_empty_queue(): void {
		$first = $this->admit( 'first' );

		$result = $this->worker_with_step_clock( 20.0, 15.0 )->run_once();

		self::assertSame( 'processed', $result['status'] );
		if ( ! array_key_exists( 'correlation_id', $result ) ) {
			self::fail( 'Expected correlation_id in the successful result.' );
		}
		self::assertSame( $first->get_correlation_id(), $result['correlation_id'] );
		self::assertSame( 'not_required', $result['runner_status'] );
		self::assertSame( array( $first->get_id() ), $this->coordinator->attempt_ids );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_cron_worker_selects_manual_and_webhook_attempts_in_fifo_order(): void {
		$this->attempts->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_manual', $this->request( 'manual' ), 'main', 'branch', 1 );
		$this->database->rows[0]['state'] = DeploymentState::QUEUED->value;
		$manual_correlation               = $this->database->rows[0]['correlation_id'];
		$webhook                          = $this->admit( 'webhook' );

		$result = $this->worker()->run_once();

		self::assertSame( 'processed', $result['status'] );
		if ( ! array_key_exists( 'correlation_id', $result ) ) {
			self::fail( 'Expected correlation_id in the successful result.' );
		}
		self::assertSame( $webhook->get_correlation_id(), $result['correlation_id'] );
		self::assertSame( 'not_required', $result['runner_status'] );
		self::assertSame( array( 1, 2 ), $this->coordinator->attempt_ids );
		self::assertSame( 'manual', $this->database->rows[0]['source'] );
		self::assertSame( 'running', $this->database->rows[0]['state'] );
		self::assertSame( $manual_correlation, $this->database->rows[0]['correlation_id'] );
		self::assertSame( 'webhook', $this->database->rows[1]['source'] );
		self::assertSame( 'running', $this->database->rows[1]['state'] );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_empty_cron_pass_returns_without_scheduling(): void {
		self::assertSame(
			array(
				'status'        => 'empty',
				'runner_status' => 'not_required',
			),
			$this->worker()->run_once()
		);
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_a_previously_running_attempt_does_not_hide_the_next_queued_attempt(): void {
		$active                           = $this->admit( 'active' );
		$waiting                          = $this->admit( 'waiting' );
		$this->database->rows[0]['state'] = DeploymentState::RUNNING->value;

		$result = $this->worker()->run_once();

		self::assertSame( 'processed', $result['status'] );
		if ( ! array_key_exists( 'correlation_id', $result ) ) {
			self::fail( 'Expected correlation_id in the successful result.' );
		}
		self::assertSame( $waiting->get_correlation_id(), $result['correlation_id'] );
		self::assertSame( array( $waiting->get_id() ), $this->coordinator->attempt_ids );
		self::assertSame( 'running', $this->database->rows[0]['state'] );
		self::assertSame( 'running', $this->database->rows[1]['state'] );
	}

	public function test_unresolved_needs_attention_blocks_same_package_claim_and_cron_wakeup(): void {
		$first = $this->admit( 'alpha', 'delivery-alpha-1' );
		self::assertNotNull( $this->attempts->claim_next() );
		$this->attempts->finish( $first->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_MAINTENANCE_REMAINING ) );

		// New webhook delivery for the halted package is skipped at admission (not queued).
		self::assertSame(
			array(),
			$this->attempts->admit_webhook_batch(
				'gh',
				'delivery-alpha-2',
				hash( 'sha256', 'delivery-alpha-2' ),
				array(
					array(
						'operation'               => 'update',
						'package_type'            => 'plugin',
						'provider_repository_id'  => 'R_alpha',
						'requested_ref'           => 'main',
						'package_source'          => 'branch',
						'package_source_revision' => 1,
						'request'                 => $this->request( 'alpha' ),
					),
				)
			)
		);

		// Even if a pre-upgrade legacy queued row exists behind unresolved needs_attention, wakeup and claim stay fenced.
		$legacy                   = $this->database->rows[0];
		$legacy['id']             = 99;
		$legacy['correlation_id'] = str_repeat( 'e', 32 );
		$legacy['delivery_id']    = 'delivery-alpha-legacy';
		$legacy['state']          = DeploymentState::QUEUED->value;
		$legacy['outcome_code']   = null;
		$legacy['finished_at']    = null;
		$this->database->rows[]   = $legacy;

		$wakeup = new WordPressWorkerWakeup( $this->attempts );
		self::assertSame( 'not_required', $wakeup->request() );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
		self::assertSame(
			array(
				'status'        => 'empty',
				'runner_status' => 'not_required',
			),
			$this->worker()->run_once()
		);
		self::assertSame( 0, $this->coordinator->calls );
		self::assertSame( DeploymentState::QUEUED, $this->attempts->find_exact( 99 )?->get_state() );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_worker_serializes_rapid_same_package_webhooks_without_spin_scheduling(): void {
		$first  = $this->admit( 'alpha', 'delivery-alpha-1' );
		$second = $this->admit( 'alpha', 'delivery-alpha-2' );

		// While the first attempt remains running, cron must not spin-schedule and a second pass must not claim #2.
		$first_pass = $this->worker()->run_once();
		self::assertSame( 'processed', $first_pass['status'] );
		self::assertSame( 'not_required', $first_pass['runner_status'] );
		self::assertSame( array( $first->get_id() ), $this->coordinator->attempt_ids );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );

		$concurrent_pass = $this->worker()->run_once();
		self::assertSame( 'empty', $concurrent_pass['status'] );
		self::assertSame( 'not_required', $concurrent_pass['runner_status'] );
		self::assertSame( DeploymentState::QUEUED, $this->attempts->find_exact( $second->get_id() )?->get_state() );

		// Once #1 finishes cleanly, wakeup schedules #2 and the next worker pass claims it.
		$this->attempts->finish( $first->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
		self::assertSame( 'scheduled', ( new WordPressWorkerWakeup( $this->attempts ) )->request() );
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );

		$second_pass = $this->worker()->run_once();
		self::assertSame( 'processed', $second_pass['status'] );
		self::assertSame( 'not_required', $second_pass['runner_status'] );
		self::assertSame( array( $first->get_id(), $second->get_id() ), $this->coordinator->attempt_ids );
	}

	public function test_worker_processes_unblocked_package_without_scheduling_for_blocked_package(): void {
		$blocked_first  = $this->admit( 'blocked', 'delivery-blocked-1' );
		$blocked_queued = $this->admit( 'blocked', 'delivery-blocked-2' );
		$other          = $this->admit( 'other', 'delivery-other-1' );
		self::assertSame( $blocked_first->get_id(), $this->attempts->claim_next()?->get_id() );

		$result = $this->worker()->run_once();

		self::assertSame( 'processed', $result['status'] );
		self::assertSame( 'not_required', $result['runner_status'] );
		self::assertSame( array( $other->get_id() ), $this->coordinator->attempt_ids );
		self::assertSame( DeploymentState::QUEUED, $this->attempts->find_exact( $blocked_queued->get_id() )?->get_state() );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_activity_listeners_run_after_the_next_worker_wakeup(): void {
		$this->admit( 'first' );
		$this->admit( 'second' );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$connection                              = new \RAN\Tests\Activity\ActivityConnection();
		$connection->read_results                = array(
			array( $this->activity_row( str_repeat( 'a', 32 ), 'first' ) ),
		);
		$this->coordinator->stores_outcome       = static fn (): bool => ( new \RAN\Activity\ActivityStore( $connection ) )->complete( 1, 'succeeded', 'deployed' );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function (): never {
			throw new \DomainException( 'Listener failure after ' . count( WordPressWorkerWakeupCron::$events ) . ' wakeup.' );
		};
		try {
			$this->worker_with_step_clock( 20.0, 15.0 )->run_once();
			self::fail( 'The listener exception must reach the cron caller.' );
		} catch ( \DomainException $failure ) {
			self::assertSame( 'Listener failure after 1 wakeup.', $failure->getMessage() );
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_fired'] );
		}
	}

	public function test_multi_attempt_drain_announces_each_activity_outcome_in_order_after_the_loop(): void {
		$first                                   = $this->admit( 'first' );
		$second                                  = $this->admit( 'second' );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$connection                              = new \RAN\Tests\Activity\ActivityConnection();
		$connection->read_results                = array(
			array( $this->activity_row( $first->get_correlation_id(), 'first' ) ),
			array( $this->activity_row( $second->get_correlation_id(), 'second' ) ),
		);
		$announced                               = array();
		$announced_during_execution              = array();
		$this->coordinator->stores_outcome       = static function ( DeploymentAttempt $attempt ) use ( $connection, &$announced, &$announced_during_execution ): bool {
			$announced_during_execution[] = count( $announced );

			return ( new \RAN\Activity\ActivityStore( $connection ) )->complete( $attempt->get_id(), 'succeeded', 'deployed' );
		};
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$announced ): void {
			$announced[] = $record['subject_identity'];
		};
		try {
			$result = $this->worker_with_step_clock( 4.0, 15.0 )->run_once();
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_fired'] );
		}

		self::assertSame( 'processed', $result['status'] );
		self::assertSame( 'not_required', $result['runner_status'] );
		self::assertSame( array( $first->get_id(), $second->get_id() ), $this->coordinator->attempt_ids );
		self::assertSame( array( 0, 0 ), $announced_during_execution );
		self::assertSame( array( 'first', 'second' ), $announced );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_contention_schedules_single_wakeup_when_queued_work_remains(): void {
		$first = $this->admit( 'first' );
		$this->admit( 'second' );
		$this->coordinator->failure = DeploymentStorageFailure::contention(
			array(
				'id'             => $first->get_id(),
				'correlation_id' => $first->get_correlation_id(),
				'state'          => 'running',
				'package_type'   => 'plugin',
				'package_slug'   => 'first',
			)
		);

		$result = $this->worker()->run_once();

		self::assertSame(
			array(
				'status'         => 'contended',
				'runner_status'  => 'scheduled',
				'correlation_id' => $first->get_correlation_id(),
			),
			$result
		);
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );
	}

	public function test_contention_does_not_schedule_wakeup_when_no_unblocked_queued_work_remains(): void {
		$first                      = $this->admit( 'first' );
		$this->coordinator->failure = DeploymentStorageFailure::contention(
			array(
				'id'             => $first->get_id(),
				'correlation_id' => $first->get_correlation_id(),
				'state'          => 'running',
				'package_type'   => 'plugin',
				'package_slug'   => 'first',
			)
		);

		$result = $this->worker()->run_once();

		self::assertSame(
			array(
				'status'         => 'contended',
				'runner_status'  => 'not_required',
				'correlation_id' => $first->get_correlation_id(),
			),
			$result
		);
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	public function test_coordinator_throwable_leaves_the_running_attempt_protected(): void {
		$attempt                    = $this->admit( 'failure' );
		$this->coordinator->failure = new RuntimeException( 'sensitive execution failure' );

		$result = $this->worker()->run_once();

		self::assertSame( 'unavailable', $result['status'] );
		self::assertSame( DeploymentState::RUNNING, $this->attempts->find_exact( $attempt->get_id() )?->get_state() );
	}

	public function test_coordinator_throwable_is_logged_by_class_and_code_without_its_message(): void {
		$this->admit( 'failure' );
		$this->coordinator->failure = new RuntimeException( 'https://user:token@example.com/private /var/www/secret', 42 );

		$lines = $this->captured_log_lines();

		self::assertStringContainsString( 'deployment worker failed', $lines );
		self::assertStringContainsString( '"exception_class":"RuntimeException","exception_code":"42"', $lines );
		self::assertSame( 1, preg_match( '/deployment worker failed \{[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
		self::assertStringNotContainsString( 'token', $lines );
		self::assertStringNotContainsString( '/var/www', $lines );
	}

	public function test_storage_failure_is_logged_by_class_without_its_message(): void {
		$this->admit( 'failure' );
		$this->coordinator->failure = DeploymentStorageFailure::unavailable();

		$lines = $this->captured_log_lines();

		self::assertStringContainsString( 'deployment worker storage failure', $lines );
		self::assertStringContainsString( '"exception_class":"RAN\\\\Deployment\\\\DeploymentStorageFailure"', $lines );
		self::assertSame( 1, preg_match( '/deployment worker storage failure \{[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines ), $lines );
		self::assertStringNotContainsString( DeploymentStorageFailure::unavailable()->getMessage(), $lines );
	}

	private function captured_log_lines(): string {
		$directory = sys_get_temp_dir() . '/ran-booster-worker-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		mkdir( $directory, 0700 );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn(): int => strtotime( '2026-07-23T12:00:00Z' ) );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$this->worker()->run_once();
			return implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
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

	private function worker(): DeploymentWorker {
		return new DeploymentWorker( $this->attempts, $this->coordinator, new WordPressWorkerWakeup( $this->attempts ) );
	}

	private function worker_with_step_clock( float $step_seconds, float $budget_seconds ): DeploymentWorker {
		$now                           = 100.0;
		$this->coordinator->on_execute = static function () use ( &$now, $step_seconds ): void {
			$now += $step_seconds;
		};

		return new DeploymentWorker(
			$this->attempts,
			$this->coordinator,
			new WordPressWorkerWakeup( $this->attempts ),
			static function () use ( &$now ): float {
				return $now;
			},
			$budget_seconds
		);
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
			'completed_at'     => \RAN\Tests\Activity\ActivityConnection::WRITTEN,
			'facts'            => '[]',
			'provenance'       => 'core',
		);
	}

	private function admit( string $slug, ?string $delivery_id = null ): DeploymentAttempt {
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
		)[0];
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class WorkerCoordinator extends DeploymentCoordinator {

	public int $calls = 0;
	/** @var list<int> */
	public array $attempt_ids        = array();
	public ?\Throwable $failure      = null;
	public ?\Closure $stores_outcome = null;
	public ?\Closure $on_execute     = null;

	public function __construct() {
	}

	public function execute_claimed( DeploymentAttempt $attempt ): DeploymentOutcome {
		++$this->calls;
		$this->attempt_ids[] = $attempt->get_id();
		if ( null !== $this->on_execute ) {
			( $this->on_execute )( $attempt );
		}
		if ( null !== $this->stores_outcome ) {
			( $this->stores_outcome )( $attempt );
		}
		if ( null !== $this->failure ) {
			throw $this->failure;
		}

		return DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED );
	}
}
