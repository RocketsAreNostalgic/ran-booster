<?php
/**
 * Tests for deployment-policy capability gating and default policy resolution in PackageRepositoryRequestResolver.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\Tests\Support\StubRepositoryProvider;

final class PackageDeploymentPolicyRequestResolverTest extends TestCase {

	public function test_automatic_policy_requires_webhook_capability_before_repository_resolution(): void {
		$resolve_calls = 0;
		$provider      = new StubRepositoryProvider(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'Fixture', 'https://example.test/', 'Owner' ),
			resolve_repository: static function () use ( &$resolve_calls ): RepositoryDescriptor {
				++$resolve_calls;

				return new RepositoryDescriptor(
					ProviderCode::parse( 'gh' ),
					'owner/example',
					'example',
					'repository-id',
					false,
					'main',
					null
				);
			}
		);
		$resolver      = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$this->expectException( UnsupportedProviderCapability::class );
		try {
			$resolver->resolve(
				array(
					'provider'          => 'gh',
					'repository'        => 'owner/example',
					'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
				)
			);
		} finally {
			self::assertSame( 0, $resolve_calls );
		}
	}

	public function test_resolver_defaults_missing_policy_to_manual(): void {
		$provider = new StubRepositoryProvider(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'Fixture', 'https://example.test/', 'Owner' )
		);
		$resolver = new PackageRepositoryRequestResolver( new ProviderRegistry( array( $provider ) ) );

		$result = $resolver->resolve(
			array(
				'provider'   => 'gh',
				'repository' => 'owner/example',
			)
		);

		self::assertSame( DeploymentPolicy::MANUAL->value, $result['deployment_policy'] );
	}
}
