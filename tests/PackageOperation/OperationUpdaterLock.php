<?php
/**
 * Shared updater lock test double for package operation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use RAN\WordPress\WordPressUpdaterLock;

final class OperationUpdaterLock extends WordPressUpdaterLock {
	public bool $available  = true;
	public bool $releasable = true;
	public ?string $token   = null;
	/** @var list<string> */
	public array $events = array();

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		$this->events[] = 'acquire';
		if ( ! $this->available ) {
			throw new \RuntimeException( 'Fixture lock unavailable.' );
		}

		$this->token = 'fixture-lock';
		return $this->token;
	}

	public function current_token(): ?string {
		return $this->token;
	}

	public function try_acquire_without_reclaim( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): ?string {
		unset( $owner_operation );
		$this->events[] = 'acquire';
		if ( ! $this->available ) {
			return null;
		}

		$this->token = 'fixture-lock';
		return $this->token;
	}

	public function release( string $token ): bool {
		$this->events[] = 'release:' . $token;
		return $this->releasable;
	}
}
