<?php
/**
 * Secret-free structured debug logging and bounded temporary debug capture boundary.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Logging;

use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\UpdaterSupport\V1\FailureText;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use Throwable;

/**
 * Emits single-line, allow-listed Booster diagnostics to WordPress debug logs and bounded captures.
 */
final class BoosterLogger {

	private const PREFIX = '[ran-booster]';

	/**
	 * Stock WordPress HTTP `WP_Error` codes (`WP_Http` and `download_url()`) safe to emit as `wp_http.*` source codes.
	 *
	 * @var array<string, true>
	 */
	private const WP_HTTP_ERROR_CODES = array(
		'http_404'                  => true,
		'http_failure'              => true,
		'http_no_file'              => true,
		'http_no_url'               => true,
		'http_request_failed'       => true,
		'http_request_not_executed' => true,
	);

	/** Vendor credential token prefixes (a regex alternation), shared by STORED_ID and the Activity name screen. */
	public const TOKEN_PREFIXES = 'gh[pousr][_-]|github_pat_|gl(?:pat|dt|rt|cbt|ptt|soat)-|xox[abprs]-|xapp-|npm_|(?:sk|pk|rk)_(?:live|test)_|sk-|shp(?:at|ca|pa|ss)_|dop_v1_|ya29\.';

	/**
	 * The shape Core stores package slugs and notice codes in (DeploymentAttempt::identifier, Dashboard diagnostic ids),
	 * without the vendor token prefixes, digest words and 32 consecutive hex digits (separators ignored) that FailureText would also drop.
	 * It is deliberately looser than identifier(): leading digits, long words and short hex-like slugs are real slugs.
	 */
	private const STORED_ID = '/\A(?!.*(?<![a-z0-9])(?:' . self::TOKEN_PREFIXES . '|wordpress_(?:logged_in|sec|test_cookie)|wp-settings-|private[ _.-]?key|sha[ _-]?[0-9]|md5|blake2))(?!(?:[0-9a-f][._-]*){32})[a-z0-9][a-z0-9._-]{0,190}\z/';

	private static ?TemporaryDebugCapture $capture = null;

	/** Closed non-provider Core log reason codes admitted alongside ProviderFailure::REASONS. */
	public const array LOG_REASONS = array(
		'installed',
		'failed',
		'refused',
		'uncertain',
		'unsupported',
		'runtime_busy',
		'filesystem_unavailable',
		'filesystem_unsupported',
		'maintenance_active',
		'discovery_not_admitted',
		'offer_token_unavailable',
		'runtime_liveness_lost',
		'release_older',
		'confirmation_changed',
		'candidate_descriptor_mismatch',
		'policy_disabled',
		'policy_forced_off',
		'invalid_field_format',
		'missing_identifier',
		'repository_renamed',
		'abrupt_exit',
		'fatal_memory_exhausted',
		'fatal_time_exceeded',
		'fatal_parse_error',
		'fatal_compile_error',
		'fatal_core_error',
		'fatal_user_error',
		'fatal_recoverable_error',
		'fatal_error',
		'capability_probe_failed',
		'database_drop_in',
		'database_unavailable',
		'innodb_unavailable',
		'unknown_server',
		'unsupported_version',
		'incompatible_schema',
		'malformed_schema_version',
		'newer_schema',
		'schema_identity_failed',
		'schema_operation_failed',
		'schema_read_failed',
		'schema_verification_failed',
		'unknown_schema_version',
		'unsupported_old_schema',
		'version_verification_failed',
		'version_write_failed',
		'wrong_storage_engine',
	);

	/** @var array<string, true> */
	private const SAFE_CONTEXT_KEYS = array(
		'attempt_id'       => true,
		'branch_detail'    => true,
		'branch_reason'    => true,
		'branch_refusal'   => true,
		'correlation_id'   => true,
		'credential_count' => true,
		'diagnostic_id'    => true,
		'event'            => true,
		'exception_class'  => true,
		'exception_code'   => true,
		'http_status'      => true,
		'operation'        => true,
		'outcome_code'     => true,
		'package_slug'     => true,
		'peak_memory_mb'   => true,
		'plugin_count'     => true,
		'provider'         => true,
		'provider_source'  => true,
		'reason'           => true,
		'resolved_by'      => true,
		'resolved_ref'     => true,
		'retry_after'      => true,
		'source'           => true,
		'source_code'      => true,
		'state'            => true,
		'step'             => true,
		'theme_count'      => true,
		'transition'       => true,
	);

	/** @param array<array-key, mixed> $context Untrusted context filtered to safe keys and scalar values. */
	public static function log( string $message, array $context = array() ): bool {
		$wordpress_logging = self::enabled();
		if ( ! $wordpress_logging && null === self::$capture ) {
			return false;
		}

		$line       = self::PREFIX . ' ' . self::screened_message( $message );
		$sanitized  = self::sanitize_context( $context );
		$json_flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fallback when logging runs outside WordPress bootstrap before wp_json_encode() is loaded.
		$encoded_context = function_exists( 'wp_json_encode' ) ? wp_json_encode( $sanitized, $json_flags ) : json_encode( $sanitized, $json_flags );

		if ( is_string( $encoded_context ) && '{}' !== $encoded_context ) {
			$line .= ' ' . $encoded_context;
		}

		$wordpress_logged = false;
		if ( $wordpress_logging ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- This is the single gated WordPress debug-log boundary for Booster.
			$wordpress_logged = error_log( $line );
		}

		$capture_logged = self::$capture?->append( $line ) ?? false;

		return $wordpress_logged || $capture_logged;
	}


	/** @param array<array-key, mixed> $context Untrusted context filtered to safe keys and scalar values. */
	public static function log_exception( string $message, Throwable $exception, array $context = array() ): void {
		$context['exception_class'] = $exception::class;
		$code                       = $exception->getCode();
		// A string code (for example a database state) is provider-shaped text, so only an integer code is recorded.
		if ( is_int( $code ) ) {
			$context['exception_code'] = (string) $code;
		}
		if ( ! array_key_exists( 'reason', $context ) && ( $exception instanceof DatabaseCompatibilityFailure || $exception instanceof DatabaseLifecycleFailure ) ) {
			$context['reason'] = $exception->reason();
		}

		self::log( $message, $context );
	}


	/**
	 * Log a failed provider operation: the exception class and code plus the closed reason and typed numbers
	 * Core derives from it. Provider messages and any free text are never recorded.
	 *
	 * @param array<array-key, mixed> $context Untrusted context filtered to safe keys and scalar values.
	 */
	public static function log_provider_failure( string $message, Throwable $exception, array $context = array() ): void {
		$failure = ProviderFailure::from_throwable( $exception );

		self::log_exception( $message, $exception, null === $failure ? $context : self::failure_context( $failure ) + $context );
	}

	/**
	 * Log a provider failure that arrived as a result, not an exception.
	 *
	 * @param array<array-key, mixed> $context Untrusted context filtered to safe keys and scalar values.
	 */
	public static function log_failure( string $message, ProviderFailure $failure, array $context = array() ): void {
		self::log( $message, self::failure_context( $failure ) + $context );
	}

	/**
	 * Classify one WordPress HTTP `WP_Error` into closed transport fields without recording raw error text.
	 *
	 * @return array{reason: string, source_code?: string}
	 */
	public static function wp_http_error_context( #[\SensitiveParameter] mixed $error ): array {
		$code    = self::wp_error_field( $error, 'get_error_code', 'code' );
		$message = self::wp_error_field( $error, 'get_error_message', 'message' );
		$reason  = self::wp_http_transport_reason( $code, $message );
		$source  = null !== $code && isset( self::WP_HTTP_ERROR_CODES[ $code ] )
			? 'wp_http.' . $code
			: null;

		return null === $source
			? array( 'reason' => $reason )
			: array(
				'reason'      => $reason,
				'source_code' => $source,
			);
	}

	/**
	 * Log one WordPress HTTP `WP_Error` using only its closed transport reason and allow-listed WordPress HTTP error code.
	 *
	 * @param array<array-key, mixed> $context Untrusted context filtered to safe keys and scalar values.
	 */
	public static function log_wp_http_error( string $message, #[\SensitiveParameter] mixed $error, array $context = array() ): void {
		self::log( $message, self::wp_http_error_context( $error ) + $context );
	}

	private static function wp_error_field( #[\SensitiveParameter] mixed $error, string $method, string $key ): ?string {
		$value = null;
		if ( is_object( $error ) ) {
			$callback = array( $error, $method );
			if ( is_callable( $callback ) ) {
				$value = $callback();
			}
		} elseif ( is_array( $error ) ) {
			$value = $error[ $key ] ?? null;
		}

		return is_string( $value ) && '' !== trim( $value ) ? $value : null;
	}

	/** @return 'blocked_by_site'|'http_timeout'|'dns_failed'|'tls_failed'|'transport_other' */
	private static function wp_http_transport_reason( ?string $code, ?string $message ): string {
		$lower  = null === $code ? '' : strtolower( trim( $code ) );
		$by_key = match ( true ) {
			'http_request_not_executed' === $lower => 'blocked_by_site',
			in_array( $lower, array( 'http_request_timed_out', 'http_timeout', 'curl_timeout', 'operation_timedout' ), true ) => 'http_timeout',
			in_array( $lower, array( 'http_dns_failed', 'dns_failed', 'couldnt_resolve_host' ), true ) => 'dns_failed',
			in_array( $lower, array( 'http_tls_failed', 'tls_failed', 'ssl_error', 'ssl_connect_error' ), true ) => 'tls_failed',
			default => null,
		};
		if ( null !== $by_key || null === $message ) {
			return $by_key ?? 'transport_other';
		}

		if ( 1 === preg_match( '/\bWP_HTTP_BLOCK_EXTERNAL\b|user\s+has\s+blocked\s+requests\s+through\s+http/i', $message ) ) {
			return 'blocked_by_site';
		}

		if ( 1 === preg_match( '/\bcurl\s+error\s+(\d+)\b/i', $message, $matches ) ) {
			return match ( (int) $matches[1] ) {
				28 => 'http_timeout',
				5, 6 => 'dns_failed',
				35, 51, 53, 54, 58, 59, 60, 66, 77, 80, 83, 90, 91 => 'tls_failed',
				default => 'transport_other',
			};
		}

		return match ( true ) {
			1 === preg_match( '/\btimed\s*out\b|\btimeout\b/i', $message ) => 'http_timeout',
			1 === preg_match( '/could\s+not\s+resolve|name\s+or\s+service\s+not\s+known|\bgetaddrinfo\b/i', $message ) => 'dns_failed',
			1 === preg_match( '/\bssl\s+certificate\b|\bssl:\s|\btls\b/i', $message ) => 'tls_failed',
			default => 'transport_other',
		};
	}

	/** @return array<string, string|int> */
	private static function failure_context( ProviderFailure $failure ): array {
		return array_filter(
			array(
				'reason'      => $failure->reason,
				'http_status' => $failure->http_status,
				'retry_after' => $failure->retry_after,
				'source_code' => $failure->source_code,
			),
			static fn ( string|int|null $value ): bool => null !== $value
		);
	}


	/** Sample a closed intake observation only in an explicitly configured active capture. */
	public static function capture_webhook( string $reason ): bool {
		if ( ! in_array( $reason, WebhookRejected::REASONS, true ) && ! in_array( $reason, \RAN\Deployment\DeploymentCoordinator::UNMATCHED_REASONS, true ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capture-only native storage warnings and fallback notices must not disclose paths in webhook responses or direct logs.
		set_error_handler( static fn(): bool => true, E_WARNING | E_NOTICE );
		try {
			return self::$capture?->append(
				self::PREFIX . ' Webhook intake {"step":"webhook","event":"intake","reason":"' . $reason . '"}',
				5
			) ?? false;
		} finally {
			restore_error_handler();
		}
	}


	public static function configure_capture( ?TemporaryDebugCapture $capture ): void {
		self::$capture = $capture;
	}

	private static function enabled(): bool {
		return defined( 'WP_DEBUG_LOG' ) && (bool) WP_DEBUG_LOG;
	}

	/**
	 * @param array<array-key, mixed> $context
	 * @return array<string, string|bool|int|float|null>
	 */
	private static function sanitize_context( array $context ): array {
		$safe = array();

		foreach ( $context as $key => $value ) {
			if ( ! is_string( $key ) || ! isset( self::SAFE_CONTEXT_KEYS[ $key ] ) ) {
				continue;
			}

			if ( 'source_code' === $key ) {
				$code = ProviderFailure::normalize_source_code( $value );
				if ( null !== $code ) {
					$safe[ $key ] = $code;
				}
				continue;
			}

			if ( 'branch_detail' === $key ) {
				$detail = self::screened_branch_detail( $value );
				if ( null !== $detail ) {
					$safe[ $key ] = $detail;
				}
				continue;
			}

			if ( 'branch_reason' === $key ) {
				if ( is_string( $value ) && null !== FailureReason::tryFrom( $value ) ) {
					$safe[ $key ] = $value;
				}
				continue;
			}

			if ( 'branch_refusal' === $key && 'target_is_working_copy' !== $value ) {
				continue;
			}

			if ( 'provider_source' === $key ) {
				if ( is_string( $value ) && in_array( $value, array( 'bundled', 'addon' ), true ) ) {
					$safe[ $key ] = $value;
				}
				continue;
			}

			if ( 'peak_memory_mb' === $key ) {
				if ( ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value ) && $value >= 0 ) {
					$safe[ $key ] = round( (float) $value, 1 );
				}
				continue;
			}

			if ( is_string( $value ) ) {
				$line = self::screened_value( $key, self::one_line( $value ) );
				if ( null === $line ) {
					continue;
				}
				$safe[ $key ] = $line;
			} elseif ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
				$safe[ $key ] = $value;
			}
		}

		return $safe;
	}

	/**
	 * Validate a bounded, screened secondary branch failure detail code (<= 64 ASCII chars, drop-never-redact).
	 */
	public static function screened_branch_detail( mixed $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._: -]{0,63}\z/D', $value ) ) {
			return null;
		}

		return FailureText::strict( $value, 64 ) === $value ? $value : null;
	}

	/** The log message is Core's own fixed text: shape-screened and never truncated; a rejected message is replaced, not redacted. */
	private static function screened_message( string $message ): string {
		$line = self::one_line( $message );

		return FailureText::display( $line, 512 ) === $line ? $line : 'message withheld';
	}

	/**
	 * A string context value, or null to drop the field. Ids and commit ids take the closed shared shapes; the
	 * exact correlation id, class names and numeric codes are matched locally; any other value is untrusted text.
	 */
	private static function screened_value( string $key, string $line ): ?string {
		if ( '' === $line ) {
			return '';
		}

		return match ( $key ) {
			'correlation_id' => self::exact( '/\A[0-9a-f]{32}\z/', $line ),
			'resolved_ref' => FailureText::commit_id( $line ) ?? FailureText::identifier( $line ),
			'exception_class' => self::exact( '/\A(?!.*(?:gh[pousr]_|github_pat_|glpat-))(?!.*[A-Za-z0-9]{41})[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/i', $line ),
			'exception_code' => self::exact( '/\A-?[0-9]{1,10}\z/', $line ),
			'credential_count', 'http_status', 'plugin_count', 'retry_after', 'theme_count' => self::exact( '/\A[0-9]{1,6}\z/', $line ),
			'reason' => in_array( $line, ProviderFailure::REASONS, true ) || in_array( $line, self::LOG_REASONS, true ) ? $line : null,
			'transition' => self::transition( $line ),
			'diagnostic_id', 'package_slug' => self::exact( self::STORED_ID, $line ),
			'event', 'operation', 'outcome_code', 'provider', 'resolved_by', 'source', 'state', 'step' => FailureText::identifier( $line ),
			default => FailureText::strict( $line, 191 ) === $line ? $line : null,
		};
	}

	/** The value when it matches one closed local shape and the 191 byte bound, otherwise null. */
	private static function exact( string $pattern, string $line ): ?string {
		return 1 === preg_match( $pattern, $line ) && strlen( $line ) <= 191 ? $line : null;
	}

	/** A state transition such as `queued->running`: exactly two closed identifiers. */
	private static function transition( string $line ): ?string {
		$parts = explode( '->', $line );

		return 2 === count( $parts ) && null !== FailureText::identifier( $parts[0] ) && null !== FailureText::identifier( $parts[1] ) ? $line : null;
	}

	private static function one_line( string $value ): string {
		$value      = trim( $value );
		$normalized = preg_replace( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value );
		if ( ! is_string( $normalized ) ) {
			$normalized = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );
		}

		return is_string( $normalized ) ? trim( $normalized ) : '';
	}
}
