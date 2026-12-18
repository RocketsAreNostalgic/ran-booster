<?php
/**
 * Isolated WordPress runtime stubs for RuntimeSignalsAndPlainTextSummaryTest.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Troubleshooting;

function get_temp_dir(): string {
	return is_string( $GLOBALS['ran_booster_test_temp_dir'] ?? null ) ? $GLOBALS['ran_booster_test_temp_dir'] : '';
}

/** @return array<string, array<string, mixed>> */
function get_plugins(): array {
	return is_array( $GLOBALS['ran_booster_test_plugins'] ?? null ) ? $GLOBALS['ran_booster_test_plugins'] : array();
}

function is_plugin_active( string $plugin ): bool {
	$active = is_array( $GLOBALS['ran_booster_test_active_plugins'] ?? null ) ? $GLOBALS['ran_booster_test_active_plugins'] : array();

	return in_array( $plugin, $active, true );
}

/** @return array<string, array<string, mixed>> */
function get_mu_plugins(): array {
	return is_array( $GLOBALS['ran_booster_test_mu_plugins'] ?? null ) ? $GLOBALS['ran_booster_test_mu_plugins'] : array();
}

/** @return array<string, object> */
function wp_get_themes(): array {
	return is_array( $GLOBALS['ran_booster_test_themes'] ?? null ) ? $GLOBALS['ran_booster_test_themes'] : array();
}

function wp_is_block_theme(): bool {
	return (bool) ( $GLOBALS['ran_booster_test_is_block_theme'] ?? false );
}

function is_child_theme(): bool {
	return (bool) ( $GLOBALS['ran_booster_test_is_child_theme'] ?? false );
}

function get_stylesheet(): string {
	return is_string( $GLOBALS['ran_booster_test_active_stylesheet'] ?? null ) ? $GLOBALS['ran_booster_test_active_stylesheet'] : '';
}
