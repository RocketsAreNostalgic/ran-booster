<?php
/**
 * Closed provider failure value object and legacy HTTP-code mapping.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;
use RAN\UpdaterSupport\V1\FailureText;
use Throwable;

/**
 * Why a provider operation failed: one closed reason and typed facts, never text.
 *
 * Providers have no logger and never write to the administrator. Core chooses the copy and does the logging.
 * The reason is validated against a closed vocabulary, so a bad value is a programming error in the provider.
 */
final readonly class ProviderFailure {

	private const CREDENTIAL = array( 'credential_missing', 'credential_store_unavailable', 'credential_format_invalid', 'credential_rejected', 'credential_expired', 'permission_denied' );
	private const RATE       = array( 'rate_limited', 'rate_limited_secondary' );
	private const LOCATION   = array( 'repository_not_found_or_no_access', 'repository_not_found', 'ref_not_found', 'owner_not_found', 'repository_identity_changed', 'repository_no_default_branch' );
	private const TRANSPORT  = array( 'http_timeout', 'dns_failed', 'tls_failed', 'blocked_by_site', 'redirect_blocked', 'transport_other' );
	private const HTTP       = array( 'plan_feature_unavailable', 'http_4xx_other', 'http_5xx', 'response_invalid', 'response_too_large' );
	private const SITE       = array( 'site_filesystem_unsupported', 'site_zip_unavailable', 'operation_superseded' );

	/** Closed release-domain rejection reasons carried by RepositoryReleaseRejected. */
	public const RELEASE_REASONS = array(
		'no_releases',
		'release_invalid',
		'release_changed',
		'release_incompatible',
		'cleanup_failed',
		'package_asset_missing',
		'package_asset_ambiguous',
		'digest_missing',
		'download_digest_mismatch',
		'download_size_mismatch',
		'package_archive_unreadable',
		'package_zip_extension_unavailable',
		'package_archive_size_invalid',
		'package_archive_too_large',
		'package_archive_path_unsafe',
		'package_archive_path_duplicate',
		'package_archive_root_invalid',
		'package_archive_entry_duplicate',
		'package_archive_entry_limit',
		'package_type_mismatch',
		'package_identity_mismatch',
		'release_identity_mismatch',
		'release_version_invalid',
		'release_version_mismatch',
		'package_header_missing',
		'package_header_invalid',
		'package_header_ambiguous',
		'package_update_uri_missing',
		'package_update_uri_invalid',
		'package_compatibility_missing',
		'package_compatibility_invalid',
		'archive_php_requirement_incompatible',
		'archive_wordpress_requirement_incompatible',
	);

	/** Every reason a request, release listing or inspection read may report. */
	public const REQUEST_REASONS = array(
		...self::CREDENTIAL,
		...self::RATE,
		...self::LOCATION,
		...self::TRANSPORT,
		...self::HTTP,
		...self::SITE,
	);

	/** The whole closed vocabulary. */
	public const REASONS = array( ...self::REQUEST_REASONS, ...self::RELEASE_REASONS );

	/** The reasons a saved-credential check may report. */
	public const CREDENTIAL_CHECK_REASONS = array( ...self::CREDENTIAL, ...self::RATE, ...self::TRANSPORT, ...self::HTTP );

	/** The legacy HTTP-like code of a request failure and the reason Core derives from it. */
	private const LEGACY_REASONS = array(
		301 => 'redirect_blocked',
		302 => 'redirect_blocked',
		303 => 'redirect_blocked',
		307 => 'redirect_blocked',
		308 => 'redirect_blocked',
		400 => 'http_4xx_other',
		401 => 'credential_rejected',
		402 => 'plan_feature_unavailable',
		403 => 'permission_denied',
		404 => 'repository_not_found_or_no_access',
		408 => 'http_timeout',
		409 => 'http_4xx_other',
		410 => 'ref_not_found',
		413 => 'response_too_large',
		422 => 'http_4xx_other',
		429 => 'rate_limited',
		451 => 'http_4xx_other',
		500 => 'http_5xx',
		502 => 'http_5xx',
		503 => 'http_5xx',
		504 => 'transport_other',
	);

	public ?int $http_status;
	public ?int $retry_after;
	public ?int $reset_at;
	public ?string $credential_expires_at;
	public ?string $source_code;

	/**
	 * @param string      $reason                Required closed reason id.
	 * @param int|null    $http_status           The host's status, 100 to 599.
	 * @param int|null    $retry_after           Whole seconds, 1 to 86400.
	 * @param int|null    $reset_at              Unix timestamp the limit resets.
	 * @param string|null $credential_expires_at UTC `Y-m-d\TH:i:s\Z`.
	 * @param mixed       $source_code           Optional untrusted diagnostic identifier.
	 * @throws InvalidArgumentException For an unknown reason or a value out of range.
	 */
	public function __construct(
		public string $reason,
		?int $http_status = null,
		?int $retry_after = null,
		?int $reset_at = null,
		?string $credential_expires_at = null,
		mixed $source_code = null
	) {
		if ( ! in_array( $reason, self::REASONS, true )
			|| ( null !== $http_status && ( $http_status < 100 || $http_status > 599 ) )
			|| ( null !== $retry_after && ( $retry_after < 1 || $retry_after > 86400 ) )
			|| ( null !== $reset_at && $reset_at < 1 )
			|| ( null !== $credential_expires_at && 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $credential_expires_at ) )
		) {
			throw new InvalidArgumentException( 'The provider failure is not valid.' );
		}

		$this->http_status           = $http_status;
		$this->retry_after           = $retry_after;
		$this->reset_at              = $reset_at;
		$this->credential_expires_at = $credential_expires_at;
		$this->source_code           = self::normalize_source_code( $source_code );
	}

	/** Screen the whole original diagnostic without converting or modifying it. */
	public static function normalize_source_code( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > 64
			|| 1 !== preg_match( '/\A[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*\z/D', $value )
			|| FailureText::identifier( $value ) !== $value
			|| FailureText::strict( $value, 64 ) !== $value
		) {
			return null;
		}

		return $value;
	}

	/**
	 * The failure when its reason belongs to a group the receiving carrier accepts, otherwise null.
	 *
	 * @param list<string> $accepted
	 */
	public static function within( ?self $failure, array $accepted ): ?self {
		return null !== $failure && in_array( $failure->reason, $accepted, true ) ? $failure : null;
	}

	/** The failure a provider attached to a carrier exception, or null. */
	public static function carried( Throwable $failure ): ?self {
		return match ( true ) {
			$failure instanceof ProviderRequestFailed,
			$failure instanceof RepositoryReleaseRejected => $failure->failure,
			default => null,
		};
	}

	/** The carried failure, else the reason Core derives from a request exception's legacy code, else null. */
	public static function from_throwable( Throwable $failure ): ?self {
		$carried = self::carried( $failure );
		if ( null !== $carried ) {
			return $carried;
		}

		$code = $failure->getCode();

		return is_int( $code ) && isset( self::LEGACY_REASONS[ $code ] ) ? new self( self::LEGACY_REASONS[ $code ], $code ) : null;
	}

	/**
	 * Display facts for a rate limit: the provider's label and when to try again, as a Unix time.
	 * The reset time wins when it falls within a day; otherwise the retry delay counts from $now.
	 * Null when this failure is not a rate limit; a null time when the provider gave none.
	 *
	 * @return array{provider:string,retry_at:int|null}|null
	 */
	public function rate_limit( string $provider_label, int $now ): ?array {
		if ( ! in_array( $this->reason, self::RATE, true ) ) {
			return null;
		}
		$retry_at = null !== $this->reset_at && $this->reset_at > $now && $this->reset_at <= $now + 86400
			? $this->reset_at
			: ( null !== $this->retry_after ? $now + $this->retry_after : null );

		return array(
			'provider' => $provider_label,
			'retry_at' => $retry_at,
		);
	}

	/**
	 * The server sentence for rate-limit facts. The server cannot know the visitor's time zone, so it
	 * counts minutes; browser surfaces format the same Unix time on the visitor's clock instead.
	 *
	 * @param array{provider?:mixed,retry_at?:mixed}|null $rate_limit Facts from rate_limit().
	 */
	public static function rate_limit_message( ?array $rate_limit, ?int $now = null ): string {
		$provider = is_string( $rate_limit['provider'] ?? null ) && '' !== $rate_limit['provider']
			? $rate_limit['provider']
			: __( 'The Git provider', 'ran-booster' );
		$minutes  = self::minutes_until( $rate_limit['retry_at'] ?? null, $now ?? time() );
		if ( null !== $minutes ) {
			return sprintf(
				/* translators: 1: Git provider name, such as GitHub. 2: Whole minutes until the provider allows lookups again. */
				_n( '%1$s is limiting lookups from this site. Try again in about %2$d minute.', '%1$s is limiting lookups from this site. Try again in about %2$d minutes.', $minutes, 'ran-booster' ),
				$provider,
				$minutes
			);
		}

		/* translators: %s: Git provider name, such as GitHub. */
		return sprintf( __( '%s is limiting lookups from this site. Try again later.', 'ran-booster' ), $provider );
	}

	/**
	 * The server sentence as notice HTML. A usable retry time is printed inside <time datetime>, so the
	 * shared script can show it on the visitor's clock; without JavaScript the minutes stay.
	 *
	 * @param array{provider?:mixed,retry_at?:mixed}|null $rate_limit Facts from rate_limit().
	 */
	public static function rate_limit_html( ?array $rate_limit, ?int $now = null ): string {
		$now    ??= time();
		$text     = esc_html( self::rate_limit_message( $rate_limit, $now ) );
		$retry_at = $rate_limit['retry_at'] ?? null;
		if ( ! is_int( $retry_at ) || null === self::minutes_until( $retry_at, $now ) ) {
			return $text;
		}
		$provider = is_string( $rate_limit['provider'] ?? null ) ? $rate_limit['provider'] : '';

		return '<time datetime="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $retry_at ) ) . '" data-ran-booster-rate-limit="' . esc_attr( $provider ) . '">' . $text . '</time>';
	}

	/** Whole minutes, rounded up, until a retry time within the next day; otherwise null. */
	private static function minutes_until( mixed $retry_at, int $now ): ?int {
		return is_int( $retry_at ) && $retry_at > $now && $retry_at <= $now + 86400 ? (int) ceil( ( $retry_at - $now ) / 60 ) : null;
	}

	/** Whether a retry later may succeed without any change by the administrator. */
	public function is_transient(): bool {
		return in_array( $this->reason, array( ...self::RATE, ...self::TRANSPORT, 'http_5xx', 'credential_store_unavailable' ), true );
	}

	/**
	 * @param array<string, mixed> $data
	 * @throws \LogicException Always: a failure is only valid through its constructor.
	 */
	public function __unserialize( array $data ): void {
		unset( $data );
		throw new \LogicException( 'A provider failure cannot be unserialized.' );
	}

	/** The integer code a host that predates the carrier reads: the status, else the reason's default. */
	public function legacy_code(): int {
		return $this->http_status ?? match ( true ) {
			in_array( $this->reason, array( 'credential_missing', 'credential_format_invalid', 'credential_rejected', 'credential_expired' ), true ) => 401,
			'plan_feature_unavailable' === $this->reason => 402,
			'permission_denied' === $this->reason => 403,
			in_array( $this->reason, array( 'repository_not_found_or_no_access', 'repository_not_found', 'ref_not_found', 'owner_not_found' ), true ) => 404,
			in_array( $this->reason, array( 'repository_identity_changed', 'operation_superseded' ), true ) => 409,
			'response_too_large' === $this->reason => 413,
			'repository_no_default_branch' === $this->reason => 422,
			in_array( $this->reason, self::RATE, true ) => 429,
			in_array( $this->reason, array( 'http_5xx', 'response_invalid' ), true ) => 502,
			in_array( $this->reason, self::TRANSPORT, true ) => 504,
			default => 503,
		};
	}

	/** The deployment attempt outcome code for this reason. */
	public function deployment_outcome_code(): string {
		return match ( true ) {
			in_array( $this->reason, array( 'credential_missing', 'credential_format_invalid' ), true ) => 'provider_request_invalid',
			'credential_store_unavailable' === $this->reason => 'provider_credential_unavailable',
			in_array( $this->reason, self::CREDENTIAL, true ) && 'permission_denied' !== $this->reason => 'provider_credential_rejected',
			'repository_identity_changed' === $this->reason => 'provider_repository_changed',
			'redirect_blocked' === $this->reason => 'provider_redirected',
			'site_filesystem_unsupported' === $this->reason => 'deployment_filesystem_unsupported',
			'site_zip_unavailable' === $this->reason => 'deployment_zip_extension_missing',
			'permission_denied' === $this->reason => 'provider_access_denied',
			in_array( $this->reason, array( 'repository_not_found_or_no_access', 'repository_not_found', 'owner_not_found' ), true ) => 'provider_repository_missing',
			in_array( $this->reason, array( 'ref_not_found', 'repository_no_default_branch' ), true ) => 'provider_reference_unavailable',
			in_array( $this->reason, self::RATE, true ) => 'provider_rate_limited',
			in_array( $this->reason, self::TRANSPORT, true ), in_array( $this->reason, array( 'http_5xx', 'response_invalid', 'response_too_large' ), true ) => 'provider_unavailable',
			'plan_feature_unavailable' === $this->reason => 'provider_plan_feature_unavailable',
			'http_4xx_other' === $this->reason => 'provider_request_invalid',
			default => 'provider_failed',
		};
	}

	/** The one Core sentence for this failure. Typed facts are rendered as text; provider text is never part of it. */
	public function message(): string {
		$message = match ( $this->reason ) {
			'credential_missing' => __( 'No credential is saved for this request.', 'ran-booster' ),
			'credential_store_unavailable' => __( 'Booster could not read the saved credential.', 'ran-booster' ),
			'credential_format_invalid' => __( 'The saved credential is not in a format the provider accepts.', 'ran-booster' ),
			'credential_rejected' => __( 'The Git provider rejected the credential.', 'ran-booster' ),
			'credential_expired' => $this->expired_message(),
			'permission_denied' => __( 'The credential lacks permission for this request.', 'ran-booster' ),
			'rate_limited' => __( 'The Git provider rate limit has been reached.', 'ran-booster' ),
			'rate_limited_secondary' => __( 'The Git provider is throttling requests.', 'ran-booster' ),
			'repository_not_found_or_no_access' => __( 'The repository was not found, or the credential cannot access it.', 'ran-booster' ),
			'repository_not_found' => __( 'The repository does not exist.', 'ran-booster' ),
			'ref_not_found' => __( 'The requested revision is not available.', 'ran-booster' ),
			'owner_not_found' => __( 'The repository owner could not be found.', 'ran-booster' ),
			'repository_identity_changed' => __( 'The repository changed identity. Review the package source.', 'ran-booster' ),
			'repository_no_default_branch' => __( 'The repository has no default branch.', 'ran-booster' ),
			'http_timeout' => __( 'The Git provider took too long to respond.', 'ran-booster' ),
			'dns_failed' => __( 'This site could not look up the Git provider host.', 'ran-booster' ),
			'tls_failed' => __( 'This site could not make a secure connection to the Git provider.', 'ran-booster' ),
			'blocked_by_site' => __( 'This site blocks outbound requests to the Git provider.', 'ran-booster' ),
			'redirect_blocked' => __( 'The Git provider redirected the request somewhere that is not allowed.', 'ran-booster' ),
			'transport_other' => __( 'The Git provider could not be reached.', 'ran-booster' ),
			'plan_feature_unavailable' => __( 'The Git provider plan does not include this feature.', 'ran-booster' ),
			'http_4xx_other' => __( 'The Git provider refused the request.', 'ran-booster' ),
			'http_5xx' => __( 'The Git provider reported an error.', 'ran-booster' ),
			'response_invalid' => __( 'The Git provider returned an invalid response.', 'ran-booster' ),
			'response_too_large' => __( 'The Git provider returned too much data.', 'ran-booster' ),
			'site_filesystem_unsupported' => __( 'This site’s filesystem method does not support the operation.', 'ran-booster' ),
			'site_zip_unavailable' => __( 'This server cannot read ZIP packages.', 'ran-booster' ),
			'operation_superseded' => __( 'A newer operation replaced this one.', 'ran-booster' ),
			'no_releases' => __( 'No published release was found for this track.', 'ran-booster' ),
			'release_invalid' => __( 'The release could not be validated.', 'ran-booster' ),
			'release_changed' => __( 'The release changed after it was inspected.', 'ran-booster' ),
			'cleanup_failed' => __( 'Booster could not clean up the downloaded release archive.', 'ran-booster' ),
			'package_asset_missing' => __( 'The published release has no qualifying ZIP asset.', 'ran-booster' ),
			'package_asset_ambiguous' => __( 'The published release has multiple qualifying ZIP assets.', 'ran-booster' ),
			'digest_missing' => __( 'The published release ZIP has no published digest.', 'ran-booster' ),
			'download_digest_mismatch' => __( 'The downloaded release ZIP did not match its published digest.', 'ran-booster' ),
			'download_size_mismatch' => __( 'The downloaded release ZIP did not match its published size.', 'ran-booster' ),
			'package_archive_unreadable' => __( 'The published release archive could not be read.', 'ran-booster' ),
			'package_zip_extension_unavailable' => __( 'This server cannot read ZIP packages.', 'ran-booster' ),
			'package_archive_size_invalid' => __( 'The published release archive size is invalid.', 'ran-booster' ),
			'package_archive_too_large' => __( 'The published release archive exceeds the configured size limit.', 'ran-booster' ),
			'package_archive_path_unsafe' => __( 'The published release archive contains an unsafe path.', 'ran-booster' ),
			'package_archive_path_duplicate' => __( 'The published release archive contains duplicate paths.', 'ran-booster' ),
			'package_archive_root_invalid' => __( 'The published release archive does not contain a single root directory.', 'ran-booster' ),
			'package_archive_entry_duplicate' => __( 'The published release archive contains duplicate entries.', 'ran-booster' ),
			'package_archive_entry_limit' => __( 'The published release archive contains too many entries.', 'ran-booster' ),
			'package_type_mismatch' => __( 'The published release archive contains a different WordPress package type.', 'ran-booster' ),
			'package_identity_mismatch' => __( 'The published release package identity does not match this target.', 'ran-booster' ),
			'release_identity_mismatch' => __( 'The published release identity does not match the inspected candidate.', 'ran-booster' ),
			'release_version_invalid' => __( 'The published release tag does not contain a valid version.', 'ran-booster' ),
			'release_version_mismatch' => __( 'The packaged Version header does not match the release tag.', 'ran-booster' ),
			'package_header_missing' => __( 'The published release archive is missing its WordPress package header.', 'ran-booster' ),
			'package_header_invalid' => __( 'The published release archive has an invalid WordPress package header.', 'ran-booster' ),
			'package_header_ambiguous' => __( 'The published release archive contains more than one WordPress package header.', 'ran-booster' ),
			'package_update_uri_missing' => __( 'The published release archive is missing its Update URI header.', 'ran-booster' ),
			'package_update_uri_invalid' => __( 'The published release Update URI header does not match this repository.', 'ran-booster' ),
			'package_compatibility_missing' => __( 'The published release is missing required compatibility headers.', 'ran-booster' ),
			'package_compatibility_invalid' => __( 'The published release is not compatible with this site.', 'ran-booster' ),
			'archive_php_requirement_incompatible' => __( 'The published release requires a different PHP version.', 'ran-booster' ),
			'archive_wordpress_requirement_incompatible' => __( 'The published release requires a different WordPress version.', 'ran-booster' ),
			default => __( 'The release is not a compatible package.', 'ran-booster' ),
		};

		$retry = in_array( $this->reason, self::RATE, true ) ? $this->retry_message() : '';

		return '' === $retry ? $message : $message . ' ' . $retry;
	}

	private function expired_message(): string {
		if ( null === $this->credential_expires_at ) {
			return __( 'The credential has expired.', 'ran-booster' );
		}

		/* translators: %s: date the credential expired, for example 2026-01-31. */
		return sprintf( __( 'The credential expired on %s.', 'ran-booster' ), substr( $this->credential_expires_at, 0, 10 ) );
	}

	private function retry_message(): string {
		$now      = time();
		$retry_at = $this->rate_limit( '', $now )['retry_at'] ?? null;
		$minutes  = self::minutes_until( $retry_at, $now );
		if ( null === $minutes || null === $retry_at ) {
			return '';
		}
		if ( $retry_at - $now < 60 ) {
			return __( 'Try again in less than a minute.', 'ran-booster' );
		}

		/* translators: %d: whole minutes until the request may be retried. */
		return sprintf( _n( 'Try again in about %d minute.', 'Try again in about %d minutes.', $minutes, 'ran-booster' ), $minutes );
	}
}
