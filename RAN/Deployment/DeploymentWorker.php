<?php
/**
 * Bounded-budget WP-Cron worker draining queued branch deployments sequentially.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use Closure;
use RAN\Activity\ActivityStore;
use RAN\Logging\BoosterLogger;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\Runtime\RuntimeSupport;
use Throwable;

/** Drains queued deployments within a bounded elapsed-time budget per real WP-Cron run. */
final readonly class DeploymentWorker {

	private const float DEFAULT_TIME_BUDGET_SECONDS = 15.0;

	/** @var Closure(): float */
	private Closure $clock;

	/**
	 * @param (callable(): float)|null $clock Optional monotonic clock in seconds for deterministic tests.
	 */
	public function __construct(
		private DeploymentAttemptRepository $attempts,
		private DeploymentCoordinator $coordinator,
		private WordPressWorkerWakeup $wakeup,
		?callable $clock = null,
		private float $time_budget_seconds = self::DEFAULT_TIME_BUDGET_SECONDS
	) {
		$this->clock = null === $clock
			? static fn (): float => hrtime( true ) / 1_000_000_000.0
			: Closure::fromCallable( $clock );
	}

	/** @return array{status: 'empty'|'processed'|'contended'|'unavailable', runner_status: string, correlation_id?: string} */
	public function run_once(): array {
		// Hold activity announcements until the drain pass and any next-worker wakeup have finished.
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
		DeploymentCoordinator::record_worker_wakeup();

		try {
			$started_at     = ( $this->clock )();
			$correlation_id = null;
			$budget_reached = false;

			while ( true ) {
				if ( null !== $correlation_id && ( ( $this->clock )() - $started_at ) >= $this->time_budget_seconds ) {
					$budget_reached = true;
					break;
				}
				$attempt = $this->attempts->claim_next();
				if ( null === $attempt ) {
					break;
				}
				$this->coordinator->execute_claimed( $attempt );
				$correlation_id = $attempt->get_correlation_id();
			}

			if ( null === $correlation_id ) {
				return array(
					'status'        => 'empty',
					'runner_status' => 'not_required',
				);
			}

			return array(
				'status'         => 'processed',
				'runner_status'  => $budget_reached ? $this->wakeup->request() : 'not_required',
				'correlation_id' => $correlation_id,
			);
		} catch ( DeploymentStorageFailure $failure ) {
			BoosterLogger::log_exception(
				'deployment worker storage failure',
				$failure,
				array(
					'step'           => 'deployment_worker',
					'peak_memory_mb' => round( memory_get_peak_usage( true ) / 1048576, 1 ),
				)
			);
			$reference = $failure->get_active_correlation_id();
			$result    = array(
				'status'        => null === $reference ? 'unavailable' : 'contended',
				'runner_status' => null === $reference ? 'not_required' : $this->wakeup->request(),
			);
			if ( null !== $reference ) {
				$result['correlation_id'] = $reference;
			}

			return $result;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'deployment worker failed',
				$failure,
				array(
					'step'           => 'deployment_worker',
					'peak_memory_mb' => round( memory_get_peak_usage( true ) / 1048576, 1 ),
				)
			);

			return array(
				'status'        => 'unavailable',
				'runner_status' => 'not_required',
			);
		}
	}
}
