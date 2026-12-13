<?php
/**
 * Minimal provider-owned RepositoryReleaseArtifactCustody test double for Provider API 16 handoff tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RuntimeException;

/**
 * Provider-owned custody double matching Provider API 16 without importing Core's PreparedArtifact.
 */
final class TestReleaseArtifactCustody implements RepositoryReleaseArtifactCustody {

	private bool $discarded = false;

	public function __construct(
		private readonly string $path,
		private readonly string $resolved_ref,
		private readonly string $version,
		private readonly int $size,
		private readonly string $sha256
	) {
	}

	public static function from_path( string $path, string $resolved_ref, string $version ): self {
		clearstatcache( true, $path );
		if ( ! is_file( $path ) || is_link( $path ) ) {
			throw new RuntimeException( 'The test release artifact could not be prepared.' );
		}
		$size = filesize( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_hash_file -- Test-only immutable artifact evidence.
		$sha256 = hash_file( 'sha256', $path );
		if ( false === $size || ! is_string( $sha256 ) ) {
			throw new RuntimeException( 'The test release artifact could not be prepared.' );
		}

		return new self( $path, $resolved_ref, $version, $size, $sha256 );
	}

	/** @param callable(string): mixed $inspection */
	public function inspect( callable $inspection ): mixed {
		if ( $this->discarded || ! is_file( $this->path ) ) {
			throw new RuntimeException( 'The test release artifact is unavailable.' );
		}

		return $inspection( $this->path );
	}

	public function discard(): bool {
		if ( $this->discarded ) {
			return true;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
		$this->discarded = ! file_exists( $this->path ) || unlink( $this->path );

		return $this->discarded;
	}

	public function resolved_ref(): string {
		return $this->resolved_ref;
	}

	public function version(): string {
		return $this->version;
	}

	public function size(): int {
		return $this->size;
	}

	public function sha256(): string {
		return $this->sha256;
	}
}
