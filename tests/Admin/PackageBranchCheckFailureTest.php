<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Support/InMemoryPublicRepositoryLookupProfileStore.php';
require_once __DIR__ . '/../Deployment/AttemptRepositoryDatabase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Activity\ActivityProgress;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\PublicRepositoryLookupProfileStore;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class PackageBranchCheckFailureTest extends TestCase {

	#[DataProvider( 'provider_failures' )]
	public function test_branch_check_preserves_provider_failure_classes( string $provider_code, string $reason, string $expected ): void {
		$provider = $this->provider( $provider_code );
		$failure  = match ( $reason ) {
			'legacy_404'   => new \RuntimeException( 'ref_not_found redirect_blocked canary', 404 ),
			'legacy_401'   => new \RuntimeException( 'Authorization: Bearer secret-canary', 401 ),
			'legacy_403'   => new \RuntimeException( 'forbidden canary', 403 ),
			'legacy_429'   => new \RuntimeException( 'rate limit canary', 429 ),
			'legacy_503'   => new \RuntimeException( 'service unavailable canary', 503 ),
			'legacy_other' => new \RuntimeException( 'ref_not_found redirect_blocked canary', 0 ),
			default        => new ProviderRequestFailed( new ProviderFailure( $reason ) ),
		};
		$provider->method( 'prepare_archive' )->willThrowException( $failure );
		self::assertSame( $expected, $this->check( $provider, $provider_code ) );
	}

	/** @return iterable<string,array{string,string,string}> */
	public static function provider_failures(): iterable {
		foreach ( array( 'gh', 'bb' ) as $provider ) {
			foreach ( array(
				'ref_not_found'                     => 'branch_unavailable',
				'repository_no_default_branch'      => 'branch_unavailable',
				'redirect_blocked'                  => 'branch_redirected',
				'credential_rejected'               => 'credential_rejected',
				'credential_format_invalid'         => 'credential_rejected',
				'credential_expired'                => 'credential_expired',
				'credential_missing'                => 'credential_unavailable',
				'credential_store_unavailable'      => 'credential_unavailable',
				'permission_denied'                 => 'access_denied',
				'repository_not_found_or_no_access' => 'not_found_or_no_access',
				'repository_not_found'              => 'not_found_or_no_access',
				'owner_not_found'                   => 'not_found_or_no_access',
				'repository_identity_changed'       => 'repository_changed',
				'rate_limited'                      => 'rate_limited',
				'rate_limited_secondary'            => 'rate_limited',
				'http_timeout'                      => 'provider_unreachable',
				'dns_failed'                        => 'provider_unreachable',
				'tls_failed'                        => 'provider_unreachable',
				'blocked_by_site'                   => 'provider_unreachable',
				'transport_other'                   => 'provider_unreachable',
				'http_5xx'                          => 'provider_unreachable',
				'response_invalid'                  => 'provider_unreachable',
				'response_too_large'                => 'provider_unreachable',
				'http_4xx_other'                    => 'unable_to_check',
				'legacy_404'                        => 'not_found_or_no_access',
				'legacy_401'                        => 'credential_rejected',
				'legacy_403'                        => 'access_denied',
				'legacy_429'                        => 'rate_limited',
				'legacy_503'                        => 'provider_unreachable',
				'legacy_other'                      => 'unable_to_check',
			) as $reason => $outcome ) {
				yield $provider . ' ' . $reason => array( $provider, $reason, $outcome );
			}
		}
	}

	public function test_package_branch_evidence_combines_branch_check_and_matching_terminal_update_attempt(): void {
		$package   = $this->evidence_package( 'main', true, 'cred-a' );
		$row       = $this->attempt_row(
			outcome_code: DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED,
			state: DeploymentState::FAILED,
			finished_at: '2026-11-21 10:05:00',
			branch: 'main',
			is_private: true,
			credential_id: 'cred-a'
		);
		$presenter = $this->presenter_with_evidence(
			array(
				'outcome'    => 'verified',
				'checked_at' => '2026-11-21T10:00:00Z',
			),
			$row
		);

		$evidence = $presenter->package_repository_branch_evidence( 'plugin', $package );
		self::assertSame(
			array(
				'outcome'        => 'verified',
				'checked_at'     => '2026-11-21T10:00:00Z',
				'update_attempt' => array(
					'outcome' => 'credential_rejected',
					'at'      => '2026-11-21T10:05:00Z',
				),
			),
			$evidence
		);
	}

	public function test_package_branch_evidence_returns_update_attempt_even_without_a_prior_branch_check(): void {
		$package   = $this->evidence_package( 'main', true, 'cred-a' );
		$row       = $this->attempt_row(
			outcome_code: DeploymentOutcome::CODE_DEPLOYED,
			state: DeploymentState::SUCCEEDED,
			finished_at: '2026-11-21 10:05:00',
			branch: 'main',
			is_private: true,
			credential_id: 'cred-a'
		);
		$presenter = $this->presenter_with_evidence( null, $row );

		self::assertSame(
			array(
				'update_attempt' => array(
					'outcome' => 'verified',
					'at'      => '2026-11-21T10:05:00Z',
				),
			),
			$presenter->package_repository_branch_evidence( 'plugin', $package )
		);
	}

	public function test_package_branch_evidence_ignores_local_policy_and_mismatched_update_attempts(): void {
		$package = $this->evidence_package( 'main', true, 'cred-a' );
		$cases   = array(
			'source paused'        => $this->attempt_row( DeploymentOutcome::CODE_SOURCE_PAUSED, DeploymentState::FAILED, '2026-11-21 10:05:00', 'main', true, 'cred-a' ),
			'policy blocked'       => $this->attempt_row( DeploymentOutcome::CODE_POLICY_BLOCKED, DeploymentState::FAILED, '2026-11-21 10:05:00', 'main', true, 'cred-a' ),
			'different branch'     => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00', 'release', true, 'cred-a' ),
			'different credential' => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00', 'main', true, 'cred-b' ),
			'different privacy'    => $this->attempt_row( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, DeploymentState::FAILED, '2026-11-21 10:05:00', 'main', false, 'cred-a' ),
			'queued attempt'       => $this->attempt_row( null, DeploymentState::QUEUED, null, 'main', true, 'cred-a' ),
		);
		foreach ( $cases as $label => $row ) {
			$presenter = $this->presenter_with_evidence( null, $row );
			self::assertNull( $presenter->package_repository_branch_evidence( 'plugin', $package ), $label );
		}
	}

	public function test_package_branch_evidence_survives_unreadable_attempt_storage(): void {
		$package   = $this->evidence_package( 'main', true, 'cred-a' );
		$presenter = $this->presenter_with_evidence(
			array(
				'outcome'    => 'verified',
				'checked_at' => '2026-11-21T10:00:00Z',
			),
			null,
			fail_reads: true
		);

		self::assertSame(
			array(
				'outcome'    => 'verified',
				'checked_at' => '2026-11-21T10:00:00Z',
			),
			$presenter->package_repository_branch_evidence( 'plugin', $package )
		);
	}

	public function test_read_failure_is_typed_and_preparation_is_always_cleaned_without_acquiring_an_archive(): void {
		$archive = $this->createMock( PreparedArchive::class );
		$archive->expects( self::never() )->method( 'get_url' );
		$archive->method( 'get_resolved_ref' )->willThrowException( new ProviderRequestFailed( new ProviderFailure( 'ref_not_found' ) ) );
		$archive->expects( self::once() )->method( 'cleanup' );
		$provider = $this->provider( 'bb' );
		$provider->method( 'prepare_archive' )->willReturn( $archive );
		self::assertSame( 'branch_unavailable', $this->check( $provider, 'bb' ) );
	}

	public function test_the_default_lookup_profile_checks_the_branch_only_with_secret_authority(): void {
		$profiles           = new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore();
		$profiles->profiles = array( 'gh' => 'public-profile' );
		$presenter          = ( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor();
		( new ReflectionProperty( ProviderSettingsPresenter::class, 'public_lookup_profiles' ) )->setValue( $presenter, $profiles );
		$profile = new ReflectionMethod( ProviderSettingsPresenter::class, 'effective_branch_check_profile' );
		$package = static function ( bool $is_private, ?string $credential_id = null ): AbstractPackage {
			$package = new class() extends AbstractPackage {
				public function get_identifier(): mixed {
					return 'example/example.php';
				}

				protected function runtime_slug(): string {
					return 'example';
				}
			};
			$package->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repo-42', 'main', $is_private, $credential_id ) );
			return $package;
		};
		try {
			foreach ( array(
				true  => array( 'public-profile', 'own-profile', 'own-profile' ),
				false => array( null, 'own-profile', 'own-profile' ),
			) as $authority => $expected ) {
				$GLOBALS['ran_booster_test_capabilities'] = array(
					'manage_options'   => true,
					'activate_plugins' => (bool) $authority,
				);

				self::assertSame(
					$expected,
					array(
						$profile->invoke( $presenter, $package( false ) ),
						$profile->invoke( $presenter, $package( false, 'own-profile' ) ),
						$profile->invoke( $presenter, $package( true, 'own-profile' ) ),
					)
				);
			}
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
		}
	}

	/** @return RepositoryProvider&\PHPUnit\Framework\MockObject\MockObject */
	private function provider( string $code ): RepositoryProvider {
		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( $code ), 'Fixture', 'https://example.test/', 'Owner' ) );
		$provider->method( 'get_provider_diagnostics' )->willReturn( $this->createStub( ProviderDiagnostics::class ) );
		return $provider;
	}

	private function check( RepositoryProvider $provider, string $code ): string {
		$presenter = ( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor();
		( new ReflectionProperty( ProviderSettingsPresenter::class, 'providers' ) )->setValue( $presenter, new ProviderRegistry( array( $provider ) ) );
		$package = $this->createStub( AbstractPackage::class );
		$package->method( 'get_provider_code' )->willReturn( $code );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( $code, 'owner/repository', 'repo-42', 'feature/ref', true, 'fixture-profile' ) );
		$package->method( 'get_branch' )->willReturn( 'feature/ref' );
		return (string) ( new ReflectionMethod( ProviderSettingsPresenter::class, 'check_package_repository_branch_while_locked' ) )->invoke( $presenter, $package, null, $this->createStub( ActivityProgress::class ) );
	}

	private function evidence_package( string $branch, bool $is_private, ?string $credential_id ): AbstractPackage {
		$package = new class() extends AbstractPackage {
			public function get_identifier(): mixed {
				return 'example/example.php';
			}

			protected function runtime_slug(): string {
				return 'example';
			}
		};
		$package->set_repository( new ManagedRepository( 'gh', 'owner/repository', 'repo-42', $branch, $is_private, $credential_id ) );
		$package->set_adoption_token( 'gh:repo-42:11111111-1111-4111-8111-111111111111' );
		$package->set_source( PackageSource::BRANCH, 1 );

		return $package;
	}

	/** @return array<string, mixed> */
	private function attempt_row( ?string $outcome_code, DeploymentState $state, ?string $finished_at, string $branch, bool $is_private, ?string $credential_id ): array {
		$request = new DeploymentRequest(
			'owner/repository',
			$credential_id,
			$is_private,
			$branch,
			'example',
			null,
			DeploymentPolicy::MANUAL,
			1,
			50 * 1024 * 1024,
			'example/example.php',
			'gh:repo-42:11111111-1111-4111-8111-111111111111'
		);

		return array(
			'id'                      => 7,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => 'repo-42',
			'requested_ref'           => $branch,
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => $state->value,
			'mutation_started_at'     => null,
			'outcome_code'            => $outcome_code,
			'request_json'            => $request->to_json(),
			'created_at'              => '2026-11-21 10:04:00',
			'finished_at'             => $finished_at,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
	}

	/**
	 * @param array{outcome: string, checked_at: string}|null $check_evidence
	 * @param array<string, mixed>|null                       $attempt_row
	 */
	private function presenter_with_evidence( ?array $check_evidence, ?array $attempt_row, bool $fail_reads = false ): ProviderSettingsPresenter {
		$store = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$store->method( 'find' )->willReturn( $check_evidence );
		$profiles = $this->createStub( PublicRepositoryLookupProfileStore::class );
		$profiles->method( 'get' )->willReturn( null );
		$database = new AttemptRepositoryDatabase();
		if ( null !== $attempt_row ) {
			$database->rows[7] = $attempt_row;
		}
		$database->fail_reads = $fail_reads;
		$attempts             = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-21 10:05:00', new \DateTimeZone( 'UTC' ) )
		);
		$presenter            = ( new ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor();
		( new ReflectionProperty( ProviderSettingsPresenter::class, 'branch_check_evidence' ) )->setValue( $presenter, $store );
		( new ReflectionProperty( ProviderSettingsPresenter::class, 'public_lookup_profiles' ) )->setValue( $presenter, $profiles );
		( new ReflectionProperty( ProviderSettingsPresenter::class, 'deployment_attempts' ) )->setValue( $presenter, $attempts );

		return $presenter;
	}
}
