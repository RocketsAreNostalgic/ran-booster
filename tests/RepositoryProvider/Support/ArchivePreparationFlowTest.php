<?php
/**
 * Unit tests for ArchivePreparationFlow 3-mode state machine and permanent repository-ID verification.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider\Support;

require_once dirname( __DIR__ ) . '/AuthenticatedPreparedArchiveWordPressFunctions.php';

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\StaleDeployment;
use RAN\RepositoryProvider\Support\ArchivePreparationFlow;
use RAN\RepositoryProvider\Support\OperationRefused;
use RAN\Tests\Support\AssertsExceptions;
use RuntimeException;

#[CoversClass( ArchivePreparationFlow::class )]
final class ArchivePreparationFlowTest extends TestCase {
	use AssertsExceptions;

	private const COMMIT_A = '0123456789abcdef0123456789abcdef01234567';
	private const COMMIT_B = 'fedcba9876543210fedcba9876543210fedcba98';
	private const SHA256_A = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

	#[Before]
	#[After]
	protected function reset_archive_hooks(): void {
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
	}

	public function test_expected_branch_mode_verifies_identity_and_head_on_prepare_and_verify_current_head(): void {
		$current_repo_id = 'repo-100';
		$current_head    = strtoupper( self::COMMIT_A );
		$id_checks       = 0;
		$head_checks     = 0;

		$flow = self::flow(
			resolve_repository_id: static function () use ( &$current_repo_id, &$id_checks ): string {
				++$id_checks;
				return $current_repo_id;
			},
			resolve_branch_head: static function () use ( &$current_head, &$head_checks ): string {
				++$head_checks;
				return $current_head;
			}
		);

		$archive = $flow->prepare( self::archive_request( ref: strtoupper( self::COMMIT_A ), expected_branch: 'main' ) );

		self::assertSame( 1, $id_checks );
		self::assertSame( 1, $head_checks );
		self::assertSame( self::COMMIT_A, $archive->get_resolved_ref() );
		self::assertSame( 'https://api.example.test/repos/acme/plugin/zip/' . self::COMMIT_A, $archive->get_url() );

		$archive->verify_current_head();
		self::assertSame( 2, $id_checks );
		self::assertSame( 2, $head_checks );

		$current_head = self::COMMIT_B;
		self::assert_throws( StaleDeployment::class, static fn () => $archive->verify_current_head(), 'Moved branch head must throw StaleDeployment.' );
		self::assertSame( 3, $id_checks );

		$current_head    = self::COMMIT_A;
		$current_repo_id = 'repo-999';
		$exception       = self::assert_throws( ProviderRequestFailed::class, static fn () => $archive->verify_current_head(), 'Changed permanent repository ID must throw ProviderRequestFailed.' );
		self::assertSame( 'repository_identity_changed', $exception->failure->reason );

		$archive->cleanup();
	}

	public function test_historical_mode_pins_default_private_credential_and_rechecks_on_verify(): void {
		$seen_credentials = array();
		$resolved_commit  = self::COMMIT_A;
		$credentials      = $this->credential_store(
			static fn ( ?string $id ): ?array => null === $id
				? array(
					'id'     => 'default-cred-1',
					'secret' => 'token-canary',
				)
				: null
		);

		$flow = self::flow(
			resolve_repository_id: static function ( RepositoryReference $repo ) use ( &$seen_credentials ): string {
				$seen_credentials[] = $repo->credential_id;
				return 'repo-100';
			},
			resolve_immutable_ref: static function ( RepositoryReference $repo ) use ( &$seen_credentials, &$resolved_commit ): string {
				$seen_credentials[] = $repo->credential_id;
				return $resolved_commit;
			},
			allowed_origins: array( 'https://api.example.test/gitlab' ),
			build_authorizer: static function ( RepositoryReference $repo ) use ( &$seen_credentials ): Closure {
				$seen_credentials[] = $repo->credential_id;
				return static function ( array $args ): array {
					$args['headers']['Authorization'] = 'Bearer token-canary';
					return $args;
				};
			},
			credentials: $credentials
		);

		$archive = $flow->prepare( self::archive_request( ref: self::COMMIT_A, is_private: true, selected_commit: self::COMMIT_A, locator: 'acme/private-plugin' ) );

		self::assertSame( array_fill( 0, 3, 'default-cred-1' ), $seen_credentials );
		self::assertCount( 1, \RAN\RepositoryProvider\authenticated_archive_filters( 'http_request_args' ) );
		self::assertCount( 1, \RAN\RepositoryProvider\authenticated_archive_actions( AuthenticatedPreparedArchive::REDIRECT_HOOK ) );

		$resolved_commit = self::COMMIT_B;
		self::assert_throws( StaleDeployment::class, static fn () => $archive->verify_current_head(), 'Historical commit mismatch must throw StaleDeployment.' );
		self::assertSame( array_fill( 0, 5, 'default-cred-1' ), $seen_credentials );

		$archive->cleanup();
	}

	public function test_historical_mode_rejects_unsupported_hash_length_before_network_or_hooks(): void {
		$called = false;
		$flow   = self::flow(
			resolve_repository_id: static function () use ( &$called ): string {
				$called = true;
				return 'repo-100';
			},
			build_archive_url: static fn (): string => 'https://api.example.test/zip',
			allowed_commit_lengths: array( 40 )
		);

		$exception = self::assert_throws(
			RuntimeException::class,
			static fn () => $flow->prepare( self::archive_request( ref: self::SHA256_A, selected_commit: self::SHA256_A ) ),
			'64-hex commit must be rejected by 40-hex-only provider.'
		);
		self::assertSame( 400, $exception->getCode() );
		self::assertFalse( $called );
		self::assertSame( array(), \RAN\RepositoryProvider\authenticated_archive_filters( 'http_request_args' ) );
	}

	public function test_manual_mode_verifies_identity_resolves_ref_and_wires_operation_allowed(): void {
		$allowed = true;
		$calls   = 0;

		$flow = self::flow(
			resolve_repository_id: static function () use ( &$calls ): string {
				++$calls;
				return 'repo-100';
			},
			resolve_immutable_ref: static function ( RepositoryReference $repo, string $ref ): string {
				unset( $repo );
				self::assertSame( 'main', $ref );
				return self::COMMIT_A;
			},
			allowed_origins: static fn (): array => array( 'https://api.example.test' ),
			operation_allowed: static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);

		$archive = $flow->prepare( self::archive_request() );

		self::assertSame( 1, $calls );
		$archive->verify_current_head();
		self::assertLessThan( 2, $calls );

		$allowed = false;
		self::assert_throws( OperationRefused::class, static fn () => $archive->verify_current_head() );

		$archive->cleanup();
	}

	public function test_rejects_missing_stable_repository_id_and_unsafe_archive_url(): void {
		$flow      = self::flow( build_archive_url: static fn (): string => 'http://insecure.example.test/zip' );
		$exception = self::assert_throws( RuntimeException::class, static fn () => $flow->prepare( self::archive_request( repo_id: null ) ), 'Missing stable repository ID must be rejected.' );
		self::assertSame( 409, $exception->getCode() );

		$this->expectException( RuntimeException::class );
		$flow->prepare( self::archive_request() );
	}

	#[DataProvider( 'unsafe_archive_url_cases' )]
	public function test_rejects_archive_urls_with_userinfo_or_fragment( string $unsafe_url ): void {
		$flow = self::flow( build_archive_url: static fn (): string => $unsafe_url, allowed_origins: array( 'https://host' ) );

		self::assert_throws(
			RuntimeException::class,
			static fn () => $flow->prepare( self::archive_request() ),
			'Archive URL with userinfo or fragment must be rejected: ' . $unsafe_url,
			'The prepared archive URL is invalid.'
		);
		self::assertSame( array(), \RAN\RepositoryProvider\authenticated_archive_filters( 'http_request_args' ) );
	}

	/** @return array<string, array{string}> */
	public static function unsafe_archive_url_cases(): array {
		return array(
			'user-only'     => array( 'https://tok@host/a' ),
			'user:pass'     => array( 'https://user:pass@host/a' ),
			'pass-only'     => array( 'https://:pass@host/a' ),
			'fragment-only' => array( 'https://host/a#frag' ),
			'wrong-origin'  => array( 'https://evil.example.test/a' ),
		);
	}

	public function test_historical_credential_pinning_distinguishes_missing_and_store_unavailable(): void {
		$request = self::archive_request( ref: self::COMMIT_A, is_private: true, selected_commit: self::COMMIT_A, locator: 'acme/private' );

		foreach ( array(
			'credential_missing'           => static fn (): ?array => null,
			'credential_store_unavailable' => static fn (): ?array => throw new RuntimeException( 'Sidecar unreadable' ),
		) as $expected_reason => $material ) {
			$flow    = self::flow( credentials: $this->credential_store( $material ) );
			$failure = self::assert_throws( ProviderRequestFailed::class, static fn () => $flow->prepare( $request ), 'Expected ProviderRequestFailed: ' . $expected_reason );
			self::assertSame( $expected_reason, $failure->failure->reason );
		}

		$this->expectException( InvalidArgumentException::class );
		self::flow( allowed_origins: array() );
	}

	/**
	 * @param ?callable(RepositoryReference): string                   $resolve_repository_id
	 * @param ?callable(RepositoryReference, string): string           $resolve_branch_head
	 * @param ?callable(RepositoryReference, string): string           $resolve_immutable_ref
	 * @param ?callable(RepositoryReference, string): string           $build_archive_url
	 * @param list<string>|callable(RepositoryReference): list<string> $allowed_origins
	 * @param ?callable(RepositoryReference): ?Closure                 $build_authorizer
	 * @param ?callable(): bool                                        $operation_allowed
	 * @param list<int>                                                $allowed_commit_lengths
	 */
	private static function flow(
		?callable $resolve_repository_id = null,
		?callable $resolve_branch_head = null,
		?callable $resolve_immutable_ref = null,
		?callable $build_archive_url = null,
		array|callable $allowed_origins = array( 'https://api.example.test' ),
		?callable $build_authorizer = null,
		?callable $operation_allowed = null,
		?ProviderCredentialStore $credentials = null,
		array $allowed_commit_lengths = array( 40 )
	): ArchivePreparationFlow {
		return new ArchivePreparationFlow(
			$resolve_repository_id ?? static fn (): string => 'repo-100',
			$resolve_branch_head ?? static fn (): string => self::COMMIT_A,
			$resolve_immutable_ref ?? static fn (): string => self::COMMIT_A,
			$build_archive_url ?? static fn ( RepositoryReference $repo, string $ref ): string => 'https://api.example.test/repos/' . $repo->locator . '/zip/' . $ref,
			$allowed_origins,
			$build_authorizer,
			$operation_allowed,
			$credentials,
			$allowed_commit_lengths
		);
	}

	private static function archive_request( string $ref = 'main', ?string $repo_id = 'repo-100', bool $is_private = false, ?string $expected_branch = null, ?string $selected_commit = null, string $locator = 'acme/plugin' ): ArchiveRequest {
		return new ArchiveRequest( new RepositoryReference( $locator, $repo_id, $is_private, null ), $ref, $expected_branch, null, $selected_commit );
	}

	/** @param callable(?string): ?array<string, mixed> $material */
	private function credential_store( callable $material ): ProviderCredentialStore {
		$store = $this->createStub( ProviderCredentialStore::class );
		$store->method( 'credential_profiles' )->willReturn( array() );
		$store->method( 'credential_material' )->willReturnCallback( $material );

		return $store;
	}
}
