<?php
/**
 * Advisory development-environment detector for admin safety warnings.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Deployment\PackageSourceGate;

/**
 * Evaluates loose advisory signals for local-development admin warnings.
 */
final class DevelopmentEnvironmentDetector {

	/**
	 * Loose signals for the advisory "Editing this package's files here?" warning only. The
	 * local-development notice and the source gate read PackageSourceGate::is_development_site().
	 */
	public static function is_likely(): bool {
		if (
			in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
			|| wp_is_development_mode( 'plugin' )
			|| wp_is_development_mode( 'theme' )
			|| ( defined( 'WP_DEBUG' ) && (bool) WP_DEBUG )
		) {
			return true;
		}

		$site_url = wp_parse_url( home_url() );
		if ( ! is_array( $site_url ) ) {
			return false;
		}

		if ( PackageSourceGate::is_local_host( (string) ( $site_url['host'] ?? '' ), local_tlds: array() ) ) {
			return true;
		}

		$port = isset( $site_url['port'] ) ? (int) $site_url['port'] : null;
		if ( null === $port ) {
			return false;
		}

		$scheme       = strtolower( (string) ( $site_url['scheme'] ?? '' ) );
		$default_port = 'https' === $scheme ? 443 : ( 'http' === $scheme ? 80 : null );

		return null === $default_port || $port !== $default_port;
	}
}
