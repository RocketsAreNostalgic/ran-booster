<?php
/**
 * Test double implementing complete RepositoryProvider and RepositoryReleaseSupport contracts for prospective release tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RuntimeException;
use Throwable;

final class ProspectiveRepositoryProvider implements RepositoryProvider, RepositoryReleaseSupport {
	use SuppliesProviderDiagnostics;

	private const EXPECTED_FINGERPRINT = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	public static ?\Closure $on_inspect = null;
	/** @var (\Closure(string): (RepositoryReleaseInspection|Throwable))|null Per-type inspection result. */
	public static ?\Closure $inspect_by_type                            = null;
	public static int $resolve_calls                                    = 0;
	public static int $listing_calls                                    = 0;
	public static int $inspection_calls                                 = 0;
	public static int $acquisition_calls                                = 0;
	public static int $one_shot_calls                                   = 0;
	public static int $metadata_calls                                   = 0;
	public static RepositoryReleaseArtifact|Throwable|null $acquisition = null;
	public static RepositoryReleaseOneShotAcquisition|Throwable|null $one_shot = null;

	/** @var array{package_type?: string, repository?: RepositoryReference, release_id?: string, tag?: string, channel?: string} */
	public static array $inspection_input = array();

	/** @var array{package_type?: string, repository?: RepositoryReference, release_id?: string, tag?: string, fingerprint?: string, channel?: string} */
	public static array $acquisition_input = array();

	/** @var array{package_type?: string, repository?: RepositoryReference, release_id?: string, tag?: string, channel?: string} */
	public static array $one_shot_input = array();

	public static function reset(): void {
		self::$resolve_calls     = 0;
		self::$listing_calls     = 0;
		self::$inspection_calls  = 0;
		self::$acquisition_calls = 0;
		self::$one_shot_calls    = 0;
		self::$metadata_calls    = 0;
		self::$on_inspect        = null;
		self::$inspect_by_type   = null;
		self::$inspection_input  = array();
		self::$acquisition_input = array();
		self::$one_shot_input    = array();
		self::$acquisition       = null;
		self::$one_shot          = null;
	}

	public function __construct(
		private readonly string $code = 'gh',
		private readonly RepositoryReleaseCandidateList|Throwable|null $candidate_list = null,
		private readonly RepositoryReleaseInspection|Throwable|null $inspection = null,
		private readonly ?Throwable $resolve_failure = null,
		private readonly string $repository_id = '123456789',
		private readonly string $display_name = 'Prospective provider'
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( $this->code ), $this->display_name, 'gh' === $this->code ? 'https://github.com/' : 'https://example.com/', 'Owner' );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		++self::$resolve_calls;
		if ( null !== $this->resolve_failure ) {
			throw $this->resolve_failure;
		}

		return new RepositoryDescriptor( ProviderCode::parse( $this->code ), $request->locator, 'example', $this->repository_id, false, 'main', null );
	}

	public function list_releases( RepositoryReference $repository, array $conditional = array(), bool $asset_binding = false ): array {
		++self::$listing_calls;
		unset( $conditional, $asset_binding );
		if ( $this->candidate_list instanceof Throwable ) {
			throw $this->candidate_list;
		}
		$list       = $this->candidate_list ?? new RepositoryReleaseCandidateList( array() );
		$candidates = array();
		foreach ( $list->candidates as $candidate ) {
			$item = array(
				'release_identity'      => $candidate->provider_release_id,
				'tag'                   => $candidate->tag,
				'version'               => $candidate->version,
				'draft'                 => false,
				'prerelease'            => $candidate->prerelease,
				'publication_immutable' => $candidate->publication_immutable ?? false,
				'published_at'          => $candidate->published_at,
				'details_url'           => $this->expected_update_uri( $repository ) . '/releases/tag/' . rawurlencode( $candidate->tag ),
				'expected_asset_names'  => $candidate->expected_asset_names,
			);
			if ( '' !== $candidate->artifact_identity ) {
				$item['artifact_identity'] = $candidate->artifact_identity;
			}
			if ( '' !== $candidate->artifact_sha256 ) {
				$item['artifact_sha256'] = $candidate->artifact_sha256;
			}
			$candidates[] = $item;
		}
		$result = array( 'candidates' => $candidates );
		if ( null !== $list->search_exhausted ) {
			$result['search_exhausted'] = $list->search_exhausted;
		}
		if ( is_array( $list->diagnostics ) ) {
			$result['diagnostics'] = array(
				'scanned_count' => $list->diagnostics['scanned_count'],
				'dropped_count' => $list->diagnostics['dropped_count'],
				'drops'         => array_map(
					static fn ( array $drop ): array => array(
						'release_identity' => null,
						'reason'           => $drop['reason'],
						'tag'              => $drop['tag'],
					),
					$list->diagnostics['drops']
				),
				'truncated'     => $list->diagnostics['truncated'],
			);
		}

		return $result;
	}

	public function resolve_release( RepositoryReference $repository, string $provider_release_id, ?string $expected_tag = null ): array {
		unset( $repository, $provider_release_id, $expected_tag );

		throw new RuntimeException( 'Unused in prospective fixture.' );
	}

	/** Produce the fixture's controlled inspection result for the test Protocol-13 runtime. */
	public function inspect_fixture( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $channel ): RepositoryReleaseInspection {
		++self::$inspection_calls;
		self::$on_inspect?->__invoke();
		self::$inspection_input = array(
			'package_type' => $package_type,
			'repository'   => $repository,
			'release_id'   => $provider_release_id,
			'tag'          => $tag,
			'channel'      => $channel,
		);
		$inspection             = null === self::$inspect_by_type ? $this->inspection : ( self::$inspect_by_type )( $package_type );
		if ( $inspection instanceof Throwable ) {
			throw $inspection;
		}

		return $inspection ?? self::default_inspection( $provider_release_id, $tag );
	}

	/** Produce the fixture's controlled reviewed-acquisition artifact for the test Protocol-13 runtime. */
	public function acquire_fixture( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, ?string $expected_fingerprint, string $channel ): RepositoryReleaseArtifact {
		++self::$acquisition_calls;
		self::$acquisition_input = array(
			'package_type' => $package_type,
			'repository'   => $repository,
			'release_id'   => $provider_release_id,
			'tag'          => $tag,
			'fingerprint'  => (string) ( $expected_fingerprint ?? '' ),
			'channel'      => $channel,
		);
		if ( self::$acquisition instanceof Throwable ) {
			throw self::$acquisition;
		}
		if ( null !== $expected_fingerprint && self::EXPECTED_FINGERPRINT !== $expected_fingerprint ) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}
		if ( ! self::$acquisition instanceof RepositoryReleaseArtifact ) {
			throw new RuntimeException( 'Release acquisition fixture is unavailable.' );
		}

		return self::$acquisition;
	}

	/** Produce the fixture's controlled one-shot acquisition result for the test Protocol-13 runtime. */
	public function acquire_one_shot_fixture( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $channel ): RepositoryReleaseOneShotAcquisition {
		++self::$one_shot_calls;
		self::$one_shot_input = array(
			'package_type' => $package_type,
			'repository'   => $repository,
			'release_id'   => $provider_release_id,
			'tag'          => $tag,
			'channel'      => $channel,
		);
		if ( self::$one_shot instanceof Throwable ) {
			throw self::$one_shot;
		}
		if ( ! self::$one_shot instanceof RepositoryReleaseOneShotAcquisition ) {
			throw new RuntimeException( 'One-shot acquisition fixture is unavailable.' );
		}

		return self::$one_shot;
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		$encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $repository->locator ) ) );

		return ( 'gh' === $this->code ? 'https://github.com/' : 'https://example.com/' ) . $encoded;
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		++self::$metadata_calls;

		return $this->expected_update_uri( $repository ) . '/releases/tag/' . rawurlencode( $tag );
	}

	public static function default_inspection(
		string $provider_release_id = '42',
		string $tag = 'v1.2.3',
		string $version = '1.2.3',
		string $root = 'example',
		string $main_file = 'example.php',
		string $fingerprint = self::EXPECTED_FINGERPRINT
	): RepositoryReleaseInspection {
		return new RepositoryReleaseInspection( $provider_release_id, $tag, $version, str_repeat( 'a', 40 ), $root, $main_file, $fingerprint );
	}
}
