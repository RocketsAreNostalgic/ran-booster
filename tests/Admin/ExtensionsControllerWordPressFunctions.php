<?php

declare(strict_types=1);

namespace RAN\Admin;

/**
 * @return array<string, array<string, mixed>>
 */
function get_plugins(): array {
	$failure = $GLOBALS['ran_booster_extensions_plugins_failure'] ?? null;
	if ( $failure instanceof \Throwable ) {
		throw $failure;
	}
	if ( isset( $GLOBALS['ran_booster_extensions_plugins'] ) ) {
		return $GLOBALS['ran_booster_extensions_plugins'];
	}

	return \get_plugins();
}

function is_plugin_active( string $plugin ): bool {
	if ( isset( $GLOBALS['ran_booster_extensions_active_plugins'] ) ) {
		return in_array( $plugin, $GLOBALS['ran_booster_extensions_active_plugins'], true );
	}

	return \is_plugin_active( $plugin );
}

function is_plugin_active_for_network( string $plugin ): bool {
	if ( isset( $GLOBALS['ran_booster_extensions_network_active_plugins'] ) ) {
		return in_array( $plugin, $GLOBALS['ran_booster_extensions_network_active_plugins'], true );
	}

	return function_exists( 'is_plugin_active_for_network' ) && \is_plugin_active_for_network( $plugin );
}
