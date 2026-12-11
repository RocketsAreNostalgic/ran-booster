<?php

declare(strict_types=1);

if ( ! function_exists( 'get_current_screen' ) ) {
	function get_current_screen(): object { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress fixture signature.
		return (object) array( 'id' => $GLOBALS['ran_booster_expiry_test_screen'] ?? '' );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * @param string $option
	 * @param mixed $default
	 * @return mixed
	 */
	function get_option( $option, $default = false ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Preserve the WordPress function parameter signature. WordPress function double must retain the host-owned name.
		global $ran_booster_storage_test_options;

		if ( array_key_exists( $option, $ran_booster_storage_test_options ?? array() ) ) {
			return $ran_booster_storage_test_options[ $option ];
		}

		return $default;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress cache API test double.
	function wp_cache_delete( int|string $key, string $group = '' ): bool {
		unset( $key, $group );
		return true;
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress escaping double for the static Notice icon.
	function esc_attr( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_date( string $format, ?int $timestamp = null, ?\DateTimeZone $timezone = null ): string {
		if ( null === $timestamp ) {
			return gmdate( $format );
		}
		if ( null !== $timezone ) {
			return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( $format );
		}
		$site_timezone = $GLOBALS['ran_booster_test_timezone'] ?? null;
		if ( $site_timezone instanceof \DateTimeZone ) {
			return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $site_timezone )->format( $format );
		}

		return gmdate( $format, $timestamp );
	}
}
