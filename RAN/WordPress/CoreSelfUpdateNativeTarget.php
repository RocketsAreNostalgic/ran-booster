<?php

declare(strict_types=1);

namespace RAN\WordPress;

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
			return false;
		}

		try {
			return true === $this->updater->register();
		} catch ( Throwable ) {
			return false;
		}
	}

	public function status(): RepositoryReleaseNativeTargetStatus {
		if ( ! is_callable( array( $this->updater, 'status' ) ) ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_unavailable' );
		}

		try {
			return RepositoryReleaseNativeTargetStatus::from_broker_status(
				$this->updater->status(),
				unavailable_failure_code: 'github_updater_status_unavailable',
				inactive_failure_prefix: 'github_updater_'
			);
		} catch ( Throwable ) {
			return new RepositoryReleaseNativeTargetStatus( false, failure_code: 'github_updater_status_unavailable' );
		}
	}

	public function refresh(): bool {
		if ( ! is_callable( array( $this->updater, 'refresh' ) ) ) {
			return false;
		}

		try {
			return true === $this->updater->refresh();
		} catch ( Throwable ) {
			return false;
		}
	}
}
