<?php
/**
 * Contract tests for repository provider secret policies, atomic registration, and redaction.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

// Direct local filesystem operations verify sidecar policy and deactivation behavior.

use Closure;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderSettingsPresenter;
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
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Tests\Support\StubRepositoryProvider;
use RAN\Tests\Support\TempDirectoryTrait;
use ReflectionClass;
use RuntimeException;

/**
 * Verifies provider secret-policy registration atomicity, redaction, identity freezing, and sidecar boundaries.
 */
final class ProviderSecretPolicyContractTest extends TestCase {
	use AssertsExceptions;
	use CapturesBoosterLog;
	use TempDirectoryTrait;

	#[After]
	protected function cleanup_log_capture(): void {
		$this->stop_log_capture();
	}

	#[TestWith( array( 'mismatched_webhook', 'atomic-fixture', null, true, true ) )]
	#[TestWith( array( 'credential_identity', 'atomic-fixture', 'The provider credential policy is unavailable.', true, true ) )]
	#[TestWith( array( 'webhook_identity', 'atomic-fixture', 'The provider webhook policy is unavailable.', true, true ) )]
	#[TestWith( array( 'webhook_metadata_only', 'missing-webhook', null, false, true ) )]
	#[TestWith( array( 'credential_metadata_only', 'missing-credential', null, true, false ) )]
	#[TestWith( array( 'metadata_failure', 'fixture', 'Repository provider metadata could not be supplied.', true, true ) )]
	public function test_direct_registration_failures_are_redacted_atomic_and_retryable(
		string $scenario,
		string $provider_code,
		?string $expected_message,
		bool $check_credential_policy,
		bool $check_webhook_policy
	): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$code     = ProviderCode::parse( $provider_code );
		$provider = $this->build_direct_failure_provider( $scenario, $code );

		$exception = self::assert_throws(
			InvalidProviderPolicy::class,
			static fn () => $registry->register( $provider ),
			'Invalid direct registration must be rejected.',
			$expected_message
		);

		if ( null !== $expected_message ) {
			self::assertStringNotContainsString( 'canary', $exception->getMessage() );
			self::assertNull( $exception->getPrevious() );
		}
		self::assertSame( array(), $registry->all() );
		if ( $check_credential_policy ) {
			$this->assert_policy_unavailable( $catalog, $code, 'credential' );
		}
		if ( $check_webhook_policy ) {
			$this->assert_policy_unavailable( $catalog, $code, 'webhook' );
		}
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

	#[TestWith( array( 'store_factory_failure', null, false, null ) )]
	#[TestWith( array( 'metadata_failure', null, true, null ) )]
	#[TestWith( array( 'early_credential_read', 'The provider factory returned an invalid provider.', true, null ) )]
	#[TestWith( array( 'identity_mismatch', null, true, 'other-fixture' ) )]
	public function test_credential_store_registration_failures_are_redacted_and_retryable(
		string $scenario,
		?string $expected_message,
		bool $check_fixture_policy,
		?string $extra_unavailable_code
	): void {
		$catalog       = new ProviderSecretPolicyCatalog();
		$store_factory = 'store_factory_failure' === $scenario
			? static fn (): ProviderCredentialStore => throw new RuntimeException( 'credential-store-token-canary' )
			: null;
		$registry      = $this->create_credential_registry( $catalog, null, $store_factory );
		$factory       = match ( $scenario ) {
			'metadata_failure'      => static fn (): RepositoryProvider => new StubRepositoryProvider( static fn (): ProviderMetadata => throw new RuntimeException( 'provider-metadata-token-canary' ) ),
			'early_credential_read' => static function ( ProviderCredentialStore $credentials ): ExternalFixtureProvider {
				$credentials->credential_material();

				return new ExternalFixtureProvider( 'fixture', $credentials );
			},
			'identity_mismatch'     => static fn ( ProviderCredentialStore $credentials ): ExternalFixtureProvider => new ExternalFixtureProvider( 'other-fixture', $credentials ),
			default                 => static fn ( ProviderCredentialStore $credentials ): ExternalFixtureProvider => new ExternalFixtureProvider( 'fixture', $credentials ),
		};

		$exception = self::assert_throws(
			InvalidProviderPolicy::class,
			static fn () => $registry->register_with_credential_store( 'fixture', self::provider_factory( $factory ) ),
			'Invalid credential-store registration must be rejected.',
			$expected_message
		);

		self::assertStringNotContainsString( 'canary', $exception->getMessage() );
		if ( 'identity_mismatch' !== $scenario ) {
			self::assertNull( $exception->getPrevious() );
		}
		self::assertSame( array(), $registry->all() );
		if ( $check_fixture_policy ) {
			$this->assert_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ), 'credential' );
		}
		if ( null !== $extra_unavailable_code ) {
			$this->assert_policy_unavailable( $catalog, ProviderCode::parse( $extra_unavailable_code ), 'credential' );
		}
		$this->assert_valid_same_code_retry( $registry, $catalog, ProviderCode::parse( 'fixture' ) );
	}

	public function test_external_provider_factory_failures_are_redacted_and_leave_registration_unchanged(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = $this->create_credential_registry( $catalog );
		$this->start_log_capture();

		$exception = self::assert_throws(
			InvalidProviderPolicy::class,
			static fn () => $registry->register_with_credential_store(
				'fixture',
				self::provider_factory( static fn (): RepositoryProvider => throw new RuntimeException( 'provider-factory-path-canary' ) )
			),
			'A failing external provider factory must reject registration.'
		);
		self::assertStringNotContainsString( 'canary', $exception->getMessage() );
		self::assertNull( $exception->getPrevious() );
		self::assertSame( array(), $registry->all() );

		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"step":"provider_factory"', $lines[0] );
		self::assertStringContainsString( '"provider":"fixture"', $lines[0] );
		self::assertStringContainsString( '"provider_source":"addon"', $lines[0] );
		self::assertStringNotContainsString( 'canary', $lines[0] );
		self::assertStringNotContainsString( __FILE__, $lines[0] );

		$this->assert_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ), 'credential' );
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
			self::provider_factory( static fn ( ProviderCredentialStore $credentials ): ExternalFixtureProvider => new ExternalFixtureProvider( 'fixture', $credentials ) )
		);
		$registry->seal();

		self::assertSame( 0, $issued );
		self::assertSame( array(), $registry->all() );
		self::assertArrayHasKey( 'fixture', $registry->conflicted_providers() );
		$this->assert_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ), 'credential' );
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

		self::assert_throws(
			LogicException::class,
			static fn () => $registry->register_with_credential_store(
				'fixture',
				self::provider_factory(
					static function ( ProviderCredentialStore $credentials ) use ( &$provider_calls ): RepositoryProvider {
						++$provider_calls;

						return new ExternalFixtureProvider( 'fixture', $credentials );
					}
				)
			),
			'A sealed registry must reject credential registration.',
			'Repository provider registration is closed.'
		);
		self::assertSame( 0, $credential_store_calls );
		self::assertSame( 0, $provider_calls );
		self::assertSame( array(), $registry->all() );
		$this->assert_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ), 'credential' );
		$this->assert_policy_unavailable( $catalog, ProviderCode::parse( 'fixture' ), 'webhook' );
	}

	public function test_provider_metadata_is_captured_once_before_atomic_registration(): void {
		$catalog        = new ProviderSecretPolicyCatalog();
		$registry       = $this->create_credential_registry( $catalog );
		$metadata_calls = 0;
		$provider       = $this->create_credential_policy_provider(
			static function () use ( &$metadata_calls ): ProviderMetadata {
				++$metadata_calls;

				return self::api_key_metadata( 1 === $metadata_calls ? 'fixture' : 'other-fixture', 'Alternating fixture' );
			},
			new ExternalFixtureCredentialPolicy( ProviderCode::parse( 'fixture' ) )
		);

		$registry->register_with_credential_store( 'fixture', self::provider_factory( static fn (): RepositoryProvider => $provider ) );

		self::assertSame( 1, $metadata_calls );
		self::assertSame( $provider, $registry->get( 'fixture' ) );
		self::assertArrayNotHasKey( 'other-fixture', $registry->all() );
		self::assertSame( 'fixture', $registry->metadata()['fixture']->code->value );
		self::assertSame( 1, $metadata_calls );
		self::assertSame( 'fixture', $catalog->credential_policy( 'fixture' )->get_provider()->value );
		$this->assert_policy_unavailable( $catalog, ProviderCode::parse( 'other-fixture' ), 'credential' );
	}

	public function test_credential_policy_identity_is_frozen_at_registration(): void {
		$path           = $this->make_temp_dir( 'ran-booster-policy-drift-' ) . '/secrets.php';
		$catalog        = new ProviderSecretPolicyCatalog();
		$provider_calls = 0;
		$policy         = $this->createStub( ProviderCredentialPolicy::class );
		$policy->method( 'get_provider' )->willReturnCallback(
			static function () use ( &$provider_calls ): ProviderCode {
				++$provider_calls;

				return ProviderCode::parse( 1 === $provider_calls ? 'fixture' : 'other-fixture' );
			}
		);
		$policy->method( 'normalize_credential' )->willReturnCallback(
			static fn ( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] mixed $secret ): array => array(
				'label'         => is_string( $metadata['label'] ?? null ) ? $metadata['label'] : 'Fixture',
				'kind'          => 'api-key',
				'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
				'secret'        => is_string( $secret ) ? $secret : '',
			)
		);
		$provider = $this->create_credential_policy_provider( self::api_key_metadata( 'fixture', 'Mutable policy fixture' ), $policy );
		$registry = new ProviderRegistry( array( $provider ), $catalog );
		$secrets  = SecretsFileTestFactory::create( $path, array(), $catalog );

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

		self::assertSame( 1, $provider_calls );
		self::assertArrayHasKey( 'fixture_primary', $secrets->credential_profiles( 'fixture' ) );
		$this->assert_policy_unavailable( $catalog, ProviderCode::parse( 'other-fixture' ), 'credential' );
		self::assertSame( $provider, $registry->get( 'fixture' ) );
	}

	public function test_unknown_provider_access_fails_before_sidecar_inclusion(): void {
		$path = $this->make_temp_dir( 'ran-booster-explosive-' ) . '/secrets.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only the local test-owned fixture bytes exercised by this contract.
		file_put_contents( $path, "<?php throw new \\RuntimeException('explosive-sidecar-include');" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The test controls the local fixture permissions at the secrets boundary.
		chmod( $path, 0600 );

		$secrets = new SecretsFile( $path, array(), ShippedSecretPolicyCatalog::create() );
		self::assert_throws(
			RuntimeException::class,
			static fn () => $secrets->credential_profiles( 'fixture' ),
			'An unsupported provider must fail before the sidecar is included.',
			'Credential provider is not supported.'
		);
	}

	public function test_deactivated_provider_records_remain_opaque_while_shipped_records_stay_usable(): void {
		$path           = $this->make_temp_dir( 'ran-booster-deactivated-' ) . '/secrets.php';
		$active_catalog = ShippedSecretPolicyCatalog::create();
		$active_secrets = SecretsFileTestFactory::create( $path, array(), $active_catalog );
		$registry       = $this->create_credential_registry( $active_catalog, $active_secrets );
		$registry->register_with_credential_store(
			'fixture',
			self::provider_factory( static fn ( ProviderCredentialStore $credentials ): ExternalFixtureProvider => new ExternalFixtureProvider( 'fixture', $credentials ) )
		);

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

		self::assertSame( $before, $reactivated->credential_material( 'fixture', 'fixture_primary' ) );
		self::assertSame( 'GitHub renamed', $deactivated->credential_profiles( 'gh' )['github_primary']['label'] );
	}

	public function test_webhook_request_retains_only_provider_declared_headers_and_enforces_policy_bounds(): void {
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

		self::assert_throws(
			InvalidArgumentException::class,
			static fn () => new WebhookRequest(
				ProviderCode::parse( 'gh' ),
				'{}',
				array(),
				array_map( static fn ( int $index ): string => 'x-provider-' . $index, range( 1, 17 ) )
			)
		);
		self::assert_throws(
			InvalidArgumentException::class,
			static fn () => new WebhookRequest(
				ProviderCode::parse( 'gh' ),
				'{}',
				array( 'Authorization' => 'Bearer canary' ),
				array( 'authorization' )
			)
		);
	}

	private function build_direct_failure_provider( string $scenario, ProviderCode $code ): RepositoryProvider {
		if ( 'metadata_failure' === $scenario ) {
			return new StubRepositoryProvider( static fn (): ProviderMetadata => throw new RuntimeException( 'direct-provider-metadata-token-canary' ) );
		}
		if ( 'webhook_metadata_only' === $scenario || 'credential_metadata_only' === $scenario ) {
			$admin = 'webhook_metadata_only' === $scenario
				? new ProviderAdminMetadata( array(), array( new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository' ) ) )
				: new ProviderAdminMetadata( array( new CredentialKindMetadata( 'api-key', 'API key', 'API key', '' ) ), array() );

			return new StubRepositoryProvider( new ProviderMetadata( $code, 'Missing capability', 'https://example.test/', 'Owner', $admin ) );
		}

		$credential_policy = new ExternalFixtureCredentialPolicy( $code );
		$webhook_policy    = new InertWebhookPolicy( $code );
		if ( 'mismatched_webhook' === $scenario ) {
			$webhook_policy = new InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
		} elseif ( 'credential_identity' === $scenario ) {
			$credential_policy = $this->createStub( ProviderCredentialPolicy::class );
			$credential_policy->method( 'get_provider' )->willThrowException( new RuntimeException( 'credential-policy-token-canary' ) );
		} elseif ( 'webhook_identity' === $scenario ) {
			$webhook_policy = $this->createStub( ProviderWebhookPolicy::class );
			$webhook_policy->method( 'get_provider' )->willThrowException( new RuntimeException( 'webhook-policy-path-canary' ) );
		}

		return new class(
			new ProviderMetadata( $code, 'Atomic fixture', 'https://example.test/', 'Owner' ),
			$credential_policy,
			$webhook_policy
		) extends StubRepositoryProvider implements ProviderCredentialPolicySupplier, WebhookNormalizer {
			public function __construct(
				ProviderMetadata $metadata,
				private readonly ProviderCredentialPolicy $credential_policy,
				private readonly ProviderWebhookPolicy $webhook_policy
			) {
				parent::__construct( $metadata );
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->credential_policy;
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return $this->webhook_policy;
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return new ProviderDiagnosticResult( ProviderDiagnosticResult::WARNING, 'test.webhook.delivery_unverified', 'Test webhook delivery is not verified.', 'Use a provider test delivery.' );
			}

			public function normalize_webhook( #[\SensitiveParameter] WebhookRequest $request ): WebhookEnvelope {
				unset( $request );

				return WebhookEnvelope::ignored();
			}
		};
	}

	private static function api_key_metadata( string $code, string $label ): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( $code ),
			$label,
			'https://example.test/',
			'Owner',
			new ProviderAdminMetadata( array( new CredentialKindMetadata( 'api-key', 'API key', 'API key', '', array() ) ), array() )
		);
	}

	/** @param ProviderMetadata|(Closure(): ProviderMetadata) $metadata */
	private function create_credential_policy_provider( ProviderMetadata|Closure $metadata, ProviderCredentialPolicy $policy ): RepositoryProvider {
		return new class( $metadata, $policy ) extends StubRepositoryProvider implements ProviderCredentialPolicySupplier {
			/** @param ProviderMetadata|(Closure(): ProviderMetadata) $metadata */
			public function __construct( ProviderMetadata|Closure $metadata, private readonly ProviderCredentialPolicy $policy ) {
				parent::__construct( $metadata );
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}
		};
	}

	/** @param iterable<RepositoryProvider> $providers */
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
	 * @param Closure(ProviderCredentialStore): RepositoryProvider $build
	 * @return Closure(ProviderCredentialStore, AuthenticatedWebhookDeliveryEvidenceReader, ProviderRegistrationContext): RepositoryProvider
	 */
	private static function provider_factory( Closure $build ): Closure {
		return static function (
			ProviderCredentialStore $credentials,
			AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
			ProviderRegistrationContext $registration_context
		) use ( $build ): RepositoryProvider {
			unset( $delivery_evidence, $registration_context );

			return $build( $credentials );
		};
	}

	private function assert_policy_unavailable( ProviderSecretPolicyCatalog $catalog, ProviderCode $code, string $kind ): void {
		$is_credential = 'credential' === $kind;
		self::assert_throws(
			RuntimeException::class,
			static fn () => $is_credential ? $catalog->credential_policy( $code ) : $catalog->webhook_policy( $code ),
			'Policy catalog must remain unchanged.',
			$is_credential ? 'Credential provider is not supported.' : 'Webhook provider is not supported.'
		);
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
