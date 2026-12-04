<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\CredentialRequestException;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

final class ManagedPackageWebhookAuthorityResolverTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_repository_admin_translations'] );
	}

	public function test_it_returns_the_only_provider_owned_stable_repository_identity(): void {
		$resolver = $this->resolver(
			array( AuthorityPlugin::make( 'plugin/example.php', 'Owner/Example', 'gh', 'repository-42' ) )
		);

		self::assertSame(
			'repository-42',
			$resolver->resolve( ProviderCode::parse( 'gh' ), new AuthorityWebhookPolicy(), 'owner/example' )
		);
	}

	public function test_it_accepts_multiple_packages_for_the_same_provider_repository(): void {
		$resolver = $this->resolver(
			array( AuthorityPlugin::make( 'plugin/example.php', 'owner/example', 'gh', 'repository-42' ) ),
			array( AuthorityTheme::make( 'example-theme', 'owner/example', 'gh', 'repository-42' ) )
		);

		self::assertSame(
			'repository-42',
			$resolver->resolve( ProviderCode::parse( 'gh' ), new AuthorityWebhookPolicy(), 'owner/example' )
		);
	}

	public function test_it_rejects_conflicting_stable_identities_for_one_locator(): void {
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster']['Choose a managed repository with exactly one stable Git provider identity before creating a repository-scoped webhook secret.'] = 'Identité unique traduite.';
		$resolver = $this->resolver(
			array( AuthorityPlugin::make( 'plugin/example.php', 'owner/example', 'gh', 'repository-42' ) ),
			array( AuthorityTheme::make( 'example-theme', 'owner/example', 'gh', 'repository-99' ) )
		);

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'Identité unique traduite.' );
		$resolver->resolve( ProviderCode::parse( 'gh' ), new AuthorityWebhookPolicy(), 'owner/example' );
	}

	public function test_it_rejects_amatching_package_without_stable_identity(): void {
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster']['This managed package does not have a stable repository identity. Re-save its repository settings before creating a repository-scoped webhook secret.'] = 'Identité traduite.';
		$resolver = $this->resolver(
			array( AuthorityPlugin::make( 'plugin/example.php', 'owner/example', 'gh', null ) )
		);

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'Identité traduite.' );
		$resolver->resolve( ProviderCode::parse( 'gh' ), new AuthorityWebhookPolicy(), 'owner/example' );
	}

	public function test_it_ignores_other_providers_and_locator_mismatches(): void {
		$resolver = $this->resolver(
			array(
				AuthorityPlugin::make( 'plugin/other-provider.php', 'owner/example', 'bb', 'bb-42' ),
				AuthorityPlugin::make( 'plugin/other-repository.php', 'owner/other', 'gh', 'repository-99' ),
			)
		);

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'exactly one stable Git provider identity' );
		$resolver->resolve( ProviderCode::parse( 'gh' ), new AuthorityWebhookPolicy(), 'owner/example' );
	}

	public function test_it_returns_the_canonical_managed_owner_case_insensitively(): void {
		$resolver = $this->resolver(
			array( AuthorityPlugin::make( 'plugin/example.php', 'ExampleOwner/example', 'gh', 'repository-42' ) )
		);

		self::assertSame( 'ExampleOwner', $resolver->resolve_owner( ProviderCode::parse( 'gh' ), 'exampleowner' ) );
	}

	public function test_it_rejects_owners_without_amanaged_repository(): void {
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster']['Choose an account owner from the managed repositories before creating an owner-scoped webhook secret.'] = 'Propriétaire traduit.';
		$resolver = $this->resolver(
			array( AuthorityPlugin::make( 'plugin/example.php', 'owner/example', 'gh', 'repository-42' ) )
		);

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'Propriétaire traduit.' );
		$resolver->resolve_owner( ProviderCode::parse( 'gh' ), 'other-owner' );
	}

	public function test_it_excludes_release_managed_packages_from_repository_and_owner_webhook_authority(): void {
		$package = AuthorityPlugin::make( 'plugin/example.php', 'owner/example', 'gh', 'repository-42' );
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$resolver = $this->resolver( array( $package ) );

		foreach ( array( 'repository', 'owner' ) as $scope ) {
			try {
				if ( 'repository' === $scope ) {
					$resolver->resolve( ProviderCode::parse( 'gh' ), new AuthorityWebhookPolicy(), 'owner/example' );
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
		$plugin   = AuthorityPlugin::make( 'plugin/example.php', 'owner/example', 'gh', 'repository-42' );
		$theme    = AuthorityTheme::make( 'example-theme', 'owner/theme', 'gh', 'repository-43' );
		$resolver = new ManagedPackageWebhookAuthorityResolver(
			new ExactAuthorityPluginRepository( array( 'plugin/example.php' => $plugin ) ),
			new ExactAuthorityThemeRepository( array( 'example-theme' => $theme ) )
		);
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
	 * @param list<AuthorityPlugin> $plugins
	 * @param list<AuthorityTheme>  $themes
	 */
	private function resolver( array $plugins, array $themes = array() ): ManagedPackageWebhookAuthorityResolver {
		return new ManagedPackageWebhookAuthorityResolver(
			new AuthorityPluginRepository( $plugins ),
			new AuthorityThemeRepository( $themes )
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused authority fixtures stay beside their tests.
final class AuthorityPlugin extends Plugin {

	public function __construct( string $identifier = '', private readonly ?string $authority_id = null ) {
		$this->file = $identifier;
	}

	public static function make(
		string $identifier,
		string $locator,
		string $provider,
		?string $authority_id
	): self {
		$package = new self( $identifier, $authority_id );
		$package->set_repository( new ManagedRepository( $provider, $locator, $authority_id ?? 'missing-for-test', 'main' ) );

		return $package;
	}

	public function get_provider_repository_id(): ?string {
		return $this->authority_id;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused authority fixtures stay beside their tests.
final class AuthorityTheme extends Theme {

	public function __construct( string $identifier = '', private readonly ?string $authority_id = null ) {
		$this->stylesheet = $identifier;
	}

	public static function make(
		string $identifier,
		string $locator,
		string $provider,
		?string $authority_id
	): self {
		$package = new self( $identifier, $authority_id );
		$package->set_repository( new ManagedRepository( $provider, $locator, $authority_id ?? 'missing-for-test', 'main' ) );

		return $package;
	}

	public function get_provider_repository_id(): ?string {
		return $this->authority_id;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused authority fixtures stay beside their tests.
final class AuthorityPluginRepository extends PluginRepository {

	/** @param list<AuthorityPlugin> $packages */
	public function __construct( private readonly array $packages ) {
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_plugins retains the production method contract; these inputs do not affect this controlled result.
	public function all_deployment_plugins( ?\RAN\PackageSource $source = null ): array {
		$packages = array();
		foreach ( $this->packages as $package ) {
			$packages[ (string) $package->get_identifier() ] = $package;
		}
		return $packages;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused authority fixtures stay beside their tests.
final class AuthorityThemeRepository extends ThemeRepository {

	/** @param list<AuthorityTheme> $packages */
	public function __construct( private readonly array $packages ) {
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_themes retains the production method contract; these inputs do not affect this controlled result.
	public function all_deployment_themes( ?\RAN\PackageSource $source = null ): array {
		$packages = array();
		foreach ( $this->packages as $package ) {
			$packages[ (string) $package->get_identifier() ] = $package;
		}
		return $packages;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused authority fixtures stay beside their tests.
final class ExactAuthorityPluginRepository extends PluginRepository {
	/** @param array<string, Plugin> $packages */
	public function __construct( private readonly array $packages ) {}

	public function booster_plugin_from_file( $file ): Plugin {
		if ( ! is_string( $file ) || ! isset( $this->packages[ $file ] ) ) {
			throw new \RuntimeException( 'Exact plugin lookup did not match.' );
		}

		return $this->packages[ $file ];
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_plugins retains the production method contract; these inputs do not affect this controlled result.
	public function all_deployment_plugins( ?\RAN\PackageSource $source = null ): array {
		throw new \LogicException( 'History must not scan plugin collections.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused authority fixtures stay beside their tests.
final class ExactAuthorityThemeRepository extends ThemeRepository {
	/** @param array<string, Theme> $packages */
	public function __construct( private readonly array $packages ) {}

	public function booster_theme_from_stylesheet( $stylesheet ): Theme {
		if ( ! is_string( $stylesheet ) || ! isset( $this->packages[ $stylesheet ] ) ) {
			throw new \RuntimeException( 'Exact theme lookup did not match.' );
		}

		return $this->packages[ $stylesheet ];
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_themes retains the production method contract; these inputs do not affect this controlled result.
	public function all_deployment_themes( ?\RAN\PackageSource $source = null ): array {
		throw new \LogicException( 'History must not scan theme collections.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused authority fixtures stay beside their tests.
final readonly class AuthorityWebhookPolicy implements ProviderWebhookPolicy {

	public function get_provider(): ProviderCode {
		return ProviderCode::parse( 'gh' );
	}

	public function get_retained_headers(): array {
		return array( 'x-signature' );
	}

	public function get_signature_header(): string {
		return 'x-signature';
	}

	public function normalize_webhook( array $metadata, mixed $secret ): array {
		throw new \LogicException( 'Webhook normalization is not used by this test.' );
	}

	public function get_constant_names(): array {
		return array();
	}

	public function webhook_from_constants( array $constants ): ?array {
		return null;
	}

	public function authorize_webhook(
		SignedWebhookVerification $verification,
		string $repository_authority_id,
		string $repository
	): bool {
		return false;
	}

	public function repository_target_matches( string $target, string $repository_locator ): bool {
		return 0 === strcasecmp( trim( $target, '/' ), trim( $repository_locator, '/' ) );
	}
}
