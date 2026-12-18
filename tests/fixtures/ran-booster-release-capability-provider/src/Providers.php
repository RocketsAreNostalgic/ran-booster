<?php

declare(strict_types=1);

namespace RAN_Booster_ReleaseCapabilityFixture;

use RAN\Provider\ProviderCapability;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RuntimeException;


interface FixturePrivateCapability extends ProviderCapability {
	public function private_value(): string;
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This exact fixture spy remains beside the contract it exercises; its existing class identity and load order are intentional.
abstract class BaseProvider implements RepositoryProvider {
	public function __construct( private readonly string $code ) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( $this->code ), 'P2 fixture ' . $this->code, 'https://p2.invalid/', 'Owner' );
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return new class() implements ProviderDiagnostics {
			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );

				return array();
			}
		};
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		return new RepositoryDescriptor(
			ProviderCode::parse( $this->code ),
			$request->locator,
			basename( $request->locator ),
			sha1( $this->code . "\0" . $request->locator ),
			false,
			'main',
			null
		);
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );

		throw new RuntimeException( 'Branch archive preparation is outside the release-capability fixture.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This exact fixture spy remains beside the contract it exercises; its existing class identity and load order are intentional.
final class ZeroProvider extends BaseProvider implements FixturePrivateCapability {
	public function __construct() {
		parent::__construct( 'p2-zero' );
	}

	public function private_value(): string {
		return 'private';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This exact fixture spy remains beside the contract it exercises; its existing class identity and load order are intentional.
final class PartialProvider extends BaseProvider {
	public function __construct() {
		parent::__construct( 'p2-partial' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This exact fixture spy remains beside the contract it exercises; its existing class identity and load order are intentional.
final class ReleaseProvider extends BaseProvider implements RepositoryReleaseSupport, FixturePrivateCapability {
	public function __construct() {
		parent::__construct( 'p2-release' );
	}

	public function private_value(): string {
		return 'private';
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		return 'https://p2.invalid/' . $repository->locator;
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		return $this->expected_update_uri( $repository ) . '/releases/' . rawurlencode( $tag );
	}

	public function list_releases(
		RepositoryReference $repository,
		array $conditional = array(),
		bool $asset_binding = false
	): array {
		unset( $conditional, $asset_binding );

		return array(
			'candidates' => array(
				array(
					'release_identity'      => '42',
					'tag'                   => 'v2.0.0',
					'version'               => '2.0.0',
					'draft'                 => false,
					'prerelease'            => false,
					'publication_immutable' => true,
					'published_at'          => '2026-08-18T00:00:00Z',
					'details_url'           => $this->release_details_url( $repository, 'v2.0.0' ),
					'expected_asset_names'  => array( 'fixture.zip' ),
				),
			),
		);
	}

	public function resolve_release(
		RepositoryReference $repository,
		string $provider_release_id,
		?string $expected_tag = null
	): array {
		if ( '42' !== $provider_release_id || ( null !== $expected_tag && 'v2.0.0' !== $expected_tag ) ) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}

		$type    = 'fixtures/theme' === $repository->locator ? 'theme' : 'plugin';
		$archive = function_exists( 'get_option' ) ? get_option( 'ran_booster_p2_' . $type . '_archive', '' ) : '';
		$size    = is_string( $archive ) && '' !== $archive && is_file( $archive ) && ! is_link( $archive ) ? filesize( $archive ) : false;
		$sha256  = is_int( $size ) && is_string( $archive ) ? hash_file( 'sha256', $archive ) : false;
		if ( ! is_int( $size ) || $size < 1 || ! is_string( $sha256 ) ) {
			throw RepositoryReleaseRejected::for_reason( 'package_asset_missing' );
		}

		return array(
			'repository_identity' => (string) $repository->provider_repository_id,
			'release_identity'    => '42',
			'tag'                 => 'v2.0.0',
			'draft'               => false,
			'prerelease'          => false,
			'details_url'         => $this->release_details_url( $repository, 'v2.0.0' ),
			'commit_identity'     => str_repeat( 'a', 40 ),
			'artifact_filename'   => 'fixture.zip',
			'artifact_identity'   => 'asset-42',
			'artifact_size'       => $size,
			'artifact_sha256'     => $sha256,
			'assurance_facts'     => array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => true,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => true,
				'publication_immutable'         => true,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => true,
			),
			'download'            => array(
				'url'             => 'https://example.com/' . $repository->locator . '/downloads/fixture.zip',
				'allowed_origins' => array( 'https://example.com' ),
			),
		);
	}
}
