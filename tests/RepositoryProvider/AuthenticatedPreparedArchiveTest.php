<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

require_once __DIR__ . '/AuthenticatedPreparedArchiveWordPressFunctions.php';

use Closure;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\Support\OperationRefused;
use ReflectionMethod;
use RuntimeException;

final class AuthenticatedPreparedArchiveTest extends TestCase {

	private const REF = '0123456789abcdef0123456789abcdef01234567';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();

		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();

		parent::tearDown();
	}

	public function test_distinct_same_and_cross_provider_archives_coexist_without_cross_authentication(): void {
		$github_one = new AuthenticatedPreparedArchive(
			'https://api.github.com/repos/example/plugin/zipball/' . self::REF,
			self::REF,
			$this->authorizer( 'Bearer github-one-canary' )
		);
		$github_two = new AuthenticatedPreparedArchive(
			'https://api.github.com/repos/example/theme/zipball/' . self::REF,
			self::REF,
			$this->authorizer( 'Bearer github-two-canary' )
		);
		$bitbucket  = new AuthenticatedPreparedArchive(
			'https://bitbucket.org/example/plugin/get/' . self::REF . '.zip',
			self::REF,
			$this->authorizer( 'Basic bitbucket-canary' )
		);

		self::assertCount( 3, $this->filters() );
		self::assertCount( 3, $this->actions() );

		$arguments = $this->apply_filters( $github_one->get_url() );
		self::assertSame( 'Bearer github-one-canary', $arguments['headers']['Authorization'] );
		self::assertCount( 2, $this->filters() );

		$arguments = $this->apply_filters( $github_two->get_url() );
		self::assertSame( 'Bearer github-two-canary', $arguments['headers']['Authorization'] );
		self::assertCount( 1, $this->filters() );

		$arguments = $this->apply_filters( $bitbucket->get_url() );
		self::assertSame( 'Basic bitbucket-canary', $arguments['headers']['Authorization'] );
		self::assertSame( array(), $this->filters() );
		self::assertCount( 3, $this->actions() );

		$github_one->cleanup();
		$github_two->cleanup();
		$bitbucket->cleanup();
		$this->assert_no_hooks();
	}

	public function test_public_archive_reserves_and_releases_its_exact_url(): void {
		$url    = 'https://archives.example.test/public.zip';
		$public = new AuthenticatedPreparedArchive( $url, self::REF );

		$this->expectExceptionMessage( 'already prepared' );
		try {
			new AuthenticatedPreparedArchive( $url, self::REF, $this->authorizer( 'Bearer private-canary' ) );
		} finally {
			$public->cleanup();
		}
	}

	public function test_released_public_url_can_be_prepared_again(): void {
		$url    = 'https://archives.example.test/reusable.zip';
		$public = new AuthenticatedPreparedArchive( $url, self::REF );
		$public->cleanup();
		$private = new AuthenticatedPreparedArchive( $url, self::REF, $this->authorizer( 'Bearer private-canary' ) );

		self::assertCount( 1, $this->filters() );
		self::assertCount( 1, $this->actions() );

		$private->cleanup();
		$this->assert_no_hooks();
	}

	public function test_clone_cannot_create_or_release_asecond_cleanup_authority(): void {
		$original = $this->private_archive( $this->authorizer( 'Bearer original-canary' ), '-clone' );

		try {
			clone $original; // @phpstan-ignore expr.resultUnused (Executing the private clone hook must throw; the result is intentionally unused.)
			self::fail( 'Prepared archives must not be cloneable.' );
		} catch ( \Error $error ) { // @phpstan-ignore catch.neverThrown (PHP throws Error for the private clone hook; PHPStan does not model that runtime rejection.)
			self::assertStringNotContainsString( 'original-canary', $error->getMessage() );
		}

		self::assertCount( 1, $this->filters() ); // @phpstan-ignore deadCode.unreachable (The private-clone Error is caught above and cleanup authority must remain intact.)
		self::assertCount( 1, $this->actions() );
		$this->assert_duplicate_url_rejected( $original->get_url() );
		self::assertCount( 1, $this->filters() );
		self::assertCount( 1, $this->actions() );

		$original->cleanup();
		$replacement = new AuthenticatedPreparedArchive( $original->get_url(), self::REF );
		$replacement->cleanup();
		$this->assert_no_hooks();
	}

	public function test_serialized_public_copy_cannot_release_its_owners_reservation(): void {
		$url   = 'https://archives.example.test/serialized-public.zip';
		$owner = new AuthenticatedPreparedArchive( $url, self::REF );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Exercise an adversarial copy of the runtime value.
		$serialized = serialize( $owner );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- The allowlist contains only the value under test.
		$copy = unserialize( $serialized, array( 'allowed_classes' => array( AuthenticatedPreparedArchive::class ) ) );

		self::assertInstanceOf( AuthenticatedPreparedArchive::class, $copy );
		$copy->cleanup();
		$this->assert_duplicate_url_rejected( $url );
		$this->assert_no_hooks();

		$owner->cleanup();
		$replacement = new AuthenticatedPreparedArchive( $url, self::REF );
		$replacement->cleanup();
		$this->assert_no_hooks();
	}

	public function test_pre_existing_mixed_case_authorization_fails_closed_and_cleans_explicitly(): void {
		$archive  = $this->private_archive( $this->authorizer( 'Bearer archive-canary' ) );
		$callback = $this->filters()[0]['callback'];

		try {
			$callback( array( 'headers' => array( 'aUtHoRiZaTiOn' => 'foreign-secret-canary' ) ), $archive->get_url() );
			self::fail( 'An inherited authorization header must be rejected.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringNotContainsString( 'foreign-secret-canary', $exception->getMessage() );
			self::assertStringNotContainsString( 'archive-canary', $exception->getMessage() );
		}

		self::assertSame( array(), $this->filters() );
		self::assertCount( 1, $this->actions() );
		$archive->cleanup();
		$this->assert_no_hooks();
	}

	public function test_throwing_and_malformed_authorizers_expose_only_fixed_failures(): void {
		$authorizers = array(
			static function (): never {
				throw new RuntimeException( 'authorizer-secret-canary' );
			},
			static fn (): string => 'malformed-secret-canary',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The archive authorizer accepts request arguments; this negative fixture deliberately returns malformed authorization headers.
			static fn ( array $arguments ): array => array(
				'headers' => array(
					'Authorization' => 'Bearer first-secret-canary',
					'authorization' => 'Bearer second-secret-canary',
				),
			),
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The archive authorizer accepts request arguments; this negative fixture deliberately returns malformed authorization headers.
			static fn ( array $arguments ): array => array( 'headers' => array( 'Authorization' => array( 'invalid-secret-canary' ) ) ),
		);

		foreach ( $authorizers as $index => $authorizer ) {
			$archive  = $this->private_archive( Closure::fromCallable( $authorizer ), '-' . $index );
			$callback = $this->filters()[0]['callback'];

			try {
				$callback( array( 'headers' => array() ), $archive->get_url() );
				self::fail( 'Unsafe authorizer output must be rejected.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 'Provider archive authentication could not be applied safely.', $exception->getMessage() );
				self::assertStringNotContainsString( 'secret-canary', $exception->getMessage() );
			}

			self::assertSame( array(), $this->filters() );
			self::assertCount( 1, $this->actions() );
			$archive->cleanup();
			$this->assert_no_hooks();
		}
	}

	public function test_download_retry_is_bound_to_one_stream_url_revision_and_owner(): void {
		$args = array(
			'filename'    => '/fixture/stream',
			'stream'      => true,
			'redirection' => 0,
		);
		foreach ( array( 'valid', 'url', 'revision', 'cleanup' ) as $case ) {
			$archive = $this->private_archive( $this->authorizer( 'Basic fixture' ) );
			$url     = $archive->get_url();
			$retry   = $archive->reserve_download_retry( static fn ( array $request ): bool => $args === $request );
			self::assertNotNull( $retry );
			self::assertNull( $archive->reserve_download_retry( static fn ( array $request ): bool => $args === $request ) );
			self::assertSame( array( 'headers' => array() ), $this->apply_filters( $url ) );
			self::assertSame( 'Basic fixture', $archive->authenticate_request( $args, $url )['headers']['Authorization'] );
			if ( 'cleanup' === $case ) {
				$archive->cleanup();
			}
			try {
				$retry( 'url' === $case ? $url . '?other' : $url, 'revision' === $case ? 'other-ref' : self::REF );
				self::assertSame( 'valid', $case );
				self::assertSame( 'Basic fixture', $archive->authenticate_request( $args, $url )['headers']['Authorization'] );
			} catch ( RuntimeException $failure ) {
				self::assertNotSame( 'valid', $case );
				self::assertSame( 'Provider archive retry is unavailable.', $failure->getMessage() );
			}
			try {
				$retry( $url, self::REF );
				self::fail( 'Retry authority must be consumed once.' );
			} catch ( RuntimeException $failure ) {
				self::assertSame( 'Provider archive retry is unavailable.', $failure->getMessage() );
			}
			$archive->cleanup();
			$this->assert_no_hooks();
		}
	}

	public function test_cleanup_is_idempotent_and_verifier_survives_it(): void {
		$verified = 0;
		$archive  = new AuthenticatedPreparedArchive(
			'https://archives.example.test/verifier.zip',
			self::REF,
			$this->authorizer( 'Bearer verifier-canary' ),
			static function () use ( &$verified ): void {
				++$verified;
			}
		);
		$callback = $this->filters()[0]['callback'];

		$archive->cleanup();
		$archive->cleanup();
		$archive->verify_current_head();

		self::assertSame( 1, $verified );
		$this->assert_no_hooks();

		try {
			$callback( array( 'headers' => array() ), $archive->get_url() );
			self::fail( 'Cleaned authentication must remain unavailable.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringNotContainsString( 'verifier-canary', $exception->getMessage() );
		}
	}

	public function test_cleanup_closes_guarded_archive_resources_but_retains_fresh_head_authority(): void {
		$allowed       = true;
		$verifications = 0;
		$archive       = new AuthenticatedPreparedArchive(
			'https://archives.example.test/guarded-cleanup-verifier.zip',
			self::REF,
			$this->authorizer( 'Bearer guarded-cleanup-canary' ),
			static function () use ( &$allowed, &$verifications ): void {
				++$verifications;
				$allowed = 1 === $verifications;
			},
			static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);
		$archive->cleanup();
		$this->assert_no_hooks();

		$this->assert_operation_refused( fn () => $archive->get_url() );
		$this->assert_operation_refused( fn () => $archive->get_resolved_ref() );
		$archive->verify_current_head();
		self::assertSame( 1, $verifications );

		$allowed = false;
		$this->assert_operation_refused( fn () => $archive->verify_current_head() );
		self::assertSame( 1, $verifications );

		$allowed = true;
		$this->assert_operation_refused( fn () => $archive->verify_current_head() );
		self::assertSame( 2, $verifications );
	}

	public function test_anonymous_operation_guard_survives_repeated_http_and_never_touches_foreign_urls(): void {
		$allowed = true;
		$calls   = 0;
		$url     = 'https://archives.example.test/guarded-public.zip';
		$archive = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			operation_guard: static function () use ( &$allowed, &$calls ): bool {
				++$calls;
				return $allowed;
			}
		);
		self::assertSame( $url, $archive->get_url() );
		self::assertSame( self::REF, $archive->get_resolved_ref() );
		self::assertSame( array( 'headers' => array() ), $this->apply_filters( $url ) );
		$before = $calls;
		$this->apply_filters( $url );
		self::assertSame( $before + 1, $calls );
		self::assertCount( 1, $this->filters() );
		$allowed = false;
		$before  = $calls;
		self::assertSame( array( 'headers' => array() ), $this->apply_filters( 'https://other.example.test/archive.zip' ) );
		self::assertSame( $before, $calls );
		foreach ( array( fn () => $this->apply_filters( $url ), fn () => $archive->get_url(), fn () => $archive->get_resolved_ref(), fn () => $archive->verify_current_head() ) as $operation ) {
			$this->assert_operation_refused( $operation );
		}
		$before = $calls;
		$archive->cleanup();
		$archive->cleanup();
		self::assertSame( $before, $calls );
		$this->assert_no_hooks();
		$allowed = true;
		$this->assert_operation_refused( fn () => $archive->get_url() );
		$replacement = new AuthenticatedPreparedArchive( $url, self::REF );
		$replacement->cleanup();
	}

	public function test_private_guard_preserves_one_request_authentication_and_rechecks_authorizer_drift(): void {
		foreach ( array( false, true ) as $drift ) {
			$allowed        = true;
			$authorizations = 0;
			$url            = 'https://archives.example.test/guarded-private-' . (int) $drift . '.zip';
			$archive        = new AuthenticatedPreparedArchive(
				$url,
				self::REF,
				static function ( array $arguments ) use ( &$allowed, &$authorizations, $drift ): array {
					++$authorizations;
					$arguments['headers']['Authorization'] = 'Bearer guarded-test-only';
					$allowed                               = ! $drift;
					return $arguments;
				},
				operation_guard: static function () use ( &$allowed ): bool {
					return $allowed;
				}
			);
			if ( $drift ) {
				$this->assert_operation_refused( fn () => $this->apply_filters( $url ) );
			} else {
				self::assertSame( 'Bearer guarded-test-only', $this->apply_filters( $url )['headers']['Authorization'] );
				self::assertSame( array( 'headers' => array() ), $this->apply_filters( $url ) );
			}
			self::assertSame( 1, $authorizations );
			self::assertCount( 1, $this->filters() );
			$allowed = false;
			$this->assert_operation_refused( fn () => $this->apply_filters( $url ) );
			$archive->cleanup();
			$this->assert_no_hooks();
		}
	}

	public function test_guard_refuses_before_authorizer_and_after_head_verifier(): void {
		$allowed        = false;
		$authorizations = 0;
		$verifications  = 0;
		$url            = 'https://archives.example.test/guarded-head.zip';
		$archive        = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			static function ( array $arguments ) use ( &$authorizations ): array {
				++$authorizations;
				return $arguments; },
			static function () use ( &$allowed, &$verifications ): void {
				++$verifications;
				$allowed = false; },
			static function () use ( &$allowed ): bool {
				return $allowed; }
		);
		$this->assert_operation_refused( fn () => $this->apply_filters( $url ) );
		$this->assert_operation_refused( fn () => $archive->verify_current_head() );
		self::assertSame( 0, $authorizations );
		self::assertSame( 0, $verifications );
		$allowed = true;
		$this->assert_operation_refused( fn () => $archive->verify_current_head() );
		self::assertSame( 1, $verifications );
		$archive->cleanup();
	}

	public function test_throwing_and_nonboolean_guards_only_expose_fixed_refusals(): void {
		foreach ( array( static fn (): int => 1, static fn (): string => 'true', static fn (): mixed => null, static fn (): never => throw new RuntimeException( 'secret-canary' ) ) as $index => $guard ) {
			$url     = 'https://archives.example.test/invalid-guard-' . $index . '.zip';
			$archive = new AuthenticatedPreparedArchive( $url, self::REF, operation_guard: $guard );
			$this->assert_operation_refused( fn () => $archive->get_url() );
			$this->assert_operation_refused( fn () => $this->apply_filters( $url ) );
			$archive->cleanup();
			$this->assert_no_hooks();
		}
	}

	public function test_final_http_guard_catches_drift_from_an_intervening_argument_filter(): void {
		$allowed = true;
		$url     = 'https://archives.example.test/late-filter.zip';
		$archive = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			operation_guard: static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);
		\RAN\RepositoryProvider\add_filter(
			'http_request_args',
			static function ( array $arguments ) use ( &$allowed ): array {
				$allowed = false;
				return $arguments;
			},
			20
		);
		$this->assert_operation_refused( fn () => $this->apply_filters( $url ) );
		$archive->cleanup();
	}

	public function test_guarded_redirects_follow_only_the_owned_requests_chain_and_refuse_later_drift(): void {
		foreach ( array( false, true ) as $private ) {
			$allowed  = true;
			$url      = 'https://archives.example.test/redirect-guard-' . (int) $private . '.zip';
			$archive  = new AuthenticatedPreparedArchive(
				$url,
				self::REF,
				$private ? $this->authorizer( 'Bearer redirect-canary' ) : null,
				operation_guard: static function () use ( &$allowed ): bool {
					return $allowed;
				}
			);
			$hooks    = new \stdClass();
			$location = 'https://cdn.example.test/first';
			$headers  = array(
				'Authorization' => 'Bearer redirect-canary',
				'Accept'        => 'application/zip',
			);
			$callback = $this->actions()[0]['callback'];
			$callback( $location, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $url ) );
			self::assertSame( array( 'Accept' => 'application/zip' ), $headers );
			$callback( $location, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => 'https://cdn.example.test/first' ) );
			$allowed         = false;
			$foreign_headers = array( 'Authorization' => 'Bearer foreign-canary' );
			$callback( $location, $foreign_headers, null, array( 'hooks' => new \stdClass() ), (object) array( 'url' => 'https://cdn.example.test/first' ) );
			self::assertSame( array( 'Authorization' => 'Bearer foreign-canary' ), $foreign_headers );
			$this->assert_operation_refused(
				static function () use ( $callback, &$location, &$headers, $hooks ): void {
					$callback( $location, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => 'https://cdn.example.test/second' ) );
				}
			);
			$archive->cleanup();
			$this->assert_no_hooks();
		}
	}

	public function test_redirect_strips_all_provider_injected_auth_headers_and_cookies_across_hops(): void {
		$url     = 'https://git.example.test/api/v4/projects/1/repository/archive.zip';
		$archive = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			static function ( array $arguments ): array {
				$arguments['headers']['Authorization'] = 'Bearer primary-canary';
				$arguments['headers']['X-Api-Key']     = 'api-key-canary';
				$arguments['headers']['X-Custom-Auth'] = 'modified-canary';
				return $arguments;
			},
			operation_guard: static fn (): bool => true
		);

		$initial = array(
			'headers' => array(
				'Accept'        => 'application/zip',
				'X-Custom-Auth' => 'placeholder',
			),
		);
		$filters = $this->filters();
		usort( $filters, static fn ( array $left, array $right ): int => $left['priority'] <=> $right['priority'] );
		$authenticated = $initial;
		foreach ( $filters as $filter ) {
			$authenticated = $filter['callback']( $authenticated, $url );
		}
		self::assertSame( 'Bearer primary-canary', $authenticated['headers']['Authorization'] );

		$hooks    = new \stdClass();
		$location = 'https://cdn.example.test/archive.zip';
		$headers  = array(
			'Accept'        => 'application/zip',
			'Authorization' => 'Bearer primary-canary',
			'private-token' => 'private-token-custom-canary',
			'X-API-KEY'     => 'api-key-canary',
			'X-Custom-Auth' => 'modified-canary',
			'Cookie'        => 'session=cookie-canary',
		);
		$callback = $this->actions()[0]['callback'];
		$callback( $location, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $url ) );
		self::assertSame( array( 'Accept' => 'application/zip' ), $headers );

		// Subsequent redirect hop in the same chain also strips any reattached auth or cookie headers.
		$hop_headers = array(
			'Accept'        => 'application/zip',
			'PRIVATE-TOKEN' => 'private-token-custom-canary',
			'cookie'        => 'session=hop-canary',
		);
		$callback( $location, $hop_headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $location ) );
		self::assertSame( array( 'Accept' => 'application/zip' ), $hop_headers );

		// Foreign requests remain untouched.
		$foreign_headers = array(
			'PRIVATE-TOKEN' => 'foreign-canary',
			'Cookie'        => 'foreign=1',
		);
		$callback( $location, $foreign_headers, null, array( 'hooks' => new \stdClass() ), (object) array( 'url' => 'https://other.example.test/archive.zip' ) );
		self::assertSame(
			array(
				'PRIVATE-TOKEN' => 'foreign-canary',
				'Cookie'        => 'foreign=1',
			),
			$foreign_headers
		);

		$archive->cleanup();
		$this->assert_no_hooks();
	}

	public function test_a_refused_hook_carries_no_header_in_its_stack_frames(): void {
		$sentinel = 'Bearer sntl-cred-7c1d';
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Turns argument capture on for this trace assertion and restores the previous value below.
		$previous = ini_set( 'zend.exception_ignore_args', '0' );
		try {
			$allowed = true;
			$url     = 'https://archives.example.test/trace-guard.zip';
			$archive = new AuthenticatedPreparedArchive(
				$url,
				self::REF,
				operation_guard: static function () use ( &$allowed ): bool {
					return $allowed;
				}
			);
			$headers = array( 'Authorization' => $sentinel );
			$hooks   = new \stdClass();
			$scrub   = $this->actions()[0]['callback'];
			$first   = 'https://cdn.example.test/first';
			$scrub( $first, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $url ) );
			$headers  = array( 'Authorization' => $sentinel );
			$allowed  = false;
			$failures = array(
				'filter'   => function () use ( $archive, $url, $sentinel ): void {
					$archive->guard_request( array( 'headers' => array( 'Authorization' => $sentinel ) ), $url );
				},
				'redirect' => function () use ( $scrub, &$headers, $url ): void {
					$other = 'https://cdn.example.test/other';
					$scrub( $other, $headers, null, array( 'hooks' => new \stdClass() ), (object) array( 'url' => $url ) );
				},
			);
			foreach ( $failures as $name => $operation ) {
				try {
					$operation();
					self::fail( $name );
				} catch ( RuntimeException $failure ) {
					// A parameter marked sensitive is replaced in the structured trace, not just cut in the string form.
					self::assertNotEmpty( $failure->getTrace(), $name );
					self::assertStringNotContainsString( 'sntl-cred', print_r( $failure->getTrace(), true ) . $failure->getTraceAsString(), $name ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Flattens the structured trace for the leak assertion.
				}
			}
			$archive->cleanup();
		} finally {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restores the value changed above.
			ini_set( 'zend.exception_ignore_args', false === $previous ? '' : $previous );
		}
	}

	private function assert_operation_refused( Closure $operation ): void {
		try {
			$operation();
			self::fail( 'Unavailable archive operation proceeded.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'Provider archive operation is unavailable.', $failure->getMessage() );
		}
	}

	private function private_archive( Closure $authorizer, string $suffix = '' ): AuthenticatedPreparedArchive {
		return new AuthenticatedPreparedArchive(
			'https://archives.example.test/private' . $suffix . '.zip',
			self::REF,
			$authorizer
		);
	}

	private function authorizer( string $authorization ): Closure {
		return static function ( array $arguments ) use ( $authorization ): array {
			$arguments['headers']['Authorization'] = $authorization;

			return $arguments;
		};
	}

	private function assert_duplicate_url_rejected( string $url ): void {
		try {
			new AuthenticatedPreparedArchive( $url, self::REF );
			self::fail( 'A reserved archive URL must be rejected.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'The provider archive URL is already prepared for this request.', $exception->getMessage() );
		}
	}

	/**
	 * @return array<string, mixed>
	 * @phpstan-impure HTTP hooks consume authentication and recheck mutable authority.
	 */
	private function apply_filters( string $url ): array {
		$arguments = array( 'headers' => array() );
		$filters   = $this->filters();
		usort( $filters, static fn ( array $left, array $right ): int => $left['priority'] <=> $right['priority'] );
		foreach ( $filters as $filter ) {
			$arguments = $filter['callback']( $arguments, $url );
		}

		return $arguments;
	}

	/** @return list<array{callback: callable, priority: int, accepted_args: int}> */
	private function filters(): array {
		return \RAN\RepositoryProvider\authenticated_archive_filters( 'http_request_args' );
	}

	/** @return list<array{callback: callable, priority: int, accepted_args: int}> */
	private function actions(): array {
		return \RAN\RepositoryProvider\authenticated_archive_actions( AuthenticatedPreparedArchive::REDIRECT_HOOK );
	}

	public function test_redirect_rejects_unsafe_targets_enforces_hop_cap_and_marks_authenticate_request_sensitive(): void {
		$method     = new ReflectionMethod( AuthenticatedPreparedArchive::class, 'authenticate_request' );
		$parameters = $method->getParameters();
		self::assertNotEmpty( $parameters[0]->getAttributes( \SensitiveParameter::class ) );

		$url     = 'https://archives.example.test/strict-redirect.zip';
		$archive = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			$this->authorizer( 'Bearer hop-canary' ),
			operation_guard: static fn (): bool => true
		);
		$hooks   = new \stdClass();
		$scrub   = $this->actions()[0]['callback'];

		foreach ( array(
			'http://insecure.example.test/archive.zip',
			'https://user:pass@cdn.example.test/archive.zip',
			'https://cdn.example.test/archive.zip#frag',
			'https://cdn.example.test:8443:443/archive.zip',
			'https://example..test/archive.zip',
			'/relative/path.zip',
		) as $bad_target ) {
			$headers = array( 'Authorization' => 'Bearer hop-canary' );
			try {
				$scrub( $bad_target, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $url ) );
				self::fail( 'Unsafe redirect target must be rejected: ' . $bad_target );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 'Provider archive redirect target is invalid.', $exception->getMessage() );
				self::assertSame( array(), $headers );
			}
		}

		// Exceeding MAX_REDIRECT_HOPS fails closed after 5 valid HTTPS hops.
		$location = 'https://cdn.example.test/hop.zip';
		for ( $hop = 1; $hop <= 5; ++$hop ) {
			$headers = array( 'Authorization' => 'Bearer hop-canary' );
			$scrub( $location, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => 1 === $hop ? $url : $location ) );
			self::assertSame( array(), $headers );
		}
		try {
			$headers = array();
			$scrub( $location, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $location ) );
			self::fail( 'Sixth redirect hop must exceed hop cap.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Provider archive redirect limit exceeded.', $exception->getMessage() );
		}

		$archive->cleanup();
		$this->expectException( OperationRefused::class );
		$archive->get_url();
	}

	public function test_unguarded_archive_enforces_hop_two_bounds_and_download_retry_resets_redirect_chain(): void {
		// Unguarded private archive must still track the redirect chain on Hop 2+.
		$url       = 'https://archives.example.test/unguarded-chain.zip';
		$unguarded = new AuthenticatedPreparedArchive( $url, self::REF, $this->authorizer( 'Bearer unguarded-canary' ) );
		$scrub     = $this->actions()[0]['callback'];
		$hooks     = new \stdClass();
		$hop_one   = 'https://cdn.example.test/hop-1.zip';
		$headers   = array( 'Authorization' => 'Bearer unguarded-canary' );
		$scrub( $hop_one, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $url ) );
		self::assertSame( array(), $headers );

		$hop_two_headers = array( 'Cookie' => 'session=leaked' );
		$bad_hop_two     = 'http://downgrade.example.test/hop-2.zip';
		try {
			$scrub( $bad_hop_two, $hop_two_headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $hop_one ) );
			self::fail( 'Hop 2 plaintext redirect must fail closed even without an operation guard.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Provider archive redirect target is invalid.', $exception->getMessage() );
			self::assertSame( array(), $hop_two_headers );
		}
		$unguarded->cleanup();
		$this->assert_no_hooks();

		// Retry after a redirected attempt resets redirect_hooks and redirect_hops for the fresh HTTP call.
		$retry_url = 'https://archives.example.test/retry-redirect-chain.zip';
		$guarded   = new AuthenticatedPreparedArchive(
			$retry_url,
			self::REF,
			$this->authorizer( 'Bearer retry-canary' ),
			operation_guard: static fn (): bool => true
		);
		$retry     = $guarded->reserve_download_retry( static fn ( array $args ): bool => true === ( $args['stream'] ?? false ) );
		self::assertNotNull( $retry );
		$guarded->authenticate_request( array( 'stream' => true ), $retry_url );
		$scrub_guarded = $this->actions()[0]['callback'];
		$attempt_one   = new \stdClass();
		$target_one    = 'https://cdn.example.test/attempt-1.zip';
		$headers_one   = array( 'Authorization' => 'Bearer retry-canary' );
		$scrub_guarded( $target_one, $headers_one, null, array( 'hooks' => $attempt_one ), (object) array( 'url' => $retry_url ) );
		self::assertSame( array(), $headers_one );

		$retry( $retry_url, self::REF );
		$guarded->authenticate_request( array( 'stream' => true ), $retry_url );
		$attempt_two = new \stdClass();
		$target_two  = 'https://cdn.example.test/attempt-2.zip';
		$headers_two = array( 'Authorization' => 'Bearer retry-canary' );
		$scrub_guarded( $target_two, $headers_two, null, array( 'hooks' => $attempt_two ), (object) array( 'url' => $retry_url ) );
		self::assertSame( array(), $headers_two );
		$guarded->cleanup();
		$this->assert_no_hooks();
	}

	public function test_private_token_is_accepted_on_hop_one_stripped_on_redirect_and_mutually_exclusive_with_authorization(): void {
		$url           = 'https://gitlab.example.test/api/v4/projects/42/repository/archive.zip';
		$archive       = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			static function ( array $args ): array {
				$args['headers']                  = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
				$args['headers']['Private-Token'] = 'private-token-hop1-canary';
				return $args;
			}
		);
		$auth_callback = $this->filters()[0]['callback'];
		$scrub         = $this->actions()[0]['callback'];

		$authenticated = $auth_callback( array( 'headers' => array() ), $url );
		self::assertSame( array( 'Private-Token' => 'private-token-hop1-canary' ), $authenticated['headers'] );

		$redirect_headers = array(
			'Private-Token' => 'private-token-hop1-canary',
			'Accept'        => 'application/zip',
		);
		$target           = 'https://cdn.example.test/archive.zip';
		$scrub( $target, $redirect_headers, null, array( 'hooks' => new \stdClass() ), (object) array( 'url' => $url ) );
		self::assertSame( array( 'Accept' => 'application/zip' ), $redirect_headers );
		$archive->cleanup();
		$this->assert_no_hooks();

		// Pre-existing Private-Token fails closed.
		$preexisting = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			static fn ( array $args ): array => array_merge( $args, array( 'headers' => array( 'Private-Token' => 'private-token-second-canary' ) ) )
		);
		try {
			( $this->filters()[0]['callback'] )( array( 'headers' => array( 'pRiVaTe-ToKeN' => 'foreign-canary' ) ), $url );
			self::fail( 'Pre-existing Private-Token header must fail closed.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringNotContainsString( 'foreign-canary', $exception->getMessage() );
			self::assertStringNotContainsString( 'private-token-second-canary', $exception->getMessage() );
		}
		$preexisting->cleanup();
		$this->assert_no_hooks();

		// Supplying both Authorization and Private-Token is refused.
		$both = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			static fn ( array $args ): array => array_merge(
				$args,
				array(
					'headers' => array(
						'Authorization' => 'Bearer auth-canary',
						'Private-Token' => 'private-token-both-canary',
					),
				)
			)
		);
		try {
			( $this->filters()[0]['callback'] )( array( 'headers' => array() ), $url );
			self::fail( 'Supplying both Authorization and Private-Token must fail closed.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Provider archive authentication could not be applied safely.', $exception->getMessage() );
			self::assertStringNotContainsString( 'canary', $exception->getMessage() );
		}
		$both->cleanup();
		$this->assert_no_hooks();
	}

	private function assert_no_hooks(): void {
		self::assertSame( array(), $this->filters() );
		self::assertSame( array(), $this->actions() );
	}
}
