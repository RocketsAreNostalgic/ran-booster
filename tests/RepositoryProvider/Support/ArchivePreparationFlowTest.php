<?php
/**
 * Unit tests for ArchivePreparationFlow 3-mode state machine and permanent repository-ID verification.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider\Support;

require_once dirname( __DIR__ ) . '/AuthenticatedPreparedArchiveWordPressFunctions.php';

use InvalidArgumentException;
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
use RuntimeException;

#[CoversClass( ArchivePreparationFlow::class )]
final class ArchivePreparationFlowTest extends TestCase {

	private const COMMIT_A = '0123456789abcdef0123456789abcdef01234567';
	private const COMMIT_B = 'fedcba9876543210fedcba9876543210fedcba98';
	private const SHA256_A = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override name.
	protected function tearDown(): void {
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		parent::tearDown();
	}

	public function test_expected_branch_mode_verifies_identity_and_head_on_prepare_and_verify_current_head(): void {
		$current_repo_id = 'repo-100';
		$current_head    = strtoupper( self::COMMIT_A );
		$id_checks       = 0;
		$head_checks     = 0;

		$flow = new ArchivePreparationFlow(
			resolve_repository_id: static function () use ( &$current_repo_id, &$id_checks ): string {
				++$id_checks;
				return $current_repo_id;
			},
			resolve_branch_head: static function () use ( &$current_head, &$head_checks ): string {
				++$head_checks;
				return $current_head;
			},
			resolve_immutable_ref: static fn (): string => self::COMMIT_A,
			build_archive_url: static fn ( RepositoryReference $repo, string $ref ): string => 'https://api.example.test/repos/' . $repo->locator . '/zip/' . $ref,
			allowed_origins: array( 'https://api.example.test' )
		);

		$archive = $flow->prepare(
			new ArchiveRequest(
				new RepositoryReference( 'acme/plugin', 'repo-100', false, null ),
				strtoupper( self::COMMIT_A ),
				'main'
			)
		);

		self::assertSame( 1, $id_checks );
		self::assertSame( 1, $head_checks );
		self::assertSame( self::COMMIT_A, $archive->get_resolved_ref() );
		self::assertSame( 'https://api.example.test/repos/acme/plugin/zip/' . self::COMMIT_A, $archive->get_url() );

		$archive->verify_current_head();
		self::assertSame( 2, $id_checks );
		self::assertSame( 2, $head_checks );

		$current_head = self::COMMIT_B;
		try {
			$archive->verify_current_head();
			self::fail( 'Moved branch head must throw StaleDeployment.' );
		} catch ( StaleDeployment ) {
			self::assertSame( 3, $id_checks );
		}

		$current_head    = self::COMMIT_A;
		$current_repo_id = 'repo-999';
		try {
			$archive->verify_current_head();
			self::fail( 'Changed permanent repository ID must throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'repository_identity_changed', $exception->failure->reason );
		}

		$archive->cleanup();
	}

	public function test_historical_mode_pins_default_private_credential_and_rechecks_on_verify(): void {
		$seen_credentials = array();
		$resolved_commit  = self::COMMIT_A;

		$credentials = new class() implements ProviderCredentialStore {
			public function credential_profiles(): array {
				return array();
			}

			public function credential_material( ?string $id = null ): ?array {
				return null === $id
					? array(
						'id'     => 'default-cred-1',
						'secret' => 'token-canary',
					)
					: null;
			}
		};

		$flow = new ArchivePreparationFlow(
			resolve_repository_id: static function ( RepositoryReference $repo ) use ( &$seen_credentials ): string {
				$seen_credentials[] = $repo->credential_id;
				return 'repo-100';
			},
			resolve_branch_head: static fn (): string => self::COMMIT_A,
			resolve_immutable_ref: static function ( RepositoryReference $repo, string $ref ) use ( &$seen_credentials, &$resolved_commit ): string {
				unset( $ref );
				$seen_credentials[] = $repo->credential_id;
				return $resolved_commit;
			},
			build_archive_url: static fn ( RepositoryReference $repo, string $ref ): string => 'https://api.example.test/repos/' . $repo->locator . '/zip/' . $ref,
			allowed_origins: array( 'https://api.example.test/gitlab' ),
			build_authorizer: static function ( RepositoryReference $repo ) use ( &$seen_credentials ): \Closure {
				$seen_credentials[] = $repo->credential_id;
				return static function ( array $args ): array {
					$args['headers']['Authorization'] = 'Bearer token-canary';
					return $args;
				};
			},
			credentials: $credentials
		);

		$archive = $flow->prepare(
			new ArchiveRequest(
				new RepositoryReference( 'acme/private-plugin', 'repo-100', true, null ),
				self::COMMIT_A,
				null,
				null,
				self::COMMIT_A
			)
		);

		self::assertSame( array( 'default-cred-1', 'default-cred-1', 'default-cred-1' ), $seen_credentials );
		self::assertCount( 1, \RAN\RepositoryProvider\authenticated_archive_filters( 'http_request_args' ) );
		self::assertCount( 1, \RAN\RepositoryProvider\authenticated_archive_actions( AuthenticatedPreparedArchive::REDIRECT_HOOK ) );

		$resolved_commit = self::COMMIT_B;
		try {
			$archive->verify_current_head();
			self::fail( 'Historical commit mismatch must throw StaleDeployment.' );
		} catch ( StaleDeployment ) {
			self::assertSame(
				array( 'default-cred-1', 'default-cred-1', 'default-cred-1', 'default-cred-1', 'default-cred-1' ),
				$seen_credentials
			);
		}

		$archive->cleanup();
	}

	public function test_historical_mode_rejects_unsupported_hash_length_before_network_or_hooks(): void {
		$called = false;
		$flow   = new ArchivePreparationFlow(
			resolve_repository_id: static function () use ( &$called ): string {
				$called = true;
				return 'repo-100';
			},
			resolve_branch_head: static fn (): string => self::COMMIT_A,
			resolve_immutable_ref: static fn (): string => self::COMMIT_A,
			build_archive_url: static fn (): string => 'https://api.example.test/zip',
			allowed_origins: array( 'https://api.example.test' ),
			allowed_commit_lengths: array( 40 )
		);

		try {
			$flow->prepare(
				new ArchiveRequest(
					new RepositoryReference( 'acme/plugin', 'repo-100', false, null ),
					self::SHA256_A,
					null,
					null,
					self::SHA256_A
				)
			);
			self::fail( '64-hex commit must be rejected by 40-hex-only provider.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
			self::assertFalse( $called );
			self::assertSame( array(), \RAN\RepositoryProvider\authenticated_archive_filters( 'http_request_args' ) );
		}
	}

	public function test_manual_mode_verifies_identity_resolves_ref_and_wires_operation_allowed(): void {
		$allowed = true;
		$calls   = 0;

		$flow = new ArchivePreparationFlow(
			resolve_repository_id: static function () use ( &$calls ): string {
				++$calls;
				return 'repo-100';
			},
			resolve_branch_head: static fn (): string => self::COMMIT_A,
			resolve_immutable_ref: static function ( RepositoryReference $repo, string $ref ): string {
				unset( $repo );
				self::assertSame( 'main', $ref );
				return self::COMMIT_A;
			},
			build_archive_url: static fn ( RepositoryReference $repo, string $ref ): string => 'https://api.example.test/repos/' . $repo->locator . '/zip/' . $ref,
			allowed_origins: static fn (): array => array( 'https://api.example.test' ),
			operation_allowed: static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);

		$archive = $flow->prepare(
			new ArchiveRequest(
				new RepositoryReference( 'acme/plugin', 'repo-100', false, null ),
				'main'
			)
		);

		self::assertSame( 1, $calls );
		$archive->verify_current_head();
		self::assertLessThan( 2, $calls );

		$allowed = false;
		$aborted = false;
		try {
			$archive->verify_current_head();
		} catch ( OperationRefused ) {
			$aborted = true;
		}
		self::assertTrue( $aborted );

		$archive->cleanup();
	}

	public function test_rejects_missing_stable_repository_id_and_unsafe_archive_url(): void {
		$flow = new ArchivePreparationFlow(
			resolve_repository_id: static fn (): string => 'repo-100',
			resolve_branch_head: static fn (): string => self::COMMIT_A,
			resolve_immutable_ref: static fn (): string => self::COMMIT_A,
			build_archive_url: static fn (): string => 'http://insecure.example.test/zip',
			allowed_origins: array( 'https://api.example.test' )
		);

		try {
			$flow->prepare(
				new ArchiveRequest(
					new RepositoryReference( 'acme/plugin', null, false, null ),
					'main'
				)
			);
			self::fail( 'Missing stable repository ID must be rejected.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 409, $exception->getCode() );
		}

		$this->expectException( RuntimeException::class );
		$flow->prepare(
			new ArchiveRequest(
				new RepositoryReference( 'acme/plugin', 'repo-100', false, null ),
				'main'
			)
		);
	}

	#[DataProvider( 'unsafe_archive_url_cases' )]
	public function test_rejects_archive_urls_with_userinfo_or_fragment( string $unsafe_url ): void {
		$flow = new ArchivePreparationFlow(
			resolve_repository_id: static fn (): string => 'repo-100',
			resolve_branch_head: static fn (): string => self::COMMIT_A,
			resolve_immutable_ref: static fn (): string => self::COMMIT_A,
			build_archive_url: static fn (): string => $unsafe_url,
			allowed_origins: array( 'https://host' )
		);

		try {
			$flow->prepare(
				new ArchiveRequest(
					new RepositoryReference( 'acme/plugin', 'repo-100', false, null ),
					'main'
				)
			);
			self::fail( 'Archive URL with userinfo or fragment must be rejected: ' . $unsafe_url );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'The prepared archive URL is invalid.', $exception->getMessage() );
			self::assertSame( array(), \RAN\RepositoryProvider\authenticated_archive_filters( 'http_request_args' ) );
		}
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
		$missing_store = new class() implements ProviderCredentialStore {
			public function credential_profiles(): array {
				return array();
			}

			public function credential_material( ?string $id = null ): ?array {
				unset( $id );
				return null;
			}
		};
		$broken_store  = new class() implements ProviderCredentialStore {
			public function credential_profiles(): array {
				return array();
			}

			public function credential_material( ?string $id = null ): ?array {
				unset( $id );
				throw new RuntimeException( 'Sidecar unreadable' );
			}
		};
		$request       = new ArchiveRequest(
			new RepositoryReference( 'acme/private', 'repo-100', true, null ),
			self::COMMIT_A,
			null,
			null,
			self::COMMIT_A
		);

		foreach ( array(
			array( $missing_store, 'credential_missing' ),
			array( $broken_store, 'credential_store_unavailable' ),
		) as [ $store, $expected_reason ] ) {
			$flow = new ArchivePreparationFlow(
				resolve_repository_id: static fn (): string => 'repo-100',
				resolve_branch_head: static fn (): string => self::COMMIT_A,
				resolve_immutable_ref: static fn (): string => self::COMMIT_A,
				build_archive_url: static fn (): string => 'https://api.example.test/zip',
				allowed_origins: array( 'https://api.example.test' ),
				credentials: $store
			);
			try {
				$flow->prepare( $request );
				self::fail( 'Expected ProviderRequestFailed: ' . $expected_reason );
			} catch ( ProviderRequestFailed $failure ) {
				self::assertSame( $expected_reason, $failure->failure->reason );
			}
		}

		$this->expectException( InvalidArgumentException::class );
		new ArchivePreparationFlow(
			static fn (): string => 'repo-100',
			static fn (): string => self::COMMIT_A,
			static fn (): string => self::COMMIT_A,
			static fn (): string => 'https://api.example.test/zip',
			array()
		);
	}
}
