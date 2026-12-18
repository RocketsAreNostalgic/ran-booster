<?php
/**
 * Ed25519 signature, schema, expiry, URL-pinning, and version-target verifier for security advisories.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Advisories;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;

/**
 * Verifies signed advisory documents against Core's pinned Ed25519 public keys and closed schema.
 *
 * Pure PHP with zero WordPress hooks, database access, or HTTP transport so canonicalization,
 * URL pinning, and version matching stay deterministic and independently testable.
 *
 * @phpstan-type AdvisoryTargets array{booster?: string, php?: string, wp?: string}
 * @phpstan-type VerifiedAdvisory array{
 *     id: string,
 *     severity: 'critical'|'warning'|'notice',
 *     title: string,
 *     summary: string,
 *     action_label: ?string,
 *     action_url: ?string,
 *     targets: AdvisoryTargets
 * }
 * @phpstan-type VerifiedPayload array{
 *     sequence: int,
 *     issued_at: string,
 *     issued_at_ts: int,
 *     expires_at: string,
 *     expires_at_ts: int,
 *     advisories: list<VerifiedAdvisory>
 * }
 */
final class AdvisoryVerifier {

	public const string SCHEMA         = 'ran-booster-advisories';
	public const int SCHEMA_VERSION    = 1;
	public const string SIGNING_DOMAIN = "ran-booster-advisories-v1\n";

	public const int MAX_DOCUMENT_BYTES = 65536;
	public const int MAX_ADVISORIES     = 25;

	/** Signed documents must carry a 60-to-90-day validity window. */
	public const int MIN_VALIDITY_SECONDS           = 5184000;
	public const int MAX_VALIDITY_SECONDS           = 7776000;
	public const int MAX_FUTURE_ISSUED_SKEW_SECONDS = 300;

	/**
	 * Pinned Ed25519 (libsodium) 32-byte public keys bundled in Core.
	 *
	 * Carrying both the primary CI key and an offline backup key allows key rotation or recovery
	 * without locking out deployed Core installations.
	 *
	 * @var array<string, string>
	 */
	public const array PINNED_PUBLIC_KEYS = array(
		'advisory-primary-2026' => 'fIxaHcUmeiWUEb/rF0UnOwB/betZ4adrDmS33IDWWkE=',
		'advisory-backup-2026'  => 'xQXH4lT5BRmNuWaXfeorrGIShqVhNelgA7IYFPouu7g=',
	);

	private const string ACTION_URL_PATH_PREFIX = '/RocketsAreNostalgic/';
	private const int MAX_ACTION_URL_BYTES      = 512;
	private const int MAX_TITLE_BYTES           = 160;
	private const int MAX_SUMMARY_BYTES         = 500;
	private const int MAX_ACTION_LABEL_BYTES    = 64;
	private const int MAX_CONSTRAINT_CLAUSES    = 8;

	/** @var list<string> */
	private const array TARGET_KEYS = array( 'booster', 'php', 'wp' );

	/** @var array<string, string> */
	private readonly array $public_keys;

	/**
	 * @param array<string, string>|null $public_keys Optional key-id => base64-pubkey map (defaults to Core's pinned keys).
	 */
	public function __construct( ?array $public_keys = null ) {
		$this->public_keys = $public_keys ?? self::PINNED_PUBLIC_KEYS;
	}

	/**
	 * Verify a raw JSON advisory document against pinned Ed25519 keys, closed schema, expiry, and anti-rollback floor.
	 *
	 * @return array{valid: true, payload: VerifiedPayload, key_id: string}|array{valid: false, code: string}
	 */
	public function verify( string $raw_json, int $now, int $min_sequence = 0 ): array {
		if ( '' === $raw_json || strlen( $raw_json ) > self::MAX_DOCUMENT_BYTES ) {
			return array(
				'valid' => false,
				'code'  => 'document_size_invalid',
			);
		}

		if ( ! extension_loaded( 'sodium' ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return array(
				'valid' => false,
				'code'  => 'sodium_unavailable',
			);
		}

		try {
			$decoded = json_decode( $raw_json, true, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_json',
			);
		}

		if ( ! is_array( $decoded ) ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_envelope',
			);
		}

		$keys = array_keys( $decoded );
		sort( $keys );
		if ( array( 'key_id', 'payload', 'schema', 'schema_version', 'signature' ) !== $keys
			|| self::SCHEMA !== ( $decoded['schema'] ?? null )
			|| self::SCHEMA_VERSION !== ( $decoded['schema_version'] ?? null )
			|| ! is_string( $decoded['key_id'] ?? null )
			|| ! is_string( $decoded['signature'] ?? null )
		) {
			return array(
				'valid' => false,
				'code'  => 'invalid_envelope',
			);
		}

		$key_id = $decoded['key_id'];
		if ( ! isset( $this->public_keys[ $key_id ] ) ) {
			return array(
				'valid' => false,
				'code'  => 'unknown_key_id',
			);
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ed25519 binary key and detached signature transport decoding.
		$public_key = base64_decode( $this->public_keys[ $key_id ], true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ed25519 binary key and detached signature transport decoding.
		$signature = base64_decode( $decoded['signature'], true );
		if ( ! is_string( $public_key )
			|| SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key )
			|| ! is_string( $signature )
			|| SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature )
		) {
			return array(
				'valid' => false,
				'code'  => 'signature_invalid',
			);
		}

		$normalized = self::normalize_payload( $decoded['payload'] );
		if ( ! $normalized['valid'] ) {
			return $normalized;
		}

		$canonical = self::canonical_payload_bytes( $normalized['payload'] );
		if ( ! sodium_crypto_sign_verify_detached( $signature, $canonical, $public_key ) ) {
			return array(
				'valid' => false,
				'code'  => 'signature_invalid',
			);
		}

		$payload = $normalized['payload'];
		if ( $payload['issued_at_ts'] > $now + self::MAX_FUTURE_ISSUED_SKEW_SECONDS
			|| $payload['sequence'] > $now + self::MAX_FUTURE_ISSUED_SKEW_SECONDS
		) {
			return array(
				'valid' => false,
				'code'  => 'not_yet_valid',
			);
		}

		if ( $now > $payload['expires_at_ts'] ) {
			return array(
				'valid' => false,
				'code'  => 'expired',
			);
		}

		if ( $payload['sequence'] < $min_sequence ) {
			return array(
				'valid' => false,
				'code'  => 'sequence_rollback',
			);
		}

		return array(
			'valid'   => true,
			'payload' => $payload,
			'key_id'  => $key_id,
		);
	}

	/**
	 * Validate and normalize an untrusted advisory payload array against the closed Core schema.
	 *
	 * @return array{valid: true, payload: VerifiedPayload}|array{valid: false, code: string}
	 */
	public static function normalize_payload( mixed $payload ): array {
		if ( ! is_array( $payload ) ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_payload',
			);
		}

		$keys = array_keys( $payload );
		sort( $keys );
		if ( array( 'advisories', 'expires_at', 'issued_at', 'sequence' ) !== $keys ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_payload',
			);
		}

		$sequence = $payload['sequence'];
		if ( ! is_int( $sequence ) || $sequence < 1 ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_sequence',
			);
		}

		$issued_at  = $payload['issued_at'];
		$expires_at = $payload['expires_at'];
		if ( ! is_string( $issued_at ) || ! is_string( $expires_at ) ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_timestamps',
			);
		}

		$issued_ts  = self::parse_utc_timestamp( $issued_at );
		$expires_ts = self::parse_utc_timestamp( $expires_at );
		if ( null === $issued_ts || null === $expires_ts ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_timestamps',
			);
		}

		if ( $sequence !== $issued_ts ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_sequence',
			);
		}

		$window = $expires_ts - $issued_ts;
		if ( $window < self::MIN_VALIDITY_SECONDS || $window > self::MAX_VALIDITY_SECONDS ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_validity_window',
			);
		}

		$raw_advisories = $payload['advisories'];
		if ( ! is_array( $raw_advisories ) || ! array_is_list( $raw_advisories ) || count( $raw_advisories ) > self::MAX_ADVISORIES ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_advisories',
			);
		}

		$advisories = array();
		$seen_ids   = array();
		foreach ( $raw_advisories as $entry ) {
			$normalized = self::normalize_advisory( $entry );
			if ( ! $normalized['valid'] ) {
				return $normalized;
			}
			$id = $normalized['advisory']['id'];
			if ( isset( $seen_ids[ $id ] ) ) {
				return array(
					'valid' => false,
					'code'  => 'duplicate_advisory_id',
				);
			}
			$seen_ids[ $id ] = true;
			$advisories[]    = $normalized['advisory'];
		}

		return array(
			'valid'   => true,
			'payload' => array(
				'sequence'      => $sequence,
				'issued_at'     => $issued_at,
				'issued_at_ts'  => $issued_ts,
				'expires_at'    => $expires_at,
				'expires_at_ts' => $expires_ts,
				'advisories'    => $advisories,
			),
		);
	}

	/**
	 * Build deterministic, domain-separated bytes signed and verified with Ed25519.
	 *
	 * @param VerifiedPayload $payload
	 */
	public static function canonical_payload_bytes( array $payload ): string {
		$canonical_advisories = array();
		foreach ( $payload['advisories'] as $advisory ) {
			$item = array(
				'id'       => $advisory['id'],
				'severity' => $advisory['severity'],
				'title'    => $advisory['title'],
				'summary'  => $advisory['summary'],
			);
			if ( null !== $advisory['action_label'] ) {
				$item['action_label'] = $advisory['action_label'];
			}
			if ( null !== $advisory['action_url'] ) {
				$item['action_url'] = $advisory['action_url'];
			}
			if ( array() !== $advisory['targets'] ) {
				$targets = array();
				foreach ( self::TARGET_KEYS as $target_key ) {
					if ( isset( $advisory['targets'][ $target_key ] ) ) {
						$targets[ $target_key ] = $advisory['targets'][ $target_key ];
					}
				}
				$item['targets'] = $targets;
			}
			$canonical_advisories[] = $item;
		}

		$canonical = array(
			'sequence'   => $payload['sequence'],
			'issued_at'  => $payload['issued_at'],
			'expires_at' => $payload['expires_at'],
			'advisories' => $canonical_advisories,
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP deterministic Ed25519 signing boundary independent of wp_json_encode filters.
		return self::SIGNING_DOMAIN . json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	}

	/**
	 * Strictly pin every advisory action URL to `https://github.com/RocketsAreNostalgic/...`.
	 *
	 * Rejects non-HTTPS schemes, non-`github.com` hosts, explicit ports, userinfo, queries,
	 * fragments, percent-encoding, backslashes, empty segments, and `.` / `..` traversal.
	 */
	public static function is_valid_action_url( string $url ): bool {
		if ( '' === $url
			|| strlen( $url ) > self::MAX_ACTION_URL_BYTES
			|| ! str_starts_with( $url, 'https://github.com' . self::ACTION_URL_PATH_PREFIX )
			|| 1 === preg_match( '/[\x00-\x20\x7F\\\\%]/', $url )
			|| false === filter_var( $url, FILTER_VALIDATE_URL )
		) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure PHP URL-pinning boundary independent of WordPress runtime.
		$parts = parse_url( $url );
		if ( ! is_array( $parts )
			|| 'https' !== ( $parts['scheme'] ?? null )
			|| 'github.com' !== ( $parts['host'] ?? null )
			|| isset( $parts['port'] )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['query'] )
			|| isset( $parts['fragment'] )
		) {
			return false;
		}

		$path = $parts['path'] ?? null;
		if ( ! is_string( $path ) || ! str_starts_with( $path, self::ACTION_URL_PATH_PREFIX ) ) {
			return false;
		}

		$rest = substr( $path, strlen( self::ACTION_URL_PATH_PREFIX ) );
		if ( '' === $rest ) {
			return false;
		}

		foreach ( explode( '/', $rest ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment || 1 !== preg_match( '/\A[A-Za-z0-9._-]+\z/D', $segment ) ) {
				return false;
			}
		}

		return true;
	}

	/** Validate a comma- or whitespace-separated AND version constraint string (e.g. `>=1.0.0-beta.50 <1.0.0-beta.60`). */
	public static function is_valid_version_constraint( string $constraint ): bool {
		return null !== self::parse_version_constraint( $constraint );
	}

	/**
	 * Evaluate whether the local Booster, PHP, and WordPress versions match an advisory's targets.
	 *
	 * @param AdvisoryTargets $targets
	 */
	public static function matches_targets( array $targets, string $booster_version, string $php_version, string $wp_version ): bool {
		$versions = array(
			'booster' => self::normalize_runtime_version( $booster_version ),
			'php'     => self::normalize_runtime_version( $php_version ),
			'wp'      => self::normalize_runtime_version( $wp_version ),
		);

		foreach ( self::TARGET_KEYS as $key ) {
			if ( ! isset( $targets[ $key ] ) ) {
				continue;
			}
			$current = $versions[ $key ];
			if ( '' === $current || ! self::matches_constraint( $current, $targets[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Filter verified advisories locally by target surface and environment versions, sorted highest-severity first.
	 *
	 * @param list<VerifiedAdvisory>               $advisories
	 * @param 'booster_wide'|'overview'|'dashboard_widget' $surface
	 * @return list<VerifiedAdvisory>
	 */
	public static function filter_advisories( array $advisories, string $surface, string $booster_version, string $php_version, string $wp_version ): array {
		$matched = array();
		foreach ( $advisories as $index => $advisory ) {
			$severity = AdvisorySeverity::tryFrom( $advisory['severity'] );
			if ( null === $severity ) {
				continue;
			}
			if ( 'booster_wide' === $surface && ! $severity->show_booster_wide() ) {
				continue;
			}
			if ( ! self::matches_targets( $advisory['targets'], $booster_version, $php_version, $wp_version ) ) {
				continue;
			}
			$matched[] = array(
				'rank'     => $severity->rank(),
				'index'    => $index,
				'advisory' => $advisory,
			);
		}

		usort(
			$matched,
			static function ( array $left, array $right ): int {
				$rank_order = $right['rank'] <=> $left['rank'];

				return 0 !== $rank_order ? $rank_order : ( $left['index'] <=> $right['index'] );
			}
		);

		return array_values(
			array_map(
				static fn ( array $item ): array => $item['advisory'],
				$matched
			)
		);
	}

	/**
	 * @return array{valid: true, advisory: VerifiedAdvisory}|array{valid: false, code: string}
	 */
	private static function normalize_advisory( mixed $entry ): array {
		if ( ! is_array( $entry ) ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_advisory',
			);
		}

		$allowed_keys = array( 'id', 'severity', 'title', 'summary', 'action_label', 'action_url', 'targets' );
		if ( array() !== array_diff( array_keys( $entry ), $allowed_keys ) ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_advisory',
			);
		}

		$id = $entry['id'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D', $id ) ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_advisory_id',
			);
		}

		$severity_raw = $entry['severity'] ?? null;
		$severity     = is_string( $severity_raw ) ? AdvisorySeverity::tryFrom( $severity_raw ) : null;
		if ( null === $severity ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_severity',
			);
		}

		$title   = self::validate_plain_text( $entry['title'] ?? null, self::MAX_TITLE_BYTES );
		$summary = self::validate_plain_text( $entry['summary'] ?? null, self::MAX_SUMMARY_BYTES );
		if ( null === $title || null === $summary ) {
			return array(
				'valid' => false,
				'code'  => 'invalid_advisory_text',
			);
		}

		$action_url = null;
		if ( array_key_exists( 'action_url', $entry ) && null !== $entry['action_url'] ) {
			if ( ! is_string( $entry['action_url'] ) || ! self::is_valid_action_url( $entry['action_url'] ) ) {
				return array(
					'valid' => false,
					'code'  => 'invalid_action_url',
				);
			}
			$action_url = $entry['action_url'];
		}

		$action_label = null;
		if ( array_key_exists( 'action_label', $entry ) && null !== $entry['action_label'] ) {
			$validated_label = self::validate_plain_text( $entry['action_label'], self::MAX_ACTION_LABEL_BYTES );
			if ( null === $validated_label || null === $action_url ) {
				return array(
					'valid' => false,
					'code'  => 'invalid_action_label',
				);
			}
			$action_label = $validated_label;
		}

		$targets = array();
		if ( array_key_exists( 'targets', $entry ) && null !== $entry['targets'] ) {
			if ( ! is_array( $entry['targets'] ) || array() !== array_diff( array_keys( $entry['targets'] ), self::TARGET_KEYS ) ) {
				return array(
					'valid' => false,
					'code'  => 'invalid_target_constraint',
				);
			}
			foreach ( self::TARGET_KEYS as $target_key ) {
				if ( ! array_key_exists( $target_key, $entry['targets'] ) ) {
					continue;
				}
				$constraint = $entry['targets'][ $target_key ];
				if ( ! is_string( $constraint ) || ! self::is_valid_version_constraint( $constraint ) ) {
					return array(
						'valid' => false,
						'code'  => 'invalid_target_constraint',
					);
				}
				$targets[ $target_key ] = trim( $constraint );
			}
		}

		return array(
			'valid'    => true,
			'advisory' => array(
				'id'           => $id,
				'severity'     => $severity->value,
				'title'        => $title,
				'summary'      => $summary,
				'action_label' => $action_label,
				'action_url'   => $action_url,
				'targets'      => $targets,
			),
		);
	}

	private static function validate_plain_text( mixed $value, int $max_bytes ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed || strlen( $trimmed ) > $max_bytes || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			return null;
		}

		return $trimmed;
	}

	private static function parse_utc_timestamp( string $value ): ?int {
		if ( 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D', $value ) ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value, new DateTimeZone( 'UTC' ) );

		return false !== $parsed && $parsed->format( 'Y-m-d\TH:i:s\Z' ) === $value
			? $parsed->getTimestamp()
			: null;
	}

	/**
	 * @return list<array{0: '<'|'<='|'>'|'>='|'=='|'!=', 1: string}>|null
	 */
	private static function parse_version_constraint( string $constraint ): ?array {
		$trimmed = trim( $constraint );
		if ( '' === $trimmed ) {
			return null;
		}
		$parts = preg_split( '/[\s,]+/', $trimmed );
		if ( ! is_array( $parts ) || array() === $parts || count( $parts ) > self::MAX_CONSTRAINT_CLAUSES ) {
			return null;
		}

		$clauses = array();
		foreach ( $parts as $part ) {
			if ( 1 !== preg_match( '/\A(<=|>=|!=|==|<|>|=)?(.+)\z/D', $part, $matches ) ) {
				return null;
			}
			$bound = self::normalize_comparable_version( $matches[2], false );
			if ( '' === $bound ) {
				return null;
			}
			$raw_op    = $matches[1];
			$operator  = ( '' === $raw_op || '=' === $raw_op ) ? '==' : $raw_op;
			$clauses[] = array( $operator, $bound );
		}

		return $clauses;
	}

	private static function matches_constraint( string $current_version, string $constraint ): bool {
		$clauses = self::parse_version_constraint( $constraint );
		if ( null === $clauses ) {
			return false;
		}

		foreach ( $clauses as list( $operator, $bound ) ) {
			if ( ! version_compare( $current_version, $bound, $operator ) ) {
				return false;
			}
		}

		return true;
	}

	private static function normalize_runtime_version( string $version ): string {
		return self::normalize_comparable_version( $version, true );
	}

	/**
	 * Normalize versions for PHP `version_compare()`: pad 1-2 part versions (`7.2` -> `7.2.0`),
	 * normalize PHP/SemVer/Debian pre-release tags (`8.5.0RC1`, `8.5.0~rc1-1` -> `8.5.0-rc.1`),
	 * and optionally strip runtime build/distro suffixes (`7.2-src`, `7.0-RC2-src`, `8.4.1~deb1`,
	 * `8.3.30-cloudlinux`, `8.3.12-nmm1`, `8.3.6-0ubuntu0.24.04.1`, `8.3.12+ubuntu`).
	 */
	private static function normalize_comparable_version( string $version, bool $strip_distro_metadata ): string {
		$cleaned = trim( $version );
		if ( $strip_distro_metadata ) {
			$cleaned = trim( (string) preg_replace( '/\+.*\z/', '', $cleaned ) );
		}

		$pattern = $strip_distro_metadata
			? '/\A([0-9]+(?:\.[0-9]+){0,3})(?:[-.~]?(dev|alpha|a|beta|b|rc|pl|p)(?:[.-]?([0-9]+))?(?=$|[-.~+]))?(?:[-~][0-9A-Za-z._-]+)*\z/iD'
			: '/\A([0-9]+(?:\.[0-9]+){0,3})(?:[-.]?(dev|alpha|a|beta|b|rc|pl|p)(?:[.-]?([0-9]+))?)?\z/iD';
		if ( 1 !== preg_match( $pattern, $cleaned, $matches ) ) {
			return '';
		}

		$segments   = array_pad( explode( '.', $matches[1] ), 3, '0' );
		$normalized = implode( '.', $segments );

		$raw_tag = strtolower( $matches[2] ?? '' );
		if ( '' !== $raw_tag ) {
			$tag_map     = array(
				'a'  => 'alpha',
				'b'  => 'beta',
				'p'  => 'pl',
				'pl' => 'pl',
			);
			$tag         = $tag_map[ $raw_tag ] ?? $raw_tag;
			$normalized .= '-' . $tag;
			$tag_number  = $matches[3] ?? '';
			if ( '' !== $tag_number ) {
				$normalized .= '.' . $tag_number;
			}
		}

		return $normalized;
	}
}
