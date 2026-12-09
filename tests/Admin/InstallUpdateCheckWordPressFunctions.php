<?php

declare(strict_types=1);

// Loaded only inside InstallUpdateCheckTest's separate processes, where no other double defines these.

function wp_doing_ajax(): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return $GLOBALS['ran_booster_install_check']['ajax'];
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Stands in for the WordPress core function, with its signature, in a separate test process.
function current_user_can( string $capability ): bool {
	return $GLOBALS['ran_booster_install_check']['capable'];
}

function is_multisite(): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return $GLOBALS['ran_booster_install_check']['subsite'];
}

function is_main_site(): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return ! $GLOBALS['ran_booster_install_check']['subsite'];
}

function is_network_admin(): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return false;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Stands in for the WordPress core function, with its signature, in a separate test process.
function get_site_transient( string $transient ): object {
	return (object) array( 'checked' => $GLOBALS['ran_booster_install_check']['checked'] );
}

/** @return array<string, array<string, string>> */
function get_plugins(): array { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return array(
		'plain/plain.php' => array(
			'Name'      => 'Plain',
			'Version'   => '1.0.0',
			'UpdateURI' => $GLOBALS['ran_booster_install_check']['update_uri'],
			'PluginURI' => '',
		),
	);
}

function wp_update_plugins(): void { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	++$GLOBALS['ran_booster_install_check']['runs'];
}
