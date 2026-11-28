<?php

declare(strict_types=1);

namespace RAN\Admin;

use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;

/** Reads the newer release a past check observed, from its Activity facts; never an update offer. */
final class PastReleaseObservation {

	/**
	 * @param array<string, mixed> $record An Activity row whose check established a result.
	 * @return array{version: string, at: string}|null
	 */
	public static function from_record( array $record, string $installed_version = '' ): ?array {
		$encoded = $record['facts'] ?? null;
		$facts   = is_string( $encoded ) && strlen( $encoded ) <= 4096 ? json_decode( $encoded, true ) : null;
		$version = is_array( $facts ) ? ( $facts['candidate_version'] ?? null ) : null;
		$at      = $record['sort_at'] ?? null;
		$valid   = is_string( $version ) && class_exists( ReleaseVersion::class, false )
			&& ( '' === $installed_version
				? null !== ReleaseVersion::normalize_header( $version )
				: ReleaseVersion::RELATIONSHIP_NEWER === ReleaseVersion::relationship( $version, $installed_version ) );
		if ( ! is_array( $facts ) || 'newer' !== ( $facts['relationship'] ?? null ) || ! $valid || ! is_string( $at ) || '' === $at ) {
			return null;
		}

		return array(
			'version' => $version,
			'at'      => $at,
		);
	}
}
