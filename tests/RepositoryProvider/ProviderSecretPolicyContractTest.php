<?php
/**
 * Contract tests for repository provider secret policies, atomic registration, and redaction.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

// Direct local filesystem operations verify sidecar policy and deactivation behavior.

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\InvalidProviderPolicy;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use ReflectionClass;
use RuntimeException;

/**
 * Verifies provider secret-policy registration atomicity, redaction, identity freezing, and sidecar boundaries.
 */
final class ProviderSecretPolicyContractTest extends TestCase {

	public function test_policy_failure_leaves_both_registry_and_catalog_unchanged(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$code     = ProviderCode::parse( 'atomic-fixture' );
		$provider = $this->create_atomic_policy_provider(
			$code,
			new ExternalFixtureCredentialPolicy( $code ),
			new InertWebhookPolicy( ProviderCode::parse( 'gh' ) )
		);

		try {
			$registry->register( $provider );
			self::fail( 'A mismatched webhook policy must reject registration.' );
		} catch ( InvalidProviderPolicy ) {
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_credential_policy_unavailable( $catalog, $code );
		$this->assert_webhook_policy_unavailable( $catalog, $code );
		$this->assert_valid_same_code_retry( $registry, $catalog, $code );
	}

	public function test_credential_policy_identity_failure_is_redacted_and_atomic(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$code     = ProviderCode::parse( 'atomic-fixture' );
		$policy   = $this->createStub( ProviderCredentialPolicy::class );
		$policy->method( 'get_provider' )->willThrowException( new RuntimeException( 'credential-policy-token-canary' ) );
		$provider = $this->create_atomic_policy_provider( $code, $policy, new InertWebhookPolicy( $code ) );

		try {
			$registry->register( $provider );
			self::fail( 'A failing credential-policy identity must reject registration.' );
		} catch ( InvalidProviderPolicy $exception ) {
			self::assertSame( 'The provider credential policy is unavailable.', $exception->getMessage() );
			self::assertStringNotContainsString( 'canary', $exception->getMessage() );
			self::assertNull( $exception->getPrevious() );
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_credential_policy_unavailable( $catalog, $code );
		$this->assert_webhook_policy_unavailable( $catalog, $code );
		$this->assert_valid_same_code_retry( $registry, $catalog, $code );
	}

	public function test_webhook_policy_identity_failure_is_redacted_and_atomic(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$code     = ProviderCode::parse( 'atomic-fixture' );
		$policy   = $this->createStub( ProviderWebhookPolicy::class );
		$policy->method( 'get_provider' )->willThrowException( new RuntimeException( 'webhook-policy-path-canary' ) );
		$provider = $this->create_atomic_policy_provider( $code, new ExternalFixtureCredentialPolicy( $code ), $policy );

		try {
			$registry->register( $provider );
			self::fail( 'A failing webhook-policy identity must reject registration.' );
		} catch ( InvalidProviderPolicy $exception ) {
			self::assertSame( 'The provider webhook policy is unavailable.', $exception->getMessage() );
			self::assertStringNotContainsString( 'canary', $exception->getMessage() );
			self::assertNull( $exception->getPrevious() );
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_credential_policy_unavailable( $catalog, $code );
		$this->assert_webhook_policy_unavailable( $catalog, $code );
		$this->assert_valid_same_code_retry( $registry, $catalog, $code );
	}

	public function test_webhook_metadata_without_the_optional_capability_is_rejected(): void {
		$code     = ProviderCode::parse( 'missing-webhook' );
		$provider = new class( $code ) implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			public function __construct( private readonly ProviderCode $code ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					$this->code,
					'Missing webhook',
					'https://example.test/',
					'Owner',
					new ProviderAdminMetadata(
						array(),
						array( new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository' ) )
					)
				);
			}
		};
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );

		try {
			$registry->register( $provider );
			self::fail( 'Webhook metadata without a webhook policy must be rejected.' );
		} catch ( InvalidProviderPolicy ) {
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_webhook_policy_unavailable( $catalog, $code );
		$this->assert_valid_same_code_retry( $registry, $catalog, $code );
	}

	public function test_credential_metadata_without_the_optional_policy_is_rejected_atomically(): void {
		$code     = ProviderCode::parse( 'missing-credential' );
		$provider = new class( $code ) implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			public function __construct( private readonly ProviderCode $code ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					$this->code,
					'Missing credential policy',
					'https://example.test/',
					'Owner',
					new ProviderAdminMetadata(
						array( new CredentialKindMetadata( 'api-key', 'API key', 'API key', '' ) ),
						array()
					)
				);
			}
		};
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );

		try {
			$registry->register( $provider );
			self::fail( 'Credential metadata without a credential policy must be rejected.' );
		} catch ( InvalidProviderPolicy ) {
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_credential_policy_unavailable( $catalog, $code );
		$this->assert_valid_same_code_retry( $registry, $catalog, $code );
	}

	public function test_external_provider_without_webhooks_builds_settings_and_manual_deployment_state(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$secrets  = new SecretsFile( '/path/that/does/not/exist.php', array(), $catalog );
		$provider = null;
		$registry = $this->create_credential_registry( $catalog, $secrets );
		$registry->register_with_credential_store(
			'fixture',
			self::provider_factory(
				static function ( ProviderCredentialStore $credentials ) use ( &$provider ): ExternalFixtureProvider {
					$provider = new ExternalFixtureProvider( 'fixture', $credentials );

					return $provider;
				}
			)
		);
		$settings = ( new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore()
		) )->build( 'fixture' );

		self::assertInstanceOf( ExternalFixtureProvider::class, $provider );
		self::assertSame( array(), $settings['webhook_profiles'] );
		self::assertFalse( $settings['provider']['capabilities']['webhooks'] );
		self::assertFalse( ( new ReflectionClass( $provider ) )->implementsInterface( WebhookNormalizer::class ) );
	}

	public function test_credential_store_factory_failures_are_redacted_and_leave_registration_unchanged(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = $this->create_credential_registry(
			$catalog,
			null,
			static function (): ProviderCredentialStore {
				throw new RuntimeException( 'credential-store-token-canary' );
			}
		);

		try {
			$registry->register_with_credential_store(
				'fixture',
				self::provider_factory(
					static fn ( ProviderCredentialStore $credentials ): ExternalFixtureProvider => new ExternalFixtureProvider( 'fixture', $credentials )
				)
			);
			self::fail( 'A failing internal store factory must reject registration.' );
		} catch ( InvalidProviderPolicy $exception ) {
			self::assertStringNotContainsString( 'canary', $exception->getMessage() );
			self::assertNull( $exception->getPrevious() );
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_valid_same_code_retry( $registry, $catalog, ProviderCode::parse( 'fixture' ) );
	}

	public function test_external_provider_factory_failures_are_redacted_and_leave_registration_unchanged(): void {
		$catalog     = new ProviderSecretPolicyCatalog();
		$registry    = $this->create_credential_registry( $catalog );
		$capture_dir = sys_get_temp_dir() . '/ran-booster-provider-factory-log-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable log capture fixture.
		self::assertTrue( mkdir( $capture_dir, 0700 ) );
		$capture = new TemporaryDebugCapture( $capture_dir . '/secrets.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );

		try {
			try {
				$registry->register_with_credential_store(
					'fixture',
					self::provider_factory(
						static function (): RepositoryProvider {
							throw new RuntimeException( 'provider-factory-path-canary' );
						}
					)
				);
				self::fail( 'A failing external provider factory must reject registration.' );
			} catch ( InvalidProviderPolicy $exception ) {
				self::assertStringNotContainsString( 'canary', $exception->getMessage() );
				self::assertNull( $exception->getPrevious() );
				self::assertSame( array(), $registry->all() );
			}

			$lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertCount( 1, $lines );
			self::assertStringContainsString( '"step":"provider_factory"', $lines[0] );
			self::assertStringContainsString( '"provider":"fixture"', $lines[0] );
			self::assertStringContainsString( '"provider_source":"addon"', $lines[0] );
			self::assertStringNotContainsString( 'canary', $lines[0] );
			self::assertStringNotContainsString( __FILE__, $lines[0] );
		} finally {
			BoosterLogger::configure_capture( null );
			$capture->delete();
			$this->remove_path( $capture_dir );
		}

		$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ) );
		$this->assert_valid_same_code_retry( $registry, $catalog, ProviderCode::parse( 'fixture' ) );
	}

	public function test_provider_metadata_failure_leaves_catalog_and_registry_retryable(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = $this->create_credential_registry( $catalog );
		$provider = $this->create_exploding_metadata_provider( 'provider-metadata-token-canary' );

		try {
			$registry->register_with_credential_store(
				'fixture',
				self::provider_factory( static fn (): RepositoryProvider => $provider )
			);
			self::fail( 'A provider with unavailable metadata must be rejected.' );
		} catch ( InvalidProviderPolicy $exception ) {
			self::assertStringNotContainsString( 'canary', $exception->getMessage() );
			self::assertNull( $exception->getPrevious() );
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ) );
		$this->assert_valid_same_code_retry( $registry, $catalog, ProviderCode::parse( 'fixture' ) );
	}

	public function test_direct_registration_metadata_failure_is_redacted_and_retryable(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$provider = $this->create_exploding_metadata_provider( 'direct-provider-metadata-token-canary' );

		try {
			$registry->register( $provider );
			self::fail( 'Unavailable metadata must reject direct registration.' );
		} catch ( InvalidProviderPolicy $exception ) {
			self::assertSame( 'Repository provider metadata could not be supplied.', $exception->getMessage() );
			self::assertStringNotContainsString( 'canary', $exception->getMessage() );
			self::assertNull( $exception->getPrevious() );
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ) );
		$this->assert_webhook_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ) );
		$this->assert_valid_same_code_retry( $registry, $catalog, ProviderCode::parse( 'fixture' ) );
	}

	public function test_provider_factory_cannot_read_credentials_before_policy_registration(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = $this->create_credential_registry( $catalog );

		try {
			$registry->register_with_credential_store(
				'fixture',
				self::provider_factory(
					static function ( ProviderCredentialStore $credentials ): ExternalFixtureProvider {
						$credentials->credential_material();

						return new ExternalFixtureProvider( 'fixture', $credentials );
					}
				)
			);
			self::fail( 'Credential reads during provider construction must be rejected.' );
		} catch ( InvalidProviderPolicy $exception ) {
			self::assertSame( 'The provider factory returned an invalid provider.', $exception->getMessage() );
			self::assertNull( $exception->getPrevious() );
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ) );
		$this->assert_valid_same_code_retry( $registry, $catalog, ProviderCode::parse( 'fixture' ) );
	}

	public function test_requested_provider_code_is_checked_before_issuing_credentials(): void {
		$issued   = 0;
		$catalog  = new ProviderSecretPolicyCatalog();
		$secrets  = new SecretsFile( '/path/that/does/not/exist.php', array(), $catalog );
		$registry = $this->create_credential_registry(
			$catalog,
			$secrets,
			static function ( ProviderCode $code ) use ( $secrets, &$issued ): ProviderCredentialStore {
				++$issued;

				return $secrets->credentials_for( $code );
			},
			array( new ExternalFixtureProvider( 'fixture' ) )
		);

		$registry->register_with_credential_store(
			'fixture',
			self::provider_factory(
				static fn ( ProviderCredentialStore $credentials ): ExternalFixtureProvider => new ExternalFixtureProvider( 'fixture', $credentials )
			)
		);
		$registry->seal();

		self::assertSame( 0, $issued );
		self::assertSame( array(), $registry->all() );
		self::assertArrayHasKey( 'fixture', $registry->conflicted_providers() );
		$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ) );
	}

	public function test_sealed_credential_registration_rejects_before_either_factory_runs(): void {
		$credential_store_calls = 0;
		$provider_calls         = 0;
		$catalog                = new ProviderSecretPolicyCatalog();
		$registry               = $this->create_credential_registry(
			$catalog,
			null,
			static function () use ( &$credential_store_calls ): ProviderCredentialStore {
				++$credential_store_calls;

				throw new RuntimeException( 'The credential-store factory must not run after sealing.' );
			}
		);
		$registry->seal();

		try {
			$registry->register_with_credential_store(
				'fixture',
				self::provider_factory(
					static function ( ProviderCredentialStore $credentials ) use ( &$provider_calls ): RepositoryProvider {
						++$provider_calls;

						return new ExternalFixtureProvider( 'fixture', $credentials );
					}
				)
			);
			self::fail( 'A sealed registry must reject credential registration.' );
		} catch ( LogicException $exception ) {
			self::assertSame( 'Repository provider registration is closed.', $exception->getMessage() );
			self::assertSame( 0, $credential_store_calls );
			self::assertSame( 0, $provider_calls );
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ) );
		$this->assert_webhook_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ) );
	}

	public function test_provider_factory_identity_mismatch_leaves_catalog_and_registry_unchanged(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = $this->create_credential_registry( $catalog );

		try {
			$registry->register_with_credential_store(
				'fixture',
				self::provider_factory(
					static fn ( ProviderCredentialStore $credentials ): ExternalFixtureProvider => new ExternalFixtureProvider( 'other-fixture', $credentials )
				)
			);
			self::fail( 'A mismatched provider factory must reject registration.' );
		} catch ( InvalidProviderPolicy ) {
			self::assertSame( array(), $registry->all() );
		}

		$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ) );
		$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'other-fixture' ) );
		$this->assert_valid_same_code_retry( $registry, $catalog, ProviderCode::parse( 'fixture' ) );
	}

	public function test_provider_metadata_is_captured_once_before_atomic_registration(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = $this->create_credential_registry( $catalog );
		$provider = new class() implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use SuppliesProviderDiagnostics;

			public int $metadata_calls = 0;

			public function get_metadata(): ProviderMetadata {
				++$this->metadata_calls;
				$code = 1 === $this->metadata_calls ? 'fixture' : 'other-fixture';

				return new ProviderMetadata(
					ProviderCode::parse( $code ),
					'Alternating fixture',
					'https://example.test/',
					'Owner',
					new ProviderAdminMetadata(
						array( new CredentialKindMetadata( 'api-key', 'API key', 'API key', '', array() ) ),
						array()
					)
				);
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return new ExternalFixtureCredentialPolicy( ProviderCode::parse( 'fixture' ) );
			}
		};

		$registry->register_with_credential_store(
			'fixture',
			self::provider_factory( static fn (): RepositoryProvider => $provider )
		);

		self::assertSame( 1, $provider->metadata_calls );
		self::assertSame( $provider, $registry->get( 'fixture' ) );
		self::assertArrayNotHasKey( 'other-fixture', $registry->all() );
		self::assertSame( 'fixture', $registry->metadata()['fixture']->code->value );
		self::assertSame( 1, $provider->metadata_calls );
		self::assertSame( 'fixture', $catalog->credential_policy( 'fixture' )->get_provider()->value );
		$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'other-fixture' ) );
	}

	public function test_credential_policy_identity_is_frozen_at_registration(): void {
		$path     = sys_get_temp_dir() . '/ran-booster-policy-drift-' . bin2hex( random_bytes( 8 ) ) . '.php';
		$catalog  = new ProviderSecretPolicyCatalog();
		$policy   = new class() implements ProviderCredentialPolicy {
			public int $provider_calls = 0;

			public function get_provider(): ProviderCode {
				++$this->provider_calls;

				return ProviderCode::parse( 1 === $this->provider_calls ? 'fixture' : 'other-fixture' );
			}

			public function normalize_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] mixed $secret ): array {
				return array(
					'label'         => is_string( $metadata['label'] ?? null ) ? $metadata['label'] : 'Fixture',
					'kind'          => 'api-key',
					'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
					'secret'        => is_string( $secret ) ? $secret : '',
				);
			}

			public function get_constant_names(): array {
				return array();
			}

			public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
				unset( $constants );

				return null;
			}

			public function validate_submitted_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void {
				unset( $metadata, $secret );
			}
		};
		$provider = new class( $policy ) implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use SuppliesProviderDiagnostics;

			public function __construct( private readonly ProviderCredentialPolicy $policy ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( 'fixture' ),
					'Mutable policy fixture',
					'https://example.test/',
					'Owner',
					new ProviderAdminMetadata(
						array( new CredentialKindMetadata( 'api-key', 'API key', 'API key', '', array() ) ),
						array()
					)
				);
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}
		};
		$registry = new ProviderRegistry( array( $provider ), $catalog );
		$secrets  = SecretsFileTestFactory::create( $path, array(), $catalog );

		try {
			$secrets->save_credential(
				'fixture',
				'fixture_primary',
				array(
					'label'         => 'Fixture primary',
					'kind'          => 'api-key',
					'configuration' => array(),
				),
				'fixture-secret-canary'
			);

			self::assertSame( 1, $policy->provider_calls );
			self::assertArrayHasKey( 'fixture_primary', $secrets->credential_profiles( 'fixture' ) );
			$this->assert_credential_policy_unavailable( $catalog, ProviderCode::parse( 'other-fixture' ) );
			self::assertSame( $provider, $registry->get( 'fixture' ) );
		} finally {
			$this->remove_path( $path );
			$this->remove_path( $path . '.lock' );
		}
	}

	public function test_unknown_provider_access_fails_before_sidecar_inclusion(): void {
		$path = sys_get_temp_dir() . '/ran-booster-explosive-' . bin2hex( random_bytes( 8 ) ) . '.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only the local test-owned fixture bytes exercised by this contract.
		file_put_contents( $path, "<?php throw new \\RuntimeException('explosive-sidecar-include');" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The test controls the local fixture permissions at the secrets boundary.
		chmod( $path, 0600 );

		try {
			$secrets = new SecretsFile( $path, array(), ShippedSecretPolicyCatalog::create() );
			$secrets->credential_profiles( 'fixture' );
			self::fail( 'An unsupported provider must fail before the sidecar is included.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Credential provider is not supported.', $exception->getMessage() );
		} finally {
			$this->remove_path( $path );
		}
	}

	public function test_deactivated_provider_records_remain_opaque_while_shipped_records_stay_usable(): void {
		$path           = sys_get_temp_dir() . '/ran-booster-deactivated-' . bin2hex( random_bytes( 8 ) ) . '.php';
		$active_catalog = ShippedSecretPolicyCatalog::create();
		$active_secrets = SecretsFileTestFactory::create( $path, array(), $active_catalog );
		$registry       = $this->create_credential_registry( $active_catalog, $active_secrets );
		$registry->register_with_credential_store(
			'fixture',
			self::provider_factory(
				static fn ( ProviderCredentialStore $credentials ): ExternalFixtureProvider => new ExternalFixtureProvider( 'fixture', $credentials )
			)
		);

		try {
			$active_secrets->save_credential(
				'fixture',
				'fixture_primary',
				array(
					'label'         => 'Fixture primary',
					'kind'          => 'api-key',
					'configuration' => array( 'tenant' => 'ran-lab' ),
				),
				'fixture-secret-canary'
			);
			$active_secrets->save_credential(
				'gh',
				'github_primary',
				array(
					'label'         => 'GitHub primary',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => '' ),
				),
				'github-secret-canary'
			);
			$before = $active_secrets->credential_material( 'fixture', 'fixture_primary' );

			$deactivated = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );
			$material    = $deactivated->credential_material( 'gh', 'github_primary' );
			self::assertNotNull( $material );
			self::assertSame( 'github-secret-canary', $material['secret'] );
			$deactivated->save_credential(
				'gh',
				'github_primary',
				array(
					'label'         => 'GitHub renamed',
					'kind'          => 'classic',
					'configuration' => array( 'owner' => '' ),
				),
				null
			);
			$reactivated = SecretsFileTestFactory::create( $path, array(), $active_catalog );
			$after       = $reactivated->credential_material( 'fixture', 'fixture_primary' );

			self::assertSame( $before, $after );
			self::assertSame( 'GitHub renamed', $deactivated->credential_profiles( 'gh' )['github_primary']['label'] );
		} finally {
			$this->remove_path( $path );
			$this->remove_path( $path . '.lock' );
		}
	}

	public function test_webhook_request_retains_only_provider_declared_headers_and_bounds_policy_size(): void {
		$request = new WebhookRequest(
			ProviderCode::parse( 'gh' ),
			'{}',
			array(
				'X-GitHub-Event' => 'push',
				'X-Event-Key'    => 'repo:push',
				'Authorization'  => 'Bearer canary',
			),
			array( 'x-github-event' )
		);

		self::assertSame( 'push', $request->get_header( 'x-github-event' ) );
		self::assertNull( $request->get_header( 'x-event-key' ) );
		self::assertNull( $request->get_header( 'authorization' ) );

		$this->expectException( InvalidArgumentException::class );

		new WebhookRequest(
			ProviderCode::parse( 'gh' ),
			'{}',
			array(),
			array_map( static fn ( int $index ): string => 'x-provider-' . $index, range( 1, 17 ) )
		);
	}

	public function test_webhook_policy_cannot_retain_universal_sensitive_headers(): void {
		$this->expectException( InvalidArgumentException::class );

		new WebhookRequest(
			ProviderCode::parse( 'gh' ),
			'{}',
			array( 'Authorization' => 'Bearer canary' ),
			array( 'authorization' )
		);
	}

	/**
	 * @param iterable<RepositoryProvider> $providers
	 */
	private function create_credential_registry(
		ProviderSecretPolicyCatalog $catalog,
		?SecretsFile $secrets = null,
		?callable $credential_store_factory = null,
		iterable $providers = array()
	): ProviderRegistry {
		$secrets ??= new SecretsFile( '/path/that/does/not/exist.php', array(), $catalog );

		return new ProviderRegistry(
			$providers,
			$catalog,
			$credential_store_factory ?? static fn ( ProviderCode $code ): ProviderCredentialStore => $secrets->credentials_for( $code ),
			static fn (): AuthenticatedWebhookDeliveryEvidenceReader => new EmptyAuthenticatedWebhookDeliveryEvidenceReader()
		);
	}

	/**
	 * @param \Closure(ProviderCredentialStore): RepositoryProvider $build
	 * @return \Closure(ProviderCredentialStore, AuthenticatedWebhookDeliveryEvidenceReader, ProviderRegistrationContext): RepositoryProvider
	 */
	private static function provider_factory( \Closure $build ): \Closure {
		return static function (
			ProviderCredentialStore $credentials,
			AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
			ProviderRegistrationContext $registration_context
		) use ( $build ): RepositoryProvider {
			unset( $delivery_evidence, $registration_context );

			return $build( $credentials );
		};
	}

	private function create_atomic_policy_provider(
		ProviderCode $code,
		ProviderCredentialPolicy $credential_policy,
		ProviderWebhookPolicy $webhook_policy
	): RepositoryProvider {
		return new class( $code, $credential_policy, $webhook_policy ) implements RepositoryProvider, ProviderCredentialPolicySupplier, WebhookNormalizer {
			use SuppliesProviderDiagnostics;

			public function __construct(
				private readonly ProviderCode $code,
				private readonly ProviderCredentialPolicy $credential_policy,
				private readonly ProviderWebhookPolicy $webhook_policy
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'Atomic fixture', 'https://example.test/', 'Owner' );
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->credential_policy;
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return $this->webhook_policy;
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return new ProviderDiagnosticResult(
					ProviderDiagnosticResult::WARNING,
					'test.webhook.delivery_unverified',
					'Test webhook delivery is not verified.',
					'Use a provider test delivery.'
				);
			}

			public function normalize_webhook( #[\SensitiveParameter] WebhookRequest $request ): WebhookEnvelope {
				unset( $request );

				return WebhookEnvelope::ignored();
			}
		};
	}

	private function create_exploding_metadata_provider( string $message ): RepositoryProvider {
		return new class( $message ) implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			public function __construct( private readonly string $message ) {
			}

			public function get_metadata(): ProviderMetadata {
				throw new RuntimeException( $this->message );
			}
		};
	}

	private function remove_path( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only test-owned disposable fixtures during cleanup.
			unlink( $path );
			return;
		}

		if ( ! is_dir( $path ) ) {
			return;
		}

		$entries = scandir( $path );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$this->remove_path( $path . '/' . $entry );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only test-owned disposable directories during cleanup.
		rmdir( $path );
	}

	private function assert_credential_policy_unavailable( ProviderSecretPolicyCatalog $catalog, ProviderCode $code ): void {
		try {
			$catalog->credential_policy( $code );
			self::fail( 'Credential policy catalog must remain unchanged.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Credential provider is not supported.', $exception->getMessage() );
		}
	}

	private function assert_webhook_policy_unavailable( ProviderSecretPolicyCatalog $catalog, ProviderCode $code ): void {
		try {
			$catalog->webhook_policy( $code );
			self::fail( 'Webhook policy catalog must remain unchanged.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Webhook provider is not supported.', $exception->getMessage() );
		}
	}

	private function assert_valid_same_code_retry(
		ProviderRegistry $registry,
		ProviderSecretPolicyCatalog $catalog,
		ProviderCode $code
	): void {
		$provider = new ExternalFixtureProvider( $code->value );
		$registry->register( $provider );

		self::assertSame( $provider, $registry->get( $code ) );
		self::assertSame( $code->value, $catalog->credential_policy( $code )->get_provider()->value );
	}
}
