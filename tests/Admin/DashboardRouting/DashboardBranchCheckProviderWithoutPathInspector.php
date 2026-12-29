<?php
/**
 * Repository provider double omitting path inspection for deferred subdirectory branch-check tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\Tests\Support\StubRepositoryProvider;
use RuntimeException;

final class DashboardBranchCheckProviderWithoutPathInspector extends StubRepositoryProvider implements RepositoryBrowser {

	public int $path_calls = 0;

	public function __construct() {
		parent::__construct(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ),
			resolve_repository: static fn (): never => throw new RuntimeException( 'Repository resolution is not used by the branch check.' )
		);
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		unset( $request );
		throw new RuntimeException( 'Repository browsing is not used by the branch check.' );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( true );
	}
}
