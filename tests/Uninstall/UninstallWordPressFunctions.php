<?php

declare(strict_types=1);

// Focused WordPress lifecycle doubles use explicit global state.

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	/**
	 * @param array<array-key, mixed> $arguments
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function wp_clear_scheduled_hook( string $hook, array $arguments = array() ): int|false {
		unset( $arguments );
		$GLOBALS['ran_booster_uninstall_cron_calls'][] = $hook;
		if ( false === $GLOBALS['ran_booster_uninstall_cron_result'] ) {
			return false;
		}

		unset( $GLOBALS['ran_booster_uninstall_cron'][ $hook ] );

		return (int) $GLOBALS['ran_booster_uninstall_cron_result'];
	}
}

if ( ! function_exists( 'delete_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function delete_site_transient( string $name ): bool {
		$GLOBALS['ran_booster_uninstall_deleted_transients'][] = $name;
		unset( $GLOBALS['ran_booster_uninstall_transients'][ $name ] );

		return true;
	}
}

if ( ! function_exists( 'get_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function get_site_transient( string $name ): mixed {
		$GLOBALS['ran_booster_uninstall_filtered_transient_calls'][] = 'get:' . $name;
		$value  = $GLOBALS['ran_booster_uninstall_transients'][ $name ] ?? false;
		$filter = $GLOBALS['ran_booster_uninstall_transient_read_filter'] ?? null;
		if ( is_callable( $filter ) ) {
			return $filter( $name, $value );
		}

		return $value;
	}
}

if ( ! function_exists( 'set_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function set_site_transient( string $name, mixed $value, int $expiration = 0 ): bool {
		unset( $expiration );
		$GLOBALS['ran_booster_uninstall_filtered_transient_calls'][] = 'set:' . $name;
		$GLOBALS['ran_booster_uninstall_written_transients'][]       = $name;
		if ( ( $GLOBALS['ran_booster_uninstall_unwritable_transient'] ?? null ) === $name ) {
			return false;
		}
		$filter = $GLOBALS['ran_booster_uninstall_transient_write_filter'] ?? null;
		if ( is_callable( $filter ) ) {
			$value = $filter( $name, $value );
		}
		$GLOBALS['ran_booster_uninstall_transients'][ $name ] = $value;

		return true;
	}
}

if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( string $option, mixed $default = false ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Preserve the WordPress function parameter signature. The isolated uninstall fixture must provide this exact WordPress function identity.
		if ( str_starts_with( $option, '_site_transient_' ) ) {
			$name = substr( $option, strlen( '_site_transient_' ) );

			return $GLOBALS['ran_booster_uninstall_transients'][ $name ] ?? $default;
		}

		return $GLOBALS['ran_booster_uninstall_options'][ $option ] ?? $default;
	}
}

if ( ! function_exists( 'update_site_option' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function update_site_option( string $option, mixed $value ): bool {
		if ( str_starts_with( $option, '_site_transient_' ) ) {
			$name = substr( $option, strlen( '_site_transient_' ) );
			$GLOBALS['ran_booster_uninstall_written_transients'][] = $name;
			if ( ( $GLOBALS['ran_booster_uninstall_unwritable_transient'] ?? null ) === $name ) {
				return false;
			}
			if ( ( $GLOBALS['ran_booster_uninstall_transient_persist_noop'] ?? null ) === $name ) {
				return true;
			}
			$GLOBALS['ran_booster_uninstall_transients'][ $name ] = $value;

			return true;
		}
		$GLOBALS['ran_booster_uninstall_options'][ $option ] = $value;

		return true;
	}
}

if ( ! function_exists( 'delete_site_option' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function delete_site_option( string $option ): bool {
		$GLOBALS['ran_booster_uninstall_deleted_site_options'][] = $option;
		if ( str_starts_with( $option, '_site_transient_' ) ) {
			unset( $GLOBALS['ran_booster_uninstall_transients'][ substr( $option, strlen( '_site_transient_' ) ) ] );

			return true;
		}
		unset( $GLOBALS['ran_booster_uninstall_options'][ $option ] );

		return true;
	}
}

if ( ! function_exists( 'delete_metadata' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function delete_metadata( string $meta_type, int $object_id, string $meta_key, mixed $meta_value = '', bool $delete_all = false ): bool {
		$GLOBALS['ran_booster_uninstall_deleted_metadata'][] = array(
			'meta_type'  => $meta_type,
			'object_id'  => $object_id,
			'meta_key'   => $meta_key,
			'meta_value' => $meta_value,
			'delete_all' => $delete_all,
		);
		if ( 'user' !== $meta_type || 0 !== $object_id || '' !== $meta_value || ! $delete_all ) {
			return false;
		}
		if ( ( $GLOBALS['ran_booster_uninstall_undeletable_user_meta'] ?? null ) === $meta_key ) {
			return false;
		}
		$database = $GLOBALS['wpdb'] ?? null;
		if ( ! $database instanceof \RAN\Tests\Uninstall\UninstallDatabase || ! array_key_exists( $meta_key, $database->user_meta ) ) {
			return false;
		}
		$user_ids = $database->user_meta[ $meta_key ];
		unset( $database->user_meta[ $meta_key ] );
		foreach ( $user_ids as $user_id ) {
			unset( $GLOBALS['ran_booster_uninstall_user_meta_cache'][ $user_id ][ $meta_key ] );
		}

		return true;
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function plugin_basename( string $file ): string {
		unset( $file );

		return $GLOBALS['ran_booster_uninstall_plugin_basename'] ?? 'ran-booster/ran-booster.php';
	}
}

if ( ! function_exists( 'get_file_data' ) ) {
	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function get_file_data( string $file, array $headers, string $context = '' ): array {
		unset( $file, $headers, $context );

		return array(
			'Name'        => 'RAN Booster',
			'PluginURI'   => 'https://github.com/RocketsAreNostalgic/ran-booster',
			'Version'     => '0.1.0-alpha.20',
			'Description' => 'Updater cache identity fixture.',
			'Author'      => 'Rockets Are Nostalgic',
			'RequiresWP'  => '7.0',
			'RequiresPHP' => '8.2',
			'UpdateURI'   => 'https://github.com/RocketsAreNostalgic/ran-booster',
		);
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function delete_option( string $name ): bool {
		$GLOBALS['ran_booster_uninstall_deleted_options'][] = $name;
		if ( ( $GLOBALS['ran_booster_uninstall_undeletable_option'] ?? null ) === $name ) {
			if ( ! empty( $GLOBALS['ran_booster_uninstall_simulate_negative_cache'] ) ) {
				$GLOBALS['ran_booster_uninstall_negative_cache'][ $name ] = true;
			}
			return false;
		}
		unset( $GLOBALS['ran_booster_uninstall_options'][ $name ] );

		return true;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, mixed $default = false ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Preserve the WordPress function parameter signature. The isolated uninstall fixture must provide this exact WordPress function identity.
		if ( isset( $GLOBALS['ran_booster_uninstall_negative_cache'][ $name ] ) ) {
			return $default;
		}
		return $GLOBALS['ran_booster_uninstall_options'][ $name ] ?? $default;
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function is_multisite(): bool {
		return (bool) ( $GLOBALS['ran_booster_uninstall_multisite'] ?? false );
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function get_current_blog_id(): int {
		return (int) ( $GLOBALS['ran_booster_uninstall_current_blog_id'] ?? 1 );
	}
}

if ( ! function_exists( 'get_main_site_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The isolated uninstall fixture must provide this exact WordPress function identity.
	function get_main_site_id(): int {
		return (int) ( $GLOBALS['ran_booster_uninstall_main_site_id'] ?? 1 );
	}
}
