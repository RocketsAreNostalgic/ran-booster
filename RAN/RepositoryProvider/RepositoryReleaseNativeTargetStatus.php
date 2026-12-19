<?php
/**
 * Internal Core projection of a native release target's broker registration status.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;
use Throwable;

/**
 * Bounded passive native update target status projection.
 *
 * @internal Core-internal release custody value object; providers implement RepositoryReleaseSupport instead.
 */
final readonly class RepositoryReleaseNativeTargetStatus {
	private const RELATIONSHIPS      = array( '', 'newer', 'same', 'older', 'invalid' );
	private const OUTER_STATUS_KEYS  = array( 'state', 'declaration_accepted', 'hooks_registered', 'code', 'native' );
	private const NATIVE_STATUS_KEYS = array(
		'candidate_header_version',
		'candidate_tag',
		'candidate_validation_code',
		'candidate_version',
		'failure_code',
		'installed_version',
		'last_check',
		'last_native_outcome',
		'offered_release_identity',
		'offered_version',
		'relationship',
	);

	public function __construct(
		public bool $active,
		public string $offered_version = '',
		public string $version_relationship = '',
		public ?int $last_check = null,
		public ?int $next_check = null,
		public string $failure_code = '',
		public string $candidate_code = '',
		public string $candidate_release_tag = '',
		public string $candidate_release_version = '',
		public string $candidate_package_header_version = '',
		public string $candidate_provider_release_id = ''
	) {
		if ( ! in_array( $version_relationship, self::RELATIONSHIPS, true )
			|| ! self::valid_version( $offered_version )
			|| ! self::valid_time( $last_check )
			|| ! self::valid_time( $next_check )
			|| ! self::valid_code( $failure_code )
			|| ! self::valid_code( $candidate_code )
			|| ! self::valid_text( $candidate_release_tag, 100 )
			|| ! self::valid_version( $candidate_release_version )
			|| ! self::valid_version( $candidate_package_header_version )
			|| ! self::valid_text( $candidate_provider_release_id, 191 ) ) {
			throw new InvalidArgumentException( 'The repository release native target status is invalid.' );
		}
		$candidate_values = array(
			$candidate_code,
			$candidate_release_tag,
			$candidate_release_version,
		);
		if ( ( array() !== array_filter( $candidate_values, static fn ( string $value ): bool => '' === $value )
			&& array() !== array_filter( $candidate_values, static fn ( string $value ): bool => '' !== $value ) )
			|| ( '' === $candidate_code && '' !== $candidate_package_header_version )
			|| ( '' !== $candidate_provider_release_id
				&& ( 'release_identity_verified' !== $candidate_code
					|| '' === $candidate_release_tag
					|| '' === $candidate_release_version
					|| '' === $candidate_package_header_version ) ) ) {
			throw new InvalidArgumentException( 'The repository release native target status is invalid.' );
		}
	}

	/**
	 * Validates and projects a neutral release-updater broker status payload.
	 *
	 * @param (callable(string):string)|null $candidate_code_mapper Optional mapper from broker candidate_validation_code to host candidate_code.
	 */
	public static function from_broker_status(
		mixed $outer,
		?callable $candidate_code_mapper = null
	): self {
		if ( ! is_array( $outer )
			|| count( self::OUTER_STATUS_KEYS ) !== count( $outer )
			|| array() !== array_diff_key( $outer, array_flip( self::OUTER_STATUS_KEYS ) ) ) {
			return new self( false, failure_code: 'github_updater_status_unavailable' );
		}
		if ( 'active' !== $outer['state']
			|| true !== $outer['declaration_accepted']
			|| true !== $outer['hooks_registered']
			|| 'target_active' !== $outer['code'] ) {
			if ( 'inactive' === $outer['state'] ) {
				$code = self::broker_code( $outer['code'] );

				return new self(
					false,
					failure_code: '' === $code ? 'github_updater_status_unavailable' : 'github_updater_' . substr( $code, 0, 48 )
				);
			}

			return new self( false );
		}
		$raw_status = $outer['native'];
		if ( ! is_array( $raw_status )
			|| count( self::NATIVE_STATUS_KEYS ) !== count( $raw_status )
			|| array() !== array_diff_key( $raw_status, array_flip( self::NATIVE_STATUS_KEYS ) ) ) {
			return new self( false, failure_code: 'github_updater_status_unavailable' );
		}
		$status = array();
		foreach ( self::NATIVE_STATUS_KEYS as $key ) {
			$status[ $key ] = $raw_status[ $key ];
		}
		if ( ! self::valid_updater_status( $status ) ) {
			return new self( false, failure_code: 'github_updater_status_unavailable' );
		}

		try {
			$candidate = null !== $candidate_code_mapper
				&& is_string( $status['candidate_validation_code'] )
				&& is_string( $status['candidate_tag'] )
				&& is_string( $status['candidate_version'] )
				? array(
					$candidate_code_mapper( $status['candidate_validation_code'] ),
					self::broker_text( $status['candidate_tag'], 100 ),
					self::broker_version( $status['candidate_version'] ),
					self::broker_version( $status['candidate_header_version'] ),
					self::broker_text( $status['offered_release_identity'], 191 ),
				)
				: array( '', '', '', '', '' );

			return new self(
				true,
				self::broker_version( $status['offered_version'] ),
				self::broker_relationship( $status['relationship'] ),
				is_int( $status['last_check'] ) && 0 < $status['last_check'] ? $status['last_check'] : null,
				null,
				self::broker_code( $status['failure_code'] ),
				...$candidate
			);
		} catch ( Throwable ) {
			return new self( false, failure_code: 'github_updater_status_unavailable' );
		}
	}

	/** @param array<string, mixed> $status */
	private static function valid_updater_status( array $status ): bool {
		return ( null === $status['candidate_tag'] || '' !== self::broker_text( $status['candidate_tag'], 100 ) )
			&& ( null === $status['candidate_validation_code'] || '' !== self::broker_code( $status['candidate_validation_code'] ) )
			&& ( null === $status['candidate_version'] || '' !== self::broker_version( $status['candidate_version'] ) )
			&& ( null === $status['candidate_header_version'] || '' !== self::broker_version( $status['candidate_header_version'] ) )
			&& ( null === $status['failure_code'] || '' !== self::broker_code( $status['failure_code'] ) )
			&& ( null === $status['installed_version'] || '' !== self::broker_version( $status['installed_version'] ) )
			&& ( null === $status['last_check'] || ( is_int( $status['last_check'] ) && 0 < $status['last_check'] ) )
			// The selected broker validates the record. This factory only projects offer and check status.
			&& ( null === $status['last_native_outcome'] || is_array( $status['last_native_outcome'] ) )
			&& ( null === $status['offered_version'] || '' !== self::broker_version( $status['offered_version'] ) )
			&& ( null === $status['offered_release_identity'] || '' !== self::broker_text( $status['offered_release_identity'], 191 ) )
			&& ( ( null === $status['offered_version'] ) === ( null === $status['offered_release_identity'] ) )
			&& ( null === $status['relationship'] || '' !== self::broker_relationship( $status['relationship'] ) )
			&& self::valid_candidate_tuple( $status );
	}

	/** @param array<string, mixed> $status */
	private static function valid_candidate_tuple( array $status ): bool {
		$code    = $status['candidate_validation_code'];
		$tag     = $status['candidate_tag'];
		$version = $status['candidate_version'];
		$header  = $status['candidate_header_version'];
		$offered = $status['offered_version'];
		if ( null === $tag || null === $version ) {
			return null === $tag && null === $version && null === $header
				&& ( null === $code || ( 'archive_identity_verified' !== $code && null === $offered ) );
		}
		if ( null === $code ) {
			// Acquisition clears the offer while the completed metadata check remains observable.
			return null === $header && 'newer' === $status['relationship']
				&& ( $version === $offered || ( null === $offered && null !== $status['installed_version'] && null !== $status['last_check'] ) );
		}

		return 'archive_identity_verified' === $code ? null !== $header : null === $offered;
	}

	private static function broker_code( mixed $value ): string {
		return is_string( $value ) && '' !== $value && self::valid_code( $value ) ? $value : '';
	}

	private static function broker_relationship( mixed $value ): string {
		return is_string( $value ) && '' !== $value && in_array( $value, self::RELATIONSHIPS, true ) ? $value : '';
	}

	private static function broker_text( mixed $value, int $maximum_length ): string {
		return is_string( $value ) && '' !== $value && self::valid_text( $value, $maximum_length ) ? $value : '';
	}

	private static function broker_version( mixed $value ): string {
		return is_string( $value ) && '' !== $value && self::valid_version( $value ) ? $value : '';
	}

	private static function valid_time( ?int $value ): bool {
		return null === $value || $value > 0;
	}

	private static function valid_code( string $value ): bool {
		return '' === $value || 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $value );
	}

	private static function valid_version( string $value ): bool {
		return '' === $value || 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $value );
	}

	private static function valid_text( string $value, int $maximum_length ): bool {
		return strlen( $value ) <= $maximum_length && 0 === preg_match( '/[\x00-\x1F\x7F]/', $value );
	}
}
