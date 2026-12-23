<?php

declare(strict_types=1);

namespace RAN\Tests\Activity;

use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Activity\BoundActivityReporter;
use RAN\Activity\ProgressOnly;
use RAN\Activity\RecordedActivityOperation;
use RAN\AdoptionIdentity;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Tests\RANBoosterTestCase;

require_once __DIR__ . '/ActivityWordPressFunctions.php';
require_once __DIR__ . '/ActivityConnection.php';

final class ActivityStoreTest extends RANBoosterTestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	private ActivityConnection $connection;
	private ActivityStore $store;

	#[\PHPUnit\Framework\Attributes\Before]
	protected function prepare_store(): void {
		$this->connection                        = new ActivityConnection();
		$this->store                             = new ActivityStore( $this->connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
	}

	/** @return array{subject_type:string,subject_identity:string,adoption_token:string,context:string,purpose:string,provenance:string} */
	public static function capture(): array {
		return array(
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/example.php',
			'adoption_token'   => AdoptionIdentity::create( 'gh', '123' ),
			'context'          => 'source-and-access-fingerprint',
			'purpose'          => 'release.check',
			'provenance'       => 'core',
		);
	}

	public static function request(): ActivityRequest {
		return new ActivityRequest( 'release.check', new RepositoryReference( 'owner/repository', '123', false, null ), 'plugin', 'example/example.php' );
	}

	public function test_optional_unavailable_storage_does_not_capture_or_throw(): void {
		$GLOBALS['ran_booster_activity_options'] = array();
		self::assertNull( $this->store->begin( 'gh', self::request(), self::capture() ) );
		self::assertSame( array(), $this->connection->inserted );
		$operation = new RecordedActivityOperation( $this->store, null );
		$operation->progress( 'checking' );
		$operation->complete( 'succeeded', 'no_candidates' );
		self::assertSame( array(), $this->connection->queries );
	}

	public function test_unexpected_option_callback_exception_is_not_an_optional_failure(): void {
		$failure                                        = new \RuntimeException( 'Unexpected option callback failure.' );
		$GLOBALS['ran_booster_activity_option_failure'] = $failure;
		try {
			$this->store->begin( 'gh', self::request(), self::capture() );
			self::fail( 'The callback exception must propagate.' );
		} catch ( \RuntimeException $caught ) {
			self::assertSame( $failure, $caught );
		} finally {
			unset( $GLOBALS['ran_booster_activity_option_failure'] );
		}
		self::assertSame( array(), $this->connection->inserted );
	}

	public function test_bound_capture_exception_propagates_without_returning_a_noop_operation(): void {
		$reporter = new BoundActivityReporter(
			$this->store,
			'gh',
			static function (): never {
				throw new \RuntimeException( 'Unexpected capture failure.' );
			}
		);
		$this->expectExceptionMessage( 'Unexpected capture failure.' );
		$reporter->begin( self::request() );
	}

	public function test_missing_connection_and_malformed_rows_remain_unavailable(): void {
		$store = new ActivityStore( new \stdClass() );
		self::assertNull( $store->begin( 'gh', self::request(), self::capture() ) );
		self::assertFalse( $store->install() );
		self::assertFalse( $store->progress( 1, 'checking' ) );
		self::assertFalse( $store->complete( 1, 'succeeded', 'checked' ) );
		self::assertFalse( $store->activity_history()['available'] );
		self::assertFalse( $store->prune( array() ) );
		$this->connection->read_results = array( array( array( 'unsafe' => array() ) ) );
		self::assertFalse( $this->store->activity_history()['available'] );
	}

	public function test_refused_and_failed_writes_log_one_code_only_line(): void {
		$this->start_log_capture();
		try {
			$id      = $this->store->begin( 'gh', self::request(), self::capture() );
			$queries = count( $this->connection->queries );
			self::assertFalse( $this->store->complete( $id, 'unknown', 'checked' ) );
			self::assertFalse( $this->store->progress( $id, 'checking', 'Authorization: Bearer marker-credential-1234' ) );
			self::assertCount( $queries, $this->connection->queries, 'A refused write still reaches no SQL.' );
			$this->connection->query_results = array( 0, false );
			self::assertFalse( $this->store->progress( $id, 'checking' ) );
			self::assertFalse( $this->store->progress( $id, 'checking' ) );
			self::assertFalse( $this->store->complete( null, 'succeeded', 'checked' ) );
			$this->connection->fail_insert = true;
			self::assertNull( $this->store->begin( 'gh', self::request(), self::capture() ) );
			$GLOBALS['ran_booster_activity_options'] = array();
			self::assertNull( $this->store->begin( 'gh', self::request(), self::capture() ) );
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
		$correlation = $this->connection->inserted[0]['correlation'];
		self::assertIsString( $correlation );
		$prefix = '[ran-booster] An Activity write was not recorded. ';
		self::assertSame(
			array(
				$prefix . '{"step":"activity.complete","event":"refused","operation":"release.check","correlation_id":"' . $correlation . '"}',
				$prefix . '{"step":"activity.progress","event":"refused","operation":"release.check","correlation_id":"' . $correlation . '"}',
				$prefix . '{"step":"activity.progress","event":"failed","operation":"release.check","correlation_id":"' . $correlation . '"}',
				$prefix . '{"step":"activity.begin","event":"failed","operation":"release.check"}',
				$prefix . '{"step":"activity.begin","event":"unavailable","operation":"release.check"}',
			),
			$lines
		);
		foreach ( array( 'marker-credential', 'owner/repository', 'example/example.php', 'source-and-access' ) as $private ) {
			self::assertStringNotContainsString( $private, implode( "\n", $lines ) );
		}
	}

	public function test_begin_captures_exact_lifetime_and_rejects_wrong_provider(): void {
		$capture = self::capture();
		self::assertSame( 1, $this->store->begin( 'gh', self::request(), $capture ) );
		self::assertSame( $capture['adoption_token'], $this->connection->inserted[0]['adoption_token'] );
		self::assertNull( $this->store->begin( 'bb', self::request(), $capture ) );
		self::assertCount( 1, $this->connection->inserted );
	}

	public function test_deployment_lifecycle_can_reuse_its_correlation_for_atomic_updates(): void {
		$correlation = str_repeat( 'a', 32 );
		self::assertSame( 1, $this->store->begin( 'gh', self::request(), self::capture(), $correlation ) );
		self::assertSame( $correlation, $this->connection->inserted[0]['correlation'] );
		self::assertTrue( $this->store->progress_by_correlation( $correlation, 'deployment.running', facts: array( 'deployment_requested_ref' => str_repeat( 'x', 255 ) ) ) );
		$query = end( $this->connection->queries );
		self::assertIsString( $query );
		self::assertStringContainsString( 'WHERE correlation = %s AND status = \'incomplete\'', $query );
		self::assertTrue( $this->store->complete_by_correlation( $correlation, 'succeeded', 'deployed', 'deployed' ) );
		$query = end( $this->connection->queries );
		self::assertIsString( $query );
		self::assertStringContainsString( 'WHERE correlation = %s AND status = \'incomplete\'', $query );
	}

	/**
	 * @param array<string, string|null> $overrides
	 * @return array<string, string|null>
	 */
	private static function stored_row( array $overrides = array() ): array {
		return $overrides + array(
			'correlation'      => str_repeat( 'a', 32 ),
			'operation'        => 'release.check',
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/example.php',
			'status'           => 'succeeded',
			'stage'            => '',
			'reason'           => 'no_candidates',
			'actor'            => '7',
			'started_at'       => '2026-11-27 10:00:00',
			'completed_at'     => ActivityConnection::WRITTEN,
			'facts'            => '[]',
			'provenance'       => 'core',
			'message'          => 'Private free text.',
			'adoption_token'   => 'private-token',
		);
	}

	/** @return \ArrayObject<int, array<string, mixed>> */
	private static function listen(): \ArrayObject {
		$heard = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard ): void {
			$heard->append( $record );
		};
		return $heard;
	}

	#[\PHPUnit\Framework\Attributes\After]
	protected function forget_listeners(): void {
		unset( $GLOBALS['ran_booster_activity_listeners'] );
		// Outcomes a throwing listener left waiting are drained with nothing attached.
		ActivityStore::announce_held();
		unset( $GLOBALS['ran_booster_activity_fired'] );
	}

	public function test_an_outcome_written_by_id_is_announced_once_with_only_the_public_fields(): void {
		$heard                          = self::listen();
		$this->connection->read_results = array( array( (object) self::stored_row() ) );

		self::assertTrue( $this->store->complete( 1, 'succeeded', 'no_candidates' ) );

		self::assertSame(
			array(
				array(
					'correlation'      => str_repeat( 'a', 32 ),
					'operation'        => 'release.check',
					'provider'         => 'gh',
					'subject_type'     => 'plugin',
					'subject_identity' => 'example/example.php',
					'status'           => 'succeeded',
					'reason'           => 'no_candidates',
					'actor'            => 7,
					'started_at'       => '2026-11-27 10:00:00',
					'completed_at'     => $this->connection->written_completion(),
				),
			),
			$heard->getArrayCopy()
		);

		// A repeat changes no row, so it only confirms the stored outcome.
		$this->connection->query_results = array( 0 );
		$this->connection->read_results  = array( array( (object) array_intersect_key( self::stored_row() + array( 'effect' => 'none' ), array_flip( array( 'status', 'reason', 'message', 'remediation', 'facts', 'effect' ) ) ) ) );
		$this->store->complete( 1, 'succeeded', 'no_candidates' );
		self::assertCount( 1, $heard );
	}

	public function test_correlated_outcomes_wait_for_the_transaction_and_a_rollback_drops_them(): void {
		$heard       = self::listen();
		$correlation = str_repeat( 'a', 32 );

		self::assertTrue( $this->store->complete_by_correlation( $correlation, 'succeeded', 'deployed' ) );
		$this->store->settle_transaction( false );
		$this->store->settle_transaction( true );
		self::assertTrue( $this->store->progress_by_correlation( $correlation, 'deployment.mutating' ) );
		$this->store->settle_transaction( true );
		self::assertCount( 0, $heard );

		$facts = array(
			'deployment_outcome' => 'interrupted',
			'deployment_state'   => 'needs_attention',
		);
		$row   = self::stored_row(
			array(
				'status' => 'incomplete',
				'stage'  => 'deployment.needs_attention',
				'reason' => '',
				'facts'  => (string) wp_json_encode( $facts ),
			)
		);
		// The empty result answers the write's own storage check; the row answers the announcement.
		$this->connection->read_results = array( array(), array( (object) $row ) );
		self::assertTrue( $this->store->progress_by_correlation( $correlation, 'deployment.needs_attention', facts: $facts ) );
		self::assertCount( 0, $heard );
		$this->store->settle_transaction( true );
		$this->store->settle_transaction( true );

		self::assertCount( 1, $heard );
		self::assertSame( array( 'needs_attention', 'interrupted' ), array( $heard[0]['status'] ?? null, $heard[0]['reason'] ?? null ) );
	}

	/** @return iterable<string, array{array<string, string|null>}> */
	public static function rows_that_do_not_hold_the_write(): iterable {
		yield 'still the earlier row' => array(
			array(
				'status'       => 'incomplete',
				'reason'       => '',
				'completed_at' => null,
			),
		);
		yield 'another outcome' => array( array( 'status' => 'failed' ) );
		yield 'another reason' => array( array( 'reason' => 'update_available' ) );
		yield 'other facts' => array( array( 'facts' => '{}' ) );
		yield 'no completion time' => array( array( 'completed_at' => null ) );
		yield 'another completion time' => array( array( 'completed_at' => '2026-11-27 10:00:01' ) );
	}

	/** @param array<string, string|null> $overrides */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'rows_that_do_not_hold_the_write' )]
	public function test_a_row_that_does_not_hold_the_write_fires_nothing_and_logs_codes_only( array $overrides ): void {
		$heard                          = self::listen();
		$this->connection->read_results = array( array( (object) self::stored_row( $overrides ) ) );
		$this->start_log_capture();
		try {
			self::assertTrue( $this->store->complete( 1, 'succeeded', 'no_candidates' ) );
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertCount( 0, $heard );
		self::assertSame( array( '[ran-booster] An Activity action was not fired. {"step":"activity.recorded","event":"unconfirmed"}' ), $lines );
	}

	/** @return iterable<string, array{array<string, string>, string, string, string}> */
	public static function published_values(): iterable {
		$plain = array(
			'operation' => 'release.check',
			'reason'    => 'no_candidates',
		);
		foreach ( array(
			'installed plugin slug' => array( 'plugin', 'my-plugin', 'core' ),
			'plugin slug with ghs-' => array( 'plugin', 'highs-scores', 'core' ),
			'plugin path with ghs-' => array( 'plugin', 'laughs-plugin/laughs-plugin.php', 'core' ),
			'single file plugin'    => array( 'plugin', 'hello.php', 'core' ),
			'theme'                 => array( 'theme', 'twentytwentyfive', 'core' ),
			'theme with ghs-'       => array( 'theme', 'highs-and-lows', 'core' ),
			'repository name'       => array( 'repository', 'owner/example', 'core' ),
			'repository with ghs-'  => array( 'repository', 'owner/highs-scores', 'core' ),
			'repository with ghp-'  => array( 'repository', 'acme/ghp-pages', 'core' ),
			'repository with CATBB' => array( 'repository', 'acme/CATBB', 'core' ),
			'repository identity'   => array( 'repository', 'gh:123456', 'core' ),
			'provider'              => array( 'provider', 'gh', 'provider' ),
			'provider with ghs-'    => array( 'provider', 'highs-git', 'provider' ),
		) as $name => list( $type, $identity, $provenance ) ) {
			yield $name => array(
				array(
					'subject_type'     => $type,
					'subject_identity' => $identity,
					'provenance'       => $provenance,
				) + $plain,
				$identity,
				'release.check',
				'no_candidates',
			);
		}
		yield 'a sentence as an identity' => array(
			array(
				'subject_type'     => 'repository',
				'subject_identity' => 'please keep this private',
			) + $plain,
			'',
			'release.check',
			'no_candidates',
		);
		yield 'a provider-reported repository identity' => array(
			array(
				'subject_type'     => 'repository',
				'subject_identity' => '123456',
				'provenance'       => 'provider',
			) + $plain,
			'',
			'release.check',
			'no_candidates',
		);
		foreach ( array(
			'a URL as a repository'              => array( 'repository', 'https://example.com/x' ),
			'a short URL as a repository'        => array( 'repository', 'https://x/y' ),
			'an absolute path as a repository'   => array( 'repository', '/abs/path' ),
			'a short absolute repository path'   => array( 'repository', '/abs' ),
			'an empty segment in a repository'   => array( 'repository', 'owner//repo' ),
			'a dot repository'                   => array( 'repository', '.' ),
			'a dot-dot repository'               => array( 'repository', '..' ),
			'a leading dot repository'           => array( 'repository', './repo' ),
			'a leading dot-dot repository'       => array( 'repository', '../repo' ),
			'a trailing dot-dot repository'      => array( 'repository', 'owner/..' ),
			'an embedded dot-dot repository'     => array( 'repository', 'owner/../repo' ),
			'a ghp token as a repository'        => array( 'repository', 'ghp_example' ),
			'a nested ghp token in a repository' => array( 'repository', 'owner/ghp_example' ),
			'a gho token as a repository'        => array( 'repository', 'gho_example' ),
			'a ghu token as a repository'        => array( 'repository', 'ghu_example' ),
			'a ghs token as a repository'        => array( 'repository', 'ghs_example' ),
			'a ghr token as a repository'        => array( 'repository', 'ghr_example' ),
			'a fine-grained PAT as a repository' => array( 'repository', 'github_pat_example' ),
			'an ATBB token as a repository'      => array( 'repository', 'ATBBexample' ),
			'a colon ATBB token in a repository' => array( 'repository', 'gh:ATBBexample' ),
			'an ATCTT token as a repository'     => array( 'repository', 'ATCTTexample' ),
			'an ATATT token as a repository'     => array( 'repository', 'ATATTexample' ),
			'a dot plugin'                       => array( 'plugin', '.' ),
			'a leading dot plugin path'          => array( 'plugin', './hello.php' ),
			'a dotfile plugin'                   => array( 'plugin', '.php' ),
			'a dotfile in a plugin folder'       => array( 'plugin', 'folder/..php' ),
			'a path outside the plugin shape'    => array( 'plugin', '/var/www/private.php' ),
			'a plugin path without php'          => array( 'plugin', 'folder/readme.txt' ),
			'a leading dot theme path'           => array( 'theme', './style' ),
		) as $name => list( $rejected_type, $rejected_identity ) ) {
			yield $name => array(
				array(
					'subject_type'     => $rejected_type,
					'subject_identity' => $rejected_identity,
				) + $plain,
				'',
				'release.check',
				'no_candidates',
			);
		}
		$token = 'ghp_abcdefghijklmnopqrstuvwxyz0123456789';
		// A token-shaped reason is now refused before storage; a stored token operation is still screened on the way out.
		yield 'a token as the operation' => array(
			array( 'operation' => $token ),
			'example/example.php',
			'',
			'no_candidates',
		);
		yield 'stored branch install normalizes to package.install' => array(
			array( 'operation' => 'install' ),
			'example/example.php',
			'package.install',
			'no_candidates',
		);
		yield 'stored branch update normalizes to package.update' => array(
			array( 'operation' => 'update' ),
			'example/example.php',
			'package.update',
			'no_candidates',
		);
		yield 'directional package.switch stays package.switch' => array(
			array( 'operation' => 'package.switch' ),
			'example/example.php',
			'package.switch',
			'no_candidates',
		);
		yield 'directional package.switch_to_branch stays package.switch_to_branch' => array(
			array( 'operation' => 'package.switch_to_branch' ),
			'example/example.php',
			'package.switch_to_branch',
			'no_candidates',
		);
	}

	/** @param array<string, string> $stored */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'published_values' )]
	public function test_published_values_are_screened_when_the_action_fires( array $stored, string $identity, string $operation, string $reason ): void {
		$heard                          = self::listen();
		$row                            = self::stored_row( $stored );
		$this->connection->read_results = array( array( (object) $row ) );

		self::assertTrue( $this->store->complete( 1, 'succeeded', (string) $row['reason'] ) );

		self::assertCount( 1, $heard );
		self::assertSame( array( $identity, $operation, $reason ), array( $heard[0]['subject_identity'] ?? null, $heard[0]['operation'] ?? null, $heard[0]['reason'] ?? null ) );
	}

	public function test_without_a_listener_nothing_is_read_or_fired(): void {
		self::assertTrue( $this->store->complete( 1, 'succeeded', 'no_candidates' ) );

		self::assertSame( array(), $GLOBALS['ran_booster_activity_fired'] ?? array() );
		self::assertSame( array(), array_filter( $this->connection->queries, static fn ( string $sql ): bool => str_starts_with( $sql, 'SELECT' ) ) );
	}

	public function test_an_all_listener_receives_the_record(): void {
		$GLOBALS['ran_booster_activity_listeners']['all'] = static function (): void {};
		$this->connection->read_results                   = array( array( (object) self::stored_row() ) );

		self::assertTrue( $this->store->complete( 1, 'succeeded', 'no_candidates' ) );

		self::assertSame( 'example/example.php', $GLOBALS['ran_booster_activity_fired'][0][1][0]['subject_identity'] );
	}

	public function test_a_listener_exception_propagates_and_never_repeats_an_outcome(): void {
		$calls = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $calls ): void {
			$calls->append( $record['correlation'] );
			if ( 1 === count( $calls ) ) {
				throw new \DomainException( 'Listener failure.' );
			}
		};
		$this->connection->read_results = array( array(), array(), array( (object) self::stored_row() ), array( (object) self::stored_row( array( 'correlation' => str_repeat( 'b', 32 ) ) ) ) );
		self::assertTrue( $this->store->complete_by_correlation( str_repeat( 'a', 32 ), 'succeeded', 'no_candidates' ) );
		self::assertTrue( $this->store->complete_by_correlation( str_repeat( 'b', 32 ), 'succeeded', 'no_candidates' ) );

		try {
			$this->store->settle_transaction( true );
			self::fail( 'The listener exception must reach the caller.' );
		} catch ( \DomainException ) {
			self::assertSame( array( str_repeat( 'a', 32 ) ), $calls->getArrayCopy() );
		}
		// The second outcome still waits; it fires once when Booster next announces, and the first never repeats.
		ActivityStore::announce_held();
		$this->store->settle_transaction( true );
		ActivityStore::announce_held();

		self::assertSame( array( str_repeat( 'a', 32 ), str_repeat( 'b', 32 ) ), $calls->getArrayCopy() );
	}

	public function test_outcomes_wait_for_the_outermost_work_and_a_throwing_listener_runs_after_it(): void {
		$events = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function () use ( $events ): void {
			$events->append( 'listener' );
			throw new \DomainException( 'Listener failure.' );
		};
		$this->connection->read_results = array( array( (object) self::stored_row() ) );

		try {
			ActivityStore::announce_after(
				function () use ( $events ): void {
					ActivityStore::announce_after(
						function () use ( $events ): void {
							self::assertTrue( $this->store->complete( 1, 'succeeded', 'no_candidates' ) );
							$events->append( 'inner work finished' );
						}
					);
					$events->append( 'completion work' );
				}
			);
			self::fail( 'The listener exception must reach the caller.' );
		} catch ( \DomainException ) {
			$events->append( 'caller' );
		}

		self::assertSame( array( 'inner work finished', 'completion work', 'listener', 'caller' ), $events->getArrayCopy() );
	}

	public function test_work_that_throws_keeps_its_stored_outcome_queued_for_the_next_announcement(): void {
		$heard                          = self::listen();
		$this->connection->read_results = array( array( (object) self::stored_row() ) );
		$failure                        = new \RuntimeException( 'Booster work failed after storing its outcome.' );

		try {
			ActivityStore::announce_after(
				function () use ( $failure ): never {
					$this->store->complete( 1, 'succeeded', 'no_candidates' );
					throw $failure;
				}
			);
		} catch ( \RuntimeException $caught ) {
			self::assertSame( $failure, $caught );
		}

		// No listener runs while the work's exception unwinds; the outcome waits for Booster's next announcement.
		self::assertCount( 0, $heard );
		ActivityStore::announce_held();
		self::assertCount( 1, $heard );
	}

	public function test_work_ending_the_request_announces_what_it_holds_first(): void {
		$heard                          = self::listen();
		$this->connection->read_results = array( array( (object) self::stored_row() ) );

		ActivityStore::announce_after(
			function () use ( $heard ): void {
				$this->store->complete( 1, 'succeeded', 'no_candidates' );
				self::assertCount( 0, $heard );
				ActivityStore::announce_held();
				self::assertCount( 1, $heard );
			}
		);

		self::assertCount( 1, $heard );
	}

	public function test_a_repeated_needs_attention_write_keeps_its_first_completion_time_and_fires_nothing(): void {
		$heard       = self::listen();
		$facts       = array(
			'deployment_outcome' => 'interrupted',
			'deployment_state'   => 'needs_attention',
		);
		$correlation = str_repeat( 'a', 32 );
		// The row already has its completion time, so the completing write changes nothing; the revision then lands.
		$this->connection->query_results = array( 0, 1 );
		$this->start_log_capture();
		try {
			self::assertTrue( $this->store->progress_by_correlation( $correlation, 'deployment.needs_attention', 'A revised diagnosis.', $facts ) );
			$this->store->settle_transaction( true );
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertSame(
			array(
				"UPDATE ran_booster_activity SET stage = %s, message = %s, facts = %s, completed_at = %s, deployment_attempt_id = NULL, deployment_state = %s, deployment_resolved_at = NULL WHERE correlation = %s AND status = 'incomplete' AND completed_at IS NULL",
				"UPDATE ran_booster_activity SET stage = %s, message = %s, facts = %s, deployment_attempt_id = NULL, deployment_state = %s, deployment_resolved_at = NULL WHERE correlation = %s AND status = 'incomplete'",
			),
			array_slice( array_column( $this->connection->prepared, 'sql' ), -2 )
		);
		// Nothing is announced or read back, whatever second the repeat falls in.
		self::assertCount( 0, $heard );
		self::assertSame( array(), $lines );
	}

	public function test_needs_attention_keeps_row_incomplete_announces_once_and_progress_stays_silent(): void {
		$heard      = self::listen();
		$connection = new InMemoryActivityConnection();
		$store      = new ActivityStore( $connection );
		$id         = $store->begin(
			'gh',
			new ActivityRequest( 'package.update', null, 'plugin', 'example/example.php' ),
			array(
				'purpose'        => null,
				'adoption_token' => null,
			) + self::capture()
		);
		self::assertIsInt( $id );

		self::assertTrue( $store->progress( $id, 'checking', 'Working.' ) );
		self::assertCount( 0, $heard );
		self::assertNull( $connection->rows[0]['completed_at'] );

		ActivityStore::announce_after(
			static function () use ( $store, $id, $heard ): void {
				self::assertTrue( $store->needs_attention( $id, 'release_update.unconfirmed', 'Could not confirm.' ) );
				self::assertCount( 0, $heard );
			}
		);
		self::assertCount( 1, $heard );
		self::assertSame( array( 'incomplete', 'release_update.unconfirmed', '' ), array( $connection->rows[0]['status'], $connection->rows[0]['stage'], $connection->rows[0]['reason'] ) );
		self::assertSame( array( 'package.update', 'needs_attention', 'release_update.unconfirmed', $connection->rows[0]['completed_at'] ), array( $heard[0]['operation'] ?? null, $heard[0]['status'] ?? null, $heard[0]['reason'] ?? null, $heard[0]['completed_at'] ?? null ) );

		$first_completed = $connection->rows[0]['completed_at'];
		self::assertTrue( $store->needs_attention( $id, 'release_update.unconfirmed', 'Revised.' ) );
		self::assertCount( 1, $heard );
		self::assertSame( $first_completed, $connection->rows[0]['completed_at'] );
		self::assertFalse( $store->needs_attention( null, 'release_update.unconfirmed' ) );
		self::assertFalse( $store->needs_attention( $id, 'invalid stage' ) );
	}

	public function test_a_rollback_runs_no_listener_for_outcomes_still_queued(): void {
		$calls = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $calls ): void {
			$calls->append( $record['correlation'] );
			throw new \DomainException( 'Listener failure.' );
		};
		$this->connection->read_results = array( array(), array(), array( (object) self::stored_row() ), array(), array( (object) self::stored_row( array( 'correlation' => str_repeat( 'b', 32 ) ) ) ) );
		self::assertTrue( $this->store->complete_by_correlation( str_repeat( 'a', 32 ), 'succeeded', 'no_candidates' ) );
		self::assertTrue( $this->store->complete_by_correlation( str_repeat( 'b', 32 ), 'succeeded', 'no_candidates' ) );
		try {
			$this->store->settle_transaction( true );
			self::fail( 'The listener exception must reach the caller.' );
		} catch ( \DomainException ) {
			self::assertSame( array( str_repeat( 'a', 32 ) ), $calls->getArrayCopy() );
		}

		// A later transaction rolls back while the second outcome still waits: discarding runs no listener.
		self::assertTrue( $this->store->complete_by_correlation( str_repeat( 'c', 32 ), 'failed', 'deployment_failed' ) );
		$this->store->settle_transaction( false );
		self::assertSame( array( str_repeat( 'a', 32 ) ), $calls->getArrayCopy() );

		try {
			ActivityStore::announce_held();
			self::fail( 'The second listener exception must reach the caller.' );
		} catch ( \DomainException ) {
			// The rolled-back outcome never fires.
			self::assertSame( array( str_repeat( 'a', 32 ), str_repeat( 'b', 32 ) ), $calls->getArrayCopy() );
		}
	}

	public function test_a_listener_exception_from_an_explicit_announcement_leaves_the_rest_queued(): void {
		$calls = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $calls ): void {
			$calls->append( $record['reason'] );
			throw new \DomainException( 'Listener ' . count( $calls ) . '.' );
		};
		$this->connection->read_results = array( array( (object) self::stored_row() ), array( (object) self::stored_row( array( 'reason' => 'update_available' ) ) ) );

		try {
			ActivityStore::announce_after(
				function (): void {
					self::assertTrue( $this->store->complete( 1, 'succeeded', 'no_candidates' ) );
					self::assertTrue( $this->store->complete( 2, 'succeeded', 'update_available' ) );
					// The terminal response announces first; the first listener's exception unwinds through the hold.
					ActivityStore::announce_held();
				}
			);
			self::fail( 'The listener exception must reach the caller.' );
		} catch ( \DomainException $exception ) {
			// The first listener's own exception, with nothing chained from running the second one.
			self::assertSame( 'Listener 1.', $exception->getMessage() );
			self::assertNull( $exception->getPrevious() );
		}
		self::assertSame( array( 'no_candidates' ), $calls->getArrayCopy() );

		try {
			ActivityStore::announce_held();
			self::fail( 'The second listener exception must reach the caller.' );
		} catch ( \DomainException $exception ) {
			self::assertSame( 'Listener 2.', $exception->getMessage() );
		}
		self::assertSame( array( 'no_candidates', 'update_available' ), $calls->getArrayCopy() );
	}

	public function test_exact_correlation_lookup_is_bounded_and_validated(): void {
		$correlation = str_repeat( 'a', 32 );
		self::assertTrue( $this->store->activity_history( array( 'correlation' => $correlation ), limit: 2 )['available'] );
		$query = end( $this->connection->prepared );
		self::assertIsArray( $query );
		self::assertStringContainsString( 'CAST(correlation AS BINARY) = CAST(%s AS BINARY)', $query['sql'] );
		self::assertStringContainsString( 'LIMIT 2', (string) end( $this->connection->queries ) );
		self::assertContains( $correlation, $query['args'] );
		foreach ( array( '', str_repeat( 'a', 31 ), str_repeat( 'A', 32 ), $correlation . "\n", $correlation . 'password=canary' ) as $invalid ) {
			self::assertFalse( $this->store->activity_history( array( 'correlation' => $invalid ), limit: 2 )['available'] );
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProviderExternal( \RAN\Tests\Deployment\CredentialShapedRefTest::class, 'token_shapes' )]
	public function test_token_shaped_provider_text_is_refused_before_storage( string $token ): void {
		foreach ( array( 'diagnostic_code', 'installed_version', 'candidate_version', 'offered_version', 'webhook_local_code', 'deployment_package_slug', 'deployment_requested_ref', 'deployment_resolved_ref' ) as $key ) {
			self::assertFalse( $this->store->complete( 1, 'failed', 'provider_failed', facts: array( $key => $token ) ), $key );
		}
		self::assertFalse( $this->store->complete( 1, 'failed', $token ) );
		self::assertFalse( $this->store->progress( 1, $token ) );
		self::assertSame( array(), $this->connection->queries );
		self::assertSame( array(), $this->connection->prepared );
	}

	#[\PHPUnit\Framework\Attributes\DataProviderExternal( \RAN\Tests\Deployment\CredentialShapedRefTest::class, 'token_shapes' )]
	public function test_a_token_shaped_operation_never_reaches_an_insert( string $token ): void {
		// The second is a snake_case token that the operation pattern alone admits.
		foreach ( array( $token, 'ghp_' . str_repeat( 'canary', 4 ) ) as $operation ) {
			try {
				( new BoundActivityReporter( $this->store, 'gh', static fn (): ?array => null ) )->begin( new ActivityRequest( $operation ) );
				self::fail( 'A token-shaped operation was accepted.' );
			} catch ( \InvalidArgumentException $failure ) {
				self::assertSame( 'The activity target or operation is invalid.', $failure->getMessage() );
			}
		}
		self::assertSame( array(), $this->connection->inserted );
	}

	public function test_the_operation_grammar_is_unchanged_for_ordinary_codes(): void {
		$reporter = new BoundActivityReporter( $this->store, 'gh', static fn (): array => self::capture() );
		foreach ( array( 'example.stage..done', 'release.check', 'npm_publish' ) as $operation ) {
			$reporter->begin( new ActivityRequest( $operation, new RepositoryReference( 'owner/repository', '123', false, null ), 'plugin', 'example/example.php' ) );
		}
		self::assertSame( array( 'example.stage..done', 'release.check', 'npm_publish' ), array_column( $this->connection->inserted, 'operation' ) );
	}

	public function test_activity_store_step_and_reason_codes_reject_what_failure_text_rejects(): void {
		$reporter = new BoundActivityReporter( $this->store, 'gh', static fn (): array => self::capture() );
		$valid    = array( 'release.check', 'branch.check', 'package.adopt', 'facet-fixture.inspect' );
		foreach ( $valid as $code ) {
			$reporter->begin( new ActivityRequest( $code, new RepositoryReference( 'owner/repository', '123', false, null ), 'plugin', 'example/example.php' ) );
			self::assertTrue( $this->store->progress( 1, $code ), $code );
			self::assertTrue( $this->store->complete( 1, 'succeeded', $code ), $code );
		}
		self::assertSame( $valid, array_column( $this->connection->inserted, 'operation' ) );

		// Codes rejected by FailureText::identifier() or CredentialShapedRef fail fast in ActivityStore step and reason validation.
		$invalid = array(
			'example.stage..done',
			'release.',
			'npm_publish',
			'sha256_check',
			'x-token-auth',
			'ghp_example',
		);
		$queries = count( $this->connection->queries );
		foreach ( $invalid as $code ) {
			self::assertFalse( $this->store->progress( 1, $code ), $code );
			self::assertFalse( $this->store->complete( 1, 'failed', $code ), $code );
		}
		self::assertCount( $queries, $this->connection->queries );
	}

	public function test_legitimate_codes_versions_and_refs_are_stored(): void {
		$facts = array(
			'candidate_version'        => '1.0.0-beta.44+build.7',
			'deployment_requested_ref' => 'dependabot/npm_and_yarn/lodash-4.17.21',
			'deployment_resolved_ref'  => str_repeat( '0123456789abcdef', 2 ) . '01234567',
			'diagnostic_code'          => 'release_digest_mismatch',
			'webhook_local_code'       => 'http_403',
		);
		self::assertTrue( $this->store->complete( 1, 'failed', 'provider_rate_limited', facts: $facts ) );
		$complete = end( $this->connection->prepared );
		self::assertIsArray( $complete );
		self::assertContains( (string) wp_json_encode( $facts ), $complete['args'] );
		// A provider diagnostic code also needs the shared identifier shape, which a version-like value lacks.
		self::assertFalse( $this->store->complete( 1, 'failed', 'provider_failed', facts: array( 'diagnostic_code' => 'Release/Digest' ) ) );
	}

	public function test_branch_refusal_fact_accepts_only_the_closed_value(): void {
		self::assertTrue( $this->store->complete( 1, 'failed', 'policy_blocked', facts: array( 'branch_refusal' => 'target_is_working_copy' ) ) );
		$complete = end( $this->connection->prepared );
		self::assertIsArray( $complete );
		self::assertContains( '{"branch_refusal":"target_is_working_copy"}', $complete['args'] );
		foreach ( array( null, false, 1, 'future_reason', "target_is_working_copy\n", 'target_is_working_copy' . str_repeat( ' ', 300 ) . 'secret=canary' ) as $invalid ) {
			self::assertFalse( $this->store->complete( 1, 'failed', 'policy_blocked', facts: array( 'branch_refusal' => $invalid ) ) );
		}
	}

	public function test_optional_source_code_is_screened_without_losing_the_outcome(): void {
		foreach ( array(
			'abuse_detected',
			'secret_orchid',
			"bad\ncode",
			'api%2eerror',
			str_repeat( 'a', 65 ) . 'secret',
			42,
		) as $value ) {
			self::assertTrue( $this->store->complete( 1, 'failed', 'provider_failed', facts: array( 'source_code' => $value ) ) );
			$complete = end( $this->connection->prepared );
			self::assertIsArray( $complete );
			self::assertContains( 'abuse_detected' === $value ? '{"source_code":"abuse_detected"}' : '[]', $complete['args'] );
		}
	}

	public function test_runner_throw_fact_accepts_only_the_closed_value(): void {
		$correlation = str_repeat( 'a', 32 );
		self::assertTrue(
			$this->store->progress_by_correlation(
				$correlation,
				'deployment.needs_attention',
				facts: array(
					'deployment_state'      => 'needs_attention',
					'deployment_settled_by' => 'runner_throw',
				)
			)
		);
		$progress = end( $this->connection->prepared );
		self::assertIsArray( $progress );
		self::assertContains( '{"deployment_settled_by":"runner_throw","deployment_state":"needs_attention"}', $progress['args'] );
		self::assertTrue(
			$this->store->complete_by_correlation(
				$correlation,
				'failed',
				'worker_stopped',
				facts: array(
					'deployment_state'      => 'failed',
					'deployment_settled_by' => 'runner_throw',
				)
			)
		);
		$complete = end( $this->connection->prepared );
		self::assertIsArray( $complete );
		self::assertContains( '{"deployment_settled_by":"runner_throw","deployment_state":"failed"}', $complete['args'] );
		self::assertFalse( $this->store->progress_by_correlation( $correlation, 'deployment.running', facts: array( 'deployment_settled_by' => 'operator' ) ) );
		self::assertTrue( $this->store->progress_by_correlation( $correlation, 'deployment.operator_reviewed', facts: array( 'deployment_state' => 'needs_attention' ) ) );
		$review = end( $this->connection->prepared );
		self::assertIsArray( $review );
		self::assertContains( '{"deployment_state":"needs_attention"}', $review['args'] );
	}

	public function test_coupled_writes_reject_nontransactional_or_unknown_engines_before_mutation(): void {
		foreach ( array( 'MyISAM', 'MEMORY', null ) as $engine ) {
			$this->connection->engine = $engine;
			$correlation              = str_repeat( 'b', 32 );
			self::assertNull( $this->store->begin( 'gh', self::request(), self::capture(), $correlation ) );
			self::assertFalse( $this->store->progress_by_correlation( $correlation, 'deployment.running' ) );
			self::assertFalse( $this->store->complete_by_correlation( $correlation, 'succeeded', 'deployed' ) );
		}
		self::assertSame( array(), $this->connection->inserted );
		self::assertStringNotContainsString( 'UPDATE ', implode( "\n", $this->connection->queries ) );
	}

	public function test_coupled_admission_rejects_failed_table_inspection_before_insert(): void {
		$this->connection->read_results = array( false );
		self::assertNull( $this->store->begin( 'gh', self::request(), self::capture(), str_repeat( 'b', 32 ) ) );
		self::assertSame( array(), $this->connection->inserted );
	}

	public function test_transactional_storage_handles_lower_case_table_names_for_mixed_case_table(): void {
		$this->connection->lower_case_table_names = 1;
		$this->connection->stored_table_name      = 'wp_ran_booster_activity';
		$store                                    = new ActivityStore( $this->connection, 'WP_ran_booster_activity' );
		$correlation                              = str_repeat( 'e', 32 );

		self::assertTrue( $store->install() );
		self::assertSame( 1, $store->begin( 'gh', self::request(), self::capture(), $correlation ) );

		$status_queries = array_values(
			array_filter(
				$this->connection->prepared,
				static fn ( array $entry ): bool => str_starts_with( $entry['sql'], 'SHOW TABLE STATUS WHERE ' )
			)
		);
		self::assertGreaterThanOrEqual( 2, count( $status_queries ) );
		self::assertSame( array( 'WP_ran_booster_activity' ), $status_queries[0]['args'] );
		self::assertSame( array( 'wp_ran_booster_activity' ), $status_queries[1]['args'] );
		self::assertContains( 'SELECT @@lower_case_table_names', $this->connection->queries );
		self::assertStringNotContainsString( 'information_schema', implode( "\n", $this->connection->queries ) );
	}

	public function test_install_and_coupled_writes_reject_missing_or_weakened_indexes(): void {
		$indexes = $this->connection->indexes;
		self::assertNotNull( $indexes );
		self::assertArrayHasKey( 1, $indexes );
		$invalid    = array( null, array(), array_slice( $indexes, 1 ) );
		$changed    = $indexes;
		$changed[1] = ActivityConnection::index_row( 'correlation', 1, 1, 'correlation' );
		$invalid[]  = $changed;
		$changed    = $indexes;
		$changed[]  = ActivityConnection::index_row( 'correlation', 0, 2, 'id' );
		$invalid[]  = $changed;
		$changed    = $indexes;
		$changed[1] = ActivityConnection::index_row( 'correlation', 0, 1, 'correlation', 31 );
		$invalid[]  = $changed;
		foreach ( $invalid as $index_rows ) {
			$this->connection->indexes = $index_rows;
			self::assertFalse( $this->store->install() );
			self::assertNull( $this->store->begin( 'gh', self::request(), self::capture(), str_repeat( 'd', 32 ) ) );
			self::assertFalse( $this->store->progress_by_correlation( str_repeat( 'd', 32 ), 'deployment.running' ) );
			self::assertFalse( $this->store->complete_by_correlation( str_repeat( 'd', 32 ), 'succeeded', 'deployed' ) );
		}
		self::assertSame( array(), $this->connection->inserted );
		self::assertStringNotContainsString( 'UPDATE ', implode( "\n", $this->connection->queries ) );
	}

	public function test_provider_cannot_allocate_protected_purpose_and_progress_has_no_complete(): void {
		$reporter  = new BoundActivityReporter( $this->store, 'gh', static fn (): array => self::capture() );
		$operation = $reporter->begin( self::request() );
		self::assertNull( $this->connection->inserted[0]['purpose'] );
		self::assertSame( 'provider', $this->connection->inserted[0]['provenance'] );
		$methods = ( new \ReflectionObject( new ProgressOnly( $operation ) ) )->getMethods( \ReflectionMethod::IS_PUBLIC );
		self::assertNotContains( 'complete', array_map( static fn ( \ReflectionMethod $method ): string => $method->getName(), $methods ) );
	}

	public function test_secret_text_and_unknown_facts_are_rejected_before_sql(): void {
		self::assertFalse( $this->store->progress( 1, 'checking', 'Authorization: Bearer abcdefgh12345678' ) );
		self::assertFalse( $this->store->complete( 1, 'succeeded', 'checked', '', '', array( 'response' => 'remote body' ) ) );
		self::assertSame( array(), $this->connection->queries );
	}

	public function test_failure_text_shaped_like_urls_paths_digests_or_secrets_never_reaches_sql_and_completes_row(): void {
		$this->start_log_capture();
		try {
			$rejected = array( 'See https://example.com/a?x=1', 'Cannot write /var/www/html/x', 'Cannot write wp-content/uploads/x', 'Hash 0123456789abcdef0123456789abcdef01234567', 'Rejected token=abcdef', 'admin:hunter2@host', '<b>markup</b>' );
			foreach ( $rejected as $text ) {
				self::assertTrue( $this->store->complete( 1, 'failed', 'checked', $text ), $text );
				$prepared = end( $this->connection->prepared );
				self::assertIsArray( $prepared );
				self::assertSame( '', $prepared['args'][2], $text );
				self::assertSame( '', $prepared['args'][3], $text );

				self::assertTrue( $this->store->complete( 1, 'failed', 'checked', 'Safe summary.', $text ), $text );
				$prepared = end( $this->connection->prepared );
				self::assertIsArray( $prepared );
				self::assertSame( 'Safe summary.', $prepared['args'][2], $text );
				self::assertSame( '', $prepared['args'][3], $text );
			}
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		$all_sql  = implode( "\n", $this->connection->queries );
		$all_args = implode( "\n", array_map( static fn ( array $entry ): string => implode( ' ', array_map( 'strval', $entry['args'] ) ), $this->connection->prepared ) );
		$all_logs = implode( "\n", $lines );
		foreach ( array( 'https://example.com', '/var/www/html', 'wp-content/uploads', '0123456789abcdef', 'token=abcdef', 'hunter2', '<b>markup</b>' ) as $unsafe ) {
			self::assertStringNotContainsString( $unsafe, $all_sql );
			self::assertStringNotContainsString( $unsafe, $all_args );
			self::assertStringNotContainsString( $unsafe, $all_logs );
		}
		self::assertCount( 14, $lines );
		self::assertSame( '[ran-booster] Activity completion text was omitted. {"step":"activity.complete","event":"text_omitted"}', $lines[0] );
	}

	public function test_rejected_completion_text_never_strands_in_memory_activity_row_in_incomplete(): void {
		$memory = new InMemoryActivityConnection();
		$store  = new ActivityStore( $memory, 'ran_booster_activity' );
		$this->start_log_capture();
		try {
			$id = $store->begin( 'gh', self::request(), self::capture() );
			self::assertIsInt( $id );
			self::assertSame( 'incomplete', $memory->rows[0]['status'] );

			$operation = new RecordedActivityOperation( $store, $id );
			$operation->complete( 'failed', 'provider_failed', 'See https://example.com/private?token=abc', 'Edit /var/www/wp-config.php' );
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertSame( 'failed', $memory->rows[0]['status'] );
		self::assertSame( 'provider_failed', $memory->rows[0]['reason'] );
		self::assertNotNull( $memory->rows[0]['completed_at'] );
		self::assertSame(
			array(
				'[ran-booster] Activity completion text was omitted. {"step":"activity.complete","event":"text_omitted","operation":"release.check","correlation_id":"' . $memory->rows[0]['correlation'] . '"}',
			),
			$lines
		);
	}

	public function test_disabled_and_active_handles_discard_invalid_scalar_payloads_without_leaking_text(): void {
		$disabled = new RecordedActivityOperation( $this->store, null );
		$disabled->progress( 'invalid stage', 'Authorization: Bearer abcdefgh12345678' );
		$disabled->complete( 'unknown', 'checked' );
		$disabled->complete( 'succeeded', 'checked', '<script>remote</script>' );
		$disabled->complete( 'succeeded', 'checked', '', 'Authorization: Abcdefgh12345678' );
		self::assertSame( array(), $this->connection->prepared );
		self::assertSame( array(), $this->connection->queries );

		$active = new RecordedActivityOperation( $this->store, 1 );
		$active->progress( 'invalid stage', 'Authorization: Bearer abcdefgh12345678' );
		$active->complete( 'unknown', 'checked' );
		self::assertSame( array(), $this->connection->prepared );
		self::assertSame( array(), $this->connection->queries );

		// Active handle completion omits unsafe text instead of stranding the row in incomplete.
		$active->complete( 'succeeded', 'checked', '<script>remote</script>', 'Authorization: Abcdefgh12345678' );
		self::assertCount( 1, $this->connection->prepared );
		self::assertSame( 'succeeded', $this->recorded_statements()[0]['args'][0] );
		self::assertSame( 'checked', $this->recorded_statements()[0]['args'][1] );
		self::assertSame( '', $this->recorded_statements()[0]['args'][2] );
		self::assertSame( '', $this->recorded_statements()[0]['args'][3] );
		self::assertFalse( $this->store->complete( null, 'succeeded', 'checked', '', '', array( 'response' => 'raw response' ) ) );
	}

	public function test_phase_two_facts_reject_invalid_dates_counts_and_state_before_sql(): void {
		foreach ( array(
			array(
				'expiry_state' => 'known',
				'expires_at'   => '2026-02-30T00:00:00Z',
			),
			array(
				'expiry_state' => 'unknown',
				'expires_at'   => '2026-12-01T00:00:00Z',
			),
			array(
				'expiry_state' => 'known',
				'expires_at'   => null,
			),
			array( 'diagnostic_passed' => 9 ),
			array( 'diagnostic_failed' => '1' ),
			array( 'partial_reason' => 'Authorization: secret' ),
			array( 'webhook_persistence' => 'rolled_back' ),
		) as $facts ) {
			self::assertFalse( $this->store->complete( 1, 'succeeded', 'checked', facts: $facts ) );
		}
		self::assertSame( array(), $this->connection->queries );
		self::assertTrue(
			$this->store->complete(
				1,
				'succeeded',
				'checked',
				facts: array(
					'expiry_state' => 'known',
					'expires_at'   => '2028-02-29T00:00:00Z',
				)
			)
		);
	}

	public function test_null_byte_expiry_is_rejected_before_sql(): void {
		self::assertFalse(
			$this->store->complete(
				1,
				'succeeded',
				'credential.valid',
				facts: array(
					'expiry_state' => 'known',
					'expires_at'   => "2027-01-01T00:00:00Z\0",
				)
			)
		);
		self::assertSame( array(), $this->connection->queries );
	}

	public function test_terminal_compare_and_set_duplicate_and_conflicting_completion(): void {
		self::assertTrue( $this->store->complete( 1, 'succeeded', 'no_candidates' ) );
		self::assertStringContainsString( "AND status = 'incomplete'", $this->connection->queries[0] );
		$this->connection->query_results = array( 0, 0, 0 );
		$row                             = (object) array(
			'status'      => 'succeeded',
			'reason'      => 'no_candidates',
			'message'     => '',
			'remediation' => '',
			'facts'       => '[]',
			'effect'      => 'none',
		);
		$this->connection->read_results  = array( array( $row ), array( $row ) );
		self::assertTrue( $this->store->complete( 1, 'succeeded', 'no_candidates' ) );
		self::assertFalse( $this->store->complete( 1, 'failed', 'remote_failed' ) );
		self::assertFalse( $this->store->progress( 1, 'late_stage' ) );
	}

	public function test_summary_compares_full_identity_and_keeps_latest_and_observation_separate(): void {
		$this->connection->read_results = array(
			array(
				(object) array(
					'id'     => '3',
					'status' => 'failed',
				),
			),
			array(
				(object) array(
					'id'     => '2',
					'effect' => 'established',
				),
			),
		);
		$capture                        = self::capture();
		$result                         = $this->store->summary( 'plugin', 'example/example.php', $capture['adoption_token'], 'access-context', 'release.check' );
		self::assertTrue( $result['available'] );
		self::assertSame( '3', $result['latest']['id'] ?? null );
		self::assertSame( '2', $result['observation']['id'] ?? null );
		self::assertContains( $capture['adoption_token'], $this->connection->prepared[0]['args'] );
		self::assertContains( 'access-context', $this->connection->prepared[0]['args'] );
		self::assertStringContainsString( 'adoption_token = %s AND context = %s', $this->connection->queries[0] );
	}

	public function test_repeat_skip_check_is_one_bounded_prepared_read_scoped_by_context_key(): void {
		$this->connection->read_results = array(
			array(
				(object) array(
					'status'     => 'skipped',
					'reason'     => 'policy_disabled',
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
				),
			),
		);
		self::assertTrue( $this->store->discard_repeated_skip( 7, 'policy_disabled' ) );
		self::assertStringContainsString( 'context_key = (SELECT context_key FROM', $this->connection->prepared[0]['sql'] );
		self::assertStringContainsString( 'id < %d ORDER BY id DESC LIMIT 1', $this->connection->prepared[0]['sql'] );
		self::assertSame( array( 7, 7 ), $this->connection->prepared[0]['args'] );
		$deletion = $this->connection->queries[ count( $this->connection->queries ) - 1 ];
		self::assertStringContainsString( 'DELETE FROM', $deletion );
		self::assertStringContainsString( "status = 'incomplete'", $deletion );
	}

	public function test_summary_orders_skipped_rows_after_every_other_status(): void {
		$capture = self::capture();
		$this->store->summary( 'plugin', 'example/example.php', $capture['adoption_token'], 'access-context', 'release.check' );
		self::assertStringContainsString( "ORDER BY status = 'skipped', id DESC LIMIT 1", $this->connection->queries[0] );
	}

	public function test_latest_for_adoption_ignores_context_while_summary_still_requires_it(): void {
		$this->connection->read_results = array(
			array(
				(object) array(
					'id'     => '9',
					'status' => 'succeeded',
				),
			),
		);
		$capture                        = self::capture();
		$result                         = $this->store->latest_for_adoption( 'plugin', 'example/example.php', $capture['adoption_token'], 'release.check' );
		self::assertTrue( $result['available'] );
		self::assertSame( '9', $result['record']['id'] ?? null );
		self::assertStringNotContainsString( 'context', $this->connection->queries[0] );
		self::assertStringNotContainsString( 'context', implode( ' ', array_map( 'strval', $this->connection->prepared[0]['args'] ) ) );
		self::assertFalse( $this->store->latest_for_adoption( 'plugin', 'example/example.php', $capture['adoption_token'], 'unknown.purpose' )['available'] );
	}

	public function test_latest_for_adoption_can_be_limited_to_established_rows(): void {
		$this->connection->read_results = array( array(), array() );
		$capture                        = self::capture();
		$this->store->latest_for_adoption( 'plugin', 'example/example.php', $capture['adoption_token'], 'release.check' );
		$this->store->latest_for_adoption( 'plugin', 'example/example.php', $capture['adoption_token'], 'release.check', true );

		self::assertStringNotContainsString( "effect <> 'none'", $this->connection->queries[0] );
		self::assertStringContainsString( "AND effect <> 'none' ORDER BY id DESC LIMIT 1", $this->connection->queries[1] );
	}

	public function test_latest_for_adoption_distinguishes_no_history_from_a_failed_read(): void {
		$capture                        = self::capture();
		$this->connection->read_results = array( array() );
		self::assertSame(
			array(
				'available' => true,
				'record'    => null,
			),
			$this->store->latest_for_adoption( 'plugin', 'example/example.php', $capture['adoption_token'], 'release.check' )
		);

		$this->connection->read_results = array( false );
		self::assertSame(
			array(
				'available' => false,
				'record'    => null,
			),
			$this->store->latest_for_adoption( 'plugin', 'example/example.php', $capture['adoption_token'], 'release.check' )
		);
	}

	public function test_failed_source_and_invalid_boundary_return_unavailable(): void {
		$this->connection->read_results = array( false );
		self::assertSame(
			array(
				'available' => false,
				'records'   => array(),
			),
			$this->store->activity_history()
		);
		self::assertFalse(
			$this->store->activity_history(
				array(),
				array(
					'time'   => 'invalid',
					'source' => 'activity',
					'id'     => 1,
				)
			)['available']
		);
	}

	public function test_filter_choices_keep_binary_provider_and_package_dimensions_without_payload_reads(): void {
		$this->connection->read_results = array(
			array(
				(object) array(
					'provider'        => 'Gh',
					'has_non_package' => '1',
				),
				(object) array(
					'provider'        => 'gh',
					'has_non_package' => '0',
				),
				(object) array(
					'provider'        => '',
					'has_non_package' => '1',
				),
			),
			array(
				(object) array(
					'provider'         => 'Gh',
					'subject_type'     => 'plugin',
					'subject_identity' => 'Case/plugin.php',
				),
				(object) array(
					'provider'         => 'gh',
					'subject_type'     => 'theme',
					'subject_identity' => 'case',
				),
			),
		);
		self::assertSame(
			array(
				'available' => true,
				'providers' => array(
					array(
						'provider'        => 'Gh',
						'has_non_package' => true,
					),
					array(
						'provider'        => 'gh',
						'has_non_package' => false,
					),
					array(
						'provider'        => '',
						'has_non_package' => true,
					),
				),
				'packages'  => array(
					array(
						'provider'         => 'Gh',
						'subject_type'     => 'plugin',
						'subject_identity' => 'Case/plugin.php',
					),
					array(
						'provider'         => 'gh',
						'subject_type'     => 'theme',
						'subject_identity' => 'case',
					),
				),
			),
			$this->store->activity_filter_choices()
		);
		self::assertCount( 2, $this->connection->queries );
		self::assertStringContainsString( 'SELECT CAST(provider AS BINARY) AS provider, MAX(CASE WHEN CAST(subject_type AS BINARY) IN', $this->connection->queries[0] );
		self::assertStringContainsString( 'GROUP BY CAST(provider AS BINARY)', $this->connection->queries[0] );
		self::assertStringContainsString( 'SELECT DISTINCT CAST(provider AS BINARY) AS provider, CAST(subject_type AS BINARY) AS subject_type, CAST(subject_identity AS BINARY) AS subject_identity', $this->connection->queries[1] );
		self::assertStringContainsString( "CAST(subject_type AS BINARY) IN (CAST('plugin' AS BINARY),CAST('theme' AS BINARY))", $this->connection->queries[1] );
		self::assertStringNotContainsString( 'SELECT *', implode( "\n", $this->connection->queries ) );
		self::assertStringNotContainsString( 'SELECT facts', implode( "\n", $this->connection->queries ) );
		self::assertStringContainsString( 'LIMIT 2000', $this->connection->queries[0] );
		self::assertStringContainsString( "deployment_state IN ('queued','running')", $this->connection->queries[0] );
		self::assertStringNotContainsString( 'JSON_EXTRACT', implode( "\n", $this->connection->queries ) );
	}

	public function test_filter_choices_make_each_failed_read_unavailable(): void {
		$this->connection->read_results = array( array(), false );
		self::assertSame(
			array(
				'available' => false,
				'providers' => array(),
				'packages'  => array(),
			),
			$this->store->activity_filter_choices()
		);
	}

	public function test_prune_is_bounded_and_rechecks_protection_and_terminal_state(): void {
		$capture                        = self::capture();
		$this->connection->read_results = array(
			array(
				(object) array(
					'id'     => '1',
					'status' => 'incomplete',
				),
			),
		);
		self::assertSame( 1, $this->store->prune( array( $capture ) ) );
		self::assertStringContainsString( 'id NOT IN (SELECT retained_id', $this->connection->queries[0] );
		self::assertCount( 2, $this->connection->queries );
		self::assertStringContainsString( 'LIMIT 100', $this->connection->queries[0] );
		self::assertStringContainsString( 'LIMIT 2000', $this->connection->queries[0] );
		self::assertStringContainsString( 'AND status = %s)) AND id NOT IN', $this->connection->queries[1] );
		self::assertStringContainsString( 'protected_activity', $this->connection->queries[1] );
		self::assertContains( $capture['adoption_token'], $this->connection->prepared[0]['args'] );
	}

	public function test_prune_protects_the_newest_non_skipped_row_that_summary_shows(): void {
		$this->connection->read_results = array(
			array(
				(object) array(
					'id'     => '1',
					'status' => 'skipped',
				),
			),
		);
		$this->store->prune( array( self::capture() ) );
		self::assertStringContainsString( "AND status <> 'skipped' GROUP BY context_key", $this->connection->queries[0] );
		self::assertStringContainsString( "AND status <> 'skipped' GROUP BY context_key", $this->connection->queries[1] );
	}

	public function test_prune_reports_actual_deletions_when_a_candidate_changes(): void {
		$this->connection->read_results  = array(
			array(
				(object) array(
					'id'     => '1',
					'status' => 'incomplete',
				),
			),
		);
		$this->connection->query_results = array( 0 );
		self::assertSame( 0, $this->store->prune( array() ) );
	}

	public function test_prune_batches_candidates_without_dropping_snapshot_or_live_protection(): void {
		$this->connection->read_results  = array(
			array(
				(object) array(
					'id'     => '1',
					'status' => 'incomplete',
				),
				(object) array(
					'id'     => '2',
					'status' => 'failed',
				),
			),
		);
		$this->connection->query_results = array( 1 );
		self::assertSame( 1, $this->store->prune( array() ) );
		self::assertCount( 2, $this->connection->queries );
		self::assertStringContainsString( 'WHERE ((id = %d AND status = %s) OR (id = %d AND status = %s)) AND id NOT IN', $this->connection->queries[1] );
		self::assertStringContainsString( 'protected_activity', $this->connection->queries[1] );
		self::assertStringContainsString( "'needs_attention'", $this->connection->queries[1] );
	}

	public function test_prune_requires_its_own_schema_readiness(): void {
		$GLOBALS['ran_booster_activity_options'] = array();
		self::assertFalse( $this->store->prune( array( self::capture() ) ) );
		self::assertSame( array(), $this->connection->queries );
	}

	public function test_prune_read_failure_leaves_records_untouched(): void {
		$this->connection->read_results = array( false );
		self::assertFalse( $this->store->prune( array( self::capture() ) ) );
		self::assertCount( 1, $this->connection->queries );
		self::assertStringStartsWith( 'SELECT', $this->connection->queries[0] );
	}

	public function test_prune_preserves_unresolved_deployment_rows(): void {
		self::assertSame( 0, $this->store->prune( array() ) );
		self::assertStringContainsString( "deployment_state IN ('queued','running')", $this->connection->queries[0] );
		self::assertStringContainsString( "'needs_attention'", $this->connection->queries[0] );
		self::assertStringContainsString( 'deployment_attempt_id IS NOT NULL', $this->connection->queries[0] );
		self::assertStringContainsString( 'deployment_resolved_at IS NULL', $this->connection->queries[0] );
		self::assertStringContainsString( 'AND NOT (', $this->connection->queries[0] );
		self::assertStringNotContainsString( 'JSON_EXTRACT', $this->connection->queries[0] );
	}

	public function test_needing_attention_records_its_completion_time_once(): void {
		$correlation = str_repeat( 'a', 32 );
		self::assertTrue( $this->store->progress_by_correlation( $correlation, 'deployment.running', facts: array( 'deployment_state' => 'running' ) ) );
		self::assertStringNotContainsString( 'completed_at', (string) end( $this->connection->queries ) );
		self::assertTrue( $this->store->progress_by_correlation( $correlation, 'deployment.needs_attention', facts: array( 'deployment_state' => 'needs_attention' ) ) );
		// The write that finds no completion time sets it; with that row changed, no second write follows.
		self::assertStringEndsWith( ", completed_at = %s, deployment_attempt_id = NULL, deployment_state = %s, deployment_resolved_at = NULL WHERE correlation = %s AND status = 'incomplete' AND completed_at IS NULL", (string) end( $this->connection->queries ) );
		$write = end( $this->connection->prepared );
		self::assertIsArray( $write );
		self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', (string) $write['args'][3] );
		self::assertSame( 'needs_attention', $write['args'][4] );
	}

	public function test_decisive_update_outcomes_classify_review_failure_and_clearing(): void {
		$capture  = self::capture();
		$packages = array(
			array(
				'subject_type'     => 'plugin',
				'subject_identity' => 'review/review.php',
				'adoption_token'   => $capture['adoption_token'],
			),
			array(
				'subject_type'     => 'plugin',
				'subject_identity' => 'failed/failed.php',
				'adoption_token'   => $capture['adoption_token'],
			),
			array(
				'subject_type'     => 'theme',
				'subject_identity' => 'cleared',
				'adoption_token'   => $capture['adoption_token'],
			),
			array(
				'subject_type'     => 'theme',
				'subject_identity' => 'unrecorded',
				'adoption_token'   => $capture['adoption_token'],
			),
		);
		$row      = static fn ( int $index, string $status, string $facts ): object => (object) array(
			'id'               => 10 - $index,
			'context_key'      => hash( 'sha256', $packages[ $index ]['subject_type'] . "\0" . $packages[ $index ]['subject_identity'] . "\0" . $capture['adoption_token'] . "\0" ),
			'subject_type'     => $packages[ $index ]['subject_type'],
			'subject_identity' => $packages[ $index ]['subject_identity'],
			'adoption_token'   => $capture['adoption_token'],
			'status'           => $status,
			'facts'            => $facts,
		);

		$this->connection->read_results = array(
			array(
				$row( 0, 'failed', '{}' ),
				$row( 0, 'incomplete', '{"deployment_resolved_at":null}' ),
				$row( 1, 'incomplete', '{"deployment_resolved_at":"2026-11-18 10:00:00"}' ),
				$row( 2, 'succeeded', '{}' ),
			),
		);
		$read                           = $this->store->decisive_update_outcomes( $packages );
		self::assertTrue( $read['available'] );
		self::assertSame( array( 'needs_review', 'failed', 'clear', 'clear' ), array_column( $read['outcomes'], 'state' ) );
		self::assertSame( 'incomplete', $read['outcomes'][0]['record']['status'] ?? null );
		self::assertNull( $read['outcomes'][3]['record'] );
		$query = (string) end( $this->connection->queries );
		self::assertStringContainsString( 'ORDER BY completed_at DESC, id DESC', $query );
		self::assertStringContainsString( "reason NOT IN ('lock_unavailable','policy_blocked','provider_rate_limited','provider_selection_changed','source_paused','stale_event')", $query );
		self::assertStringContainsString( "status = 'succeeded' AND reason = 'deployed'", $query );
		self::assertStringContainsString( 'completed_at IS NOT NULL', $query );
		self::assertSame( 1800, ActivityStore::STUCK_RUNNING_SECONDS );
		self::assertStringContainsString( "deployment_state = 'running' AND deployment_resolved_at IS NULL AND completed_at IS NULL AND sort_at <=", $query );

		$this->connection->read_results = array(
			array(
				$row( 2, 'incomplete', '{"deployment_state":"running","deployment_resolved_at":null}' ),
				$row( 2, 'succeeded', '{"deployment_state":"succeeded"}' ),
			),
		);
		$stuck                          = $this->store->decisive_update_outcomes( $packages );
		self::assertTrue( $stuck['available'] );
		self::assertSame( 'needs_review', $stuck['outcomes'][2]['state'] );

		$this->connection->read_results = array( false );
		self::assertFalse( $this->store->decisive_update_outcomes( $packages )['available'] );
		$queries = count( $this->connection->queries );
		self::assertFalse( $this->store->decisive_update_outcomes( array( array( 'adoption_token' => 'invalid' ) + $packages[0] ) )['available'] );
		$GLOBALS['ran_booster_activity_options'] = array();
		self::assertFalse( $this->store->decisive_update_outcomes( $packages )['available'] );
		self::assertCount( $queries, $this->connection->queries );
	}

	public function test_stuck_running_threshold_measures_from_running_claim_not_queue_admission(): void {
		$correlation = str_repeat( 'c', 32 );

		$this->connection->queries  = array();
		$this->connection->prepared = array();
		self::assertTrue(
			$this->store->progress_by_correlation(
				$correlation,
				'deployment.running',
				facts: array(
					'deployment_attempt_id' => 7,
					'deployment_state'      => 'running',
				)
			)
		);
		$running_sql = (string) end( $this->connection->queries );
		$case_pos    = strpos( $running_sql, "sort_at = CASE WHEN deployment_state = 'queued' THEN %s ELSE sort_at END" );
		$state_pos   = strpos( $running_sql, 'deployment_state = %s' );
		self::assertIsInt( $case_pos );
		self::assertIsInt( $state_pos );
		self::assertLessThan( $state_pos, $case_pos, 'sort_at CASE WHEN must evaluate before deployment_state is overwritten.' );

		$this->connection->queries = array();
		self::assertTrue(
			$this->store->progress_by_correlation(
				$correlation,
				'deployment.queued',
				facts: array(
					'deployment_attempt_id' => 7,
					'deployment_state'      => 'queued',
				)
			)
		);
		self::assertStringNotContainsString( 'sort_at = CASE WHEN', (string) end( $this->connection->queries ) );

		// Queued at 10:00 and claimed at 10:39: sort_at is 10:39, so at 10:40 it is NOT stuck, and at 11:10 it IS stuck.
		$queued_at        = strtotime( '2026-12-11 10:00:00 UTC' );
		$claimed_at       = strtotime( '2026-12-11 10:39:00 UTC' );
		$one_minute_later = strtotime( '2026-12-11 10:40:00 UTC' );
		$past_threshold   = strtotime( '2026-12-11 11:10:00 UTC' );
		self::assertIsInt( $queued_at );
		self::assertIsInt( $claimed_at );
		self::assertIsInt( $one_minute_later );
		self::assertIsInt( $past_threshold );
		self::assertLessThanOrEqual( $one_minute_later - ActivityStore::STUCK_RUNNING_SECONDS, $queued_at );
		self::assertGreaterThan( $one_minute_later - ActivityStore::STUCK_RUNNING_SECONDS, $claimed_at );
		self::assertLessThanOrEqual( $past_threshold - ActivityStore::STUCK_RUNNING_SECONDS, $claimed_at );
	}

	public function test_prune_keeps_the_deciding_deployment_of_a_current_adoption(): void {
		$capture = array_replace(
			self::capture(),
			array(
				'context' => '',
				'purpose' => null,
			)
		);
		self::assertSame( 0, $this->store->prune( array( $capture ) ) );
		self::assertStringContainsString( 'UNION SELECT id FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY context_key ORDER BY completed_at DESC, id DESC)', $this->connection->queries[0] );
		self::assertContains( hash( 'sha256', "plugin\0example/example.php\0" . $capture['adoption_token'] . "\0" ), array_merge( ...array_column( $this->connection->prepared, 'args' ) ) );
	}

	public function test_install_refuses_future_schema_and_missing_columns(): void {
		$GLOBALS['ran_booster_activity_options'][ ActivityStore::VERSION_OPTION ] = '3';
		self::assertFalse( $this->store->install() );
		self::assertSame( array(), $this->connection->queries );
		$GLOBALS['ran_booster_activity_options'] = array();
		$this->connection->columns               = null;
		self::assertFalse( $this->store->install() );
		self::assertFalse( $this->store->available() );
	}

	public function test_internal_history_filters_preserve_exact_context_before_limit(): void {
		$capture = self::capture();
		$filters = array(
			'adoption_token' => $capture['adoption_token'],
			'context'        => str_repeat( 'a', 2048 ),
			'purpose'        => 'workflow.assessment',
			'status'         => 'failed',
		);
		self::assertTrue( $this->store->activity_history( $filters, limit: 12 )['available'] );
		foreach ( $filters as $key => $value ) {
			self::assertStringContainsString( 'CAST(' . $key . ' AS BINARY) = CAST(%s AS BINARY)', $this->connection->queries[0] );
		}
		self::assertStringContainsString( "deployment_state IN ('queued','running')", $this->connection->queries[0] );
		self::assertStringContainsString( 'deployment_resolved_at IS NULL', $this->connection->queries[0] );
		self::assertStringNotContainsString( 'JSON_EXTRACT', $this->connection->queries[0] );
		self::assertStringContainsString( 'OR (', $this->connection->queries[0] );
		self::assertStringEndsWith( 'LIMIT 12', $this->connection->queries[0] );
		self::assertTrue( $this->store->activity_history( array( 'non_package' => '1' ) )['available'] );
		self::assertStringContainsString( "NOT (CAST(subject_type AS BINARY) IN (CAST('plugin' AS BINARY),CAST('theme' AS BINARY)) AND CAST(subject_identity AS BINARY) <> CAST('' AS BINARY))", $this->connection->queries[1] );
		self::assertFalse( $this->store->activity_history( array( 'non_package' => '0' ) )['available'] );
		self::assertFalse( $this->store->activity_history( array( 'invented' => 'value' ) )['available'] );
		self::assertFalse( $this->store->activity_history( array( 'context' => str_repeat( 'a', 2049 ) ) )['available'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_shared_retention_settings_apply_to_both_stores_and_activity_queries(): void {
		define( 'RAN_BOOSTER_HISTORY_ROWS', 350 );
		define( 'RAN_BOOSTER_HISTORY_DAYS', 7 );
		$policy = ActivityStore::retention_policy();
		self::assertSame( 350, $policy['maximum_rows'] );
		self::assertSame( 7, $policy['maximum_days'] );
		$journal = new \RAN\Deployment\DeploymentAttemptRepository( $this->connection, 'wp_attempts' );
		self::assertSame( 350, $journal->retention_configuration_status()['maximum_rows'] );
		self::assertTrue( $this->store->activity_history()['available'] );
		self::assertSame( 0, $this->store->prune( array() ) );
		foreach ( $this->connection->queries as $query ) {
			self::assertStringContainsString( 'LIMIT 350', $query );
		}
		self::assertSame( gmdate( 'Y-m-d H:i:s', time() - 7 * 86400 ), $this->connection->prepared[0]['args'][0] );
	}

	public function test_invalid_shared_retention_settings_use_bounded_defaults(): void {
		foreach ( array( 199, 100001, '250', 250.0, true ) as $invalid ) {
			$policy = ActivityStore::retention_policy( $invalid );
			self::assertFalse( $policy['valid'] );
			self::assertSame( 2000, $policy['maximum_rows'] );
		}
		foreach ( array( 0, 366, '7', 7.0, true ) as $invalid ) {
			$policy = ActivityStore::retention_policy( days: $invalid );
			self::assertFalse( $policy['valid'] );
			self::assertSame( 30, $policy['maximum_days'] );
		}
	}

	public function test_mixed_source_timestamp_tie_includes_activity_after_deployment(): void {
		$boundary = array(
			'time'   => '2026-10-12 17:00:00',
			'source' => 'deployment',
			'id'     => 4,
		);
		self::assertTrue( $this->store->activity_history( array(), $boundary )['available'] );
		self::assertStringContainsString( 'sort_at <= %s', $this->connection->queries[0] );
		$boundary['source'] = 'activity';
		self::assertTrue( $this->store->activity_history( array(), $boundary )['available'] );
		self::assertStringContainsString( 'id < %d', $this->connection->queries[1] );
	}

	public function test_support_snapshot_projects_bounded_scalars_and_retains_history_scope(): void {
		$this->connection->read_results = array(
			array_fill(
				0,
				101,
				(object) array(
					'id'               => 42,
					'operation'        => str_repeat( 'x', 120 ),
					'provider'         => 'gh',
					'subject_identity' => 'private/private.php',
					'message'          => 'private prose',
					'actor'            => 81,
					'adoption_token'   => 'private token',
					'facts'            => 'private config',
				)
			),
		);
		$snapshot                       = $this->store->support_snapshot();
		self::assertTrue( $snapshot['available'] );
		self::assertTrue( $snapshot['truncated'] );
		self::assertCount( 100, $snapshot['records'] );
		self::assertSame( array( 'id', 'operation', 'provider', 'subject_identity' ), array_keys( $snapshot['records'][0] ) );
		self::assertSame( str_repeat( 'x', 96 ), $snapshot['records'][0]['operation'] );
		$query = $this->connection->queries[0];
		self::assertStringContainsString( 'LEFT(subject_identity,255) AS subject_identity', $query );
		self::assertStringContainsString( 'LEFT(reason,96) AS reason', $query );
		self::assertStringContainsString( "deployment_state IN ('queued','running')", $query );
		self::assertStringNotContainsString( 'JSON_EXTRACT', $query );
		self::assertStringEndsWith( 'ORDER BY activity.sort_at DESC,activity.id DESC LIMIT 101', $query );
		$selected = explode( ' FROM ', $query )[0];
		self::assertStringContainsString( 'LEFT(facts,4096) AS facts', $selected );
		self::assertStringContainsString( 'LEFT(provenance,16) AS provenance', $selected );
		foreach ( array( '*', 'message', 'remediation', 'actor', 'adoption_token', 'context' ) as $excluded ) {
			self::assertStringNotContainsString( $excluded, $selected );
		}
		self::assertSame( array(), $this->connection->inserted );
	}

	public function test_branch_cause_and_retry_at_facts_enforce_closed_validation_and_support_projection(): void {
		$future = 1900000000;
		self::assertTrue(
			$this->store->complete(
				1,
				'failed',
				'provider_rate_limited',
				facts: array(
					'branch_reason'    => 'cleanup_also_failed',
					'replaced_outcome' => 'upgrader_failed',
					'retry_at'         => $future,
				)
			)
		);
		$complete = end( $this->connection->prepared );
		self::assertIsArray( $complete );
		self::assertContains( '{"branch_reason":"cleanup_also_failed","replaced_outcome":"upgrader_failed","retry_at":1900000000}', $complete['args'] );

		foreach ( array(
			array( 'retry_at' => 0 ),
			array( 'retry_at' => -10 ),
			array( 'retry_at' => '1900000000' ),
			array( 'retry_at' => 253402300800 ),
			array( 'branch_reason' => 'not_a_real_reason' ),
			array( 'branch_reason' => 'Authorization: Bearer secret-canary' ),
			array( 'replaced_outcome' => 'not_a_real_outcome' ),
			array( 'replaced_outcome' => 'https://token:secret@example.test' ),
		) as $invalid ) {
			self::assertFalse( $this->store->complete( 1, 'failed', 'provider_failed', facts: $invalid ) );
		}

		$this->connection->read_results = array(
			array(
				(object) array(
					'id'           => 10,
					'operation'    => 'update',
					'subject_type' => 'plugin',
					'provenance'   => 'core',
					'status'       => 'failed',
					'reason'       => 'archive_cleanup_failed',
					'facts'        => '{"branch_reason":"cleanup_also_failed","deployment_outcome":"archive_cleanup_failed","deployment_state":"failed","replaced_outcome":"upgrader_failed"}',
				),
				(object) array(
					'id'           => 11,
					'operation'    => 'update',
					'subject_type' => 'plugin',
					'provenance'   => 'core',
					'status'       => 'incomplete',
					'stage'        => 'deployment.needs_attention',
					'facts'        => '{"branch_reason":"adopt_failed","deployment_outcome":"persistence_uncertain","deployment_state":"needs_attention"}',
				),
				(object) array(
					'id'           => 12,
					'operation'    => 'update',
					'subject_type' => 'plugin',
					'provenance'   => 'provider',
					'status'       => 'failed',
					'reason'       => 'upgrader_failed',
					'facts'        => '{"branch_reason":"core_wordpress_failed","deployment_state":"failed"}',
				),
				(object) array(
					'id'           => 13,
					'operation'    => 'update',
					'subject_type' => 'plugin',
					'provenance'   => 'core',
					'status'       => 'failed',
					'reason'       => 'upgrader_failed',
					'facts'        => '{"branch_reason":"sentinel-free-text","replaced_outcome":"https://secret@example.test","deployment_state":"failed"}',
				),
			),
		);
		$snapshot                       = $this->store->support_snapshot();
		self::assertTrue( $snapshot['available'] );
		self::assertSame( 'upgrader_failed', $snapshot['records'][0]['cause'] ?? null );
		self::assertSame( 'adopt_failed', $snapshot['records'][1]['cause'] ?? null );
		self::assertArrayNotHasKey( 'cause', $snapshot['records'][2] );
		self::assertArrayNotHasKey( 'cause', $snapshot['records'][3] );
		foreach ( $snapshot['records'] as $projected ) {
			self::assertArrayNotHasKey( 'facts', $projected );
			self::assertArrayNotHasKey( 'provenance', $projected );
		}
	}

	public function test_support_snapshot_distinguishes_empty_unavailable_and_malformed(): void {
		self::assertSame(
			array(
				'available' => true,
				'records'   => array(),
				'truncated' => false,
			),
			$this->store->support_snapshot()
		);
		$this->connection->read_results = array( false );
		self::assertFalse( $this->store->support_snapshot()['available'] );
		$this->connection->read_results = array( array( array( 'provider' => array( 'bad' ) ) ) );
		self::assertFalse( $this->store->support_snapshot()['available'] );
		$GLOBALS['ran_booster_activity_options'] = array();
		$queries                                 = $this->connection->queries;
		self::assertFalse( $this->store->support_snapshot()['available'] );
		self::assertSame( $queries, $this->connection->queries );
	}

	public function test_install_uses_database_charset_collate_and_declares_projection_schema(): void {
		$GLOBALS['ran_booster_activity_options'] = array();
		$this->connection->charset_collate       = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci';

		self::assertTrue( $this->store->install() );
		self::assertSame( ActivityStore::SCHEMA_VERSION, $GLOBALS['ran_booster_activity_options'][ ActivityStore::VERSION_OPTION ] );
		$ddl = $this->connection->queries[0] ?? '';
		self::assertStringContainsString( 'ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci', $ddl );
		self::assertStringNotContainsString( 'utf8mb4_unicode_ci', $ddl );
		self::assertStringContainsString( 'deployment_attempt_id bigint unsigned NULL DEFAULT NULL', $ddl );
		self::assertStringContainsString( 'deployment_state varchar(20) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL', $ddl );
		self::assertStringContainsString( 'deployment_resolved_at datetime NULL DEFAULT NULL', $ddl );
		self::assertStringContainsString( 'KEY deployment_state (deployment_state,deployment_resolved_at,deployment_attempt_id,id)', $ddl );
		self::assertStringContainsString( 'KEY deployment_decisive (deployment_attempt_id,context_key,completed_at,id)', $ddl );
	}

	public function test_install_upgrades_v1_table_by_adding_columns_backfilling_and_indexing(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => '1' );
		self::assertFalse( $this->store->available() );

		$connection = new class() extends \wpdb {
			/** @var list<string> */
			public array $queries = array();
			/** @var list<array{Field:string,Type:string,Null:string,Default:?string,Extra:string}> */
			public array $columns;
			/** @var list<array{Key_name:string,Non_unique:int,Seq_in_index:int,Column_name:string,Sub_part:?int}> */
			public array $indexes;

			public function __construct() {
				$this->columns = ActivityConnection::default_columns( false );
				$this->indexes = ActivityConnection::default_indexes( false );
			}

			public function get_charset_collate(): string {
				return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
			}

			/** @param string $value */
			public function esc_like( $value ): string {
				return (string) $value;
			}

			/**
			 * @param string $query
			 * @param mixed  ...$arguments
			 */
			public function prepare( $query, ...$arguments ): string {
				$arg = is_string( $arguments[ count( $arguments ) - 1 ] ?? null ) ? $arguments[ count( $arguments ) - 1 ] : '';
				return str_replace( array( '%s', '%i' ), array( "'" . $arg . "'", '`' . $arg . '`' ), (string) $query );
			}

			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): ?string {
				unset( $x, $y );
				$this->last_error = '';
				return 'SELECT @@lower_case_table_names' === $query ? '0' : null;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @param int         $y
			 */
			public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): mixed {
				unset( $output, $y );
				if ( 1 === preg_match( "/^SHOW TABLE STATUS WHERE Name = '([^']+)'$/", (string) $query, $match ) ) {
					return (object) array(
						'Name'   => $match[1],
						'Engine' => 'InnoDB',
					);
				}
				return null;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $output );
				$query = (string) $query;
				if ( str_starts_with( $query, 'SHOW COLUMNS ' ) ) {
					return array_map( static fn ( array $row ): object => (object) $row, $this->columns );
				}
				if ( str_starts_with( $query, 'SHOW INDEX ' ) ) {
					return array_map( static fn ( array $row ): object => (object) $row, $this->indexes );
				}
				return array();
			}

			/**
			 * @param string $query
			 * @return int
			 */
			public function query( $query ) {
				$query           = (string) $query;
				$this->queries[] = $query;
				if ( str_contains( $query, 'ADD COLUMN deployment_attempt_id' ) ) {
					$this->columns = ActivityConnection::default_columns( true );
				}
				if ( str_contains( $query, 'ADD KEY deployment_state' ) ) {
					$this->indexes = ActivityConnection::default_indexes( true );
				}
				return 1;
			}

			/**
			 * @param string                    $table
			 * @param array<string, mixed>      $data
			 * @param array<string>|string|null $format
			 */
			public function insert( $table, $data, $format = null ): int {
				unset( $table, $data, $format );
				return 1;
			}
		};

		$store = new ActivityStore( $connection, 'wp_ran_booster_activity' );
		self::assertTrue( $store->install() );
		self::assertTrue( $store->available() );
		self::assertSame( ActivityStore::SCHEMA_VERSION, $GLOBALS['ran_booster_activity_options'][ ActivityStore::VERSION_OPTION ] );
		self::assertCount( 4, $connection->queries );
		self::assertStringStartsWith( 'CREATE TABLE IF NOT EXISTS wp_ran_booster_activity', $connection->queries[0] );
		self::assertStringContainsString( 'ALTER TABLE wp_ran_booster_activity ADD COLUMN deployment_attempt_id', $connection->queries[1] );
		self::assertStringContainsString( 'ADD COLUMN deployment_state', $connection->queries[1] );
		self::assertStringContainsString( 'ADD COLUMN deployment_resolved_at', $connection->queries[1] );
		self::assertStringContainsString( 'UPDATE wp_ran_booster_activity', $connection->queries[2] );
		self::assertStringContainsString( 'WHERE JSON_VALID(facts)', $connection->queries[2] );
		self::assertStringNotContainsString( ' BINARY ', $connection->queries[2] );
		self::assertStringContainsString( 'ALTER TABLE wp_ran_booster_activity ADD KEY deployment_state', $connection->queries[3] );
		self::assertStringContainsString( 'ADD KEY deployment_decisive', $connection->queries[3] );
	}

	public function test_shared_database_verifier_enforces_lower_case_table_names_modes_without_poisoning_core(): void {
		$this->connection->lower_case_table_names = 0;
		$this->connection->stored_table_name      = 'wp_ran_booster_activity';
		$strict_store                             = new ActivityStore( $this->connection, 'WP_ran_booster_activity' );
		self::assertFalse( $strict_store->install() );

		$this->connection->lower_case_table_names = 2;
		$this->connection->stored_table_name      = 'Wp_Ran_Booster_Activity';
		$preserved_store                          = new ActivityStore( $this->connection, 'WP_ran_booster_activity' );
		self::assertTrue( $preserved_store->install() );
		self::assertTrue( $preserved_store->available() );

		$this->connection->engine                = 'MyISAM';
		$GLOBALS['ran_booster_activity_options'] = array();
		$nontransactional                        = new ActivityStore( $this->connection, 'wp_ran_booster_activity' );
		self::assertFalse( $nontransactional->install() );
		self::assertFalse( $nontransactional->available() );
		self::assertFalse( $nontransactional->activity_history()['available'] );
	}

	public function test_projected_columns_are_written_and_queried_without_json_extract_scans(): void {
		$correlation = str_repeat( 'c', 32 );
		$facts       = array(
			'deployment_attempt_id'  => 42,
			'deployment_state'       => 'needs_attention',
			'deployment_resolved_at' => '2026-11-18 10:00:00',
		);
		self::assertTrue( $this->store->progress_by_correlation( $correlation, 'deployment.operator_reviewed', facts: $facts ) );
		$progress = end( $this->connection->prepared );
		self::assertIsArray( $progress );
		self::assertStringContainsString( 'deployment_attempt_id = %d, deployment_state = %s, deployment_resolved_at = %s', $progress['sql'] );
		self::assertContains( 42, $progress['args'] );
		self::assertContains( 'needs_attention', $progress['args'] );
		self::assertContains( '2026-11-18 10:00:00', $progress['args'] );

		self::assertTrue( $this->store->complete( 1, 'succeeded', 'no_candidates' ) );
		$ordinary = end( $this->connection->prepared );
		self::assertIsArray( $ordinary );
		self::assertStringContainsString( 'deployment_attempt_id = NULL, deployment_state = NULL, deployment_resolved_at = NULL', $ordinary['sql'] );

		$this->connection->queries = array();
		self::assertTrue( $this->store->activity_history( array( 'outcome' => 'needs_attention' ) )['available'] );
		$history_sql = $this->recorded_queries()[0] ?? '';
		self::assertStringContainsString( '(CAST(status AS BINARY) = CAST(%s AS BINARY) OR deployment_state = %s)', $history_sql );
		self::assertStringNotContainsString( 'JSON_EXTRACT', $history_sql );
		self::assertSame( 1, substr_count( $history_sql, 'ROW_NUMBER() OVER' ) );

		// Non-deployment and non-ASCII outcomes skip ascii_bin deployment_state to prevent MySQL collation errors.
		foreach ( array( 'skipped', 'échec' ) as $non_deployment_outcome ) {
			$this->connection->queries = array();
			self::assertTrue( $this->store->activity_history( array( 'outcome' => $non_deployment_outcome ) )['available'] );
			$outcome_sql = $this->recorded_queries()[0] ?? '';
			self::assertStringContainsString( 'CAST(status AS BINARY) = CAST(%s AS BINARY)', $outcome_sql );
			self::assertStringNotContainsString( 'deployment_state = %s', $outcome_sql );
		}

		$capture                   = self::capture();
		$this->connection->queries = array();
		self::assertTrue(
			$this->store->decisive_update_outcomes(
				array(
					array(
						'subject_type'     => 'plugin',
						'subject_identity' => 'example/example.php',
						'adoption_token'   => $capture['adoption_token'],
					),
				)
			)['available']
		);
		$decisive_sql = $this->recorded_queries()[0] ?? '';
		self::assertStringContainsString( "deployment_attempt_id IS NOT NULL AND deployment_state = 'needs_attention' AND deployment_resolved_at IS NULL", $decisive_sql );
		self::assertStringNotContainsString( 'JSON_EXTRACT', $decisive_sql );
	}

	public function test_install_backfills_when_version_option_is_missing_but_skips_when_already_v2(): void {
		$GLOBALS['ran_booster_activity_options'] = array();
		$this->connection->queries               = array();
		self::assertTrue( $this->store->install() );
		self::assertStringContainsString( 'WHERE JSON_VALID(facts)', implode( "\n", $this->connection->queries ) );
		self::assertSame( ActivityStore::SCHEMA_VERSION, $GLOBALS['ran_booster_activity_options'][ ActivityStore::VERSION_OPTION ] );

		$this->connection->queries = array();
		self::assertTrue( $this->store->install() );
		self::assertStringNotContainsString( 'WHERE JSON_VALID(facts)', implode( "\n", $this->connection->queries ) );
	}

	public function test_activity_timestamps_and_utc_fact_validation_stay_utc_under_non_utc_timezone(): void {
		$previous_timezone = date_default_timezone_get();
		// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Proves UTC storage and parsing are independent of the PHP process timezone.
		date_default_timezone_set( 'America/New_York' );
		try {
			$before_utc  = gmdate( 'Y-m-d H:i:s' );
			$correlation = str_repeat( 'b', 32 );
			$id          = $this->store->begin( 'gh', self::request(), self::capture(), $correlation );
			$after_utc   = gmdate( 'Y-m-d H:i:s' );

			self::assertSame( 1, $id );
			$inserted = $this->connection->inserted[0];
			self::assertSame( $inserted['started_at'], $inserted['sort_at'] );
			self::assertNotSame( '2026-10-12 17:00:00', $inserted['sort_at'] );
			self::assertGreaterThanOrEqual( $before_utc, (string) $inserted['sort_at'] );
			self::assertLessThanOrEqual( $after_utc, (string) $inserted['sort_at'] );

			$before_progress = gmdate( 'Y-m-d H:i:s' );
			self::assertTrue(
				$this->store->progress_by_correlation(
					$correlation,
					'deployment.needs_attention',
					facts: array(
						'deployment_attempt_id'  => 9,
						'deployment_state'       => 'needs_attention',
						'deployment_resolved_at' => '2026-03-08 02:30:00',
					)
				)
			);
			$after_progress = gmdate( 'Y-m-d H:i:s' );
			$progress_call  = end( $this->connection->prepared );
			self::assertIsArray( $progress_call );
			self::assertGreaterThanOrEqual( $before_progress, (string) $progress_call['args'][3] );
			self::assertLessThanOrEqual( $after_progress, (string) $progress_call['args'][3] );
			self::assertContains( '2026-03-08 02:30:00', $progress_call['args'] );

			// 2026-03-08T02:30:00Z is valid UTC even though 02:30 does not exist in America/New_York.
			self::assertTrue(
				$this->store->complete(
					$id,
					'succeeded',
					'checked',
					facts: array(
						'expiry_state' => 'known',
						'expires_at'   => '2026-03-08T02:30:00Z',
					)
				)
			);
		} finally {
			// phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- Restores the timezone after this isolation test.
			date_default_timezone_set( $previous_timezone );
		}
	}

	public function test_operator_review_progress_preserves_validated_terminal_cause_facts_and_fails_closed_on_read_error(): void {
		$correlation                    = str_repeat( 'e', 32 );
		$this->connection->read_results = array(
			array(),
			array(
				array(
					'facts' => (string) wp_json_encode(
						array(
							'branch_reason'    => 'adopt_failed',
							'replaced_outcome' => 'provider_rate_limited',
							'retry_at'         => 1800000000,
							'untrusted_key'    => 'secret-canary',
						)
					),
				),
			),
		);

		self::assertTrue(
			$this->store->progress_by_correlation(
				$correlation,
				'deployment.operator_reviewed',
				facts: array(
					'deployment_attempt_id'  => 42,
					'deployment_state'       => 'needs_attention',
					'deployment_resolved_at' => '2026-11-18 10:00:00',
					'deployment_resolved_by' => 7,
				)
			)
		);
		$update = end( $this->connection->prepared );
		self::assertIsArray( $update );
		$written_facts = json_decode( (string) $update['args'][2], true );
		self::assertIsArray( $written_facts );
		self::assertSame( 'adopt_failed', $written_facts['branch_reason'] ?? null );
		self::assertSame( 'provider_rate_limited', $written_facts['replaced_outcome'] ?? null );
		self::assertSame( 1800000000, $written_facts['retry_at'] ?? null );
		self::assertArrayNotHasKey( 'untrusted_key', $written_facts );

		// Database read failure fails closed instead of silently dropping recorded causes.
		$this->connection->read_results = array(
			array(),
			false,
		);
		self::assertFalse(
			$this->store->progress_by_correlation(
				$correlation,
				'deployment.operator_reviewed',
				facts: array(
					'deployment_attempt_id'  => 42,
					'deployment_state'       => 'needs_attention',
					'deployment_resolved_at' => '2026-11-18 10:05:00',
					'deployment_resolved_by' => 7,
				)
			)
		);
	}

	public function test_release_check_rejections_fact_validates_closed_csv_and_reads_back_safely(): void {
		$expected = array(
			'package_update_uri_invalid',
			'release_version_mismatch',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
		);
		$id       = $this->store->begin( 'gh', self::request(), self::capture() );
		self::assertNotNull( $id );
		self::assertTrue(
			$this->store->complete(
				$id,
				'rejected',
				'candidate_rejected',
				facts: array( 'rejections' => implode( ',', $expected ) )
			)
		);
		$update = end( $this->connection->prepared );
		self::assertIsArray( $update );
		$stored_facts = (string) $update['args'][4];
		self::assertSame(
			$expected,
			ActivityStore::release_rejections(
				array(
					'status'       => 'rejected',
					'purpose'      => 'release.check',
					'subject_type' => 'plugin',
					'facts'        => $stored_facts,
				)
			)
		);

		// Non-rejected status, other purposes, tampered JSON, and unclosed stored codes fail closed to empty list.
		self::assertSame(
			array(),
			ActivityStore::release_rejections(
				array(
					'status'       => 'succeeded',
					'purpose'      => 'release.check',
					'subject_type' => 'plugin',
					'facts'        => $stored_facts,
				)
			)
		);
		self::assertSame(
			array(),
			ActivityStore::release_rejections(
				array(
					'status'       => 'rejected',
					'purpose'      => 'branch.check',
					'subject_type' => 'plugin',
					'facts'        => $stored_facts,
				)
			)
		);
		self::assertSame(
			array(),
			ActivityStore::release_rejections(
				array(
					'status'       => 'rejected',
					'purpose'      => 'release.check',
					'subject_type' => 'plugin',
					'facts'        => '{"rejections":"unclosed_reason"}',
				)
			)
		);

		// Invalid rejections facts are refused before storage (unknown code, empty, duplicate, >16, non-string).
		$seventeen = implode( ',', array_slice( \RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight::reason_codes(), 0, 17 ) );
		foreach ( array( '', 'unknown_reason', 'digest_missing,digest_missing', 'digest_missing,', $seventeen, 123 ) as $bad ) {
			$bad_id = $this->store->begin( 'gh', self::request(), self::capture() );
			self::assertNotNull( $bad_id );
			self::assertFalse(
				$this->store->complete(
					$bad_id,
					'rejected',
					'candidate_rejected',
					facts: array( 'rejections' => $bad )
				)
			);
		}
	}

	/** @return iterable<string, array{mixed, bool}> */
	public static function branch_detail_fact_cases(): iterable {
		yield 'snake_case code' => array( 'path_dot_segment', true );
		yield 'header name' => array( 'Requires PHP', true );
		yield 'http code' => array( 'http_404', true );
		yield 'secret header' => array( 'Authorization: Bearer secret-canary', false );
		yield 'path traversal' => array( '/var/www/secret', false );
		yield 'overlong' => array( str_repeat( 'a', 65 ), false );
		yield 'non-string' => array( 404, false );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'branch_detail_fact_cases' )]
	public function test_branch_detail_fact_enforces_screening_preservation_and_display_projection( mixed $detail, bool $accepted ): void {
		$id = $this->store->begin( 'gh', self::request(), self::capture() );
		self::assertNotNull( $id );
		self::assertSame(
			$accepted,
			$this->store->complete(
				$id,
				'failed',
				'upgrader_failed',
				facts: array(
					'branch_reason' => 'core_wordpress_failed',
					'branch_detail' => $detail,
				)
			)
		);
		$facts_json = (string) wp_json_encode( array( 'branch_detail' => $detail ) );
		$projected  = \RAN\Admin\DeploymentOutcomeMessage::activity_facts( $facts_json );
		self::assertSame( $accepted ? array( 'Branch detail' => (string) $detail ) : array(), $projected );

		if ( $accepted ) {
			$correlation                    = str_repeat( 'c', 32 );
			$this->connection->read_results = array(
				array(),
				array(
					array(
						'facts' => (string) wp_json_encode(
							array(
								'branch_reason' => 'adopt_failed',
								'branch_detail' => $detail,
							)
						),
					),
				),
			);
			self::assertTrue(
				$this->store->progress_by_correlation(
					$correlation,
					'deployment.operator_reviewed',
					facts: array(
						'deployment_attempt_id'  => 99,
						'deployment_state'       => 'needs_attention',
						'deployment_resolved_at' => '2026-12-16 10:00:00',
						'deployment_resolved_by' => 7,
					)
				)
			);
			$update = end( $this->connection->prepared );
			self::assertIsArray( $update );
			$written_facts = json_decode( (string) $update['args'][2], true );
			self::assertIsArray( $written_facts );
			self::assertSame( $detail, $written_facts['branch_detail'] ?? null );
		}
	}

	/**
	 * Read the prepared statements again; store calls add to them.
	 *
	 * @return array<int, array{sql: string, args: array<int, mixed>}>
	 */
	private function recorded_statements(): array {
		return $this->connection->prepared;
	}

	/**
	 * Read the recorded SQL again; store calls add to it.
	 *
	 * @return array<int, string>
	 */
	private function recorded_queries(): array {
		return $this->connection->queries;
	}
}
