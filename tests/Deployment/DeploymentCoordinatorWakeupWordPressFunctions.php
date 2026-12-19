<?php
/**
 * Namespaced WordPress function doubles for DeploymentCoordinator wake-up and spawn_cron() tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Deployment;

use RuntimeException;

if ( ! function_exists( __NAMESPACE__ . '\\spawn_cron' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function spawn_cron(): bool {
		$callback = $GLOBALS['ran_booster_test_spawn_cron'] ?? null;

		return is_callable( $callback ) ? (bool) $callback() : true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_option' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_option( string $option, mixed $default_value = false ): mixed {
		$options = $GLOBALS['ran_booster_test_wakeup_options'] ?? array();

		return is_array( $options ) && array_key_exists( $option, $options ) ? $options[ $option ] : $default_value;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_transient( string $transient ): mixed {
		if ( 'doing_cron' === $transient ) {
			return $GLOBALS['ran_booster_test_doing_cron_lock'] ?? false;
		}

		return false;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\update_option' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function update_option( string $option, mixed $value, bool|string|null $autoload = null ): bool {
		if ( true === ( $GLOBALS['ran_booster_test_wakeup_write_throw'] ?? false ) ) {
			throw new RuntimeException( 'Simulated option write failure.' );
		}
		if ( ! isset( $GLOBALS['ran_booster_test_wakeup_options'] ) || ! is_array( $GLOBALS['ran_booster_test_wakeup_options'] ) ) {
			$GLOBALS['ran_booster_test_wakeup_options'] = array();
		}
		$GLOBALS['ran_booster_test_wakeup_options'][ $option ] = $value;
		$GLOBALS['ran_booster_test_wakeup_writes'][]           = array(
			'option'   => $option,
			'autoload' => $autoload,
		);

		return true;
	}
}
