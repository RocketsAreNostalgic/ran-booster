<?php
/**
 * RepositoryProvider test double without consolidated RepositoryReleaseSupport.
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
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

class ProspectivePartialReleaseProvider implements RepositoryProvider {
	use SuppliesProviderDiagnostics;

	public int $resolve_calls = 0;

	public function __construct( private readonly string $code = 'gh' ) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( $this->code ),
			'Partial release provider',
			'gh' === $this->code ? 'https://github.com/' : 'https://example.com/',
			'Owner'
		);
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		++$this->resolve_calls;

		return new RepositoryDescriptor(
			ProviderCode::parse( $this->code ),
			$request->locator,
			'example',
			'123456789',
			false,
			'main',
			null
		);
	}
}
