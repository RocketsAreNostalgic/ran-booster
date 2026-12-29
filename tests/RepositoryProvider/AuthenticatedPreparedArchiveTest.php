<?php
/**
 * Unit tests for AuthenticatedPreparedArchive authentication, guard, and redirect scrubbing contracts.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

require_once __DIR__ . '/AuthenticatedPreparedArchiveWordPressFunctions.php';

use Closure;
use Error;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\Support\OperationRefused;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use stdClass;

/** Verifies one-request archive authentication, operation guards, retry binding, and redirect scrubbing. */
final class AuthenticatedPreparedArchiveTest extends TestCase {

	private const REF            = '0123456789abcdef0123456789abcdef01234567';
	private const AUTH_ERROR     = 'Provider archive authentication could not be applied safely.';
	private const REDIRECT_ERROR = 'Provider archive redirect target is invalid.';

	#[Before]
	protected function set_up(): void {
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
	}

	#[After]
	protected function tear_down(): void {
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
	}

	public function test_distinct_same_and_cross_provider_archives_coexist_without_cross_authentication(): void {
		$cases    = array(
			array( 'https://api.github.com/repos/example/plugin/zipball/' . self::REF, 'Bearer github-one-canary' ),
			array( 'https://api.github.com/repos/example/theme/zipball/' . self::REF, 'Bearer github-two-canary' ),
			array( 'https://bitbucket.org/example/plugin/get/' . self::REF . '.zip', 'Basic bitbucket-canary' ),
		);
		$archives = array_map(
			fn ( #[SensitiveParameter] array $spec ): AuthenticatedPreparedArchive => new AuthenticatedPreparedArchive( $spec[0], self::REF, $this->authorizer( $spec[1] ) ),
			$cases
		);

		self::assertCount( 3, $this->filters() );
		self::assertCount( 3, $this->actions() );
		foreach ( $cases as $index => $case ) {
			self::assertSame( $case[1], $this->apply_filters( $archives[ $index ]->get_url() )['headers']['Authorization'] );
			self::assertCount( 2 - $index, $this->filters() );
		}
		self::assertSame( array(), $this->filters() );
		self::assertCount( 3, $this->actions() );

		foreach ( $archives as $archive ) {
			$archive->cleanup();
		}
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
		} catch ( Error $error ) { // @phpstan-ignore catch.neverThrown (PHP throws Error for the private clone hook; PHPStan does not model that runtime rejection.)
			self::assertStringNotContainsString( 'original-canary', $error->getMessage() );
		}

		self::assertCount( 1, $this->filters() ); // @phpstan-ignore deadCode.unreachable (The private-clone Error is caught above and cleanup authority must remain intact.)
		self::assertCount( 1, $this->actions() );
		$this->assert_duplicate_url_rejected( $original->get_url() );
		self::assertCount( 1, $this->filters() );
		self::assertCount( 1, $this->actions() );

		$original->cleanup();
		( new AuthenticatedPreparedArchive( $original->get_url(), self::REF ) )->cleanup();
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
		( new AuthenticatedPreparedArchive( $url, self::REF ) )->cleanup();
		$this->assert_no_hooks();
	}

	public function test_pre_existing_mixed_case_authorization_fails_closed_and_cleans_explicitly(): void {
		$called   = false;
		$archive  = $this->private_archive(
			static function ( #[SensitiveParameter] array $arguments ) use ( &$called ): array {
				$called                                = true;
				$arguments['headers']['Authorization'] = 'Bearer archive-canary';
				return $arguments;
			}
		);
		$callback = $this->filters()[0]['callback'];

		$this->assert_runtime_refusal(
			static fn () => $callback( array( 'headers' => array( 'aUtHoRiZaTiOn' => 'foreign-secret-canary' ) ), $archive->get_url() ),
			null,
			array( 'foreign-secret-canary', 'archive-canary' )
		);

		self::assertFalse( $called );
		self::assertSame( array(), $this->filters() );
		self::assertCount( 1, $this->actions() );
		$archive->cleanup();
		$this->assert_no_hooks();
	}

	public function test_throwing_and_malformed_authorizers_expose_only_fixed_failures(): void {
		$authorizers = array(
			static fn (): never => throw new RuntimeException( 'authorizer-secret-canary' ),
			static fn (): string => 'malformed-secret-canary',
			static fn (): array => array(
				'headers' => array(
					'Authorization' => 'Bearer first-secret-canary',
					'authorization' => 'Bearer second-secret-canary',
				),
			),
			static fn (): array => array( 'headers' => array( 'Authorization' => array( 'invalid-secret-canary' ) ) ),
		);

		foreach ( $authorizers as $index => $authorizer ) {
			$archive  = $this->private_archive( Closure::fromCallable( $authorizer ), '-' . $index );
			$callback = $this->filters()[0]['callback'];
			$this->assert_runtime_refusal(
				static fn () => $callback( array( 'headers' => array() ), $archive->get_url() ),
				self::AUTH_ERROR,
				array( 'secret-canary' )
			);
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
			$retry   = $archive->reserve_download_retry( static fn ( #[SensitiveParameter] array $request ): bool => $args === $request );
			self::assertNotNull( $retry );
			self::assertNull( $archive->reserve_download_retry( static fn ( #[SensitiveParameter] array $request ): bool => $args === $request ) );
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
			$this->assert_runtime_refusal( static fn () => $retry( $url, self::REF ), 'Provider archive retry is unavailable.' );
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
		$this->assert_runtime_refusal( static fn () => $callback( array( 'headers' => array() ), $archive->get_url() ), null, array( 'verifier-canary' ) );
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
		( new AuthenticatedPreparedArchive( $url, self::REF ) )->cleanup();
	}

	public function test_private_guard_preserves_one_request_authentication_and_rechecks_authorizer_drift(): void {
		foreach ( array( false, true ) as $drift ) {
			$allowed        = true;
			$authorizations = 0;
			$url            = 'https://archives.example.test/guarded-private-' . (int) $drift . '.zip';
			$archive        = new AuthenticatedPreparedArchive(
				$url,
				self::REF,
				static function ( #[SensitiveParameter] array $arguments ) use ( &$allowed, &$authorizations, $drift ): array {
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
			static function ( #[SensitiveParameter] array $arguments ) use ( &$authorizations ): array {
				++$authorizations;
				return $arguments;
			},
			static function () use ( &$allowed, &$verifications ): void {
				++$verifications;
				$allowed = false;
			},
			static function () use ( &$allowed ): bool {
				return $allowed;
			}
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
			static function ( #[SensitiveParameter] array $arguments ) use ( &$allowed ): array {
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
			$hooks    = new stdClass();
			$location = 'https://cdn.example.test/first';
			$callback = $this->actions()[0]['callback'];
			$headers  = $this->dispatch_redirect(
				$callback,
				$location,
				array(
					'Authorization' => 'Bearer redirect-canary',
					'Accept'        => 'application/zip',
				),
				$hooks,
				$url
			);
			self::assertSame( array( 'Accept' => 'application/zip' ), $headers );
			$headers = $this->dispatch_redirect( $callback, $location, $headers, $hooks, 'https://cdn.example.test/first' );
			$allowed = false;
			self::assertSame(
				array( 'Authorization' => 'Bearer foreign-canary' ),
				$this->dispatch_redirect( $callback, $location, array( 'Authorization' => 'Bearer foreign-canary' ), new stdClass(), 'https://cdn.example.test/first' )
			);
			$this->assert_operation_refused( fn () => $this->dispatch_redirect( $callback, $location, $headers, $hooks, 'https://cdn.example.test/second' ) );
			$archive->cleanup();
			$this->assert_no_hooks();
		}
	}

	public function test_redirect_strips_all_provider_injected_auth_headers_and_cookies_across_hops(): void {
		$url     = 'https://git.example.test/api/v4/projects/1/repository/archive.zip';
		$archive = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			$this->authorizer(
				array(
					'Authorization' => 'Bearer primary-canary',
					'X-Api-Key'     => 'api-key-canary',
					'X-Custom-Auth' => 'modified-canary',
				)
			),
			operation_guard: static fn (): bool => true
		);

		$authenticated = $this->apply_filters(
			$url,
			array(
				'headers' => array(
					'Accept'        => 'application/zip',
					'X-Custom-Auth' => 'placeholder',
				),
			)
		);
		self::assertSame( 'Bearer primary-canary', $authenticated['headers']['Authorization'] );

		$hooks    = new stdClass();
		$location = 'https://cdn.example.test/archive.zip';
		$callback = $this->actions()[0]['callback'];
		$hop_one  = array(
			'Accept'        => 'application/zip',
			'Authorization' => 'Bearer primary-canary',
			'private-token' => 'private-token-custom-canary',
			'X-API-KEY'     => 'api-key-canary',
			'X-Custom-Auth' => 'modified-canary',
			'Cookie'        => 'session=cookie-canary',
		);
		self::assertSame( array( 'Accept' => 'application/zip' ), $this->dispatch_redirect( $callback, $location, $hop_one, $hooks, $url ) );

		// Subsequent redirect hop in the same chain also strips any reattached auth or cookie headers.
		$hop_two = array(
			'Accept'        => 'application/zip',
			'PRIVATE-TOKEN' => 'private-token-custom-canary',
			'cookie'        => 'session=hop-canary',
		);
		self::assertSame( array( 'Accept' => 'application/zip' ), $this->dispatch_redirect( $callback, $location, $hop_two, $hooks, $location ) );

		// Foreign requests remain untouched.
		$foreign = array(
			'PRIVATE-TOKEN' => 'foreign-canary',
			'Cookie'        => 'foreign=1',
		);
		self::assertSame( $foreign, $this->dispatch_redirect( $callback, $location, $foreign, new stdClass(), 'https://other.example.test/archive.zip' ) );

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
			$scrub   = $this->actions()[0]['callback'];
			$this->dispatch_redirect( $scrub, 'https://cdn.example.test/first', array( 'Authorization' => $sentinel ), new stdClass(), $url );
			$headers  = array( 'Authorization' => $sentinel );
			$allowed  = false;
			$failures = array(
				'filter'   => function () use ( $archive, $url, $sentinel ): void {
					$archive->guard_request( array( 'headers' => array( 'Authorization' => $sentinel ) ), $url );
				},
				'redirect' => function () use ( $scrub, &$headers, $url ): void {
					$other = 'https://cdn.example.test/other';
					$scrub( $other, $headers, null, array( 'hooks' => new stdClass() ), (object) array( 'url' => $url ) );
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

	public function test_redirect_rejects_unsafe_targets_enforces_hop_cap_and_marks_authenticate_request_sensitive(): void {
		$method = new ReflectionMethod( AuthenticatedPreparedArchive::class, 'authenticate_request' );
		self::assertNotEmpty( $method->getParameters()[0]->getAttributes( SensitiveParameter::class ) );

		$url     = 'https://archives.example.test/strict-redirect.zip';
		$archive = new AuthenticatedPreparedArchive( $url, self::REF, $this->authorizer( 'Bearer hop-canary' ), operation_guard: static fn (): bool => true );
		$hooks   = new stdClass();
		$scrub   = $this->actions()[0]['callback'];

		foreach ( array(
			'http://insecure.example.test/archive.zip',
			'https://user:pass@cdn.example.test/archive.zip',
			'https://cdn.example.test/archive.zip#frag',
			'https://cdn.example.test:8443:443/archive.zip',
			'https://example..test/archive.zip',
			'/relative/path.zip',
		) as $bad_target ) {
			$this->assert_redirect_refused( $scrub, $bad_target, array( 'Authorization' => 'Bearer hop-canary' ), $hooks, $url, self::REDIRECT_ERROR );
		}

		// Exceeding MAX_REDIRECT_HOPS fails closed after 5 valid HTTPS hops.
		$location = 'https://cdn.example.test/hop.zip';
		for ( $hop = 1; $hop <= 5; ++$hop ) {
			self::assertSame( array(), $this->dispatch_redirect( $scrub, $location, array( 'Authorization' => 'Bearer hop-canary' ), $hooks, 1 === $hop ? $url : $location ) );
		}
		$this->assert_redirect_refused( $scrub, $location, array(), $hooks, $location, 'Provider archive redirect limit exceeded.' );

		$archive->cleanup();
		$this->expectException( OperationRefused::class );
		$archive->get_url();
	}

	public function test_unguarded_archive_enforces_hop_two_bounds_and_download_retry_resets_redirect_chain(): void {
		// Unguarded private archive must still track the redirect chain on Hop 2+.
		$url       = 'https://archives.example.test/unguarded-chain.zip';
		$unguarded = new AuthenticatedPreparedArchive( $url, self::REF, $this->authorizer( 'Bearer unguarded-canary' ) );
		$scrub     = $this->actions()[0]['callback'];
		$hooks     = new stdClass();
		$hop_one   = 'https://cdn.example.test/hop-1.zip';
		self::assertSame( array(), $this->dispatch_redirect( $scrub, $hop_one, array( 'Authorization' => 'Bearer unguarded-canary' ), $hooks, $url ) );
		$this->assert_redirect_refused( $scrub, 'http://downgrade.example.test/hop-2.zip', array( 'Cookie' => 'session=leaked' ), $hooks, $hop_one, self::REDIRECT_ERROR );
		$unguarded->cleanup();
		$this->assert_no_hooks();

		// Retry after a redirected attempt resets redirect_hooks and redirect_hops for the fresh HTTP call.
		$retry_url = 'https://archives.example.test/retry-redirect-chain.zip';
		$guarded   = new AuthenticatedPreparedArchive( $retry_url, self::REF, $this->authorizer( 'Bearer retry-canary' ), operation_guard: static fn (): bool => true );
		$retry     = $guarded->reserve_download_retry( static fn ( #[SensitiveParameter] array $args ): bool => true === ( $args['stream'] ?? false ) );
		self::assertNotNull( $retry );
		$guarded->authenticate_request( array( 'stream' => true ), $retry_url );
		$scrub_guarded = $this->actions()[0]['callback'];
		self::assertSame( array(), $this->dispatch_redirect( $scrub_guarded, 'https://cdn.example.test/attempt-1.zip', array( 'Authorization' => 'Bearer retry-canary' ), new stdClass(), $retry_url ) );

		$retry( $retry_url, self::REF );
		$guarded->authenticate_request( array( 'stream' => true ), $retry_url );
		self::assertSame( array(), $this->dispatch_redirect( $scrub_guarded, 'https://cdn.example.test/attempt-2.zip', array( 'Authorization' => 'Bearer retry-canary' ), new stdClass(), $retry_url ) );
		$guarded->cleanup();
		$this->assert_no_hooks();
	}

	public function test_private_token_is_accepted_on_hop_one_stripped_on_redirect_and_mutually_exclusive_with_authorization(): void {
		$url     = 'https://gitlab.example.test/api/v4/projects/42/repository/archive.zip';
		$archive = new AuthenticatedPreparedArchive( $url, self::REF, $this->authorizer( array( 'Private-Token' => 'private-token-hop1-canary' ) ) );

		$authenticated = ( $this->filters()[0]['callback'] )( array( 'headers' => array() ), $url );
		self::assertSame( array( 'Private-Token' => 'private-token-hop1-canary' ), $authenticated['headers'] );
		$redirect_headers = array(
			'Private-Token' => 'private-token-hop1-canary',
			'Accept'        => 'application/zip',
		);
		self::assertSame(
			array( 'Accept' => 'application/zip' ),
			$this->dispatch_redirect( $this->actions()[0]['callback'], 'https://cdn.example.test/archive.zip', $redirect_headers, new stdClass(), $url )
		);
		$archive->cleanup();
		$this->assert_no_hooks();

		// Pre-existing Private-Token fails closed.
		$preexisting = new AuthenticatedPreparedArchive( $url, self::REF, $this->authorizer( array( 'Private-Token' => 'private-token-second-canary' ) ) );
		$this->assert_runtime_refusal(
			fn () => ( $this->filters()[0]['callback'] )( array( 'headers' => array( 'pRiVaTe-ToKeN' => 'foreign-canary' ) ), $url ),
			null,
			array( 'foreign-canary', 'private-token-second-canary' )
		);
		$preexisting->cleanup();
		$this->assert_no_hooks();

		// Supplying both Authorization and Private-Token is refused.
		$both = new AuthenticatedPreparedArchive(
			$url,
			self::REF,
			$this->authorizer(
				array(
					'Authorization' => 'Bearer auth-canary',
					'Private-Token' => 'private-token-both-canary',
				)
			)
		);
		$this->assert_runtime_refusal(
			fn () => ( $this->filters()[0]['callback'] )( array( 'headers' => array() ), $url ),
			self::AUTH_ERROR,
			array( 'canary' )
		);
		$both->cleanup();
		$this->assert_no_hooks();
	}

	/** @param list<string> $forbidden */
	private function assert_runtime_refusal( Closure $operation, ?string $expected_message = null, array $forbidden = array() ): void {
		try {
			$operation();
			self::fail( 'Expected RuntimeException was not thrown.' );
		} catch ( RuntimeException $exception ) {
			if ( null !== $expected_message ) {
				self::assertSame( $expected_message, $exception->getMessage() );
			}
			foreach ( $forbidden as $secret ) {
				self::assertStringNotContainsString( $secret, $exception->getMessage() );
			}
		}
	}

	private function assert_operation_refused( Closure $operation ): void {
		$this->assert_runtime_refusal( $operation, 'Provider archive operation is unavailable.' );
	}

	private function assert_duplicate_url_rejected( string $url ): void {
		$this->assert_runtime_refusal(
			static fn () => new AuthenticatedPreparedArchive( $url, self::REF ),
			'The provider archive URL is already prepared for this request.'
		);
	}

	/**
	 * @param array<string, mixed> $headers
	 * @return array<string, mixed>
	 */
	private function dispatch_redirect( callable $callback, #[SensitiveParameter] string $location, #[SensitiveParameter] array $headers, object $hooks, string $original_url ): array {
		$callback( $location, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $original_url ) );
		return $headers;
	}

	/** @param array<string, mixed> $headers */
	private function assert_redirect_refused( callable $callback, #[SensitiveParameter] string $location, #[SensitiveParameter] array $headers, object $hooks, string $original_url, string $expected_message ): void {
		$this->assert_runtime_refusal(
			static function () use ( $callback, $location, &$headers, $hooks, $original_url ): void {
				$target = $location;
				$callback( $target, $headers, null, array( 'hooks' => $hooks ), (object) array( 'url' => $original_url ) );
			},
			$expected_message
		);
		self::assertSame( array(), $headers );
	}

	private function private_archive( Closure $authorizer, string $suffix = '' ): AuthenticatedPreparedArchive {
		return new AuthenticatedPreparedArchive( 'https://archives.example.test/private' . $suffix . '.zip', self::REF, $authorizer );
	}

	/** @param string|array<string, mixed> $authorization */
	private function authorizer( #[SensitiveParameter] string|array $authorization ): Closure {
		$headers = is_string( $authorization ) ? array( 'Authorization' => $authorization ) : $authorization;

		return static function ( #[SensitiveParameter] array $arguments ) use ( $headers ): array {
			$existing             = is_array( $arguments['headers'] ?? null ) ? $arguments['headers'] : array();
			$arguments['headers'] = array_merge( $existing, $headers );
			return $arguments;
		};
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 * @phpstan-impure HTTP hooks consume authentication and recheck mutable authority.
	 */
	private function apply_filters( string $url, #[SensitiveParameter] array $arguments = array( 'headers' => array() ) ): array {
		$filters = $this->filters();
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

	private function assert_no_hooks(): void {
		self::assertSame( array(), $this->filters() );
		self::assertSame( array(), $this->actions() );
	}
}
