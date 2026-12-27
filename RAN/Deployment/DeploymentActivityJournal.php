<?php
/**
 * Activity synchronization, JSON fact projection, and debounced webhook observation logging for deployments.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use DateTimeInterface;
use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use Throwable;

/**
 * Projects deployment attempt lifecycle transitions and webhook observations into Booster Activity.
 *
 * @internal Deployment persistence collaborator owned by Core.
 */
final readonly class DeploymentActivityJournal {

	public function __construct( private ?ActivityStore $activity = null ) {}

	public function settle_transaction( bool $committed ): void {
		$this->activity?->settle_transaction( $committed );
	}

	/** Best effort: records that a signed push matched no managed package. The delivery is already admitted. */
	public function record_unmatched_push( string $provider, string $repository, string $repository_id, string $reason ): void {
		if ( in_array( $reason, DeploymentCoordinator::UNMATCHED_REASONS, true ) ) {
			$this->record_webhook_activity( $provider, new ActivityRequest( 'webhook.push' ), 'repository', $repository, $repository_id . "\0" . $reason, 'skipped', 'webhook.unmatched.' . $reason );
		}
	}

	/** Best effort: records a refused delivery the operator can fix. Its subject is the provider, never a repository named by an unauthenticated payload. */
	public function record_rejected_delivery( string $provider, string $reason ): void {
		if ( in_array( $reason, DeploymentCoordinator::REJECTED_DELIVERY_REASONS, true ) ) {
			$this->record_webhook_activity( $provider, new ActivityRequest( 'webhook.delivery' ), 'provider', $provider, $provider . "\0" . $reason, 'rejected', 'webhook.rejected.' . $reason );
		}
	}

	/**
	 * Best effort: records that a signed push for one Automatic package was held while an earlier deployment needs review.
	 *
	 * @param array{operation: string, package_type: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest} $target
	 */
	public function record_held_push( string $provider, array $target ): void {
		if ( null === $this->activity ) {
			return;
		}
		$request = $target['request'];
		$subject = $request->installed_identifier ?? $request->package_slug;
		$repo    = new RepositoryReference(
			$request->repository,
			$target['provider_repository_id'],
			$request->is_private,
			$request->credential_id
		);
		$this->record_webhook_activity(
			$provider,
			new ActivityRequest( 'webhook.push', $repo, $target['package_type'], $subject ),
			$target['package_type'],
			$subject,
			$target['provider_repository_id'] . "\0" . $target['package_type'] . "\0" . $subject . "\0needs_attention",
			'skipped',
			'webhook.skipped.needs_attention',
			$request->adoption_token
		);
	}

	public function record_start( DeploymentAttempt $attempt, string $stage ): void {
		if ( null === $this->activity ) {
			return;
		}
		$data    = $attempt->safe_data();
		$request = $attempt->get_request();
		$repo    = new RepositoryReference( $request->repository, $data['provider_repository_id'], $request->is_private, $request->credential_id );
		$target  = $request->installed_identifier ?? $request->package_slug;
		$capture = array(
			'subject_type'     => $data['package_type'],
			'subject_identity' => $target,
			'adoption_token'   => $request->adoption_token,
			'context'          => '',
			'purpose'          => null,
			'provenance'       => 'core',
			'actor'            => $request->initiating_user_id ?? 0,
		);
		$id      = $this->activity->begin( $data['provider'], new ActivityRequest( $data['operation'], $repo, $data['package_type'], $target ), $capture, $data['correlation_id'] );
		if ( null === $id || ! $this->activity->progress_by_correlation( $data['correlation_id'], $stage, '', $this->activity_facts( $attempt ) ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
	}

	/**
	 * Closed failure facts persisted alongside one failed or needs_attention deployment.
	 * Secondary branch failure detail is persisted only when admitted by BoosterLogger::screened_branch_detail().
	 *
	 * @return array<string, int|string>
	 */
	public function terminal_failure_facts(
		DeploymentOutcome $outcome,
		DateTimeInterface $finished_at,
		bool $working_copy,
		?FailureReason $failure_reason,
		?string $replaced_outcome = null,
		#[\SensitiveParameter] ?string $failure_detail = null
	): array {
		if ( DeploymentState::SUCCEEDED === $outcome->get_state() ) {
			return array();
		}
		$facts = array();
		if ( $working_copy ) {
			$facts['branch_refusal'] = 'target_is_working_copy';
		}
		if ( DeploymentState::FAILED === $outcome->get_state() ) {
			$provider_failure = $outcome->get_provider_failure();
			if ( null !== $provider_failure?->source_code ) {
				$facts['source_code'] = $provider_failure->source_code;
			}
			if ( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED === $outcome->get_code() ) {
				$retry_at = $provider_failure?->rate_limit( '', $finished_at->getTimestamp() )['retry_at'] ?? null;
				if ( is_int( $retry_at ) && $retry_at > 0 ) {
					$facts['retry_at'] = $retry_at;
				}
			}
		}
		if ( null !== $failure_reason ) {
			$facts['branch_reason'] = $failure_reason->value;
		}
		$branch_detail = BoosterLogger::screened_branch_detail( $failure_detail );
		if ( null !== $branch_detail ) {
			$facts['branch_detail'] = $branch_detail;
		}
		if ( null !== $replaced_outcome && $replaced_outcome !== $outcome->get_code() && DeploymentOutcome::is_valid_code( $replaced_outcome ) ) {
			$facts['replaced_outcome'] = $replaced_outcome;
		}

		return $facts;
	}

	/** @param array<string, scalar|null> $extra_facts */
	public function record_progress( DeploymentAttempt $attempt, string $stage, bool $runner_throw = false, array $extra_facts = array() ): void {
		if ( null !== $this->activity
			&& ! $this->activity->progress_by_correlation( $attempt->get_correlation_id(), $stage, '', $this->activity_facts( $attempt, $runner_throw ) + $extra_facts ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
	}

	/** @param array<string, scalar|null> $extra_facts */
	public function record_outcome( DeploymentAttempt $attempt, DeploymentOutcome $outcome, bool $runner_throw = false, array $extra_facts = array() ): void {
		if ( null === $this->activity ) {
			return;
		}
		if ( DeploymentState::NEEDS_ATTENTION === $outcome->get_state() ) {
			$this->record_progress( $attempt, 'deployment.needs_attention', $runner_throw, $extra_facts );
			return;
		}
		$status = DeploymentState::SUCCEEDED === $outcome->get_state() ? 'succeeded' : 'failed';
		if ( ! $this->activity->complete_by_correlation( $attempt->get_correlation_id(), $status, $outcome->get_code(), $outcome->get_code(), facts: $this->activity_facts( $attempt, $runner_throw ) + $extra_facts ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
	}

	private function record_webhook_activity(
		string $provider,
		ActivityRequest $request,
		string $subject_type,
		string $subject,
		string $key,
		string $status,
		string $code,
		?string $adoption_token = null
	): void {
		if ( null === $this->activity ) {
			return;
		}
		try {
			$capture = array(
				'subject_type'     => $subject_type,
				'subject_identity' => $subject,
				'adoption_token'   => $adoption_token,
				// The debounce: with the clock hour in the context, the first observation per key and hour starts a
				// new context and is kept; has_recent_outcome() avoids SQL writes on repeats and discard_repeated_skip()
				// drops any concurrent race repeat inside the same hour.
				'context'          => hash( 'sha256', $key . "\0" . gmdate( 'YmdH' ) ),
				'purpose'          => null,
				'provenance'       => 'core',
			);
			if ( $this->activity->has_recent_outcome( $capture, $code, $status ) ) {
				return;
			}
			$id = $this->activity->begin( $provider, $request, $capture );
			if ( null !== $id && ! $this->activity->discard_repeated_skip( $id, $code, $status ) ) {
				$this->activity->complete( $id, $status, $code );
			}
		} catch ( Throwable ) {
			BoosterLogger::log( 'A webhook observation could not be recorded in Activity.', array( 'reason' => $code ) );
		}
	}

	/** @return array{deployment_attempt_id:int, deployment_package_slug:string, deployment_source:'manual'|'webhook', deployment_state:string, deployment_requested_ref:string, deployment_resolved_ref:?string, deployment_mutation_started_at:?string, deployment_finished_at:?string, deployment_outcome:?string, deployment_resolved_at:?string, deployment_resolved_by:?int, deployment_settled_by?:'runner_throw'} */
	private function activity_facts( DeploymentAttempt $attempt, bool $runner_throw = false ): array {
		$data  = $attempt->safe_data();
		$facts = array(
			'deployment_attempt_id'          => $data['id'],
			'deployment_package_slug'        => $data['package_slug'],
			'deployment_source'              => $data['source'],
			'deployment_state'               => $data['state'],
			'deployment_requested_ref'       => $data['requested_ref'],
			'deployment_resolved_ref'        => $data['resolved_ref'],
			'deployment_mutation_started_at' => $data['mutation_started_at'],
			'deployment_finished_at'         => $data['finished_at'],
			'deployment_outcome'             => $data['outcome_code'],
			'deployment_resolved_at'         => $data['resolved_at'],
			'deployment_resolved_by'         => $data['resolved_by'],
		);
		if ( $runner_throw ) {
			$facts['deployment_settled_by'] = 'runner_throw';
		}

		return $facts;
	}
}
