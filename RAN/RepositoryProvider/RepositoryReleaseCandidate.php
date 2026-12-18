<?php
/**
 * Bounded value object describing one published release candidate returned by a provider.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;

/**
 * Immutable, validated release candidate metadata for release listing and preflight selection.
 *
 * @internal Core-internal release candidate value object; providers implement RepositoryReleaseSupport instead.
 */
final readonly class RepositoryReleaseCandidate {
	/** Matches Protocol 13 ReleaseVersion::MAX_LENGTH without coupling Provider contracts to the updater package. */
	private const int MAX_VERSION_LENGTH = 100;
	/** Allows an optional leading `v` prefix on a MAX_VERSION_LENGTH tag, matching ReleaseCustodyService::version_from_tag(). */
	private const int MAX_TAG_LENGTH = self::MAX_VERSION_LENGTH + 1;
	private const UTC_PATTERN        = '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?Z\z/D';

	/**
	 * @param list<string> $expected_asset_names
	 * @throws InvalidArgumentException When any release or artifact field violates contract bounds.
	 */
	public function __construct(
		public string $provider_release_id,
		public string $tag,
		public string $version,
		public bool $prerelease,
		public string $published_at,
		public array $expected_asset_names,
		public string $artifact_identity = '',
		public string $artifact_sha256 = '',
		public ?bool $publication_immutable = null,
		public ?bool $provenance_verified = null
	) {
		if ( 1 !== preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $provider_release_id )
			|| 1 !== preg_match( '/\A[^\x00-\x1F\x7F]{1,' . self::MAX_TAG_LENGTH . '}\z/D', $tag )
			|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,' . ( self::MAX_VERSION_LENGTH - 1 ) . '}\z/D', $version )
			|| ! self::valid_utc_timestamp( $published_at )
			|| ! array_is_list( $expected_asset_names )
			|| count( $expected_asset_names ) > 8
			|| ( '' !== $artifact_identity && ( '' === trim( $artifact_identity ) || strlen( $artifact_identity ) > 191 || 1 !== preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $artifact_identity ) ) )
			|| ( '' !== $artifact_sha256 && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $artifact_sha256 ) ) ) {
			throw new InvalidArgumentException( 'The repository release candidate is invalid.' );
		}
		foreach ( $expected_asset_names as $asset_name ) {
			if ( ! is_string( $asset_name )
				|| strlen( $asset_name ) > 220
				|| ! str_ends_with( strtolower( $asset_name ), '.zip' )
				|| 1 === preg_match( '/[\x00-\x20\x7f]/', $asset_name ) ) {
				throw new InvalidArgumentException( 'The repository release candidate is invalid.' );
			}
		}
	}

	private static function valid_utc_timestamp( string $value ): bool {
		return 1 === preg_match( self::UTC_PATTERN, $value, $matches )
			&& checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] )
			&& (int) $matches[4] <= 23
			&& (int) $matches[5] <= 59
			&& (int) $matches[6] <= 59;
	}
}
