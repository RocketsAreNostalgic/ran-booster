<?php

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
function wp_timezone(): \DateTimeZone {
	$timezone = $GLOBALS['ran_booster_test_wp_timezone'] ?? 'UTC';

	return new \DateTimeZone( is_string( $timezone ) && '' !== $timezone ? $timezone : 'UTC' );
}
