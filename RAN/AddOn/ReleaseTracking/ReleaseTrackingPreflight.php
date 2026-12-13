<?php
/**
 * Bounded value object representing a read-only release artifact preflight result.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use RAN\RepositoryProvider\ProviderFailure;
use RAN\UpdaterSupport\V1\PackageDirectory;
use InvalidArgumentException;

/**
 * Bounded result of a read-only repository release artifact preflight.
 */
final readonly class ReleaseTrackingPreflight {

	public const READY                      = 'ready';
	public const RELEASE_UNAVAILABLE        = 'release_unavailable';
	public const INVALID_RELEASE_ASSETS     = 'invalid_release_assets';
	public const PREFLIGHT_UNAVAILABLE      = 'preflight_unavailable';
	public const RELEASE_VERSION_MISMATCH   = 'release_version_mismatch';
	public const RELEASE_HEADER_MISSING     = 'release_header_missing';
	public const RELEASE_HEADER_INVALID     = 'release_header_invalid';
	public const RELEASE_ARCHIVE_UNREADABLE = 'release_archive_unreadable';

	public const int MAX_REJECTION_REASONS = 16;

	private string $reason_code;

	/** @var list<string> */
	private array $rejection_reasons;

	/**
	 * @param list<string> $rejection_reasons Ordered closed rejection reason codes from one check.
	 */
	public function __construct(
		private string $code,
		private string $package_root,
		private string $latest_version = '',
		private string $release_url = '',
		private string $release_tag = '',
		private string $package_header_version = '',
		private string $version_relationship = '',
		string $reason_code = '',
		private string $detail = '',
		private string $release_identity = '',
		public string $artifact_identity = '',
		public string $artifact_sha256 = '',
		array $rejection_reasons = array()
	) {
		$allowed_reasons    = self::reason_codes();
		$normalized_reasons = array();
		if ( '' !== $reason_code ) {
			if ( ! in_array( $reason_code, $allowed_reasons, true ) ) {
				throw new InvalidArgumentException( 'Release tracking preflight is invalid.' );
			}
			$normalized_reasons[] = $reason_code;
		}
		foreach ( $rejection_reasons as $candidate_reason ) {
			if ( ! is_string( $candidate_reason ) || ! in_array( $candidate_reason, $allowed_reasons, true ) ) {
				throw new InvalidArgumentException( 'Release tracking preflight is invalid.' );
			}
			if ( ! in_array( $candidate_reason, $normalized_reasons, true ) && count( $normalized_reasons ) < self::MAX_REJECTION_REASONS ) {
				$normalized_reasons[] = $candidate_reason;
			}
		}
		$this->rejection_reasons = $normalized_reasons;
		$this->reason_code       = '' !== $reason_code ? $reason_code : ( $normalized_reasons[0] ?? '' );

		if ( ! in_array(
			$this->code,
			array(
				self::READY,
				self::RELEASE_UNAVAILABLE,
				self::INVALID_RELEASE_ASSETS,
				self::PREFLIGHT_UNAVAILABLE,
				self::RELEASE_VERSION_MISMATCH,
				self::RELEASE_HEADER_MISSING,
				self::RELEASE_HEADER_INVALID,
				self::RELEASE_ARCHIVE_UNREADABLE,
			),
			true
		) || ! PackageDirectory::is_valid_name( $this->package_root )

			|| strlen( $this->latest_version ) > 64

			|| strlen( $this->release_url ) > 512

			|| strlen( $this->release_tag ) > 128

			|| strlen( $this->release_identity ) > 191

			|| strlen( $this->package_header_version ) > 64

			|| ! in_array( $this->version_relationship, array( '', 'newer', 'same', 'older', 'invalid' ), true )

			|| ( self::READY === $this->code && '' !== $this->detail
				? 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $this->detail )
				: self::detail( $this->detail ) !== $this->detail )

			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $this->release_tag . $this->package_header_version . $this->release_identity )

			|| ( '' !== $this->artifact_identity && ( '' === trim( $this->artifact_identity ) || strlen( $this->artifact_identity ) > 191 || 1 !== preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $this->artifact_identity ) ) )

			|| ( '' !== $this->artifact_sha256 && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $this->artifact_sha256 ) )

			|| ( '' !== $this->release_url && ! $this->valid_release_url( $this->release_url ) ) ) {
			throw new InvalidArgumentException( 'Release tracking preflight is invalid.' );
		}
	}

	public function code(): string {
		return $this->code;
	}

	public function reason_code(): string {
		return $this->reason_code;
	}

	/**
	 * Ordered closed rejection reason codes collected from one release check.
	 *
	 * @return list<string>
	 */
	public function rejection_reasons(): array {
		return $this->rejection_reasons;
	}

	public function ready(): bool {
		return self::READY === $this->code;
	}


	public function package_root(): string {

		return $this->package_root;
	}


	public function latest_version(): string {

		return $this->latest_version;
	}


	public function release_url(): string {

		return $this->release_url;
	}


	public function release_tag(): string {

		return $this->release_tag;
	}


	public function package_header_version(): string {

		return $this->package_header_version;
	}


	/** The provider's identity of the inspected release, which a switch installs. */
	public function release_identity(): string {
		return $this->release_identity;
	}

	public function version_relationship(): string {

		return $this->version_relationship;
	}

	/** On a ready fallback this is the version skipped by inspection. */
	public function detail_text(): string {

		return $this->detail;
	}

	/**
	 * The one rule for the short fact a reason may carry (a release tag or file path): at most 120 letters,
	 * digits, spaces and . _ ~ : , / -. Only characters that survive a redirect query string unencoded are
	 * allowed (a + would read back as a space, and & # % " would break it), so the signed notice cannot
	 * vanish. Anything else becomes empty, so the message falls back to its generic text.
	 */
	public static function detail( string $value ): string {
		return 1 === preg_match( '/\A[A-Za-z0-9 ._~:,\/-]{1,120}\z/D', $value ) ? $value : '';
	}

	/**
	 * Filter, deduplicate, and bound closed rejection reason codes while preserving order.
	 *
	 * @param array<array-key, mixed> $reasons
	 * @param list<string>|null       $allowed Optional narrower allowlist (defaults to self::reason_codes()).
	 * @return list<string>
	 */
	public static function filter_rejection_reasons( array $reasons, string $primary = '', ?array $allowed = null ): array {
		$allowed_reasons = $allowed ?? self::reason_codes();
		$normalized      = array();
		$seen            = array();
		$candidates      = '' !== $primary ? array( $primary, ...$reasons ) : $reasons;
		foreach ( $candidates as $candidate ) {
			if ( ! is_string( $candidate ) || '' === $candidate || isset( $seen[ $candidate ] ) || ! in_array( $candidate, $allowed_reasons, true ) ) {
				continue;
			}
			$seen[ $candidate ] = true;
			$normalized[]       = $candidate;
			if ( self::MAX_REJECTION_REASONS === count( $normalized ) ) {
				break;
			}
		}

		return $normalized;
	}

	/** @return list<string> */
	public static function reason_codes(): array {
		return array(
			'provider_unavailable',
			...ProviderFailure::REQUEST_REASONS,
			'operation_in_progress',
			'no_releases',
			'invalid_release',
			'release_identity_mismatch',
			'release_incompatible',
			'digest_missing',
			'download_digest_mismatch',
			'download_size_mismatch',
			'package_asset_missing',
			'package_asset_ambiguous',
			'package_type_mismatch',
			'package_identity_mismatch',
			'release_version_mismatch',
			'package_header_missing',
			'package_header_invalid',
			'package_archive_unreadable',
			'package_zip_extension_unavailable',
			'package_archive_size_invalid',
			'package_archive_too_large',
			'package_archive_path_unsafe',
			'package_archive_path_duplicate',
			'package_archive_root_invalid',
			'package_archive_entry_duplicate',
			'package_archive_entry_limit',
			'release_version_invalid',
			'package_update_uri_missing',
			'package_update_uri_invalid',
			'package_compatibility_missing',
			'package_compatibility_invalid',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
			'package_header_ambiguous',
		);
	}

	private function valid_release_url( string $url ): bool {
		if ( 1 === preg_match( '/[\x00-\x20\x7F]/', $url )
			|| false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}

		$parts = function_exists( 'wp_parse_url' )
			? wp_parse_url( $url )
			: parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- This value object is also exercised without a WordPress bootstrap.

		return is_array( $parts )
			&& 'https' === ( $parts['scheme'] ?? null )
			&& is_string( $parts['host'] ?? null )
			&& '' !== $parts['host']
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& is_string( $parts['path'] ?? null )
			&& str_starts_with( $parts['path'], '/' );
	}
}
