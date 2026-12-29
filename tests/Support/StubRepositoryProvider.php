<?php
/**
 * Reusable base RepositoryProvider test double.
 *
 * Implements only the base RepositoryProvider contract so capability-absence
 * assertions remain truthful; tests exercising optional capability interfaces
 * extend this class with a minimal anonymous subclass.
 *
 * @package RAN\Tests\Support
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use Closure;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive;

/**
 * Configurable base RepositoryProvider stub without optional capability interfaces.
 */
class StubRepositoryProvider implements RepositoryProvider {

	/**
	 * @param ProviderMetadata|(Closure(): ProviderMetadata)|null             $metadata           Provider metadata or lazy factory.
	 * @param ProviderDiagnostics|(Closure(): ProviderDiagnostics)|null       $diagnostics        Diagnostics collaborator or lazy factory.
	 * @param (Closure(RepositoryLookupRequest): RepositoryDescriptor)|null   $resolve_repository Optional repository resolver callback.
	 * @param PreparedArchive|(Closure(ArchiveRequest): PreparedArchive)|null $prepare_archive    Optional prepared archive or callback.
	 */
	public function __construct(
		private readonly ProviderMetadata|Closure|null $metadata = null,
		private readonly ProviderDiagnostics|Closure|null $diagnostics = null,
		private readonly ?Closure $resolve_repository = null,
		private readonly PreparedArchive|Closure|null $prepare_archive = null
	) {
	}

	public function get_metadata(): ProviderMetadata {
		if ( $this->metadata instanceof Closure ) {
			return ( $this->metadata )();
		}

		return $this->metadata ?? new ProviderMetadata( ProviderCode::parse( 'fixture' ), 'Fixture', 'https://example.test/', 'Owner' );
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		if ( $this->diagnostics instanceof Closure ) {
			return ( $this->diagnostics )();
		}

		return $this->diagnostics ?? new class() implements ProviderDiagnostics {
			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );

				return array();
			}
		};
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		if ( null !== $this->resolve_repository ) {
			return ( $this->resolve_repository )( $request );
		}

		return new RepositoryDescriptor(
			$this->get_metadata()->code,
			$request->locator,
			basename( $request->locator ),
			'test:' . hash( 'sha256', $request->locator ),
			false,
			'main',
			$request->credential_id
		);
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		if ( $this->prepare_archive instanceof Closure ) {
			return ( $this->prepare_archive )( $request );
		}

		if ( null !== $this->prepare_archive ) {
			return $this->prepare_archive;
		}

		return new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', '0123456789abcdef0123456789abcdef01234567' );
	}
}
