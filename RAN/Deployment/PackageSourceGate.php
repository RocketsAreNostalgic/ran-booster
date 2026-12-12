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
		$host = is_string( $host ) ? strtolower( trim( $host, '[]' ) ) : '';

		return in_array( $host, array( 'localhost', '::1' ), true )
			|| ( str_starts_with( $host, '127.' ) && false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) )
			|| str_ends_with( $host, '.localhost' )
			|| str_ends_with( $host, '.test' )
			|| str_ends_with( $host, '.local' );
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
