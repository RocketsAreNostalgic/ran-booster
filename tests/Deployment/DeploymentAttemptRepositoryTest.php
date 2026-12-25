<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use ArrayObject;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderBoundWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\Storage\Database;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Storage\StorageTestWpdb;
use RuntimeException;
use Throwable;
use wpdb;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contract, transaction, and hard-stop fence tests for deployment-attempt persistence. */
final class DeploymentAttemptRepositoryTest extends TestCase {
	private const string ATTEMPTS_TABLE = 'wp_ran_booster_deployment_attempts';
	private const string ACTIVITY_TABLE = 'wp_ran_booster_activity';
	private const string DEFAULT_TIME   = '2026-07-19 00:00:00 UTC';
	private const string FIXED_UUID     = '11111111-1111-4111-8111-111111111111';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $repository;
	private Database $database_lifecycle;
	private int $random_byte = 1;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->database                               = new AttemptRepositoryDatabase();
		$this->database_lifecycle                     = $this->createStub( Database::class );
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		$this->repository                             = $this->repository_with_maximum( 200 );
	}

	/** @return iterable<string, array{string, ?string, string}> */
	public static function announced_deployment_outcomes(): iterable {
		yield 'success' => array( 'deployed', null, 'succeeded' );
		yield 'needs attention' => array( 'interrupted', null, 'needs_attention' );
		yield 'failed commit' => array( 'deployed', 'fail', 'succeeded' );
		yield 'COMMIT on a reconnected session' => array( 'deployed', 'reconnect', 'succeeded' );
	}

	#[DataProvider( 'announced_deployment_outcomes' )]
	public function test_a_deployment_outcome_is_announced_only_after_its_verified_commit( string $code, ?string $commit_failure, string $status ): void {
		$this->enable_activity_schema();
		$this->repository = $this->new_repository(
			clock: self::fixed_clock( '2026-11-27 00:00:00 UTC' ),
			activity: new ActivityStore( $this->activity_reading_connection(), self::ACTIVITY_TABLE )
		);
		$heard            = array();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = function ( array $record ) use ( &$heard ): void {
			$heard[] = array( $record['subject_identity'], $record['status'], $record['reason'], $this->database->in_transaction() );
		};
		try {
			$running                     = $this->manual( 'example' );
			$this->database->fail_commit = 'fail' === $commit_failure;
			if ( 'reconnect' === $commit_failure ) {
				$this->reconnect_on_query( 'COMMIT' );
			}
			if ( null !== $commit_failure ) {
				$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( $code ) ) );
				self::assertSame( array(), $heard );
				// Retrying after an unconfirmed commit announces the outcome once, never the earlier write.
				$this->database->fail_commit = false;
			}
			$this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( $code ) );

			self::assertSame( array( array( 'example', $status, $code, false ) ), $heard );
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'] );
		}
	}

	public function test_a_rollback_never_runs_a_held_listener_and_its_storage_failure_propagates_intact(): void {
		$this->with_failing_activity_listener(
			array(
				array(),
				array(),
				array( self::activity_release_check_row( str_repeat( 'c', 32 ) ) ),
				array( self::activity_release_check_row( str_repeat( 'd', 32 ) ) ),
			),
			function ( DeploymentAttempt $running, ActivityConnection $other, ArrayObject $events ): void {
				// Two outcomes of another operation; the first listener's exception leaves the second queued.
				$store = new ActivityStore( $other, self::ACTIVITY_TABLE );
				self::assertTrue( $store->complete_by_correlation( str_repeat( 'c', 32 ), 'succeeded', 'no_candidates' ) );
				self::assertTrue( $store->complete_by_correlation( str_repeat( 'd', 32 ), 'succeeded', 'no_candidates' ) );
				$this->assert_throws( DomainException::class, static fn () => $store->settle_transaction( true ) );
				$events->append( 'caller' );

				$this->database->fail_commit = true;
				$failure                     = $this->assert_throws(
					DeploymentStorageFailure::class,
					fn () => $this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( 'deployed' ) )
				);
				// The storage failure itself, after its ROLLBACK ran, with no queued listener run in between.
				self::assertNull( $failure->getPrevious() );
				$this->assert_last_query_is_rollback();
				$events->append( 'storage failure' );

				// The still-queued outcome fires when Booster next announces; the rolled-back one never does.
				$this->assert_throws( DomainException::class, static fn () => ActivityStore::announce_held() );
				$events->append( 'caller' );
			},
			array( 'listener c', 'caller', 'storage failure', 'listener d', 'caller' )
		);
	}

	public function test_a_failed_commit_inside_held_work_keeps_its_storage_failure_and_the_earlier_outcome_queued(): void {
		$this->with_failing_activity_listener(
			array( array( self::activity_release_check_row( str_repeat( 'c', 32 ) ) ) ),
			function ( DeploymentAttempt $running, ActivityConnection $other, ArrayObject $events ): void {
				$this->database->fail_commit = true;
				$failure                     = $this->assert_throws(
					DeploymentStorageFailure::class,
					fn () => ActivityStore::announce_after(
						function () use ( $other, $running ): void {
							// An earlier outcome of the same work waits for it to end.
							self::assertTrue( ( new ActivityStore( $other, self::ACTIVITY_TABLE ) )->complete( 1, 'succeeded', 'no_candidates' ) );
							$this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( 'deployed' ) );
						}
					)
				);
				// The storage failure itself, after its ROLLBACK ran, with no listener run while it unwound.
				self::assertNull( $failure->getPrevious() );
				$this->assert_last_query_is_rollback();
				$events->append( 'storage failure' );

				// The earlier outcome stayed queued and fires at Booster's next announcement.
				$this->assert_throws( DomainException::class, static fn () => ActivityStore::announce_held() );
				$events->append( 'caller' );
			},
			array( 'storage failure', 'listener c', 'caller' )
		);
	}

	public function test_an_unmatched_push_is_recorded_once_per_repository_reason_and_hour(): void {
		$this->enable_activity_schema();
		$connection = new ActivityConnection();
		$repository = $this->new_repository( activity: new ActivityStore( $connection, self::ACTIVITY_TABLE ) );
		$keys       = array();
		foreach ( DeploymentCoordinator::UNMATCHED_REASONS as $reason ) {
			$repository->activity_journal()->record_unmatched_push( 'gh', 'owner/example', 'R_example', $reason );
			$row      = $connection->inserted[ count( $connection->inserted ) - 1 ];
			$complete = $connection->prepared[ count( $connection->prepared ) - 1 ];
			self::assertSame( array( 'repository', 'owner/example', null, null, 'webhook.push' ), array( $row['subject_type'], $row['subject_identity'], $row['adoption_token'], $row['purpose'], $row['operation'] ), $reason );
			self::assertStringContainsString( 'SET status = %s, reason = %s', $complete['sql'], $reason );
			self::assertSame( array( 'skipped', 'webhook.unmatched.' . $reason ), array_slice( $complete['args'], 0, 2 ), $reason );
			$keys[ $reason ] = $row['context_key'];
		}
		$expected_reason_count = count( DeploymentCoordinator::UNMATCHED_REASONS );
		self::assertCount( $expected_reason_count, array_unique( $keys ) );

		// A second push in the same hour finds the first entry's skip before insert and executes zero SQL writes.
		$hours                    = array( gmdate( 'YmdH' ) );
		$queries_before           = count( $connection->queries );
		$connection->read_results = array(
			array(
				(object) array(
					'status'     => 'skipped',
					'reason'     => 'webhook.unmatched.branch_mismatch',
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
				),
			),
		);
		$repository->activity_journal()->record_unmatched_push( 'gh', 'owner/example', 'R_example', 'branch_mismatch' );
		$hours[]       = gmdate( 'YmdH' );
		$debounce_read = $connection->prepared[ count( $connection->prepared ) - 1 ];
		self::assertStringContainsString( 'WHERE context_key = %s ORDER BY id DESC LIMIT 1', $debounce_read['sql'] );
		self::assertContains( $debounce_read['args'][0], array_map( static fn ( string $hour ): string => hash( 'sha256', "repository\0owner/example\0\0" . hash( 'sha256', "R_example\0branch_mismatch\0" . $hour ) ), $hours ) );
		$this->assert_single_debounce_read( $connection, $queries_before, $expected_reason_count );

		$repository->activity_journal()->record_unmatched_push( 'gh', 'owner/example', 'R_example', 'not_a_reason' );
		self::assertCount( $expected_reason_count, $connection->inserted );
	}

	public function test_an_operator_fixable_delivery_refusal_is_recorded_once_per_provider_reason_and_hour(): void {
		$this->enable_activity_schema();
		$connection = new ActivityConnection();
		$repository = $this->new_repository( activity: new ActivityStore( $connection, self::ACTIVITY_TABLE ) );
		foreach ( DeploymentCoordinator::REJECTED_DELIVERY_REASONS as $reason ) {
			$repository->activity_journal()->record_rejected_delivery( 'gh', $reason );
			$row      = $connection->inserted[ count( $connection->inserted ) - 1 ];
			$complete = $connection->prepared[ count( $connection->prepared ) - 1 ];
			self::assertSame( array( 'provider', 'gh', null, null, 'webhook.delivery' ), array( $row['subject_type'], $row['subject_identity'], $row['adoption_token'], $row['purpose'], $row['operation'] ), $reason );
			self::assertSame( array( 'rejected', 'webhook.rejected.' . $reason ), array_slice( $complete['args'], 0, 2 ), $reason );
		}
		$recorded = count( DeploymentCoordinator::REJECTED_DELIVERY_REASONS );
		self::assertCount( $recorded, $connection->inserted );

		// A repeat in the same hour finds the first refusal via read-only debounce and executes zero SQL writes.
		$queries_before           = count( $connection->queries );
		$connection->read_results = array(
			array(
				(object) array(
					'status'     => 'rejected',
					'reason'     => 'webhook.rejected.secret_invalid',
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
				),
			),
		);
		$repository->activity_journal()->record_rejected_delivery( 'gh', 'secret_invalid' );
		$this->assert_single_debounce_read( $connection, $queries_before, $recorded );

		// Any sender can cause these, so they never reach Activity.
		foreach ( array( 'signature_mismatch', 'signature_missing', 'signature_malformed', 'scope_mismatch', 'profiles_missing' ) as $reason ) {
			$repository->activity_journal()->record_rejected_delivery( 'gh', $reason );
		}
		self::assertCount( $recorded, $connection->inserted );
	}

	public function test_repeat_degraded_store_hits_execute_zero_sql_writes_against_in_memory_activity_store(): void {
		$this->enable_activity_schema();
		$inner          = new InMemoryActivityConnection();
		$write_counting = new class( $inner ) extends wpdb {
			/** @var list<string> */
			public array $inserts = array();
			/** @var list<string> */
			public array $queries = array();

			public function __construct( private InMemoryActivityConnection $inner ) {}

			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): mixed {
				return $this->inner->prepare( $query, ...$args );
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): mixed {
				unset( $output );
				return $this->inner->get_results( $query );
			}

			/**
			 * @param string               $table
			 * @param array<string, mixed> $data
			 * @param mixed                $format
			 */
			public function insert( $table, $data, $format = null ): mixed {
				unset( $format );
				$this->inserts[] = (string) $table;
				return $this->inner->insert( $table, $data );
			}

			/**
			 * @param string $query
			 * @return int|bool
			 */
			public function query( $query ) {
				$this->queries[] = (string) $query;
				return $this->inner->query( $query );
			}
		};
		$repository     = $this->new_repository( activity: new ActivityStore( $write_counting, self::ACTIVITY_TABLE ) );

		$expected_rows = 0;
		foreach ( DeploymentCoordinator::REJECTED_DELIVERY_REASONS as $reason ) {
			// First hit in the hour records one completed Activity row.
			$repository->activity_journal()->record_rejected_delivery( 'gh', $reason );
			++$expected_rows;
			self::assertCount( $expected_rows, $inner->rows, $reason );
			self::assertCount( $expected_rows, $write_counting->inserts, $reason );
			$queries_after_first = count( $write_counting->queries );

			// Repeat degraded-store hits in the same hour perform zero SQL writes (no INSERT, UPDATE, or DELETE).
			$repository->activity_journal()->record_rejected_delivery( 'gh', $reason );
			$repository->activity_journal()->record_rejected_delivery( 'gh', $reason );
			self::assertCount( $expected_rows, $inner->rows, $reason );
			self::assertCount( $expected_rows, $write_counting->inserts, 'Repeat degraded-store hit must not INSERT: ' . $reason );
			self::assertCount( $queries_after_first, $write_counting->queries, 'Repeat degraded-store hit must not UPDATE or DELETE: ' . $reason );
		}

		// Unreadable Activity history also fails closed with zero SQL writes.
		$inserts_before    = count( $write_counting->inserts );
		$queries_before    = count( $write_counting->queries );
		$inner->fail_reads = true;
		$repository->activity_journal()->record_rejected_delivery( 'bb', 'secret_store_unavailable' );
		self::assertCount( $inserts_before, $write_counting->inserts );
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
		$this->repository                        = $this->new_repository(
			clock: self::fixed_clock(),
			random_bytes: $this->deterministic_random_bytes(),
			activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE )
		);
		$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->manual( 'example' ) );
		self::assertSame( array(), $this->database->rows );
		self::assertContains( 'ROLLBACK', $this->database->queries );
	}

	public function test_read_error_is_observed_after_the_query_even_when_rows_are_returned(): void {
		$database   = new class() extends wpdb {
			public string $last_error = 'stale';
			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): string {
				return (string) $query . count( $args );
			}
			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return array{}
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $output );
				TestCase::assertSame( '', $this->last_error );
				$this->last_error = 'query-error-' . (string) $query;
				return array();
			}
		};
		$repository = $this->new_repository( $database, 'wp_attempts' );

		$this->expectException( DeploymentStorageFailure::class );
		$repository->find_exact( 1 );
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
			self::assertSame( $slug, $attempt->get_request()->package_slug );
			self::assertSame( $slug, $this->repository->find_exact( $attempt->get_id() )?->get_request()->package_slug );
			self::assertSame(
				array(
					'latest'          => null,
					'last_successful' => null,
				),
				$this->repository->package_activity_summary( 'plugin', $slug, $token )
			);
			$this->repository->finish( $attempt->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
		}
		$queries = $this->database->queries;
		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->package_activity_summary( 'plugin', str_repeat( 'A', 192 ), $token ),
			DeploymentStorageFailure::invalid_record()->getMessage()
		);
		self::assertSame( $queries, $this->recorded_queries() );
	}

	/** @return iterable<string, array{string}> */
	public static function word_like_package_files(): iterable {
		yield 'CamelCase and date' => array( 'example/ReleaseCandidateBuild202612040001.php' );
		yield 'npm-prefixed word' => array( 'example/npm_updateconfiguration.php' );
	}

	#[DataProvider( 'word_like_package_files' )]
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
			self::assertSame( $request->to_json(), DeploymentRequest::from_json( $request->to_json() )->to_json() );
			$attempt = $this->repository->admit_and_claim_manual( $operation, 'plugin', 'gh', 'R_example', $request, 'task/npm_updateconfiguration', 'branch', 1 );
			$stored  = $this->repository->find_exact( $attempt->get_id() );
			self::assertSame( $request->to_json(), $stored?->get_request()->to_json() );
			$this->repository->finish( $attempt->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
		}
	}

	#[DataProviderExternal( CredentialShapedRefTest::class, 'token_shapes' )]
	public function test_token_shaped_provider_text_is_refused_before_any_write( string $token ): void {
		$request = $this->request( 'example', false );
		foreach ( array(
			fn () => $this->repository->admit_and_claim_manual( 'install', 'plugin', 'gh', $token, $request, 'main', 'branch', 0 ),
			fn () => $this->repository->admit_and_claim_manual( 'install', 'plugin', 'gh', 'R_example', $request, $token, 'branch', 0 ),
			fn () => $this->repository->admit_webhook_batch( 'gh', $token, str_repeat( 'b', 64 ), array( $this->target( 'example' ) ) ),
			fn () => $this->repository->record_resolved_ref( 1, $token ),
		) as $write ) {
			$queries = $this->recorded_queries();
			$this->assert_throws( DeploymentStorageFailure::class, $write, DeploymentStorageFailure::invalid_record()->getMessage() );
			self::assertSame( $queries, $this->recorded_queries() );
		}
	}

	public function test_shared_row_limit_configuration_defaults_and_only_accepts_bounded_integers(): void {
		foreach ( array(
			array( null, true, 2000, 'default' ),
			array( 199, false, 2000, 'configured' ),
			array( 100001, false, 2000, 'configured' ),
			array( '250', false, 2000, 'configured' ),
			array( 250.0, false, 2000, 'configured' ),
			array( true, false, 2000, 'configured' ),
			array( 200, true, 200, 'configured' ),
			array( 250, true, 250, 'configured' ),
			array( 100000, true, 100000, 'configured' ),
		) as list( $configured, $valid, $maximum_rows, $source ) ) {
			self::assertSame(
				array(
					'valid'        => $valid,
					'maximum_rows' => $maximum_rows,
					'source'       => $source,
				),
				$this->repository_with_maximum( $configured )->retention_configuration_status()
			);
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_config_constant_raises_the_attempt_row_limit(): void {
		define( 'RAN_BOOSTER_HISTORY_ROWS', 350 );

		self::assertSame(
			array(
				'valid'        => true,
				'maximum_rows' => 350,
				'source'       => 'configured',
			),
			$this->repository_with_maximum()->retention_configuration_status()
		);
	}

	public function test_single_admission_prunes_existing_overflow_and_the_oldest_tied_terminal_rows(): void {
		$this->seed_attempts( array_fill( 0, 205, DeploymentState::SUCCEEDED->value ) );

		$attempt = $this->manual( 'new-attempt' );

		self::assertSame( DeploymentState::RUNNING, $attempt->get_state() );
		self::assertCount( 200, $this->database->rows );
		$ids = array_column( $this->database->rows, 'id' );
		if ( array() === $ids ) {
			throw new AssertionFailedError( 'Retained deployment rows must expose their IDs.' );
		}
		self::assertSame( 7, min( $ids ) );
		self::assertStringContainsString(
			"SELECT id FROM `wp_ran_booster_deployment_attempts` USE INDEX (PRIMARY) WHERE (state IN ('succeeded','failed') OR (state = 'needs_attention' AND resolved_at IS NOT NULL AND resolved_by IS NOT NULL)) ORDER BY created_at, id LIMIT 6 FOR UPDATE",
			implode( "\n", $this->database->queries )
		);
	}

	public function test_admission_at_one_hundred_ninety_nine_rows_fills_before_the_next_admission_prunes(): void {
		$this->seed_attempts( array_fill( 0, 199, DeploymentState::SUCCEEDED->value ) );

		$this->manual( 'fills-capacity' );

		self::assertCount( 200, $this->database->rows );
		self::assertStringNotContainsString( 'WHERE id IN', implode( "\n", $this->database->queries ) );
		$this->database->queries = array();

		$this->manual( 'requires-pruning' );

		self::assertCount( 200, $this->database->rows );
		self::assertStringContainsString( 'DELETE FROM', implode( "\n", $this->database->queries ) );
	}

	public function test_protected_rows_exhaust_capacity_without_mutation(): void {
		$this->seed_attempts( array_fill( 0, 200, DeploymentState::QUEUED->value ) );
		$before  = $this->database->rows;
		$failure = $this->assert_throws( DeploymentStorageFailure::class, fn () => $this->manual( 'new-attempt' ) );

		self::assertTrue( $failure->is_capacity_exhausted() );
		self::assertStringContainsString( 'Resolve queued, running, or needs-attention deployments', $failure->getMessage() );
		self::assertSame( $before, $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	public function test_age_pruning_is_bounded_and_preserves_active_work_under_capacity(): void {
		$this->seed_attempts( array_fill( 0, 101, DeploymentState::SUCCEEDED->value ) );
		$this->seed_attempts( array( DeploymentState::QUEUED->value, DeploymentState::SUCCEEDED->value ), array(), 102 );
		foreach ( $this->database->rows as &$row ) {
			if ( 103 !== $row['id'] ) {
				$row['created_at'] = '2026-06-01 00:00:00';
			}
		}
		unset( $row );
		$this->manual( 'first' );
		self::assertCount( 4, $this->database->rows );
		self::assertContains( 101, array_column( $this->database->rows, 'id' ) );
		self::assertContains( 102, array_column( $this->database->rows, 'id' ) );
		self::assertContains( 103, array_column( $this->database->rows, 'id' ) );
		$this->manual( 'second' );
		self::assertCount( 4, $this->database->rows );
		self::assertNotContains( 101, array_column( $this->database->rows, 'id' ) );
		self::assertContains( 102, array_column( $this->database->rows, 'id' ) );
	}

	public function test_manual_batch_reserves_only_eligible_rows_and_never_prunes_protected_work(): void {
		$states = array_merge(
			array( DeploymentState::SUCCEEDED->value, DeploymentState::QUEUED->value ),
			array_fill( 0, 198, DeploymentState::RUNNING->value )
		);
		$this->seed_attempts( $states, array( 2 => 'busy' ) );

		$result = $this->repository->admit_manual_batch(
			array(
				$this->manual_target( 'busy' ),
				$this->manual_target( 'available' ),
			)
		);

		self::assertCount( 1, $result['busy'] );
		self::assertCount( 1, $result['admitted'] );
		self::assertCount( 200, $this->database->rows );
		self::assertNotContains( 1, array_column( $this->database->rows, 'id' ) );
		self::assertContains( 2, array_column( $this->database->rows, 'id' ) );
		self::assertSame( 'available', $result['admitted'][0]->get_request()->package_slug );
	}

	public function test_webhook_admission_log_and_return_do_not_expose_delivery_digest(): void {
		$this->with_debug_capture(
			'ran-webhook-log-',
			function ( TemporaryDebugCapture $capture ): void {
				$zero_digest    = hash( 'sha256', 'synthetic zero target delivery' );
				$matched_digest = hash( 'sha256', 'synthetic matched delivery' );
				$provider       = ProviderCode::parse( 'gh' );
				$reader         = new ProviderBoundWebhookDeliveryEvidenceReader( $provider, fn ( ProviderCode $code ) => $this->repository->latest_authenticated_delivery( $code ) );
				$this->repository->admit_webhook_batch( 'gh', 'delivery-empty-log', $zero_digest, array() );
				$zero = $reader->latest_authenticated_delivery();
				self::assertNotNull( $zero );
				self::assertSame(
					array(
						'provider'                => $provider,
						'received_at'             => '2026-07-19 00:00:00',
						'matched_managed_package' => false,
					),
					get_object_vars( $zero )
				);
				self::assertSame( array(), $capture->snapshot()['entries'] );
				$attempts = $this->repository->admit_webhook_batch( 'gh', 'delivery-log', $matched_digest, array( $this->target( 'alpha' ) ) );
				self::assertCount( 1, $attempts );
				self::assertNotContains( $matched_digest, $attempts[0]->safe_data() );
				$matched = $reader->latest_authenticated_delivery();
				self::assertNotNull( $matched );
				self::assertSame(
					array(
						'provider'                => $provider,
						'received_at'             => '2026-07-19 00:00:00',
						'matched_managed_package' => true,
					),
					get_object_vars( $matched )
				);
				self::assertSame( array( '[ran-booster] attempt queued (webhook) {"attempt_id":2,"operation":"update","package_slug":"alpha","provider":"gh","source":"webhook","state":"queued","transition":"new->queued"}' ), array_column( $capture->snapshot()['entries'], 'line' ) );
			}
		);
	}

	public function test_webhook_batch_and_zero_target_acknowledgement_reserve_their_exact_rows(): void {
		$this->seed_attempts( array_fill( 0, 200, DeploymentState::FAILED->value ) );

		$attempts = $this->repository->admit_webhook_batch(
			'gh',
			'delivery-batch',
			hash( 'sha256', 'delivery-batch' ),
			array( $this->target( 'alpha' ), $this->target( 'beta' ) )
		);

		self::assertCount( 2, $attempts );
		self::assertCount( 200, $this->database->rows );
		self::assertNotContains( 1, array_column( $this->database->rows, 'id' ) );
		self::assertNotContains( 2, array_column( $this->database->rows, 'id' ) );

		$this->repository->admit_webhook_batch( 'gh', 'delivery-empty', hash( 'sha256', 'delivery-empty' ), array() );

		self::assertCount( 200, $this->database->rows );
		$last_key = array_key_last( $this->database->rows );
		self::assertNotNull( $last_key );
		self::assertSame( 'delivery', $this->database->rows[ $last_key ]['package_type'] );
	}

	public function test_replay_returns_before_capacity_accounting(): void {
		$this->repository->admit_webhook_batch( 'gh', 'delivery-replay', hash( 'sha256', 'delivery-replay' ), array() );
		$this->seed_attempts( array_fill( 0, 199, DeploymentState::SUCCEEDED->value ), array(), 2 );
		$this->database->queries = array();

		$result = $this->repository->admit_webhook_batch(
			'gh',
			'delivery-replay',
			hash( 'sha256', 'delivery-replay' ),
			array( $this->target( 'newly-managed' ) )
		);

		self::assertSame( array(), $result );
		self::assertCount( 200, $this->database->rows );
		$this->assert_no_pruning_queries();
	}

	public function test_pruning_and_partial_batch_insert_roll_back_together(): void {
		$this->seed_attempts( array_fill( 0, 200, DeploymentState::SUCCEEDED->value ) );
		$before                             = $this->database->rows;
		$this->database->fail_insert_number = 2;

		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->admit_manual_batch(
				array(
					$this->manual_target( 'alpha' ),
					$this->manual_target( 'beta' ),
				)
			)
		);
		self::assertSame( $before, $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	/** @return iterable<string, array{string}> */
	public static function pruning_failure_modes(): iterable {
		yield 'delete' => array( 'delete' );
		yield 'commit' => array( 'commit' );
	}

	#[DataProvider( 'pruning_failure_modes' )]
	public function test_delete_and_commit_failures_restore_pruned_rows( string $failure ): void {
		$this->seed_attempts( array_fill( 0, 200, DeploymentState::SUCCEEDED->value ) );
		$before                              = $this->database->rows;
		$this->database->fail_query_contains = 'delete' === $failure ? 'DELETE FROM' : null;
		$this->database->fail_commit         = 'commit' === $failure;

		$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->manual( $failure . '-failure' ) );
		self::assertSame( $before, $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	public function test_cursor_history_continues_across_more_than_one_hundred_retained_rows(): void {
		$this->repository = $this->repository_with_maximum( 250 );
		$this->seed_attempts( array_fill( 0, 210, DeploymentState::SUCCEEDED->value ) );

		$first    = $this->repository->recent_history( 100 );
		$last_key = array_key_last( $first );
		self::assertNotNull( $last_key );
		$second   = $this->repository->recent_history( 100, $first[ $last_key ]->get_id() );
		$last_key = array_key_last( $second );
		self::assertNotNull( $last_key );
		$third = $this->repository->recent_history( 100, $second[ $last_key ]->get_id() );

		self::assertCount( 100, $first );
		self::assertCount( 100, $second );
		self::assertCount( 10, $third );
		self::assertSame( 210, $first[0]->get_id() );
		$last_key = array_key_last( $third );
		self::assertNotNull( $last_key );
		self::assertSame( 1, $third[ $last_key ]->get_id() );
	}

	public function test_unsupported_database_blocks_attempt_reads_and_admissions_before_table_access(): void {
		$lifecycle_database              = StorageTestWpdb::create();
		$lifecycle_database->server_info = '5.7.44';
		$this->repository                = $this->repository_with_maximum( database_lifecycle: new Database( $lifecycle_database ) );

		$this->assert_blocked_by_unsupported_database( 'unsupported' );
	}

	public function test_lifecycle_safe_state_blocks_attempt_reads_and_admissions_before_table_access(): void {
		$lifecycle = $this->createStub( Database::class );
		$lifecycle->method( 'require_ready' )->willThrowException( new DatabaseLifecycleFailure( failure_reason: 'schema_operation_failed' ) );
		$this->database->fail_reads = true;
		$this->database->queries    = array();
		$this->repository           = $this->repository_with_maximum( database_lifecycle: $lifecycle );

		$this->assert_blocked_by_unsupported_database( 'blocked' );
		self::assertSame( '', $this->database->last_error );
	}

	public function test_manual_admission_rejects_an_existing_active_package_attempt(): void {
		$active  = $this->manual( 'example' );
		$failure = $this->assert_throws( DeploymentStorageFailure::class, fn () => $this->manual( 'example' ) );

		self::assertSame( $active->get_correlation_id(), $failure->get_active_correlation_id() );
		self::assertCount( 1, $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	public function test_insert_and_readback_failures_fail_closed(): void {
		$this->database->fail_insert = true;
		$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->manual( 'insert-failure' ) );
		self::assertCount( 0, $this->database->rows );

		$this->database->fail_insert          = false;
		$this->database->tamper_insert_column = 'request_json';
		$this->database->tamper_insert_value  = '{}';
		$this->expectException( DeploymentStorageFailure::class );
		$this->manual( 'readback-failure' );
	}

	public function test_manual_commit_failure_rolls_back_the_admission(): void {
		$this->database->fail_commit = true;

		$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->manual( 'commit-failure' ) );
		self::assertSame( array(), $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	/** @return iterable<string, array{string, string, string, bool}> */
	public static function tampered_insert_readback_cases(): iterable {
		yield 'unexpected state' => array( 'manual', 'state', 'queued', true );
		yield 'unexpected mutation fence' => array( 'manual', 'mutation_started_at', '2026-07-19 00:00:01', true );
		yield 'changed provider identity' => array( 'manual', 'provider_repository_id', 'R_different', false );
		yield 'changed delivery digest' => array( 'webhook', 'delivery_digest', str_repeat( 'e', 64 ), false );
	}

	#[DataProvider( 'tampered_insert_readback_cases' )]
	public function test_tampered_insert_columns_fail_readback( string $mode, string $column, string $value, bool $assert_inconsistent_and_rollback ): void {
		$this->database->tamper_insert_column = $column;
		$this->database->tamper_insert_value  = $value;

		$call = 'webhook' === $mode
			? fn () => $this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'd', 64 ), array( $this->target( 'example' ) ) )
			: fn () => $this->manual( $assert_inconsistent_and_rollback ? 'corrupt-insert' : 'example' );

		$this->assert_throws(
			DeploymentStorageFailure::class,
			$call,
			$assert_inconsistent_and_rollback ? DeploymentStorageFailure::inconsistent()->getMessage() : null
		);
		self::assertSame( array(), $this->database->rows );
		if ( $assert_inconsistent_and_rollback ) {
			$this->assert_last_query_is_rollback();
		}
	}

	public function test_webhook_batch_is_sorted_and_committed_atomically(): void {
		$attempts = $this->repository->admit_webhook_batch(
			'gh',
			'delivery-1',
			str_repeat( 'd', 64 ),
			array( $this->target( 'zeta', 'theme' ), $this->target( 'alpha', 'plugin' ) )
		);

		self::assertSame( array( 'alpha', 'zeta' ), array_map( static fn ( DeploymentAttempt $attempt ): string => $attempt->get_request()->package_slug, $attempts ) );
		$this->assert_commit_checked();
		// The integration gate exercises this ordering with two real connections whose session default is READ COMMITTED.
		self::assertSame( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $this->database->queries[1] );
		self::assertSame( 'START TRANSACTION', $this->database->queries[2] );
		self::assertStringContainsString( 'ORDER BY package_type, package_slug FOR UPDATE', implode( "\n", $this->database->queries ) );
	}

	public function test_manual_batch_is_sorted_and_committed_as_queued(): void {
		$result = $this->repository->admit_manual_batch(
			array(
				$this->manual_target( 'zeta', 'theme' ),
				$this->manual_target( 'alpha', 'plugin' ),
			)
		);

		self::assertSame( array( 'alpha', 'zeta' ), array_map( static fn ( DeploymentAttempt $attempt ): string => $attempt->get_request()->package_slug, $result['admitted'] ) );
		self::assertSame( array(), $result['busy'] );
		self::assertSame( array( 'manual', 'manual' ), array_column( $this->database->rows, 'source' ) );
		self::assertSame( array( 'queued', 'queued' ), array_column( $this->database->rows, 'state' ) );
		self::assertSame( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $this->database->queries[1] );
		$this->assert_commit_checked();
	}

	public function test_manual_batch_reports_busy_and_admits_the_remaining_target(): void {
		$active                           = $this->manual( 'active' );
		$this->database->rows[0]['state'] = DeploymentState::QUEUED->value;

		$result = $this->repository->admit_manual_batch(
			array(
				$this->manual_target( 'active' ),
				$this->manual_target( 'available' ),
			)
		);

		self::assertCount( 1, $result['busy'] );
		self::assertSame( $active->get_correlation_id(), $result['busy'][0]['correlation_id'] );
		self::assertCount( 1, $result['admitted'] );
		self::assertSame( 'available', $result['admitted'][0]->get_request()->package_slug );
		self::assertCount( 2, $this->database->rows );
	}

	public function test_terminal_manual_history_does_not_block_a_new_batch_attempt(): void {
		$running = $this->manual( 'example' );
		$this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_PREFLIGHT_FAILED ) );

		$result = $this->repository->admit_manual_batch( array( $this->manual_target( 'example' ) ) );

		self::assertCount( 1, $result['admitted'] );
		self::assertSame( array(), $result['busy'] );
	}

	public function test_needs_attention_history_blocks_a_new_batch_attempt(): void {
		$running = $this->manual( 'example' );
		$this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) );
		$this->database->queries = array();

		$result = $this->repository->admit_manual_batch( array( $this->manual_target( 'example' ) ) );

		self::assertSame( array(), $result['admitted'] );
		self::assertCount( 1, $result['busy'] );
		self::assertSame( DeploymentState::NEEDS_ATTENTION->value, $result['busy'][0]['state'] );
		$this->assert_no_pruning_queries();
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
		foreach ( array(
			array( $this->manual_target( 'duplicate' ), $this->manual_target( 'duplicate' ) ),
			array( $release_target ),
		) as $invalid_targets ) {
			$this->assert_throws(
				DeploymentStorageFailure::class,
				fn () => $this->repository->admit_manual_batch( $invalid_targets )
			);
			self::assertSame( array(), $this->recorded_queries() );
		}

		$this->database->fail_insert_number = 2;
		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->admit_manual_batch( array( $this->manual_target( 'alpha' ), $this->manual_target( 'beta' ) ) )
		);
		self::assertSame( array(), $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	public function test_webhook_admission_fails_before_transaction_when_serializable_isolation_is_unavailable(): void {
		$this->database->fail_query_contains = 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE';

		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'd', 64 ), array( $this->target( 'example' ) ) )
		);
		self::assertSame( array( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ), array_slice( $this->database->queries, 1 ) );
		self::assertSame( array(), $this->database->rows );
	}

	public function test_webhook_replay_returns_existing_rows_without_duplicates(): void {
		$targets = array( $this->target( 'example' ) );
		$first   = $this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'd', 64 ), $targets );
		$replay  = $this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'd', 64 ), $targets );

		self::assertSame( $first[0]->get_id(), $replay[0]->get_id() );
		self::assertCount( 1, $this->database->rows );
	}

	public function test_webhook_replay_cannot_add_a_newly_matching_target(): void {
		$first  = $this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'd', 64 ), array( $this->target( 'original' ) ) );
		$replay = $this->repository->admit_webhook_batch(
			'gh',
			'delivery-1',
			str_repeat( 'd', 64 ),
			array( $this->target( 'original' ), $this->target( 'newly-managed' ) )
		);

		self::assertCount( 1, $replay );
		self::assertSame( $first[0]->get_id(), $replay[0]->get_id() );
		self::assertSame( 'original', $replay[0]->get_request()->package_slug );
		self::assertCount( 1, $this->database->rows );
	}

	public function test_different_delivery_digest_rolls_back_without_adding_rows(): void {
		$this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'd', 64 ), array( $this->target( 'existing' ) ) );

		$failure = $this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'e', 64 ), array( $this->target( 'new' ) ) )
		);
		self::assertStringContainsString( 'different authenticated content', $failure->getMessage() );
		self::assertCount( 1, $this->database->rows );
		$this->assert_last_query_is_rollback();
	}

	public function test_second_target_insert_failure_rolls_back_the_whole_batch(): void {
		$this->database->fail_insert_number = 2;

		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->admit_webhook_batch(
				'gh',
				'delivery-1',
				str_repeat( 'd', 64 ),
				array( $this->target( 'alpha' ), $this->target( 'beta' ) )
			)
		);
		self::assertCount( 0, $this->database->rows );
	}

	public function test_commit_failure_rolls_back_and_is_reported_distinctly(): void {
		$this->database->fail_commit = true;

		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'd', 64 ), array( $this->target( 'example' ) ) ),
			'Booster could not commit deployment state.'
		);
		self::assertCount( 0, $this->database->rows );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_reconnected_commit_leaves_finish_retryable(): void {
		$this->enable_activity_schema();
		$this->repository = $this->new_repository(
			clock: self::fixed_clock(),
			activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE )
		);
		$running          = $this->manual( 'example' );
		$outcome          = DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED );

		$this->reconnect_on_query( 'COMMIT' );
		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->finish( $running->get_id(), $outcome ),
			expected_code: DeploymentStorageFailure::transaction_commit_failed()->getCode()
		);
		self::assertSame( 'running', $this->database->rows[0]['state'] );
		self::assertNull( $this->database->rows[0]['finished_at'] );
		self::assertSame( 'incomplete', $this->database->activity_rows[0]['status'] );

		$finished = $this->repository->finish( $running->get_id(), $outcome );
		self::assertSame( DeploymentState::SUCCEEDED, $finished->get_state() );
		self::assertSame( 'succeeded', $this->database->rows[0]['state'] );
		self::assertSame( 'succeeded', $this->database->activity_rows[0]['status'] );
	}

	public function test_reconnect_during_callback_cannot_confirm_autocommitted_write(): void {
		$running = $this->manual( 'example' );
		$this->reconnect_on_query( 'UPDATE `wp_ran_booster_deployment_attempts`', prefix: true );

		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->record_resolved_ref( $running->get_id(), str_repeat( 'a', 40 ) ),
			expected_code: DeploymentStorageFailure::transaction_commit_failed()->getCode()
		);
		self::assertSame( str_repeat( 'a', 40 ), $this->database->rows[0]['resolved_ref'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_reconnect_during_transaction_setup_aborts_before_writes_and_allows_retry(): void {
		foreach ( array( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', 'START TRANSACTION' ) as $setup_query ) {
			$this->database = new AttemptRepositoryDatabase();
			$this->enable_activity_schema();
			$this->repository = $this->new_repository(
				clock: self::fixed_clock(),
				activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE )
			);
			$this->reconnect_on_query( $setup_query );

			$this->assert_throws(
				DeploymentStorageFailure::class,
				fn () => $this->manual( 'example' ),
				expected_code: DeploymentStorageFailure::unavailable()->getCode()
			);
			self::assertSame( array(), $this->database->rows );
			self::assertSame( array(), $this->database->activity_rows );
			self::assertContains( 'ROLLBACK', $this->database->queries );
			self::assertNotContains( 'COMMIT', $this->database->queries );

			$retried = $this->manual( 'example' );
			self::assertSame( DeploymentState::RUNNING, $retried->get_state() );
			self::assertCount( 1, $this->database->rows );
			self::assertCount( 1, $this->database->activity_rows );
		}
	}

	public function test_failed_session_checks_do_not_return_success(): void {
		$this->database->fail_query_contains = 'SET @ran_booster_deployment_session';
		$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->manual( 'example' ) );
		self::assertNotContains( 'START TRANSACTION', $this->database->queries );

		$this->database->fail_query_contains = 'SELECT 1 WHERE @ran_booster_deployment_session';
		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->manual( 'example' ),
			expected_code: DeploymentStorageFailure::unavailable()->getCode()
		);
		self::assertContains( 'ROLLBACK', $this->database->queries );
		self::assertNotContains( 'COMMIT', $this->database->queries );
		self::assertCount( 0, $this->database->rows );

		$this->database->fail_query_contains = null;
		$this->database->queries             = array();
		$this->database->before_query        = function ( string $query ): void {
			if ( 'COMMIT' === $query ) {
				$this->database->before_query        = null;
				$this->database->fail_query_contains = 'SELECT 1 WHERE @ran_booster_deployment_session';
			}
		};
		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->manual( 'example' ),
			expected_code: DeploymentStorageFailure::transaction_commit_failed()->getCode()
		);
		self::assertNotContains( 'ROLLBACK', $this->database->queries );
		self::assertCount( 1, $this->database->rows );
	}

	public function test_exception_checking_session_preserves_typed_failure_even_when_rollback_throws(): void {
		$this->database->fail_query_contains = 'SELECT 1 WHERE @ran_booster_deployment_session';
		$this->database->query_failure       = new RuntimeException( 'pre-callback check failed' );
		$this->database->before_query        = function ( string $query ): void {
			if ( 'ROLLBACK' === $query ) {
				$this->database->fail_query_contains = 'ROLLBACK';
				$this->database->query_failure       = new RuntimeException( 'rollback failed' );
			}
		};
		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->manual( 'example' ),
			expected_code: DeploymentStorageFailure::unavailable()->getCode()
		);
		self::assertCount( 0, $this->database->rows );

		$this->database->fail_query_contains = null;
		$this->database->query_failure       = null;
		$this->database->before_query        = function ( string $query ): void {
			if ( 'COMMIT' === $query ) {
				$this->database->before_query        = null;
				$this->database->fail_query_contains = 'SELECT 1 WHERE @ran_booster_deployment_session';
				$this->database->query_failure       = new RuntimeException( 'connection unavailable' );
			}
		};
		$this->expectException( DeploymentStorageFailure::class );
		$this->expectExceptionCode( DeploymentStorageFailure::transaction_commit_failed()->getCode() );
		$this->manual( 'example' );
	}

	public function test_zero_target_webhook_stores_a_durable_acknowledgement_and_freezes_the_empty_set(): void {
		self::assertSame( array(), $this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'd', 64 ), array() ) );
		self::assertCount( 1, $this->database->rows );
		self::assertSame( 'delivery', $this->database->rows[0]['package_type'] );
		self::assertSame( 'succeeded', $this->database->rows[0]['state'] );

		self::assertSame(
			array(),
			$this->repository->admit_webhook_batch( 'gh', 'delivery-1', str_repeat( 'd', 64 ), array( $this->target( 'newly-managed' ) ) )
		);
		self::assertCount( 1, $this->database->rows );
		self::assertSame( array(), $this->repository->recent_history() );
	}

	public function test_latest_authenticated_delivery_evidence_is_provider_scoped_and_distinguishes_matches(): void {
		$initial_github = $this->repository->latest_authenticated_delivery( ProviderCode::parse( 'gh' ) );
		self::assertNull( $initial_github );

		$this->repository->admit_webhook_batch( 'gh', 'delivery-empty', str_repeat( 'd', 64 ), array() );
		$this->repository->admit_webhook_batch( 'bb', 'delivery-bitbucket', str_repeat( 'b', 64 ), array( $this->target( 'bitbucket' ) ) );

		$github_evidence    = $this->repository->latest_authenticated_delivery( ProviderCode::parse( 'gh' ) );
		$bitbucket_evidence = $this->repository->latest_authenticated_delivery( ProviderCode::parse( 'bb' ) );

		self::assertNotNull( $github_evidence );
		self::assertTrue( $github_evidence->provider->equals( ProviderCode::parse( 'gh' ) ) );
		self::assertSame( '2026-07-19 00:00:00', $github_evidence->received_at );
		self::assertFalse( $github_evidence->matched_managed_package );
		self::assertNotNull( $bitbucket_evidence );
		self::assertTrue( $bitbucket_evidence->matched_managed_package );

		$this->repository->admit_webhook_batch( 'gh', 'delivery-matched', str_repeat( 'e', 64 ), array( $this->target( 'github' ) ) );

		self::assertTrue( $this->repository->latest_authenticated_delivery( ProviderCode::parse( 'gh' ) )?->matched_managed_package );
	}

	public function test_latest_verified_repository_deliveries_read_only_authenticated_package_attempts(): void {
		$gh = ProviderCode::parse( 'gh' );
		self::assertSame( array(), $this->repository->latest_verified_repository_deliveries( $gh, array() ) );
		self::assertSame( array(), $this->repository->latest_verified_repository_deliveries( $gh, array( 'R_github', '' ) ) );

		// A zero-target acknowledgement and another provider's attempt carry no evidence for this repository.
		$this->repository->admit_webhook_batch( 'gh', 'delivery-empty', str_repeat( 'd', 64 ), array() );
		$this->repository->admit_webhook_batch( 'bb', 'delivery-bitbucket', str_repeat( 'b', 64 ), array( $this->target( 'bitbucket' ) ) );
		self::assertSame( array(), $this->repository->latest_verified_repository_deliveries( $gh, array( 'R_github', 'R_bitbucket' ) ) );

		$this->repository->admit_webhook_batch( 'gh', 'delivery-matched', str_repeat( 'e', 64 ), array( $this->target( 'github' ) ) );
		$this->database->queries = array();
		$found                   = $this->repository->latest_verified_repository_deliveries( $gh, array( 'R_github', 'R_missing' ) );

		self::assertSame( array( 'R_github' ), array_keys( $found ) );
		self::assertSame( '2026-07-19 00:00:00', $found['R_github'] );
		self::assertCount( 1, $this->database->queries, 'One grouped read, never one per repository.' );
		self::assertStringContainsString( 'GROUP BY provider_repository_id', $this->recorded_queries()[0] );
		self::assertStringContainsString( 'LIMIT 200', $this->recorded_queries()[0] );
	}

	public function test_claim_transition_is_one_atomic_transaction(): void {
		$queued                  = $this->webhook( 'first' );
		$this->database->queries = array();
		$running                 = $this->repository->claim_next();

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

		$second = $this->repository->claim_next();

		self::assertNotNull( $second );
		self::assertSame( $waiting->get_id(), $second->get_id() );
		self::assertSame( DeploymentState::RUNNING, $active->get_state() );
		self::assertSame( DeploymentState::RUNNING, $second->get_state() );
	}

	public function test_unresolved_needs_attention_skips_incoming_webhooks_with_replay_safe_acknowledgement(): void {
		$initial = $this->webhook( 'alpha', 'delivery-alpha-1' );
		$running = $this->repository->claim_next();
		self::assertNotNull( $running );
		$attention = $this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $attention->get_state() );

		// Single-target delivery for a package in unresolved needs_attention is skipped and acknowledged.
		$skipped_digest = hash( 'sha256', 'delivery-alpha-2' );
		self::assertSame(
			array(),
			$this->repository->admit_webhook_batch( 'gh', 'delivery-alpha-2', $skipped_digest, array( $this->target( 'alpha' ) ) )
		);
		self::assertNull( $this->repository->earliest_queued_at() );
		self::assertNull( $this->repository->claim_next() );

		// A half-resolved row (missing resolved_by) must continue to fail closed at admission.
		$this->database->rows[0]['resolved_at'] = '2026-07-19 00:05:00';
		self::assertSame(
			array(),
			$this->repository->admit_webhook_batch( 'gh', 'delivery-alpha-half', hash( 'sha256', 'delivery-alpha-half' ), array( $this->target( 'alpha' ) ) )
		);
		$this->database->rows[0]['resolved_at'] = null;

		// Mixed-target delivery skips the blocked package while queueing the healthy sibling.
		$mixed_digest = hash( 'sha256', 'delivery-mixed-1' );
		$mixed        = $this->repository->admit_webhook_batch(
			'gh',
			'delivery-mixed-1',
			$mixed_digest,
			array( $this->target( 'alpha' ), $this->target( 'beta' ) )
		);
		self::assertCount( 1, $mixed );
		self::assertSame( 'beta', $mixed[0]->safe_data()['package_slug'] );

		// Resolving needs_attention must NOT retroactively admit replayed deliveries, but allows fresh pushes.
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		self::assertSame(
			array(),
			$this->repository->admit_webhook_batch( 'gh', 'delivery-alpha-2', $skipped_digest, array( $this->target( 'alpha' ) ) )
		);
		$replayed_mixed = $this->repository->admit_webhook_batch(
			'gh',
			'delivery-mixed-1',
			$mixed_digest,
			array( $this->target( 'alpha' ), $this->target( 'beta' ) )
		);
		self::assertCount( 1, $replayed_mixed );
		self::assertSame( $mixed[0]->get_id(), $replayed_mixed[0]->get_id() );

		$fresh = $this->webhook( 'alpha', 'delivery-alpha-fresh' );
		self::assertSame( DeploymentState::QUEUED, $fresh->get_state() );
		self::assertNotSame( $initial->get_id(), $fresh->get_id() );
		$claimed_beta  = $this->repository->claim_next();
		$claimed_fresh = $this->repository->claim_next();
		self::assertSame( $mixed[0]->get_id(), $claimed_beta?->get_id() );
		self::assertSame( $fresh->get_id(), $claimed_fresh?->get_id() );
	}

	public function test_needs_attention_transition_drains_preexisting_queued_webhooks_for_same_package(): void {
		$this->enable_activity_schema();
		$this->repository = $this->new_repository(
			clock: self::fixed_clock(),
			random_bytes: $this->deterministic_random_bytes(),
			configured_max_attempt_rows: 200,
			activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE )
		);

		$first  = $this->webhook( 'alpha', 'delivery-alpha-1' );
		$second = $this->webhook( 'alpha', 'delivery-alpha-2' );
		$other  = $this->webhook( 'beta', 'delivery-beta-1' );

		$running = $this->repository->claim_next();
		self::assertSame( $first->get_id(), $running?->get_id() );

		// Entering needs_attention via finish() drains same-package queued rows without touching other packages.
		$attention = $this->repository->finish( $first->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $attention->get_state() );

		$this->assert_drained_as_stale( $second->get_id() );
		self::assertSame( DeploymentState::QUEUED, $this->repository->find_exact( $other->get_id() )?->get_state() );
		self::assertSame( 'failed', $this->database->activity_rows[1]['status'] );
		self::assertSame( DeploymentOutcome::CODE_STALE_EVENT, $this->database->activity_rows[1]['reason'] );

		// Even after Allow retry, the drained webhook is never replayed.
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		$claimed = $this->repository->claim_next();
		self::assertSame( $other->get_id(), $claimed?->get_id() );
		self::assertNull( $this->repository->claim_next() );
	}

	public function test_post_fence_reconciliation_drains_preexisting_queued_webhooks(): void {
		$first  = $this->webhook( 'gamma', 'delivery-gamma-1' );
		$second = $this->webhook( 'gamma', 'delivery-gamma-2' );
		self::assertSame( $first->get_id(), $this->repository->claim_next()?->get_id() );
		$this->repository->mark_mutation_started( $first->get_id() );
		$interrupted = $this->repository->reconcile_confirmed_stopped( $first->get_id() );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $interrupted->get_state() );

		$this->assert_drained_as_stale( $second->get_id() );
	}

	public function test_resolve_needs_attention_defensively_drains_pre_upgrade_queued_rows(): void {
		$first = $this->webhook( 'legacy', 'delivery-legacy-1' );
		self::assertSame( $first->get_id(), $this->repository->claim_next()?->get_id() );
		$attention = $this->repository->finish( $first->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) );

		// Simulate a pre-upgrade site that already had a queued row sitting behind unresolved needs_attention.
		$legacy_queued                   = $this->database->rows[0];
		$legacy_queued['id']             = 2;
		$legacy_queued['correlation_id'] = str_repeat( 'c', 32 );
		$legacy_queued['delivery_id']    = 'delivery-legacy-stale';
		$legacy_queued['state']          = DeploymentState::QUEUED->value;
		$legacy_queued['outcome_code']   = null;
		$legacy_queued['finished_at']    = null;
		$this->database->rows[]          = $legacy_queued;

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
		$assert_ascending_package_locks = static function ( array $queries, string $operation ): void {
			$package_lock_index = null;
			$row_lock_index     = null;
			foreach ( $queries as $index => $query ) {
				self::assertStringNotContainsString(
					'ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE',
					$query,
					$operation . ' must never scan package_history descending under FOR UPDATE.'
				);
				if ( str_contains( $query, 'package_type =' )
					&& str_contains( $query, 'package_slug =' )
					&& str_contains( $query, 'FOR UPDATE' ) ) {
					self::assertStringContainsString(
						'ORDER BY created_at ASC, id ASC FOR UPDATE',
						$query,
						$operation . ' must lock package_history in ascending order.'
					);
					self::assertStringNotContainsString(
						'state',
						$query,
						$operation . ' must omit state predicates on package_history FOR UPDATE so MySQL never selects the queue index.'
					);
					$package_lock_index ??= $index;
				}
				if ( ( str_contains( $query, 'WHERE id = ' ) && str_contains( $query, 'FOR UPDATE' ) )
					|| str_starts_with( $query, 'UPDATE `wp_ran_booster_deployment_attempts`' ) ) {
					$row_lock_index ??= $index;
				}
			}
			self::assertNotNull( $package_lock_index, $operation . ' must acquire an ascending package_history lock.' );
			if ( null !== $row_lock_index ) {
				self::assertLessThan(
					$row_lock_index,
					$package_lock_index,
					$operation . ' must lock package_history before locking or updating an individual attempt row.'
				);
			}
		};

		// 1. Manual admission locks package_history ascending without state predicates.
		$this->database->queries = array();
		$manual                  = $this->manual( 'lock-order-manual' );
		$assert_ascending_package_locks( $this->database->queries, 'admit_and_claim_manual' );
		$this->repository->finish( $manual->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

		// 2. Webhook admission locks package_history ascending without state predicates.
		$this->database->queries = array();
		$first                   = $this->webhook( 'lock-order', 'delivery-lock-1' );
		$assert_ascending_package_locks( $this->database->queries, 'admit_webhook_batch' );

		// 3. Claiming locks package_history ascending strictly before updating the queued row.
		$this->database->queries = array();
		$claimed                 = $this->repository->claim_next();
		self::assertSame( $first->get_id(), $claimed?->get_id() );
		$assert_ascending_package_locks( $this->database->queries, 'claim_next' );

		// 4. Finishing into needs_attention locks package_history ascending under READ COMMITTED before updating or draining.
		$queued_behind           = $this->webhook( 'lock-order', 'delivery-lock-2' );
		$this->database->queries = array();
		$attention               = $this->repository->finish( $first->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN ) );
		self::assertContains( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', $this->database->queries );
		$assert_ascending_package_locks( $this->database->queries, 'finish(needs_attention)' );
		self::assertSame( DeploymentState::FAILED, $this->repository->find_exact( $queued_behind->get_id() )?->get_state() );

		// 5. Resolving needs_attention locks package_history ascending under READ COMMITTED before updating the incident row.
		$this->database->queries = array();
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		self::assertContains( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', $this->database->queries );
		$assert_ascending_package_locks( $this->database->queries, 'resolve_needs_attention' );

		// 6. Reconciling a stopped running attempt locks package_history ascending under READ COMMITTED before updating,
		// including when a queued row exists with an earlier id than the incident row.
		$older_queued   = $this->webhook( 'lock-order-reconcile', 'delivery-reconcile-1' );
		$later_incident = $this->webhook( 'lock-order-reconcile', 'delivery-reconcile-2' );
		// Simulate the later row running while the older row remains queued (queued.id < incident.id).
		$last_index = array_key_last( $this->database->rows );
		self::assertNotNull( $last_index );
		$this->database->rows[ $last_index ]['state']               = DeploymentState::RUNNING->value;
		$this->database->rows[ $last_index ]['mutation_started_at'] = '2026-07-19 00:00:00';
		$this->database->queries                                    = array();
		$reconciled = $this->repository->reconcile_confirmed_stopped( $later_incident->get_id() );
		self::assertContains( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', $this->database->queries );
		$assert_ascending_package_locks( $this->database->queries, 'reconcile_confirmed_stopped' );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $reconciled->get_state() );
		$this->assert_drained_as_stale( $older_queued->get_id() );

		// 7. Missing package hints fail closed before starting a transaction or mutating storage.
		foreach ( array(
			fn () => $this->repository->finish( 999999, DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) ),
			fn () => $this->repository->reconcile_confirmed_stopped( 999999 ),
			fn () => $this->repository->resolve_needs_attention( 999999, str_repeat( 'a', 32 ), 7 ),
		) as $missing_call ) {
			$this->database->queries = array();
			$this->assert_throws( DeploymentStorageFailure::class, $missing_call );
			self::assertNotContains( 'START TRANSACTION', $this->recorded_queries() );
		}

		// 8. A package-key mismatch after package_key_hint() fails closed BEFORE any UPDATE runs.
		$raced_running                = $this->manual( 'lock-order-mismatch' );
		$this->database->queries      = array();
		$this->database->before_query = function ( string $query ): void {
			if ( 'START TRANSACTION' === $query ) {
				$this->database->before_query = null;
				$last                         = array_key_last( $this->database->rows );
				$this->database->rows[ (int) $last ]['package_slug'] = 'mutated-slug';
			}
		};
		try {
			$this->assert_throws(
				DeploymentStorageFailure::class,
				fn () => $this->repository->finish( $raced_running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) )
			);
			$updates = array_filter( $this->recorded_queries(), static fn ( string $q ): bool => str_starts_with( $q, 'UPDATE `wp_ran_booster_deployment_attempts`' ) );
			self::assertSame( array(), $updates );
		} finally {
			$this->database->before_query = null;
		}
	}

	public function test_capacity_reservation_locks_package_history_before_primary_pruning_without_queue_scans(): void {
		$this->seed_attempts( array_fill( 0, 202, DeploymentState::SUCCEEDED->value ) );
		// Make the first two rows aged while keeping 200 fresh rows so both aged and overflow pruning run.
		$this->database->rows[0]['created_at'] = '2026-06-01 00:00:00';
		$this->database->rows[1]['created_at'] = '2026-06-01 00:00:01';
		$this->database->queries               = array();

		$attempt = $this->webhook( 'cross-pkg-b', 'delivery-cross-pkg-b' );

		self::assertSame( DeploymentState::QUEUED, $attempt->get_state() );
		self::assertCount( 200, $this->database->rows );
		$retained_ids = array_column( $this->database->rows, 'id' );
		self::assertNotContains( 1, $retained_ids );
		self::assertNotContains( 2, $retained_ids );
		self::assertNotContains( 3, $retained_ids );
		self::assertContains( 4, $retained_ids );

		$queries        = $this->recorded_queries();
		$count_query    = "SELECT COUNT(*) AS total FROM `wp_ran_booster_deployment_attempts` FORCE INDEX (package_history) WHERE package_type >= '' FOR UPDATE";
		$primary_prune  = 'SELECT id FROM `wp_ran_booster_deployment_attempts` USE INDEX (PRIMARY)';
		$count_index    = self::last_query_index( $queries, $count_query );
		$delivery_index = self::last_query_index( $queries, "WHERE provider = 'gh' AND delivery_id = 'delivery-cross-pkg-b' ORDER BY package_type, package_slug FOR UPDATE" );
		$history_index  = self::last_query_index( $queries, "WHERE package_type = 'plugin' AND package_slug = 'cross-pkg-b' ORDER BY created_at ASC, id ASC FOR UPDATE" );
		$aged_index     = self::last_query_index( $queries, $primary_prune, 'AND created_at <' );
		$over_index     = self::last_query_index( $queries, $primary_prune, 'LIMIT 1 FOR UPDATE' );
		$deletes        = array_values( array_filter( $queries, static fn ( string $q ): bool => str_starts_with( $q, 'DELETE FROM `wp_ran_booster_deployment_attempts`' ) ) );

		foreach ( $deletes as $delete_query ) {
			self::assertStringContainsString( 'WHERE id IN (', $delete_query );
			self::assertStringNotContainsString( 'ORDER BY created_at', $delete_query );
		}
		self::assertCount( 2, $deletes );
		self::assertNotNull( $count_index );
		self::assertNotNull( $delivery_index );
		self::assertNotNull( $history_index );
		self::assertNotNull( $aged_index );
		self::assertNotNull( $over_index );
		self::assertLessThan( $delivery_index, $count_index );
		self::assertLessThan( $history_index, $delivery_index );
		self::assertLessThan( $aged_index, $history_index );
		self::assertLessThan( $over_index, $aged_index );

		// Manual single and batch admissions also acquire the table-wide package_history lock before per-package scans.
		/** @param list<string> $recorded */
		$assert_manual_lock_order = static function ( array $recorded, string $label ) use ( $count_query, $primary_prune ): void {
			$m_count   = self::last_query_index( $recorded, $count_query );
			$m_history = self::last_query_index( $recorded, 'ORDER BY created_at ASC, id ASC FOR UPDATE' );
			$m_prune   = self::first_query_index( $recorded, $primary_prune );
			self::assertNotNull( $m_count, $label );
			self::assertNotNull( $m_history, $label );
			self::assertNotNull( $m_prune, $label );
			self::assertLessThan( $m_history, $m_count, $label );
			self::assertLessThan( $m_prune, $m_history, $label );
		};

		$this->database->queries = array();
		$this->manual( 'manual-lock-order' );
		$assert_manual_lock_order( $this->database->queries, 'manual_single' );

		$this->database->queries = array();
		$this->repository->admit_manual_batch( array( $this->manual_target( 'batch-lock-order' ) ) );
		$assert_manual_lock_order( $this->database->queries, 'manual_batch' );
	}

	public function test_transaction_retries_pre_commit_innodb_deadlocks_without_retrying_commit_or_other_failures(): void {
		// 1. Pre-commit wpdb-style 1213 deadlock on insert retries cleanly and succeeds on attempt 3 without double-logging.
		$this->with_debug_capture(
			'ran-deadlock-log-',
			function ( TemporaryDebugCapture $capture ): void {
				$this->database->deadlock_inserts_remaining = 2;
				$this->database->queries                    = array();

				$attempt = $this->webhook( 'deadlock-retry', 'delivery-deadlock-retry' );

				self::assertSame( DeploymentState::QUEUED, $attempt->get_state() );
				self::assertCount( 1, $this->database->rows );
				self::assertSame( 3, $this->query_count( 'START TRANSACTION' ) );
				self::assertSame( 2, $this->query_count( 'ROLLBACK' ) );
				self::assertSame( 1, $this->query_count( 'COMMIT' ) );
				self::assertCount( 1, $capture->snapshot()['entries'] );
			}
		);

		// 2. Pre-commit thrown SQLSTATE 40001 / 1213 Throwable on UPDATE retries cleanly and succeeds on attempt 2.
		$this->database->queries             = array();
		$this->database->fail_query_contains = 'UPDATE `wp_ran_booster_deployment_attempts`';
		$this->database->query_failure       = new RuntimeException( 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock', 40001 );
		$claimed                             = $this->repository->claim_next();
		self::assertNotNull( $claimed );
		self::assertSame( DeploymentState::RUNNING, $claimed->get_state() );
		self::assertSame( 2, $this->query_count( 'START TRANSACTION' ) );
		self::assertSame( 1, $this->query_count( 'ROLLBACK' ) );
		self::assertSame( 1, $this->query_count( 'COMMIT' ) );

		// 3. Exhausting all 4 pre-commit deadlock attempts fails closed.
		$this->database->queries                    = array();
		$this->database->deadlock_inserts_remaining = 4;
		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->webhook( 'deadlock-exhausted', 'delivery-deadlock-exhausted' ),
			DeploymentStorageFailure::unavailable()->getMessage()
		);
		self::assertSame( 4, $this->query_count( 'START TRANSACTION' ) );
		self::assertSame( 4, $this->query_count( 'ROLLBACK' ) );

		// 4. Failures on COMMIT are NEVER retried even if last_error contains deadlock text.
		$this->database->queries      = array();
		$this->database->fail_commit  = true;
		$this->database->before_query = function ( string $query ): void {
			if ( 'COMMIT' === $query ) {
				$this->database->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
			}
		};
		try {
			$this->assert_throws(
				DeploymentStorageFailure::class,
				fn () => $this->webhook( 'commit-no-retry', 'delivery-commit-no-retry' ),
				DeploymentStorageFailure::transaction_commit_failed()->getMessage()
			);
			self::assertSame( 1, $this->query_count( 'START TRANSACTION' ) );
			self::assertSame( 1, $this->query_count( 'COMMIT' ) );
		} finally {
			$this->database->fail_commit  = false;
			$this->database->before_query = null;
			$this->database->last_error   = '';
		}

		// 5. Non-deadlock persistence failures (including duplicate-key errors containing '1213') fail on attempt 1 without retrying.
		$this->database->queries     = array();
		$this->database->fail_insert = true;
		$this->database->last_error  = "Duplicate entry 'delivery-1213' for key 'delivery'";
		try {
			$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->webhook( 'non-deadlock', 'delivery-1213' ) );
			self::assertSame( 1, $this->query_count( 'START TRANSACTION' ) );
		} finally {
			$this->database->fail_insert = false;
			$this->database->last_error  = '';
		}
		$queued_for_dup = $this->webhook( 'dup-1213', 'delivery-1213-queued' );
		self::assertSame( DeploymentState::QUEUED, $queued_for_dup->get_state() );
		$this->database->queries             = array();
		$this->database->fail_query_contains = 'UPDATE `wp_ran_booster_deployment_attempts`';
		$this->database->query_failure       = new RuntimeException( "Duplicate entry 'delivery-1213' for key 'delivery'" );
		try {
			$exception = $this->assert_throws( RuntimeException::class, fn () => $this->repository->claim_next() );
			self::assertStringContainsString( 'delivery-1213', $exception->getMessage() );
			self::assertSame( 1, $this->query_count( 'START TRANSACTION' ) );
		} finally {
			$this->database->fail_query_contains = null;
			$this->database->query_failure       = null;
		}
	}

	public function test_all_blocked_fresh_webhook_reserves_one_acknowledgement_row_while_replay_never_prunes(): void {
		$this->seed_attempts( array_fill( 0, 199, DeploymentState::SUCCEEDED->value ) );
		$running = $this->manual( 'blocked-cap' );
		$this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) );
		self::assertCount( 200, $this->database->rows );

		// Fresh all-blocked webhook inserts 1 DELIVERY_ACK_TYPE row (pruning 1 terminal row) and queues 0 attempts.
		$digest                  = hash( 'sha256', 'delivery-all-blocked-cap' );
		$this->database->queries = array();
		$first                   = $this->repository->admit_webhook_batch(
			'gh',
			'delivery-all-blocked-cap',
			$digest,
			array( $this->target( 'blocked-cap' ) )
		);
		self::assertSame( array(), $first );
		self::assertCount( 200, $this->database->rows );
		self::assertNotContains( 1, array_column( $this->database->rows, 'id' ) );
		self::assertStringContainsString( 'DELETE FROM `wp_ran_booster_deployment_attempts` WHERE id IN (1)', implode( "\n", $this->database->queries ) );
		$last_key = array_key_last( $this->database->rows );
		self::assertNotNull( $last_key );
		self::assertSame( 'delivery', $this->database->rows[ $last_key ]['package_type'] );

		// Replace remaining terminal rows with protected queued rows; replay still succeeds with 0 pruning or exhaustion.
		foreach ( $this->database->rows as &$row ) {
			if ( 'succeeded' === $row['state'] && 'delivery' !== $row['package_type'] ) {
				$row['state'] = 'queued';
			}
		}
		unset( $row );
		$this->database->queries = array();
		$replay                  = $this->repository->admit_webhook_batch(
			'gh',
			'delivery-all-blocked-cap',
			$digest,
			array( $this->target( 'blocked-cap' ) )
		);
		self::assertSame( array(), $replay );
		self::assertCount( 200, $this->database->rows );
		$this->assert_no_pruning_queries();
	}

	public function test_rapid_same_package_webhooks_run_sequentially_and_never_concurrently(): void {
		$first  = $this->webhook( 'alpha', 'delivery-alpha-1' );
		$second = $this->webhook( 'alpha', 'delivery-alpha-2' );

		$claimed_first = $this->repository->claim_next();
		self::assertNotNull( $claimed_first );
		self::assertSame( $first->get_id(), $claimed_first->get_id() );
		self::assertSame( DeploymentState::RUNNING, $claimed_first->get_state() );

		// While the first attempt is running, the second stays queued and does not prompt cron.
		self::assertNull( $this->repository->earliest_queued_at() );
		self::assertNull( $this->repository->claim_next() );
		self::assertSame( DeploymentState::QUEUED, $this->repository->find_exact( $second->get_id() )?->get_state() );

		// Once the first finishes cleanly, the second becomes eligible and claimable.
		$this->repository->finish( $claimed_first->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
		self::assertNotNull( $this->repository->earliest_queued_at() );

		$claimed_second = $this->repository->claim_next();
		self::assertNotNull( $claimed_second );
		self::assertSame( $second->get_id(), $claimed_second->get_id() );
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
		self::assertNotNull( $claimed );
		self::assertSame( $other->get_id(), $claimed->get_id() );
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

		// earliest_queued_at skips the plugin row blocked by running (00:01:00) and picks the unblocked theme (00:02:00).
		self::assertSame( '2026-07-19 00:02:00', $this->repository->earliest_queued_at()?->format( 'Y-m-d H:i:s' ) );

		$claimed_theme = $this->repository->claim_next();
		self::assertNotNull( $claimed_theme );
		self::assertSame( $unblocked_theme->get_id(), $claimed_theme->get_id() );

		// With the theme now running and the plugin still running, the other plugin is next.
		self::assertSame( '2026-07-19 00:03:00', $this->repository->earliest_queued_at()?->format( 'Y-m-d H:i:s' ) );
		$claimed_other = $this->repository->claim_next();
		self::assertNotNull( $claimed_other );
		self::assertSame( $unblocked_other_plug->get_id(), $claimed_other->get_id() );

		// Only the blocked plugin row remains queued, so neither wakeup nor claim proceeds.
		self::assertNull( $this->repository->earliest_queued_at() );
		self::assertNull( $this->repository->claim_next() );
		self::assertSame( DeploymentState::QUEUED, $this->repository->find_exact( $blocked_plugin_queue->get_id() )?->get_state() );
		self::assertSame( DeploymentState::RUNNING, $this->repository->find_exact( $running->get_id() )?->get_state() );
	}

	public function test_claim_transition_failure_rolls_back_its_state_change(): void {
		$this->webhook( 'example' );
		$this->database->zero_query_contains = 'UPDATE `wp_ran_booster_deployment_attempts`';

		$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->repository->claim_next() );
		self::assertSame( 'queued', $this->database->rows[0]['state'] );
		$this->assert_last_query_is_rollback();
	}

	public function test_resolved_ref_fence_and_terminal_outcome_are_written_and_read_back(): void {
		$running  = $this->manual( 'example' );
		$resolved = $this->repository->record_resolved_ref( $running->get_id(), str_repeat( 'a', 40 ) );
		$fenced   = $this->repository->mark_mutation_started( $running->get_id() );
		$finished = $this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

		self::assertSame( str_repeat( 'a', 40 ), $resolved->safe_data()['resolved_ref'] );
		self::assertInstanceOf( DeploymentAttempt::class, $fenced );
		self::assertNotNull( $fenced->safe_data()['mutation_started_at'] );
		self::assertSame( DeploymentState::SUCCEEDED, $finished->get_state() );
		self::assertSame( 'deployed', $finished->get_outcome()?->get_code() );
	}

	#[DataProvider( 'working_copy_terminal_cases' )]
	public function test_working_copy_fact_requires_the_same_running_snapshot_and_authority( string $change ): void {
		$this->enable_activity_schema();
		$this->repository = $this->new_repository(
			clock: self::fixed_clock( '2026-11-17 00:00:00 UTC' ),
			activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE )
		);
		$this->webhook( 'example' );
		$running = $this->repository->claim_next();
		self::assertNotNull( $running );
		$observation = $running;
		if ( 'adoption' === $change ) {
			$this->database->management_rows['example']['repository'] = 'org/changed';
		} elseif ( 'correlation' === $change ) {
			$this->database->rows[0]['correlation_id'] = str_repeat( 'f', 32 );
		} elseif ( 'request' === $change ) {
			$request                      = json_decode( $this->database->rows[0]['request_json'], true );
			$request['configured_branch'] = 'changed';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Exact persisted snapshot bytes at the SQL boundary, without requiring WordPress.
			$this->database->rows[0]['request_json'] = json_encode( $request, JSON_UNESCAPED_SLASHES );
		} elseif ( 'fence' === $change ) {
			$this->repository->mark_mutation_started( $running->get_id() );
		} elseif ( 'observation' === $change ) {
			$observation = $this->manual( 'other' );
		} elseif ( 'owner' === $change ) {
			$this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( 'preflight_failed' ) );
		}
		$this->database->fail_commit         = 'commit' === $change;
		$this->database->fail_query_contains = 'activity' === $change ? "SET status = 'failed'" : ( 'write' === $change ? "SET state = 'failed'" : null );
		$this->database->fail_reads          = 'read' === $change;
		$outcome                             = DeploymentOutcome::from_code( 'success' === $change ? 'deployed' : 'policy_blocked' );
		if ( in_array( $change, array( 'commit', 'activity', 'write', 'owner', 'read', 'correlation' ), true ) ) {
			$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->repository->finish( $running->get_id(), $outcome, working_copy_observation: $observation ) );
			self::assertSame( 'owner' === $change ? 'failed' : 'running', $this->database->rows[0]['state'] );
		} else {
			$terminal = $this->repository->finish( $running->get_id(), $outcome, working_copy_observation: $observation );
			self::assertSame( 'success' === $change ? 'deployed' : 'policy_blocked', $terminal->get_outcome()?->get_code() );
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
		$had_previous = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$previous     = $GLOBALS['ran_booster_activity_options'] ?? null;
		try {
			$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
			$this->repository                        = $this->new_repository( activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE ) );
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
				$this->database->selection->on_active_read = static function (): void {
					throw new RuntimeException( 'Selection read must not run during provider settlement.' );
				};
			} elseif ( 'adoption throw' === $scenario ) {
				$this->database->on_management_read = static function (): void {
					throw new RuntimeException( 'Adoption read must not run during provider settlement.' );
				};
			}
			$this->database->fail_commit         = 'commit' === $scenario;
			$this->database->fail_query_contains = 'activity' === $scenario ? "SET status = 'failed'" : null;
			$failure                             = new ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' );
			$outcome                             = DeploymentOutcome::from_provider_failure( new ProviderRequestFailed( $failure ) );
			$observation                         = 'unobserved' === $scenario ? null : $running;
			$expects_failure                     = in_array( $scenario, array( 'commit', 'activity' ), true );
			if ( $expects_failure ) {
				$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->repository->finish( $running->get_id(), $outcome, working_copy_observation: $observation ) );
				self::assertSame( 'running', $this->database->rows[0]['state'] );
			} else {
				$terminal = $this->repository->finish( $running->get_id(), $outcome, working_copy_observation: $observation );
				self::assertSame( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $terminal->get_outcome()?->get_code() );
			}
			$facts = json_decode( (string) $this->database->activity_rows[0]['facts'], true );
			self::assertSame( $expects_failure ? null : 'abuse_detected', $facts['source_code'] ?? null );
			self::assertSame( 0, $this->database->authority_reads );
			self::assertSame( array(), array_values( array_filter( $this->database->selection->selection->queries, static fn ( string $sql ): bool => str_contains( $sql, 'SELECT' ) ) ) );
			self::assertSame( array(), array_values( array_filter( $this->database->queries, static fn ( string $sql ): bool => str_starts_with( $sql, 'SELECT' ) && str_contains( $sql, '`wp_ran_booster`' ) ) ) );
			self::assertStringNotContainsString( 'abuse_detected', (string) $this->database->rows[0]['request_json'] );
		} finally {
			if ( ! $had_previous ) {
				unset( $GLOBALS['ran_booster_activity_options'] );
			} else {
				$GLOBALS['ran_booster_activity_options'] = $previous;
			}
		}
	}

	/** @return iterable<string, array{string}> */
	public static function source_completion_cases(): iterable {
		foreach ( array( 'update', 'install', 'unobserved', 'selection throw', 'adoption throw', 'commit', 'activity' ) as $scenario ) {
			yield $scenario => array( $scenario );
		}
	}

	public function test_valid_but_different_terminal_timestamp_fails_readback(): void {
		$running                              = $this->manual( 'example' );
		$this->database->tamper_update_column = 'finished_at';
		$this->database->tamper_update_value  = '2026-07-19 00:00:01';

		$this->expectException( DeploymentStorageFailure::class );
		$this->repository->finish( $running->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );
	}

	public function test_write_failures_and_empty_query_are_not_conflated(): void {
		self::assertSame( array(), $this->repository->recent_history() );
		$this->database->fail_reads = true;

		$this->expectException( DeploymentStorageFailure::class );
		$this->repository->recent_history();
	}

	public function test_settlement_fact_tracks_automatic_reconciliation_and_review_rewrites_it(): void {
		$this->enable_activity_schema();
		$activity_connection = new ActivityConnection();
		$this->repository    = $this->new_repository(
			clock: self::fixed_clock(),
			random_bytes: $this->deterministic_random_bytes(),
			activity: new ActivityStore( $activity_connection )
		);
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

		$running = $this->manual( 'auto-before' );
		$this->repository->reconcile_confirmed_stopped( $running->get_id(), runner_throw: true );
		$assert_last_write( true );

		$running = $this->manual( 'auto-after' );
		$this->repository->mark_mutation_started( $running->get_id() );
		$attention = $this->repository->reconcile_confirmed_stopped( $running->get_id(), runner_throw: true );
		$assert_last_write( true );
		$this->repository->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 1 );
		$assert_last_write( false );

		$running = $this->manual( 'operator' );
		$this->repository->reconcile_confirmed_stopped( $running->get_id() );
		$assert_last_write( false );
	}

	public function test_reconcile_confirmed_stopped_logs_peak_memory_only_for_runner_throw(): void {
		$this->with_debug_capture(
			'ran-reconcile-log-',
			function ( TemporaryDebugCapture $capture ): void {
				$runner_attempt   = $this->manual( 'runner-stop' );
				$operator_attempt = $this->manual( 'operator-stop' );
				$this->repository->reconcile_confirmed_stopped( $runner_attempt->get_id(), runner_throw: true );
				$this->repository->reconcile_confirmed_stopped( $operator_attempt->get_id() );

				$lines = array_values(
					array_filter(
						array_column( $capture->snapshot()['entries'], 'line' ),
						static fn ( string $line ): bool => str_contains( $line, 'attempt reconciled as stopped' )
					)
				);
				self::assertCount( 2, $lines );
				self::assertSame( 1, preg_match( '/"package_slug":"runner-stop"[^\n]*"peak_memory_mb":[0-9]+(?:\.[0-9])?/', $lines[0] ), $lines[0] );
				self::assertStringContainsString( '"package_slug":"operator-stop"', $lines[1] );
				self::assertStringNotContainsString( 'peak_memory_mb', $lines[1] );
			}
		);
	}

	/** @return iterable<string, array{bool, DeploymentState, string}> */
	public static function reconciliation_fence_cases(): iterable {
		yield 'pre-fence fails attempt' => array( false, DeploymentState::FAILED, 'worker_stopped' );
		yield 'post-fence requires attention' => array( true, DeploymentState::NEEDS_ATTENTION, 'interrupted' );
	}

	#[DataProvider( 'reconciliation_fence_cases' )]
	public function test_reconciliation_outcome_depends_on_mutation_fence( bool $past_fence, DeploymentState $expected_state, string $expected_outcome ): void {
		$running = $this->manual( 'example' );
		if ( $past_fence ) {
			$this->repository->mark_mutation_started( $running->get_id() );
		}
		$result = $this->repository->reconcile_confirmed_stopped( $running->get_id() );

		self::assertSame( $expected_state, $result->get_state() );
		self::assertSame( $expected_outcome, $result->get_outcome()?->get_code() );
	}

	public function test_exact_operator_resolution_preserves_outcome_and_allows_retry(): void {
		$running = $this->manual( 'example' );
		$this->repository->mark_mutation_started( $running->get_id() );
		$attention = $this->repository->reconcile_confirmed_stopped( $running->get_id() );

		$failure = $this->assert_throws( DeploymentStorageFailure::class, fn () => $this->manual( 'example' ) );
		self::assertSame( $attention->safe_data()['id'], $failure->get_active_attempt()['id'] ?? null );
		self::assertSame( 'needs_attention', $failure->get_active_attempt()['state'] ?? null );

		$resolved = $this->repository->resolve_needs_attention(
			$attention->get_id(),
			$attention->get_correlation_id(),
			7
		);
		$retry    = $this->manual( 'example' );

		self::assertSame( DeploymentState::NEEDS_ATTENTION, $resolved->get_state() );
		self::assertSame( 'interrupted', $resolved->get_outcome()?->get_code() );
		self::assertSame( '2026-07-19 00:00:00', $resolved->safe_data()['resolved_at'] );
		self::assertSame( 7, $resolved->safe_data()['resolved_by'] );
		self::assertFalse( $resolved->requires_operator_resolution() );
		self::assertSame( 0, $this->repository->operational_snapshot()['needs_attention'] );
		self::assertSame( DeploymentState::RUNNING, $retry->get_state() );
	}

	public function test_operator_resolution_requires_the_exact_correlation_reference(): void {
		$running = $this->manual( 'example' );
		$this->repository->mark_mutation_started( $running->get_id() );
		$attention = $this->repository->reconcile_confirmed_stopped( $running->get_id() );

		$this->assert_throws(
			DeploymentStorageFailure::class,
			fn () => $this->repository->resolve_needs_attention( $attention->get_id(), str_repeat( 'f', 32 ), 7 )
		);
		$stored = $this->repository->find_exact( $attention->get_id() );
		self::assertTrue( $stored?->requires_operator_resolution() );
		self::assertNull( $stored->safe_data()['resolved_at'] );
	}

	public function test_resolved_needs_attention_rows_are_eligible_for_pruning(): void {
		$this->seed_attempts( array( DeploymentState::NEEDS_ATTENTION->value ) );
		$this->database->rows[0]['resolved_at'] = '2026-07-18 00:02:00';
		$this->database->rows[0]['resolved_by'] = 7;
		$this->seed_attempts( array_fill( 0, 199, DeploymentState::QUEUED->value ), array(), 2 );

		$this->manual( 'new-attempt' );

		self::assertCount( 200, $this->database->rows );
		self::assertNotContains( 1, array_column( $this->database->rows, 'id' ) );
	}

	public function test_reconciliation_hydrates_and_rejects_an_invalid_mutation_fence(): void {
		$running                                        = $this->manual( 'example' );
		$this->database->rows[0]['mutation_started_at'] = 'not-a-date';

		$this->expectException( DeploymentStorageFailure::class );
		$this->repository->reconcile_confirmed_stopped( $running->get_id() );
	}

	public function test_reconciliation_rolls_back_a_tampered_terminal_timestamp(): void {
		$running                              = $this->manual( 'example' );
		$this->database->tamper_update_column = 'finished_at';
		$this->database->tamper_update_value  = '2026-07-19 00:00:01';

		$this->assert_throws( DeploymentStorageFailure::class, fn () => $this->repository->reconcile_confirmed_stopped( $running->get_id() ) );
		self::assertSame( DeploymentState::RUNNING, $this->repository->find_exact( $running->get_id() )?->get_state() );
	}

	public function test_history_is_bounded_newest_first_and_does_not_expose_secrets_or_raw_json(): void {
		$this->manual( 'first' );
		$this->manual( 'second' );
		$this->manual( 'third' );
		$history = $this->repository->recent_history( 2 );

		self::assertSame( array( 'third', 'second' ), array_map( static fn ( DeploymentAttempt $attempt ): string => $attempt->get_request()->package_slug, $history ) );
		foreach ( $history as $attempt ) {
			self::assertArrayNotHasKey( 'request_json', $attempt->safe_data() );
			self::assertArrayNotHasKey( 'delivery_digest', $attempt->safe_data() );
		}
	}

	public function test_package_activity_summary_reads_latest_and_last_success_in_one_bounded_query(): void {
		$successful = $this->admit_and_finish_manual_update( 'example', DeploymentOutcome::CODE_DEPLOYED, str_repeat( 'a', 40 ) );
		$failed     = $this->admit_and_finish_manual_update( 'example', DeploymentOutcome::CODE_PREFLIGHT_FAILED );

		$this->database->queries = array();
		$summary                 = $this->repository->package_activity_summary( 'plugin', 'example', 'gh:R_example:' . self::FIXED_UUID );

		self::assertSame( $failed->get_id(), $summary['latest']?->get_id() );
		self::assertSame( $successful->get_id(), $summary['last_successful']?->get_id() );
		self::assertCount( 1, $this->database->queries );
		self::assertStringContainsString( 'ORDER BY attempts.id DESC LIMIT 3', $this->recorded_queries()[0] );
	}

	public function test_package_activity_summaries_reads_multiple_packages_in_one_batched_query(): void {
		$alpha_ok   = $this->admit_and_finish_manual_update( 'alpha', DeploymentOutcome::CODE_DEPLOYED );
		$alpha_fail = $this->admit_and_finish_manual_update( 'alpha', DeploymentOutcome::CODE_PREFLIGHT_FAILED );
		$beta_ok    = $this->admit_and_finish_manual_update( 'beta', DeploymentOutcome::CODE_DEPLOYED );

		$this->database->queries = array();
		$summaries               = $this->repository->package_activity_summaries(
			'plugin',
			array(
				'alpha/alpha.php' => array(
					'slug'           => 'alpha',
					'adoption_token' => 'gh:R_alpha:' . self::FIXED_UUID,
				),
				'beta/beta.php'   => array(
					'slug'           => 'beta',
					'adoption_token' => 'gh:R_beta:' . self::FIXED_UUID,
				),
				'gamma/gamma.php' => array(
					'slug'           => 'gamma',
					'adoption_token' => null,
				),
			)
		);

		self::assertCount( 1, $this->database->queries );
		self::assertSame( $alpha_fail->get_id(), $summaries['alpha/alpha.php']['latest']?->get_id() );
		self::assertSame( $alpha_ok->get_id(), $summaries['alpha/alpha.php']['last_successful']?->get_id() );
		self::assertSame( $beta_ok->get_id(), $summaries['beta/beta.php']['latest']?->get_id() );
		self::assertSame( $beta_ok->get_id(), $summaries['beta/beta.php']['last_successful']?->get_id() );
		self::assertNull( $summaries['gamma/gamma.php']['latest'] );
		self::assertNull( $summaries['gamma/gamma.php']['last_successful'] );
	}

	public function test_package_activity_summary_fails_closed_when_its_single_read_fails(): void {
		$this->database->fail_reads = true;

		$this->expectException( DeploymentStorageFailure::class );
		$this->repository->package_activity_summary( 'theme', 'example', 'gh:R_example:' . self::FIXED_UUID );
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

	/** @return iterable<string, array{string, class-string<Throwable>}> */
	public static function delayed_admission_paths(): iterable {
		yield 'manual' => array( 'manual', DeploymentCheckFailure::class );
		yield 'bulk' => array( 'bulk', DeploymentStorageFailure::class );
		yield 'webhook' => array( 'webhook', DeploymentStorageFailure::class );
	}

	/** @param class-string<Throwable> $expected_exception */
	#[DataProvider( 'delayed_admission_paths' )]
	public function test_delayed_admission_cannot_bind_a_replacement_adoption( string $path, string $expected_exception ): void {
		$target                                = $this->manual_target( 'example' );
		$webhook                               = $this->target( 'example' );
		$this->database->management['example'] = 'gh:R_example:22222222-2222-4222-8222-222222222222';

		$failure = $this->assert_throws(
			$expected_exception,
			fn () => match ( $path ) {
				'manual' => $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_example', $target['request'], 'main', 'branch', 1 ),
				'bulk' => $this->repository->admit_manual_batch( array( $target ) ),
				default => $this->repository->admit_webhook_batch( 'gh', 'delayed', str_repeat( 'd', 64 ), array( $webhook ) ),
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
			$request                         = json_decode( $this->database->rows[0]['request_json'], true, 512, JSON_THROW_ON_ERROR );
			$request['installed_identifier'] = $identifier;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Exact persisted request fixture, retaining every other captured field.
			$this->database->rows[0]['request_json'] = json_encode( $request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
			self::assertFalse( $this->repository->has_unresolved_target_attempt( 'plugin', 'target/main.php' ) );
			self::assertTrue( $this->repository->has_unresolved_target_attempt( 'plugin', 'target/main.php', true ) );
			self::assertFalse( $this->repository->has_unresolved_target_attempt( 'plugin', 'target-other/main.php', true ) );
		}
	}

	public function test_recovery_refuses_malformed_unresolved_attempts(): void {
		$this->webhook( 'other' );
		$this->database->rows[0]['request_json'] = '{}';
		$this->expectException( DeploymentStorageFailure::class );
		$this->repository->has_unresolved_target_attempt( 'plugin', 'example' );
	}

	public function test_recovery_refuses_more_than_sixty_four_unresolved_candidates(): void {
		$this->seed_attempts( array_fill( 0, 65, 'queued' ) );
		$this->expectException( DeploymentStorageFailure::class );
		$this->repository->has_unresolved_target_attempt( 'plugin', 'example' );
	}

	public function test_stored_deployment_and_activity_timestamps_stay_utc_under_non_utc_timezones(): void {
		$this->enable_activity_schema();
		$previous_timezone = date_default_timezone_get();
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Proves UTC storage is independent of the PHP process timezone.
		date_default_timezone_set( 'America/New_York' );
		try {
			$default_clock_repository = $this->new_repository(
				activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE )
			);
			$before_utc               = gmdate( 'Y-m-d H:i:s' );
			$default_attempt          = $default_clock_repository->admit_and_claim_manual(
				'install',
				'plugin',
				'gh',
				'R_default_utc',
				$this->request( 'default-utc', false ),
				'main',
				'branch',
				0
			);
			$after_utc                = gmdate( 'Y-m-d H:i:s' );
			$created_at               = $default_attempt->safe_data()['created_at'];
			self::assertGreaterThanOrEqual( $before_utc, $created_at );
			self::assertLessThanOrEqual( $after_utc, $created_at );
			self::assertSame(
				$this->database->activity_rows[0]['started_at'],
				$this->database->activity_rows[0]['sort_at']
			);
			self::assertGreaterThanOrEqual( $before_utc, (string) $this->database->activity_rows[0]['sort_at'] );
			self::assertLessThanOrEqual( $after_utc, (string) $this->database->activity_rows[0]['sort_at'] );

			// 2026-03-08 02:30:00 UTC is inside the America/New_York DST spring-forward gap.
			$karachi = new DateTimeZone( 'Asia/Karachi' );
			$eastern = new DateTimeZone( 'America/New_York' );
			$repo    = $this->new_repository(
				clock: static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-03-08 07:30:00', $karachi ),
				activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE )
			);
			$queued  = $repo->admit_webhook_batch(
				'gh',
				'delivery-utc-gap',
				hash( 'sha256', 'delivery-utc-gap' ),
				array( $this->target( 'utc-gap' ) )
			)[0];
			self::assertSame( '2026-03-08 02:30:00', $queued->safe_data()['created_at'] );

			$earliest = $repo->earliest_queued_at();
			self::assertInstanceOf( DateTimeImmutable::class, $earliest );
			self::assertSame( 'UTC', $earliest->getTimezone()->getName() );
			self::assertSame( '2026-03-08T02:30:00+00:00', $earliest->format( DATE_ATOM ) );

			$evidence = $repo->latest_authenticated_delivery( ProviderCode::parse( 'gh' ) );
			self::assertNotNull( $evidence );
			self::assertSame( '2026-03-08 02:30:00', $evidence->received_at );
			self::assertSame(
				array( 'R_utc-gap' => '2026-03-08 02:30:00' ),
				$repo->latest_verified_repository_deliveries( ProviderCode::parse( 'gh' ), array( 'R_utc-gap' ) )
			);

			$claimed = $repo->claim_next();
			self::assertInstanceOf( DeploymentAttempt::class, $claimed );
			$mutating = $repo->mark_mutation_started(
				$claimed->get_id(),
				new DateTimeImmutable( '2026-03-08 07:31:00', $karachi )
			);
			self::assertInstanceOf( DeploymentAttempt::class, $mutating );
			self::assertSame( '2026-03-08 02:31:00', $mutating->safe_data()['mutation_started_at'] );

			$attention = $repo->finish(
				$claimed->get_id(),
				DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ),
				new DateTimeImmutable( '2026-03-07 21:32:00', $eastern )
			);
			self::assertSame( '2026-03-08 02:32:00', $attention->safe_data()['finished_at'] );

			$resolved = $repo->resolve_needs_attention(
				$claimed->get_id(),
				$claimed->get_correlation_id(),
				9,
				new DateTimeImmutable( '2026-03-08 07:33:00', $karachi )
			);
			self::assertSame( '2026-03-08 02:33:00', $resolved->safe_data()['resolved_at'] );

			$activity_row = $this->database->activity_rows[1] ?? null;
			self::assertIsArray( $activity_row );
			self::assertGreaterThanOrEqual( (string) $activity_row['started_at'], (string) $activity_row['sort_at'] );
			self::assertSame( '2026-03-08 02:33:00', $activity_row['deployment_resolved_at'] );
			$facts = json_decode( (string) $activity_row['facts'], true );
			self::assertIsArray( $facts );
			self::assertSame( '2026-03-08 02:31:00', $facts['deployment_mutation_started_at'] );
			self::assertSame( '2026-03-08 02:32:00', $facts['deployment_finished_at'] );
			self::assertSame( '2026-03-08 02:33:00', $facts['deployment_resolved_at'] );
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores the timezone after this isolation test.
			date_default_timezone_set( $previous_timezone );
		}
	}

	public function test_delayed_claim_updates_activity_sort_at_once_without_moving_started_at(): void {
		$repo = $this->new_repository( activity: new ActivityStore( $this->database, self::ACTIVITY_TABLE ) );

		$queued = $repo->admit_webhook_batch(
			'gh',
			'delivery-delayed-claim',
			hash( 'sha256', 'delivery-delayed-claim' ),
			array( $this->target( 'delayed-claim' ) )
		)[0];
		self::assertSame( 'queued', $this->database->activity_rows[0]['deployment_state'] );

		// Simulate a 39-minute WP-Cron queue delay before the worker claims the row.
		$this->database->activity_rows[0]['started_at'] = '2026-07-23 10:00:00';
		$this->database->activity_rows[0]['sort_at']    = '2026-07-23 10:00:00';

		$before_claim = gmdate( 'Y-m-d H:i:s' );
		$claimed      = $repo->claim_next();
		$after_claim  = gmdate( 'Y-m-d H:i:s' );

		self::assertInstanceOf( DeploymentAttempt::class, $claimed );
		self::assertSame( $queued->get_id(), $claimed->get_id() );
		self::assertSame( 'running', $this->database->activity_rows[0]['deployment_state'] );
		self::assertSame( '2026-07-23 10:00:00', $this->database->activity_rows[0]['started_at'] );
		$claimed_sort_at = (string) $this->database->activity_rows[0]['sort_at'];
		self::assertGreaterThanOrEqual( $before_claim, $claimed_sort_at );
		self::assertLessThanOrEqual( $after_claim, $claimed_sort_at );

		// Subsequent progress while already running must preserve the running-claim timestamp.
		$this->database->activity_rows[0]['sort_at'] = '2026-07-23 10:39:00';
		$repo->mark_mutation_started( $claimed->get_id(), new DateTimeImmutable( '2026-07-23 10:40:00 UTC' ) );
		self::assertSame( '2026-07-23 10:00:00', $this->database->activity_rows[0]['started_at'] );
		self::assertSame( '2026-07-23 10:39:00', $this->database->activity_rows[0]['sort_at'] );
	}

	/**
	 * @param (callable(): DateTimeImmutable)|null  $clock
	 * @param (callable(positive-int): string)|null $random_bytes
	 */
	private function new_repository(
		?object $database = null,
		string $table_name = self::ATTEMPTS_TABLE,
		?callable $clock = null,
		?callable $random_bytes = null,
		?Database $database_lifecycle = null,
		mixed $configured_max_attempt_rows = null,
		?ActivityStore $activity = null
	): DeploymentAttemptRepository {
		return new DeploymentAttemptRepository(
			$database ?? $this->database,
			$table_name,
			$clock,
			$random_bytes,
			$database_lifecycle ?? $this->database_lifecycle,
			$configured_max_attempt_rows,
			$activity
		);
	}

	private function repository_with_maximum(
		mixed $maximum_rows = null,
		?Database $database_lifecycle = null
	): DeploymentAttemptRepository {
		return $this->new_repository(
			clock: self::fixed_clock(),
			random_bytes: $this->deterministic_random_bytes(),
			database_lifecycle: $database_lifecycle,
			configured_max_attempt_rows: $maximum_rows
		);
	}

	/** @return callable(): DateTimeImmutable */
	private static function fixed_clock( string $time = self::DEFAULT_TIME ): callable {
		return static fn (): DateTimeImmutable => new DateTimeImmutable( $time );
	}

	/** @return callable(positive-int): string */
	private function deterministic_random_bytes(): callable {
		return function ( int $length ): string {
			return str_repeat( chr( $this->random_byte++ ), $length );
		};
	}

	private function enable_activity_schema(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
	}

	/**
	 * @param list<list<object>>                                                   $other_read_results
	 * @param callable(DeploymentAttempt, ActivityConnection, ArrayObject<int, string>): void $scenario
	 * @param list<string>                                                         $expected_events
	 */
	private function with_failing_activity_listener( array $other_read_results, callable $scenario, array $expected_events ): void {
		$this->enable_activity_schema();
		$this->repository    = $this->new_repository(
			clock: self::fixed_clock( '2026-11-27 00:00:00 UTC' ),
			activity: new ActivityStore( $this->activity_reading_connection(), self::ACTIVITY_TABLE )
		);
		$running             = $this->manual( 'example' );
		$other               = new ActivityConnection();
		$other->read_results = $other_read_results;
		/** @var ArrayObject<int, string> $events */
		$events = new ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $events ): void {
			$events->append( 'listener ' . $record['correlation'][0] );
			throw new DomainException( 'Listener failure.' );
		};
		try {
			$scenario( $running, $other, $events );
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'] );
		}

		self::assertSame( $expected_events, $events->getArrayCopy() );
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
		return new class( $this->database ) extends wpdb {
			public function __construct( private AttemptRepositoryDatabase $database ) {}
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
					// The fixture never sets unwritten columns.
					static fn ( array $row ): object => (object) ( $row + array(
						'stage'        => '',
						'reason'       => '',
						'completed_at' => null,
					) ),
					array_values( $rows )
				);
			}
			/**
			 * @param string $query
			 * @return int|bool
			 */
			public function query( $query ) {
				$sql = (string) $query;
				// The fixture does not evaluate the completing write's completion-time condition.
				if ( 1 === preg_match( "/^(.+ WHERE correlation = '([a-f0-9]{32})' AND status = 'incomplete') AND completed_at IS NULL$/", $sql, $match ) ) {
					foreach ( $this->database->activity_rows as $row ) {
						if ( $row['correlation'] === $match[2] && null !== ( $row['completed_at'] ?? null ) ) {
							return 0;
						}
					}
					$sql = $match[1];
				}
				return $this->database->query( $sql );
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

	/** @param callable(TemporaryDebugCapture): void $callback */
	private function with_debug_capture( string $prefix, callable $callback ): void {
		$directory = sys_get_temp_dir() . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => time() );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$callback( $capture );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock' ) as $file ) {
				if ( is_file( $directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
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

	/** @param array<int, string> $queries */
	private static function first_query_index( array $queries, string ...$needles ): ?int {
		foreach ( $queries as $index => $query ) {
			$matched = true;
			foreach ( $needles as $needle ) {
				if ( ! str_contains( $query, $needle ) ) {
					$matched = false;
					break;
				}
			}
			if ( $matched ) {
				return $index;
			}
		}

		return null;
	}

	/** @param array<int, string> $queries */
	private static function last_query_index( array $queries, string ...$needles ): ?int {
		return self::first_query_index( array_reverse( $queries, true ), ...$needles );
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

	/**
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 * @return T
	 */
	private function assert_throws(
		string $expected_class,
		callable $callback,
		?string $expected_message = null,
		?int $expected_code = null
	): Throwable {
		$caught = null;
		try {
			$callback();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught );
		self::assertSame( $expected_class, $caught::class );
		if ( null !== $expected_message ) {
			self::assertSame( $expected_message, $caught->getMessage() );
		}
		if ( null !== $expected_code ) {
			self::assertSame( $expected_code, $caught->getCode() );
		}

		return $caught;
	}

	private function assert_blocked_by_unsupported_database( string $slug ): void {
		foreach ( array(
			fn () => $this->repository->recent_history(),
			fn () => $this->manual( $slug ),
		) as $operation ) {
			$failure = $this->assert_throws( DeploymentStorageFailure::class, $operation );
			self::assertTrue( $failure->is_database_unsupported() );
		}

		self::assertSame( array(), $this->database->queries );
		self::assertSame( array(), $this->database->rows );
	}

	private function assert_single_debounce_read( ActivityConnection $connection, int $queries_before, int $expected_inserts ): void {
		self::assertCount( $expected_inserts, $connection->inserted );
		self::assertSame( array( $connection->queries[ $queries_before ] ), array_slice( $connection->queries, $queries_before ) );
		self::assertStringStartsWith( 'SELECT status,reason,started_at FROM', $connection->queries[ $queries_before ] );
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
		$queries  = $this->recorded_queries();
		$last_key = array_key_last( $queries );
		self::assertNotNull( $last_key );
		self::assertSame( 'ROLLBACK', $queries[ $last_key ] );
	}

	private function query_count( string $sql ): int {
		return count( array_keys( $this->recorded_queries(), $sql, true ) );
	}

	private function assert_commit_checked(): void {
		$queries  = $this->recorded_queries();
		$last_key = array_key_last( $queries );
		self::assertNotNull( $last_key );
		self::assertSame( 'COMMIT', $queries[ $last_key - 1 ] );
		self::assertStringStartsWith( 'SELECT 1 WHERE @ran_booster_deployment_session', $queries[ $last_key ] );
	}

	private function admit_and_finish_manual_update( string $slug, string $outcome_code, ?string $resolved_ref = null ): DeploymentAttempt {
		$attempt = $this->repository->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_' . $slug, $this->request( $slug ), 'main', 'branch', 1 );
		if ( null !== $resolved_ref ) {
			$this->repository->record_resolved_ref( $attempt->get_id(), $resolved_ref );
		}
		return $this->repository->finish( $attempt->get_id(), DeploymentOutcome::from_code( $outcome_code ) );
	}

	private function manual( string $slug ): DeploymentAttempt {
		return $this->repository->admit_and_claim_manual( 'install', 'plugin', 'gh', 'R_' . $slug, $this->request( $slug, false ), 'main', 'branch', 0 );
	}

	private function webhook( string $slug, ?string $delivery_id = null, string $type = 'plugin' ): DeploymentAttempt {
		$delivery = $delivery_id ?? 'delivery-' . $slug;
		return $this->repository->admit_webhook_batch(
			'gh',
			$delivery,
			hash( 'sha256', $delivery ),
			array( $this->target( $slug, $type ) )
		)[0];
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
		return array(
			'package_type'            => $type,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_' . $slug,
			'requested_ref'           => 'main',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'request'                 => $this->request( $slug ),
		);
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

	/**
	 * Read the recorded SQL again; repository calls add to it.
	 *
	 * @return array<int, string>
	 */
	private function recorded_queries(): array {
		return $this->database->queries;
	}
}
