<?php
/**
 * Unit tests for deployment-attempt persistence, transactional locking, and retention fences.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use ArrayObject;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\RepositoryProvider\ProviderBoundWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\Storage\Database;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Storage\StorageTestWpdb;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\InMemoryWpdb;
use RuntimeException;
use Throwable;
use wpdb;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contract, transaction, and hard-stop fence tests for deployment-attempt persistence. */
final class DeploymentAttemptRepositoryTest extends TestCase {
	use AssertsExceptions;
	use CapturesBoosterLog;

	private const string ATTEMPTS_TABLE = 'wp_ran_booster_deployment_attempts';
	private const string ACTIVITY_TABLE = 'wp_ran_booster_activity';
	private const string DEFAULT_TIME   = '2026-07-19 00:00:00 UTC';
	private const string FIXED_UUID     = '11111111-1111-4111-8111-111111111111';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $repository;
	private Database $database_lifecycle;
	private int $random_byte = 1;

	#[Before]
	protected function set_up(): void {
		$this->database                               = new AttemptRepositoryDatabase();
		$this->database_lifecycle                     = $this->createStub( Database::class );
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_listeners'] );
		$this->repository = $this->repository_with_maximum( 200 );
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_attempt_cache_deletes'] );
	}

	#[TestWith( array( 'deployed', null, 'succeeded' ), 'success' )]
	#[TestWith( array( 'interrupted', null, 'needs_attention' ), 'needs attention' )]
	#[TestWith( array( 'deployed', 'fail', 'succeeded' ), 'failed commit' )]
	#[TestWith( array( 'deployed', 'reconnect', 'succeeded' ), 'COMMIT on a reconnected session' )]
	public function test_a_deployment_outcome_is_announced_only_after_its_verified_commit( string $code, ?string $commit_failure, string $status ): void {
		$this->use_activity_repository( $this->activity_reading_connection(), '2026-11-27 00:00:00 UTC' );
		$heard = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = function ( array $record ) use ( &$heard ): void {
			$heard[] = array( $record['subject_identity'], $record['status'], $record['reason'], $this->database->in_transaction() );
		};
		$running                     = $this->manual( 'example' );
		$this->database->fail_commit = 'fail' === $commit_failure;
		if ( 'reconnect' === $commit_failure ) {
			$this->reconnect_on_query( 'COMMIT' );
		}
		if ( null !== $commit_failure ) {
			self::assert_storage_failure( fn () => $this->finish_attempt( $running->get_id(), $code ) );
			self::assertSame( array(), $heard );
			// Retrying after an unconfirmed commit announces the outcome once, never the earlier write.
			$this->database->fail_commit = false;
		}
		$this->finish_attempt( $running->get_id(), $code );
		self::assertSame( array( array( 'example', $status, $code, false ) ), $heard );
	}

	/** @param list<string> $expected_events */
	#[TestWith( array( 'before_rollback', array( 'listener c', 'caller', 'storage failure', 'listener d', 'caller' ) ), 'rollback with queued listener' )]
	#[TestWith( array( 'inside_announce_after', array( 'storage failure', 'listener c', 'caller' ) ), 'failed commit inside announce_after' )]
	public function test_rolled_back_or_failed_commits_preserve_storage_failure_and_held_activity_order( string $mode, array $expected_events ): void {
		$this->use_activity_repository( $this->activity_reading_connection(), '2026-11-27 00:00:00 UTC' );
		$running             = $this->manual( 'example' );
		$other               = new ActivityConnection();
		$other->read_results = 'before_rollback' === $mode
			? array( array(), array(), array( self::activity_release_check_row( str_repeat( 'c', 32 ) ) ), array( self::activity_release_check_row( str_repeat( 'd', 32 ) ) ) )
			: array( array( self::activity_release_check_row( str_repeat( 'c', 32 ) ) ) );
		/** @var ArrayObject<int, string> $events */
		$events = new ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $events ): void {
			$events->append( 'listener ' . $record['correlation'][0] );
			throw new DomainException( 'Listener failure.' );
		};
		$store = new ActivityStore( $other, self::ACTIVITY_TABLE );
		if ( 'before_rollback' === $mode ) {
			// Two outcomes of another operation; the first listener's exception leaves the second queued.
			foreach ( array( 'c', 'd' ) as $char ) {
				self::assertTrue( $store->complete_by_correlation( str_repeat( $char, 32 ), 'succeeded', 'no_candidates' ) );
			}
			self::assert_throws_exact( DomainException::class, static fn () => $store->settle_transaction( true ) );
			$events->append( 'caller' );
		}
		$this->database->fail_commit = true;
		$action                      = 'before_rollback' === $mode
			? fn () => $this->finish_attempt( $running->get_id(), 'deployed' )
			: fn () => ActivityStore::announce_after(
				function () use ( $store, $running ): void {
					self::assertTrue( $store->complete( 1, 'succeeded', 'no_candidates' ) );
					$this->finish_attempt( $running->get_id(), 'deployed' );
				}
			);
		// The storage failure itself, after its ROLLBACK ran, with no queued listener run in between.
		self::assertNull( self::assert_storage_failure( $action )->getPrevious() );
		$this->assert_last_query_is_rollback();
		$events->append( 'storage failure' );
		// The still-queued outcome fires at Booster's next announcement; the rolled-back one never does.
		self::assert_throws_exact( DomainException::class, static fn () => ActivityStore::announce_held() );
		$events->append( 'caller' );
		self::assertSame( $expected_events, $events->getArrayCopy() );
	}

	#[TestWith( array( true ), 'unmatched push' )]
	#[TestWith( array( false ), 'rejected delivery' )]
	public function test_activity_journal_debounces_webhook_events_once_per_key_and_hour( bool $unmatched ): void {
		$this->enable_activity_schema();
		$connection = new ActivityConnection();
		$journal    = $this->new_repository( activity: new ActivityStore( $connection, self::ACTIVITY_TABLE ) )->activity_journal();
		$record     = $unmatched
			? static fn ( string $reason ) => $journal->record_unmatched_push( 'gh', 'owner/example', 'R_example', $reason )
			: static fn ( string $reason ) => $journal->record_rejected_delivery( 'gh', $reason );
		$reasons    = $unmatched ? DeploymentCoordinator::UNMATCHED_REASONS : DeploymentCoordinator::REJECTED_DELIVERY_REASONS;
		$expected   = $unmatched ? array( 'repository', 'owner/example', null, null, 'webhook.push' ) : array( 'provider', 'gh', null, null, 'webhook.delivery' );
		$status     = $unmatched ? 'skipped' : 'rejected';
		$prefix     = $unmatched ? 'webhook.unmatched.' : 'webhook.rejected.';
		$keys       = array();

		foreach ( $reasons as $reason ) {
			$record( $reason );
			$row      = $connection->inserted[ count( $connection->inserted ) - 1 ];
			$complete = $connection->prepared[ count( $connection->prepared ) - 1 ];
			self::assertSame( $expected, array( $row['subject_type'], $row['subject_identity'], $row['adoption_token'], $row['purpose'], $row['operation'] ), $reason );
			self::assertStringContainsString( 'SET status = %s, reason = %s', $complete['sql'], $reason );
			self::assertSame( array( $status, $prefix . $reason ), array_slice( $complete['args'], 0, 2 ), $reason );
			$keys[ $reason ] = $row['context_key'];
		}
		$recorded = count( $reasons );
		self::assertCount( $recorded, $connection->inserted );
		if ( $unmatched ) {
			self::assertCount( $recorded, array_unique( $keys ) );
		}

		// A repeat in the same hour hits the read-only debounce check and executes zero SQL writes.
		$repeat_reason            = $unmatched ? 'branch_mismatch' : 'secret_invalid';
		$hours                    = array( gmdate( 'YmdH' ) );
		$queries_before           = count( $connection->queries );
		$connection->read_results = array(
			array(
				(object) array(
					'status'     => $status,
					'reason'     => $prefix . $repeat_reason,
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
				),
			),
		);
		$record( $repeat_reason );
		if ( $unmatched ) {
			$hours[]       = gmdate( 'YmdH' );
			$debounce_read = $connection->prepared[ count( $connection->prepared ) - 1 ];
			self::assertStringContainsString( 'WHERE context_key = %s ORDER BY id DESC LIMIT 1', $debounce_read['sql'] );
			self::assertContains( $debounce_read['args'][0], array_map( static fn ( string $hour ): string => hash( 'sha256', "repository\0owner/example\0\0" . hash( 'sha256', "R_example\0branch_mismatch\0" . $hour ) ), $hours ) );
		}
		self::assertCount( $recorded, $connection->inserted );
		self::assertSame( array( $connection->queries[ $queries_before ] ), array_slice( $connection->queries, $queries_before ) );
		self::assertStringStartsWith( 'SELECT status,reason,started_at FROM', $connection->queries[ $queries_before ] );

		foreach ( $unmatched ? array( 'not_a_reason' ) : array( 'signature_mismatch', 'signature_missing', 'signature_malformed', 'scope_mismatch', 'profiles_missing' ) as $reason ) {
			$record( $reason );
		}
		self::assertCount( $recorded, $connection->inserted );
	}

	public function test_repeat_degraded_store_hits_execute_zero_sql_writes_against_in_memory_activity_store(): void {
		$this->enable_activity_schema();
		$inner                              = new InMemoryActivityConnection();
		$inserts                            = array();
		$write_counting                     = new InMemoryWpdb();
		$write_counting->handle_prepare     = static fn ( string $q, array $args ): string => $inner->prepare( $q, ...$args );
		$write_counting->handle_get_results = static fn ( string $q ): mixed => $inner->get_results( $q );
		$write_counting->handle_insert      = static function ( string $table, array $data ) use ( $inner, &$inserts ): int|false {
			$inserts[] = $table;
			return $inner->insert( $table, $data );
		};
		$write_counting->handle_query       = static function ( string $q ) use ( $inner, $write_counting ): int|false {
			$write_counting->queries[] = $q;
			return $inner->query( $q );
		};
		$journal                            = $this->new_repository( activity: new ActivityStore( $write_counting, self::ACTIVITY_TABLE ) )->activity_journal();

		$expected_rows = 0;
		foreach ( DeploymentCoordinator::REJECTED_DELIVERY_REASONS as $reason ) {
			$journal->record_rejected_delivery( 'gh', $reason );
			++$expected_rows;
			self::assertCount( $expected_rows, $inner->rows, $reason );
			self::assertCount( $expected_rows, $inserts, $reason );
			$queries_after_first = count( $write_counting->queries );

			// Repeat degraded-store hits in the same hour perform zero SQL writes.
			$journal->record_rejected_delivery( 'gh', $reason );
			$journal->record_rejected_delivery( 'gh', $reason );
			self::assertCount( $expected_rows, $inner->rows, $reason );
			self::assertCount( $expected_rows, $inserts, 'Repeat degraded-store hit must not INSERT: ' . $reason );
			self::assertCount( $queries_after_first, $write_counting->queries, 'Repeat degraded-store hit must not UPDATE or DELETE: ' . $reason );
		}

		// Unreadable Activity history also fails closed with zero SQL writes.
		$inserts_before    = count( $inserts );
		$queries_before    = count( $write_counting->queries );
		$inner->fail_reads = true;
		$journal->record_rejected_delivery( 'bb', 'secret_store_unavailable' );
		self::assertCount( $inserts_before, $inserts );
		self::assertCount( $queries_before, $write_counting->queries );
	}

	public function test_undeclared_connection_is_rejected_after_lifecycle_readiness(): void {
		$lifecycle = $this->createMock( Database::class );
		$lifecycle->expects( self::once() )->method( 'require_ready' );
		$database   = new class( $this->database ) {
			public string $last_error = '';
			public function __construct( private AttemptRepositoryDatabase $database ) {}
			/** @param array<array-key, mixed> $arguments */
			public function __call( string $method, array $arguments ): mixed {
				return $this->database->{$method}( ...$arguments );
			}
		};
		$repository = $this->new_repository( $database, 'wp_attempts', database_lifecycle: $lifecycle );
		$this->expectException( DeploymentStorageFailure::class );
		$repository->find_exact( 1 );
	}

	public function test_default_entropy_produces_the_required_correlation_identity(): void {
		$this->repository = $this->new_repository( clock: self::fixed_clock() );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{32}$/D', $this->manual( 'example' )->get_correlation_id() );
	}

	public function test_missing_activity_storage_rolls_back_deployment_admission(): void {
		$GLOBALS['ran_booster_activity_options'] = array();
		$this->repository                        = $this->new_repository( clock: self::fixed_clock(), random_bytes: $this->deterministic_random_bytes(), activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE ) );
		self::assert_storage_failure( fn () => $this->manual( 'example' ) );
		self::assertSame( array(), $this->database->rows );
		self::assertContains( 'ROLLBACK', $this->database->queries );
	}

	public function test_read_error_is_observed_after_the_query_even_when_rows_are_returned(): void {
		$database                     = new InMemoryWpdb();
		$database->last_error         = 'stale';
		$database->handle_prepare     = static fn ( string $query, array $args ): string => $query . count( $args );
		$database->handle_get_results = static function ( string $query ) use ( $database ): array {
			self::assertSame( '', $database->last_error );
			$database->last_error = 'query-error-' . $query;
			return array();
		};

		$this->expectException( DeploymentStorageFailure::class );
		$this->new_repository( $database, 'wp_attempts' )->find_exact( 1 );
	}

	public function test_manual_admission_and_claim_are_one_atomic_transaction(): void {
		$attempt = $this->manual( 'example' );

		self::assertSame( DeploymentState::RUNNING, $attempt->get_state() );
		self::assertSame( 'example', $attempt->get_request()->package_slug );
		self::assertCount( 1, $this->database->rows );
		self::assertSame( $attempt->get_request()->to_json(), $this->database->rows[0]['request_json'] );
		self::assertSame( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $this->database->queries[1] );
		self::assertSame( 'START TRANSACTION', $this->database->queries[2] );
		$this->assert_commit_checked();
		self::assertSame( 'running', $this->database->rows[0]['state'] );
		self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		// The locked management scan, active-attempt read and inserted-row readback remain.
		self::assertCount( 3, array_filter( $this->database->queries, static fn ( string $query ): bool => str_starts_with( $query, 'SELECT * FROM' ) ) );
		self::assertCount( 1, array_filter( $this->database->queries, static fn ( string $query ): bool => str_contains( $query, 'WHERE correlation_id =' ) ) );
		self::assertStringNotContainsString( 'UPDATE ', implode( "\n", $this->database->queries ) );
	}

	public function test_persisted_admission_and_activity_summary_accept_mixed_case_folder_bounds(): void {
		$token = 'gh:R_fixed:' . self::FIXED_UUID;
		foreach ( array( 'MixedCase', str_repeat( 'A', 191 ) ) as $slug ) {
			$request = new DeploymentRequest( 'org/example', 'profile_1', true, 'main', $slug, null, DeploymentPolicy::AUTOMATIC, 1 );
			$attempt = $this->repository->admit_and_claim_manual( 'install', 'plugin', 'gh', 'R_fixed', $request, 'main', 'branch', 0 );
			self::assertSame( $slug, $attempt->get_request()->package_slug, $slug );
			self::assertSame( $slug, $this->repository->find_exact( $attempt->get_id() )?->get_request()->package_slug, $slug );
			self::assertSame(
				array(
					'latest'          => null,
					'last_successful' => null,
				),
				$this->repository->package_activity_summary( 'plugin', $slug, $token ),
				$slug
			);
			$this->finish_attempt( $attempt->get_id(), DeploymentOutcome::CODE_DEPLOYED );
		}
		$queries = $this->recorded_queries();
		self::assert_storage_failure( fn () => $this->repository->package_activity_summary( 'plugin', str_repeat( 'A', 192 ), $token ), expected_message: DeploymentStorageFailure::invalid_record()->getMessage() );
		self::assertSame( $queries, $this->recorded_queries() );
	}

	#[TestWith( array( 'example/ReleaseCandidateBuild202612040001.php' ), 'CamelCase and date' )]
	#[TestWith( array( 'example/npm_updateconfiguration.php' ), 'npm-prefixed word' )]
	public function test_a_word_like_package_file_passes_construction_admission_and_readback_alike( string $identifier ): void {
		foreach ( array( 'install', 'update' ) as $operation ) {
			$request = new DeploymentRequest( 'org/example', 'profile_1', true, 'main', 'example', null, DeploymentPolicy::AUTOMATIC, 1, expected_identifier: $identifier );
			if ( 'update' === $operation ) {
				// Manage the package under its file identifier, as an adopted plugin is.
				$token                           = (string) $this->request( 'example' )->adoption_token;
				$this->database->management      = array( $identifier => $token );
				$this->database->management_rows = array( $identifier => $this->database->management_rows['example'] );
				$request                         = new DeploymentRequest( 'org/example', 'profile_1', true, 'main', 'example', null, DeploymentPolicy::AUTOMATIC, 1, null, $identifier, $token );
			}
			self::assertSame( $request->to_json(), DeploymentRequest::from_json( $request->to_json() )->to_json(), $operation );
			$attempt = $this->repository->admit_and_claim_manual( $operation, 'plugin', 'gh', 'R_example', $request, 'task/npm_updateconfiguration', 'branch', 1 );
			self::assertSame( $request->to_json(), $this->repository->find_exact( $attempt->get_id() )?->get_request()->to_json(), $operation );
			$this->finish_attempt( $attempt->get_id(), DeploymentOutcome::CODE_DEPLOYED );
		}
	}

	#[DataProviderExternal( CredentialShapedRefTest::class, 'token_shapes' )]
	public function test_token_shaped_provider_text_is_refused_before_any_write( string $token ): void {
		$request = $this->request( 'example', false );
		$writes  = array(
			array( 'manual repository id', fn () => $this->repository->admit_and_claim_manual( 'install', 'plugin', 'gh', $token, $request, 'main', 'branch', 0 ) ),
			array( 'manual requested ref', fn () => $this->repository->admit_and_claim_manual( 'install', 'plugin', 'gh', 'R_example', $request, $token, 'branch', 0 ) ),
			array( 'webhook delivery id', fn () => $this->admit_webhook( array( $this->target( 'example' ) ), $token, str_repeat( 'b', 64 ) ) ),
			array( 'resolved ref', fn () => $this->repository->record_resolved_ref( 1, $token ) ),
		);
		foreach ( $writes as [ $label, $write ] ) {
			$queries = $this->recorded_queries();
			self::assert_storage_failure( $write, $label, DeploymentStorageFailure::invalid_record()->getMessage() );
			self::assertSame( $queries, $this->recorded_queries(), $label );
		}
	}

	public function test_shared_row_limit_configuration_defaults_and_only_accepts_bounded_integers(): void {
		$cases = array(
			array( 'default', null, true, 2000, 'default' ),
			array( 'below-min', 199, false, 2000, 'configured' ),
			array( 'above-max', 100001, false, 2000, 'configured' ),
			array( 'numeric-string', '250', false, 2000, 'configured' ),
			array( 'float', 250.0, false, 2000, 'configured' ),
			array( 'bool', true, false, 2000, 'configured' ),
			array( 'min', 200, true, 200, 'configured' ),
			array( 'mid', 250, true, 250, 'configured' ),
			array( 'max', 100000, true, 100000, 'configured' ),
		);
		foreach ( $cases as [ $label, $configured, $valid, $maximum_rows, $source ] ) {
			$status = $this->repository_with_maximum( $configured )->retention_configuration_status();
			self::assertSame( array( 'valid', 'maximum_rows', 'source' ), array_keys( $status ), $label );
			self::assertSame( array( $valid, $maximum_rows, $source ), array_values( $status ), $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_config_constant_raises_the_attempt_row_limit(): void {
		define( 'RAN_BOOSTER_HISTORY_ROWS', 350 );
		$status = $this->repository_with_maximum()->retention_configuration_status();
		self::assertSame( array( 'valid', 'maximum_rows', 'source' ), array_keys( $status ) );
		self::assertSame( array( true, 350, 'configured' ), array_values( $status ) );
	}

	public function test_single_admission_prunes_existing_overflow_and_the_oldest_tied_terminal_rows(): void {
		$this->seed_state( 205, DeploymentState::SUCCEEDED );
		$attempt = $this->manual( 'new-attempt' );
		self::assertSame( DeploymentState::RUNNING, $attempt->get_state() );
		self::assertCount( 200, $this->database->rows );
		$ids = $this->row_ids();
		if ( array() === $ids ) {
			self::fail( 'Retained deployment rows must expose their IDs.' );
		}
		self::assertSame( 7, min( $ids ) );
		self::assertStringContainsString( "SELECT id FROM `wp_ran_booster_deployment_attempts` USE INDEX (PRIMARY) WHERE (state IN ('succeeded','failed') OR (state = 'needs_attention' AND resolved_at IS NOT NULL AND resolved_by IS NOT NULL)) ORDER BY created_at, id LIMIT 6 FOR UPDATE", implode( "\n", $this->database->queries ) );
	}

	public function test_admission_at_one_hundred_ninety_nine_rows_fills_before_the_next_admission_prunes(): void {
		$this->seed_state( 199, DeploymentState::SUCCEEDED );
		$this->manual( 'fills-capacity' );
		self::assertCount( 200, $this->database->rows );
		self::assertStringNotContainsString( 'WHERE id IN', implode( "\n", $this->database->queries ) );
		$this->database->queries = array();
		$this->manual( 'requires-pruning' );
		self::assertCount( 200, $this->database->rows );
		self::assertStringContainsString( 'DELETE FROM', implode( "\n", $this->database->queries ) );
	}

	public function test_resolved_needs_attention_rows_are_eligible_for_pruning(): void {
		$this->seed_state( 1, DeploymentState::NEEDS_ATTENTION );
		$this->database->rows[0]['resolved_at'] = '2026-07-18 00:02:00';
		$this->database->rows[0]['resolved_by'] = 7;
		$this->seed_state( 199, DeploymentState::QUEUED, 2 );
		$this->manual( 'new-attempt' );
		self::assertCount( 200, $this->database->rows );
		self::assertNotContains( 1, $this->row_ids() );
	}

	public function test_protected_rows_exhaust_capacity_without_mutation(): void {
		$this->seed_state( 200, DeploymentState::QUEUED );
		$before  = $this->database->rows;
		$failure = self::assert_storage_failure( fn () => $this->manual( 'new-attempt' ) );
		self::assertTrue( $failure->is_capacity_exhausted() );
		self::assertStringContainsString( 'Resolve queued, running, or needs-attention deployments', $failure->getMessage() );
		self::assertSame( $before, $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	public function test_age_pruning_is_bounded_and_preserves_active_work_under_capacity(): void {
		$this->seed_state( 101, DeploymentState::SUCCEEDED );
		$this->seed_attempts( array( DeploymentState::QUEUED->value, DeploymentState::SUCCEEDED->value ), array(), 102 );
		foreach ( $this->database->rows as &$row ) {
			if ( 103 !== $row['id'] ) {
				$row['created_at'] = '2026-06-01 00:00:00';
			}
		}
		unset( $row );
		$this->manual( 'first' );
		self::assertCount( 4, $this->database->rows );
		foreach ( array( 101, 102, 103 ) as $id ) {
			self::assertContains( $id, $this->row_ids() );
		}
		$this->manual( 'second' );
		self::assertCount( 4, $this->database->rows );
		self::assertNotContains( 101, $this->row_ids() );
		self::assertContains( 102, $this->row_ids() );
	}

	public function test_manual_batch_reserves_only_eligible_rows_and_never_prunes_protected_work(): void {
		$this->seed_attempts( array_merge( array( DeploymentState::SUCCEEDED->value, DeploymentState::QUEUED->value ), array_fill( 0, 198, DeploymentState::RUNNING->value ) ), array( 2 => 'busy' ) );
		$result = $this->repository->admit_manual_batch( array( $this->manual_target( 'busy' ), $this->manual_target( 'available' ) ) );
		self::assertCount( 1, $result['busy'] );
		self::assertCount( 1, $result['admitted'] );
		self::assertCount( 200, $this->database->rows );
		self::assertNotContains( 1, $this->row_ids() );
		self::assertContains( 2, $this->row_ids() );
		self::assertSame( 'available', $result['admitted'][0]->get_request()->package_slug );
	}

	public function test_webhook_admission_log_and_return_do_not_expose_delivery_digest(): void {
		$this->with_log_capture(
			function (): void {
				$zero_digest     = hash( 'sha256', 'synthetic zero target delivery' );
				$matched_digest  = hash( 'sha256', 'synthetic matched delivery' );
				$provider        = ProviderCode::parse( 'gh' );
				$reader          = new ProviderBoundWebhookDeliveryEvidenceReader( $provider, fn ( ProviderCode $code ) => $this->repository->latest_authenticated_delivery( $code ) );
				$assert_evidence = static function ( ?object $evidence, bool $matched ) use ( $provider ): void {
					self::assertNotNull( $evidence );
					$vars = get_object_vars( $evidence );
					self::assertSame( array( 'provider', 'received_at', 'matched_managed_package' ), array_keys( $vars ) );
					self::assertSame( array( $provider, '2026-07-19 00:00:00', $matched ), array_values( $vars ) );
				};

				$this->admit_webhook( array(), 'delivery-empty-log', $zero_digest );
				$assert_evidence( $reader->latest_authenticated_delivery(), false );
				self::assertSame( array(), $this->captured_log_lines() );

				$attempts = $this->admit_webhook( array( $this->target( 'alpha' ) ), 'delivery-log', $matched_digest );
				self::assertCount( 1, $attempts );
				self::assertNotContains( $matched_digest, $attempts[0]->safe_data() );
				$assert_evidence( $reader->latest_authenticated_delivery(), true );
				self::assertSame( array( '[ran-booster] attempt queued (webhook) {"attempt_id":2,"operation":"update","package_slug":"alpha","provider":"gh","source":"webhook","state":"queued","transition":"new->queued"}' ), $this->captured_log_lines() );
			}
		);
	}

	public function test_webhook_batch_and_zero_target_acknowledgement_reserve_their_exact_rows(): void {
		$this->seed_state( 200, DeploymentState::FAILED );
		$attempts = $this->admit_webhook( array( $this->target( 'alpha' ), $this->target( 'beta' ) ), 'delivery-batch' );
		self::assertCount( 2, $attempts );
		self::assertCount( 200, $this->database->rows );
		self::assertNotContains( 1, $this->row_ids() );
		self::assertNotContains( 2, $this->row_ids() );

		$this->admit_webhook( array(), 'delivery-empty' );
		self::assertCount( 200, $this->database->rows );
		self::assertSame( 'delivery', $this->last_row()['package_type'] );
	}

	public function test_replay_returns_before_capacity_accounting(): void {
		$this->admit_webhook( array(), 'delivery-replay' );
		$this->seed_state( 199, DeploymentState::SUCCEEDED, 2 );
		$this->database->queries = array();

		self::assertSame( array(), $this->admit_webhook( array( $this->target( 'newly-managed' ) ), 'delivery-replay' ) );
		self::assertCount( 200, $this->database->rows );
		$this->assert_no_pruning_queries();
	}

	public function test_all_blocked_fresh_webhook_reserves_one_acknowledgement_row_while_replay_never_prunes(): void {
		$this->seed_state( 199, DeploymentState::SUCCEEDED );
		$running = $this->manual( 'blocked-cap' );
		$this->finish_attempt( $running->get_id(), DeploymentOutcome::CODE_INTERRUPTED );
		self::assertCount( 200, $this->database->rows );

		// Fresh all-blocked webhook inserts 1 DELIVERY_ACK_TYPE row (pruning 1 terminal row) and queues 0 attempts.
		$digest                  = hash( 'sha256', 'delivery-all-blocked-cap' );
		$this->database->queries = array();
		self::assertSame( array(), $this->admit_webhook( array( $this->target( 'blocked-cap' ) ), 'delivery-all-blocked-cap', $digest ) );
		self::assertCount( 200, $this->database->rows );
		self::assertNotContains( 1, $this->row_ids() );
		self::assertStringContainsString( 'DELETE FROM `wp_ran_booster_deployment_attempts` WHERE id IN (1)', implode( "\n", $this->database->queries ) );
		self::assertSame( 'delivery', $this->last_row()['package_type'] );

		// Replace remaining terminal rows with protected queued rows; replay still succeeds with 0 pruning or exhaustion.
		foreach ( $this->database->rows as &$row ) {
			if ( 'succeeded' === $row['state'] && 'delivery' !== $row['package_type'] ) {
				$row['state'] = 'queued';
			}
		}
		unset( $row );
		$this->database->queries = array();
		self::assertSame( array(), $this->admit_webhook( array( $this->target( 'blocked-cap' ) ), 'delivery-all-blocked-cap', $digest ) );
		self::assertCount( 200, $this->database->rows );
		$this->assert_no_pruning_queries();
	}

	#[TestWith( array( 'delete' ), 'delete' )]
	#[TestWith( array( 'commit' ), 'commit' )]
	#[TestWith( array( 'partial_batch_insert' ), 'partial batch insert' )]
	public function test_pruning_failures_roll_back_and_restore_pruned_rows( string $failure ): void {
		$this->seed_state( 200, DeploymentState::SUCCEEDED );
		$before                              = $this->database->rows;
		$this->database->fail_query_contains = 'delete' === $failure ? 'DELETE FROM' : null;
		$this->database->fail_commit         = 'commit' === $failure;
		$this->database->fail_insert_number  = 'partial_batch_insert' === $failure ? 2 : null;
		$action                              = 'partial_batch_insert' === $failure
			? fn () => $this->repository->admit_manual_batch( array( $this->manual_target( 'alpha' ), $this->manual_target( 'beta' ) ) )
			: fn () => $this->manual( $failure . '-failure' );
		self::assert_storage_failure( $action );
		self::assertSame( $before, $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	public function test_cursor_history_continues_across_more_than_one_hundred_retained_rows(): void {
		$this->repository = $this->repository_with_maximum( 250 );
		$this->seed_state( 210, DeploymentState::SUCCEEDED );
		$first  = $this->repository->recent_history( 100 );
		$second = $this->repository->recent_history( 100, self::last_attempt_id( $first ) );
		$third  = $this->repository->recent_history( 100, self::last_attempt_id( $second ) );
		self::assertSame( array( 100, 100, 10 ), array( count( $first ), count( $second ), count( $third ) ) );
		self::assertSame( 210, $first[0]->get_id() );
		self::assertSame( 1, self::last_attempt_id( $third ) );
	}

	#[TestWith( array( 'unsupported' ), 'unsupported server version' )]
	#[TestWith( array( 'blocked' ), 'lifecycle safe state' )]
	public function test_blocked_database_lifecycle_stops_reads_and_admissions_before_table_access( string $mode ): void {
		if ( 'unsupported' === $mode ) {
			$lifecycle_database              = StorageTestWpdb::create();
			$lifecycle_database->server_info = '5.7.44';
			$lifecycle                       = new Database( $lifecycle_database );
		} else {
			$lifecycle = $this->createStub( Database::class );
			$lifecycle->method( 'require_ready' )->willThrowException( new DatabaseLifecycleFailure( failure_reason: 'schema_operation_failed' ) );
			$this->database->fail_reads = true;
			$this->database->queries    = array();
		}
		$this->repository = $this->repository_with_maximum( database_lifecycle: $lifecycle );
		foreach ( array( array( 'recent_history', fn () => $this->repository->recent_history() ), array( 'manual', fn () => $this->manual( $mode ) ) ) as [ $label, $operation ] ) {
			self::assertTrue( self::assert_storage_failure( $operation, $label )->is_database_unsupported(), $label );
		}
		self::assertSame( array(), $this->database->queries );
		self::assertSame( array(), $this->database->rows );
		if ( 'blocked' === $mode ) {
			self::assertSame( '', $this->database->last_error );
		}
	}

	public function test_manual_admission_rejects_an_existing_active_package_attempt(): void {
		$active  = $this->manual( 'example' );
		$failure = self::assert_storage_failure( fn () => $this->manual( 'example' ) );
		self::assertSame( $active->get_correlation_id(), $failure->get_active_correlation_id() );
		self::assertCount( 1, $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	#[TestWith( array( 'manual_insert', null, false ), 'manual insert failure' )]
	#[TestWith( array( 'manual_commit', null, true ), 'manual commit failure' )]
	#[TestWith( array( 'webhook_second_insert', null, false ), 'webhook second target insert failure' )]
	#[TestWith( array( 'webhook_commit', 'Booster could not commit deployment state.', false ), 'webhook commit failure' )]
	#[TestWith( array( 'webhook_isolation', null, false ), 'webhook serializable isolation unavailable' )]
	public function test_admission_write_and_transaction_failures_fail_closed( string $mode, ?string $expected_message, bool $assert_rollback ): void {
		$this->database->fail_insert         = 'manual_insert' === $mode;
		$this->database->fail_commit         = 'manual_commit' === $mode || 'webhook_commit' === $mode;
		$this->database->fail_insert_number  = 'webhook_second_insert' === $mode ? 2 : null;
		$this->database->fail_query_contains = 'webhook_isolation' === $mode ? 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' : null;
		$action                              = match ( $mode ) {
			'manual_insert'         => fn () => $this->manual( 'insert-failure' ),
			'manual_commit'         => fn () => $this->manual( 'commit-failure' ),
			'webhook_second_insert' => fn () => $this->admit_webhook( array( $this->target( 'alpha' ), $this->target( 'beta' ) ), 'delivery-1', str_repeat( 'd', 64 ) ),
			default                 => fn () => $this->admit_webhook( array( $this->target( 'example' ) ), 'delivery-1', str_repeat( 'd', 64 ) ),
		};
		self::assert_storage_failure( $action, expected_message: $expected_message );
		self::assertSame( array(), $this->database->rows );
		if ( $assert_rollback ) {
			$this->assert_last_query_is_rollback();
		}
		if ( 'webhook_isolation' === $mode ) {
			self::assertSame( array( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ), array_slice( $this->database->queries, 1 ) );
		}
	}

	#[TestWith( array( 'manual', 'request_json', '{}', false ), 'tampered request json' )]
	#[TestWith( array( 'manual', 'state', 'queued', true ), 'unexpected state' )]
	#[TestWith( array( 'manual', 'mutation_started_at', '2026-07-19 00:00:01', true ), 'unexpected mutation fence' )]
	#[TestWith( array( 'manual', 'provider_repository_id', 'R_different', false ), 'changed provider identity' )]
	#[TestWith( array( 'webhook', 'delivery_digest', 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', false ), 'changed delivery digest' )]
	public function test_tampered_insert_columns_fail_readback( string $mode, string $column, string $value, bool $assert_inconsistent_and_rollback ): void {
		$this->database->tamper_insert_column = $column;
		$this->database->tamper_insert_value  = $value;
		$call                                 = 'webhook' === $mode
			? fn () => $this->admit_webhook( array( $this->target( 'example' ) ), 'delivery-1', str_repeat( 'd', 64 ) )
			: fn () => $this->manual( $assert_inconsistent_and_rollback ? 'corrupt-insert' : 'example' );
		self::assert_storage_failure( $call, expected_message: $assert_inconsistent_and_rollback ? DeploymentStorageFailure::inconsistent()->getMessage() : null );
		self::assertSame( array(), $this->database->rows );
		if ( $assert_inconsistent_and_rollback ) {
			$this->assert_last_query_is_rollback();
		}
	}

	#[TestWith( array( 'webhook' ), 'webhook' )]
	#[TestWith( array( 'manual' ), 'manual' )]
	public function test_batch_admissions_sort_targets_and_commit_atomically( string $mode ): void {
		if ( 'webhook' === $mode ) {
			$attempts = $this->admit_webhook( array( $this->target( 'zeta', 'theme' ), $this->target( 'alpha', 'plugin' ) ), 'delivery-1', str_repeat( 'd', 64 ) );
		} else {
			$result   = $this->repository->admit_manual_batch( array( $this->manual_target( 'zeta', 'theme' ), $this->manual_target( 'alpha', 'plugin' ) ) );
			$attempts = $result['admitted'];
			self::assertSame( array(), $result['busy'] );
			self::assertSame( array( 'manual', 'manual' ), array_column( $this->database->rows, 'source' ) );
			self::assertSame( array( 'queued', 'queued' ), array_column( $this->database->rows, 'state' ) );
		}

		self::assertSame( array( 'alpha', 'zeta' ), array_map( static fn ( DeploymentAttempt $attempt ): string => $attempt->get_request()->package_slug, $attempts ) );
		// The integration gate exercises this ordering with two real connections whose session default is READ COMMITTED.
		self::assertSame( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $this->database->queries[1] );
		self::assertSame( 'START TRANSACTION', $this->database->queries[2] );
		$this->assert_commit_checked();
		if ( 'webhook' === $mode ) {
			self::assertStringContainsString( 'ORDER BY package_type, package_slug FOR UPDATE', implode( "\n", $this->database->queries ) );
		}
	}

	#[TestWith( array( 'queued' ), 'queued reports busy and admits sibling' )]
	#[TestWith( array( 'terminal' ), 'terminal history does not block' )]
	#[TestWith( array( 'needs_attention' ), 'needs attention blocks without pruning' )]
	public function test_manual_batch_respects_existing_attempt_state( string $mode ): void {
		$existing = $this->manual( 'active' );
		if ( 'queued' === $mode ) {
			$this->database->rows[0]['state'] = DeploymentState::QUEUED->value;
			$result                           = $this->repository->admit_manual_batch( array( $this->manual_target( 'active' ), $this->manual_target( 'available' ) ) );
			self::assertCount( 1, $result['busy'] );
			self::assertSame( $existing->get_correlation_id(), $result['busy'][0]['correlation_id'] );
			self::assertCount( 1, $result['admitted'] );
			self::assertSame( 'available', $result['admitted'][0]->get_request()->package_slug );
			self::assertCount( 2, $this->database->rows );
			return;
		}

		$this->finish_attempt( $existing->get_id(), 'terminal' === $mode ? DeploymentOutcome::CODE_PREFLIGHT_FAILED : DeploymentOutcome::CODE_INTERRUPTED );
		$this->database->queries = array();

		$result = $this->repository->admit_manual_batch( array( $this->manual_target( 'active' ) ) );
		if ( 'terminal' === $mode ) {
			self::assertCount( 1, $result['admitted'] );
			self::assertSame( array(), $result['busy'] );
		} else {
			self::assertSame( array(), $result['admitted'] );
			self::assertCount( 1, $result['busy'] );
			self::assertSame( DeploymentState::NEEDS_ATTENTION->value, $result['busy'][0]['state'] );
			$this->assert_no_pruning_queries();
		}
	}

	public function test_exact_batch_reads_only_requested_attempts_in_one_query(): void {
		$first  = $this->manual( 'first' );
		$second = $this->manual( 'second' );
		$third  = $this->manual( 'third' );
		$before = count( $this->database->queries );

		$found = $this->repository->find_exact_batch( array( $third->get_id(), $first->get_id() ) );

		self::assertSame( array( $first->get_id(), $third->get_id() ), array_keys( $found ) );
		self::assertArrayNotHasKey( $second->get_id(), $found );
		self::assertCount( 1, array_slice( $this->database->queries, $before ) );
	}

	public function test_manual_batch_rejects_duplicates_and_rolls_back_insert_failure(): void {
		$release_target                   = $this->manual_target( 'release-managed' );
		$release_target['package_source'] = 'release_asset';
		foreach ( array( array( 'duplicate target', array( $this->manual_target( 'duplicate' ), $this->manual_target( 'duplicate' ) ) ), array( 'release asset', array( $release_target ) ) ) as [ $label, $invalid_targets ] ) {
			self::assert_storage_failure( fn () => $this->repository->admit_manual_batch( $invalid_targets ), $label );
			self::assertSame( array(), $this->recorded_queries(), $label );
		}

		$this->database->fail_insert_number = 2;
		self::assert_storage_failure( fn () => $this->repository->admit_manual_batch( array( $this->manual_target( 'alpha' ), $this->manual_target( 'beta' ) ) ) );
		self::assertSame( array(), $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	#[TestWith( array( 'identical' ), 'identical target replay' )]
	#[TestWith( array( 'expanded' ), 'expanded target replay' )]
	#[TestWith( array( 'zero_target' ), 'zero-target acknowledgement freeze' )]
	public function test_webhook_replay_is_idempotent_and_freezes_target_set( string $mode ): void {
		$digest = str_repeat( 'd', 64 );
		if ( 'zero_target' === $mode ) {
			self::assertSame( array(), $this->admit_webhook( array(), 'delivery-1', $digest ) );
			self::assertCount( 1, $this->database->rows );
			self::assertSame( 'delivery', $this->database->rows[0]['package_type'] );
			self::assertSame( 'succeeded', $this->database->rows[0]['state'] );

			self::assertSame( array(), $this->admit_webhook( array( $this->target( 'newly-managed' ) ), 'delivery-1', $digest ) );
			self::assertCount( 1, $this->database->rows );
			self::assertSame( array(), $this->repository->recent_history() );
			return;
		}

		$first          = $this->admit_webhook( array( $this->target( 'original' ) ), 'delivery-1', $digest );
		$replay_targets = 'identical' === $mode
			? array( $this->target( 'original' ) )
			: array( $this->target( 'original' ), $this->target( 'newly-managed' ) );
		$replay         = $this->admit_webhook( $replay_targets, 'delivery-1', $digest );

		self::assertCount( 1, $replay );
		self::assertSame( $first[0]->get_id(), $replay[0]->get_id() );
		self::assertSame( 'original', $replay[0]->get_request()->package_slug );
		self::assertCount( 1, $this->database->rows );
	}

	public function test_different_delivery_digest_rolls_back_without_adding_rows(): void {
		$this->admit_webhook( array( $this->target( 'existing' ) ), 'delivery-1', str_repeat( 'd', 64 ) );
		$failure = self::assert_storage_failure( fn () => $this->admit_webhook( array( $this->target( 'new' ) ), 'delivery-1', str_repeat( 'e', 64 ) ) );
		self::assertStringContainsString( 'different authenticated content', $failure->getMessage() );
		self::assertCount( 1, $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_reconnected_transactions_preserve_retryability_on_setup_and_commit(): void {
		// Reconnected COMMIT during finish leaves both attempt and Activity retryable.
		$this->use_activity_repository();
		$running = $this->manual( 'example' );
		$this->reconnect_on_query( 'COMMIT' );
		self::assertSame( DeploymentStorageFailure::transaction_commit_failed()->getCode(), self::assert_storage_failure( fn () => $this->finish_attempt( $running->get_id(), DeploymentOutcome::CODE_DEPLOYED ) )->getCode() );
		self::assertSame( array( 'running', null, 'incomplete' ), array( $this->database->rows[0]['state'], $this->database->rows[0]['finished_at'], $this->database->activity_rows[0]['status'] ) );

		$finished = $this->finish_attempt( $running->get_id(), DeploymentOutcome::CODE_DEPLOYED );
		self::assertSame( array( DeploymentState::SUCCEEDED, 'succeeded', 'succeeded' ), array( $finished->get_state(), $this->database->rows[0]['state'], $this->database->activity_rows[0]['status'] ) );

		// Reconnect during transaction setup aborts before any writes and allows a clean retry.
		foreach ( array( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', 'START TRANSACTION' ) as $setup_query ) {
			$this->database = new AttemptRepositoryDatabase();
			$this->use_activity_repository();
			$this->reconnect_on_query( $setup_query );
			self::assertSame( DeploymentStorageFailure::unavailable()->getCode(), self::assert_storage_failure( fn () => $this->manual( 'example' ), $setup_query )->getCode(), $setup_query );
			self::assertSame( array(), $this->database->rows, $setup_query );
			self::assertSame( array(), $this->database->activity_rows, $setup_query );
			self::assertContains( 'ROLLBACK', $this->database->queries, $setup_query );
			self::assertNotContains( 'COMMIT', $this->database->queries, $setup_query );

			self::assertSame( DeploymentState::RUNNING, $this->manual( 'example' )->get_state(), $setup_query );
			self::assertCount( 1, $this->database->rows, $setup_query );
			self::assertCount( 1, $this->database->activity_rows, $setup_query );
		}
	}

	public function test_reconnect_during_callback_cannot_confirm_autocommitted_write(): void {
		$running = $this->manual( 'example' );
		$this->reconnect_on_query( 'UPDATE `wp_ran_booster_deployment_attempts`', prefix: true );
		$failure = self::assert_storage_failure( fn () => $this->repository->record_resolved_ref( $running->get_id(), str_repeat( 'a', 40 ) ) );
		self::assertSame( DeploymentStorageFailure::transaction_commit_failed()->getCode(), $failure->getCode() );
		self::assertSame( str_repeat( 'a', 40 ), $this->database->rows[0]['resolved_ref'] );
	}

	#[TestWith( array( 'set_false' ), 'set marker returns false' )]
	#[TestWith( array( 'pre_false' ), 'pre-callback check returns false' )]
	#[TestWith( array( 'post_false' ), 'post-commit check returns false' )]
	#[TestWith( array( 'pre_and_rollback_throw' ), 'pre-callback check and rollback throw' )]
	#[TestWith( array( 'post_throw' ), 'post-commit check throws' )]
	public function test_session_check_failures_never_return_success( string $mode ): void {
		if ( 'set_false' === $mode || 'pre_false' === $mode ) {
			$this->database->fail_query_contains = 'set_false' === $mode ? 'SET @ran_booster_deployment_session' : 'SELECT 1 WHERE @ran_booster_deployment_session';
		} elseif ( 'pre_and_rollback_throw' === $mode ) {
			$this->database->fail_query_contains = 'SELECT 1 WHERE @ran_booster_deployment_session';
			$this->database->query_failure       = new RuntimeException( 'pre-callback check failed' );
			$this->database->before_query        = function ( string $query ): void {
				if ( 'ROLLBACK' === $query ) {
					$this->database->fail_query_contains = 'ROLLBACK';
					$this->database->query_failure       = new RuntimeException( 'rollback failed' );
				}
			};
		} else {
			$this->database->before_query = function ( string $query ) use ( $mode ): void {
				if ( 'COMMIT' === $query ) {
					$this->database->before_query        = null;
					$this->database->fail_query_contains = 'SELECT 1 WHERE @ran_booster_deployment_session';
					$this->database->query_failure       = 'post_throw' === $mode ? new RuntimeException( 'connection unavailable' ) : null;
				}
			};
		}
		$failure = self::assert_storage_failure( fn () => $this->manual( 'example' ) );
		if ( 'set_false' === $mode ) {
			self::assertNotContains( 'START TRANSACTION', $this->database->queries );
			return;
		}
		$is_post = 'post_false' === $mode || 'post_throw' === $mode;
		self::assertSame( ( $is_post ? DeploymentStorageFailure::transaction_commit_failed() : DeploymentStorageFailure::unavailable() )->getCode(), $failure->getCode() );
		self::assertCount( $is_post ? 1 : 0, $this->database->rows );
		if ( 'pre_false' === $mode ) {
			self::assertContains( 'ROLLBACK', $this->database->queries );
			self::assertNotContains( 'COMMIT', $this->database->queries );
		} elseif ( 'post_false' === $mode ) {
			self::assertNotContains( 'ROLLBACK', $this->database->queries );
		}
	}

	public function test_latest_authenticated_delivery_evidence_is_provider_scoped_and_distinguishes_matches(): void {
		$initial_github = $this->repository->latest_authenticated_delivery( ProviderCode::parse( 'gh' ) );
		self::assertNull( $initial_github );
		$this->admit_webhook( array(), 'delivery-empty', str_repeat( 'd', 64 ) );
		$this->admit_webhook( array( $this->target( 'bitbucket' ) ), 'delivery-bitbucket', str_repeat( 'b', 64 ), 'bb' );

		$github_evidence    = $this->repository->latest_authenticated_delivery( ProviderCode::parse( 'gh' ) );
		$bitbucket_evidence = $this->repository->latest_authenticated_delivery( ProviderCode::parse( 'bb' ) );
		self::assertNotNull( $github_evidence );
		self::assertTrue( $github_evidence->provider->equals( ProviderCode::parse( 'gh' ) ) );
		self::assertSame( '2026-07-19 00:00:00', $github_evidence->received_at );
		self::assertFalse( $github_evidence->matched_managed_package );
		self::assertNotNull( $bitbucket_evidence );
		self::assertTrue( $bitbucket_evidence->matched_managed_package );

		$this->admit_webhook( array( $this->target( 'github' ) ), 'delivery-matched', str_repeat( 'e', 64 ) );
		self::assertTrue( $this->repository->latest_authenticated_delivery( ProviderCode::parse( 'gh' ) )?->matched_managed_package );
	}

	public function test_latest_verified_repository_deliveries_read_only_authenticated_package_attempts(): void {
		$gh = ProviderCode::parse( 'gh' );
		self::assertSame( array(), $this->repository->latest_verified_repository_deliveries( $gh, array() ) );
		self::assertSame( array(), $this->repository->latest_verified_repository_deliveries( $gh, array( 'R_github', '' ) ) );

		// A zero-target acknowledgement and another provider's attempt carry no evidence for this repository.
		$this->admit_webhook( array(), 'delivery-empty', str_repeat( 'd', 64 ) );
		$this->admit_webhook( array( $this->target( 'bitbucket' ) ), 'delivery-bitbucket', str_repeat( 'b', 64 ), 'bb' );
		self::assertSame( array(), $this->repository->latest_verified_repository_deliveries( $gh, array( 'R_github', 'R_bitbucket' ) ) );

		$this->admit_webhook( array( $this->target( 'github' ) ), 'delivery-matched', str_repeat( 'e', 64 ) );
		$this->database->queries = array();
		$found                   = $this->repository->latest_verified_repository_deliveries( $gh, array( 'R_github', 'R_missing' ) );

		self::assertSame( array( 'R_github' => '2026-07-19 00:00:00' ), $found );
		self::assertCount( 1, $this->database->queries, 'One grouped read, never one per repository.' );
		self::assertStringContainsString( 'GROUP BY provider_repository_id', $this->recorded_queries()[0] );
		self::assertStringContainsString( 'LIMIT 200', $this->recorded_queries()[0] );
	}

	public function test_claim_transition_rolls_back_on_update_failure_and_commits_atomically_on_success(): void {
		$queued                              = $this->webhook( 'first' );
		$this->database->zero_query_contains = 'UPDATE `wp_ran_booster_deployment_attempts`';
		self::assert_storage_failure( fn () => $this->repository->claim_next() );
		self::assertSame( 'queued', $this->database->rows[0]['state'] );
		$this->assert_last_query_is_rollback();

		$this->database->zero_query_contains = null;
		$this->database->queries             = array();
		$running                             = $this->repository->claim_next();
		self::assertNotNull( $running );
		self::assertSame( $queued->get_id(), $running->get_id() );
		self::assertSame( DeploymentState::RUNNING, $running->get_state() );
		self::assertContains( 'START TRANSACTION', $this->database->queries );
		$this->assert_commit_checked();
		self::assertStringNotContainsString( 'wp_options', implode( "\n", $this->database->queries ) );
	}

	public function test_running_attempt_does_not_hide_the_next_queued_webhook(): void {
		$active  = $this->manual( 'active' );
		$waiting = $this->webhook( 'waiting' );
		$second  = $this->repository->claim_next();
		self::assertNotNull( $second );
		self::assertSame( $waiting->get_id(), $second->get_id() );
		self::assertSame( DeploymentState::RUNNING, $active->get_state() );
		self::assertSame( DeploymentState::RUNNING, $second->get_state() );
	}

	public function test_unresolved_needs_attention_skips_incoming_webhooks_with_replay_safe_acknowledgement(): void {
		$initial = $this->webhook( 'alpha', 'delivery-alpha-1' );
		$running = $this->repository->claim_next();
		self::assertNotNull( $running );
		$attention = $this->finish_attempt( $running->get_id(), DeploymentOutcome::CODE_RESTORATION_UNCERTAIN );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $attention->get_state() );

		// Single-target delivery for a package in unresolved needs_attention is skipped and acknowledged.
		$skipped_digest = hash( 'sha256', 'delivery-alpha-2' );
		self::assertSame( array(), $this->admit_webhook( array( $this->target( 'alpha' ) ), 'delivery-alpha-2', $skipped_digest ) );
		self::assertNull( $this->repository->earliest_queued_at() );
		self::assertNull( $this->repository->claim_next() );
		// A half-resolved row (missing resolved_by) must continue to fail closed at admission.
		$this->database->rows[0]['resolved_at'] = '2026-07-19 00:05:00';
		self::assertSame( array(), $this->admit_webhook( array( $this->target( 'alpha' ) ), 'delivery-alpha-half' ) );
		$this->database->rows[0]['resolved_at'] = null;
		// Mixed-target delivery skips the blocked package while queueing the healthy sibling.
		$mixed_digest = hash( 'sha256', 'delivery-mixed-1' );
		$mixed        = $this->admit_webhook( array( $this->target( 'alpha' ), $this->target( 'beta' ) ), 'delivery-mixed-1', $mixed_digest );
		self::assertCount( 1, $mixed );
		self::assertSame( 'beta', $mixed[0]->safe_data()['package_slug'] );

		// Resolving needs_attention must NOT retroactively admit replayed deliveries, but allows fresh pushes.
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		self::assertSame( array(), $this->admit_webhook( array( $this->target( 'alpha' ) ), 'delivery-alpha-2', $skipped_digest ) );
		$replayed_mixed = $this->admit_webhook( array( $this->target( 'alpha' ), $this->target( 'beta' ) ), 'delivery-mixed-1', $mixed_digest );
		self::assertCount( 1, $replayed_mixed );
		self::assertSame( $mixed[0]->get_id(), $replayed_mixed[0]->get_id() );
		$fresh = $this->webhook( 'alpha', 'delivery-alpha-fresh' );
		self::assertSame( DeploymentState::QUEUED, $fresh->get_state() );
		self::assertNotSame( $initial->get_id(), $fresh->get_id() );
		$claimed_beta  = $this->repository->claim_next();
		$claimed_fresh = $this->repository->claim_next();
		self::assertSame( array( $mixed[0]->get_id(), $fresh->get_id() ), array( $claimed_beta?->get_id(), $claimed_fresh?->get_id() ) );
	}

	#[TestWith( array( 'finish' ), 'finish into needs_attention' )]
	#[TestWith( array( 'reconcile' ), 'post-fence reconciliation' )]
	public function test_entering_needs_attention_drains_preexisting_queued_webhooks( string $path ): void {
		if ( 'finish' === $path ) {
			$this->use_activity_repository( configured_max_attempt_rows: 200 );
		}
		$first  = $this->webhook( 'alpha', 'delivery-alpha-1' );
		$second = $this->webhook( 'alpha', 'delivery-alpha-2' );
		$other  = 'finish' === $path ? $this->webhook( 'beta', 'delivery-beta-1' ) : null;
		self::assertSame( $first->get_id(), $this->repository->claim_next()?->get_id() );
		if ( 'finish' === $path ) {
			$attention = $this->finish_attempt( $first->get_id(), DeploymentOutcome::CODE_RESTORATION_UNCERTAIN );
		} else {
			$this->repository->mark_mutation_started( $first->get_id() );
			$attention = $this->repository->reconcile_confirmed_stopped( $first->get_id() );
		}
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $attention->get_state() );
		$this->assert_drained_as_stale( $second->get_id() );
		if ( null !== $other ) {
			self::assertSame( DeploymentState::QUEUED, $this->repository->find_exact( $other->get_id() )?->get_state() );
			self::assertSame( array( 'failed', DeploymentOutcome::CODE_STALE_EVENT ), array( $this->database->activity_rows[1]['status'], $this->database->activity_rows[1]['reason'] ) );
			// Even after Allow retry, the drained webhook is never replayed.
			$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
			self::assertSame( $other->get_id(), $this->repository->claim_next()?->get_id() );
			self::assertNull( $this->repository->claim_next() );
		}
	}

	public function test_resolve_needs_attention_defensively_drains_pre_upgrade_queued_rows(): void {
		$first = $this->webhook( 'legacy', 'delivery-legacy-1' );
		self::assertSame( $first->get_id(), $this->repository->claim_next()?->get_id() );
		$attention = $this->finish_attempt( $first->get_id(), DeploymentOutcome::CODE_INTERRUPTED );
		// Simulate a pre-upgrade site that already had a queued row sitting behind unresolved needs_attention.
		$this->database->rows[] = array_replace(
			$this->database->rows[0],
			array(
				'id'             => 2,
				'correlation_id' => str_repeat( 'c', 32 ),
				'delivery_id'    => 'delivery-legacy-stale',
				'state'          => DeploymentState::QUEUED->value,
				'outcome_code'   => null,
				'finished_at'    => null,
			)
		);
		// Defense-in-depth fences keep the legacy row blocked before Allow retry.
		self::assertNull( $this->repository->earliest_queued_at() );
		self::assertNull( $this->repository->claim_next() );
		// Allow retry defensively drains the legacy queued row so it can never replay later.
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		$this->assert_drained_as_stale( 2 );
		self::assertNull( $this->repository->earliest_queued_at() );
		self::assertNull( $this->repository->claim_next() );
	}

	public function test_package_history_locks_use_universal_ascending_order_before_row_locks(): void {
		// 1-2. Manual and webhook admissions lock package_history ascending without state predicates.
		$this->database->queries = array();
		$manual                  = $this->manual( 'lock-order-manual' );
		$this->assert_ascending_package_locks( 'admit_and_claim_manual' );
		$this->finish_attempt( $manual->get_id(), DeploymentOutcome::CODE_DEPLOYED );

		$this->database->queries = array();
		$first                   = $this->webhook( 'lock-order', 'delivery-lock-1' );
		$this->assert_ascending_package_locks( 'admit_webhook_batch' );

		// 3-5. Claiming, finishing into needs_attention, and resolving lock package_history ascending before row writes.
		$this->database->queries = array();
		self::assertSame( $first->get_id(), $this->repository->claim_next()?->get_id() );
		$this->assert_ascending_package_locks( 'claim_next' );

		$queued_behind           = $this->webhook( 'lock-order', 'delivery-lock-2' );
		$this->database->queries = array();
		$attention               = $this->finish_attempt( $first->get_id(), DeploymentOutcome::CODE_RESTORATION_UNCERTAIN );
		$this->assert_ascending_package_locks( 'finish(needs_attention)', expect_read_committed: true );
		self::assertSame( DeploymentState::FAILED, $this->repository->find_exact( $queued_behind->get_id() )?->get_state() );

		$this->database->queries = array();
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		$this->assert_ascending_package_locks( 'resolve_needs_attention', expect_read_committed: true );

		// 6. Reconciling a stopped running attempt locks package_history ascending under READ COMMITTED even when queued.id < incident.id.
		$older_queued   = $this->webhook( 'lock-order-reconcile', 'delivery-reconcile-1' );
		$later_incident = $this->webhook( 'lock-order-reconcile', 'delivery-reconcile-2' );
		$last_index     = array_key_last( $this->database->rows );
		self::assertNotNull( $last_index );
		$this->database->rows[ $last_index ]['state']               = DeploymentState::RUNNING->value;
		$this->database->rows[ $last_index ]['mutation_started_at'] = '2026-07-19 00:00:00';
		$this->database->queries                                    = array();
		$reconciled = $this->repository->reconcile_confirmed_stopped( $later_incident->get_id() );
		$this->assert_ascending_package_locks( 'reconcile_confirmed_stopped', expect_read_committed: true );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $reconciled->get_state() );
		$this->assert_drained_as_stale( $older_queued->get_id() );

		// 7. Missing package hints fail closed before starting a transaction or mutating storage.
		foreach ( array( array( 'finish', fn () => $this->finish_attempt( 999999, DeploymentOutcome::CODE_INTERRUPTED ) ), array( 'reconcile', fn () => $this->repository->reconcile_confirmed_stopped( 999999 ) ), array( 'resolve', fn () => $this->repository->resolve_needs_attention( 999999, str_repeat( 'a', 32 ), 7 ) ) ) as [ $label, $missing_call ] ) {
			$this->database->queries = array();
			self::assert_storage_failure( $missing_call, $label );
			self::assertNotContains( 'START TRANSACTION', $this->recorded_queries(), $label );
		}

		// 8. A package-key mismatch after package_key_hint() fails closed BEFORE any UPDATE runs.
		$raced_running                = $this->manual( 'lock-order-mismatch' );
		$this->database->queries      = array();
		$this->database->before_query = function ( string $query ): void {
			if ( 'START TRANSACTION' === $query ) {
				$this->database->before_query = null;
				$this->database->rows[ (int) array_key_last( $this->database->rows ) ]['package_slug'] = 'mutated-slug';
			}
		};
		try {
			self::assert_storage_failure( fn () => $this->finish_attempt( $raced_running->get_id(), DeploymentOutcome::CODE_INTERRUPTED ) );
			self::assertSame( array(), array_filter( $this->recorded_queries(), static fn ( string $q ): bool => str_starts_with( $q, 'UPDATE `wp_ran_booster_deployment_attempts`' ) ) );
		} finally {
			$this->database->before_query = null;
		}
	}

	public function test_capacity_reservation_locks_package_history_before_primary_pruning_without_queue_scans(): void {
		$this->seed_state( 202, DeploymentState::SUCCEEDED );
		// Make the first two rows aged while keeping 200 fresh rows so both aged and overflow pruning run.
		$this->database->rows[0]['created_at'] = '2026-06-01 00:00:00';
		$this->database->rows[1]['created_at'] = '2026-06-01 00:00:01';
		$this->database->queries               = array();

		$attempt = $this->webhook( 'cross-pkg-b', 'delivery-cross-pkg-b' );
		self::assertSame( DeploymentState::QUEUED, $attempt->get_state() );
		self::assertCount( 200, $this->database->rows );
		$retained_ids = $this->row_ids();
		foreach ( array( 1, 2, 3 ) as $pruned_id ) {
			self::assertNotContains( $pruned_id, $retained_ids );
		}
		self::assertContains( 4, $retained_ids );

		$queries       = $this->recorded_queries();
		$count_query   = "SELECT COUNT(*) AS total FROM `wp_ran_booster_deployment_attempts` FORCE INDEX (package_history) WHERE package_type >= '' FOR UPDATE";
		$primary_prune = 'SELECT id FROM `wp_ran_booster_deployment_attempts` USE INDEX (PRIMARY)';
		$deletes       = array_values( array_filter( $queries, static fn ( string $q ): bool => str_starts_with( $q, 'DELETE FROM `wp_ran_booster_deployment_attempts`' ) ) );
		foreach ( $deletes as $index => $delete_query ) {
			self::assertStringContainsString( 'WHERE id IN (', $delete_query, 'delete#' . $index );
			self::assertStringNotContainsString( 'ORDER BY created_at', $delete_query, 'delete#' . $index );
		}
		self::assertCount( 2, $deletes );

		$assert_order = static function ( array $indices, string $label = '' ): void {
			$previous = null;
			foreach ( $indices as $idx ) {
				self::assertNotNull( $idx, $label );
				if ( null !== $previous ) {
					self::assertLessThan( $idx, $previous, $label );
				}
				$previous = $idx;
			}
		};
		$assert_order(
			array(
				self::last_query_index( $queries, $count_query ),
				self::last_query_index( $queries, "WHERE provider = 'gh' AND delivery_id = 'delivery-cross-pkg-b' ORDER BY package_type, package_slug FOR UPDATE" ),
				self::last_query_index( $queries, "WHERE package_type = 'plugin' AND package_slug = 'cross-pkg-b' ORDER BY created_at ASC, id ASC FOR UPDATE" ),
				self::last_query_index( $queries, $primary_prune, 'AND created_at <' ),
				self::last_query_index( $queries, $primary_prune, 'LIMIT 1 FOR UPDATE' ),
			)
		);

		// Manual single and batch admissions also acquire the table-wide package_history lock before per-package scans.
		foreach ( array( array( 'manual_single', fn () => $this->manual( 'manual-lock-order' ) ), array( 'manual_batch', fn () => $this->repository->admit_manual_batch( array( $this->manual_target( 'batch-lock-order' ) ) ) ) ) as [ $label, $admit ] ) {
			$this->database->queries = array();
			$admit();
			$recorded = $this->recorded_queries();
			$assert_order( array( self::last_query_index( $recorded, $count_query ), self::last_query_index( $recorded, 'ORDER BY created_at ASC, id ASC FOR UPDATE' ), self::first_query_index( $recorded, $primary_prune ) ), $label );
		}
	}

	public function test_pre_commit_innodb_deadlocks_retry_and_exhaust_cleanly(): void {
		// 1. wpdb-style 1213 deadlock on insert retries cleanly and succeeds on attempt 3 without double-logging.
		$this->with_log_capture(
			function (): void {
				$this->database->deadlock_inserts_remaining = 2;
				$this->database->queries                    = array();

				$attempt = $this->webhook( 'deadlock-retry', 'delivery-deadlock-retry' );

				self::assertSame( DeploymentState::QUEUED, $attempt->get_state() );
				self::assertCount( 1, $this->database->rows );
				$this->assert_transaction_counts( 3, 2, 1 );
				self::assertCount( 1, $this->captured_log_lines() );
			}
		);

		// 2. Thrown SQLSTATE 40001 / 1213 Throwable on UPDATE retries cleanly and succeeds on attempt 2.
		$this->database->queries             = array();
		$this->database->fail_query_contains = 'UPDATE `wp_ran_booster_deployment_attempts`';
		$this->database->query_failure       = new RuntimeException( 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock', 40001 );
		self::assertSame( DeploymentState::RUNNING, $this->repository->claim_next()?->get_state() );
		$this->assert_transaction_counts( 2, 1, 1 );

		// 3. Exhausting all 4 pre-commit deadlock attempts fails closed.
		$this->database->queries                    = array();
		$this->database->deadlock_inserts_remaining = 4;
		self::assert_storage_failure( fn () => $this->webhook( 'deadlock-exhausted', 'delivery-deadlock-exhausted' ), expected_message: DeploymentStorageFailure::unavailable()->getMessage() );
		$this->assert_transaction_counts( 4, 4, 0 );
	}

	#[TestWith( array( 'commit' ), 'commit failure with deadlock text' )]
	#[TestWith( array( 'insert_dup_1213' ), 'duplicate-key error containing 1213 on insert' )]
	#[TestWith( array( 'update_dup_1213' ), 'duplicate-key exception containing 1213 on update' )]
	public function test_commit_and_non_deadlock_failures_never_retry( string $mode ): void {
		if ( 'commit' === $mode ) {
			$this->database->fail_commit  = true;
			$this->database->before_query = function ( string $query ): void {
				if ( 'COMMIT' === $query ) {
					$this->database->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
				}
			};
			self::assert_storage_failure( fn () => $this->webhook( 'commit-no-retry', 'delivery-commit-no-retry' ), expected_message: DeploymentStorageFailure::transaction_commit_failed()->getMessage() );
			$this->assert_transaction_counts( 1, 1, 1 );
			return;
		}

		if ( 'insert_dup_1213' === $mode ) {
			$this->database->fail_insert = true;
			$this->database->last_error  = "Duplicate entry 'delivery-1213' for key 'delivery'";
			self::assert_storage_failure( fn () => $this->webhook( 'non-deadlock', 'delivery-1213' ) );
			self::assertSame( 1, $this->query_count( 'START TRANSACTION' ) );
			return;
		}

		self::assertSame( DeploymentState::QUEUED, $this->webhook( 'dup-1213', 'delivery-1213-queued' )->get_state() );
		$this->database->queries             = array();
		$this->database->fail_query_contains = 'UPDATE `wp_ran_booster_deployment_attempts`';
		$this->database->query_failure       = new RuntimeException( "Duplicate entry 'delivery-1213' for key 'delivery'" );
		$exception                           = self::assert_throws_exact( RuntimeException::class, fn () => $this->repository->claim_next() );
		self::assertStringContainsString( 'delivery-1213', $exception->getMessage() );
		self::assertSame( 1, $this->query_count( 'START TRANSACTION' ) );
	}

	public function test_rapid_same_package_webhooks_run_sequentially_and_never_concurrently(): void {
		$first         = $this->webhook( 'alpha', 'delivery-alpha-1' );
		$second        = $this->webhook( 'alpha', 'delivery-alpha-2' );
		$claimed_first = $this->repository->claim_next();
		self::assertSame( $first->get_id(), $claimed_first?->get_id() );
		self::assertSame( DeploymentState::RUNNING, $claimed_first->get_state() );
		// While the first attempt is running, the second stays queued and does not prompt cron.
		self::assertNull( $this->repository->earliest_queued_at() );
		self::assertNull( $this->repository->claim_next() );
		self::assertSame( DeploymentState::QUEUED, $this->repository->find_exact( $second->get_id() )?->get_state() );
		// Once the first finishes cleanly, the second becomes eligible and claimable.
		$this->finish_attempt( $claimed_first->get_id(), DeploymentOutcome::CODE_DEPLOYED );
		self::assertNotNull( $this->repository->earliest_queued_at() );
		$claimed_second = $this->repository->claim_next();
		self::assertSame( $second->get_id(), $claimed_second?->get_id() );
		self::assertSame( DeploymentState::RUNNING, $claimed_second->get_state() );
	}

	public function test_concurrent_claim_transaction_rechecks_running_fence_after_hint_read(): void {
		$first  = $this->webhook( 'alpha', 'delivery-alpha-1' );
		$second = $this->webhook( 'alpha', 'delivery-alpha-2' );
		$other  = $this->webhook( 'beta', 'delivery-beta-1' );
		// Simulate another worker claiming $first after this worker already read its unlocked hints.
		$raced                        = false;
		$this->database->before_query = function ( string $query ) use ( &$raced ): void {
			if ( ! $raced && 'START TRANSACTION' === $query ) {
				$raced                            = true;
				$this->database->rows[0]['state'] = DeploymentState::RUNNING->value;
			}
		};
		try {
			$claimed = $this->repository->claim_next();
		} finally {
			$this->database->before_query = null;
		}
		self::assertTrue( $raced );
		self::assertSame( $other->get_id(), $claimed?->get_id() );
		self::assertSame( DeploymentState::RUNNING, $this->repository->find_exact( $first->get_id() )?->get_state() );
		self::assertSame( DeploymentState::QUEUED, $this->repository->find_exact( $second->get_id() )?->get_state() );
		self::assertContains( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $this->database->queries );
	}

	public function test_blocked_package_does_not_starve_other_packages_or_other_package_types(): void {
		$clock            = new DateTimeImmutable( self::DEFAULT_TIME );
		$this->repository = $this->new_repository(
			clock: static function () use ( &$clock ): DateTimeImmutable {
				return $clock;
			},
			random_bytes: $this->deterministic_random_bytes(),
			configured_max_attempt_rows: 200
		);

		$running = $this->webhook( 'shared', 'delivery-shared-1' );
		self::assertNotNull( $this->repository->claim_next() );
		$clock                = new DateTimeImmutable( '2026-07-19 00:01:00 UTC' );
		$blocked_plugin_queue = $this->webhook( 'shared', 'delivery-shared-2' );
		$clock                = new DateTimeImmutable( '2026-07-19 00:02:00 UTC' );
		$unblocked_theme      = $this->webhook( 'shared', 'delivery-shared-theme', 'theme' );
		$clock                = new DateTimeImmutable( '2026-07-19 00:03:00 UTC' );
		$unblocked_other_plug = $this->webhook( 'other', 'delivery-other-1' );

		// earliest_queued_at skips the plugin row blocked by running (00:01:00) and picks the unblocked theme (00:02:00), then the other plugin (00:03:00).
		foreach ( array( array( '2026-07-19 00:02:00', $unblocked_theme->get_id() ), array( '2026-07-19 00:03:00', $unblocked_other_plug->get_id() ) ) as [ $expected_time, $expected_id ] ) {
			self::assertSame( $expected_time, $this->repository->earliest_queued_at()?->format( 'Y-m-d H:i:s' ) );
			self::assertSame( $expected_id, $this->repository->claim_next()?->get_id() );
		}

		// Only the blocked plugin row remains queued, so neither wakeup nor claim proceeds.
		self::assertNull( $this->repository->earliest_queued_at() );
		self::assertNull( $this->repository->claim_next() );
		self::assertSame( DeploymentState::QUEUED, $this->repository->find_exact( $blocked_plugin_queue->get_id() )?->get_state() );
		self::assertSame( DeploymentState::RUNNING, $this->repository->find_exact( $running->get_id() )?->get_state() );
	}

	public function test_resolved_ref_fence_and_terminal_outcome_are_written_and_read_back(): void {
		$running  = $this->manual( 'example' );
		$resolved = $this->repository->record_resolved_ref( $running->get_id(), str_repeat( 'a', 40 ) );
		$fenced   = $this->repository->mark_mutation_started( $running->get_id() );
		$finished = $this->finish_attempt( $running->get_id(), DeploymentOutcome::CODE_DEPLOYED );

		self::assertSame( str_repeat( 'a', 40 ), $resolved->safe_data()['resolved_ref'] );
		self::assertInstanceOf( DeploymentAttempt::class, $fenced );
		self::assertNotNull( $fenced->safe_data()['mutation_started_at'] );
		self::assertSame( DeploymentState::SUCCEEDED, $finished->get_state() );
		self::assertSame( 'deployed', $finished->get_outcome()?->get_code() );
	}

	#[DataProvider( 'working_copy_terminal_cases' )]
	public function test_working_copy_fact_requires_the_same_running_snapshot_and_authority( string $change ): void {
		$this->use_activity_repository( time: '2026-11-17 00:00:00 UTC' );
		$this->webhook( 'example' );
		$running = $this->repository->claim_next();
		self::assertNotNull( $running );
		$observation = $running;
		if ( 'adoption' === $change ) {
			$this->database->management_rows['example']['repository'] = 'org/changed';
		} elseif ( 'correlation' === $change ) {
			$this->database->rows[0]['correlation_id'] = str_repeat( 'f', 32 );
		} elseif ( 'request' === $change ) {
			$this->mutate_request_json( 0, 'configured_branch', 'changed' );
		} elseif ( 'fence' === $change ) {
			$this->repository->mark_mutation_started( $running->get_id() );
		} elseif ( 'observation' === $change ) {
			$observation = $this->manual( 'other' );
		} elseif ( 'owner' === $change ) {
			$this->finish_attempt( $running->get_id(), 'preflight_failed' );
		}
		$this->database->fail_commit         = 'commit' === $change;
		$this->database->fail_query_contains = match ( $change ) {
			'activity' => "SET status = 'failed'",
			'write'    => "SET state = 'failed'",
			default    => null,
		};
		$this->database->fail_reads = 'read' === $change;
		$code                       = 'success' === $change ? 'deployed' : 'policy_blocked';
		if ( in_array( $change, array( 'commit', 'activity', 'write', 'owner', 'read', 'correlation' ), true ) ) {
			self::assert_storage_failure( fn () => $this->finish_attempt( $running->get_id(), $code, working_copy_observation: $observation ) );
			self::assertSame( 'owner' === $change ? 'failed' : 'running', $this->database->rows[0]['state'] );
		} else {
			$terminal = $this->finish_attempt( $running->get_id(), $code, working_copy_observation: $observation );
			self::assertSame( $code, $terminal->get_outcome()?->get_code() );
		}
		$facts = json_decode( (string) $this->database->activity_rows[0]['facts'], true );
		self::assertSame( 'valid' === $change ? 'target_is_working_copy' : null, $facts['branch_refusal'] ?? null );
	}

	/** @return iterable<string, array{string}> */
	public static function working_copy_terminal_cases(): iterable {
		foreach ( array( 'valid', 'adoption', 'correlation', 'request', 'fence', 'observation', 'owner', 'success', 'commit', 'activity', 'write', 'read' ) as $case ) {
			yield $case => array( $case );
		}
	}

	#[DataProvider( 'source_completion_cases' )]
	public function test_provider_source_fact_finishes_without_authority_refinement( string $scenario ): void {
		$this->enable_activity_schema();
		$this->repository = $this->new_repository( activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE ) );
		if ( 'install' === $scenario ) {
			$running = $this->manual( 'example' );
		} else {
			$this->webhook( 'example' );
			$running = $this->repository->claim_next();
		}
		self::assertNotNull( $running );
		$this->database->authority_reads               = 0;
		$this->database->queries                       = array();
		$this->database->selection->selection->queries = array();
		if ( 'selection throw' === $scenario ) {
			$this->database->selection->on_active_read = static fn () => throw new RuntimeException( 'Selection read must not run during provider settlement.' );
		} elseif ( 'adoption throw' === $scenario ) {
			$this->database->on_management_read = static fn () => throw new RuntimeException( 'Adoption read must not run during provider settlement.' );
		}
		$this->database->fail_commit         = 'commit' === $scenario;
		$this->database->fail_query_contains = 'activity' === $scenario ? "SET status = 'failed'" : null;
		$outcome                             = DeploymentOutcome::from_provider_failure( new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) ) );
		$observation                         = 'unobserved' === $scenario ? null : $running;
		$expects_failure                     = in_array( $scenario, array( 'commit', 'activity' ), true );
		if ( $expects_failure ) {
			self::assert_storage_failure( fn () => $this->repository->finish( $running->get_id(), $outcome, working_copy_observation: $observation ) );
			self::assertSame( 'running', $this->database->rows[0]['state'] );
		} else {
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $this->repository->finish( $running->get_id(), $outcome, working_copy_observation: $observation )->get_outcome()?->get_code() );
		}
		$facts = json_decode( (string) $this->database->activity_rows[0]['facts'], true );
		self::assertSame( $expects_failure ? null : 'abuse_detected', $facts['source_code'] ?? null );
		self::assertSame( 0, $this->database->authority_reads );
		self::assertSame( array(), array_values( array_filter( $this->database->selection->selection->queries, static fn ( string $sql ): bool => str_contains( $sql, 'SELECT' ) ) ) );
		self::assertSame( array(), array_values( array_filter( $this->database->queries, static fn ( string $sql ): bool => str_starts_with( $sql, 'SELECT' ) && str_contains( $sql, '`wp_ran_booster`' ) ) ) );
		self::assertStringNotContainsString( 'abuse_detected', (string) $this->database->rows[0]['request_json'] );
	}

	/** @return iterable<string, array{string}> */
	public static function source_completion_cases(): iterable {
		foreach ( array( 'update', 'install', 'unobserved', 'selection throw', 'adoption throw', 'commit', 'activity' ) as $scenario ) {
			yield $scenario => array( $scenario );
		}
	}

	#[TestWith( array( 'finish' ), 'finish' )]
	#[TestWith( array( 'reconcile' ), 'reconcile_confirmed_stopped' )]
	public function test_tampered_terminal_timestamp_rolls_back_on_readback( string $operation ): void {
		$running                              = $this->manual( 'example' );
		$this->database->tamper_update_column = 'finished_at';
		$this->database->tamper_update_value  = '2026-07-19 00:00:01';

		self::assert_storage_failure(
			'finish' === $operation
				? fn () => $this->finish_attempt( $running->get_id(), DeploymentOutcome::CODE_DEPLOYED )
				: fn () => $this->repository->reconcile_confirmed_stopped( $running->get_id() )
		);
		self::assertSame( DeploymentState::RUNNING, $this->repository->find_exact( $running->get_id() )?->get_state() );
	}

	public function test_read_failures_fail_closed_and_are_not_conflated_with_empty_results(): void {
		self::assertSame( array(), $this->repository->recent_history() );
		$this->database->fail_reads = true;

		foreach ( array( array( 'recent_history', fn () => $this->repository->recent_history() ), array( 'package_activity_summary', fn () => $this->repository->package_activity_summary( 'theme', 'example', 'gh:R_example:' . self::FIXED_UUID ) ) ) as [ $label, $read ] ) {
			self::assert_storage_failure( $read, $label );
		}
	}

	public function test_settlement_fact_tracks_automatic_reconciliation_and_review_rewrites_it(): void {
		$this->enable_activity_schema();
		$activity_connection = new ActivityConnection();
		$this->repository    = $this->new_repository( clock: self::fixed_clock(), random_bytes: $this->deterministic_random_bytes(), activity: new ActivityStore( $activity_connection ) );
		$assert_last_write   = static function ( bool $contains_settled_by ) use ( $activity_connection ): void {
			$write = end( $activity_connection->prepared );
			self::assertIsArray( $write );
			$args = implode( ' ', array_map( 'strval', $write['args'] ) );
			if ( $contains_settled_by ) {
				self::assertStringContainsString( '"deployment_settled_by":"runner_throw"', $args );
			} else {
				self::assertStringNotContainsString( 'deployment_settled_by', $args );
			}
		};
		$this->repository->reconcile_confirmed_stopped( $this->manual( 'auto-before' )->get_id(), runner_throw: true );
		$assert_last_write( true );
		$running = $this->manual( 'auto-after' );
		$this->repository->mark_mutation_started( $running->get_id() );
		$attention = $this->repository->reconcile_confirmed_stopped( $running->get_id(), runner_throw: true );
		$assert_last_write( true );
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 1 );
		$assert_last_write( false );
		$this->repository->reconcile_confirmed_stopped( $this->manual( 'operator' )->get_id() );
		$assert_last_write( false );
	}

	public function test_reconcile_confirmed_stopped_logs_peak_memory_only_for_runner_throw(): void {
		$this->with_log_capture(
			function (): void {
				$this->repository->reconcile_confirmed_stopped( $this->manual( 'runner-stop' )->get_id(), runner_throw: true );
				$this->repository->reconcile_confirmed_stopped( $this->manual( 'operator-stop' )->get_id() );

				$lines = array_values( array_filter( $this->captured_log_lines(), static fn ( string $line ): bool => str_contains( $line, 'attempt reconciled as stopped' ) ) );
				self::assertCount( 2, $lines );
				self::assertSame( 1, preg_match( '/"package_slug":"runner-stop"[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines[0] ), $lines[0] );
				self::assertStringContainsString( '"package_slug":"operator-stop"', $lines[1] );
				self::assertStringNotContainsString( 'peak_memory_mb', $lines[1] );
			}
		);
	}

	#[TestWith( array( 'pre', DeploymentState::FAILED, 'worker_stopped' ), 'pre-fence fails attempt' )]
	#[TestWith( array( 'post', DeploymentState::NEEDS_ATTENTION, 'interrupted' ), 'post-fence requires attention' )]
	#[TestWith( array( 'invalid', null, null ), 'invalid mutation fence fails closed' )]
	public function test_reconciliation_outcome_depends_on_mutation_fence( string $fence, ?DeploymentState $expected_state, ?string $expected_outcome ): void {
		$running = $this->manual( 'example' );
		if ( 'post' === $fence ) {
			$this->repository->mark_mutation_started( $running->get_id() );
		} elseif ( 'invalid' === $fence ) {
			$this->database->rows[0]['mutation_started_at'] = 'not-a-date';
			$this->expectException( DeploymentStorageFailure::class );
			$this->repository->reconcile_confirmed_stopped( $running->get_id() );
			return;
		}
		$result = $this->repository->reconcile_confirmed_stopped( $running->get_id() );

		self::assertSame( $expected_state, $result->get_state() );
		self::assertSame( $expected_outcome, $result->get_outcome()?->get_code() );
	}

	public function test_operator_resolution_requires_exact_correlation_preserves_outcome_and_allows_retry(): void {
		$running = $this->manual( 'example' );
		$this->repository->mark_mutation_started( $running->get_id() );
		$attention = $this->repository->reconcile_confirmed_stopped( $running->get_id() );
		self::assert_storage_failure( fn () => $this->repository->resolve_needs_attention( $attention->get_id(), str_repeat( 'f', 32 ), 7 ) );
		$stored = $this->repository->find_exact( $attention->get_id() );
		self::assertTrue( $stored?->requires_operator_resolution() );
		self::assertNull( $stored->safe_data()['resolved_at'] );

		$failure = self::assert_storage_failure( fn () => $this->manual( 'example' ) );
		self::assertSame( array( $attention->safe_data()['id'], 'needs_attention' ), array( $failure->get_active_attempt()['id'] ?? null, $failure->get_active_attempt()['state'] ?? null ) );

		$resolved = $this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		$retry    = $this->manual( 'example' );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $resolved->get_state() );
		self::assertSame( 'interrupted', $resolved->get_outcome()?->get_code() );
		self::assertSame( array( '2026-07-19 00:00:00', 7 ), array( $resolved->safe_data()['resolved_at'], $resolved->safe_data()['resolved_by'] ) );
		self::assertFalse( $resolved->requires_operator_resolution() );
		self::assertSame( 0, $this->repository->operational_snapshot()['needs_attention'] );
		self::assertSame( DeploymentState::RUNNING, $retry->get_state() );
	}

	public function test_history_is_bounded_newest_first_and_does_not_expose_secrets_or_raw_json(): void {
		foreach ( array( 'first', 'second', 'third' ) as $slug ) {
			$this->manual( $slug );
		}
		$history = $this->repository->recent_history( 2 );
		self::assertSame( array( 'third', 'second' ), array_map( static fn ( DeploymentAttempt $attempt ): string => $attempt->get_request()->package_slug, $history ) );
		foreach ( $history as $attempt ) {
			self::assertArrayNotHasKey( 'request_json', $attempt->safe_data() );
			self::assertArrayNotHasKey( 'delivery_digest', $attempt->safe_data() );
		}
	}

	public function test_package_activity_summary_reads_latest_and_last_success_in_one_bounded_query(): void {
		$successful              = $this->admit_and_finish_manual_update( 'example', DeploymentOutcome::CODE_DEPLOYED, str_repeat( 'a', 40 ) );
		$failed                  = $this->admit_and_finish_manual_update( 'example', DeploymentOutcome::CODE_PREFLIGHT_FAILED );
		$this->database->queries = array();
		$summary                 = $this->repository->package_activity_summary( 'plugin', 'example', 'gh:R_example:' . self::FIXED_UUID );
		self::assertSame( array( $failed->get_id(), $successful->get_id() ), array( $summary['latest']?->get_id(), $summary['last_successful']?->get_id() ) );
		self::assertCount( 1, $this->database->queries );
		self::assertStringContainsString( 'ORDER BY attempts.id DESC LIMIT 3', $this->recorded_queries()[0] );
	}

	public function test_package_activity_summaries_reads_multiple_packages_in_one_batched_query(): void {
		$alpha_ok   = $this->admit_and_finish_manual_update( 'alpha', DeploymentOutcome::CODE_DEPLOYED );
		$alpha_fail = $this->admit_and_finish_manual_update( 'alpha', DeploymentOutcome::CODE_PREFLIGHT_FAILED );
		$beta_ok    = $this->admit_and_finish_manual_update( 'beta', DeploymentOutcome::CODE_DEPLOYED );
		$entry      = static fn ( string $slug, bool $bound = true ): array => array(
			'slug'           => $slug,
			'adoption_token' => $bound ? 'gh:R_' . $slug . ':' . self::FIXED_UUID : null,
		);

		$this->database->queries = array();
		$summaries               = $this->repository->package_activity_summaries(
			'plugin',
			array(
				'alpha/alpha.php' => $entry( 'alpha' ),
				'beta/beta.php'   => $entry( 'beta' ),
				'gamma/gamma.php' => $entry( 'gamma', false ),
			)
		);

		self::assertCount( 1, $this->database->queries );
		foreach ( array( array( 'alpha/alpha.php', $alpha_fail->get_id(), $alpha_ok->get_id() ), array( 'beta/beta.php', $beta_ok->get_id(), $beta_ok->get_id() ), array( 'gamma/gamma.php', null, null ) ) as [ $file, $expected_latest, $expected_success ] ) {
			self::assertSame( $expected_latest, $summaries[ $file ]['latest']?->get_id(), $file . ' latest' );
			self::assertSame( $expected_success, $summaries[ $file ]['last_successful']?->get_id(), $file . ' last_successful' );
		}
	}

	public function test_departed_lifetime_history_cannot_become_current_summary(): void {
		$this->seed_attempts(
			array( 'succeeded', 'failed' ),
			array(
				1 => 'example',
				2 => 'example',
			)
		);
		$this->database->rows[1]['request_json'] = str_replace( self::FIXED_UUID, '22222222-2222-4222-8222-222222222222', (string) $this->database->rows[1]['request_json'] );
		$summary                                 = $this->repository->package_activity_summary( 'plugin', 'example', 'gh:R_example:' . self::FIXED_UUID );
		self::assertSame( 1, $summary['latest']?->get_id() );
		self::assertSame( 1, $summary['last_successful']?->get_id() );
		self::assertCount( 2, $this->repository->recent_history() );
	}

	/** @param class-string<Throwable> $expected_exception */
	#[TestWith( array( 'manual', DeploymentCheckFailure::class ), 'manual' )]
	#[TestWith( array( 'bulk', DeploymentStorageFailure::class ), 'bulk' )]
	#[TestWith( array( 'webhook', DeploymentStorageFailure::class ), 'webhook' )]
	public function test_delayed_admission_cannot_bind_a_replacement_adoption( string $path, string $expected_exception ): void {
		$target                                = $this->manual_target( 'example' );
		$webhook                               = $this->target( 'example' );
		$this->database->management['example'] = 'gh:R_example:22222222-2222-4222-8222-222222222222';

		$failure = self::assert_throws_exact(
			$expected_exception,
			fn () => match ( $path ) {
				'manual' => $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_example', $target['request'], 'main', 'branch', 1 ),
				'bulk'   => $this->repository->admit_manual_batch( array( $target ) ),
				default  => $this->admit_webhook( array( $webhook ), 'delayed', str_repeat( 'd', 64 ) ),
			}
		);
		if ( $failure instanceof DeploymentCheckFailure ) {
			self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome_code );
		}
		self::assertSame( array(), $this->database->rows );
		self::assertContains( 'ROLLBACK', $this->database->queries );
	}

	public function test_recovery_blocks_legacy_work_but_distinguishes_exact_current_targets(): void {
		$this->webhook( 'other' );
		self::assertFalse( $this->repository->has_unresolved_target_attempt( 'plugin', 'example' ) );
		self::assertTrue( $this->repository->has_unresolved_target_attempt( 'plugin', 'other' ) );
		$this->manual( 'legacy' );
		self::assertTrue( $this->repository->has_unresolved_target_attempt( 'plugin', 'example' ) );
	}

	public function test_directory_scope_blocks_queued_siblings_without_affecting_exact_unlink(): void {
		$this->webhook( 'other' );
		foreach ( array( 'target/other.php', 'target/nested/other.php', 'TARGET/other.php' ) as $identifier ) {
			$this->mutate_request_json( 0, 'installed_identifier', $identifier );
			self::assertFalse( $this->repository->has_unresolved_target_attempt( 'plugin', 'target/main.php' ), $identifier );
			self::assertTrue( $this->repository->has_unresolved_target_attempt( 'plugin', 'target/main.php', true ), $identifier );
			self::assertFalse( $this->repository->has_unresolved_target_attempt( 'plugin', 'target-other/main.php', true ), $identifier );
		}
	}

	public function test_recovery_refuses_malformed_or_overflowing_unresolved_candidates(): void {
		$this->webhook( 'other' );
		$this->database->rows[0]['request_json'] = '{}';
		self::assert_storage_failure( fn () => $this->repository->has_unresolved_target_attempt( 'plugin', 'example' ), 'malformed' );

		$this->database->rows = array();
		$this->seed_state( 65, DeploymentState::QUEUED );
		self::assert_storage_failure( fn () => $this->repository->has_unresolved_target_attempt( 'plugin', 'example' ), 'overflow' );
	}

	public function test_stored_deployment_and_activity_timestamps_stay_utc_under_non_utc_timezones(): void {
		$this->enable_activity_schema();
		$previous_timezone = date_default_timezone_get();
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Proves UTC storage is independent of the PHP process timezone.
		date_default_timezone_set( 'America/New_York' );
		try {
			$this->repository = $this->new_repository( activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE ) );
			$before_utc       = gmdate( 'Y-m-d H:i:s' );
			$default_attempt  = $this->manual( 'default-utc' );
			$after_utc        = gmdate( 'Y-m-d H:i:s' );
			foreach ( array( $default_attempt->safe_data()['created_at'], (string) $this->database->activity_rows[0]['sort_at'] ) as $timestamp ) {
				self::assertGreaterThanOrEqual( $before_utc, $timestamp );
				self::assertLessThanOrEqual( $after_utc, $timestamp );
			}
			self::assertSame( $this->database->activity_rows[0]['started_at'], $this->database->activity_rows[0]['sort_at'] );

			// 2026-03-08 02:30:00 UTC is inside the America/New_York DST spring-forward gap.
			$karachi          = new DateTimeZone( 'Asia/Karachi' );
			$eastern          = new DateTimeZone( 'America/New_York' );
			$gh               = ProviderCode::parse( 'gh' );
			$this->repository = $this->new_repository( clock: static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-03-08 07:30:00', $karachi ), activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE ) );
			$queued           = $this->webhook( 'utc-gap', 'delivery-utc-gap' );
			self::assertSame( '2026-03-08 02:30:00', $queued->safe_data()['created_at'] );

			$earliest = $this->repository->earliest_queued_at();
			self::assertInstanceOf( DateTimeImmutable::class, $earliest );
			self::assertSame( 'UTC', $earliest->getTimezone()->getName() );
			self::assertSame( '2026-03-08T02:30:00+00:00', $earliest->format( DATE_ATOM ) );
			$evidence = $this->repository->latest_authenticated_delivery( $gh );
			self::assertNotNull( $evidence );
			self::assertSame( '2026-03-08 02:30:00', $evidence->received_at );
			self::assertSame( array( 'R_utc-gap' => '2026-03-08 02:30:00' ), $this->repository->latest_verified_repository_deliveries( $gh, array( 'R_utc-gap' ) ) );

			$claimed = $this->repository->claim_next();
			self::assertInstanceOf( DeploymentAttempt::class, $claimed );
			$mutating = $this->repository->mark_mutation_started( $claimed->get_id(), new DateTimeImmutable( '2026-03-08 07:31:00', $karachi ) );
			self::assertInstanceOf( DeploymentAttempt::class, $mutating );
			self::assertSame( '2026-03-08 02:31:00', $mutating->safe_data()['mutation_started_at'] );
			self::assertSame( '2026-03-08 02:32:00', $this->finish_attempt( $claimed->get_id(), DeploymentOutcome::CODE_INTERRUPTED, new DateTimeImmutable( '2026-03-07 21:32:00', $eastern ) )->safe_data()['finished_at'] );
			self::assertSame( '2026-03-08 02:33:00', $this->repository->resolve_needs_attention( $claimed->get_id(), $claimed->get_correlation_id(), 9, new DateTimeImmutable( '2026-03-08 07:33:00', $karachi ) )->safe_data()['resolved_at'] );

			$activity_row = $this->database->activity_rows[1] ?? null;
			self::assertIsArray( $activity_row );
			self::assertGreaterThanOrEqual( (string) $activity_row['started_at'], (string) $activity_row['sort_at'] );
			self::assertSame( '2026-03-08 02:33:00', $activity_row['deployment_resolved_at'] );
			$facts = json_decode( (string) $activity_row['facts'], true );
			self::assertIsArray( $facts );
			self::assertSame( array( '2026-03-08 02:31:00', '2026-03-08 02:32:00', '2026-03-08 02:33:00' ), array( $facts['deployment_mutation_started_at'], $facts['deployment_finished_at'], $facts['deployment_resolved_at'] ) );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores the timezone after this isolation test.
			date_default_timezone_set( $previous_timezone );
		}
	}

	public function test_delayed_claim_updates_activity_sort_at_once_without_moving_started_at(): void {
		$this->enable_activity_schema();
		$this->repository = $this->new_repository( activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE ) );
		$queued           = $this->webhook( 'delayed-claim', 'delivery-delayed-claim' );
		self::assertSame( 'queued', $this->database->activity_rows[0]['deployment_state'] );

		// Simulate a 39-minute WP-Cron queue delay before the worker claims the row.
		$this->database->activity_rows[0]['started_at'] = '2026-07-23 10:00:00';
		$this->database->activity_rows[0]['sort_at']    = '2026-07-23 10:00:00';
		$before_claim                                   = gmdate( 'Y-m-d H:i:s' );
		$claimed                                        = $this->repository->claim_next();
		$after_claim                                    = gmdate( 'Y-m-d H:i:s' );

		self::assertInstanceOf( DeploymentAttempt::class, $claimed );
		self::assertSame( $queued->get_id(), $claimed->get_id() );
		self::assertSame( array( 'running', '2026-07-23 10:00:00' ), array( $this->database->activity_rows[0]['deployment_state'], $this->database->activity_rows[0]['started_at'] ) );
		$claimed_sort_at = (string) $this->database->activity_rows[0]['sort_at'];
		self::assertGreaterThanOrEqual( $before_claim, $claimed_sort_at );
		self::assertLessThanOrEqual( $after_claim, $claimed_sort_at );

		// Subsequent progress while already running must preserve the running-claim timestamp.
		$this->database->activity_rows[0]['sort_at'] = '2026-07-23 10:39:00';
		$this->repository->mark_mutation_started( $claimed->get_id(), new DateTimeImmutable( '2026-07-23 10:40:00 UTC' ) );
		self::assertSame( array( '2026-07-23 10:00:00', '2026-07-23 10:39:00' ), array( $this->database->activity_rows[0]['started_at'], $this->database->activity_rows[0]['sort_at'] ) );
	}

	/**
	 * @param (callable(): DateTimeImmutable)|null  $clock
	 * @param (callable(positive-int): string)|null $random_bytes
	 */
	private function new_repository( ?object $database = null, string $table_name = self::ATTEMPTS_TABLE, ?callable $clock = null, ?callable $random_bytes = null, ?Database $database_lifecycle = null, mixed $configured_max_attempt_rows = null, ?ActivityStore $activity = null ): DeploymentAttemptRepository {
		return new DeploymentAttemptRepository( $database ?? $this->database, $table_name, $clock, $random_bytes, $database_lifecycle ?? $this->database_lifecycle, $configured_max_attempt_rows, $activity );
	}

	private function repository_with_maximum( mixed $maximum_rows = null, ?Database $database_lifecycle = null ): DeploymentAttemptRepository {
		return $this->new_repository( clock: self::fixed_clock(), random_bytes: $this->deterministic_random_bytes(), database_lifecycle: $database_lifecycle, configured_max_attempt_rows: $maximum_rows );
	}

	private function use_activity_repository( ?wpdb $activity_connection = null, string $time = self::DEFAULT_TIME, mixed $configured_max_attempt_rows = null ): void {
		$this->enable_activity_schema();
		$this->repository = $this->new_repository( clock: self::fixed_clock( $time ), random_bytes: null !== $configured_max_attempt_rows ? $this->deterministic_random_bytes() : null, configured_max_attempt_rows: $configured_max_attempt_rows, activity: new ActivityStore( $activity_connection ?? $this->database, self::ACTIVITY_TABLE ) );
	}

	/** @return callable(): DateTimeImmutable */
	private static function fixed_clock( string $time = self::DEFAULT_TIME ): callable {
		return static fn (): DateTimeImmutable => new DateTimeImmutable( $time );
	}

	/** @return callable(positive-int): string */
	private function deterministic_random_bytes(): callable {
		return fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length );
	}

	private function enable_activity_schema(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
	}

	/** @param callable(): mixed $operation */
	private static function assert_storage_failure( callable $operation, string $label = '', ?string $expected_message = null ): DeploymentStorageFailure {
		return self::assert_throws_exact( DeploymentStorageFailure::class, $operation, $label, $expected_message );
	}

	private static function activity_release_check_row( string $correlation ): object {
		return (object) array(
			'correlation'      => $correlation,
			'operation'        => 'release.check',
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => 'other/other.php',
			'status'           => 'succeeded',
			'stage'            => '',
			'reason'           => 'no_candidates',
			'actor'            => '0',
			'started_at'       => '2026-11-27 00:00:00',
			'completed_at'     => ActivityConnection::WRITTEN,
			'facts'            => '[]',
			'provenance'       => 'core',
		);
	}

	/** The shared fixture does not answer the announcement's read; this serves it from the fixture's rows. */
	private function activity_reading_connection(): wpdb {
		$database                       = $this->database;
		$connection                     = new InMemoryWpdb();
		$connection->handle_prepare     = static fn ( string $query, array $args ): string => (string) $database->prepare( $query, ...$args );
		$connection->handle_get_row     = static fn ( string $query ): mixed => $database->get_row( $query );
		$connection->handle_insert      = static fn ( string $table, array $data ): int|false => $database->insert( $table, $data );
		$connection->handle_get_results = static function ( string $query ) use ( $database ): mixed {
			if ( 1 !== preg_match( "/^SELECT correlation,operation,.* WHERE correlation = '([a-f0-9]{32})'$/", $query, $match ) ) {
				return $database->get_results( $query );
			}
			$rows = array_values( array_filter( $database->activity_rows, static fn ( array $row ): bool => $row['correlation'] === $match[1] ) );
			return array_map(
				// The fixture never sets unwritten columns.
				static fn ( array $row ): object => (object) ( $row + array(
					'stage'        => '',
					'reason'       => '',
					'completed_at' => null,
				) ),
				$rows
			);
		};
		$connection->handle_query       = static function ( string $sql ) use ( $database ): int|bool {
			// The fixture does not evaluate the completing write's completion-time condition.
			if ( 1 === preg_match( "/^(.+ WHERE correlation = '([a-f0-9]{32})' AND status = 'incomplete') AND completed_at IS NULL$/", $sql, $match ) ) {
				foreach ( $database->activity_rows as $row ) {
					if ( $row['correlation'] === $match[2] && null !== ( $row['completed_at'] ?? null ) ) {
						return 0;
					}
				}
				$sql = $match[1];
			}
			return $database->query( $sql );
		};
		return $connection;
	}

	/** @param callable(): void $callback */
	private function with_log_capture( callable $callback ): void {
		$this->start_log_capture();
		try {
			$callback();
		} finally {
			$this->stop_log_capture();
		}
	}

	private function reconnect_on_query( string $target_query, bool $prefix = false ): void {
		$this->database->before_query = function ( string $query ) use ( $target_query, $prefix ): void {
			if ( $prefix ? str_starts_with( $query, $target_query ) : $target_query === $query ) {
				$this->database->before_query = null;
				$this->database->reconnect();
			}
		};
	}

	private function mutate_request_json( int $row_index, string $key, mixed $value ): void {
		$request = json_decode( (string) $this->database->rows[ $row_index ]['request_json'], true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $request );
		$request[ $key ] = $value;
		$encoded         = wp_json_encode( $request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		self::assertIsString( $encoded );
		$this->database->rows[ $row_index ]['request_json'] = $encoded;
	}

	/** @param array<int, string> $queries */
	private static function first_query_index( array $queries, string ...$needles ): ?int {
		foreach ( $queries as $index => $query ) {
			foreach ( $needles as $needle ) {
				if ( ! str_contains( $query, $needle ) ) {
					continue 2;
				}
			}
			return $index;
		}
		return null;
	}

	/** @param array<int, string> $queries */
	private static function last_query_index( array $queries, string ...$needles ): ?int {
		return self::first_query_index( array_reverse( $queries, true ), ...$needles );
	}

	private function seed_state( int $count, DeploymentState $state, int $first_id = 1 ): void {
		$this->seed_attempts( array_fill( 0, $count, $state->value ), array(), $first_id );
	}

	/**
	 * @param list<string>       $states
	 * @param array<int, string> $package_slugs
	 */
	private function seed_attempts( array $states, array $package_slugs = array(), int $first_id = 1 ): void {
		foreach ( $states as $offset => $state ) {
			$id      = $first_id + $offset;
			$slug    = $package_slugs[ $id ] ?? 'seed-' . $id;
			$outcome = match ( $state ) {
				DeploymentState::SUCCEEDED->value       => DeploymentOutcome::CODE_NO_CHANGE,
				DeploymentState::FAILED->value          => DeploymentOutcome::CODE_PREFLIGHT_FAILED,
				DeploymentState::NEEDS_ATTENTION->value => DeploymentOutcome::CODE_INTERRUPTED,
				default                                 => null,
			};

			$this->database->rows[] = array(
				'id'                      => $id,
				'correlation_id'          => str_pad( dechex( $id ), 32, '0', STR_PAD_LEFT ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => $slug,
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'provider'                => 'gh',
				'provider_repository_id'  => 'R_' . $slug,
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => $state,
				'mutation_started_at'     => null,
				'outcome_code'            => $outcome,
				'request_json'            => $this->request( $slug )->to_json(),
				'created_at'              => '2026-07-18 00:00:00',
				'finished_at'             => null === $outcome ? null : '2026-07-18 00:01:00',
				'resolved_at'             => null,
				'resolved_by'             => null,
			);
		}
	}

	private function assert_ascending_package_locks( string $operation, bool $expect_read_committed = false ): void {
		$queries = $this->recorded_queries();
		if ( $expect_read_committed ) {
			self::assertContains( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', $queries, $operation );
		}
		$package_lock_index = null;
		$row_lock_index     = null;
		foreach ( $queries as $index => $query ) {
			self::assertStringNotContainsString( 'ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE', $query, $operation . ' must never scan package_history descending under FOR UPDATE.' );
			if ( str_contains( $query, 'package_type =' ) && str_contains( $query, 'package_slug =' ) && str_contains( $query, 'FOR UPDATE' ) ) {
				self::assertStringContainsString( 'ORDER BY created_at ASC, id ASC FOR UPDATE', $query, $operation . ' must lock package_history in ascending order.' );
				self::assertStringNotContainsString( 'state', $query, $operation . ' must omit state predicates on package_history FOR UPDATE so MySQL never selects the queue index.' );
				$package_lock_index ??= $index;
			}
			if ( ( str_contains( $query, 'WHERE id = ' ) && str_contains( $query, 'FOR UPDATE' ) ) || str_starts_with( $query, 'UPDATE `wp_ran_booster_deployment_attempts`' ) ) {
				$row_lock_index ??= $index;
			}
		}
		self::assertNotNull( $package_lock_index, $operation . ' must acquire an ascending package_history lock.' );
		if ( null !== $row_lock_index ) {
			self::assertLessThan( $row_lock_index, $package_lock_index, $operation . ' must lock package_history before locking or updating an individual attempt row.' );
		}
	}

	private function assert_drained_as_stale( int $attempt_id ): void {
		$drained = $this->repository->find_exact( $attempt_id );
		self::assertNotNull( $drained );
		self::assertSame( DeploymentState::FAILED, $drained->get_state() );
		self::assertSame( DeploymentOutcome::CODE_STALE_EVENT, $drained->get_outcome()?->get_code() );
	}

	private function assert_no_pruning_queries(): void {
		$sql = implode( "\n", $this->recorded_queries() );
		self::assertStringNotContainsString( 'USE INDEX (PRIMARY)', $sql );
		self::assertStringNotContainsString( 'DELETE FROM', $sql );
	}

	private function assert_last_query_is_rollback(): void {
		self::assertSame( array( 'ROLLBACK' ), array_slice( $this->recorded_queries(), -1 ) );
	}

	private function query_count( string $sql ): int {
		return count( array_keys( $this->recorded_queries(), $sql, true ) );
	}

	private function assert_transaction_counts( int $starts, int $rollbacks, int $commits ): void {
		self::assertSame( $starts, $this->query_count( 'START TRANSACTION' ), 'START TRANSACTION count' );
		self::assertSame( $rollbacks, $this->query_count( 'ROLLBACK' ), 'ROLLBACK count' );
		self::assertSame( $commits, $this->query_count( 'COMMIT' ), 'COMMIT count' );
	}

	private function assert_commit_checked(): void {
		$tail = array_slice( $this->recorded_queries(), -2 );
		self::assertCount( 2, $tail );
		self::assertSame( 'COMMIT', $tail[0] );
		self::assertStringStartsWith( 'SELECT 1 WHERE @ran_booster_deployment_session', $tail[1] );
	}

	private function finish_attempt( int $id, string $code, ?DateTimeInterface $finished_at = null, ?DeploymentAttempt $working_copy_observation = null ): DeploymentAttempt {
		return $this->repository->finish( $id, DeploymentOutcome::from_code( $code ), $finished_at, $working_copy_observation );
	}

	private function admit_and_finish_manual_update( string $slug, string $outcome_code, ?string $resolved_ref = null ): DeploymentAttempt {
		$attempt = $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_' . $slug, $this->request( $slug ), 'main', 'branch', 1 );
		if ( null !== $resolved_ref ) {
			$this->repository->record_resolved_ref( $attempt->get_id(), $resolved_ref );
		}
		return $this->finish_attempt( $attempt->get_id(), $outcome_code );
	}

	private function manual( string $slug ): DeploymentAttempt {
		return $this->repository->admit_and_claim_manual( 'install', 'plugin', 'gh', 'R_' . $slug, $this->request( $slug, false ), 'main', 'branch', 0 );
	}

	/**
	 * @param list<array{operation: string, package_type: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest}> $targets
	 * @return list<DeploymentAttempt>
	 */
	private function admit_webhook( array $targets, string $delivery_id, ?string $digest = null, string $provider = 'gh' ): array {
		return $this->repository->admit_webhook_batch( $provider, $delivery_id, $digest ?? hash( 'sha256', $delivery_id ), $targets );
	}

	private function webhook( string $slug, ?string $delivery_id = null, string $type = 'plugin' ): DeploymentAttempt {
		return $this->admit_webhook( array( $this->target( $slug, $type ) ), $delivery_id ?? 'delivery-' . $slug )[0];
	}

	/** @return array{operation: string, package_type: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest} */
	private function target( string $slug, string $type = 'plugin' ): array {
		return array(
			'operation'               => 'update',
			'package_type'            => $type,
			'provider_repository_id'  => 'R_' . $slug,
			'requested_ref'           => str_repeat( 'a', 40 ),
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'request'                 => $this->request( $slug ),
		);
	}

	/** @return array{package_type: string, provider: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest} */
	private function manual_target( string $slug, string $type = 'plugin' ): array {
		$target = $this->target( $slug, $type );
		unset( $target['operation'] );
		$target['provider']      = 'gh';
		$target['requested_ref'] = 'main';
		return $target;
	}

	private function request( string $slug, bool $bound = true ): DeploymentRequest {
		$provider = 'bitbucket' === $slug ? 'bb' : 'gh';
		$token    = $provider . ':R_' . $slug . ':' . self::FIXED_UUID;
		if ( $bound ) {
			$this->database->management[ $slug ]      = $token;
			$this->database->management_rows[ $slug ] = array(
				'provider'               => $provider,
				'provider_repository_id' => 'R_' . $slug,
				'repository'             => 'org/' . $slug,
				'branch'                 => 'main',
				'private'                => 1,
				'credential_id'          => 'profile_1',
				'subdirectory'           => null,
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
				'source'                 => 'branch',
				'source_revision'        => 1,
			);
		}
		return new DeploymentRequest( 'org/' . $slug, 'profile_1', true, 'main', $slug, null, DeploymentPolicy::AUTOMATIC, 1, null, $bound ? $slug : null, $bound ? $token : null );
	}

	/** @return list<mixed> */
	private function row_ids(): array {
		return array_column( $this->database->rows, 'id' );
	}

	/** @return array<string, mixed> */
	private function last_row(): array {
		$row = end( $this->database->rows );
		self::assertIsArray( $row );
		return $row;
	}

	/** @param list<DeploymentAttempt> $attempts */
	private static function last_attempt_id( array $attempts ): int {
		$last = end( $attempts );
		self::assertInstanceOf( DeploymentAttempt::class, $last );
		return $last->get_id();
	}

	/**
	 * Read the recorded SQL again; repository calls add to it.
	 *
	 * @return array<int, string>
	 */
	private function recorded_queries(): array {
		return $this->database->queries;
	}
}
