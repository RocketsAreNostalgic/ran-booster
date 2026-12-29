<?php
/**
 * Namespaced WordPress site-option and site-transient doubles for ReleaseRecheck tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\WordPress;

if ( ! function_exists( __NAMESPACE__ . '\\get_site_option' ) ) {
	function get_site_option( string $option, mixed $default_value = false ): mixed {
		if ( true === ( $GLOBALS['ran_booster_recheck_read_failure'] ?? false ) ) {
			throw new \RuntimeException( 'Transient read failed.' );
		}
		return str_starts_with( $option, '_site_transient_' ) ? ( $GLOBALS['ran_booster_recheck_transients'][ substr( $option, 16 ) ] ?? $default_value ) : $default_value;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\update_site_option' ) ) {
	function update_site_option( string $option, mixed $value ): bool {
		return set_site_transient( str_starts_with( $option, '_site_transient_' ) ? substr( $option, 16 ) : $option, $value );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_site_transient' ) ) {
	function get_site_transient( string $name ): mixed {
		if ( true === ( $GLOBALS['ran_booster_recheck_read_failure'] ?? false ) ) {
			throw new \RuntimeException( 'Transient read failed.' );
		}
		$value = $GLOBALS['ran_booster_recheck_transients'][ $name ] ?? false;
		return is_callable( $GLOBALS['ran_booster_recheck_read_filter'] ?? null ) ? ( $GLOBALS['ran_booster_recheck_read_filter'] )( $value, $name ) : $value;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\set_site_transient' ) ) {
	function set_site_transient( string $name, mixed $value, int $expiration = 0 ): bool {
		unset( $expiration );
		if ( true === ( $GLOBALS['ran_booster_recheck_write_failure'] ?? false ) ) {
			throw new \RuntimeException( 'Transient write failed.' );
		}
		$GLOBALS['ran_booster_recheck_set'][] = array(
			'name'  => $name,
			'value' => $value,
		);
		$write_result                         = $GLOBALS['ran_booster_recheck_write_result'] ?? true;
		if ( is_callable( $write_result ) ) {
			$write_result = (bool) $write_result( $name, $value );
		}
		if ( false === $write_result ) {
			return false;
		}
		$GLOBALS['ran_booster_recheck_transients'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\delete_site_transient' ) ) {
	function delete_site_transient( string $name ): bool {
		if ( true === ( $GLOBALS['ran_booster_recheck_failure'] ?? false ) ) {
			throw new \RuntimeException( 'Transient storage failed.' );
		}
		unset( $GLOBALS['ran_booster_recheck_transients'][ $name ] );
		$GLOBALS['ran_booster_recheck_deleted'][] = $name;
		return true;
	}
}
