<?php

declare(strict_types=1);

namespace RAN\WordPress;

if ( ! function_exists( __NAMESPACE__ . '\\get_site_transient' ) ) {
	function get_site_transient( string $name ): mixed {
		if ( true === ( $GLOBALS['ran_booster_recheck_read_failure'] ?? false ) ) {
			throw new \RuntimeException( 'Transient read failed.' );
		}

		return $GLOBALS['ran_booster_recheck_transients'][ $name ] ?? false;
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
		if ( false === ( $GLOBALS['ran_booster_recheck_write_result'] ?? true ) ) {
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
