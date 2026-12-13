<?php
/**
 * Shared WordPress updater lock spy for managed release runtime tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use RAN\WordPress\WordPressUpdaterLock;

final class RuntimeUpdaterLock extends WordPressUpdaterLock {

	public int $acquires          = 0;
	public int $token_reads       = 0;
	public bool $acquire_fails    = false;
	public bool $try_acquire_busy = false;
	public bool $release_succeeds = true;
	public ?\Closure $on_release  = null;

	/** @var list<string> */
	public array $releases = array();

	public ?string $token = '1700000001';

	public function is_occupied( bool $include_expired = true ): bool {
		unset( $include_expired );
		return $this->try_acquire_busy;
	}

	public function current_token(): ?string {
		++$this->token_reads;

		return $this->token;
	}

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		++$this->acquires;
		if ( $this->acquire_fails || $this->try_acquire_busy ) {
			throw new \RuntimeException( 'busy' );
		}

		$this->token = '1700000002';
		return '1700000002';
	}

	public function try_acquire_without_reclaim( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): ?string {
		if ( $this->try_acquire_busy ) {
			return null;
		}

		return $this->acquire( $owner_operation );
	}

	public function release( string $token ): bool {
		if ( null !== $this->on_release ) {
			( $this->on_release )( $token );
		}
		$this->releases[] = $token;

		return $this->release_succeeds;
	}
}
