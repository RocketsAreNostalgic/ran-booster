<?php
/**
 * Namespaced WordPress filter stubs for isolated AdvisoryService redirect sanitizer tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Advisories;

if ( ! function_exists( __NAMESPACE__ . '\\add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		unset( $accepted_args );
		$GLOBALS['ran_booster_advisories_test_filters'][ $hook ][ $priority ][] = $callback;

		return true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\remove_filter' ) ) {
	function remove_filter( string $hook, callable $callback, int $priority = 10 ): bool {
		$callbacks = $GLOBALS['ran_booster_advisories_test_filters'][ $hook ][ $priority ] ?? array();
		$filtered  = array_values(
			array_filter(
				$callbacks,
				static fn ( callable $entry ): bool => $entry !== $callback
			)
		);
		$GLOBALS['ran_booster_advisories_test_filters'][ $hook ][ $priority ] = $filtered;

		return true;
	}
}
