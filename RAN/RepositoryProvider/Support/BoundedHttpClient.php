<?php
/**
 * Bounded, origin-allowlisted HTTPS client and ProviderFailure classifier for repository providers.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Support;

use ArrayAccess;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use Throwable;

/**
 * Enforces HTTPS origin allowlisting, zero redirects, response-size ceilings, and closed ProviderFailure mapping.
 *
 * Never echoes raw remote response bodies, URLs, or WP_Error messages into thrown exceptions.
 */
final readonly class BoundedHttpClient {

	private const HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';
	private const MAX_RETRY_AFTER  = 86400;

	/** @var list<int> */
	private const REDIRECT_STATUSES = array( 301, 302, 303, 307, 308 );

	/** @var list<string> */
	private array $allowed_origins;

	/** @var Closure(string, string, array<string, mixed>): mixed */
	private Closure $transport;

	/** @var (Closure(): bool)|null */
	private ?Closure $operation_allowed;

	/**
	 * @param list<string>                                                 $allowed_origins    Canonical HTTPS origins (`https://host[:port]`).
	 * @param int                                                          $max_response_bytes Default maximum accepted response body size in bytes.
	 * @param float                                                        $default_timeout    Default per-request timeout in seconds.
	 * @param array<string, string>                                        $default_headers    Default non-secret headers merged into each request.
	 * @param (callable(string, string, array<string, mixed>): mixed)|null $transport          Optional HTTP transport override (defaults to `wp_remote_request()`).
	 * @param (callable(): bool)|null                                      $operation_allowed  Optional fresh host authorization check run before and after transport.
	 * @throws InvalidArgumentException When origins, size limit, timeout, or default headers are invalid.
	 */
	public function __construct(
		array $allowed_origins,
		private int $max_response_bytes = 262144,
		private float $default_timeout = 15.0,
		private array $default_headers = array(),
		?callable $transport = null,
		?callable $operation_allowed = null
	) {
		$normalized_origins = self::normalize_allowed_origins( $allowed_origins );
		if ( $max_response_bytes < 1 || ! is_finite( $default_timeout ) || $default_timeout <= 0.0 ) {
			throw new InvalidArgumentException( 'Bounded HTTP client configuration is invalid.' );
		}
		self::validate_headers( $default_headers, 'Default HTTP headers must be control-character-free strings.' );

		$this->allowed_origins   = $normalized_origins;
		$this->operation_allowed = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
		$this->transport         = null !== $transport
			? Closure::fromCallable( $transport )
			: static function ( string $method, string $url, #[\SensitiveParameter] array $arguments ): mixed {
				$arguments['method'] = $method;
				return wp_remote_request( $url, $arguments );
			};
	}

	/**
	 * Return a copy of this client pinned to a different non-empty HTTPS origin allowlist.
	 *
	 * @param list<string> $allowed_origins Canonical HTTPS origins (`https://host[:port]`).
	 * @throws InvalidArgumentException When any origin is missing or invalid.
	 */
	public function with_allowed_origins( array $allowed_origins ): self {
		return new self(
			$allowed_origins,
			$this->max_response_bytes,
			$this->default_timeout,
			$this->default_headers,
			$this->transport,
			$this->operation_allowed
		);
	}

	/** Extract the canonical HTTPS origin (`https://host[:port]`) from an HTTPS URL (including subpath base URLs), or null. */
	public static function extract_https_origin( #[\SensitiveParameter] string $url ): ?string {
		return self::parse_https_origin( $url, true );
	}

	/** Report whether an HTTPS URL belongs to this client's configured origin allowlist. */
	public function is_allowed_url( string $url ): bool {
		$origin = self::parse_https_origin( $url, true );

		return null !== $origin && in_array( $origin, $this->allowed_origins, true );
	}

	/**
	 * Send one non-redirecting, size-bounded HTTPS request and return its status, body, and raw response array.
	 *
	 * @param array<string, string> $headers
	 * @return array{status: int, body: string, response: array<string, mixed>}
	 * @throws InvalidArgumentException When the method, URL origin, headers, timeout, or size limit is invalid.
	 * @throws ProviderRequestFailed    When transport fails or the response body exceeds the byte ceiling.
	 * @throws OperationRefused         When the operation guard refuses execution.
	 */
	public function request( string $method, string $url, #[\SensitiveParameter] array $headers = array(), #[\SensitiveParameter] ?string $body = null, ?float $timeout = null, ?int $max_response_bytes = null ): array {
		$method            = strtoupper( trim( $method ) );
		$effective_timeout = $timeout ?? $this->default_timeout;
		$effective_limit   = $max_response_bytes ?? $this->max_response_bytes;
		if ( 1 !== preg_match( '/\A[A-Z]+\z/D', $method ) || ! $this->is_allowed_url( $url ) || ! is_finite( $effective_timeout ) || $effective_timeout <= 0.0 || $effective_limit < 1 ) {
			throw new InvalidArgumentException( 'HTTP request arguments or origin are invalid.' );
		}
		self::validate_headers( $headers, 'HTTP request headers must be control-character-free strings.' );

		$arguments = array(
			'method'              => $method,
			'timeout'             => $effective_timeout,
			'redirection'         => 0,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => $effective_limit + 1,
			'headers'             => self::merge_headers( $this->default_headers, $headers ),
		);
		if ( null !== $body ) {
			$arguments['body'] = $body;
		}

		$this->assert_operation_allowed();
		$response = ( $this->transport )( $method, $url, $arguments );
		$this->assert_operation_allowed();

		if ( function_exists( 'is_wp_error' ) ? is_wp_error( $response ) : $response instanceof \WP_Error ) {
			self::fail_request( self::classify_wp_error( $response ) );
		}
		if ( ! is_array( $response ) ) {
			self::fail_request( new ProviderFailure( 'transport_other' ) );
		}
		$normalized_response = array();
		foreach ( $response as $key => $value ) {
			if ( ! is_string( $key ) ) {
				self::fail_request( new ProviderFailure( 'transport_other' ) );
			}
			$normalized_response[ $key ] = $value;
		}

		$response_body = function_exists( 'wp_remote_retrieve_body' )
			? (string) wp_remote_retrieve_body( $normalized_response )
			: ( is_string( $normalized_response['body'] ?? null ) ? $normalized_response['body'] : '' );
		if ( strlen( $response_body ) > $effective_limit ) {
			self::fail_request( new ProviderFailure( 'response_too_large' ) );
		}

		$status = function_exists( 'wp_remote_retrieve_response_code' )
			? (int) wp_remote_retrieve_response_code( $normalized_response )
			: ( is_array( $normalized_response['response'] ?? null ) && is_numeric( $normalized_response['response']['code'] ?? null ) ? (int) $normalized_response['response']['code'] : 0 );

		return array(
			'status'   => $status,
			'body'     => $response_body,
			'response' => $normalized_response,
		);
	}

	/**
	 * Send one bounded HTTPS request, fail on non-2xx HTTP status, and decode JSON with JSON_BIGINT_AS_STRING.
	 *
	 * @param array<string, string> $headers
	 * @return array{status: int, data: array<array-key, mixed>, response: array<string, mixed>, body: string}
	 * @throws InvalidArgumentException When the request arguments are invalid.
	 * @throws ProviderRequestFailed    When transport, HTTP status, size bounds, or JSON shape fails.
	 * @throws OperationRefused         When the operation guard refuses execution.
	 */
	public function request_json( string $method, string $url, #[\SensitiveParameter] array $headers = array(), #[\SensitiveParameter] ?string $body = null, ?float $timeout = null, ?int $max_response_bytes = null, string $not_found_reason = 'repository_not_found_or_no_access', bool $expect_list = false, string $gone_reason = 'ref_not_found' ): array {
		$result  = $this->request( $method, $url, $headers, $body, $timeout, $max_response_bytes );
		$failure = self::classify_http_failure( $result['status'], $result['response'], $not_found_reason, null, $gone_reason );
		if ( null !== $failure ) {
			self::fail_request( $failure );
		}

		return array(
			'status'   => $result['status'],
			'data'     => self::decode_json_body( $result['body'], $expect_list ),
			'response' => $result['response'],
			'body'     => $result['body'],
		);
	}

	/**
	 * Send one conditional HTTPS request that treats HTTP 304 Not Modified as a non-throwing cache hit and decodes 2xx JSON otherwise.
	 *
	 * @param array<string, string> $headers
	 * @return array{status: int, not_modified: bool, data: array<array-key, mixed>|null, response: array<string, mixed>, body: string}
	 * @throws InvalidArgumentException When the request arguments are invalid.
	 * @throws ProviderRequestFailed    When transport, HTTP status (other than 2xx/304), size bounds, or JSON shape fails.
	 * @throws OperationRefused         When the operation guard refuses execution.
	 */
	public function request_conditional_json( string $method, string $url, #[\SensitiveParameter] array $headers = array(), ?float $timeout = null, ?int $max_response_bytes = null, string $not_found_reason = 'repository_not_found_or_no_access', bool $expect_list = false, string $gone_reason = 'ref_not_found' ): array {
		$result = $this->request( $method, $url, $headers, null, $timeout, $max_response_bytes );
		if ( 304 === $result['status'] ) {
			return array(
				'status'       => 304,
				'not_modified' => true,
				'data'         => null,
				'response'     => $result['response'],
				'body'         => '',
			);
		}
		$failure = self::classify_http_failure( $result['status'], $result['response'], $not_found_reason, null, $gone_reason );
		if ( null !== $failure ) {
			self::fail_request( $failure );
		}

		return array(
			'status'       => $result['status'],
			'not_modified' => false,
			'data'         => self::decode_json_body( $result['body'], $expect_list ),
			'response'     => $result['response'],
			'body'         => $result['body'],
		);
	}

	/**
	 * Send one bounded HTTPS request expecting an empty or acknowledgement 200, 202, or 204 status without JSON decoding.
	 *
	 * @param array<string, string> $headers
	 * @return array{status: int, response: array<string, mixed>, body: string}
	 * @throws InvalidArgumentException When the request arguments are invalid.
	 * @throws ProviderRequestFailed    When transport, HTTP status (outside 200/202/204), or size bounds fail.
	 * @throws OperationRefused         When the operation guard refuses execution.
	 */
	public function request_no_content( string $method, string $url, #[\SensitiveParameter] array $headers = array(), #[\SensitiveParameter] ?string $body = null, ?float $timeout = null, ?int $max_response_bytes = null, string $not_found_reason = 'repository_not_found_or_no_access', string $gone_reason = 'ref_not_found' ): array {
		$result  = $this->request( $method, $url, $headers, $body, $timeout, $max_response_bytes );
		$failure = self::classify_http_failure( $result['status'], $result['response'], $not_found_reason, null, $gone_reason );
		if ( null !== $failure ) {
			self::fail_request( $failure );
		}
		if ( ! in_array( $result['status'], array( 200, 202, 204 ), true ) ) {
			self::fail_request( new ProviderFailure( 'response_invalid', $result['status'] ) );
		}

		return $result;
	}

	/**
	 * Extract the bounded HTTPS `rel="next"` URL from RFC 8288 `Link` response headers, or null when absent/invalid.
	 */
	public static function next_link_url( #[\SensitiveParameter] mixed $response, int $max_length = 2048 ): ?string {
		if ( $max_length < 1 ) {
			return null;
		}
		foreach ( self::response_header_values( $response, 'link' ) as $header ) {
			foreach ( self::split_link_header( $header, ',' ) as $entry ) {
				if ( 1 !== preg_match( '/\A\s*<([^>\s]+)>\s*(;.+)\z/s', $entry, $matches ) ) {
					continue;
				}
				if ( ! self::link_parameters_have_next_rel( $matches[2] ) ) {
					continue;
				}
				$url = trim( $matches[1] );
				if ( strlen( $url ) <= $max_length && null !== self::parse_https_origin( $url, true ) ) {
					return $url;
				}
			}
		}

		return null;
	}

	/**
	 * Extract the positive integer next-page cursor from an `X-Next-Page` response header, or null when absent/invalid.
	 */
	public static function next_page_number( #[\SensitiveParameter] mixed $response ): ?int {
		foreach ( self::split_comma_values( self::response_header_values( $response, 'x-next-page' ) ) as $value ) {
			$page = self::positive_int( $value, PHP_INT_MAX, false );
			if ( null !== $page ) {
				return $page;
			}
		}

		return null;
	}

	/** Classify a WordPress HTTP transport error into a closed ProviderFailure without echoing raw error text. */
	public static function classify_wp_error( #[\SensitiveParameter] mixed $error ): ProviderFailure {
		$source_code = null;
		$reason      = 'transport_other';
		if ( is_object( $error ) ) {
			$code = is_callable( array( $error, 'get_error_code' ) ) ? $error->get_error_code() : null;
			if ( is_string( $code ) ) {
				$source_code = 'wp_http.' . $code;
				$lower       = strtolower( $code );
				$reason      = match ( true ) {
					'http_request_not_executed' === $code => 'blocked_by_site',
					in_array( $lower, array( 'http_request_timed_out', 'http_timeout', 'curl_timeout', 'operation_timedout' ), true ) => 'http_timeout',
					in_array( $lower, array( 'http_dns_failed', 'dns_failed', 'couldnt_resolve_host' ), true ) => 'dns_failed',
					in_array( $lower, array( 'http_tls_failed', 'tls_failed', 'ssl_error', 'ssl_connect_error' ), true ) => 'tls_failed',
					default => 'transport_other',
				};
			}
			$message = 'transport_other' === $reason && is_callable( array( $error, 'get_error_message' ) ) ? $error->get_error_message() : null;
			if ( is_string( $message ) && '' !== trim( $message ) ) {
				$reason = match ( true ) {
					1 === preg_match( '/\bcurl\s+error\s+28\b|\btimed\s*out\b|\btimeout\b/i', $message ) => 'http_timeout',
					1 === preg_match( '/\bcurl\s+error\s+(?:5|6)\b|could\s+not\s+resolve|name\s+or\s+service\s+not\s+known|\bgetaddrinfo\b/i', $message ) => 'dns_failed',
					1 === preg_match( '/\bcurl\s+error\s+(?:35|51|53|54|58|59|60|66|77|80|83|90|91)\b|\bssl\s+certificate\b|\bssl:\s|\btls\b/i', $message ) => 'tls_failed',
					default => 'transport_other',
				};
			}
		}

		return new ProviderFailure( $reason, source_code: $source_code );
	}

	/** Classify an HTTP status and optional response headers into a ProviderFailure, or null for 2xx. */
	public static function classify_http_failure( int $status, #[\SensitiveParameter] mixed $response = null, string $not_found_reason = 'repository_not_found_or_no_access', ?int $now = null, string $gone_reason = 'ref_not_found' ): ?ProviderFailure {
		if ( $status >= 200 && $status < 300 ) {
			return null;
		}
		$rate_limit = self::rate_limit_reason( $response, $status );
		if ( null !== $rate_limit ) {
			return new ProviderFailure( $rate_limit, $status, self::rate_limit_retry_after( $response, $now ), self::rate_limit_reset_at( $response ) );
		}

		return match ( true ) {
			401 === $status => new ProviderFailure( 'credential_rejected', 401 ),
			402 === $status => new ProviderFailure( 'plan_feature_unavailable', 402 ),
			403 === $status => new ProviderFailure( 'permission_denied', 403 ),
			404 === $status => new ProviderFailure( $not_found_reason, 404 ),
			408 === $status => new ProviderFailure( 'http_timeout', 408 ),
			410 === $status => new ProviderFailure( $gone_reason, 410 ),
			413 === $status => new ProviderFailure( 'response_too_large', 413 ),
			in_array( $status, self::REDIRECT_STATUSES, true ) => new ProviderFailure( 'redirect_blocked', $status ),
			$status >= 400 && $status < 500 => new ProviderFailure( 'http_4xx_other', $status ),
			$status >= 500 && $status <= 599 => new ProviderFailure( 'http_5xx', $status ),
			default => new ProviderFailure( 'response_invalid' ),
		};
	}

	/** Parse Retry-After as whole seconds (1..86400) from an integer or RFC 9110 IMF-fixdate header. */
	private static function rate_limit_retry_after( #[\SensitiveParameter] mixed $response, ?int $now = null ): ?int {
		if ( ! is_array( $response ) ) {
			return null;
		}
		$resolved = null;
		foreach ( self::retry_after_values( $response ) as $value ) {
			$seconds = self::positive_int( $value, self::MAX_RETRY_AFTER, true );
			if ( null === $seconds ) {
				$retry_at = self::parse_http_date( $value );
				$delta    = null !== $retry_at ? $retry_at->getTimestamp() - ( $now ?? time() ) : 0;
				$seconds  = $delta >= 1 ? min( self::MAX_RETRY_AFTER, $delta ) : null;
			}
			if ( null !== $seconds && ( null === $resolved || $seconds > $resolved ) ) {
				$resolved = $seconds;
			}
		}

		return $resolved;
	}

	/** Parse X-RateLimit-Reset or unprefixed RateLimit-Reset as a positive Unix timestamp when present. */
	private static function rate_limit_reset_at( #[\SensitiveParameter] mixed $response ): ?int {
		if ( ! is_array( $response ) ) {
			return null;
		}
		$raw_values = array_merge(
			self::response_header_values( $response, 'x-ratelimit-reset' ),
			self::response_header_values( $response, 'ratelimit-reset' )
		);
		foreach ( self::split_comma_values( $raw_values ) as $value ) {
			$reset = self::positive_int( $value, PHP_INT_MAX, false );
			if ( null !== $reset ) {
				return $reset;
			}
		}

		return null;
	}

	/**
	 * Return all string values carried by a response header across Requests header dictionaries and arrays.
	 *
	 * @return list<string>
	 */
	private static function response_header_values( mixed $response, string $header ): array {
		if ( ! is_array( $response ) ) {
			return array();
		}
		$headers = $response['headers'] ?? null;
		if ( is_object( $headers ) && is_callable( array( $headers, 'getValues' ) ) ) {
			return self::header_value_list( $headers->getValues( $header ) ?? $headers->getValues( strtolower( $header ) ) );
		}
		if ( is_array( $headers ) ) {
			$needle = strtolower( $header );
			$values = array();
			foreach ( $headers as $name => $value ) {
				if ( is_string( $name ) && strtolower( $name ) === $needle ) {
					$values = array_merge( $values, self::header_value_list( $value ) );
				}
			}

			return $values;
		}
		if ( function_exists( 'wp_remote_retrieve_header' ) ) {
			return self::header_value_list( wp_remote_retrieve_header( $response, $header ) );
		}
		if ( $headers instanceof ArrayAccess ) {
			$lower = strtolower( $header );
			if ( $headers->offsetExists( $header ) || $headers->offsetExists( $lower ) ) {
				return self::header_value_list( $headers->offsetGet( $headers->offsetExists( $header ) ? $header : $lower ) );
			}
		}

		return array();
	}

	private function assert_operation_allowed(): void {
		if ( null === $this->operation_allowed ) {
			return;
		}
		try {
			$allowed = true === ( $this->operation_allowed )();
		} catch ( Throwable ) {
			$allowed = false;
		}
		if ( ! $allowed ) {
			throw new OperationRefused( 'The provider operation is unavailable.' );
		}
	}

	/**
	 * @param list<string> $allowed_origins
	 * @return list<string>
	 */
	private static function normalize_allowed_origins( array $allowed_origins ): array {
		$normalized_origins = array();
		foreach ( $allowed_origins as $origin ) {
			$normalized = self::parse_https_origin( $origin, false );
			if ( null === $normalized ) {
				throw new InvalidArgumentException( 'Allowed HTTP origins must be canonical HTTPS origins without paths or credentials.' );
			}
			$normalized_origins[ $normalized ] = true;
		}
		if ( array() === $normalized_origins ) {
			throw new InvalidArgumentException( 'Bounded HTTP client configuration is invalid.' );
		}

		return array_keys( $normalized_origins );
	}

	/** @param array<array-key, mixed> $headers */
	private static function validate_headers( #[\SensitiveParameter] array $headers, string $message ): void {
		$seen = array();
		foreach ( $headers as $name => $value ) {
			if ( ! is_string( $name ) || ! is_string( $value ) || '' === trim( $name ) || 1 === preg_match( '/[\x00-\x20\x7F:]/', $name ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal invalid-argument message; never rendered directly.
				throw new InvalidArgumentException( $message );
			}
			$lower = strtolower( $name );
			if ( isset( $seen[ $lower ] ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal invalid-argument message; never rendered directly.
				throw new InvalidArgumentException( $message );
			}
			$seen[ $lower ] = true;
		}
	}

	/**
	 * Merge default and per-request headers case-insensitively with per-request values taking precedence.
	 *
	 * @param array<string, string> $defaults
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	private static function merge_headers( array $defaults, #[\SensitiveParameter] array $overrides ): array {
		$merged  = array();
		$key_map = array();
		foreach ( $defaults as $name => $value ) {
			$lower             = strtolower( $name );
			$key_map[ $lower ] = $name;
			$merged[ $name ]   = $value;
		}
		foreach ( $overrides as $name => $value ) {
			$lower = strtolower( $name );
			if ( isset( $key_map[ $lower ] ) ) {
				unset( $merged[ $key_map[ $lower ] ] );
			}
			$key_map[ $lower ] = $name;
			$merged[ $name ]   = $value;
		}

		return $merged;
	}

	/** @return array<array-key, mixed> */
	private static function decode_json_body( string $body, bool $expect_list ): array {
		try {
			$decoded = json_decode( $body, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			self::fail_request( new ProviderFailure( 'response_invalid' ) );
		}
		if ( ! is_array( $decoded ) || ( $expect_list && ( ! array_is_list( $decoded ) || '[' !== substr( ltrim( $body ), 0, 1 ) ) ) ) {
			self::fail_request( new ProviderFailure( 'response_invalid' ) );
		}

		return $decoded;
	}

	private static function parse_https_origin( #[\SensitiveParameter] string $url, bool $allow_path_and_query ): ?string {
		if ( '' === $url || 1 === preg_match( '/[\x00-\x20\x7F\\\\]/', $url ) || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone Support SDK helper operates without requiring WordPress bootstrap.
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || ! isset( $parts['host'] ) || '' === $parts['host'] || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		if ( ! $allow_path_and_query && ( isset( $parts['query'] ) || ( '' !== ( $parts['path'] ?? '' ) && '/' !== $parts['path'] ) ) ) {
			return null;
		}
		$port = $parts['port'] ?? null;
		if ( null !== $port && ( $port < 1 || $port > 65535 ) ) {
			return null;
		}

		$host = strtolower( $parts['host'] );
		if ( ! self::is_valid_url_host( $host ) ) {
			return null;
		}

		return null === $port || 443 === $port ? 'https://' . $host : 'https://' . $host . ':' . $port;
	}

	private static function is_valid_url_host( string $host ): bool {
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			return false !== filter_var( substr( $host, 1, -1 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		}
		if ( str_contains( $host, ':' ) || false !== strpbrk( $host, '[]' ) ) {
			return false;
		}

		return false !== filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME )
			|| false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
	}

	/**
	 * Split an RFC 8288 Link header or parameter list on a top-level delimiter outside `<...>` and quoted strings.
	 *
	 * @return list<string>
	 */
	private static function split_link_header( string $value, string $delimiter ): array {
		$parts    = array();
		$buffer   = '';
		$in_angle = false;
		$in_quote = false;
		$escaped  = false;
		$length   = strlen( $value );
		for ( $i = 0; $i < $length; ++$i ) {
			$char = $value[ $i ];
			if ( $in_quote ) {
				$buffer .= $char;
				if ( $escaped ) {
					$escaped = false;
				} elseif ( '\\' === $char ) {
					$escaped = true;
				} elseif ( '"' === $char ) {
					$in_quote = false;
				}
				continue;
			}
			if ( $in_angle ) {
				$buffer .= $char;
				if ( '>' === $char ) {
					$in_angle = false;
				}
				continue;
			}
			if ( '<' === $char ) {
				$in_angle = true;
				$buffer  .= $char;
				continue;
			}
			if ( '"' === $char ) {
				$in_quote = true;
				$buffer  .= $char;
				continue;
			}
			if ( $delimiter === $char ) {
				$parts[] = $buffer;
				$buffer  = '';
				continue;
			}
			$buffer .= $char;
		}
		$parts[] = $buffer;

		return $parts;
	}

	private static function link_parameters_have_next_rel( string $parameters ): bool {
		foreach ( self::split_link_header( ltrim( $parameters, " \t;" ), ';' ) as $parameter ) {
			if ( 1 !== preg_match( '/\A\s*rel\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;\s"]+))\s*\z/i', $parameter, $rel_matches ) ) {
				continue;
			}
			$raw_rel = '' !== $rel_matches[1]
				? (string) preg_replace( '/\\\\(.)/', '$1', $rel_matches[1] )
				: ( $rel_matches[2] ?? '' );
			$tokens  = preg_split( '/\s+/', strtolower( trim( $raw_rel ) ) );

			// RFC 8288 §3.3: only the first rel parameter on a link-value is significant.
			return is_array( $tokens ) && in_array( 'next', $tokens, true );
		}

		return false;
	}

	/** @return 'rate_limited'|'rate_limited_secondary'|null */
	private static function rate_limit_reason( mixed $response, int $status ): ?string {
		if ( 429 !== $status && 403 !== $status ) {
			return null;
		}
		$has_zero      = false;
		$has_positive  = false;
		$raw_remaining = array_merge(
			self::response_header_values( $response, 'x-ratelimit-remaining' ),
			self::response_header_values( $response, 'ratelimit-remaining' )
		);
		foreach ( self::split_comma_values( $raw_remaining ) as $remaining ) {
			$has_zero     = $has_zero || '0' === $remaining;
			$has_positive = $has_positive || 1 === preg_match( '/\A[1-9][0-9]*\z/', $remaining );
		}
		$has_retry = false;
		foreach ( self::retry_after_values( $response ) as $value ) {
			if ( 1 === preg_match( '/\A\d+\z/', $value ) || null !== self::parse_http_date( $value ) ) {
				$has_retry = true;
				break;
			}
		}

		if ( 403 === $status ) {
			return $has_zero ? 'rate_limited' : ( $has_retry ? 'rate_limited_secondary' : null );
		}

		return ! $has_zero && $has_positive && $has_retry ? 'rate_limited_secondary' : 'rate_limited';
	}

	/** @return list<string> */
	private static function retry_after_values( mixed $response ): array {
		$values = array();
		foreach ( self::response_header_values( $response, 'retry-after' ) as $raw ) {
			$trimmed = trim( $raw );
			if ( '' === $trimmed ) {
				continue;
			}
			$parts = ! str_contains( $trimmed, ',' ) || null !== self::parse_http_date( $trimmed )
				? array( $trimmed )
				: preg_split( '/,(?!\s*\d{2}\s+[A-Za-z]{3}\s+\d{4}\s+\d{2}:\d{2}:\d{2}\s+GMT)/', $trimmed );
			foreach ( is_array( $parts ) ? $parts : array( $trimmed ) as $part ) {
				if ( '' !== trim( $part ) ) {
					$values[] = trim( $part );
				}
			}
		}

		return $values;
	}

	/**
	 * @param list<string> $raw_values
	 * @return list<string>
	 */
	private static function split_comma_values( array $raw_values ): array {
		$values = array();
		foreach ( $raw_values as $raw ) {
			foreach ( explode( ',', $raw ) as $part ) {
				if ( '' !== trim( $part ) ) {
					$values[] = trim( $part );
				}
			}
		}

		return $values;
	}

	private static function parse_http_date( string $value ): ?DateTimeImmutable {
		$trimmed  = trim( $value );
		$retry_at = DateTimeImmutable::createFromFormat( '!' . self::HTTP_DATE_FORMAT, $trimmed, new DateTimeZone( 'GMT' ) );

		return false !== $retry_at && $retry_at->format( self::HTTP_DATE_FORMAT ) === $trimmed ? $retry_at : null;
	}

	private static function positive_int( string $value, int $maximum, bool $clamp ): ?int {
		$trimmed = trim( $value );
		if ( 1 !== preg_match( '/\A[0-9]+\z/', $trimmed ) ) {
			return null;
		}
		$normalized = ltrim( $trimmed, '0' );
		if ( '' === $normalized ) {
			return null;
		}
		$number = filter_var(
			$normalized,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => $maximum,
				),
			)
		);

		return false !== $number ? $number : ( $clamp ? $maximum : null );
	}

	/** @return list<string> */
	private static function header_value_list( mixed $value ): array {
		if ( is_string( $value ) ) {
			return array( $value );
		}

		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	private static function fail_request( ProviderFailure $failure ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed closed ProviderFailure carrier; never rendered directly.
		throw new ProviderRequestFailed( $failure );
	}
}
