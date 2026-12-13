<?php
/**
 * Repository provider double tracking lookup and archive-preparation calls for check-now confirmation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RuntimeException;

final class DashboardRepositoryConfirmProvider implements RepositoryProvider, ProviderCredentialPolicySupplier {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	public int $resolve_calls                                        = 0;
	public int $prepare_calls                                        = 0;
	public ?\RAN\RepositoryProvider\RepositoryLookupRequest $request = null;

	/** A null locator makes the lookup fail. */
	public function __construct(
		private readonly ?string $locator,
		private readonly ?string $repository_id,
		private readonly ?string $prepare_failure = null
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://example.test/',
			'Owner',
			new ProviderAdminMetadata(
				array(),
				array(),
				navigation: new \RAN\RepositoryProvider\Admin\ProviderNavigationPlacement(
					\RAN\RepositoryProvider\Admin\ProviderNavigationPlacement::GIT_HOST,
					100
				)
			)
		);
	}

	public function get_credential_policy(): \RAN\RepositoryProvider\ProviderCredentialPolicy {
		return ShippedSecretPolicyCatalog::create()->credential_policy( ProviderCode::parse( 'gh' ) );
	}

	public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
		++$this->resolve_calls;
		$this->request = $request;
		if ( null === $this->locator || null === $this->repository_id ) {
			throw new RuntimeException( 'Lookup fixture failure.', 503 );
		}

		return new \RAN\RepositoryProvider\RepositoryDescriptor( ProviderCode::parse( 'gh' ), $this->locator, 'example', $this->repository_id, false, 'main', null );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );
		++$this->prepare_calls;
		if ( null !== $this->prepare_failure ) {
			throw new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( $this->prepare_failure, 409 ) );
		}

		return new class() implements PreparedArchive {
			public function get_url(): string {
				return 'https://example.test/archive.zip';
			}

			public function get_resolved_ref(): string {
				return str_repeat( 'a', 40 );
			}

			public function verify_current_head(): void {
			}

			public function cleanup(): void {
			}
		};
	}
}
