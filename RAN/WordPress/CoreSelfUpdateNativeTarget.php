<?php
/**
 * Adapter around Booster Core's own native self-update target handle.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\WordPress;

use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use Throwable;

/** Adapts Booster's own selected updater handle without routing through a repository provider. */
final class CoreSelfUpdateNativeTarget implements RepositoryReleaseNativeTarget {
	public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
		return false;
	}

	public function __construct( private readonly object $updater ) {
	}

	public function register(): bool {
		if ( ! is_callable( array( $this->updater, 'register' ) ) ) {
			$this->log_outcome( 'Core self-update target registration unavailable.', 'register', 'unavailable' );
			return false;
		}

		try {
			$registered = true === $this->updater->register();
			if ( ! $registered ) {
				$this->log_outcome( 'Core self-update target registration did not complete.', 'register', 'not_registered' );
			}
			return $registered;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Core self-update target registration failed.',
				$failure,
				array(
					'operation' => 'register',
					'step'      => 'core_self_update_target',
				)
			);
			return false;
		}
	}

	public function status(): RepositoryReleaseNativeTargetStatus {
		if ( ! is_callable( array( $this->updater, 'status' ) ) ) {
			$this->log_outcome( 'Core self-update target status unavailable.', 'status', 'github_updater_status_unavailable' );
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_unavailable' );
		}

		try {
			return RepositoryReleaseNativeTargetStatus::from_broker_status( $this->updater->status() );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Core self-update target status read failed.',
				$failure,
				array(
					'operation' => 'status',
					'step'      => 'core_self_update_target',
				)
			);
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_unavailable' );
		}
	}

	public function refresh(): bool {
		if ( ! is_callable( array( $this->updater, 'refresh' ) ) ) {
			$this->log_outcome( 'Core self-update target refresh unavailable.', 'refresh', 'unavailable' );
			return false;
		}

		try {
			$refreshed = true === $this->updater->refresh();
			$this->log_outcome( 'Core self-update target refresh finished.', 'refresh', $refreshed ? 'refreshed' : 'not_refreshed' );
			return $refreshed;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Core self-update target refresh failed.',
				$failure,
				array(
					'operation' => 'refresh',
					'step'      => 'core_self_update_target',
				)
			);
			return false;
		}
	}

	private function log_outcome( string $message, string $operation, string $outcome_code ): void {
		BoosterLogger::log(
			$message,
			array(
				'operation'    => $operation,
				'step'         => 'core_self_update_target',
				'outcome_code' => $outcome_code,
			)
		);
	}
}
