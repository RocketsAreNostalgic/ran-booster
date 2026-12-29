<?php
/**
 * Unit tests for RepositoryWebUrlResolver strict no-fallback resolution, :443/:8443/subpath canonicalization, and B16 temporary credentials.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryWebUrlResolver;
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\RepositoryProvider\Support\StandardWebhookPolicy;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RuntimeException;

#[CoversClass( ProviderRegistry::class )]
#[CoversClass( BlueprintRepositoryVerifier::class )]
#[CoversClass( SecretsFile::class )]
final class RepositoryWebUrlResolverTest extends TestCase {

	public function test_canonical_https_web_url_normalizes_ports_and_subpaths_and_rejects_unsafe_urls(): void {
		self::assertSame( 'https://git.example.test/gitlab/group/subgroup/repo', ProviderRegistry::canonical_https_web_url( 'https://GIT.EXAMPLE.TEST:443/gitlab/group/subgroup/repo' ) );
		self::assertSame( 'https://git.example.test:8443/gitlab/group/repo', ProviderRegistry::canonical_https_web_url( 'https://git.example.test:8443/gitlab/group/repo' ) );

		foreach ( array(
			null,
			'',
			'http://git.example.test/owner/repo',
			'https://user:pass@git.example.test/owner/repo',
			'https://git.example.test/owner/repo?token=secret',
			'https://git.example.test/owner/repo#frag',
			'https://git.example.test/owner/../repo',
			"https://git.example.test/owner/repo\n",
		) as $invalid ) {
			self::assertNull( ProviderRegistry::canonical_https_web_url( $invalid ), (string) $invalid );
		}
	}

	public function test_resolver_provider_never_falls_back_on_null_invalid_or_throw_while_non_resolver_uses_metadata_base(): void {
		foreach ( array(
			'null'    => null,
			'invalid' => 'http://git.example.test/group/repo',
			'throw'   => new RuntimeException( 'Host config unreadable.' ),
		) as $label => $outcome ) {
			$registry = new ProviderRegistry( array( $this->provider( $outcome ) ) );
			self::assertNull( $registry->resolve_repository_web_url( 'gl', 'group/team/repo', '77', 'cred_1' ), $label );
			self::assertNull( $registry->resolve_repository_webhook_settings_url( 'gl', 'group/team/repo', '77', 'cred_1' ), $label );
		}

		// Valid multi-host subpath + custom port resolves cleanly for both repository and webhook URLs.
		$self_hosted = new ProviderRegistry( array( $this->provider( 'https://GIT.INTERNAL.TEST:8443/gitlab/group/team/repo', 'https://GIT.INTERNAL.TEST:443/gitlab/group/team/repo/-/hooks' ) ) );
		self::assertSame( 'https://git.internal.test:8443/gitlab/group/team/repo', $self_hosted->resolve_repository_web_url( 'gl', 'group/team/repo', '77', 'cred_1' ) );
		self::assertSame( 'https://git.internal.test/gitlab/group/team/repo/-/hooks', $self_hosted->resolve_repository_webhook_settings_url( 'gl', 'group/team/repo', '77', 'cred_1' ) );

		// Provider without RepositoryWebUrlResolver falls back to ProviderMetadata::$repository_url_base and webhook policy.
		$legacy = new ProviderRegistry(
			array(
				$this->provider_stub(
					array( RepositoryProvider::class, WebhookNormalizer::class ),
					new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Bitbucket', 'https://bitbucket.org/', 'Workspace' ),
					'bb-1',
					'/admin/webhooks'
				),
			)
		);
		self::assertSame( 'https://bitbucket.org/acme/plugin', $legacy->resolve_repository_web_url( 'bb', 'acme/plugin' ) );
		self::assertSame( 'https://bitbucket.org/acme/plugin/admin/webhooks', $legacy->resolve_repository_webhook_settings_url( 'bb', 'acme/plugin' ) );
	}

	public function test_blueprint_verifier_honors_resolver_and_skips_web_url_when_resolver_returns_null(): void {
		$plan_item = new BlueprintPlanItem(
			new BlueprintPackage( 'plugin', 'plugin/plugin.php', 'Plugin', 'gl', '77', 'group/team/plugin', 'main', null ),
			TargetPackageAction::INSTALL,
			TargetPackageReason::NONE
		);
		$secrets   = new SecretsFile( null, array() );

		$custom_verifier = new BlueprintRepositoryVerifier( new ProviderRegistry( array( $this->provider( 'https://git.internal.test:8443/gitlab/group/team/plugin' ) ) ), $secrets );
		self::assertSame( 'https://git.internal.test:8443/gitlab/group/team/plugin', $custom_verifier->resolve_repository_web_url( 'gl', 'group/team/plugin', '77', 'cred_1' ) );
		self::assertSame( 'https://git.internal.test:8443/gitlab/group/team/plugin', $custom_verifier->verify( $plan_item, null, null )->verified_web_url );

		$null_verifier = new BlueprintRepositoryVerifier( new ProviderRegistry( array( $this->provider( null ) ) ), $secrets );
		self::assertNull( $null_verifier->resolve_repository_web_url( 'gl', 'group/team/plugin', '77', 'cred_1' ) );
		self::assertNull( $null_verifier->verify( $plan_item, null, null )->verified_web_url );
	}

	public function test_bound_credential_store_exposes_temporary_profiles_while_saved_profiles_omit_them(): void {
		$code     = ProviderCode::parse( 'gl' );
		$field    = new CredentialFieldMetadata( 'host_url', 'Host URL', required: true, type: 'url', host_determining: true );
		$kind     = new CredentialKindMetadata( 'pat', 'Personal access token', 'Token', fields: array( $field ) );
		$policies = new ProviderSecretPolicyCatalog();
		$policies->register( $code, new StandardCredentialPolicy( $code, array( $kind ) ), null );

		$tmp_dir  = sys_get_temp_dir() . '/ran-booster-b16-test-' . bin2hex( random_bytes( 6 ) );
		$tmp_path = $tmp_dir . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp directory for SecretsFile unit test.
		mkdir( $tmp_dir, 0700, true );
		try {
			$secrets = new SecretsFile( $tmp_path, array(), $policies, new InMemorySiteKeyStore( $tmp_path ) );
			$secrets->with_temporary_credential(
				'gl',
				array(
					'label'         => 'Temp host token',
					'kind'          => 'pat',
					'configuration' => array( 'host_url' => 'https://git.internal.test/gitlab' ),
				),
				'temp-credential-canary',
				static function ( string $temp_id ) use ( $secrets ): void {
					self::assertSame( array(), $secrets->credential_profiles( 'gl' ), 'Saved admin profile listings must omit temporary credentials.' );
					$bound_profiles = $secrets->credentials_for( 'gl' )->credential_profiles();
					self::assertArrayHasKey( $temp_id, $bound_profiles );
					self::assertSame( 'temporary', $bound_profiles[ $temp_id ]['source'] );
					self::assertSame( 'https://git.internal.test/gitlab', $bound_profiles[ $temp_id ]['configuration']['host_url'] ?? null );
				}
			);
			self::assertSame( array(), $secrets->credentials_for( 'gl' )->credential_profiles() );
		} finally {
			if ( file_exists( $tmp_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove test temp secrets file.
				unlink( $tmp_path );
			}
			if ( is_dir( $tmp_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove test temp secrets directory.
				rmdir( $tmp_dir );
			}
		}
	}

	private function provider( string|RuntimeException|null $web_url_result, string|RuntimeException|null $webhook_url_result = null ): RepositoryProvider {
		$stub = $this->provider_stub(
			array( RepositoryProvider::class, RepositoryWebUrlResolver::class, WebhookNormalizer::class ),
			new ProviderMetadata( ProviderCode::parse( 'gl' ), 'GitLab', 'https://gitlab.com/', 'Group' ),
			'77',
			'/-/hooks'
		);
		$stub->method( 'repository_web_url' )->willReturnCallback(
			static fn (): ?string => $web_url_result instanceof RuntimeException ? throw $web_url_result : $web_url_result
		);
		$stub->method( 'repository_webhook_settings_url' )->willReturnCallback(
			static fn (): ?string => $webhook_url_result instanceof RuntimeException ? throw $webhook_url_result : $webhook_url_result
		);

		return $stub;
	}

	/**
	 * @param list<class-string> $interfaces
	 */
	private function provider_stub( array $interfaces, ProviderMetadata $metadata, string $repository_id, string $webhook_suffix ): RepositoryProvider&Stub {
		/** @var RepositoryProvider&Stub $stub */
		$stub = $this->createStubForIntersectionOfInterfaces( $interfaces );
		$stub->method( 'get_metadata' )->willReturn( $metadata );
		$stub->method( 'resolve_repository' )->willReturnCallback(
			static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => new RepositoryDescriptor( $metadata->code, $request->locator, 'plugin', $repository_id, false, 'main', $request->credential_id )
		);
		$stub->method( 'get_webhook_policy' )->willReturn(
			new StandardWebhookPolicy(
				$metadata->code,
				array( 'X-Webhook-Event' ),
				'X-Webhook-Secret',
				static fn ( string $locator ): bool => '' !== $locator,
				settings_url: static fn ( string $locator ): string => $metadata->repository_url_base . $locator . $webhook_suffix
			)
		);

		return $stub;
	}
}
