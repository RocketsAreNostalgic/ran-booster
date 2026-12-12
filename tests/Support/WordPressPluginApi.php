<?php

declare(strict_types=1);

// The WordPress plugin API in miniature, for a view test that runs in its own process and dispatches through do_action().

require_once __DIR__ . '/WPHook.php';

if ( ! function_exists( 'add_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
			$GLOBALS['wp_filter'][ $hook ] = new WP_Hook(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No WordPress runtime is loaded; the double owns the hook registry.
		}
		$GLOBALS['wp_filter'][ $hook ]->add_filter( $hook, $callback, $priority, $accepted_args );

		return true;
	}
}

if ( ! function_exists( 'remove_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool {
		$removed = isset( $GLOBALS['wp_filter'][ $hook ] ) && $GLOBALS['wp_filter'][ $hook ]->remove_filter( $hook, $callback, $priority );
		if ( $removed && array() === $GLOBALS['wp_filter'][ $hook ]->callbacks ) {
			unset( $GLOBALS['wp_filter'][ $hook ] );
		}

		return $removed;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function do_action( string $hook, mixed ...$arguments ): void {
		$GLOBALS['wp_actions'][ $hook ] = ( $GLOBALS['wp_actions'][ $hook ] ?? 0 ) + 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No WordPress runtime is loaded; the double owns the action counts.
		$GLOBALS['wp_current_filter'][] = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No WordPress runtime is loaded; the double owns the filter stack.
		if ( isset( $GLOBALS['wp_filter']['all'] ) ) {
			$GLOBALS['wp_filter']['all']->do_all_hook( array_merge( array( $hook ), $arguments ) );
		}
		if ( isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
			$GLOBALS['wp_filter'][ $hook ]->do_action( array() === $arguments ? array( '' ) : array_values( $arguments ) );
		}
		array_pop( $GLOBALS['wp_current_filter'] );
	}
}

if ( ! function_exists( 'did_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function did_action( string $hook ): int {
		return (int) ( $GLOBALS['wp_actions'][ $hook ] ?? 0 );
	}
}

if ( ! function_exists( 'doing_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function doing_action( ?string $hook = null ): bool {
		$stack = (array) ( $GLOBALS['wp_current_filter'] ?? array() );
		if ( null === $hook ) {
			return array() !== $stack;
		}

		return in_array( $hook, $stack, true );
	}
}

if ( ! function_exists( 'current_filter' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function current_filter(): string|false {
		$stack = (array) ( $GLOBALS['wp_current_filter'] ?? array() );

		return array() === $stack ? false : (string) end( $stack );
	}
}

if ( ! function_exists( 'current_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function current_action(): string|false {
		return current_filter();
	}
}
