<?php

declare(strict_types=1);

namespace RAN\Runtime; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- RuntimeSupport resolves its WordPress double from Core's established namespace.

if ( ! function_exists( __NAMESPACE__ . '\\is_multisite' ) ) {
	function is_multisite(): bool {
		return true === ( $GLOBALS['ran_booster_plugin_row_multisite'] ?? false );
	}
}
