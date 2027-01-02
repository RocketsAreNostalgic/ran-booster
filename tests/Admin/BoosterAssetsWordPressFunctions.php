<?php

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

if ( ! function_exists( __NAMESPACE__ . '\\__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $GLOBALS['ran_booster_admin_test_translations'][ $domain ][ $text ] ?? $text;
	}
}

function trailingslashit( string $value ): string {
	return rtrim( $value, '/\\' ) . '/';
}

function wp_style_is( string $handle, string $status = 'enqueued' ): bool {
	return 'wp-theme' === $handle && 'registered' === $status && ( $GLOBALS['ran_booster_asset_test_theme_registered'] ?? true );
}

/** @param list<string> $dependencies */
function wp_register_style( string $handle, string|false $source, array $dependencies = array(), string|bool|null $version = false ): bool {
	$GLOBALS['ran_booster_asset_test_registered_styles'][ $handle ] = array(
		'source'       => $source,
		'dependencies' => $dependencies,
		'version'      => $version,
	);

	return true;
}

function wp_enqueue_style( string $handle ): void {
	$GLOBALS['ran_booster_asset_test_enqueued_styles'][] = $handle;
}

/** @param list<string> $dependencies */
function wp_register_script( string $handle, string $source, array $dependencies = array(), string|bool|null $version = false, bool $footer = false ): bool {
	$GLOBALS['ran_booster_asset_test_script_events'][]               = array(
		'function' => 'wp_register_script',
		'handle'   => $handle,
	);
	$GLOBALS['ran_booster_asset_test_registered_scripts'][ $handle ] = array(
		'source'       => $source,
		'dependencies' => $dependencies,
		'version'      => $version,
		'footer'       => $footer,
	);

	return true;
}

// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress wp_set_script_translations stub preserves native argument slots; compact() reads the parameters to record the exact call arguments.
function wp_set_script_translations( string $handle, string $domain, string $path = '' ): bool {
	$GLOBALS['ran_booster_asset_test_script_events'][]       = array(
		'function' => 'wp_set_script_translations',
		'handle'   => $handle,
	);
	$GLOBALS['ran_booster_asset_test_script_translations'][] = compact( 'handle', 'domain', 'path' );

	return true;
}

/** @param array<string, mixed> $data */
function wp_localize_script( string $handle, string $name, array $data ): bool {
	$GLOBALS['ran_booster_asset_test_localized_scripts'][ $handle ][ $name ] = $data;

	return true;
}

/** @param list<string> $dependencies */
function wp_enqueue_script( string $handle, string $source = '', array $dependencies = array(), string|bool|null $version = false, bool $footer = false ): bool {
	$GLOBALS['ran_booster_asset_test_enqueued_scripts'][] = $handle;
	if ( '' !== $source ) {
		$GLOBALS['ran_booster_asset_test_registered_scripts'][ $handle ] = array(
			'source'       => $source,
			'dependencies' => $dependencies,
			'version'      => $version,
			'footer'       => $footer,
		);
	}

	return true;
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_create_nonce' ) ) {
	function wp_create_nonce( string $action ): string {
		return 'nonce-for-' . $action;
	}
}

/** @param array{associative?: bool} $options */
function wp_json_file_decode( string $filename, array $options = array() ): mixed {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test stub reads the local generated or disposable fixture only.
	$content = file_get_contents( $filename );
	return false === $content ? null : json_decode( $content, $options['associative'] ?? false );
}

/** @param list<string> $dependencies */
function wp_enqueue_script_module( string $id, string $source, array $dependencies = array(), string|false|null $version = false ): void {
	$GLOBALS['ran_booster_asset_test_enqueued_modules'][ $id ] = array(
		'source'       => $source,
		'dependencies' => $dependencies,
		'version'      => $version,
	);
}
