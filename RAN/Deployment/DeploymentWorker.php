<?php

declare(strict_types=1);

namespace RAN\Deployment;

use RAN\Activity\ActivityStore;
use RAN\Logging\BoosterLogger;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\Runtime\RuntimeSupport;
use Throwable;

/** Claims and processes at most one queued deployment per real WP-Cron run. */
final readonly class DeploymentWorker {

	public function __construct(
		private DeploymentAttemptRepository $attempts,
		private DeploymentCoordinator $coordinator,
		private WordPressWorkerWakeup $wakeup
	) {
	}

	/** @return array{status: 'empty'|'processed'|'contended'|'unavailable', runner_status: string, correlation_id?: string} */
	public function run_once(): array {
		// The next worker wakeup comes before any ran_booster_activity_recorded listener.
		return ActivityStore::announce_after( fn (): array => $this->run() );
	}

	/** @return array{status: 'empty'|'processed'|'contended'|'unavailable', runner_status: string, correlation_id?: string} */
	private function run(): array {
		if ( ! RuntimeSupport::current()->allows_managed_operations()
			|| WpPusherCoexistencePolicy::conflict_active()
			|| ! wp_doing_cron() ) {
			return array(
				'status'        => 'unavailable',
				'runner_status' => 'not_required',
			);
		}

		try {
			$attempt = $this->attempts->claim_next();
			if ( null === $attempt ) {
				return array(
					'status'        => 'empty',
					'runner_status' => 'not_required',
				);
			}
			$this->coordinator->execute_claimed( $attempt );

			return array(
				'status'         => 'processed',
				'runner_status'  => $this->wakeup->request(),
				'correlation_id' => $attempt->get_correlation_id(),
			);
		} catch ( DeploymentStorageFailure $failure ) {
			BoosterLogger::log_exception( 'deployment worker storage failure', $failure, array( 'step' => 'deployment_worker' ) );
			$reference = $failure->get_active_correlation_id();
			$result    = array(
				'status'        => null === $reference ? 'unavailable' : 'contended',
				'runner_status' => 'not_required',
			);
			if ( null !== $reference ) {
				$result['correlation_id'] = $reference;
			}

			return $result;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'deployment worker failed', $failure, array( 'step' => 'deployment_worker' ) );

			return array(
				'status'        => 'unavailable',
				'runner_status' => 'not_required',
			);
		}
	}
}
