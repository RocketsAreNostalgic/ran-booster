<?php
/**
 * Fixed Booster admin panel/view slugs, route helpers, and network-aware admin URL resolution.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

/**
 * Owns the fixed panel and view slugs of the Booster administration URLs.
 *
 * Each slug is the visible label in lowercase with hyphens, except `support-report`,
 * which keeps its original slug under the label Diagnostic report. Unknown slugs are
 * never mapped to another panel: callers render the not-found result instead.
 */
final class AdminRoutes {

	public const TROUBLESHOOTING_PANELS = array( 'installation', 'diagnostics', 'activity', 'logging', 'support-report' );
	public const PROVIDER_TASKS         = array( 'repositories', 'push-to-deploy' );
	public const PROVIDER_VIEWS         = array( 'overview', 'credentials', 'signing-secrets' );

	/** Provider views that replace the overview with a management card. */
	public const PROVIDER_MANAGEMENT_VIEWS = array( 'credentials', 'signing-secrets' );

	/**
	 * Build a network-aware WordPress admin URL, keeping `admin-post.php` and
	 * `admin-ajax.php` on the site-level `admin_url()` endpoint.
	 */
	public static function admin_url( string $path = 'admin.php' ): string {
		$has_function = static fn ( string $name ): bool => function_exists( __NAMESPACE__ . '\\' . $name ) || function_exists( $name );
		$is_endpoint  = str_starts_with( $path, 'admin-post.php' ) || str_starts_with( $path, 'admin-ajax.php' );
		if ( ! $is_endpoint && $has_function( 'is_multisite' ) && is_multisite() && $has_function( 'network_admin_url' ) ) {
			return network_admin_url( $path );
		}

		return $has_function( 'admin_url' ) ? admin_url( $path ) : $path;
	}

	/** Normalize a 32-hex Activity ID, rejecting control characters and oversized or malformed values. */
	public static function normalize_activity_id( string $value ): ?string {
		if ( strlen( $value ) > 1024 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			return null;
		}
		$normalized = strtolower( trim( $value ) );

		return 1 === preg_match( '/\A[a-f0-9]{32}\z/', $normalized ) ? $normalized : null;
	}

	/** Build a network-aware Booster Activity URL filtered to one validated 32-hex Activity ID. */
	public static function activity_id_url( string $activity_id ): ?string {
		$normalized = self::normalize_activity_id( $activity_id );

		return null === $normalized
			? null
			: self::admin_url() . '?page=ran-booster&tab=troubleshooting&panel=activity&activity_id=' . rawurlencode( $normalized );
	}

	/** Validate an opaque, already unslashed provider ID used in administration. */
	public static function repository_id( mixed $value ): string {
		return is_string( $value )
			&& strlen( $value ) <= 191
			&& '' !== trim( $value )
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $value )
			? $value
			: '';
	}

	/** @internal Resolve a Booster submenu screen hook suffix from WordPress's registered menu title. */
	public static function submenu_hook( string $slug ): string {
		if ( function_exists( 'get_plugin_page_hookname' ) ) {
			$hook = trim( get_plugin_page_hookname( $slug, 'ran-booster' ) );
			if ( '' !== $hook && 'admin_page_' . $slug !== $hook ) {
				return $hook;
			}
		}

		return 'booster_page_' . $slug;
	}
}
