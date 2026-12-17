<?php
/**
 * WordPress-inventory coexistence policy preventing concurrent package authority.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Portability;

use RAN\PackageConnectionEligibility;
use RuntimeException;
use Throwable;

/** Exact WordPress-inventory boundary preventing concurrent package authority. */
final class WpPusherCoexistencePolicy {

	public const WP_PUSHER_PLUGIN = 'wppusher/wppusher.php';

	private const WP_PUSHER_LABEL         = 'WP Pusher';
	private const BOOSTER_PLUGIN          = 'ran-booster/ran-booster.php';
	private const MAX_CONFLICTING_PLUGINS = 16;

	/**
	 * Declared conflicting deployment plugins, always retaining built-in WP Pusher.
	 *
	 * @return non-empty-array<string, string>
	 */
	public static function conflicting_plugins(): array {
		$defaults = array( self::WP_PUSHER_PLUGIN => self::WP_PUSHER_LABEL );
		try {
			$filtered = function_exists( __NAMESPACE__ . '\\apply_filters' ) || function_exists( 'apply_filters' )
				? apply_filters( 'ran_booster_conflicting_plugins', $defaults )
				: $defaults;
		} catch ( Throwable ) {
			return $defaults;
		}
		if ( ! is_array( $filtered ) ) {
			return $defaults;
		}

		$resolved        = $defaults;
		$plugin_file     = dirname( __DIR__, 2 ) . '/ran-booster.php';
		$current_booster = function_exists( __NAMESPACE__ . '\\plugin_basename' ) || function_exists( 'plugin_basename' )
			? str_replace( '\\', '/', plugin_basename( $plugin_file ) )
			: '';
		foreach ( $filtered as $basename => $label ) {
			if ( count( $resolved ) >= self::MAX_CONFLICTING_PLUGINS ) {
				break;
			}
			if ( ! is_string( $basename )
				|| 0 === strcasecmp( $basename, self::WP_PUSHER_PLUGIN )
				|| 0 === strcasecmp( $basename, self::BOOSTER_PLUGIN )
				|| ( '' !== $current_booster && 0 === strcasecmp( $basename, $current_booster ) )
				|| ! PackageConnectionEligibility::is_supported_plugin_file( $basename )
				|| str_contains( $basename, '..' ) ) {
				continue;
			}
			$clean_label = self::valid_label( $label );
			if ( null !== $clean_label ) {
				$resolved[ $basename ] = $clean_label;
			}
		}

		return $resolved;
	}

	/**
	 * Currently site-active or network-active conflicting deployment plugins.
	 *
	 * @return array<string, string>
	 */
	public static function active_conflicts(): array {
		return self::resolve_active_conflicts() ?? array();
	}

	/**
	 * Refuse package mutations while any conflicting deployment plugin is active or inventory cannot be verified.
	 *
	 * @throws RuntimeException When any conflicting deployment plugin is active or inventory cannot be verified.
	 */
	public static function assert_package_mutation_allowed(): void {
		$active = self::resolve_active_conflicts();
		if ( array() === $active ) {
			return;
		}
		$message = match ( true ) {
			null === $active => __( 'Booster package mutations are unavailable because WordPress active plugin state could not be verified.', 'ran-booster' ),
			/* translators: %1$s: conflicting plugin name. */
			1 === count( $active ) => sprintf( __( 'Booster package mutations are unavailable while %1$s is active. Deactivate %1$s before continuing.', 'ran-booster' ), array_values( $active )[0] ),
			/* translators: %s: comma-separated list of active conflicting plugin names. */
			default => sprintf( __( 'Booster package mutations are unavailable while conflicting deployment plugins are active (%s). Deactivate them before continuing.', 'ran-booster' ), implode( ', ', array_values( $active ) ) ),
		};

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		throw new RuntimeException( $message );
	}

	/** Block activation of built-in WP Pusher or any declared conflicting deployment plugin while Booster is active. */
	public static function block_wp_pusher_activation( string $plugin ): void {
		$conflicting = self::conflicting_plugins();
		if ( ! array_key_exists( $plugin, $conflicting ) ) {
			return;
		}
		$message = self::WP_PUSHER_PLUGIN === $plugin
			? __( 'WP Pusher cannot be activated while Booster is active. Keep WP Pusher inactive and use the migration guidance in Booster.', 'ran-booster' )
			/* translators: %1$s: conflicting plugin name. */
			: sprintf( __( '%1$s cannot be activated while Booster is active. Keep %1$s inactive while using Booster.', 'ran-booster' ), $conflicting[ $plugin ] );

		wp_die( esc_html( $message ) );
	}

	/** Whether any conflicting deployment plugin is active or active-plugin state cannot be verified. */
	public static function conflict_active(): bool {
		$active = self::resolve_active_conflicts();

		return null === $active || array() !== $active;
	}

	/**
	 * Resolve active conflicting plugins, or null when WordPress active-plugin state cannot be verified.
	 *
	 * @return array<string, string>|null
	 */
	private static function resolve_active_conflicts(): ?array {
		$site_active    = self::site_active_plugins();
		$network_active = self::network_active_plugins();
		if ( ! is_array( $site_active ) || ! is_array( $network_active ) ) {
			return null;
		}
		$active = array();
		foreach ( self::conflicting_plugins() as $plugin => $label ) {
			if ( in_array( $plugin, $site_active, true ) || array_key_exists( $plugin, $network_active ) ) {
				$active[ $plugin ] = $label;
			}
		}

		return $active;
	}

	private static function valid_label( mixed $label ): ?string {
		if ( ! is_string( $label ) || 0 !== preg_match( '/[\x00-\x1F\x7F\p{C}\x{2028}\x{2029}<>]/u', $label ) ) {
			return null;
		}
		$trimmed = trim( $label );

		return 1 === preg_match( '/\A.{1,80}\z/u', $trimmed ) && 1 === preg_match( '/\S/u', $trimmed ) ? $trimmed : null;
	}

	private static function site_active_plugins(): mixed {
		if ( function_exists( __NAMESPACE__ . '\\get_option' ) ) {
			return get_option( 'active_plugins', array() );
		}

		return function_exists( 'get_option' ) ? \get_option( 'active_plugins', array() ) : array();
	}

	private static function network_active_plugins(): mixed {
		if ( function_exists( __NAMESPACE__ . '\\get_site_option' ) ) {
			return get_site_option( 'active_sitewide_plugins', array() );
		}

		return function_exists( 'get_site_option' ) ? \get_site_option( 'active_sitewide_plugins', array() ) : array();
	}
}
