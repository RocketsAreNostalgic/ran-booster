<?php
/**
 * Transactional persistence repository for deployment attempts and activity synchronization.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use RAN\Activity\ActivityStore;
use RAN\AdoptionIdentity;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\ProviderCode;
use RAN\Runtime\RuntimeSupport;
use RAN\Storage\Database;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\Webhook\WebhookStateStore;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;

/**
 * Checked persistence for the one-row-per-mutation deployment queue.
 *
 * The database transaction owns admission and claiming. WordPress's updater
 * lock guards the later filesystem-mutation boundary.
 */
final class DeploymentAttemptRepository {

	private const MAX_HISTORY          = 100;
	private const MAX_MANUAL_TARGETS   = 20;
	private const MAX_WEBHOOK_TARGETS  = 64;
	private const DELIVERY_ACK_TYPE    = 'delivery';
	private const UNBLOCKED_QUEUED_SQL = "FROM %i AS queued
		WHERE queued.state = 'queued'
			AND NOT EXISTS (
				SELECT 1
				FROM %i AS blocker
				WHERE blocker.package_type = queued.package_type
					AND blocker.package_slug = queued.package_slug
					AND (blocker.state = 'running' OR (blocker.state = 'needs_attention' AND (blocker.resolved_at IS NULL OR blocker.resolved_by IS NULL)))
			)
		ORDER BY queued.created_at, queued.id";

	/** @var callable(positive-int): string */
	private $random_bytes;
	private readonly DeploymentAttemptSqlSession $session;
	private readonly DeploymentActivityJournal $activity_journal;
	private readonly string $table_name;
	/** @var array{valid: bool, maximum_rows: int, source: 'configured'|'default'}|null */
	private ?array $retention_configuration               = null;
	private bool $last_webhook_admission_commit_attempted = false;
	private bool $last_webhook_admission_replayed         = false;

	public function __construct(
		?object $database = null,
		?string $table_name = null,
		?callable $clock = null,
		?callable $random_bytes = null,
		?Database $database_lifecycle = null,
		private mixed $configured_max_attempt_rows = null,
		?ActivityStore $activity = null
	) {
		if ( null === $database ) {
			global $wpdb;
			$database = $wpdb;
		}
		$this->table_name       = $table_name ?? Database::attempt_table_name();
		$this->random_bytes     = $random_bytes ?? random_bytes( ... );
		$this->activity_journal = new DeploymentActivityJournal( $activity );
		$this->session          = new DeploymentAttemptSqlSession(
			$database,
			$this->table_name,
			$clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ),
			$database_lifecycle ?? new Database( $database ),
			$this->activity_journal->settle_transaction( ... )
		);
	}

	/** @internal Return the Activity synchronization collaborator bound to this repository. */
	public function activity_journal(): DeploymentActivityJournal {
		return $this->activity_journal;
	}

	public function admit_and_claim_manual(
		string $operation,
		string $package_type,
		string $provider,
		string $provider_repository_id,
		DeploymentRequest $request,
		string $requested_ref,
		string $package_source,
		int $package_source_revision
	): DeploymentAttempt {
		RuntimeSupport::assert_managed_operations_allowed();

		$this->assert_operation( $operation );
		$this->assert_package_type( $package_type );
		$this->assert_provider( $provider );
		$this->assert_safe_text( $provider_repository_id, 191 );
		$this->assert_safe_text( $requested_ref, 255 );
		$this->assert_package_source( $package_source, $package_source_revision );

		$running = $this->session->transaction(
			function () use ( $operation, $package_type, $provider, $provider_repository_id, $request, $requested_ref, $package_source, $package_source_revision ): DeploymentAttempt {
				$this->lock_adoption( $operation, $package_type, $provider, $provider_repository_id, $request, $package_source, $package_source_revision, true );
				$current_rows = $this->session->lock_attempt_capacity();
				$active       = $this->active_package_attempt( $package_type, $request->package_slug );
				if ( null !== $active ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The failure stores a validated, whitelisted attempt projection; it does not render output.
					throw DeploymentStorageFailure::contention( $active->safe_data() );
				}

				$this->prune_attempt_capacity( $current_rows, 1 );
				$data          = $this->row_data(
					'manual',
					$operation,
					$package_type,
					$provider,
					$provider_repository_id,
					$request,
					$requested_ref,
					$package_source,
					$package_source_revision,
					null,
					null
				);
				$data['state'] = DeploymentState::RUNNING->value;
				$running       = $this->insert_and_read( $data );
				$this->activity_journal->record_start( $running, 'deployment.running' );

				return $running;
			},
			DeploymentAttemptSqlSession::ISOLATION_SERIALIZABLE,
			retry_deadlock: true
		);
		BoosterLogger::log( 'attempt admitted (manual)', $running->log_context() + array( 'transition' => 'new->running' ) );

		return $running;
	}

	/**
	 * Admit one administrator submission as independently journalled queued updates.
	 *
	 * @param list<array{package_type: string, provider: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest}> $targets
	 * @return array{admitted: list<DeploymentAttempt>, busy: list<array<string, bool|int|string|null>>}
	 */
	public function admit_manual_batch( array $targets ): array {
		RuntimeSupport::assert_managed_operations_allowed();

		if ( array() === $targets || count( $targets ) > self::MAX_MANUAL_TARGETS ) {
			throw DeploymentStorageFailure::invalid_record();
		}

		$normalized = $this->normalize_batch_targets( $targets, null );

		$result = $this->session->transaction(
			function () use ( $normalized ): array {
				foreach ( $normalized as $target ) {
					$this->lock_adoption( 'update', $target['package_type'], $target['provider'], $target['provider_repository_id'], $target['request'], $target['package_source'], $target['package_source_revision'] );
				}
				$current_rows = $this->session->lock_attempt_capacity();
				$admitted     = array();
				$busy         = array();

				foreach ( $normalized as $target ) {
					$active = $this->active_package_attempt( $target['package_type'], $target['request']->package_slug );
					if ( null !== $active ) {
						$busy[] = $active->safe_data();
						continue;
					}

					$admitted[] = $target;
				}

				$this->prune_attempt_capacity( $current_rows, count( $admitted ) );
				$attempts = array();
				foreach ( $admitted as $target ) {
					$attempt    = $this->insert_and_read(
						$this->row_data(
							'manual',
							'update',
							$target['package_type'],
							$target['provider'],
							$target['provider_repository_id'],
							$target['request'],
							$target['requested_ref'],
							$target['package_source'],
							$target['package_source_revision'],
							null,
							null
						)
					);
					$attempts[] = $attempt;
					$this->activity_journal->record_start( $attempt, 'deployment.queued' );
				}

				return array(
					'admitted' => $attempts,
					'busy'     => $busy,
				);
			},
			DeploymentAttemptSqlSession::ISOLATION_SERIALIZABLE,
			retry_deadlock: true
		);

		foreach ( $result['admitted'] as $attempt ) {
			BoosterLogger::log( 'attempt queued (manual batch)', $attempt->log_context() + array( 'transition' => 'new->queued' ) );
		}

		return $result;
	}

	/**
	 * Admit one authenticated webhook delivery atomically under SERIALIZABLE isolation.
	 *
	 * Skips targets halted in unresolved needs_attention and targets within an active
	 * per-target webhook push cooldown while still queueing eligible targets behind a
	 * running attempt for sequential execution. Replays insert zero rows and never prune
	 * or exhaust capacity; a fresh delivery whose targets are empty or held by
	 * needs_attention inserts one DELIVERY_ACK_TYPE row (reserving capacity for that
	 * single row) so later replays remain idempotent even after operator resolution.
	 * Deliveries skipped solely by cooldown insert zero rows so repeated bursts never
	 * churn attempt history or Activity.
	 *
	 * @param list<array{operation: string, package_type: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest}> $targets
	 * @return list<DeploymentAttempt>
	 * @throws DeploymentStorageFailure When input validation, delivery integrity, capacity, or storage fails.
	 */
	public function admit_webhook_batch( string $provider, string $delivery_id, string $delivery_digest, array $targets, int $cooldown_seconds = 0 ): array {
		$this->last_webhook_admission_commit_attempted = false;
		$this->last_webhook_admission_replayed         = false;
		RuntimeSupport::assert_managed_operations_allowed();

		$this->assert_provider( $provider );
		$this->assert_safe_text( $delivery_id, 191 );
		$this->assert_hex( $delivery_digest, 64 );
		if ( count( $targets ) > self::MAX_WEBHOOK_TARGETS || $cooldown_seconds < 0 ) {
			throw DeploymentStorageFailure::invalid_record();
		}
		$normalized = $this->normalize_batch_targets( $targets, $provider );

		$result = $this->session->transaction(
			function () use ( $provider, $delivery_id, $delivery_digest, $normalized, $cooldown_seconds ): array {
				foreach ( $normalized as $target ) {
					$this->lock_adoption( $target['operation'], $target['package_type'], $provider, $target['provider_repository_id'], $target['request'], $target['package_source'], $target['package_source_revision'] );
				}
				$current_rows = $this->session->lock_attempt_capacity();
				$rows         = $this->session->read_rows(
					$this->session->prepare(
						'SELECT * FROM %i WHERE provider = %s AND delivery_id = %s ORDER BY package_type, package_slug FOR UPDATE',
						$this->table_name,
						$provider,
						$delivery_id
					)
				);
				$existing     = array();
				foreach ( $rows as $row ) {
					if ( ! hash_equals( $delivery_digest, (string) ( $row->delivery_digest ?? '' ) ) ) {
						throw DeploymentStorageFailure::delivery_conflict();
					}
					if ( self::DELIVERY_ACK_TYPE === ( $row->package_type ?? null ) ) {
						$this->session->assert_row_data( $row, $this->delivery_acknowledgement_fields( $provider, $delivery_id, $delivery_digest ) );
						continue;
					}
					$attempt          = DeploymentAttempt::from_database( $row );
					$data             = $attempt->safe_data();
					$key              = $data['package_type'] . "\0" . $data['package_slug'];
					$existing[ $key ] = $attempt;
				}
				if ( array() !== $rows ) {
					return array(
						'attempts'    => array_values( $existing ),
						'skipped'     => array(),
						'cooled_down' => array(),
						'replayed'    => true,
					);
				}

				$locked_keys = array_values( $normalized );
				usort(
					$locked_keys,
					static fn ( array $a, array $b ): int => array( $a['package_type'], $a['request']->package_slug ) <=> array( $b['package_type'], $b['request']->package_slug )
				);
				$now_utc              = $this->session->now()->format( 'Y-m-d\TH:i:s\Z' );
				$blocked_packages     = array();
				$cooled_down_packages = array();
				foreach ( $locked_keys as $target ) {
					$package_key        = $target['package_type'] . "\0" . $target['request']->package_slug;
					$newest_webhook_row = null;
					foreach ( $this->lock_package_history( $target['package_type'], $target['request']->package_slug ) as $history_row ) {
						if ( self::row_is_unresolved_needs_attention( $history_row ) ) {
							$blocked_packages[ $package_key ] = true;
							break;
						}
						if ( 'webhook' === ( $history_row->source ?? null ) ) {
							$newest_webhook_row = $history_row;
						}
					}
					if ( ! isset( $blocked_packages[ $package_key ] )
						&& $cooldown_seconds > 0
						&& null !== $newest_webhook_row
						&& self::row_within_webhook_cooldown( $newest_webhook_row, $target['requested_ref'], $now_utc, $cooldown_seconds )
					) {
						$cooled_down_packages[ $package_key ] = true;
					}
				}

				$admissible  = array();
				$skipped     = array();
				$cooled_down = array();
				foreach ( $normalized as $key => $target ) {
					if ( isset( $blocked_packages[ $key ] ) ) {
						$skipped[] = $target;
						continue;
					}
					if ( isset( $cooled_down_packages[ $key ] ) ) {
						$cooled_down[] = $target;
						continue;
					}
					$admissible[] = $target;
				}
				if ( array() === $admissible ) {
					if ( array() === $skipped && array() !== $cooled_down ) {
						return array(
							'attempts'    => array(),
							'skipped'     => array(),
							'cooled_down' => $cooled_down,
							'replayed'    => false,
						);
					}
					$this->prune_attempt_capacity( $current_rows, 1 );
					$this->insert_delivery_acknowledgement( $provider, $delivery_id, $delivery_digest );

					return array(
						'attempts'    => array(),
						'skipped'     => $skipped,
						'cooled_down' => $cooled_down,
						'replayed'    => false,
					);
				}

				$this->prune_attempt_capacity( $current_rows, count( $admissible ) );
				$attempts = array();
				foreach ( $admissible as $target ) {
					$attempt    = $this->insert_and_read(
						$this->row_data(
							'webhook',
							$target['operation'],
							$target['package_type'],
							$provider,
							$target['provider_repository_id'],
							$target['request'],
							$target['requested_ref'],
							$target['package_source'],
							$target['package_source_revision'],
							$delivery_id,
							$delivery_digest
						)
					);
					$attempts[] = $attempt;
					$this->activity_journal->record_start( $attempt, 'deployment.queued' );
				}

				return array(
					'attempts'    => $attempts,
					'skipped'     => $skipped,
					'cooled_down' => $cooled_down,
					'replayed'    => false,
				);
			},
			DeploymentAttemptSqlSession::ISOLATION_SERIALIZABLE,
			retry_deadlock: true,
			on_commit_state: function ( bool $attempted ): void {
				$this->last_webhook_admission_commit_attempted = $attempted;
			}
		);

		$this->last_webhook_admission_replayed = $result['replayed'];
		if ( ! $result['replayed'] ) {
			foreach ( $result['attempts'] as $attempt ) {
				BoosterLogger::log( 'attempt queued (webhook)', $attempt->log_context() + array( 'transition' => 'new->queued' ) );
			}
			foreach ( $result['skipped'] as $target ) {
				BoosterLogger::log(
					'webhook target skipped (unresolved needs_attention)',
					array(
						'operation'               => $target['operation'],
						'package_slug'            => $target['request']->package_slug,
						'package_source'          => $target['package_source'],
						'package_source_revision' => $target['package_source_revision'],
						'package_type'            => $target['package_type'],
						'provider'                => $provider,
						'reason'                  => 'unresolved_needs_attention',
						'source'                  => 'webhook',
					)
				);
				$this->activity_journal->record_held_push( $provider, $target );
			}
			foreach ( $result['cooled_down'] as $target ) {
				BoosterLogger::log(
					'webhook target skipped (cooldown)',
					array(
						'operation'    => $target['operation'],
						'package_slug' => $target['request']->package_slug,
						'provider'     => $provider,
						'source'       => 'webhook',
					)
				);
			}
		}

		return $result['attempts'];
	}

	/** Whether the most recent admit_webhook_batch() transaction attempted or completed COMMIT. */
	public function last_webhook_admission_commit_attempted(): bool {
		return $this->last_webhook_admission_commit_attempted;
	}

	/** Whether the most recent admit_webhook_batch() call matched an already-admitted delivery replay. */
	public function last_webhook_admission_replayed(): bool {
		return $this->last_webhook_admission_replayed;
	}

	/**
	 * Claim the oldest eligible queued attempt atomically under SERIALIZABLE isolation.
	 *
	 * Skips packages that already have a running or unresolved needs_attention attempt
	 * without starving queued work for other packages.
	 */
	public function claim_next(): ?DeploymentAttempt {
		RuntimeSupport::assert_managed_operations_allowed();
		$this->session->require_write_ready();
		$hints = $this->session->read_rows(
			$this->session->prepare( 'SELECT queued.* ' . self::UNBLOCKED_QUEUED_SQL, $this->table_name, $this->table_name )
		);
		foreach ( $hints as $hint ) {
			$queued  = DeploymentAttempt::from_database( $hint );
			$claimed = $this->session->transaction(
				function () use ( $queued ): ?DeploymentAttempt {
					$data = $queued->safe_data();
					try {
						$this->lock_adoption( (string) $data['operation'], (string) $data['package_type'], (string) $data['provider'], (string) $data['provider_repository_id'], $queued->get_request(), (string) $data['package_source'], (int) $data['package_source_revision'] );
					} catch ( DeploymentStorageFailure $failure ) {
						// Stale package snapshots must become truthful failures, not starve the queue.
						if ( $failure->getMessage() !== DeploymentStorageFailure::inconsistent()->getMessage() ) {
							throw $failure;
						}
					}
					$history = $this->lock_package_history( $data['package_type'], $data['package_slug'] );
					foreach ( $history as $history_row ) {
						if ( self::row_blocks_claim( $history_row ) ) {
							return null;
						}
					}
					$row     = $this->require_locked_history_row(
						$history,
						$queued->get_id(),
						array(
							'package_type' => $data['package_type'],
							'package_slug' => $data['package_slug'],
						)
					);
					$current = DeploymentAttempt::from_database( $row );
					if ( DeploymentState::QUEUED !== $current->get_state() ) {
						return null;
					}
					if ( $current->get_request()->to_json() !== $queued->get_request()->to_json() || $current->safe_data() !== $data ) {
						throw DeploymentStorageFailure::inconsistent();
					}
					$running = $this->session->update_state_and_read(
						$current->get_id(),
						DeploymentState::QUEUED,
						array( 'state' => DeploymentState::RUNNING->value )
					);
					$this->activity_journal->record_progress( $running, 'deployment.running' );

					return $running;
				},
				DeploymentAttemptSqlSession::ISOLATION_SERIALIZABLE,
				retry_deadlock: true
			);
			if ( null !== $claimed ) {
				BoosterLogger::log( 'attempt claimed from queue', $claimed->log_context() + array( 'transition' => 'queued->running' ) );
				return $claimed;
			}
		}
		return null;
	}

	public function record_resolved_ref( int $attempt_id, string $resolved_ref ): DeploymentAttempt {
		RuntimeSupport::assert_managed_operations_allowed();
		$this->assert_safe_text( $resolved_ref, 191 );
		$id = $this->positive_id( $attempt_id );
		return $this->session->transaction(
			function () use ( $id, $resolved_ref ): DeploymentAttempt {
				$attempt = $this->session->update_state_and_read( $id, DeploymentState::RUNNING, array( 'resolved_ref' => $resolved_ref ) );
				$this->activity_journal->record_progress( $attempt, 'deployment.reference_resolved' );
				return $attempt;
			}
		);
	}

	/** @param callable():bool|null $owns_lock Exact updater ownership rechecked after adoption reads. */
	public function mark_mutation_started( int $attempt_id, ?DateTimeInterface $at = null, ?callable $owns_lock = null ): DeploymentAttempt|DeploymentOutcome {
		RuntimeSupport::assert_managed_operations_allowed();
		return $this->session->transaction(
			function () use ( $attempt_id, $at, $owns_lock ): DeploymentAttempt|DeploymentOutcome {
				$attempt = $this->find_exact( $attempt_id ) ?? throw DeploymentStorageFailure::inconsistent();
				$data    = $attempt->safe_data();
				$this->lock_adoption( (string) $data['operation'], (string) $data['package_type'], (string) $data['provider'], (string) $data['provider_repository_id'], $attempt->get_request(), (string) $data['package_source'], (int) $data['package_source_revision'] );
				$locked = DeploymentAttempt::from_database( $this->locked_attempt_row( $attempt_id ) );
				if ( $locked->get_request()->to_json() !== $attempt->get_request()->to_json() || DeploymentState::RUNNING !== $locked->get_state() ) {
					throw DeploymentStorageFailure::inconsistent();
				}
				if ( null !== $owns_lock && true !== $owns_lock() ) {
					return DeploymentOutcome::from_code( DeploymentOutcome::CODE_LOCK_UNAVAILABLE );
				}
				$mutating = $this->session->update_state_and_read(
					$attempt_id,
					DeploymentState::RUNNING,
					array( 'mutation_started_at' => $this->session->time_string( $at ?? $this->session->now() ) )
				);
				$this->activity_journal->record_progress( $mutating, 'deployment.mutating' );
				return $mutating;
			}
		);
	}

	/**
	 * Transition one running attempt to its terminal outcome, draining any queued
	 * attempts for the same package when the outcome requires operator attention.
	 */
	public function finish( int $attempt_id, DeploymentOutcome $outcome, ?DateTimeInterface $at = null, ?DeploymentAttempt $working_copy_observation = null, ?FailureReason $failure_reason = null, ?string $replaced_outcome = null, #[\SensitiveParameter] ?string $failure_detail = null ): DeploymentAttempt {
		RuntimeSupport::assert_managed_operations_allowed();
		$id              = $this->positive_id( $attempt_id );
		$screened_detail = BoosterLogger::screened_branch_detail( $failure_detail );
		$working_copy    = false;
		$drained         = array();
		$package_hint    = null;
		if ( DeploymentState::NEEDS_ATTENTION === $outcome->get_state() ) {
			$this->session->require_write_ready();
			$package_hint = $this->package_key_hint( $id );
			if ( null === $package_hint ) {
				throw DeploymentStorageFailure::unavailable();
			}
		}
		$attempt         = $this->session->transaction(
			function () use ( $id, $outcome, $at, $working_copy_observation, $failure_reason, $replaced_outcome, $screened_detail, $package_hint, &$working_copy, &$drained ): DeploymentAttempt {
				$working_copy = false;
				$drained      = array();
				$history      = null;
				if ( null !== $package_hint ) {
					$history = $this->lock_package_history( $package_hint['package_type'], $package_hint['package_slug'] );
					$this->require_locked_history_row( $history, $id, $package_hint );
				}
				if ( null !== $working_copy_observation && $id === $working_copy_observation->get_id()
					&& DeploymentOutcome::CODE_POLICY_BLOCKED === $outcome->get_code() ) {
					// Optional refinement must not continue after an authority read aborts the transaction.
					$observed     = $working_copy_observation->safe_data();
					$working_copy = 'running' === $observed['state'] && null === $observed['mutation_started_at']
						&& 'branch' === $observed['package_source'] && in_array( $observed['operation'], array( 'install', 'update' ), true )
						&& $this->adoption_matches( $observed['operation'], $observed['package_type'], $observed['provider'], $observed['provider_repository_id'], $working_copy_observation->get_request(), $observed['package_source'], $observed['package_source_revision'] );
					$locked       = DeploymentAttempt::from_database( $this->locked_attempt_row( $id ) );
					$working_copy = $working_copy && $locked->safe_data() === $observed
						&& $locked->get_request()->to_json() === $working_copy_observation->get_request()->to_json();
				}
				$finished_at  = $at ?? $this->session->now();
				$data         = array(
					'state'        => $outcome->get_state()->value,
					'outcome_code' => $outcome->get_code(),
					'finished_at'  => $this->session->time_string( $finished_at ),
				);
				$attempt      = $this->session->update_state_and_read( $id, DeploymentState::RUNNING, $data );
				$working_copy = $working_copy && null !== $working_copy_observation
					&& array_replace(
						$attempt->safe_data(),
						array(
							'state'        => 'running',
							'outcome_code' => null,
							'finished_at'  => null,
						)
					) === $working_copy_observation->safe_data()
					&& $attempt->get_request()->to_json() === $working_copy_observation->get_request()->to_json();
				$extra_facts  = $this->activity_journal->terminal_failure_facts( $outcome, $finished_at, $working_copy, $failure_reason, $replaced_outcome, $screened_detail );
				$this->activity_journal->record_outcome( $attempt, $outcome, extra_facts: $extra_facts );
				if ( null !== $history ) {
					$drained = $this->drain_queued_history_rows( $history, $id, $data['finished_at'] );
				}
				return $attempt;
			},
			null !== $package_hint ? DeploymentAttemptSqlSession::ISOLATION_READ_COMMITTED : null
		);
		$failure_context = array();
		if ( DeploymentState::SUCCEEDED !== $outcome->get_state() ) {
			if ( null !== $failure_reason ) {
				$failure_context['branch_reason'] = $failure_reason->value;
			}
			if ( null !== $screened_detail ) {
				$failure_context['branch_detail'] = $screened_detail;
			}
		}
		BoosterLogger::log(
			'attempt finished',
			$attempt->log_context() + array(
				'transition'     => 'running->' . $outcome->get_state()->value,
				'outcome_code'   => $outcome->get_code(),
				'peak_memory_mb' => round( memory_get_peak_usage( true ) / 1048576, 1 ),
			) + ( $working_copy ? array( 'branch_refusal' => 'target_is_working_copy' ) : array() )
			+ $failure_context
		);
		$this->log_drained_attempts( $drained );
		return $attempt;
	}

	public function find_exact( int $attempt_id ): ?DeploymentAttempt {
		$rows = $this->session->read_rows( $this->session->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 2', $this->table_name, $this->positive_id( $attempt_id ) ) );
		if ( count( $rows ) > 1 ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		return isset( $rows[0] ) ? DeploymentAttempt::from_database( $rows[0] ) : null;
	}

	/**
	 * Read an exact, bounded set of attempts in one query.
	 *
	 * @param list<int> $attempt_ids
	 * @return array<int, DeploymentAttempt>
	 */
	public function find_exact_batch( array $attempt_ids ): array {
		if ( array() === $attempt_ids || count( $attempt_ids ) > self::MAX_MANUAL_TARGETS ) {
			throw DeploymentStorageFailure::invalid_record();
		}

		$ids = array();
		foreach ( $attempt_ids as $attempt_id ) {
			$id = $this->positive_id( $attempt_id );
			if ( isset( $ids[ $id ] ) ) {
				throw DeploymentStorageFailure::invalid_record();
			}
			$ids[ $id ] = $id;
		}

		$query = $this->session->prepare(
			'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id',
			$this->table_name,
			...array_values( $ids )
		);
		$found = array();
		foreach ( $this->session->read_rows( $query ) as $row ) {
			$attempt = DeploymentAttempt::from_database( $row );
			$id      = $attempt->get_id();
			if ( ! isset( $ids[ $id ] ) || isset( $found[ $id ] ) ) {
				throw DeploymentStorageFailure::inconsistent();
			}
			$found[ $id ] = $attempt;
		}

		return $found;
	}

	/**
	 * Return the earliest UTC creation time among queued attempts not blocked by a
	 * running or unresolved needs_attention attempt for the same package.
	 */
	public function earliest_queued_at(): ?DateTimeImmutable {
		$rows = $this->session->read_rows(
			$this->session->prepare( 'SELECT queued.created_at ' . self::UNBLOCKED_QUEUED_SQL . ' LIMIT 1', $this->table_name, $this->table_name )
		);
		if ( array() === $rows ) {
			return null;
		}
		$value = $rows[0]->created_at ?? null;
		if ( ! is_string( $value ) ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}

	/** @return array{queued: int, running: int, needs_attention: int} */
	public function operational_snapshot(): array {
		$query  = $this->session->prepare(
			"SELECT state, COUNT(*) AS total FROM %i WHERE state IN ('queued','running') OR (state = 'needs_attention' AND resolved_at IS NULL AND resolved_by IS NULL) GROUP BY state",
			$this->table_name
		);
		$result = array(
			'queued'          => 0,
			'running'         => 0,
			'needs_attention' => 0,
		);
		foreach ( $this->session->read_rows( $query ) as $row ) {
			$state = is_string( $row->state ?? null ) ? $row->state : '';
			if ( array_key_exists( $state, $result ) && is_numeric( $row->total ?? null ) ) {
				$result[ $state ] = (int) $row->total;
			}
		}

		return $result;
	}

	public function latest_authenticated_delivery( ProviderCode $provider ): ?AuthenticatedWebhookDeliveryEvidence {
		$rows = $this->session->read_rows(
			$this->session->prepare(
				"SELECT provider, source, package_type, delivery_id, delivery_digest, created_at
				FROM %i
				WHERE provider = %s AND source = 'webhook'
				ORDER BY id DESC
				LIMIT 1",
				$this->table_name,
				$provider->value
			)
		);
		if ( array() === $rows ) {
			return null;
		}
		if ( 1 !== count( $rows ) ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		$row          = $rows[0];
		$row_provider = is_string( $row->provider ?? null ) ? $row->provider : '';
		$source       = is_string( $row->source ?? null ) ? $row->source : '';
		$package_type = is_string( $row->package_type ?? null ) ? $row->package_type : '';
		$delivery_id  = is_string( $row->delivery_id ?? null ) ? $row->delivery_id : '';
		$digest       = is_string( $row->delivery_digest ?? null ) ? $row->delivery_digest : '';
		$created_at   = is_string( $row->created_at ?? null ) ? $row->created_at : '';
		if ( ! hash_equals( $provider->value, $row_provider )
			|| 'webhook' !== $source
			|| ! in_array( $package_type, array( 'plugin', 'theme', self::DELIVERY_ACK_TYPE ), true )
		) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$this->assert_safe_text( $delivery_id, 191 );
		$this->assert_hex( $digest, 64 );

		try {
			return new AuthenticatedWebhookDeliveryEvidence(
				$provider,
				$created_at,
				self::DELIVERY_ACK_TYPE !== $package_type
			);
		} catch ( \InvalidArgumentException ) {
			throw DeploymentStorageFailure::inconsistent();
		}
	}

	/**
	 * Newest signature-verified webhook delivery time per repository.
	 *
	 * Package attempts are admitted only after the delivery signature verified and
	 * the repository was authorised, so their rows are proof of an authenticated
	 * delivery. Probes, ignored events, zero-target acknowledgements and rejected
	 * requests carry no repository and never appear. One grouped read bounded by
	 * the retained attempt rows and by the caller's repository list.
	 *
	 * @param list<string> $repository_ids
	 * @return array<string, string> Repository ID to a UTC "Y-m-d H:i:s" time.
	 */
	public function latest_verified_repository_deliveries( ProviderCode $provider, array $repository_ids ): array {
		$ids = array();
		foreach ( $repository_ids as $repository_id ) {
			if ( '' !== trim( $repository_id ) && strlen( $repository_id ) <= 191 ) {
				$ids[ $repository_id ] = true;
			}
		}
		$ids = array_slice( array_keys( $ids ), 0, 200 );
		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%s' ) );
		$rows         = $this->session->read_rows(
			$this->session->prepare(
				"SELECT provider_repository_id, MAX(created_at) AS received_at
				FROM %i
				WHERE provider = %s AND source = 'webhook' AND package_type IN ('plugin', 'theme') AND provider_repository_id IN ($placeholders)
				GROUP BY provider_repository_id
				LIMIT 200", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated from the validated ID count.
				$this->table_name,
				$provider->value,
				...$ids
			)
		);
		$wanted       = array_flip( $ids );
		$latest       = array();
		foreach ( $rows as $row ) {
			$id       = is_string( $row->provider_repository_id ?? null ) ? $row->provider_repository_id : '';
			$received = is_string( $row->received_at ?? null ) ? $row->received_at : '';
			if ( '' !== $id && isset( $wanted[ $id ] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $received ) ) {
				$latest[ $id ] = $received;
			}
		}

		return $latest;
	}

	/** @return array{valid: bool, maximum_rows: int, source: 'configured'|'default'} */
	public function retention_configuration_status(): array {
		if ( null !== $this->retention_configuration ) {
			return $this->retention_configuration;
		}
		$policy                        = ActivityStore::retention_policy( $this->configured_max_attempt_rows );
		$this->retention_configuration = array(
			'valid'        => $policy['valid'],
			'maximum_rows' => $policy['maximum_rows'],
			'source'       => $policy['source'],
		);

		return $this->retention_configuration;
	}

	/** @return list<DeploymentAttempt> */
	public function recent_history( int $limit = 25, ?int $before_id = null ): array {
		$limit = $this->history_limit( $limit );
		$query = $this->session->prepare( 'SELECT * FROM %i WHERE package_type IN (%s, %s)', $this->table_name, 'plugin', 'theme' );
		if ( null !== $before_id ) {
			$query .= $this->session->prepare( ' AND id < %d', $this->positive_id( $before_id ) );
		}
		$query .= $this->session->prepare( ' ORDER BY id DESC LIMIT %d', $limit );

		return array_map( array( DeploymentAttempt::class, 'from_database' ), $this->session->read_rows( $query ) );
	}

	/**
	 * Read the newest attempt and newest successful attempt for one package, surfacing any
	 * unresolved needs_attention attempt as `'latest'` ahead of newer drained rows.
	 *
	 * The three scalar subqueries keep this to one bounded database read even when
	 * the most recent activity is newer than the last successful or blocking deployment.
	 *
	 * @return array{latest: DeploymentAttempt|null, last_successful: DeploymentAttempt|null}
	 */
	public function package_activity_summary( string $package_type, string $package_slug, ?string $adoption_token = null ): array {
		if ( null === $adoption_token ) {
			return array(
				'latest'          => null,
				'last_successful' => null,
			);
		}
		AdoptionIdentity::parse( $adoption_token );
		$fragment = '"adoption_token":"' . $adoption_token . '"';
		$this->assert_package_type( $package_type );
		$this->assert_package_slug( $package_slug );
		$query   = $this->session->prepare(
			'SELECT * FROM %i AS attempts
			WHERE attempts.id = (
				SELECT MAX(latest.id) FROM %i AS latest WHERE latest.package_type = %s AND latest.package_slug = %s AND LOCATE(CAST(%s AS BINARY), CAST(latest.request_json AS BINARY)) > 0
			) OR attempts.id = (
				SELECT MAX(success.id) FROM %i AS success WHERE success.package_type = %s AND success.package_slug = %s AND success.state = %s AND LOCATE(CAST(%s AS BINARY), CAST(success.request_json AS BINARY)) > 0
			) OR attempts.id = (
				SELECT MAX(attention.id) FROM %i AS attention WHERE attention.package_type = %s AND attention.package_slug = %s AND attention.state = %s AND (attention.resolved_at IS NULL OR attention.resolved_by IS NULL) AND LOCATE(CAST(%s AS BINARY), CAST(attention.request_json AS BINARY)) > 0
			)
			ORDER BY attempts.id DESC LIMIT 3',
			$this->table_name,
			$this->table_name,
			$package_type,
			$package_slug,
			$fragment,
			$this->table_name,
			$package_type,
			$package_slug,
			DeploymentState::SUCCEEDED->value,
			$fragment,
			$this->table_name,
			$package_type,
			$package_slug,
			DeploymentState::NEEDS_ATTENTION->value,
			$fragment
		);
		$summary = array(
			'latest'          => null,
			'last_successful' => null,
		);
		foreach ( $this->session->read_rows( $query ) as $row ) {
			$attempt = DeploymentAttempt::from_database( $row );
			if ( $attempt->get_request()->adoption_token !== $adoption_token ) {
				throw DeploymentStorageFailure::inconsistent();
			}
			self::accumulate_package_summary( $summary, $attempt );
		}

		return $summary;
	}

	/**
	 * Report whether any attempt for this package newer than `$after_attempt_id` crossed the
	 * filesystem mutation fence (`mutation_started_at IS NOT NULL`).
	 *
	 * @internal Shared with DeploymentCoordinator for no-op webhook HEAD verification.
	 */
	public function has_later_mutating_attempt( string $package_type, string $package_slug, int $after_attempt_id ): bool {
		$this->assert_package_type( $package_type );
		$this->assert_package_slug( $package_slug );
		$id   = $this->positive_id( $after_attempt_id );
		$rows = $this->session->read_rows(
			$this->session->prepare(
				'SELECT id FROM %i WHERE package_type = %s AND package_slug = %s AND id > %d AND mutation_started_at IS NOT NULL LIMIT 1',
				$this->table_name,
				$package_type,
				$package_slug,
				$id
			)
		);

		return array() !== $rows;
	}

	/**
	 * Read the newest attempt and newest successful attempt for a batch of packages, surfacing
	 * any unresolved needs_attention attempt as `'latest'` ahead of newer drained rows.
	 *
	 * Chunks requests in groups of 50 so package overview screens stay bounded to one
	 * SQL query per chunk regardless of how many packages are managed.
	 *
	 * @param array<array-key, array{slug: string, adoption_token: ?string}> $targets
	 * @return array<array-key, array{latest: DeploymentAttempt|null, last_successful: DeploymentAttempt|null}>
	 */
	public function package_activity_summaries( string $package_type, array $targets ): array {
		$this->assert_package_type( $package_type );
		$summaries = array();
		/** @var array<string, array{slug: string, token: string, identifiers: list<array-key>}> $pairs */
		$pairs = array();
		foreach ( $targets as $identifier => $target ) {
			$summaries[ $identifier ] = array(
				'latest'          => null,
				'last_successful' => null,
			);
			$token                    = $target['adoption_token'];
			if ( null === $token ) {
				continue;
			}
			AdoptionIdentity::parse( $token );
			$this->assert_package_slug( $target['slug'] );
			$pair_key = $target['slug'] . "\0" . $token;
			if ( ! isset( $pairs[ $pair_key ] ) ) {
				$pairs[ $pair_key ] = array(
					'slug'        => $target['slug'],
					'token'       => $token,
					'identifiers' => array(),
				);
			}
			$pairs[ $pair_key ]['identifiers'][] = $identifier;
		}
		if ( array() === $pairs ) {
			return $summaries;
		}
		if ( 1 === count( $pairs ) ) {
			$only    = reset( $pairs );
			$summary = $this->package_activity_summary( $package_type, $only['slug'], $only['token'] );
			foreach ( $only['identifiers'] as $identifier ) {
				$summaries[ $identifier ] = $summary;
			}

			return $summaries;
		}

		foreach ( array_chunk( array_values( $pairs ), 50 ) as $chunk ) {
			$cases     = array();
			$case_args = array();
			$slug_set  = array();
			$chunk_map = array();
			/** @var array<string, array{latest: DeploymentAttempt|null, last_successful: DeploymentAttempt|null}> $by_pair */
			$by_pair = array();
			foreach ( $chunk as $index => $pair ) {
				$cases[]                   = 'WHEN package_slug = %s AND LOCATE(CAST(%s AS BINARY), CAST(request_json AS BINARY)) > 0 THEN %d';
				$case_args[]               = $pair['slug'];
				$case_args[]               = '"adoption_token":"' . $pair['token'] . '"';
				$case_args[]               = $index;
				$slug_set[ $pair['slug'] ] = true;
				$pair_key                  = $pair['slug'] . "\0" . $pair['token'];
				$chunk_map[ $pair_key ]    = $pair['identifiers'];
				$by_pair[ $pair_key ]      = array(
					'latest'          => null,
					'last_successful' => null,
				);
			}
			$slugs             = array_keys( $slug_set );
			$slug_placeholders = implode( ', ', array_fill( 0, count( $slugs ), '%s' ) );
			$case_sql          = implode( ' ', $cases );
			$query             = $this->session->prepare(
				"SELECT * FROM %i AS attempts
				WHERE attempts.id IN (
					SELECT id FROM (
						SELECT id,
							ROW_NUMBER() OVER (PARTITION BY target_idx ORDER BY id DESC) AS latest_rn,
							CASE WHEN state = %s THEN ROW_NUMBER() OVER (PARTITION BY target_idx, state ORDER BY id DESC) ELSE 0 END AS success_rn,
							CASE WHEN unresolved_attention = 1 THEN ROW_NUMBER() OVER (PARTITION BY target_idx, unresolved_attention ORDER BY id DESC) ELSE 0 END AS attention_rn
						FROM (
							SELECT id, state,
								CASE WHEN state = %s AND (resolved_at IS NULL OR resolved_by IS NULL) THEN 1 ELSE 0 END AS unresolved_attention,
								CASE $case_sql END AS target_idx
							FROM %i
							WHERE package_type = %s AND package_slug IN ($slug_placeholders)
						) AS scoped
						WHERE target_idx IS NOT NULL
					) AS ranked
					WHERE latest_rn = 1 OR success_rn = 1 OR attention_rn = 1
				)
				ORDER BY attempts.id DESC", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated from the validated target batch.
				$this->table_name,
				DeploymentState::SUCCEEDED->value,
				DeploymentState::NEEDS_ATTENTION->value,
				...$case_args,
				...array( $this->table_name, $package_type ),
				...$slugs
			);
			foreach ( $this->session->read_rows( $query ) as $row ) {
				$attempt  = DeploymentAttempt::from_database( $row );
				$request  = $attempt->get_request();
				$pair_key = $request->package_slug . "\0" . (string) $request->adoption_token;
				if ( null === $request->adoption_token || ! isset( $chunk_map[ $pair_key ], $by_pair[ $pair_key ] ) ) {
					throw DeploymentStorageFailure::inconsistent();
				}
				self::accumulate_package_summary( $by_pair[ $pair_key ], $attempt );
			}
			foreach ( $chunk_map as $pair_key => $identifiers ) {
				foreach ( $identifiers as $identifier ) {
					$summaries[ $identifier ] = $by_pair[ $pair_key ];
				}
			}
		}

		return $summaries;
	}

	/**
	 * Recent terminal attempts for one managed package adoption, ordered by completion chronology.
	 *
	 * @param list<string>|null $outcome_codes Optional closed outcome-code allowlist applied before LIMIT.
	 * @param string|null       $before_completed_at Optional `Y-m-d H:i:s` cursor paired with `$before_id` for tuple keyset pagination.
	 * @return list<DeploymentAttempt>
	 */
	public function recent_terminal_package_attempts(
		string $package_type,
		string $package_slug,
		?string $adoption_token = null,
		int $limit = 20,
		?int $before_id = null,
		?array $outcome_codes = null,
		?string $before_completed_at = null
	): array {
		if ( null === $adoption_token ) {
			return array();
		}
		AdoptionIdentity::parse( $adoption_token );
		$fragment = '"adoption_token":"' . $adoption_token . '"';
		$this->assert_package_type( $package_type );
		$this->assert_package_slug( $package_slug );
		$limit = $this->history_limit( $limit );
		$query = $this->session->prepare(
			'SELECT * FROM %i AS attempts
			WHERE attempts.package_type = %s
				AND attempts.package_slug = %s
				AND attempts.state IN (%s, %s, %s)
				AND attempts.finished_at IS NOT NULL
				AND LOCATE(CAST(%s AS BINARY), CAST(attempts.request_json AS BINARY)) > 0',
			$this->table_name,
			$package_type,
			$package_slug,
			DeploymentState::SUCCEEDED->value,
			DeploymentState::FAILED->value,
			DeploymentState::NEEDS_ATTENTION->value,
			$fragment
		);
		if ( null !== $outcome_codes ) {
			$codes = array_values( array_unique( $outcome_codes ) );
			if ( array() === $codes ) {
				return array();
			}
			foreach ( $codes as $code ) {
				DeploymentOutcome::from_code( $code );
			}
			$query .= $this->session->prepare(
				' AND attempts.outcome_code IN (' . implode( ', ', array_fill( 0, count( $codes ), '%s' ) ) . ')',
				...$codes
			);
		}
		if ( null !== $before_id ) {
			$cursor_id = $this->positive_id( $before_id );
			if ( null !== $before_completed_at ) {
				if ( 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $before_completed_at ) ) {
					throw DeploymentStorageFailure::invalid_record();
				}
				$query .= $this->session->prepare(
					' AND (COALESCE(attempts.finished_at, attempts.created_at) < %s OR (COALESCE(attempts.finished_at, attempts.created_at) = %s AND attempts.id < %d))',
					$before_completed_at,
					$before_completed_at,
					$cursor_id
				);
			} else {
				$query .= $this->session->prepare( ' AND attempts.id < %d', $cursor_id );
			}
		}
		$query   .= $this->session->prepare( ' ORDER BY COALESCE(attempts.finished_at, attempts.created_at) DESC, attempts.id DESC LIMIT %d', $limit );
		$attempts = array_map( array( DeploymentAttempt::class, 'from_database' ), $this->session->read_rows( $query ) );
		foreach ( $attempts as $attempt ) {
			if ( $attempt->get_request()->adoption_token !== $adoption_token ) {
				throw DeploymentStorageFailure::inconsistent();
			}
		}

		return $attempts;
	}

	/**
	 * Reconcile after an administrator confirms the stop or the owning runner throws,
	 * draining queued attempts for the same package when post-fence uncertainty requires attention.
	 */
	public function reconcile_confirmed_stopped( int $attempt_id, ?DateTimeInterface $at = null, bool $runner_throw = false ): DeploymentAttempt {
		RuntimeSupport::assert_managed_operations_allowed();
		$id = $this->positive_id( $attempt_id );
		$this->session->require_write_ready();
		$package_hint = $this->package_key_hint( $id );
		if ( null === $package_hint ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$drained = array();
		$outcome = null;

		$attempt = $this->session->transaction(
			function () use ( $id, $at, $runner_throw, $package_hint, &$drained, &$outcome ): DeploymentAttempt {
				$drained = array();
				$history = $this->lock_package_history( $package_hint['package_type'], $package_hint['package_slug'] );
				$stored  = DeploymentAttempt::from_database( $this->require_locked_history_row( $history, $id, $package_hint ) );
				$outcome = $stored->outcome_for_confirmed_stop();
				$data    = array(
					'state'        => $outcome->get_state()->value,
					'outcome_code' => $outcome->get_code(),
					'finished_at'  => $this->session->time_string( $at ?? $this->session->now() ),
				);
				$attempt = $this->session->update_state_and_read( $id, DeploymentState::RUNNING, $data );
				$this->activity_journal->record_outcome( $attempt, $outcome, $runner_throw );
				if ( DeploymentState::NEEDS_ATTENTION === $outcome->get_state() ) {
					$drained = $this->drain_queued_history_rows( $history, $id, $data['finished_at'] );
				}
				return $attempt;
			},
			DeploymentAttemptSqlSession::ISOLATION_READ_COMMITTED
		);
		if ( null !== $outcome ) {
			BoosterLogger::log(
				'attempt reconciled as stopped',
				$attempt->log_context() + array(
					'transition'   => 'running->' . $outcome->get_state()->value,
					'outcome_code' => $outcome->get_code(),
				) + ( $runner_throw ? array( 'peak_memory_mb' => round( memory_get_peak_usage( true ) / 1048576, 1 ) ) : array() )
			);
		}
		$this->log_drained_attempts( $drained );

		return $attempt;
	}

	/**
	 * Record operator resolution for one needs_attention attempt and defensively drain
	 * any pre-existing queued attempts for that package so Allow retry starts clean.
	 */
	public function resolve_needs_attention(
		int $attempt_id,
		string $correlation_id,
		int $resolved_by,
		?DateTimeInterface $at = null
	): DeploymentAttempt {
		RuntimeSupport::assert_managed_operations_allowed();
		$id = $this->positive_id( $attempt_id );
		$this->assert_hex( $correlation_id, 32 );
		$user_id = $this->positive_id( $resolved_by );
		$this->session->require_write_ready();
		$package_hint = $this->package_key_hint( $id );
		if ( null === $package_hint ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$drained = array();

		$attempt = $this->session->transaction(
			function () use ( $id, $correlation_id, $user_id, $at, $package_hint, &$drained ): DeploymentAttempt {
				$drained = array();
				$history = $this->lock_package_history( $package_hint['package_type'], $package_hint['package_slug'] );
				$stored  = DeploymentAttempt::from_database( $this->require_locked_history_row( $history, $id, $package_hint, $correlation_id ) );
				if ( ! $stored->requires_operator_resolution() ) {
					throw DeploymentStorageFailure::inconsistent();
				}
				$data    = array(
					'resolved_at' => $this->session->time_string( $at ?? $this->session->now() ),
					'resolved_by' => (string) $user_id,
				);
				$attempt = $this->session->update_state_and_read( $id, DeploymentState::NEEDS_ATTENTION, $data );
				if ( ! hash_equals( $correlation_id, $attempt->get_correlation_id() ) || $attempt->requires_operator_resolution() ) {
					throw DeploymentStorageFailure::inconsistent();
				}
				$this->activity_journal->record_progress( $attempt, 'deployment.operator_reviewed' );
				$drained = $this->drain_queued_history_rows( $history, $id, $data['resolved_at'] );

				return $attempt;
			},
			DeploymentAttemptSqlSession::ISOLATION_READ_COMMITTED
		);
		BoosterLogger::log(
			'attempt operator resolution recorded',
			$attempt->log_context() + array(
				'resolved_by' => $user_id,
				'transition'  => 'needs_attention->resolved',
			)
		);
		$this->log_drained_attempts( $drained );

		return $attempt;
	}

	/**
	 * Called inside the management-row transaction; unknown legacy targets remain a hard stop.
	 *
	 * @param (callable(string, list<int|string>, 'affected'|'var'|'results'): (int|string|list<object>|null))|null $execute
	 */
	public function has_unresolved_target_attempt( string $package_type, string $identifier, bool $directory_scope = false, ?callable $execute = null ): bool {
		$this->assert_package_type( $package_type );
		$this->assert_safe_text( $identifier, 255 );
		$query = "SELECT * FROM %i WHERE package_type = %s AND (state IN ('queued','running') OR (state = 'needs_attention' AND resolved_at IS NULL AND resolved_by IS NULL)) LIMIT 65 FOR UPDATE";
		$rows  = null !== $execute
			? $this->session->read_rows_with_executor( $execute, $query, array( $this->table_name, $package_type ) )
			: $this->session->read_rows( $this->session->prepare( $query, $this->table_name, $package_type ) );
		if ( count( $rows ) > 64 ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$blocked = false;
		foreach ( $rows as $row ) {
			$request = DeploymentAttempt::from_database( $row )->get_request();
			$blocked = $blocked || null === $request->installed_identifier || $identifier === $request->installed_identifier;
			if ( $directory_scope && null !== $request->installed_identifier ) {
				// Native plugin recovery concerns the whole supplying directory, including nested siblings.
				// The nested-path prefix folds a whole identifier, the documented collision_key() exception.
				$target  = 'plugin' === $package_type ? explode( '/', $identifier )[0] : $identifier;
				$other   = 'plugin' === $package_type ? explode( '/', $request->installed_identifier )[0] : $request->installed_identifier;
				$blocked = $blocked || PackageDirectory::names_collide( $target, $other ) || str_starts_with( PackageDirectory::collision_key( $other ), PackageDirectory::collision_key( $target ) . '/' );
			}
		}
		return $blocked;
	}

	/**
	 * Validate, deduplicate, and deterministically order a manual or webhook admission target batch.
	 *
	 * @param list<array<string, mixed>> $targets
	 * @return array<string, array{operation: string, package_type: string, provider: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest}>
	 */
	private function normalize_batch_targets( array $targets, ?string $fixed_provider ): array {
		$normalized = array();
		foreach ( $targets as $target ) {
			$operation = null === $fixed_provider ? 'update' : ( $target['operation'] ?? null );
			$provider  = $fixed_provider ?? ( $target['provider'] ?? null );
			$request   = $target['request'] ?? null;
			if ( ! is_string( $operation )
				|| ! is_string( $provider )
				|| ! isset( $target['package_type'], $target['provider_repository_id'], $target['requested_ref'], $target['package_source'], $target['package_source_revision'] )
				|| ! is_string( $target['package_type'] )
				|| ! is_string( $target['provider_repository_id'] )
				|| ! is_string( $target['requested_ref'] )
				|| ! is_string( $target['package_source'] )
				|| ! is_int( $target['package_source_revision'] )
				|| ! $request instanceof DeploymentRequest
				|| ( null !== $fixed_provider && null !== $request->selected_commit ) ) {
				throw DeploymentStorageFailure::invalid_record();
			}
			if ( null !== $fixed_provider ) {
				$this->assert_operation( $operation );
			} else {
				$this->assert_provider( $provider );
			}
			$this->assert_package_type( $target['package_type'] );
			$this->assert_safe_text( $target['provider_repository_id'], 191 );
			$this->assert_safe_text( $target['requested_ref'], 255 );
			$this->assert_package_source( $target['package_source'], $target['package_source_revision'] );
			// Exact key; the active-attempt lock below decides case variants by the table collation.
			$key = $target['package_type'] . "\0" . $request->package_slug;
			if ( isset( $normalized[ $key ] ) ) {
				throw DeploymentStorageFailure::invalid_record();
			}
			$normalized[ $key ] = array(
				'operation'               => $operation,
				'package_type'            => $target['package_type'],
				'provider'                => $provider,
				'provider_repository_id'  => $target['provider_repository_id'],
				'requested_ref'           => $target['requested_ref'],
				'package_source'          => $target['package_source'],
				'package_source_revision' => $target['package_source_revision'],
				'request'                 => $request,
			);
		}
		uasort( $normalized, static fn ( array $a, array $b ): int => array( $a['package_type'], $a['request']->installed_identifier ) <=> array( $b['package_type'], $b['request']->installed_identifier ) );

		return $normalized;
	}

	/**
	 * @param array{latest: DeploymentAttempt|null, last_successful: DeploymentAttempt|null} $summary
	 */
	private static function accumulate_package_summary( array &$summary, DeploymentAttempt $attempt ): void {
		if ( null === $summary['latest']
			|| ( $attempt->requires_operator_resolution() && ! $summary['latest']->requires_operator_resolution() ) ) {
			$summary['latest'] = $attempt;
		}
		if ( null === $summary['last_successful'] && DeploymentState::SUCCEEDED === $attempt->get_state() ) {
			$summary['last_successful'] = $attempt;
		}
	}

	/** @return array<string, int|string|null> */
	private function row_data(
		string $source,
		string $operation,
		string $package_type,
		string $provider,
		string $provider_repository_id,
		DeploymentRequest $request,
		string $requested_ref,
		string $package_source,
		int $package_source_revision,
		?string $delivery_id,
		?string $delivery_digest
	): array {
		if ( null !== $request->expected_identifier && ( 'install' !== $operation || 'webhook' === $source || ( 'plugin' === $package_type ) !== str_contains( $request->expected_identifier, '/' ) ) ) {
			throw DeploymentStorageFailure::invalid_record();
		}
		if ( null !== $request->selected_commit && ( $requested_ref !== $request->selected_commit || 'webhook' === $source ) ) {
			throw DeploymentStorageFailure::invalid_record();
		}

		return array(
			'correlation_id'          => bin2hex( ( $this->random_bytes )( 16 ) ),
			'source'                  => $source,
			'operation'               => $operation,
			'package_type'            => $package_type,
			'package_slug'            => $request->package_slug,
			'package_source'          => $package_source,
			'package_source_revision' => $package_source_revision,
			'provider'                => $provider,
			'provider_repository_id'  => $provider_repository_id,
			'requested_ref'           => $requested_ref,
			'resolved_ref'            => null,
			'delivery_id'             => $delivery_id,
			'delivery_digest'         => $delivery_digest,
			'state'                   => DeploymentState::QUEUED->value,
			'mutation_started_at'     => null,
			'outcome_code'            => null,
			'request_json'            => $request->to_json(),
			'created_at'              => $this->session->time_string( $this->session->now() ),
			'finished_at'             => null,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
	}

	/** @param array<string, int|string|null> $data */
	private function insert_and_read( array $data ): DeploymentAttempt {
		return DeploymentAttempt::from_database( $this->session->insert_verified_row( $data ) );
	}

	private function insert_delivery_acknowledgement( string $provider, string $delivery_id, string $delivery_digest ): void {
		$created = $this->session->time_string( $this->session->now() );
		$data    = array( 'correlation_id' => bin2hex( ( $this->random_bytes )( 16 ) ) )
			+ $this->delivery_acknowledgement_fields( $provider, $delivery_id, $delivery_digest )
			+ array(
				'created_at'  => $created,
				'finished_at' => $created,
			);
		$this->session->insert_verified_row( $data );
	}

	/** @return array<string, int|string|null> */
	private function delivery_acknowledgement_fields( string $provider, string $delivery_id, string $delivery_digest ): array {
		return array(
			'source'                  => 'webhook',
			'operation'               => 'update',
			'package_type'            => self::DELIVERY_ACK_TYPE,
			'package_slug'            => 'delivery-' . substr( hash( 'sha256', $provider . "\0" . $delivery_id ), 0, 32 ),
			'package_source'          => 'branch',
			'package_source_revision' => 0,
			'provider'                => $provider,
			'provider_repository_id'  => self::DELIVERY_ACK_TYPE,
			'requested_ref'           => self::DELIVERY_ACK_TYPE,
			'resolved_ref'            => null,
			'delivery_id'             => $delivery_id,
			'delivery_digest'         => $delivery_digest,
			'state'                   => DeploymentState::SUCCEEDED->value,
			'mutation_started_at'     => null,
			'outcome_code'            => DeploymentOutcome::CODE_NO_CHANGE,
			'request_json'            => '{}',
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
	}

	private function prune_attempt_capacity( int $current_rows, int $incoming_rows ): void {
		$policy = ActivityStore::retention_policy( $this->configured_max_attempt_rows );
		$this->session->prune_attempt_capacity(
			$current_rows,
			$incoming_rows,
			$this->retention_configuration_status()['maximum_rows'],
			$policy['maximum_days'],
			self::MAX_WEBHOOK_TARGETS
		);
	}

	private function locked_attempt_row( int $id ): object {
		$rows = $this->session->read_rows( $this->session->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 2 FOR UPDATE', $this->table_name, $id ) );
		if ( count( $rows ) !== 1 ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		return $rows[0];
	}

	/** Lock management before attempt rows, closing capture-before-admission races. */
	private function lock_adoption( string $operation, string $type, string $provider, string $repository_id, DeploymentRequest $request, string $source, int $revision, bool $admitting = false ): void {
		if ( 'install' === $operation && ( null !== $request->adoption_token || null !== $request->installed_identifier ) ) {
			throw DeploymentStorageFailure::invalid_record();
		}
		if ( 'update' === $operation && ( null === $request->adoption_token || null === $request->installed_identifier
			|| ! AdoptionIdentity::matches( $request->adoption_token, $provider, $repository_id ) ) ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		if ( ! $this->adoption_matches( $operation, $type, $provider, $repository_id, $request, $source, $revision ) ) {
			if ( $admitting && 'install' === $operation ) {
				// An install fails here only when a managed row has its folder; admission names that cause, later re-checks stay generic.
				throw DeploymentStorageFailure::folder_managed();
			}
			if ( $admitting && 'update' === $operation ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
				throw new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, 'The managed package changed before the deployment was admitted.' );
			}
			throw DeploymentStorageFailure::inconsistent();
		}
	}

	/** A changed snapshot is ordinary absence of authority; failed SQL still throws. */
	private function adoption_matches( string $operation, string $type, string $provider, string $repository_id, DeploymentRequest $request, string $source, int $revision ): bool {
		if ( 'install' === $operation ) {
			if ( null !== $request->adoption_token || null !== $request->installed_identifier ) {
				return false;
			}
			$rows = $this->session->read_rows( $this->session->prepare( 'SELECT * FROM %i WHERE package_type = %d FOR UPDATE', ran_booster_table_name(), 'plugin' === $type ? 1 : 2 ) );
			foreach ( $rows as $row ) {
				if ( ! is_string( $row->package ?? null ) || PackageDirectory::names_collide( explode( '/', $row->package )[0], $request->package_slug ) ) {
					return false;
				}
			}
			return true; // Execution still checks physical destination absence under the updater lock.
		}
		if ( null === $request->adoption_token || null === $request->installed_identifier
			|| ! AdoptionIdentity::matches( $request->adoption_token, $provider, $repository_id ) ) {
			return false;
		}
		$rows = $this->session->read_rows(
			$this->session->prepare(
				'SELECT * FROM %i WHERE package_type = %d AND package = %s AND CAST(package AS BINARY) = CAST(%s AS BINARY) LIMIT 2 FOR UPDATE',
				ran_booster_table_name(),
				'plugin' === $type ? 1 : 2,
				$request->installed_identifier,
				$request->installed_identifier
			)
		);
		if ( count( $rows ) > 1 ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		return 1 === count( $rows )
			&& PackageSnapshotMatcher::matches_database_row( $rows[0], $provider, $repository_id, $request, $source, $revision );
	}

	private function active_package_attempt( string $package_type, string $package_slug ): ?DeploymentAttempt {
		foreach ( $this->lock_package_history( $package_type, $package_slug ) as $row ) {
			if ( self::row_blocks_manual_admission( $row ) ) {
				return DeploymentAttempt::from_database( $row );
			}
		}

		return null;
	}

	/**
	 * Read the immutable package key of an attempt before entering a locking transaction.
	 *
	 * @return array{package_type: string, package_slug: string}|null
	 */
	private function package_key_hint( int $attempt_id ): ?array {
		$rows = $this->session->read_rows(
			$this->session->prepare( 'SELECT package_type, package_slug FROM %i WHERE id = %d LIMIT 2', $this->table_name, $attempt_id )
		);
		if ( count( $rows ) > 1 ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		if ( array() === $rows ) {
			return null;
		}
		$package_type = $rows[0]->package_type ?? null;
		$package_slug = $rows[0]->package_slug ?? null;
		if ( ! is_string( $package_type ) || ! is_string( $package_slug ) ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		return array(
			'package_type' => $package_type,
			'package_slug' => $package_slug,
		);
	}

	/**
	 * Acquire exclusive locks across one package's history via package_history in ascending order.
	 *
	 * Intentionally omits any state predicate so MySQL 8.0/8.4 and MariaDB 10.11 never switch to the
	 * queue index and deadlock concurrent package-scoped transactions.
	 *
	 * @return list<object>
	 */
	private function lock_package_history( string $package_type, string $package_slug ): array {
		// Exception: package_slug = %s follows the table collation and keeps the package_history index for this FOR UPDATE lock.
		return $this->session->read_rows(
			$this->session->prepare(
				'SELECT * FROM %i WHERE package_type = %s AND package_slug = %s ORDER BY created_at ASC, id ASC FOR UPDATE',
				$this->table_name,
				$package_type,
				$package_slug
			)
		);
	}

	/**
	 * Locate and verify one locked attempt row inside its package-history lock slice.
	 *
	 * @param list<object>                                      $history
	 * @param array{package_type: string, package_slug: string} $expected_package
	 */
	private function require_locked_history_row(
		array $history,
		int $attempt_id,
		array $expected_package,
		?string $correlation_id = null
	): object {
		$matched = array();
		foreach ( $history as $row ) {
			if ( ! is_numeric( $row->id ?? null ) || (int) $row->id !== $attempt_id ) {
				continue;
			}
			if ( ( $row->package_type ?? null ) !== $expected_package['package_type']
				|| ( $row->package_slug ?? null ) !== $expected_package['package_slug'] ) {
				throw DeploymentStorageFailure::inconsistent();
			}
			if ( null !== $correlation_id
				&& ( ! is_string( $row->correlation_id ?? null ) || ! hash_equals( $correlation_id, $row->correlation_id ) ) ) {
				throw DeploymentStorageFailure::inconsistent();
			}
			$matched[] = $row;
		}
		if ( 1 !== count( $matched ) ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		return $matched[0];
	}

	private static function row_is_unresolved_needs_attention( object $row ): bool {
		return DeploymentState::NEEDS_ATTENTION->value === ( $row->state ?? null )
			&& ( null === ( $row->resolved_at ?? null ) || null === ( $row->resolved_by ?? null ) );
	}

	private static function row_within_webhook_cooldown( object $row, string $incoming_ref, string $now_utc, int $cooldown_seconds ): bool {
		if ( 'webhook' !== ( $row->source ?? null ) ) {
			return false;
		}
		$existing_ref = $row->requested_ref ?? null;
		if ( ! is_string( $existing_ref ) || '' === $existing_ref || ! hash_equals( strtolower( $existing_ref ), strtolower( $incoming_ref ) ) ) {
			return false;
		}
		$created_at = $row->created_at ?? null;
		if ( ! is_string( $created_at ) || 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $created_at ) ) {
			return false;
		}

		return WebhookStateStore::within_window( str_replace( ' ', 'T', $created_at ) . 'Z', $now_utc, $cooldown_seconds );
	}

	private static function row_blocks_claim( object $row ): bool {
		return DeploymentState::RUNNING->value === ( $row->state ?? null )
			|| self::row_is_unresolved_needs_attention( $row );
	}

	private static function row_blocks_manual_admission( object $row ): bool {
		return DeploymentState::QUEUED->value === ( $row->state ?? null )
			|| self::row_blocks_claim( $row );
	}

	/**
	 * Drain already-locked queued attempts from one package history slice to a stale-event failure.
	 *
	 * @param list<object> $history
	 * @return list<DeploymentAttempt>
	 */
	private function drain_queued_history_rows( array $history, int $exclude_attempt_id, string $finished_at ): array {
		$outcome = DeploymentOutcome::from_code( DeploymentOutcome::CODE_STALE_EVENT );
		$data    = array(
			'state'        => $outcome->get_state()->value,
			'outcome_code' => $outcome->get_code(),
			'finished_at'  => $finished_at,
		);
		$drained = array();
		foreach ( $history as $row ) {
			if ( DeploymentState::QUEUED->value !== ( $row->state ?? null ) ) {
				continue;
			}
			$queued = DeploymentAttempt::from_database( $row );
			if ( $queued->get_id() === $exclude_attempt_id ) {
				continue;
			}
			$failed = $this->session->update_state_and_read( $queued->get_id(), DeploymentState::QUEUED, $data );
			$this->activity_journal->record_outcome( $failed, $outcome );
			$drained[] = $failed;
		}

		return $drained;
	}

	/** @param list<DeploymentAttempt> $drained */
	private function log_drained_attempts( array $drained ): void {
		foreach ( $drained as $stale ) {
			BoosterLogger::log(
				'queued attempt drained (needs_attention)',
				$stale->log_context() + array(
					'transition'   => 'queued->failed',
					'outcome_code' => DeploymentOutcome::CODE_STALE_EVENT,
				)
			);
		}
	}

	private function positive_id( int $id ): int {
		if ( $id < 1 ) {
			throw DeploymentStorageFailure::invalid_record();
		}

		return $id;
	}

	private function history_limit( int $limit ): int {
		if ( $limit < 1 || $limit > self::MAX_HISTORY ) {
			throw DeploymentStorageFailure::invalid_record();
		}

		return $limit;
	}

	private function assert_operation( string $operation ): void {
		if ( ! in_array( $operation, array( 'install', 'update' ), true ) ) {
			throw DeploymentStorageFailure::invalid_record();
		}
	}

	private function assert_package_type( string $package_type ): void {
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true ) ) {
			throw DeploymentStorageFailure::invalid_record();
		}
	}

	private function assert_package_source( string $package_source, int $package_source_revision ): void {
		if ( 'branch' !== $package_source || $package_source_revision < 0 ) {
			throw DeploymentStorageFailure::invalid_record();
		}
	}

	private function assert_package_slug( string $package_slug ): void {
		if ( ! PackageDirectory::is_valid_name( $package_slug ) ) {
			throw DeploymentStorageFailure::invalid_record();
		}
	}

	private function assert_provider( string $provider ): void {
		if ( preg_match( '/^[a-z][a-z0-9-]{0,31}$/D', $provider ) !== 1 ) {
			throw DeploymentStorageFailure::invalid_record();
		}
	}

	private function assert_hex( string $value, int $length ): void {
		if ( preg_match( sprintf( '/^[a-f0-9]{%d}$/D', $length ), $value ) !== 1 ) {
			throw DeploymentStorageFailure::invalid_record();
		}
	}

	private function assert_safe_text( string $value, int $limit ): void {
		if ( '' === $value || strlen( $value ) > $limit || preg_match( '//u', $value ) !== 1
			|| preg_match( '/[[:cntrl:]]/', $value ) === 1
			|| CredentialShapedRef::matches( $value ) ) {
			throw DeploymentStorageFailure::invalid_record();
		}
	}
}
