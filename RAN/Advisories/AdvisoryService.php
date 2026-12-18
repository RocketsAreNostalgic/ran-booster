<?php
/**
 * Admission-gated, credential-free security advisory fetcher, cache, and local filter.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Advisories;

use Closure;
use RAN\Logging\BoosterLogger;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\AtomicStorage;
use RAN\WordPress\CoreSelfUpdatePolicy;

/**
 * Coordinates signed security advisory admission, credential-free HTTPS fetching across redirects,
 * local non-autoloaded caching with monotonic anti-rollback, quiet expiry degradation, and local
 * version filtering.
 *
 * @phpstan-import-type VerifiedAdvisory from AdvisoryVerifier
 * @phpstan-import-type VerifiedPayload from AdvisoryVerifier
 */
final class AdvisoryService {

	public const string OPTION_NAME   = 'ran_booster_advisories_state';
	public const string CONSTANT_NAME = 'RAN_BOOSTER_ADVISORIES';
	public const string FEED_URL      = 'https://github.com/RocketsAreNostalgic/ran-booster-advisories/releases/latest/download/advisories.json';

	public const int MIN_CACHE_TTL_SECONDS   = 43200;
	public const int MAX_CACHE_TTL_SECONDS   = 86400;
	public const int FAILURE_BACKOFF_SECONDS = 21600;

	private const int STATE_SCHEMA_VERSION   = 1;
	private const int MAX_REDIRECTS          = 3;
	private const float HTTP_TIMEOUT_SECONDS = 5.0;

	/** @var list<int> */
	private const array REDIRECT_STATUSES = array( 301, 302, 303, 307, 308 );

	/** @var list<string> */
	private const array ALLOWED_HOSTS = array(
		'github.com',
		'objects.githubusercontent.com',
		'release-assets.githubusercontent.com',
	);

	/** @var Closure(string, array<string, mixed>): mixed */
	private readonly Closure $transport;

	/** @var Closure(): int */
	private readonly Closure $clock;

	/** @var Closure(bool): CoreSelfUpdatePolicy */
	private readonly Closure $policy_resolver;

	/** @var Closure(): int */
	private readonly Closure $ttl_jitter;

	private readonly GeneralPreferenceStore $preferences;
	private readonly AdvisoryVerifier $verifier;

	/**
	 * @param (callable(string, array<string, mixed>): mixed)|null $transport       Optional HTTP transport override (defaults to `wp_remote_get()`).
	 * @param (callable(): int)|null                               $clock           Optional Unix timestamp supplier (defaults to `time()`).
	 * @param (callable(bool): CoreSelfUpdatePolicy)|null          $policy_resolver Optional Core self-update policy resolver.
	 * @param (callable(): int)|null                               $ttl_jitter      Optional jitter supplier in `[0, 43200]` seconds.
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly string $booster_version,
		?GeneralPreferenceStore $preferences = null,
		?AdvisoryVerifier $verifier = null,
		?callable $transport = null,
		?callable $clock = null,
		?callable $policy_resolver = null,
		private readonly ?string $php_version = null,
		private readonly ?string $wp_version = null,
		?callable $ttl_jitter = null
	) {
		$this->preferences     = $preferences ?? new GeneralPreferenceStore();
		$this->verifier        = $verifier ?? new AdvisoryVerifier();
		$this->transport       = null !== $transport
			? Closure::fromCallable( $transport )
			: static function ( #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $args ): mixed {
				return function_exists( 'wp_remote_get' ) ? wp_remote_get( $url, $args ) : null;
			};
		$this->clock           = null !== $clock
			? Closure::fromCallable( $clock )
			: static fn (): int => time();
		$this->policy_resolver = null !== $policy_resolver
			? Closure::fromCallable( $policy_resolver )
			: fn ( bool $fresh ): CoreSelfUpdatePolicy => CoreSelfUpdatePolicy::detect( $this->plugin_file, $this->booster_version, $fresh );
		$this->ttl_jitter      = null !== $ttl_jitter
			? Closure::fromCallable( $ttl_jitter )
			: static fn (): int => random_int( 0, self::MAX_CACHE_TTL_SECONDS - self::MIN_CACHE_TTL_SECONDS );
	}

	/**
	 * Report whether advisory checks are admitted for this site.
	 *
	 * `RAN_BOOSTER_ADVISORIES` overrides and locks the setting (`true` forces on, `false` or any
	 * non-boolean fails closed). Otherwise, the Settings preference must be enabled AND Core
	 * self-update discovery must be admitted.
	 */
	public function is_enabled( bool $fresh_preferences = false ): bool {
		if ( defined( self::CONSTANT_NAME ) ) {
			return true === constant( self::CONSTANT_NAME );
		}

		try {
			if ( ! $this->preferences->security_advisories( $fresh_preferences ) ) {
				return false;
			}

			return ( $this->policy_resolver )( $fresh_preferences )->allows_native_discovery();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Read-only local lookup of currently active, unexpired, target-matched advisories for a surface.
	 *
	 * Never performs network requests, cron calls, or database writes. Degrades silently to an empty
	 * list when disabled, uncached, malformed, rolled back, or expired.
	 *
	 * @param 'booster_wide'|'overview'|'dashboard_widget' $surface
	 * @return list<VerifiedAdvisory>
	 */
	public function active_advisories( string $surface ): array {
		if ( ! in_array( $surface, array( 'booster_wide', 'overview', 'dashboard_widget' ), true ) || ! $this->is_enabled() ) {
			return array();
		}

		$state = $this->read_state();
		if ( null === $state['document'] ) {
			return array();
		}

		$now        = ( $this->clock )();
		$normalized = AdvisoryVerifier::normalize_payload( $state['document'] );
		if ( ! $normalized['valid'] ) {
			return array();
		}

		$payload = $normalized['payload'];
		if ( $payload['issued_at_ts'] > $now + AdvisoryVerifier::MAX_FUTURE_ISSUED_SKEW_SECONDS
			|| $now > $payload['expires_at_ts']
			|| $payload['sequence'] < $state['min_sequence']
		) {
			return array();
		}

		return AdvisoryVerifier::filter_advisories(
			$payload['advisories'],
			$surface,
			$this->booster_version,
			$this->current_php_version(),
			$this->current_wp_version()
		);
	}

	/**
	 * Refresh the local signed advisory cache when admitted and the 12-24h cache window has elapsed.
	 *
	 * Degrades silently on any transport, host-blocking, signature, expiry, or rollback failure,
	 * preserving the monotonic `min_sequence` anti-rollback floor and logging at most a closed code.
	 */
	public function refresh_if_due( bool $force = false ): string {
		if ( ! $this->is_enabled( true ) ) {
			return 'disabled';
		}

		$now   = ( $this->clock )();
		$state = $this->read_state( true );
		if ( ! $force && $now < $state['next_fetch_at'] ) {
			return 'cached';
		}

		$fetched = $this->fetch_document();
		if ( ! $fetched['ok'] ) {
			$this->record_quiet_failure( $state, $now, $fetched['code'] );
			return $fetched['code'];
		}

		$verified = $this->verifier->verify( $fetched['body'], $now, $state['min_sequence'] );
		if ( ! $verified['valid'] ) {
			$this->record_quiet_failure( $state, $now, $verified['code'] );
			return $verified['code'];
		}

		$payload      = $verified['payload'];
		$latest_state = $this->read_state( true );
		$floor        = max( $state['min_sequence'], $latest_state['min_sequence'] );
		if ( $payload['sequence'] < $floor ) {
			$this->record_quiet_failure( $latest_state, $now, 'sequence_rollback' );
			return 'sequence_rollback';
		}

		$jitter = max( 0, min( self::MAX_CACHE_TTL_SECONDS - self::MIN_CACHE_TTL_SECONDS, ( $this->ttl_jitter )() ) );
		$ttl    = self::MIN_CACHE_TTL_SECONDS + $jitter;

		$this->write_state(
			array(
				'schema_version' => self::STATE_SCHEMA_VERSION,
				'min_sequence'   => max( $floor, $payload['sequence'] ),
				'fetched_at'     => $now,
				'next_fetch_at'  => $now + $ttl,
				'document'       => array(
					'sequence'   => $payload['sequence'],
					'issued_at'  => $payload['issued_at'],
					'expires_at' => $payload['expires_at'],
					'advisories' => $payload['advisories'],
				),
			)
		);

		return 'updated';
	}

	/**
	 * Check whether WordPress's `WP_HTTP_BLOCK_EXTERNAL` / `WP_ACCESSIBLE_HOSTS` policy blocks a host.
	 */
	public static function is_host_blocked_by_wp_http( string $host ): bool {
		if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! (bool) constant( 'WP_HTTP_BLOCK_EXTERNAL' ) ) {
			return false;
		}
		if ( ! defined( 'WP_ACCESSIBLE_HOSTS' ) ) {
			return true;
		}
		$accessible = constant( 'WP_ACCESSIBLE_HOSTS' );
		if ( ! is_string( $accessible ) || '' === trim( $accessible ) ) {
			return true;
		}

		$needle = strtolower( trim( $host ) );
		foreach ( explode( ',', $accessible ) as $entry ) {
			$pattern = strtolower( trim( $entry ) );
			if ( '' === $pattern ) {
				continue;
			}
			if ( $pattern === $needle ) {
				return false;
			}
			if ( str_starts_with( $pattern, '*.' ) && strlen( $pattern ) > 2 ) {
				$base_domain = substr( $pattern, 2 );
				if ( $needle === $base_domain || str_ends_with( $needle, '.' . $base_domain ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Fetch `FEED_URL` with manual redirect handling, strict host allowlisting, and zero credential/identity leakage.
	 *
	 * @return array{ok: true, body: string}|array{ok: false, code: string}
	 */
	private function fetch_document(): array {
		$current_url = self::FEED_URL;
		$user_agent  = $this->user_agent();

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop ) {
			$host = self::allowed_https_host( $current_url, 0 === $hop );
			if ( null === $host ) {
				return array(
					'ok'   => false,
					'code' => 0 === $hop ? 'invalid_feed_url' : 'redirect_blocked',
				);
			}
			if ( self::is_host_blocked_by_wp_http( $host ) ) {
				return array(
					'ok'   => false,
					'code' => 'blocked_by_site',
				);
			}

			$args     = $this->request_args( $user_agent );
			$response = $this->dispatch_sanitized_request( $current_url, $args );

			if ( ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) || $response instanceof \WP_Error ) {
				$context = BoosterLogger::wp_http_error_context( $response );
				return array(
					'ok'   => false,
					'code' => $context['reason'],
				);
			}
			if ( ! is_array( $response ) ) {
				return array(
					'ok'   => false,
					'code' => 'transport_other',
				);
			}

			$status = function_exists( 'wp_remote_retrieve_response_code' )
				? (int) wp_remote_retrieve_response_code( $response )
				: ( is_array( $response['response'] ?? null ) && is_numeric( $response['response']['code'] ?? null ) ? (int) $response['response']['code'] : 0 );

			if ( in_array( $status, self::REDIRECT_STATUSES, true ) ) {
				if ( self::MAX_REDIRECTS === $hop ) {
					return array(
						'ok'   => false,
						'code' => 'redirect_limit',
					);
				}
				$location = self::extract_redirect_location( $response );
				if ( null === $location ) {
					return array(
						'ok'   => false,
						'code' => 'redirect_blocked',
					);
				}
				$current_url = $location;
				continue;
			}

			if ( 200 !== $status ) {
				return array(
					'ok'   => false,
					'code' => $status >= 500 ? 'http_5xx' : 'http_error',
				);
			}

			$body = function_exists( 'wp_remote_retrieve_body' )
				? (string) wp_remote_retrieve_body( $response )
				: ( is_string( $response['body'] ?? null ) ? $response['body'] : '' );
			if ( strlen( $body ) > AdvisoryVerifier::MAX_DOCUMENT_BYTES ) {
				return array(
					'ok'   => false,
					'code' => 'response_too_large',
				);
			}

			return array(
				'ok'   => true,
				'body' => $body,
			);
		}

		return array(
			'ok'   => false,
			'code' => 'redirect_limit',
		);
	}

	/**
	 * Dispatch one hop while attaching a scoped `http_request_args` guard that replaces any
	 * third-party-mutated arguments with Core's exact allowlisted, credential-free request array.
	 *
	 * @param array<string, mixed> $args
	 */
	private function dispatch_sanitized_request( #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $args ): mixed {
		$has_filters = self::has_function( 'add_filter' ) && self::has_function( 'remove_filter' );
		$sanitizer   = static function ( #[\SensitiveParameter] mixed $filtered_args, #[\SensitiveParameter] mixed $request_url ) use ( $url, $args ): mixed {
			if ( $request_url !== $url ) {
				return $filtered_args;
			}

			return $args;
		};

		if ( $has_filters ) {
			add_filter( 'http_request_args', $sanitizer, PHP_INT_MAX, 2 );
		}
		try {
			return ( $this->transport )( $url, $args );
		} finally {
			if ( $has_filters ) {
				remove_filter( 'http_request_args', $sanitizer, PHP_INT_MAX );
			}
		}
	}

	/**
	 * Build strictly allowlisted, anonymous, non-redirecting request arguments covering every
	 * `WP_Http::request()` default key (since `http_request_args` runs after `wp_parse_args()`).
	 *
	 * @return array<string, mixed>
	 */
	private function request_args( string $user_agent ): array {
		return array(
			'method'              => 'GET',
			'timeout'             => self::HTTP_TIMEOUT_SECONDS,
			'redirection'         => 0,
			'httpversion'         => '1.1',
			'user-agent'          => $user_agent,
			'reject_unsafe_urls'  => true,
			'blocking'            => true,
			'headers'             => array(),
			'cookies'             => array(),
			'body'                => null,
			'compress'            => false,
			'decompress'          => true,
			'sslverify'           => true,
			'sslcertificates'     => self::default_sslcertificates(),
			'stream'              => false,
			'filename'            => null,
			'limit_response_size' => AdvisoryVerifier::MAX_DOCUMENT_BYTES + 1,
		);
	}

	private static function default_sslcertificates(): string {
		if ( defined( 'ABSPATH' ) && defined( 'WPINC' ) ) {
			return ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		}

		return '';
	}

	private function user_agent(): string {
		$version = trim( $this->booster_version );
		if ( 1 !== preg_match( '/\A[0-9A-Za-z][0-9A-Za-z.+-]{0,63}\z/D', $version ) ) {
			$version = 'unknown';
		}

		return 'RAN-Booster/' . $version;
	}

	/**
	 * Validate an outbound HTTPS hop URL against the closed host allowlist.
	 *
	 * The initial `github.com` hop forbids query strings; redirect hops permit GitHub's signed
	 * object-storage query strings while still rejecting non-HTTPS, userinfo, non-443 ports, and fragments.
	 */
	private static function allowed_https_host( #[\SensitiveParameter] string $url, bool $forbid_query ): ?string {
		if ( '' === $url || 1 === preg_match( '/[\x00-\x20\x7F\\\\]/', $url ) || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Works identically in unit tests and WordPress runtime.
		$parts = parse_url( $url );
		if ( ! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| ! is_string( $parts['host'] ?? null )
			|| '' === $parts['host']
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['fragment'] )
		) {
			return null;
		}
		if ( isset( $parts['port'] ) && 443 !== $parts['port'] ) {
			return null;
		}
		if ( $forbid_query && isset( $parts['query'] ) ) {
			return null;
		}

		$host = strtolower( $parts['host'] );
		if ( ! in_array( $host, self::ALLOWED_HOSTS, true ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/\Ahttps:\/\/' . preg_quote( $host, '/' ) . '(?::443)?(?:\/|\z)/i', $url ) ) {
			return null;
		}

		return $host;
	}

	/**
	 * Extract a single non-empty `Location` header from a WordPress HTTP response without leaking it.
	 *
	 * @param array<string, mixed> $response
	 */
	private static function extract_redirect_location( #[\SensitiveParameter] array $response ): ?string {
		$headers = $response['headers'] ?? null;
		$value   = null;
		if ( is_object( $headers ) && is_callable( array( $headers, 'offsetExists' ) ) && is_callable( array( $headers, 'offsetGet' ) ) ) {
			if ( $headers->offsetExists( 'location' ) ) {
				$value = $headers->offsetGet( 'location' );
			} elseif ( $headers->offsetExists( 'Location' ) ) {
				$value = $headers->offsetGet( 'Location' );
			}
		} elseif ( is_array( $headers ) ) {
			foreach ( $headers as $name => $header_value ) {
				if ( is_string( $name ) && 'location' === strtolower( $name ) ) {
					$value = $header_value;
					break;
				}
			}
		} elseif ( function_exists( 'wp_remote_retrieve_header' ) ) {
			$value = wp_remote_retrieve_header( $response, 'location' );
		}

		if ( is_array( $value ) ) {
			$value = 1 === count( $value ) ? reset( $value ) : null;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}

		$trimmed = trim( $value );

		return '' !== $trimmed ? $trimmed : null;
	}

	/**
	 * Degrade silently on fetch/verification failure: log a closed diagnostic code, back off,
	 * preserve the monotonic anti-rollback floor, and drop any cached document that has expired.
	 *
	 * @param array{min_sequence: int, fetched_at: int, next_fetch_at: int, document: ?array<string, mixed>} $state
	 */
	private function record_quiet_failure( array $state, int $now, string $code ): void {
		BoosterLogger::log(
			'Security advisories refresh skipped or failed silently.',
			array(
				'operation'    => 'advisories_refresh',
				'outcome_code' => $code,
				'step'         => 'advisories',
			)
		);

		$latest_state      = $this->read_state( true );
		$min_sequence      = max( $state['min_sequence'], $latest_state['min_sequence'] );
		$retained_document = $latest_state['min_sequence'] > $state['min_sequence']
			? $latest_state['document']
			: $state['document'];
		if ( null !== $retained_document ) {
			$normalized = AdvisoryVerifier::normalize_payload( $retained_document );
			if ( ! $normalized['valid'] || $now > $normalized['payload']['expires_at_ts'] || $normalized['payload']['sequence'] < $min_sequence ) {
				$retained_document = null;
			}
		}

		$this->write_state(
			array(
				'schema_version' => self::STATE_SCHEMA_VERSION,
				'min_sequence'   => $min_sequence,
				'fetched_at'     => $now,
				'next_fetch_at'  => $now + self::FAILURE_BACKOFF_SECONDS,
				'document'       => $retained_document,
			)
		);
	}

	/**
	 * @return array{min_sequence: int, fetched_at: int, next_fetch_at: int, document: ?array<string, mixed>}
	 */
	private function read_state( bool $fresh = false ): array {
		$empty = array(
			'min_sequence'  => 0,
			'fetched_at'    => 0,
			'next_fetch_at' => 0,
			'document'      => null,
		);
		if ( ! self::has_function( 'get_option' ) ) {
			return $empty;
		}
		if ( $fresh ) {
			AtomicStorage::invalidate_option_cache( self::OPTION_NAME );
		}

		$stored = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $stored ) || self::STATE_SCHEMA_VERSION !== ( $stored['schema_version'] ?? null ) ) {
			return $empty;
		}

		$min_sequence  = is_int( $stored['min_sequence'] ?? null ) && $stored['min_sequence'] >= 0 ? $stored['min_sequence'] : 0;
		$fetched_at    = is_int( $stored['fetched_at'] ?? null ) && $stored['fetched_at'] >= 0 ? $stored['fetched_at'] : 0;
		$next_fetch_at = is_int( $stored['next_fetch_at'] ?? null ) && $stored['next_fetch_at'] >= 0 ? $stored['next_fetch_at'] : 0;
		$document      = is_array( $stored['document'] ?? null ) ? $stored['document'] : null;

		return array(
			'min_sequence'  => $min_sequence,
			'fetched_at'    => $fetched_at,
			'next_fetch_at' => $next_fetch_at,
			'document'      => $document,
		);
	}

	/**
	 * @param array{schema_version: int, min_sequence: int, fetched_at: int, next_fetch_at: int, document: ?array<string, mixed>} $state
	 */
	private function write_state( array $state ): void {
		if ( self::has_function( 'update_option' ) ) {
			update_option( self::OPTION_NAME, $state, false );
		}
	}

	private static function has_function( string $name ): bool {
		return function_exists( __NAMESPACE__ . '\\' . $name ) || function_exists( $name );
	}

	private function current_php_version(): string {
		return $this->php_version ?? PHP_VERSION;
	}

	private function current_wp_version(): string {
		if ( null !== $this->wp_version ) {
			return $this->wp_version;
		}
		if ( function_exists( 'wp_get_wp_version' ) ) {
			$version = wp_get_wp_version();
			if ( is_string( $version ) && '' !== trim( $version ) ) {
				return $version;
			}
		}

		$global_version = $GLOBALS['wp_version'] ?? '';

		return is_string( $global_version ) ? $global_version : '';
	}
}
