<?php
/**
 * Deployment coordinator test double for package operation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use RAN\Deployment\DeploymentCoordinator;
use RAN\PackageOperation;

final class OperationCoordinator extends DeploymentCoordinator {
	public int $calls                      = 0;
	public ?\Throwable $failure            = null;
	public ?PackageOperation $last_command = null;
	/** @var array{status: 'failed'|'succeeded', correlation_id: string, outcome_code: string} */
	public array $result      = array(
		'status'         => 'succeeded',
		'correlation_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
		'outcome_code'   => 'deployed',
	);
	public ?string $connected = null;

	public function __construct() {}

	public function execute_connect( PackageOperation $command, string $identifier, \Closure $ready ): array {
		unset( $ready );
		$this->connected = $identifier;
		return $this->execute_manual( $command );
	}

	public function execute_manual( PackageOperation $command ): array {
		++$this->calls;
		$this->last_command = $command;
		if ( null !== $this->failure ) {
			throw $this->failure;
		}
		return $this->result;
	}
}
