<?php
/**
 * Isolated tests for local GitHub visibility eligibility and management-admission range locking.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GitHubVisibility;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\AssertsExceptions;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once __DIR__ . '/GitHubVisibilityConnection.php';

final class GitHubVisibilityTest extends TestCase {
	use AssertsExceptions;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_visibility_projections_require_an_admitted_bundled_github_supplier(): void {
		self::assert_projection( $this->visibility(), false, 'provider_registry_unknown', 'missing admission sources' );

		foreach ( array(
			ProviderRegistry::GITHUB_BUNDLED            => array( true, 'not_requested' ),
			'alpha'                                     => array( false, 'active_github_replacement' ),
			ProviderRegistry::GITHUB_SUPERSEDE_FAILED   => array( false, 'active_github_replacement' ),
			ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT => array( false, 'active_github_replacement' ),
		) as $supplier => [ $eligible, $reason ] ) {
			$providers = GitHubSupplierState::apply(
				new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) ),
				$supplier,
				array( 'alpha' )
			);
			$providers->seal();
			self::assert_projection( $this->visibility( $providers ), $eligible, $reason, $supplier );
		}

		$credentials = $this->createStub( ProviderCredentialStore::class );
		$evidence    = $this->createStub( AuthenticatedWebhookDeliveryEvidenceReader::class );
		$providers   = new ProviderRegistry(
			array( new ExternalFixtureProvider( 'bb' ) ),
			credential_store_factory: static fn (): ProviderCredentialStore => $credentials,
			delivery_evidence_reader_factory: static fn (): AuthenticatedWebhookDeliveryEvidenceReader => $evidence,
			bundled_github_factory: static function ( ProviderCredentialStore $store, AuthenticatedWebhookDeliveryEvidenceReader $reader, ProviderRegistrationContext $context ): RepositoryProvider {
				unset( $store, $reader, $context );
				throw new RuntimeException( 'The bundled module failed to build.' );
			}
		);
		$providers->seal();

		self::assertNull( $providers->github_supplier(), 'failed bundled module' );
		self::assert_projection( $this->visibility( $providers ), false, 'provider_registry_unknown', 'failed bundled module' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_management_admission_locks_github_range_and_refuses_unknown_inventory(): void {
		$connection = new GitHubVisibilityConnection();
		$result     = $this->visibility( null, $connection )->with_management_admission_lock( static fn (): string => 'saved' );
		self::assertSame( 'saved', $result, 'successful lock' );
		self::assertSame( array( "SELECT id FROM `wp_ran_booster_packages` WHERE provider = 'gh' FOR UPDATE" ), $connection->queries, 'successful lock' );

		$failing            = new GitHubVisibilityConnection();
		$failing->fail_read = true;
		$calls              = new \ArrayObject();
		self::assert_throws(
			RuntimeException::class,
			fn () => $this->visibility( null, $failing )->with_management_admission_lock(
				static function () use ( $calls ): void {
					$calls->append( 'called' );
				}
			),
			'unknown inventory'
		);
		self::assertCount( 0, $calls, 'unknown inventory' );
	}

	private static function assert_projection( GitHubVisibility $visibility, bool $eligible, string $reason, string $message ): void {
		self::assertSame(
			array(
				'hidden'   => false,
				'eligible' => $eligible,
				'reason'   => $reason,
			),
			$visibility->projection(),
			$message
		);
	}

	private function visibility( ?ProviderRegistry $providers = null, ?GitHubVisibilityConnection $connection = null ): GitHubVisibility {
		return new GitHubVisibility( new GeneralPreferenceStore(), $providers, $connection ?? new GitHubVisibilityConnection() );
	}
}
