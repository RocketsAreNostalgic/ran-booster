<?php
/**
 * Controllable WordPressUpdaterLock test double for lock acquisition, reclamation, and release failure tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

final class ProspectiveUpdaterLock extends WordPressUpdaterLock {

	public int $acquire_calls         = 0;
	public int $reclaim_calls         = 0;
	public int $release_calls         = 0;
	public int $token_reads           = 0;
	public bool $release_result       = true;
	public bool $lock_held            = false;
	public bool $expired_lock_held    = false;
	public bool $strict_release_token = false;
	public ?string $active_token      = null;
	public bool $throw_on_acquire     = false;
	public bool $throw_on_release     = false;
	public ?\Closure $on_acquire      = null;

	public function current_token(): ?string {
		++$this->token_reads;
		if ( null !== $this->active_token ) {
			return $this->active_token;
		}

		return ! $this->lock_held && ! $this->expired_lock_held && $this->acquire_calls > $this->release_calls ? '1700000004' : null;
	}

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		++$this->acquire_calls;
		if ( $this->throw_on_acquire || $this->lock_held ) {
			throw new RuntimeException( 'The test lock could not be acquired.' );
		}
		if ( $this->expired_lock_held ) {
			$this->expired_lock_held = false;
			++$this->reclaim_calls;
		}
		$this->active_token = '1700000004';
		if ( null !== $this->on_acquire ) {
			( $this->on_acquire )();
		}

		return '1700000004';
	}

	public function release( string $token ): bool {
		++$this->release_calls;
		if ( $this->throw_on_release ) {
			throw new RuntimeException( 'The test lock could not be released.' );
		}
		if ( $this->strict_release_token && $this->active_token !== $token ) {
			return false;
		}
		if ( $this->active_token === $token ) {
			$this->active_token = null;
		}

		return $this->release_result;
	}
}
