<?php
/**
 * Global WordPress update-call doubles, required only inside separate-process tests: Booster matches these exact
 * global names on the call stack. Each wp_update_*() call takes the next queued package list, reads its transient through the queued read filters, saves it,
 * runs each package's check and saves it again (the checked value unless a test queues an unchanged one); set_site_transient() runs Booster's pre-save filter and the queued ones, skips an
 * unchanged value without firing anything, and otherwise writes and fires the save action Booster listens on.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

if ( ! function_exists( 'wp_update_plugins' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_update_plugins( mixed $extra_stats = array() ): void {
		unset( $extra_stats );
		$packages = array_shift( $GLOBALS['ran_booster_update_calls'] ) ?? array();
		get_site_transient( 'update_plugins' );
		set_site_transient( 'update_plugins', 'preliminary' );
		foreach ( $packages as $package ) {
			$package();
		}
		set_site_transient( 'update_plugins', $GLOBALS['ran_booster_checked']['update_plugins'] ?? 'checked' );
	}
}

if ( ! function_exists( 'wp_update_themes' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_update_themes( mixed $extra_stats = array() ): void {
		unset( $extra_stats );
		$packages = array_shift( $GLOBALS['ran_booster_update_calls'] ) ?? array();
		get_site_transient( 'update_themes' );
		set_site_transient( 'update_themes', 'preliminary' );
		foreach ( $packages as $package ) {
			$package();
		}
		set_site_transient( 'update_themes', $GLOBALS['ran_booster_checked']['update_themes'] ?? 'checked' );
	}
}

if ( ! function_exists( 'get_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_site_transient( string $transient ): mixed {
		foreach ( $GLOBALS['ran_booster_read_filters'] ?? array() as $filter ) {
			$filter( $transient );
		}
		return $GLOBALS['ran_booster_transients'][ $transient ] ?? false;
	}
}

if ( ! function_exists( 'set_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function set_site_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
		unset( $expiration );
		// Booster's pre_set_site_transient_{$transient} filter sees every save WordPress starts.
		\RAN\Activity\ActivityStore::update_checks_saving( $transient );
		foreach ( $GLOBALS['ran_booster_pre_set_filters'] ?? array() as $filter ) {
			$filter( $transient, $value );
		}
		if ( ( $GLOBALS['ran_booster_transients'][ $transient ] ?? null ) === $value ) {
			$GLOBALS['ran_booster_saves'][] = "{$transient}={$value} unchanged";
			return false;
		}
		$GLOBALS['ran_booster_transients'][ $transient ] = $value;
		$GLOBALS['ran_booster_saves'][]                  = "{$transient}={$value}";
		\RAN\WordPress\ManagedReleaseTargetRegistrar::announce_update_checks( $transient );
		foreach ( $GLOBALS['ran_booster_post_set_actions'] ?? array() as $action ) {
			$action( $transient, $value );
		}
		return true;
	}
}
