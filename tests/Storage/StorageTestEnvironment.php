<?php

declare(strict_types=1);

// Focused WordPress function and database doubles necessarily use global fixtures.

// phpcs:ignore Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden -- Global namespace is required for the WordPress function doubles in this isolated fixture.
namespace {

	if ( ! defined( 'ABSPATH' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		/**
		 * @param mixed $value
		 * @return string
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
		function sanitize_text_field( $value ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Minimal isolated sanitize_text_field double intentionally uses native tag removal.
			return trim( strip_tags( (string) $value ) );
		}
	}

	if ( ! function_exists( 'current_time' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function double preserves the host-owned callback signature; this fixture has no need for type or GMT semantics.
		function current_time( string $type, bool $gmt = false ): string {
			return '2026-10-31 00:00:00';
		}
	}

	if ( ! function_exists( '__' ) ) {
		/**
		 * @param string $text
		 * @param string $domain
		 * @return string
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
		function __( $text, $domain = 'default' ) {
			return $GLOBALS['ran_booster_package_view_translations'][ $domain ][ $text ]
				?? $GLOBALS['ran_booster_admin_test_translations'][ $domain ][ $text ]
				?? (string) $text;
		}
	}

	if ( ! function_exists( 'ran_booster_table_name' ) ) {
		/**
		 * @return string
		 */
		function ran_booster_table_name() {
			global $wpdb;

			$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) && is_string( $wpdb->prefix ) && '' !== $wpdb->prefix
				? $wpdb->prefix
				: 'wp_';

			return $prefix . 'ran_booster_packages';
		}
	}

	if ( ! function_exists( 'get_option' ) ) {
		/**
		 * @param string $option
		 * @param mixed $default
		 * @return mixed
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Preserve the WordPress get_option parameter signature. WordPress function double must retain the host-owned name.
		function get_option( $option, $default = false ) {
			global $ran_booster_storage_test_options;

			if ( isset( $GLOBALS['ran_booster_storage_test_option_read'] ) ) {
				$GLOBALS['ran_booster_storage_test_option_read']( $option );
			}

			if ( is_array( $ran_booster_storage_test_options ) && array_key_exists( $option, $ran_booster_storage_test_options ) ) {
				return $ran_booster_storage_test_options[ $option ];
			}
			if ( \RAN\Storage\Database::VERSION_OPTION === $option
				&& ! ( $GLOBALS['ran_booster_storage_test_schema_unset'] ?? false ) ) {
				return \RAN\Storage\Database::$booster_db_version;
			}

			return $default;
		}
	}

	if ( ! function_exists( 'update_option' ) ) {
		/**
		 * @param string $option
		 * @param mixed $value
		 * @param bool|string|null $autoload
		 * @return bool
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the WordPress update_option signature; this in-memory fixture does not model autoload storage. WordPress function double must retain the host-owned name.
		function update_option( $option, $value, $autoload = null ) {
			global $ran_booster_storage_test_option_apply_write,
				$ran_booster_storage_test_option_write_result,
				$ran_booster_storage_test_options;

			if ( $ran_booster_storage_test_option_apply_write ?? true ) {
				$ran_booster_storage_test_options[ $option ] = $value;
			}

			return $ran_booster_storage_test_option_write_result ?? true;
		}
	}

	if ( ! function_exists( 'add_option' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the WordPress function signature.
		function add_option( string $option, mixed $value, string $deprecated = '', bool $autoload = true ): bool {
			global $ran_booster_storage_test_options;
			if ( $GLOBALS['ran_booster_test_add_option_failure'] ?? false ) {
				return false;
			}
			if ( ! is_array( $ran_booster_storage_test_options ) ) {
				$ran_booster_storage_test_options = array();
			}
			if ( array_key_exists( $option, $ran_booster_storage_test_options ) ) {
				return false;
			}
			$ran_booster_storage_test_options[ $option ] = $value;
			return true;
		}
	}

	if ( ! function_exists( 'wp_cache_delete' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress cache boundary test double retains the host function name.
		function wp_cache_delete( int|string $key, string $group = '' ): bool {
			$GLOBALS['ran_booster_attempt_cache_deletes'][] = array( $key, $group );
			unset( $GLOBALS['ran_booster_storage_test_persistent_cache'][ $group . ':' . $key ] );
			if ( isset( $GLOBALS['ran_booster_attempt_on_cache_delete'] ) && is_callable( $GLOBALS['ran_booster_attempt_on_cache_delete'] ) ) {
				( $GLOBALS['ran_booster_attempt_on_cache_delete'] )( $key, $group );
			}
			return true;
		}
	}

	if ( ! function_exists( 'dbDelta' ) ) {
		/**
		 * @param string $sql
		 * @return array{}
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- Exact WordPress dbDelta function signature is replaced by this isolated test double. WordPress function double must retain the host-owned name.
		function dbDelta( $sql ) {
			global $wpdb;

			$wpdb->schemas[] = (string) $sql;
			if ( is_object( $wpdb ) && method_exists( $wpdb, 'install_schema' ) ) {
				$wpdb->install_schema( (string) $sql );
			}

			return array();
		}
	}

	require_once __DIR__ . '/StorageTestDatabaseBehavior.php';
}
