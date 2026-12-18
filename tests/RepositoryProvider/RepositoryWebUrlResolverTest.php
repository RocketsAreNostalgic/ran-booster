<?php
/**
 * Unit tests for RepositoryWebUrlResolver strict no-fallback resolution, :443/:8443/subpath canonicalization, and B16 temporary credentials.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryWebUrlResolver;
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\RepositoryProvider\Support\StandardWebhookPolicy;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RuntimeException;

#[CoversClass( ProviderRegistry::class )]
#[CoversClass( BlueprintRepositoryVerifier::class )]
#[CoversClass( SecretsFile::class )]
final class RepositoryWebUrlResolverTest extends TestCase {

	public function test_canonical_https_web_url_normalizes_ports_and_subpaths_and_rejects_unsafe_urls(): void {
		self::assertSame(
			'https://git.example.test/gitlab/group/subgroup/repo',
			ProviderRegistry::canonical_https_web_url( 'https://GIT.EXAMPLE.TEST:443/gitlab/group/subgroup/repo' )
		);
		self::assertSame(
			'https://git.example.test:8443/gitlab/group/repo',
			ProviderRegistry::canonical_https_web_url( 'https://git.example.test:8443/gitlab/group/repo' )
		);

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
		$resolver_outcomes = array(
			'null'    => null,
			'invalid' => 'http://git.example.test/group/repo',
			'throw'   => new RuntimeException( 'Host config unreadable.' ),
		);

		foreach ( $resolver_outcomes as $label => $outcome ) {
			$registry = new ProviderRegistry( array( $this->provider( 'gl', 'https://gitlab.com/', $outcome ) ) );
			self::assertNull( $registry->resolve_repository_web_url( 'gl', 'group/team/repo', '77', 'cred_1' ), $label );
			self::assertNull( $registry->resolve_repository_webhook_settings_url( 'gl', 'group/team/repo', '77', 'cred_1' ), $label );
		}

		// Valid multi-host subpath + custom port resolves cleanly for both repository and webhook URLs.
		$self_hosted = new ProviderRegistry(
			array(
				$this->provider(
					'gl',
					'https://gitlab.com/',
					'https://GIT.INTERNAL.TEST:8443/gitlab/group/team/repo',
					'https://GIT.INTERNAL.TEST:443/gitlab/group/team/repo/-/hooks'
				),
			)
		);
		self::assertSame(
			'https://git.internal.test:8443/gitlab/group/team/repo',
			$self_hosted->resolve_repository_web_url( 'gl', 'group/team/repo', '77', 'cred_1' )
		);
		self::assertSame(
			'https://git.internal.test/gitlab/group/team/repo/-/hooks',
			$self_hosted->resolve_repository_webhook_settings_url( 'gl', 'group/team/repo', '77', 'cred_1' )
		);

		// Provider without RepositoryWebUrlResolver falls back to ProviderMetadata::$repository_url_base and webhook policy.
		$legacy = new ProviderRegistry( array( $this->non_resolver_provider( 'bb', 'https://bitbucket.org/' ) ) );
		self::assertSame(
			'https://bitbucket.org/acme/plugin',
			$legacy->resolve_repository_web_url( 'bb', 'acme/plugin' )
		);
		self::assertSame(
			'https://bitbucket.org/acme/plugin/admin/webhooks',
			$legacy->resolve_repository_webhook_settings_url( 'bb', 'acme/plugin' )
		);
	}

	public function test_blueprint_verifier_honors_resolver_and_skips_web_url_when_resolver_returns_null(): void {
		$null_registry   = new ProviderRegistry( array( $this->provider( 'gl', 'https://gitlab.com/', null ) ) );
		$custom_registry = new ProviderRegistry(
			array( $this->provider( 'gl', 'https://gitlab.com/', 'https://git.internal.test:8443/gitlab/group/team/plugin' ) )
		);

		$blueprint = new BlueprintPackage( 'plugin', 'plugin/plugin.php', 'Plugin', 'gl', '77', 'group/team/plugin', 'main', null );
		$plan_item = new BlueprintPlanItem( $blueprint, TargetPackageAction::INSTALL, TargetPackageReason::NONE );

		$secrets         = new SecretsFile( null, array() );
		$custom_verifier = new BlueprintRepositoryVerifier( $custom_registry, $secrets );
		self::assertSame(
			'https://git.internal.test:8443/gitlab/group/team/plugin',
			$custom_verifier->resolve_repository_web_url( 'gl', 'group/team/plugin', '77', 'cred_1' )
		);
		$custom_verified = $custom_verifier->verify( $plan_item, null, null );
		self::assertSame( 'https://git.internal.test:8443/gitlab/group/team/plugin', $custom_verified->verified_web_url );

		$null_verifier = new BlueprintRepositoryVerifier( $null_registry, $secrets );
		self::assertNull( $null_verifier->resolve_repository_web_url( 'gl', 'group/team/plugin', '77', 'cred_1' ) );
		$null_verified = $null_verifier->verify( $plan_item, null, null );
		self::assertNull( $null_verified->verified_web_url );

		// views/packages/edit.php guards the repository link on empty $repository_url (not just $stored_repository_url_base).
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local template source file for contract assertion.
		$edit_view = file_get_contents( dirname( __DIR__, 2 ) . '/views/packages/edit.php' );
		self::assertIsString( $edit_view );
		self::assertStringContainsString( "if ( \$provider_unavailable || '' === trim( \$repository_url ) )", $edit_view );
	}

	public function test_bound_credential_store_exposes_temporary_profiles_while_saved_profiles_omit_them(): void {
		$policies = new ProviderSecretPolicyCatalog();
		$policies->register(
			ProviderCode::parse( 'gl' ),
			new StandardCredentialPolicy(
				ProviderCode::parse( 'gl' ),
				array(
					new CredentialKindMetadata(
						'pat',
						'Personal access token',
						'Token',
						fields: array(
							new CredentialFieldMetadata( 'host_url', 'Host URL', required: true, type: 'url', host_determining: true ),
						)
					),
				)
			),
			null
		);

		$tmp_dir  = sys_get_temp_dir() . '/ran-booster-b16-test-' . bin2hex( random_bytes( 6 ) );
		$tmp_path = $tmp_dir . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp directory for SecretsFile unit test.
		mkdir( $tmp_dir, 0700, true );
		try {
			$secrets = new SecretsFile( $tmp_path, array(), $policies, new \RAN\Tests\Secrets\InMemorySiteKeyStore( $tmp_path ) );
			$secrets->with_temporary_credential(
				'gl',
				array(
					'label'         => 'Temp host token',
					'kind'          => 'pat',
					'configuration' => array( 'host_url' => 'https://git.internal.test/gitlab' ),
				),
				'glpat-temporary-canary',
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

	private function provider(
		string $code,
		string $base_url,
		string|RuntimeException|null $web_url_result,
		string|RuntimeException|null $webhook_url_result = null
	): RepositoryProvider {
		$metadata = new ProviderMetadata(
			ProviderCode::parse( $code ),
			'GitLab',
			$base_url,
			'Group'
		);

		return new class( $metadata, $web_url_result, $webhook_url_result ) implements RepositoryProvider, RepositoryWebUrlResolver, WebhookNormalizer {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct(
				private ProviderMetadata $metadata,
				private string|RuntimeException|null $web_url_result,
				private string|RuntimeException|null $webhook_url_result
			) {}

			public function get_metadata(): ProviderMetadata {
				return $this->metadata;
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return new RepositoryDescriptor(
					$this->metadata->code,
					$request->locator,
					'plugin',
					'77',
					false,
					'main',
					$request->credential_id
				);
			}

			public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
				unset( $request );
				throw new RuntimeException( 'Unused.' );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				return WebhookEnvelope::probe( '77' );
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return new StandardWebhookPolicy(
					$this->metadata->code,
					array( 'X-Gitlab-Event' ),
					'X-Gitlab-Token',
					static fn ( string $locator ): bool => '' !== $locator,
					settings_url: static fn ( string $locator ): string => 'https://gitlab.com/' . $locator . '/-/hooks'
				);
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, 'test.ok', 'OK', 'OK' );
			}

			public function repository_web_url( string $locator, string $provider_repository_id = '', ?string $credential_id = null ): ?string {
				unset( $locator, $provider_repository_id, $credential_id );
				if ( $this->web_url_result instanceof RuntimeException ) {
					throw $this->web_url_result;
				}
				return $this->web_url_result;
			}

			public function repository_webhook_settings_url( string $locator, string $provider_repository_id = '', ?string $credential_id = null ): ?string {
				unset( $locator, $provider_repository_id, $credential_id );
				if ( $this->webhook_url_result instanceof RuntimeException ) {
					throw $this->webhook_url_result;
				}
				return $this->webhook_url_result;
			}
		};
	}

	private function non_resolver_provider( string $code, string $base_url ): RepositoryProvider {
		$metadata = new ProviderMetadata(
			ProviderCode::parse( $code ),
			'Bitbucket',
			$base_url,
			'Workspace'
		);

		return new class( $metadata ) implements RepositoryProvider, WebhookNormalizer {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private ProviderMetadata $metadata ) {}

			public function get_metadata(): ProviderMetadata {
				return $this->metadata;
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return new RepositoryDescriptor( $this->metadata->code, $request->locator, 'plugin', 'bb-1', false, 'main', $request->credential_id );
			}

			public function prepare_archive( \RAN\RepositoryProvider\ArchiveRequest $request ): \RAN\RepositoryProvider\PreparedArchive {
				unset( $request );
				throw new RuntimeException( 'Unused.' );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				return WebhookEnvelope::probe( 'bb-1' );
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return new StandardWebhookPolicy(
					$this->metadata->code,
					array( 'X-Event-Key' ),
					'X-Hub-Signature',
					static fn ( string $locator ): bool => '' !== $locator,
					settings_url: static fn ( string $locator ): string => 'https://bitbucket.org/' . $locator . '/admin/webhooks'
				);
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, 'test.ok', 'OK', 'OK' );
			}
		};
	}
}
