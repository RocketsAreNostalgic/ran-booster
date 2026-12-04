<?php

declare(strict_types=1);

// The plugin API that ran_booster_package_installed uses, recorded in its own namespace so no other test world changes.

namespace RAN\Deployment;

if ( ! function_exists( __NAMESPACE__ . '\\add_action' ) ) {
	function add_action( string $hook, callable $callback ): bool {
		$GLOBALS['ran_booster_package_installed_listeners'][ $hook ][] = $callback;

		return true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\remove_action' ) ) {
	function remove_action( string $hook, callable $callback ): bool {
		$listeners = $GLOBALS['ran_booster_package_installed_listeners'][ $hook ] ?? array();
		$GLOBALS['ran_booster_package_installed_listeners'][ $hook ] = array_values( array_filter( $listeners, static fn ( callable $listener ): bool => $listener !== $callback ) );

		return count( $listeners ) !== count( $GLOBALS['ran_booster_package_installed_listeners'][ $hook ] );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\do_action' ) ) {
	function do_action( string $hook, mixed ...$arguments ): void {
		$GLOBALS['ran_booster_package_installed_fired'][] = array( $hook, $arguments );
		$GLOBALS['wp_current_filter'][]                   = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No WordPress runtime is loaded; the double owns the filter stack.
		foreach ( $GLOBALS['ran_booster_package_installed_listeners'][ $hook ] ?? array() as $listener ) {
			$listener( ...$arguments );
		}
		array_pop( $GLOBALS['wp_current_filter'] );
	}
}
