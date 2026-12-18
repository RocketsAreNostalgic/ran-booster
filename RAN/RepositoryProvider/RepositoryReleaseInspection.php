<?php
/**
 * Path-free evidence value object returned after inspecting one exact release archive.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RAN\UpdaterSupport\V1\PackageDirectory;
use InvalidArgumentException;

/**
 * Core-owned path-free evidence from inspection of one exact release archive.
 *
 * @internal Core release projection value; not part of the Provider API 17 surface.
 */
final readonly class RepositoryReleaseInspection {
	/** @throws InvalidArgumentException When any release, package, or artifact field violates contract bounds. */
	public function __construct(
		public string $provider_release_id,
		public string $tag,
		public string $version,
		public ?string $provider_commit_id,
		public string $package_root,
		public string $main_file,
		public string $fingerprint,
		public string $artifact_identity = '',
		public string $artifact_sha256 = '',
		public ?bool $publication_immutable = null,
		public ?bool $provenance_verified = null
	) {
		if ( ! $this->bounded_opaque_value( $provider_release_id, 191 )
			|| ! $this->bounded_opaque_value( $tag, 100 )
			|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $version )
			|| ( null !== $provider_commit_id && ! $this->bounded_opaque_value( $provider_commit_id, 191 ) )
			|| ! PackageDirectory::is_valid_name( $package_root )
			|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\.(?:php|css)\z/D', $main_file )
			|| 1 !== preg_match( '/\Av2:[a-f0-9]{64}\z/D', $fingerprint )
			|| ( '' !== $artifact_identity && ( '' === trim( $artifact_identity ) || ! $this->bounded_opaque_value( $artifact_identity, 191 ) ) )
			|| ( '' !== $artifact_sha256 && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $artifact_sha256 ) ) ) {
			throw new InvalidArgumentException( 'The repository release inspection is invalid.' );
		}
	}

	private function bounded_opaque_value( string $value, int $maximum_bytes ): bool {
		return '' !== $value
			&& strlen( $value ) <= $maximum_bytes
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $value );
	}
}
