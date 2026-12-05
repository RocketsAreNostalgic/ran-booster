<?php

declare(strict_types=1);

// Isolated case-sensitive WordPress doubles emulating Linux ext4 exact-case plugin and theme resolution.

// phpcs:ignore Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden -- Global WordPress function doubles required by isolated integration tests.
namespace {
	require_once dirname( __DIR__ ) . '/Support/WpThemeStub.php';

	if ( ! function_exists( 'get_plugins' ) ) {
		/** @return array<string, array{Name:string,PluginURI:string,Version:string,Description:string,Author:string,AuthorURI:string,TextDomain:string,DomainPath:string,Network:bool,Title:string,AuthorName:string}> */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double retains the host-owned name.
		function get_plugins(): array {
			return $GLOBALS['ran_booster_cs_plugins'] ?? array();
		}
	}

	if ( ! function_exists( 'get_plugin_data' ) ) {
		/**
		 * @param string $plugin_file
		 * @param bool $markup
		 * @param bool $translate
		 * @return array{Name:string,PluginURI:string,Version:string,Description:string,Author:string,AuthorURI:string,TextDomain:string,DomainPath:string,Network:bool,Title:string,AuthorName:string}
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function double preserves the host-owned signature.
		function get_plugin_data( string $plugin_file, bool $markup = true, bool $translate = true ): array {
			$prefix   = defined( 'WP_PLUGIN_DIR' ) ? rtrim( (string) constant( 'WP_PLUGIN_DIR' ), '/\\' ) . '/' : '';
			$relative = '' !== $prefix && str_starts_with( $plugin_file, $prefix )
				? substr( $plugin_file, strlen( $prefix ) )
				: $plugin_file;
			return $GLOBALS['ran_booster_cs_plugins'][ $relative ] ?? array(
				'Name'        => 'Unknown',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Unknown',
				'AuthorName'  => '',
			);
		}
	}

	if ( ! function_exists( 'wp_get_themes' ) ) {
		/** @return array<string, \WP_Theme> */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double retains the host-owned name.
		function wp_get_themes(): array {
			return $GLOBALS['ran_booster_cs_themes'] ?? array();
		}
	}

	if ( ! function_exists( 'wp_get_theme' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Case-sensitive WordPress double: exact spelling only, matching Linux ext4.
		function wp_get_theme( string $stylesheet = '' ): \WP_Theme {
			if ( isset( $GLOBALS['ran_booster_cs_themes'][ $stylesheet ] ) ) {
				return $GLOBALS['ran_booster_cs_themes'][ $stylesheet ];
			}
			$GLOBALS['ran_booster_wp_theme_stub_data'][ $stylesheet ] = array( 'exists' => false );
			return new \WP_Theme( $stylesheet );
		}
	}

	if ( ! function_exists( 'get_theme_root' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double retains the host-owned name.
		function get_theme_root( string $stylesheet_or_template = '' ): string {
			return (string) ( $GLOBALS['ran_booster_cs_theme_roots'][ $stylesheet_or_template ] ?? ( $GLOBALS['ran_booster_cs_theme_roots'][''] ?? '' ) );
		}
	}

	if ( ! function_exists( 'get_theme_roots' ) ) {
		/** @return array<string, string>|string */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double retains the host-owned name.
		function get_theme_roots(): array|string {
			return $GLOBALS['ran_booster_cs_theme_roots_map'] ?? '/themes';
		}
	}

	if ( ! function_exists( 'wp_unslash' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double retains the host-owned name.
		function wp_unslash( mixed $value ): mixed {
			return is_string( $value ) ? stripslashes( $value ) : $value;
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double retains the host-owned name.
		function sanitize_key( string $key ): string {
			return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
		}
	}

	if ( ! function_exists( 'wp_strip_all_tags' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function double preserves the host-owned signature.
		function wp_strip_all_tags( string $text, bool $remove_breaks = false ): string {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Minimal isolated WordPress double.
			return trim( strip_tags( $text ) );
		}
	}

	if ( ! function_exists( 'is_multisite' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double retains the host-owned name.
		function is_multisite(): bool {
			return false;
		}
	}
}
