<?php
/**
 * Release-safe PSR-4 class loader for RAN Booster and its bundled RAN packages.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	static function ( string $class_name ): void {
		static $prefixes = array(
			'RAN\\BoosterGitHubProvider\\V1\\' => __DIR__ . '/vendor/rocketsarenostalgic/booster-github/src/',
			'RAN\\UpdaterSupport\\V1\\'        => __DIR__ . '/vendor/rocketsarenostalgic/updater-support/src/',
			'RAN\\'                            => __DIR__ . '/RAN/',
		);

		foreach ( $prefixes as $prefix => $base_dir ) {
			if ( ! str_starts_with( $class_name, $prefix ) ) {
				continue;
			}

			$relative_path = str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) );
			$file          = $base_dir . $relative_path . '.php';

			if ( is_file( $file ) && is_readable( $file ) ) {
				require $file;

				return;
			}
		}
	}
);
