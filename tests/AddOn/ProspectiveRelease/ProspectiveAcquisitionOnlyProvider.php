<?php
/**
 * Test double exposing only release acquisition without consolidated RepositoryReleaseSupport.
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
use RAN\RepositoryProvider\RepositoryReleaseArtifact;

final class ProspectiveAcquisitionOnlyProvider implements RepositoryProvider {
	private ProspectiveRepositoryProvider $provider;

	public function __construct( string $code ) {
		$this->provider = new ProspectiveRepositoryProvider( $code );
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

	/** @return array<string, mixed> */
	public function resolve_release(
		RepositoryReference $repository,
		string $provider_release_id,
		?string $expected_tag = null
	): array {
		return $this->provider->resolve_release( $repository, $provider_release_id, $expected_tag );
	}
}
