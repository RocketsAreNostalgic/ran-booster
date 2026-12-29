<?php
/**
 * Tests webhook authority resolution for managed packages.
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CredentialRequestException;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

final class ManagedPackageWebhookAuthorityResolverTest extends TestCase {

	#[Before]
	protected function reset_translations(): void {
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
	}

	#[After]
	protected function clear_translations(): void {
		unset( $GLOBALS['ran_booster_repository_admin_translations'] );
	}

	public function test_it_returns_the_only_provider_owned_stable_repository_identity(): void {
		$resolver = $this->resolver(
			array( $this->authority_package( Plugin::class, 'Owner/Example', 'gh', 'repository-42' ) )
		);

		self::assertSame( 'repository-42', $resolver->resolve( ProviderCode::parse( 'gh' ), $this->webhook_policy(), 'owner/example' ) );
	}

	public function test_it_accepts_multiple_packages_for_the_same_provider_repository(): void {
		$resolver = $this->resolver(
			array( $this->authority_package( Plugin::class, 'owner/example', 'gh', 'repository-42' ) ),
			array( $this->authority_package( Theme::class, 'owner/example', 'gh', 'repository-42' ) )
		);

		self::assertSame( 'repository-42', $resolver->resolve( ProviderCode::parse( 'gh' ), $this->webhook_policy(), 'owner/example' ) );
	}

	public function test_it_rejects_conflicting_stable_identities_for_one_locator(): void {
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster']['Choose a managed repository with exactly one stable Git provider identity before creating a repository-scoped webhook secret.'] = 'Identité unique traduite.';
		$resolver = $this->resolver(
			array( $this->authority_package( Plugin::class, 'owner/example', 'gh', 'repository-42' ) ),
			array( $this->authority_package( Theme::class, 'owner/example', 'gh', 'repository-99' ) )
		);

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'Identité unique traduite.' );
		$resolver->resolve( ProviderCode::parse( 'gh' ), $this->webhook_policy(), 'owner/example' );
	}

	public function test_it_rejects_amatching_package_without_stable_identity(): void {
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster']['This managed package does not have a stable repository identity. Re-save its repository settings before creating a repository-scoped webhook secret.'] = 'Identité traduite.';
		$resolver = $this->resolver(
			array( $this->authority_package( Plugin::class, 'owner/example', 'gh', null ) )
		);

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'Identité traduite.' );
		$resolver->resolve( ProviderCode::parse( 'gh' ), $this->webhook_policy(), 'owner/example' );
	}

	public function test_it_ignores_other_providers_and_locator_mismatches(): void {
		$resolver = $this->resolver(
			array(
				$this->authority_package( Plugin::class, 'owner/example', 'bb', 'bb-42' ),
				$this->authority_package( Plugin::class, 'owner/other', 'gh', 'repository-99' ),
			)
		);

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'exactly one stable Git provider identity' );
		$resolver->resolve( ProviderCode::parse( 'gh' ), $this->webhook_policy(), 'owner/example' );
	}

	public function test_it_returns_the_canonical_managed_owner_case_insensitively(): void {
		$resolver = $this->resolver(
			array( $this->authority_package( Plugin::class, 'ExampleOwner/example', 'gh', 'repository-42' ) )
		);

		self::assertSame( 'ExampleOwner', $resolver->resolve_owner( ProviderCode::parse( 'gh' ), 'exampleowner' ) );
	}

	public function test_it_rejects_owners_without_amanaged_repository(): void {
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster']['Choose an account owner from the managed repositories before creating an owner-scoped webhook secret.'] = 'Propriétaire traduit.';
		$resolver = $this->resolver(
			array( $this->authority_package( Plugin::class, 'owner/example', 'gh', 'repository-42' ) )
		);

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'Propriétaire traduit.' );
		$resolver->resolve_owner( ProviderCode::parse( 'gh' ), 'other-owner' );
	}

	public function test_it_excludes_release_managed_packages_from_repository_and_owner_webhook_authority(): void {
		$resolver = $this->resolver(
			array( $this->authority_package( Plugin::class, 'owner/example', 'gh', 'repository-42', PackageSource::RELEASE_ASSET ) )
		);

		foreach ( array( 'repository', 'owner' ) as $scope ) {
			try {
				if ( 'repository' === $scope ) {
					$resolver->resolve( ProviderCode::parse( 'gh' ), $this->webhook_policy(), 'owner/example' );
				} else {
					$resolver->resolve_owner( ProviderCode::parse( 'gh' ), 'owner' );
				}
				self::fail( 'Release-managed packages must not establish branch webhook authority.' );
			} catch ( CredentialRequestException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_exact_plugin_and_theme_authority_reads_use_only_their_exact_repository_lookups(): void {
		$plugins           = array( 'plugin/example.php' => $this->authority_package( Plugin::class, 'owner/example', 'gh', 'repository-42' ) );
		$themes            = array( 'example-theme' => $this->authority_package( Theme::class, 'owner/theme', 'gh', 'repository-43' ) );
		$plugin_repository = $this->createMock( PluginRepository::class );
		$plugin_repository->expects( self::never() )->method( 'all_deployment_plugins' );
		$plugin_repository->method( 'booster_plugin_from_file' )->willReturnCallback(
			static fn ( mixed $file ): Plugin => is_string( $file ) && isset( $plugins[ $file ] )
				? $plugins[ $file ]
				: throw new \RuntimeException( 'Exact plugin lookup did not match.' )
		);
		$theme_repository = $this->createMock( ThemeRepository::class );
		$theme_repository->expects( self::never() )->method( 'all_deployment_themes' );
		$theme_repository->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static fn ( mixed $stylesheet ): Theme => is_string( $stylesheet ) && isset( $themes[ $stylesheet ] )
				? $themes[ $stylesheet ]
				: throw new \RuntimeException( 'Exact theme lookup did not match.' )
		);
		$resolver = new ManagedPackageWebhookAuthorityResolver( $plugin_repository, $theme_repository );

		self::assertSame(
			array(
				'provider_code' => 'gh',
				'repository_id' => 'repository-42',
			),
			$resolver->for_package( 'plugin', 'plugin/example.php' )
		);
		self::assertSame(
			array(
				'provider_code' => 'gh',
				'repository_id' => 'repository-43',
			),
			$resolver->for_package( 'theme', 'example-theme' )
		);
		self::assertNull( $resolver->for_package( 'plugin', 'missing/plugin.php' ) );
		self::assertNull( $resolver->for_package( 'other', 'example-theme' ) );
	}

	/**
	 * @param list<Plugin> $plugins
	 * @param list<Theme>  $themes
	 */
	private function resolver( array $plugins, array $themes = array() ): ManagedPackageWebhookAuthorityResolver {
		$plugin_repository = $this->createStub( PluginRepository::class );
		$plugin_repository->method( 'all_deployment_plugins' )->willReturn( $plugins );

		$theme_repository = $this->createStub( ThemeRepository::class );
		$theme_repository->method( 'all_deployment_themes' )->willReturn( $themes );

		return new ManagedPackageWebhookAuthorityResolver( $plugin_repository, $theme_repository );
	}

	private function webhook_policy(): ProviderWebhookPolicy {
		$policy = $this->createStub( ProviderWebhookPolicy::class );
		$policy->method( 'repository_target_matches' )->willReturnCallback(
			static fn ( string $target, string $locator ): bool => 0 === strcasecmp( trim( $target, '/' ), trim( $locator, '/' ) )
		);

		return $policy;
	}

	/**
	 * @template TPackage of Plugin|Theme
	 * @param class-string<TPackage> $package_class
	 * @return TPackage
	 */
	private function authority_package( string $package_class, string $locator, string $provider, ?string $authority_id, PackageSource $source = PackageSource::BRANCH ): Plugin|Theme {
		$package = $this->createStub( $package_class );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_provider_code' )->willReturn( $provider );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( $provider, $locator, $authority_id ?? 'missing-for-test', 'main' ) );
		$package->method( 'get_provider_repository_id' )->willReturn( $authority_id );

		return $package;
	}
}
