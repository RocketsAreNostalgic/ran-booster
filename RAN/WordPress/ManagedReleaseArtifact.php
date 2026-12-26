<?php
/**
 * Core-owned release artifact custody wrapper retained until Core claims or discards it.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\WordPress;

use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RuntimeException;
use Throwable;

/**
 * Provider-neutral custody wrapper around one verified `rocketsarenostalgic/wp-release-updater` artifact handle.
 *
 * @internal Core release custody collaborator.
 */
final class ManagedReleaseArtifact implements RepositoryReleaseArtifact, RepositoryReleaseArtifactCustody {

	private bool $handed_off      = false;
	private ?bool $discard_result = null;

	public function __construct(
		private object $artifact,
		private string $version,
		private string $resolved_ref,
		private string $package_root,
		private string $main_file,
		private int $artifact_size,
		int $maximum_artifact_bytes,
		private string $artifact_sha256
	) {
		if ( 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $version )
			|| ! self::bounded_opaque_value( $resolved_ref, 191 )
			|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,190}\z/D', $package_root )
			|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,190}\z/D', $main_file )
			|| $artifact_size < 1 || $maximum_artifact_bytes < $artifact_size
			|| 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $artifact_sha256 )
			|| ! method_exists( $artifact, 'inspect' ) || ! method_exists( $artifact, 'discard' ) ) {
			throw new RuntimeException( 'The managed release artifact is invalid.' );
		}
	}

	public function __destruct() {
		if ( null === $this->discard_result ) {
			try {
				$this->discard();
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The synchronous caller owns the reportable cleanup postcondition.
			} catch ( Throwable ) {
				// The synchronous caller owns the reportable cleanup postcondition.
			}
		}
	}

	public function discard(): bool {
		if ( null !== $this->discard_result ) {
			return $this->discard_result;
		}
		try {
			if ( ! is_callable( array( $this->artifact, 'discard' ) ) ) {
				throw new RuntimeException( 'The public release artifact cannot be discarded.' );
			}
			$discarded            = true === $this->artifact->discard();
			$this->discard_result = $discarded;

			return $discarded;
		} catch ( Throwable $failure ) {
			if ( $this->handed_off ) {
				$this->discard_result = false;
			}
			throw $failure;
		}
	}

	public function handoff_to_core(): RepositoryReleaseArtifactCustody {
		if ( $this->handed_off || null !== $this->discard_result ) {
			throw new RuntimeException( 'The managed release artifact is unavailable.' );
		}

		$this->handed_off = true;

		return $this;
	}

	/** @param callable(string): mixed $inspection */
	public function inspect( callable $inspection ): mixed {
		if ( ! $this->handed_off || null !== $this->discard_result ) {
			throw new RuntimeException( 'The managed release artifact is unavailable.' );
		}
		if ( ! is_callable( array( $this->artifact, 'inspect' ) ) ) {
			throw new RuntimeException( 'The public release artifact cannot be inspected.' );
		}

		return $this->artifact->inspect( $inspection );
	}

	public function resolved_ref(): string {
		return $this->resolved_ref;
	}

	public function size(): int {
		return $this->artifact_size;
	}

	public function sha256(): string {
		return $this->artifact_sha256;
	}

	public function version(): string {
		return $this->version;
	}

	public function package_root(): string {
		return $this->package_root;
	}

	public function main_file(): string {
		return $this->main_file;
	}

	public function identifier( string $package_type ): string {
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true ) ) {
			throw new RuntimeException( 'The managed release artifact package type is invalid.' );
		}

		return 'plugin' === $package_type
			? $this->package_root . '/' . $this->main_file
			: $this->package_root;
	}

	private static function bounded_opaque_value( string $value, int $maximum_bytes ): bool {
		return '' !== $value
			&& strlen( $value ) <= $maximum_bytes
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $value );
	}
}
