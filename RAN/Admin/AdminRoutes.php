<?php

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
	public const PROVIDER_TASKS         = array( 'status', 'repositories', 'webhook-receiver' );
	public const PROVIDER_VIEWS         = array( 'overview', 'credentials', 'signing-secrets' );
	public const REPOSITORY_VIEWS       = array( 'status', 'branch', 'releases' );

	/** Provider views that replace the overview with a management card. */
	public const PROVIDER_MANAGEMENT_VIEWS = array( 'credentials', 'signing-secrets' );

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
