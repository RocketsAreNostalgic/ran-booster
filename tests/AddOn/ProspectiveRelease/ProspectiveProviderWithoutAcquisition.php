<?php
/**
 * Test double exposing listing and inspection without release acquisition.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;

final class ProspectiveProviderWithoutAcquisition implements RepositoryProvider {
	private ProspectiveRepositoryProvider $provider;

	public function __construct() {
		$this->provider = new ProspectiveRepositoryProvider();
	}

	public function get_metadata(): ProviderMetadata {
		return $this->provider->get_metadata();
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return $this->provider->get_provider_diagnostics();
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		return $this->provider->resolve_repository( $request );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		return $this->provider->prepare_archive( $request );
	}

	/**
	 * @param array{etag?: ?string, last_modified?: ?string} $conditional
	 * @return array<string, mixed>
	 */
	public function list_releases(
		RepositoryReference $repository,
		array $conditional = array(),
		bool $asset_binding = false
	): array {
		return $this->provider->list_releases( $repository, $conditional, $asset_binding );
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		return $this->provider->expected_update_uri( $repository );
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		return $this->provider->release_details_url( $repository, $tag );
	}
}
