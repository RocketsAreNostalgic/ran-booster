<?php
/**
 * Network-aware admin URL wrapper retained for webhook management callers.
 *
 * @package RAN\Booster
 */

declare( strict_types = 1 );

namespace RAN\Admin\WebhookManagement;

use RAN\Admin\AdminRoutes;

/** @internal Builds routes for the network-admin-owned webhook management UI. */
final class WebhookManagementAdminUrl {
	public static function for_path( string $path ): string {
		return AdminRoutes::admin_url( $path );
	}
}
