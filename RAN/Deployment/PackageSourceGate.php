<?php
/**
 * Site-level Branch source pause gate for package installs, links, and updates.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageSource;
use RAN\Settings\GeneralPreferenceStore;

/**
 * The one answer every install and update path reads before acting on a branch source.
 *
 * A development site gates nothing. Any other site pauses branch sources until
 * RAN_BOOSTER_ALLOW_BRANCH_SOURCES or the saved branch setting allows them. The
 * saved setting is bound to this site's address, so a database copied to another
 * address arrives paused. Published releases (Stable and Preview) and Booster's
 * own updates are never paused by this gate.
 */
final class PackageSourceGate {

	/** @var array<string, true> Overrides whose unreadable state this request has already logged. */
	private static array $logged_unreadable = array();

	/**
	 * Classify whether a raw URL host is local/loopback, ends with one of the
	 * caller's local-only TLDs, or (when requested) is a non-public IP literal.
	 *
	 * Pure string/IP classification with no WordPress runtime dependency so
	 * Deployment, Extension, and Admin callers share one normalized rule.
	 *
	 * @param list<string> $local_tlds Trailing-dot-free lowercase TLD suffixes (e.g. '.local', '.test').
	 */
	public static function is_local_host(
		string $raw_host,
		array $local_tlds = array( '.local', '.test' ),
		bool $include_non_public_ips = false
	): bool {
		$host = rtrim( strtolower( trim( $raw_host ) ), '.' );
		$ip   = trim( $host, '[]' );
		if ( '' === $ip ) {
			return false;
		}
		if ( 'localhost' === $ip || str_ends_with( $host, '.localhost' ) ) {
			return true;
		}
		foreach ( $local_tlds as $tld ) {
			if ( str_ends_with( $host, $tld ) ) {
				return true;
			}
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}
		if ( $include_non_public_ips ) {
			return ( 4 === strlen( $packed ) && 100 === ord( $packed[0] ) && 0x40 === ( ord( $packed[1] ) & 0xC0 ) )
				|| false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}

		return 4 === strlen( $packed )
			? 127 === ord( $packed[0] )
			: "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x01" === $packed
				|| ( str_starts_with( $packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" ) && 127 === ord( $packed[12] ) );
	}

	/**
	 * An environment type set explicitly, through the WP_ENVIRONMENT_TYPE constant or
	 * environment variable that wp_get_environment_type() reads, decides alone: only local
	 * or development counts, so production or staging overrides the host. With neither
	 * set, WordPress reports production by default and a loopback, .localhost, .test or
	 * .local home host counts instead.
	 */
	public static function is_development_site(): bool {
		if ( defined( 'WP_ENVIRONMENT_TYPE' ) || false !== getenv( 'WP_ENVIRONMENT_TYPE' ) ) {
			return in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) && self::is_local_host( $host );
	}

	/**
	 * @param 'branch_sources' $override Which override to read.
	 * @param bool $fresh Read the saved setting past this request's option cache; a mutation fence passes true.
	 */
	public static function allows( string $override, bool $fresh = false ): bool {
		if ( self::is_development_site() ) {
			return true;
		}
		// The constant wins over the saved value, so a fence never needs the database when it is set.
		$constant = 'RAN_BOOSTER_ALLOW_' . strtoupper( $override );
		if ( defined( $constant ) ) {
			return true === constant( $constant );
		}
		try {
			return true === ( new GeneralPreferenceStore() )->projection( $fresh )[ $override ]['value'];
		} catch ( \RuntimeException $failure ) {
			if ( ! isset( self::$logged_unreadable[ $override ] ) ) {
				self::$logged_unreadable[ $override ] = true;
				BoosterLogger::log_exception(
					'Package source setting unreadable; paused.',
					$failure,
					array(
						'source' => $override,
						'state'  => 'paused',
					)
				);
			}
			return false;
		}
	}

	/**
	 * Whether this managed package is paused here. A Disabled package never counts,
	 * and published releases are never paused by this gate.
	 */
	public static function pauses_package( Package $package ): bool {
		if ( DeploymentPolicy::DISABLED === $package->get_deployment_policy() ) {
			return false;
		}
		return PackageSource::BRANCH === $package->get_source() && self::pauses( PackageSource::BRANCH );
	}

	public static function pauses( PackageSource $source, bool $fresh = false ): bool {
		return PackageSource::BRANCH === $source && ! self::allows( 'branch_sources', $fresh );
	}

	/**
	 * Throw a DeploymentCheckFailure when the requested package source is paused.
	 *
	 * @throws DeploymentCheckFailure When the source is paused by site configuration.
	 */
	public static function assert_allowed( PackageSource $source, bool $fresh = false ): void {
		if ( self::pauses( $source, $fresh ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
			throw new DeploymentCheckFailure( DeploymentOutcome::CODE_SOURCE_PAUSED, 'Updates are paused by a site setting.' );
		}
	}
}
