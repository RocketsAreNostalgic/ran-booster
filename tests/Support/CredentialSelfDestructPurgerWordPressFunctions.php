<?php

declare(strict_types=1);

namespace RAN\Admin;

if ( ! function_exists( __NAMESPACE__ . '\\wp_doing_ajax' ) ) {
	function wp_doing_ajax(): bool {
		return (bool) ( $GLOBALS['ran_booster_purger_test_doing_ajax'] ?? false );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\is_user_logged_in' ) ) {
	function is_user_logged_in(): bool {
		return (bool) ( $GLOBALS['ran_booster_purger_test_logged_in'] ?? false );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\current_user_can' ) ) {
	function current_user_can( string $cap ): bool {
		return 'manage_options' === $cap && (bool) ( $GLOBALS['ran_booster_purger_test_can_manage'] ?? false );
	}
}
