<?php

declare(strict_types=1);

/** Test-owned mutable WordPress submenu hook-name resolution fixture. */
function get_plugin_page_hookname( string $plugin_page, string $parent_page ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress fixture signature.
	$resolver = $GLOBALS['ran_booster_test_plugin_page_hookname'] ?? null;
	if ( is_callable( $resolver ) ) {
		$resolved = $resolver( $plugin_page, $parent_page );
		if ( is_string( $resolved ) ) {
			return $resolved;
		}
	}

	return 'ran-booster' === $parent_page
		? 'booster_page_' . $plugin_page
		: 'admin_page_' . $plugin_page;
}
