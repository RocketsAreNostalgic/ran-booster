<?php
/**
 * Contract tests for repository provider diagnostics, registration guards, and manual-path boundaries.
 *
 * Direct local filesystem operations verify the provider-owned sidecar contract.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';

use Closure;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\InvalidProviderPolicy;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnosticBudgetExceeded;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Tests\Support\StubRepositoryProvider;
use RAN\Tests\Support\TempDirectoryTrait;
use ReflectionClass;
use RuntimeException;
use Throwable;
use TypeError;

/** Verifies provider diagnostics budgets, redaction screens, registration reentry guards, and manual-path boundaries. */
final class ProviderDiagnosticsContractTest extends TestCase {
	use AssertsExceptions;
	use TempDirectoryTrait;

	public function test_novel_provider_supplies_diagnostics_and_supports_the_manual_package_path(): void {
		$path            = $this->make_temp_dir( 'ran-booster-fixture-' ) . '/secrets.php';
		$secret_policies = new ProviderSecretPolicyCatalog();
		$secrets         = SecretsFileTestFactory::create( $path, array(), $secret_policies );
		$provider        = null;
		$registry        = new ProviderRegistry(
			array(),
			$secret_policies,
			static fn ( ProviderCode $code ): ProviderCredentialStore => $secrets->credentials_for( $code ),
			static fn (): AuthenticatedWebhookDeliveryEvidenceReader => new EmptyAuthenticatedWebhookDeliveryEvidenceReader()
		);

		$registry->register_with_credential_store(
			'fixture',
			static function (
				ProviderCredentialStore $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				ProviderRegistrationContext $registration_context
			) use ( &$provider ): ExternalFixtureProvider {
				unset( $delivery_evidence, $registration_context );
				$provider = new ExternalFixtureProvider( 'fixture', $credentials );

				return $provider;
			}
		);
		self::assertInstanceOf( ExternalFixtureProvider::class, $provider );
		self::assertSame( 0, $provider->get_client()->get_requests(), 'Registration must not run provider diagnostics or call the provider client.' );
		$registry->seal();
		$credential_id = $secrets->save_credential(
			'fixture',
			'fixture_primary',
			array(
				'label'         => 'Fixture primary',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'ran-lab' ),
			),
			'fixture-secret-canary'
		);

		self::assertSame( $provider, $registry->get( 'fixture' ) );
		self::assertTrue( $registry->is_sealed() );
		self::assertTrue( $provider->validate_credential( $credential_id )->is_valid() );
		self::assertSame( 'ran-lab', $secrets->credential_profiles( 'fixture' )[ $credential_id ]['configuration']['tenant'] );

		$resolved = ( new PackageRepositoryRequestResolver( $registry ) )->resolve(
			array(
				'provider'      => 'fixture',
				'repository'    => 'group/subgroup/package',
				'branch'        => '',
				'credential_id' => $credential_id,
			)
		);
		self::assertSame(
			array( 'fixture', 'group/subgroup/package', 'package', 'fixture:group/subgroup/package', 'main' ),
			array( $resolved['provider'], $resolved['repository'], $resolved['package_slug'], $resolved['provider_repository_id'], $resolved['branch'] )
		);

		$package_settings = ( new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore()
		) )->build_package_form( 'fixture' );
		self::assertSame( 'fixture', $package_settings['default_provider'] );
		self::assertSame( 'fixture', $package_settings['providers'][0]['code'] );
		self::assertTrue( $package_settings['providers'][0]['deploy'] );
		self::assertFalse( $package_settings['providers'][0]['webhooks'] );
		self::assertSame( 'admin.php?page=ran-booster&tab=fixture&view=credentials', $package_settings['providers'][0]['credentials_url'] );

		$reference    = new RepositoryReference( $resolved['repository'], $resolved['provider_repository_id'], false, null );
		$archive      = $provider->prepare_archive( new ArchiveRequest( $reference, 'main' ) );
		$resolved_ref = sha1( "group/subgroup/package\0main" );
		self::assertSame( $resolved_ref, $archive->get_resolved_ref() );
		self::assertSame( 'https://fixtures.example.test/group/subgroup/package/' . $resolved_ref . '.zip', $archive->get_url() );
		self::assertFalse( ( new ReflectionClass( $provider ) )->implementsInterface( WebhookNormalizer::class ) );
	}

	public function test_fixture_provider_diagnostics_use_the_same_provider_client(): void {
		$provider = new ExternalFixtureProvider();
		$results  = $provider->get_provider_diagnostics()->diagnose( new ProviderDiagnosticRequest( null, 'example/package' ) );

		self::assertSame(
			array( 'fixture.environment.ready', 'fixture.credential.public', 'fixture.repository.reachable' ),
			array_map( static fn ( ProviderDiagnosticResult $result ): string => $result->code, $results )
		);
		self::assertSame( 2, $provider->get_client()->get_requests() );
	}

	public function test_missing_or_failing_diagnostics_are_safely_rejected_before_registry_mutation(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$missing  = new class() {
			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'missing-diagnostics' ), 'Missing diagnostics', 'https://example.test/', 'Owner' );
			}
		};

		// @phpstan-ignore argument.type (A provider without the required diagnostics contract must be rejected at the typed registration boundary.)
		self::assert_throws( TypeError::class, static fn () => $registry->register( $missing ), 'A provider without diagnostics must be rejected.' );
		self::assertSame( array(), $registry->all() );
		$this->assert_retryable_registration( $registry, $catalog, 'missing-diagnostics' );

		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$failing  = new StubRepositoryProvider(
			new ProviderMetadata( ProviderCode::parse( 'unsafe' ), 'Unsafe', 'https://example.test/', 'Owner' ),
			diagnostics: static fn (): ProviderDiagnostics => throw new RuntimeException( 'token-bearing-provider-error' )
		);

		$exception = self::assert_throws( LogicException::class, static fn () => $registry->register( $failing ), 'A failing diagnostics supplier must be rejected.' );
		self::assertNull( $exception->getPrevious() );
		self::assertStringNotContainsString( 'token-bearing', $exception->getMessage() );
		self::assertSame( array(), $registry->all() );
		$this->assert_retryable_registration( $registry, $catalog, 'unsafe' );
	}

	public function test_selected_provider_diagnostics_do_not_sweep_the_sealed_registry(): void {
		$selected = new ExternalFixtureProvider( 'selected' );
		$idle     = new ExternalFixtureProvider( 'idle' );
		$registry = new ProviderRegistry( array( $selected, $idle ) );
		$registry->seal();

		$provider = $registry->get( 'selected' );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$provider->get_provider_diagnostics()->diagnose( new ProviderDiagnosticRequest( null, 'example/package' ) );

		self::assertSame( 2, $selected->get_client()->get_requests() );
		self::assertSame( 0, $idle->get_client()->get_requests() );
	}

	public function test_sealed_registry_rejects_late_registration(): void {
		$metadata_calls = 0;
		$provider       = new StubRepositoryProvider(
			metadata: static function () use ( &$metadata_calls ): ProviderMetadata {
				++$metadata_calls;

				return new ProviderMetadata( ProviderCode::parse( 'another-fixture' ), 'Another fixture', 'https://example.test/', 'Owner' );
			},
			diagnostics: static fn (): ProviderDiagnostics => throw new LogicException( 'Diagnostics must not be requested after sealing.' )
		);
		$registry       = new ProviderRegistry( array( new ExternalFixtureProvider() ) );
		$registry->seal();

		self::assert_throws(
			LogicException::class,
			static fn () => $registry->register( $provider ),
			'A sealed registry must reject registration.',
			'Repository provider registration is closed.'
		);
		self::assertSame( 0, $metadata_calls );
	}

	/** @return array<string, array{string, string, class-string<Throwable>, string}> */
	public static function reentrant_registration_callbacks(): array {
		$boundaries = array(
			'credential_store_factory'   => array( InvalidProviderPolicy::class, 'The provider credential-store factory returned an invalid store.' ),
			'delivery_evidence_factory'  => array( InvalidProviderPolicy::class, 'The provider delivery-evidence factory returned an invalid reader.' ),
			'provider_factory'           => array( InvalidProviderPolicy::class, 'The provider factory returned an invalid provider.' ),
			'metadata'                   => array( InvalidProviderPolicy::class, 'Repository provider metadata could not be supplied.' ),
			'diagnostics'                => array( LogicException::class, 'Repository provider diagnostics could not be supplied.' ),
			'credential_policy_getter'   => array( InvalidProviderPolicy::class, 'The provider credential policy is unavailable.' ),
			'webhook_policy_getter'      => array( InvalidProviderPolicy::class, 'The provider webhook policy is unavailable.' ),
			'credential_policy_identity' => array( InvalidProviderPolicy::class, 'The provider credential policy is unavailable.' ),
			'webhook_policy_identity'    => array( InvalidProviderPolicy::class, 'The provider webhook policy is unavailable.' ),
		);
		$cases      = array();

		foreach ( $boundaries as $boundary => $expected ) {
			foreach ( array( 'register', 'register_with_store', 'seal' ) as $operation ) {
				$cases[ $boundary . '/' . $operation ] = array( $boundary, $operation, $expected[0], $expected[1] );
			}
		}

		return $cases;
	}

	/** @param class-string<Throwable> $expected_exception */
	#[DataProvider( 'reentrant_registration_callbacks' )]
	public function test_every_registration_callback_rejects_registry_reentry(
		string $boundary,
		string $operation,
		string $expected_exception,
		string $expected_message
	): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = null;
		$callback = static function ( string $current_boundary ) use ( &$registry, $boundary, $operation ): void {
			if ( $current_boundary !== $boundary ) {
				return;
			}
			self::assertInstanceOf( ProviderRegistry::class, $registry );
			self::reenter_registry( $registry, $operation );
		};

		$guard_provider = $this->create_reentry_guard_provider( ProviderCode::parse( 'outer' ), $callback );
		$store          = $this->createStub( ProviderCredentialStore::class );
		$registry       = new ProviderRegistry(
			array(),
			$catalog,
			static function () use ( $callback, $store ): ProviderCredentialStore {
				$callback( 'credential_store_factory' );

				return $store;
			},
			static function () use ( $callback ): AuthenticatedWebhookDeliveryEvidenceReader {
				$callback( 'delivery_evidence_factory' );

				return new EmptyAuthenticatedWebhookDeliveryEvidenceReader();
			}
		);

		self::assert_throws(
			$expected_exception,
			static fn () => $registry->register_with_credential_store(
				'outer',
				static function (
					ProviderCredentialStore $store,
					AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
					ProviderRegistrationContext $registration_context
				) use (
					$callback,
					$guard_provider
				): RepositoryProvider {
					unset( $store, $delivery_evidence, $registration_context );
					$callback( 'provider_factory' );

					return $guard_provider;
				}
			),
			'A provider registration callback must not re-enter or seal the registry.',
			$expected_message
		);

		self::assertSame( array(), $registry->all() );
		self::assertFalse( $registry->is_sealed() );
		foreach ( array( 'outer', 'nested' ) as $code ) {
			self::assertNull( $catalog->find_credential_policy( $code ) );
			self::assertNull( $catalog->find_webhook_policy( $code ) );
		}
		$this->assert_retryable_registration( $registry, $catalog, 'outer' );
	}

	public function test_diagnostic_request_enforces_call_and_deadline_budgets_and_returns_remaining_time(): void {
		$now     = 100.0;
		$request = new ProviderDiagnosticRequest( null, null, 5, 5.0, self::clock( $now ) );
		for ( $call = 1; $call <= 5; ++$call ) {
			self::assertSame( 5.0, $request->claim_remote_call() );
		}
		$call_exhausted = self::assert_throws( ProviderDiagnosticBudgetExceeded::class, static fn () => $request->claim_remote_call(), 'The sixth remote call must not start.' );
		self::assertSame( ProviderDiagnosticBudgetExceeded::REMOTE_CALLS, $call_exhausted->get_reason() );
		self::assertSame( 5, $request->get_remote_calls() );

		$now              = 100.0;
		$deadline_request = new ProviderDiagnosticRequest( null, null, 5, 5.0, self::clock( $now ) );
		$now              = 105.0;
		$deadline_hit     = self::assert_throws( ProviderDiagnosticBudgetExceeded::class, static fn () => $deadline_request->claim_remote_call(), 'A remote call after the deadline must not start.' );
		self::assertSame( ProviderDiagnosticBudgetExceeded::DEADLINE, $deadline_hit->get_reason() );
		self::assertSame( 0, $deadline_request->get_remote_calls() );

		$now               = 100.0;
		$remaining_request = new ProviderDiagnosticRequest( null, null, 5, 10.0, self::clock( $now ) );
		self::assertSame( 10.0, $remaining_request->claim_remote_call() );
		$now = 104.25;
		self::assertSame( 5.75, $remaining_request->claim_remote_call() );
		self::assertSame( 2, $remaining_request->get_remote_calls() );
	}

	public function test_diagnostic_result_codes_and_benign_text_pass_the_shared_screen(): void {
		foreach ( array( 'provider_rate_limited', 'http_403', 'release_digest_mismatch', 'gh.repository.denied' ) as $code ) {
			self::assertSame( $code, ( new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, $code, 'Safe message.', 'Safe remediation.' ) )->code );
		}
		self::assertSame(
			'fixture.benign',
			( new ProviderDiagnosticResult(
				ProviderDiagnosticResult::WARNING,
				'fixture.benign',
				'WordPress uses the plugin or theme directory and the provider returned a safe status.',
				'Open provider settings and review repository access.'
			) )->code
		);

		// Unstable formatting plus snake-case token shapes that the closed code pattern alone admits.
		$invalid_codes = array(
			'Fixture Invalid Code',
			'ghp_' . str_repeat( 'canary', 4 ),
			'github_pat_' . str_repeat( 'canary', 4 ),
			'npm_' . str_repeat( 'canary', 4 ),
			'sha256_canary1301',
		);
		foreach ( $invalid_codes as $code ) {
			self::assert_throws(
				InvalidArgumentException::class,
				static fn () => new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, $code, 'Safe message.', 'Safe remediation.' ),
				'Invalid or token-shaped diagnostic code was accepted.',
				'Provider diagnostic code is invalid.'
			);
		}
	}

	/** @return list<array{0: string, 1?: string}> */
	public static function unsafe_diagnostic_text(): array {
		return array(
			array( 'Authorization: Bearer secret-value' ),
			array( 'Proxy-Authorization: Basic secret-value' ),
			array( 'Cookie: session=secret-value' ),
			array( 'Set-Cookie: session=secret-value' ),
			array( 'X-Hub-Signature-256: sha256=secret-value' ),
			array( 'X-API-Key: secret-value' ),
			array( 'X-Auth-Token: secret-value' ),
			array( 'Private-Token: Abcdefgh12345678' ),
			array( 'Bearer abcdefgh12345678' ),
			array( 'Basic abcdefgh12345678' ),
			array( 'Token ghp_abcdefgh12345678' ),
			array( 'Token github_pat_abcdefgh12345678' ),
			array( 'Token ATATT3abcdefgh12345678' ),
			array( 'Token glpat-abcdefgh12345678' ),
			array( '{"error":"unsafe response"}' ),
			array( '[unsafe response]' ),
			array( 'File /tmp is unavailable.' ),
			array( 'File /etc/passwd is unavailable.' ),
			array( 'File C:\\Users\\name is unavailable.' ),
			array( 'File \\\\server\\share\\file is unavailable.' ),
			array( 'See https://user:secret@example.test/path' ),
			array( 'Safe message.', '<a href="https://example.test/">Unsafe</a>' ),
		);
	}

	#[DataProvider( 'unsafe_diagnostic_text' )]
	public function test_diagnostic_result_rejects_unsafe_text( string $message, string $remediation = 'Safe remediation.' ): void {
		$this->expectException( InvalidArgumentException::class );

		new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, 'fixture.safe_code', $message, $remediation );
	}

	public function test_diagnostic_request_enforces_input_boundaries_and_preserves_locator_bytes(): void {
		$request = new ProviderDiagnosticRequest( str_repeat( 'a', 128 ), str_repeat( 'b', 512 ) );
		self::assertSame( 128, strlen( (string) $request->get_credential_id() ) );
		self::assertSame( 512, strlen( (string) $request->get_repository() ) );

		$locator = ' group/subgroup/package ';
		self::assertSame( $locator, ( new ProviderDiagnosticRequest( null, $locator ) )->get_repository() );

		self::assert_throws( InvalidArgumentException::class, static fn () => new ProviderDiagnosticRequest( str_repeat( 'a', 129 ), null ) );
		self::assert_throws( InvalidArgumentException::class, static fn () => new ProviderDiagnosticRequest( null, str_repeat( 'b', 513 ) ) );
	}

	public function test_first_failed_claim_reason_remains_sticky_across_later_failure_kinds(): void {
		$now     = 0.0;
		$clock   = self::clock( $now );
		$request = new ProviderDiagnosticRequest( null, null, 5, 10.0, $clock );
		for ( $index = 0; $index < 5; ++$index ) {
			$request->claim_remote_call();
		}
		self::assertSame(
			ProviderDiagnosticBudgetExceeded::REMOTE_CALLS,
			self::assert_throws( ProviderDiagnosticBudgetExceeded::class, static fn () => $request->claim_remote_call() )->get_reason()
		);
		$now = 11.0;
		self::assertSame(
			ProviderDiagnosticBudgetExceeded::DEADLINE,
			self::assert_throws( ProviderDiagnosticBudgetExceeded::class, static fn () => $request->claim_remote_call() )->get_reason()
		);
		self::assertSame( ProviderDiagnosticBudgetExceeded::REMOTE_CALLS, $request->get_exhaustion_reason() );

		$request2 = new ProviderDiagnosticRequest( null, null, 5, 10.0, $clock );
		$now      = 22.0;
		self::assertSame(
			ProviderDiagnosticBudgetExceeded::DEADLINE,
			self::assert_throws( ProviderDiagnosticBudgetExceeded::class, static fn () => $request2->claim_remote_call() )->get_reason()
		);
		$now = 11.0;
		for ( $index = 0; $index < 6; ++$index ) {
			try {
				$request2->claim_remote_call();
			} catch ( ProviderDiagnosticBudgetExceeded $exception ) {
				self::assertContains( $exception->get_reason(), array( ProviderDiagnosticBudgetExceeded::REMOTE_CALLS, ProviderDiagnosticBudgetExceeded::DEADLINE ) );
			}
		}
		self::assertSame( ProviderDiagnosticBudgetExceeded::DEADLINE, $request2->get_exhaustion_reason() );
	}

	#[TestWith( array( 6, 10.0 ) )]
	#[TestWith( array( 5, 10.1 ) )]
	public function test_diagnostic_request_rejects_ceilings_above_the_contract( int $calls, float $seconds ): void {
		$this->expectException( InvalidArgumentException::class );

		new ProviderDiagnosticRequest( null, null, $calls, $seconds );
	}

	public function test_provider_ids_are_open_but_strict_and_reserve_admin_tabs(): void {
		self::assertSame( 'fixture', ProviderCode::parse( 'fixture' )->value );
		self::assertTrue( ProviderCode::parse( 'gh' )->equals( ProviderCode::parse( 'gh' ) ) );
		self::assertNotSame( ProviderCode::parse( 'gh' ), ProviderCode::parse( 'gh' ) );

		foreach ( array( 'Fixture', 'fixture!', 'overview', 'portability', 'documentation', 'troubleshooting' ) as $invalid ) {
			self::assert_throws( InvalidProviderCode::class, static fn () => ProviderCode::parse( $invalid ), 'Expected provider ID rejection.' );
		}
	}

	public function test_fixture_without_webhooks_fails_push_to_deploy_and_webhook_readiness(): void {
		$registry = new ProviderRegistry( array( new ExternalFixtureProvider() ) );
		$resolver = new PackageRepositoryRequestResolver( $registry );

		self::assert_throws(
			UnsupportedProviderCapability::class,
			static fn () => $resolver->resolve(
				array(
					'provider'          => 'fixture',
					'repository'        => 'example/package',
					'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
				)
			)
		);
		self::assert_throws(
			UnsupportedProviderCapability::class,
			static fn () => $registry->require_capability( 'fixture', WebhookNormalizer::class )
		);
	}

	private static function reenter_registry( ProviderRegistry $registry, string $operation ): void {
		if ( 'register' === $operation ) {
			$registry->register( new ExternalFixtureProvider( 'nested' ) );
		} elseif ( 'register_with_store' === $operation ) {
			$registry->register_with_credential_store(
				'nested',
				static function (
					ProviderCredentialStore $store,
					AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
					ProviderRegistrationContext $registration_context
				): ExternalFixtureProvider {
					unset( $delivery_evidence, $registration_context );

					return new ExternalFixtureProvider( 'nested', $store );
				}
			);
		} else {
			$registry->seal();
		}
	}

	private function create_reentry_guard_provider( ProviderCode $code, Closure $callback ): RepositoryProvider {
		$credential_policy = $this->createStub( ProviderCredentialPolicy::class );
		$credential_policy->method( 'get_provider' )->willReturnCallback(
			static function () use ( $code, $callback ): ProviderCode {
				$callback( 'credential_policy_identity' );

				return $code;
			}
		);
		$webhook_policy = $this->createStub( ProviderWebhookPolicy::class );
		$webhook_policy->method( 'get_provider' )->willReturnCallback(
			static function () use ( $code, $callback ): ProviderCode {
				$callback( 'webhook_policy_identity' );

				return $code;
			}
		);

		return new class( $code, $callback, $this->createStub( ProviderDiagnostics::class ), $credential_policy, $webhook_policy ) extends StubRepositoryProvider implements ProviderCredentialPolicySupplier, WebhookNormalizer {
			public function __construct(
				ProviderCode $code,
				private readonly Closure $callback,
				ProviderDiagnostics $diagnostics,
				private readonly ProviderCredentialPolicy $credential_policy,
				private readonly ProviderWebhookPolicy $webhook_policy
			) {
				parent::__construct(
					metadata: static function () use ( $code, $callback ): ProviderMetadata {
						$callback( 'metadata' );

						return new ProviderMetadata(
							$code,
							'Registration guard',
							'https://example.test/',
							'Owner',
							new ProviderAdminMetadata(
								array( new CredentialKindMetadata( 'api-key', 'API key', 'API key' ) ),
								array( new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner' ) )
							)
						);
					},
					diagnostics: static function () use ( $callback, $diagnostics ): ProviderDiagnostics {
						$callback( 'diagnostics' );

						return $diagnostics;
					}
				);
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				( $this->callback )( 'credential_policy_getter' );

				return $this->credential_policy;
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				( $this->callback )( 'webhook_policy_getter' );

				return $this->webhook_policy;
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				throw new LogicException( 'Unused registration-guard test method.' );
			}

			public function normalize_webhook( #[\SensitiveParameter] WebhookRequest $request ): WebhookEnvelope {
				unset( $request );

				return WebhookEnvelope::ignored();
			}
		};
	}

	private function assert_retryable_registration( ProviderRegistry $registry, ProviderSecretPolicyCatalog $catalog, string $code ): void {
		$valid = new ExternalFixtureProvider( $code );
		$registry->register( $valid );
		self::assertSame( $valid, $registry->get( $code ) );
		self::assertSame( $code, $catalog->credential_policy( $code )->get_provider()->value );
	}

	/** @return Closure(): float */
	private static function clock( float &$now ): Closure {
		return static function () use ( &$now ): float {
			return $now;
		};
	}
}
