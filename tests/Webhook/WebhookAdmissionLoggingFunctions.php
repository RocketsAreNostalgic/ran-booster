<?php
/**
 * Isolated RAN\Logging function double for simulating post-commit logging throws.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Logging;

use RuntimeException;

/**
 * Shadows global wp_json_encode() inside RAN\Logging for separate-process tests only.
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	if ( true === ( $GLOBALS['ran_booster_test_fail_log_json_encode'] ?? false ) ) {
		$GLOBALS['ran_booster_test_log_json_encode_throws'] = (int) ( $GLOBALS['ran_booster_test_log_json_encode_throws'] ?? 0 ) + 1;
		throw new RuntimeException( 'simulated post-commit logger failure' );
	}

	return \wp_json_encode( $data, $flags, $depth );
}
