<?php
/**
 * Stateless Core reader for prospective release candidate listings.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Internal\ReleaseManagement;

use RAN\Internal\AnonymousLookupCooldown;
use InvalidArgumentException;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Deployment\DeploymentPolicy;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseCandidateListing;
use RAN\RepositoryProvider\RepositoryReleaseInspector;
use RAN\RepositoryProvider\RepositoryReleaseMetadata;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargets;
use RAN\Runtime\RuntimeSupport;
use RAN\Runtime\UnsupportedRuntimeException;
use Throwable;

/**
 * @internal Stateless Core reader for one prospective candidate request.
 *
 * @phpstan-import-type DecodedRepositoryRequest from PackageRepositoryRequestResolver
 */
final class ProspectiveReleaseCandidateReader {
	public function __construct(
		private readonly PackageRepositoryRequestResolver $repositories,
		private readonly ProviderRegistry $providers
	) {
	}

	/** @param array<string, mixed> $repository_request */
	public function read( string $type, array $repository_request, string $channel ): ProspectiveReleaseResult {
		$listing = $this->admit_reader( $type, $repository_request['provider'] ?? null, $channel );
		if ( $listing instanceof ProspectiveReleaseResult ) {
			return $listing;
		}
		try {
			$decoded = PackageRepositoryRequestResolver::decode_request( $repository_request );
		} catch ( Throwable $failure ) {
			return $this->read_failed( (string) $repository_request['provider'], $failure, PackageRepositoryRequestResolver::anonymous_lookup( $repository_request ) );
		}

		return $this->read_verified_repository( $listing, $type, $channel, $decoded );
	}

	/**
	 * Read candidates using already-normalized repository inputs without request unslashing.
	 *
	 * @internal
	 */
	public function read_repository(
		string $type,
		string $provider,
		string $repository,
		string $channel,
		?string $credential_id = null,
		?string $expected_repository_id = null,
		bool $public_picker = false
	): ProspectiveReleaseResult {
		$listing = $this->admit_reader( $type, $provider, $channel );
		if ( $listing instanceof ProspectiveReleaseResult ) {
			return $listing;
		}

		return $this->read_verified_repository(
			$listing,
			$type,
			$channel,
			array(
				'provider'               => $provider,
				'repository'             => $repository,
				'credential_id'          => $credential_id,
				'expected_repository_id' => $expected_repository_id,
				'public_picker'          => $public_picker,
			)
		);
	}

	private function admit_reader( string $type, mixed $provider, string $channel ): RepositoryReleaseCandidateListing|ProspectiveReleaseResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ProspectiveReleaseResult::failure( UnsupportedRuntimeException::ERROR_CODE );
		}
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
			return ProspectiveReleaseResult::failure( 'forbidden' );
		}
		$capabilities = is_string( $provider ) ? $this->release_capabilities( $provider ) : null;

		return null === $capabilities ? ProspectiveReleaseResult::failure( 'unsupported_provider' ) : $capabilities['listing'];
	}

	/** @param DecodedRepositoryRequest $target */
	private function read_verified_repository( RepositoryReleaseCandidateListing $listing, string $type, string $channel, array $target ): ProspectiveReleaseResult {
		// With no chosen credential, even the repository resolution reaches the provider
		// anonymously, so an anonymous limit is waited out before the first provider call.
		$anonymous = null === $target['credential_id'] || '' === trim( $target['credential_id'] );

		try {
			$cooling = $anonymous ? $this->cooldown_failure( $target['provider'] ) : null;
			if ( null !== $cooling ) {
				return $cooling;
			}

			$descriptor = $this->repositories->resolve_repository(
				$target['provider'],
				$target['repository'],
				$target['credential_id'],
				$target['expected_repository_id'],
				DeploymentPolicy::MANUAL,
				$target['public_picker']
			);
			$reference  = RepositoryReference::from_descriptor( $descriptor );
			// A lookup profile verifies the repository, but the listing itself can still be anonymous.
			$anonymous = ! $reference->private && null === $reference->credential_id;
			$cooling   = $anonymous ? $this->cooldown_failure( $target['provider'] ) : null;
			if ( null !== $cooling ) {
				return $cooling;
			}
			$result   = $listing->list_release_candidates( $type, $reference, $channel );
			$metadata = array(
				'channel'          => $channel,
				'search_exhausted' => $result->search_exhausted,
				'diagnostics'      => $result->diagnostics,
			);
			if ( array() === $result->candidates ) {
				return ProspectiveReleaseResult::failure( 'no_releases', array( 'candidates' => array() ) + $metadata );
			}

			$candidates = array();
			foreach ( $result->candidates as $candidate ) {
				if ( 'stable' === $channel && $candidate->prerelease ) {
					throw new InvalidArgumentException( 'The release candidate conflicts with the requested channel.' );
				}

				$release_id = $candidate->provider_release_id;
				if ( 1 !== preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $release_id ) ) {
					throw new InvalidArgumentException( 'The release candidate identity is incompatible.' );
				}
				$candidates[] = array(
					'release_id'            => $release_id,
					'tag'                   => $candidate->tag,
					'version'               => $candidate->version,
					'prerelease'            => $candidate->prerelease,
					'published_at'          => $candidate->published_at,
					'expected_asset_names'  => $candidate->expected_asset_names,
					'artifact_identity'     => $candidate->artifact_identity,
					'artifact_sha256'       => $candidate->artifact_sha256,
					'publication_immutable' => $candidate->publication_immutable,
					'provenance_verified'   => $candidate->provenance_verified,
				);
			}

			return ProspectiveReleaseResult::success(
				'release_candidates_available',
				array( 'candidates' => $candidates ) + $metadata
			);
		} catch ( Throwable $failure ) {
			return $this->read_failed( $target['provider'], $failure, $anonymous );
		}
	}

	private function read_failed( string $provider, Throwable $failure, bool $anonymous ): ProspectiveReleaseResult {
		BoosterLogger::log_provider_failure(
			'release candidate read failed',
			$failure,
			array(
				'operation' => 'list_release_candidates',
				'provider'  => $provider,
			)
		);

		return $this->provider_failure_result( $provider, $failure, $anonymous );
	}

	/**
	 * Project a caught provider failure into an unable-to-check result without stripping its closed reason or cooldown metadata.
	 *
	 * @internal
	 */
	public function provider_failure_result( string $provider, Throwable $failure, bool $anonymous ): ProspectiveReleaseResult {
		$provider_failure = ProviderFailure::from_throwable( $failure );
		if ( null === $provider_failure ) {
			return ProspectiveReleaseResult::failure( 'unable_to_check' );
		}

		$data = array( 'provider_failure' => $provider_failure->reason );
		// A rate-limited repository resolution counts as much as a rate-limited listing, inspection, or acquisition.
		$rate_limit = $provider_failure->rate_limit( $this->providers->metadata()[ $provider ]->label ?? '', time() );
		if ( null !== $rate_limit ) {
			// Only an anonymous public lookup that was rate-limited can be helped by a lookup credential.
			if ( $anonymous ) {
				AnonymousLookupCooldown::record( $provider, $rate_limit );
			}
			$data['rate_limit'] = $rate_limit;
			if ( $anonymous ) {
				$data['rate_limited_provider'] = $provider;
			}
		}

		return ProspectiveReleaseResult::failure( 'unable_to_check', $data );
	}

	/** The rate-limit failure for an anonymous lookup while the provider's anonymous limit lasts, else null. */
	private function cooldown_failure( string $provider ): ?ProspectiveReleaseResult {
		$retry_at = AnonymousLookupCooldown::until( $provider );
		if ( null === $retry_at ) {
			return null;
		}
		BoosterLogger::log(
			'anonymous release lookup skipped during rate limit',
			array(
				'event'     => 'anonymous_lookup_cooldown',
				'operation' => 'list_release_candidates',
				'provider'  => $provider,
			)
		);

		return ProspectiveReleaseResult::failure(
			'unable_to_check',
			array(
				'provider_failure'      => 'rate_limited',
				'rate_limit'            => array(
					'provider' => $this->providers->metadata()[ $provider ]->label ?? '',
					'retry_at' => $retry_at,
				),
				'rate_limited_provider' => $provider,
			)
		);
	}

	public function supports_provider_code( string $provider ): bool {
		return null !== $this->release_capabilities( $provider );
	}

	/**
	 * Resolve the complete prospective-release provider tuple before accepting
	 * any provider for candidate work.
	 *
	 * @return array{listing: RepositoryReleaseCandidateListing}|null
	 */
	private function release_capabilities( string $provider ): ?array {
		try {
			$listing        = $this->providers->require_capability( $provider, RepositoryReleaseCandidateListing::class );
			$inspector      = $this->providers->require_capability( $provider, RepositoryReleaseInspector::class );
			$acquirer       = $this->providers->require_capability( $provider, RepositoryReleaseAcquirer::class );
			$metadata       = $this->providers->require_capability( $provider, RepositoryReleaseMetadata::class );
			$native_targets = $this->providers->require_capability( $provider, RepositoryReleaseNativeTargets::class );
		} catch ( Throwable ) {
			return null;
		}

		if ( ! $listing instanceof RepositoryReleaseCandidateListing
			|| ! $inspector instanceof RepositoryReleaseInspector
			|| ! $acquirer instanceof RepositoryReleaseAcquirer
			|| ! $metadata instanceof RepositoryReleaseMetadata
			|| ! $native_targets instanceof RepositoryReleaseNativeTargets ) {
			return null;
		}

		return array( 'listing' => $listing );
	}
}
