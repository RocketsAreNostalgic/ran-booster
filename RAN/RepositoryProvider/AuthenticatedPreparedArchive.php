<?php
/**
 * One-request provider archive authentication, operation guard, and redirect scrubbing lifecycle.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use Closure;
use RAN\RepositoryProvider\Support\BoundedHttpClient;
use RAN\RepositoryProvider\Support\OperationRefused;
use RuntimeException;
use Throwable;
use WeakReference;

/** Provider API one-request archive authentication and cleanup lifecycle. */
final class AuthenticatedPreparedArchive implements PreparedArchive {

	public const REDIRECT_HOOK      = 'requests-requests.before_redirect';
	private const MAX_REDIRECT_HOPS = 5;

	/** @var array<string, WeakReference<self>> */
	private static array $reserved_urls = array();

	private bool $operation_filter_registered      = false;
	private bool $authentication_filter_registered = false;
	private bool $redirect_scrubber_registered     = false;
	private bool $cleaned                          = false;
	private int $redirect_hops                     = 0;
	private ?Closure $authorizer;
	/** @var null|Closure(array<string,mixed>):bool */
	private ?Closure $download_stream = null;
	/** @var WeakReference<object>|null */
	private ?WeakReference $redirect_hooks = null;
	/** @var array<string, true> Lowercase header names injected or modified by the archive authorizer. */
	private array $injected_headers = array();

	/** Optional operation guard is independent of authentication; only literal true grants access. */
	public function __construct(
		private readonly string $url,
		private readonly string $resolved_ref,
		?Closure $authorizer = null,
		private readonly ?Closure $head_verifier = null,
		private readonly ?Closure $operation_guard = null
	) {
		if ( isset( self::$reserved_urls[ $url ] ) && null !== self::$reserved_urls[ $url ]->get() ) {
			throw new RuntimeException( 'The provider archive URL is already prepared for this request.' );
		}

		self::$reserved_urls[ $url ] = WeakReference::create( $this );
		$this->authorizer            = $authorizer;

		if ( null !== $operation_guard ) {
			add_filter( 'http_request_args', array( $this, 'guard_request' ), PHP_INT_MAX, 2 );
			$this->operation_filter_registered = true;
		}
		if ( null !== $authorizer ) {
			add_filter( 'http_request_args', array( $this, 'authenticate_request' ), 10, 2 );
			$this->authentication_filter_registered = true;
		}
		if ( null === $authorizer && null === $operation_guard ) {
			return;
		}
		add_action( self::REDIRECT_HOOK, array( $this, 'strip_authentication_from_redirect' ), 10, 5 );
		$this->redirect_scrubber_registered = true;
	}


	public function get_url(): string {
		$this->assert_operation_allowed();
		return $this->url;
	}


	public function get_resolved_ref(): string {
		$this->assert_operation_allowed();
		return $this->resolved_ref;
	}


	public function verify_current_head(): void {
		$this->assert_head_verification_allowed();
		if ( null !== $this->head_verifier ) {
			( $this->head_verifier )();
		}
		$this->assert_head_verification_allowed();
	}

	/**
	 * Reserve one fresh invocation of the provider authorizer for the admitted stream.
	 *
	 * @internal Branch download transport only.
	 * @param Closure(array<string,mixed>):bool $download_stream Matches this call and its admitted stream configuration.
	 * @return null|Closure(string,string):void
	 */
	public function reserve_download_retry( Closure $download_stream ): ?Closure {
		$authorizer = $this->authorizer;
		if ( null === $authorizer || null !== $this->download_stream ) {
			return null;
		}
		$this->download_stream = $download_stream;
		return function ( string $url, string $revision ) use ( &$authorizer ): void {
			$retry      = $authorizer;
			$authorizer = null;
			if ( null === $retry || $this->cleaned || $this->authentication_filter_registered || $url !== $this->url || $revision !== $this->resolved_ref ) {
				throw new RuntimeException( 'Provider archive retry is unavailable.' );
			}
			$this->assert_operation_allowed();
			$this->authorizer       = $retry;
			$this->redirect_hops    = 0;
			$this->redirect_hooks   = null;
			$this->injected_headers = array();
			add_filter( 'http_request_args', array( $this, 'authenticate_request' ), 10, 2 );
			$this->authentication_filter_registered = true;
		};
	}

	/**
	 * @param array<string, mixed> $arguments WordPress HTTP request arguments.
	 * @return array<string, mixed>
	 */

	public function authenticate_request( #[\SensitiveParameter] array $arguments, mixed $url ): array {
		if ( $url !== $this->url || ( null !== $this->download_stream && ! ( $this->download_stream )( $arguments ) ) ) {
			return $arguments;
		}

		$this->assert_operation_allowed();
		$authorizer = $this->authorizer;
		$this->consume_authentication_filter();

		if ( null === $authorizer ) {
			throw new RuntimeException( 'Provider archive authentication is no longer available.' );
		}

		$headers = $arguments['headers'] ?? array();
		if ( ! is_array( $headers ) || $this->has_authorization( $headers ) ) {
			throw new RuntimeException( 'Provider archive authentication could not be applied safely.' );
		}
		$before = array();
		foreach ( $headers as $name => $value ) {
			$before[ strtolower( (string) $name ) ] = $value;
		}
		$arguments['headers'] = $headers;

		try {
			$authenticated = $authorizer( $arguments );
		} catch ( Throwable ) {
			throw new RuntimeException( 'Provider archive authentication could not be applied safely.' );
		}

		if ( ! is_array( $authenticated ) ) {
			throw new RuntimeException( 'Provider archive authentication could not be applied safely.' );
		}
		$authenticated_arguments = array();
		foreach ( $authenticated as $key => $value ) {
			if ( ! is_string( $key ) ) {
				throw new RuntimeException( 'Provider archive authentication could not be applied safely.' );
			}
			$authenticated_arguments[ $key ] = $value;
		}

		$authenticated_headers = $authenticated_arguments['headers'] ?? null;
		if ( ! is_array( $authenticated_headers ) || ! $this->has_valid_authorization( $authenticated_headers ) ) {
			throw new RuntimeException( 'Provider archive authentication could not be applied safely.' );
		}
		foreach ( $authenticated_headers as $name => $value ) {
			$lower = strtolower( (string) $name );
			if ( ! array_key_exists( $lower, $before ) || $before[ $lower ] !== $value ) {
				$this->injected_headers[ $lower ] = true;
			}
		}

		$this->assert_operation_allowed();
		return $authenticated_arguments;
	}

	/**
	 * @param mixed                $location Redirect target, passed by reference by Requests.
	 * @param array<string, mixed> $headers  Headers Requests would reuse for the redirect.
	 */

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceBeforeLastUsed -- Requests before_redirect fixes all five positional arguments; retain the reference location and data/options slots before the original request.
	public function strip_authentication_from_redirect( #[\SensitiveParameter] mixed &$location, #[\SensitiveParameter] array &$headers, mixed $data, mixed $options, mixed $original ): void {
		$hooks       = is_array( $options ) ? ( $options['hooks'] ?? null ) : null;
		$owned_chain = is_object( $hooks ) && $hooks === $this->redirect_hooks?->get();
		if ( ! is_object( $original ) || ! isset( $original->url ) || ( $original->url !== $this->url && ! $owned_chain ) ) {
			return;
		}
		if ( null !== $this->operation_guard ) {
			// WordPress creates one Requests hook object per HTTP call; recursive redirects retain it.
			if ( ! is_object( $hooks ) || ( null !== $this->redirect_hooks?->get() && ! $owned_chain ) ) {
				throw new OperationRefused( 'Provider archive operation is unavailable.' );
			}
		}
		if ( is_object( $hooks ) && null === $this->redirect_hooks?->get() ) {
			$this->redirect_hooks = WeakReference::create( $hooks );
		}

		foreach ( array_keys( $headers ) as $name ) {
			$lower = strtolower( (string) $name );
			if ( in_array( $lower, array( 'authorization', 'proxy-authorization', 'private-token', 'cookie' ), true ) || isset( $this->injected_headers[ $lower ] ) ) {
				unset( $headers[ $name ] );
			}
		}
		$this->assert_operation_allowed();
		if ( $this->redirect_hops >= self::MAX_REDIRECT_HOPS ) {
			throw new RuntimeException( 'Provider archive redirect limit exceeded.' );
		}
		if ( ! self::is_safe_redirect_location( $location ) ) {
			throw new RuntimeException( 'Provider archive redirect target is invalid.' );
		}
		++$this->redirect_hops;
	}

	/** @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 */
	public function guard_request( #[\SensitiveParameter] array $arguments, mixed $url ): array {
		if ( is_string( $url ) && $url === $this->url ) {
			$this->assert_operation_allowed();
		}
		return $arguments;
	}

	private function assert_operation_allowed(): void {
		if ( null !== $this->operation_guard ) {
			if ( $this->cleaned ) {
				throw new OperationRefused( 'Provider archive operation is unavailable.' );
			}
			$this->assert_head_verification_allowed();
		}
	}

	/** Current-head authority outlives cleanup of one-request archive resources. */
	private function assert_head_verification_allowed(): void {
		if ( null === $this->operation_guard ) {
			return;
		}
		try {
			$allowed = true === ( $this->operation_guard )();
		} catch ( Throwable ) {
			$allowed = false;
		}
		if ( ! $allowed ) {
			throw new OperationRefused( 'Provider archive operation is unavailable.' );
		}
	}

	public function cleanup(): void {
		if ( $this->cleaned ) {
			return;
		}

		if ( $this->operation_filter_registered ) {
			remove_filter( 'http_request_args', array( $this, 'guard_request' ), PHP_INT_MAX );
		}
		$this->operation_filter_registered = false;
		if ( $this->authentication_filter_registered ) {
			remove_filter( 'http_request_args', array( $this, 'authenticate_request' ), 10 );
		}
		if ( $this->redirect_scrubber_registered ) {
			remove_action( self::REDIRECT_HOOK, array( $this, 'strip_authentication_from_redirect' ), 10 );
		}

		$this->authentication_filter_registered = false;
		$this->redirect_scrubber_registered     = false;
		$this->authorizer                       = null;
		$this->cleaned                          = true;
		$this->redirect_hops                    = 0;
		$this->redirect_hooks                   = null;
		$this->download_stream                  = null;
		$this->injected_headers                 = array();
		if ( ( self::$reserved_urls[ $this->url ] ?? null )?->get() === $this ) {
			unset( self::$reserved_urls[ $this->url ] );
		}
	}

	private function __clone(): void {
	}

	/** @param array<array-key, mixed> $headers */
	private function has_authorization( #[\SensitiveParameter] array $headers ): bool {
		foreach ( array_keys( $headers ) as $name ) {
			if ( in_array( strtolower( (string) $name ), array( 'authorization', 'private-token' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	private function has_valid_authorization( #[\SensitiveParameter] mixed $headers ): bool {
		if ( ! is_array( $headers ) ) {
			return false;
		}

		$authorization = array_filter(
			$headers,
			static fn ( mixed $name ): bool => in_array( strtolower( (string) $name ), array( 'authorization', 'private-token' ), true ),
			ARRAY_FILTER_USE_KEY
		);
		$value         = array_values( $authorization )[0] ?? null;

		return 1 === count( $authorization ) && is_string( $value ) && '' !== trim( $value );
	}

	private static function is_safe_redirect_location( #[\SensitiveParameter] mixed $location ): bool {
		if ( ! is_string( $location ) || null === BoundedHttpClient::extract_https_origin( $location ) ) {
			return false;
		}

		return ! function_exists( 'wp_http_validate_url' ) || false !== wp_http_validate_url( $location );
	}

	private function consume_authentication_filter(): void {
		if ( $this->authentication_filter_registered ) {
			remove_filter( 'http_request_args', array( $this, 'authenticate_request' ), 10 );
		}

		$this->authentication_filter_registered = false;
		$this->authorizer                       = null;
	}
}
