<?php
/**
 * Repository provider double supporting archive preparation and path inspection for branch-check tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryProvider;
use RuntimeException;

final class DashboardBranchCheckProvider implements RepositoryProvider, RepositoryBrowser, \RAN\RepositoryProvider\RepositoryPathInspector {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	public int $prepare_calls       = 0;
	public int $resolved_ref_calls  = 0;
	public int $cleanup_calls       = 0;
	public int $path_calls          = 0;
	public ?ArchiveRequest $request = null;
	public ?string $path            = null;
	/** @var \Closure(): void|null */
	public ?\Closure $on_provider_access = null;

	public function __construct(
		public readonly bool $cleanup_fails = false,
		public readonly bool $path_exists = true,
		public readonly bool $path_check_fails = false,
		public readonly ?string $prepare_failure = null
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://example.test/',
			'Owner'
		);
	}

	public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
		unset( $request );
		throw new RuntimeException( 'Repository resolution is not used by the branch check.' );
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		unset( $request );
		throw new RuntimeException( 'Repository browsing is not used by the branch check.' );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( true );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		if ( null !== $this->on_provider_access ) {
			$this->on_provider_access->__invoke();
		}
		++$this->prepare_calls;
		$this->request = $request;
		if ( null !== $this->prepare_failure ) {
			throw new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( $this->prepare_failure, 404 ) );
		}

		return new class( $this ) implements PreparedArchive {
			public function __construct( private DashboardBranchCheckProvider $provider ) {
			}

			public function get_url(): string {
				return 'https://example.test/archive.zip';
			}

			public function get_resolved_ref(): string {
				++$this->provider->resolved_ref_calls;

				return str_repeat( 'a', 40 );
			}

			public function verify_current_head(): void {
			}

			public function cleanup(): void {
				++$this->provider->cleanup_calls;
				if ( $this->provider->cleanup_fails ) {
					throw new RuntimeException( 'Cleanup fixture failure.' );
				}
			}
		};
	}

	public function repository_path_exists( \RAN\RepositoryProvider\RepositoryReference $repository, string $ref, string $path ): bool {
		unset( $repository, $ref );
		++$this->path_calls;
		$this->path = $path;
		if ( $this->path_check_fails ) {
			throw new RuntimeException( 'Path check fixture failure.' );
		}
		return $this->path_exists;
	}
}
