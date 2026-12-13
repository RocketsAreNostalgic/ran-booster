<?php
/**
 * In-memory RepositoryReleaseArtifact test double tracking discard and custody handoff calls.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RAN\Tests\Support\TestReleaseArtifactCustody;
use RuntimeException;
use Throwable;

final class ProspectiveRepositoryReleaseArtifact implements RepositoryReleaseArtifact {
	public ?string $identifier_override = null;
	public int $handoff_calls           = 0;
	public int $discard_calls           = 0;
	public bool $discard_result         = true;
	public ?Throwable $handoff_failure  = null;
	public ?\Closure $on_handoff        = null;
	private bool $handed_off            = false;
	private bool $discarded             = false;

	public function __construct(
		private string $path,
		private string $release_version,
		private string $commit,
		private string $root,
		private string $metadata_file
	) {
	}

	public function discard(): bool {
		++$this->discard_calls;
		if ( $this->handed_off || $this->discarded ) {
			return true;
		}
		if ( ! $this->discard_result ) {
			return false;
		}
		if ( file_exists( $this->path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
			$this->discarded = unlink( $this->path );
		} else {
			$this->discarded = true;
		}

		return $this->discarded;
	}

	public function handoff_to_core(): RepositoryReleaseArtifactCustody {
		if ( $this->handed_off || $this->discarded ) {
			throw new RuntimeException( 'The release artifact is unavailable.' );
		}
		++$this->handoff_calls;
		if ( null !== $this->on_handoff ) {
			( $this->on_handoff )();
		}
		if ( null !== $this->handoff_failure ) {
			throw $this->handoff_failure;
		}
		$custody          = TestReleaseArtifactCustody::from_path( $this->path, $this->commit, $this->release_version );
		$this->handed_off = true;

		return $custody;
	}

	public function version(): string {
		return $this->release_version;
	}

	public function provider_commit_id(): string {
		return $this->commit;
	}

	public function package_root(): string {
		return $this->root;
	}

	public function main_file(): string {
		return $this->metadata_file;
	}

	public function identifier( string $package_type ): string {
		if ( null !== $this->identifier_override ) {
			return $this->identifier_override;
		}
		return match ( $package_type ) {
			'plugin' => $this->root . '/' . $this->metadata_file,
			'theme' => $this->root,
			default => throw new RuntimeException( 'The package type is invalid.' ),
		};
	}
}
