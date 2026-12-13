<?php
/**
 * Deployment coordinator double recording manual retry calls for needs-attention contention tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentRequest;
use RAN\PackageOperation;

/** Bounded coordinator double that preserves the real package-operation boundary. */
final class DashboardNeedsAttentionCoordinator extends DeploymentCoordinator {
	public int $calls = 0;

	public function __construct( private DeploymentAttemptRepository $attempts ) {
	}

	public function execute_manual( PackageOperation $command ): array {
		++$this->calls;
		$request  = new DeploymentRequest(
			(string) $command->repository,
			$command->credential_id,
			$command->is_private,
			(string) $command->branch,
			(string) $command->package_slug,
			$command->subdirectory,
			$command->deployment_policy,
			7
		);
		$attempt  = $this->attempts->admit_and_claim_manual(
			$command->operation,
			$command->package_type,
			(string) $command->provider_code,
			(string) $command->provider_repository_id,
			$request,
			(string) $command->branch,
			'branch',
			1
		);
		$finished = $this->attempts->finish(
			$attempt->get_id(),
			DeploymentOutcome::from_code( DeploymentOutcome::CODE_PREFLIGHT_FAILED )
		);

		return array(
			'status'         => 'failed',
			'correlation_id' => $finished->get_correlation_id(),
			'outcome_code'   => (string) $finished->get_outcome()?->get_code(),
		);
	}
}
