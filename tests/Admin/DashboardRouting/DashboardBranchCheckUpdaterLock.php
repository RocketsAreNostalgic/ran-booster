<?php
/**
 * Updater lock double recording acquisition and release order during dashboard branch checks.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\WordPress\WordPressUpdaterLock;

final class DashboardBranchCheckUpdaterLock extends WordPressUpdaterLock {
	public bool $release_fails = false;
	public bool $acquire_fails = false;

	/** @var list<string> */
	public array $events               = array();
	private bool $held                 = false;
	private bool $provider_access_held = false;

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		if ( $this->acquire_fails ) {
			throw new \RuntimeException( 'The package operation lock is busy.' );
		}
		$this->events[] = 'acquire';
		$this->held     = true;

		return 'branch-check-lock';
	}

	public function release( string $token ): bool {
		$this->events[] = 'release:' . $token;
		$this->held     = false;

		return ! $this->release_fails && 'branch-check-lock' === $token;
	}

	public function record_provider_access(): void {
		$this->provider_access_held = $this->held;
	}

	public function was_held_during( string $event ): bool {
		return 'provider_access' === $event && $this->provider_access_held;
	}
}
