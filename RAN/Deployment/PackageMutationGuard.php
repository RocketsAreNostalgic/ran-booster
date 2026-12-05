<?php

declare(strict_types=1);

namespace RAN\Deployment;

use RAN\Logging\BoosterLogger;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\Runtime\RuntimeSupport;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RuntimeException;

/**
 * Reject deployment operations outside Booster's supported runtime envelope.
 *
 * This is deliberately a small, synchronous boundary: callers must invoke it
 * before resolving providers, reading managed packages, acquiring claims or
 * handing work to a WordPress upgrader.
 */
final class PackageMutationGuard {

	public const BOOSTER_PLUGIN_FILE = 'ran-booster/ran-booster.php';

	public const MAX_DEPLOYMENT_TARGETS = 64;

	/**
	 * @param array<string, mixed> $request
	 */
	public static function assert_admin_action_allowed( string $action, array $request ): void {
		self::assert_package_mutation_allowed();

		if ( in_array( $action, array( 'edit-plugin', 'update-plugin', 'unlink-plugin', 'unlink-delete-plugin' ), true ) ) {
			self::assert_plugin_file_allowed( $request['file'] ?? null );
		}
	}

	public static function assert_plugin_file_allowed( mixed $identifier ): void {
		if ( self::is_booster_plugin_file( $identifier ) ) {
			BoosterLogger::log(
				'mutation guard blocked deployment',
				array(
					'step'  => 'plugin_file_guard',
					'event' => 'self_update_blocked',
				)
			);
			throw new RuntimeException( 'RAN Booster cannot manage its own plugin files.' );
		}
	}

	/**
	 * @param list<string> $identifiers
	 */
	public static function assert_bulk_admin_allowed( string $package_type, array $identifiers ): void {
		self::assert_package_mutation_allowed();

		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true ) || array() === $identifiers ) {
			throw new RuntimeException( 'The bulk package operation is invalid.' );
		}
	}

	public static function assert_webhook_dispatch_allowed(): void {
		self::assert_package_mutation_allowed();
	}

	/**
	 * Report whether site configuration disables filesystem modifications.
	 *
	 * `wp_is_file_mod_allowed()` is always available in WordPress core; checking
	 * `function_exists()` keeps isolated unit tests runnable without WP bootstrap.
	 */
	public static function file_mods_disabled(): bool {
		if ( defined( 'DISALLOW_FILE_MODS' ) && (bool) constant( 'DISALLOW_FILE_MODS' ) ) {
			return true;
		}
		if ( function_exists( __NAMESPACE__ . '\\wp_is_file_mod_allowed' ) || function_exists( 'wp_is_file_mod_allowed' ) ) {
			return ! wp_is_file_mod_allowed( 'ran-booster' );
		}

		return false;
	}

	/**
	 * Re-check the WordPress mutation policy immediately before an upgrader.
	 */
	public static function assert_filesystem_mutation_allowed(): void {
		self::assert_package_mutation_allowed();

		if ( self::file_mods_disabled() ) {
			BoosterLogger::log(
				'mutation guard blocked deployment',
				array(
					'step'  => 'filesystem_mutation_guard',
					'event' => 'file_mods_disabled',
				)
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
			throw new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_FILE_MODS_DISABLED, 'WordPress file modifications are disabled for this site.' );
		}
	}

	public static function assert_deployment_target_count( int $count ): void {
		if ( $count > self::MAX_DEPLOYMENT_TARGETS ) {
			BoosterLogger::log(
				'mutation guard blocked deployment',
				array(
					'step'  => 'target_count_guard',
					'event' => 'target_count_exceeded',
				)
			);
			throw new RuntimeException( 'A webhook delivery matches too many managed packages.' );
		}
	}

	/** A plugin install folder that a case-folding filesystem would treat as Booster's own. */
	public static function is_booster_folder( string $type, string $folder ): bool {
		return 'plugin' === $type && PackageDirectory::names_collide( 'ran-booster', $folder );
	}

	/**
	 * Anything already at an install destination, including an empty folder, a
	 * dangling link, or an entry whose name differs only in ASCII letter case.
	 */
	public static function install_destination_exists( string $type, string $folder ): bool {
		if ( 'plugin' === $type ) {
			return self::root_has_destination_entry( WP_PLUGIN_DIR, $folder );
		}

		$roots = array( get_theme_root( $folder ) );
		if ( function_exists( __NAMESPACE__ . '\\get_theme_roots' ) || function_exists( 'get_theme_roots' ) ) {
			$theme_roots = get_theme_roots();
			if ( is_array( $theme_roots ) ) {
				foreach ( array_keys( $theme_roots ) as $stylesheet ) {
					$name = (string) $stylesheet;
					if ( PackageDirectory::names_collide( $name, $folder ) ) {
						$roots[] = get_theme_root( $name );
					}
				}
			}
		}
		if ( is_array( $GLOBALS['wp_theme_directories'] ?? null ) ) {
			foreach ( $GLOBALS['wp_theme_directories'] as $directory ) {
				if ( is_string( $directory ) && '' !== $directory ) {
					$roots[] = $directory;
				}
			}
		}

		foreach ( array_unique( $roots ) as $root ) {
			if ( self::root_has_destination_entry( $root, $folder ) ) {
				return true;
			}
		}

		return false;
	}

	private static function root_has_destination_entry( string $root, string $folder ): bool {
		if ( '' === $root ) {
			return false;
		}
		$path = rtrim( $root, '/\\' ) . '/' . $folder;
		if ( file_exists( $path ) || is_link( $path ) ) {
			return true;
		}

		return self::directory_has_colliding_entry( $root, $folder );
	}

	private static function directory_has_colliding_entry( string $root, string $folder ): bool {
		if ( ! is_dir( $root ) || ! is_readable( $root ) ) {
			return false;
		}
		$entries = scandir( $root );
		if ( ! is_array( $entries ) ) {
			return false;
		}
		foreach ( $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry && PackageDirectory::names_collide( $entry, $folder ) ) {
				return true;
			}
		}

		return false;
	}

	public static function is_booster_plugin_file( mixed $identifier ): bool {
		return is_string( $identifier ) && self::BOOSTER_PLUGIN_FILE === trim( str_replace( '\\', '/', $identifier ) );
	}

	public static function assert_package_mutation_allowed(): void {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			BoosterLogger::log(
				'mutation guard blocked deployment',
				array(
					'step'  => 'single_site_guard',
					'event' => 'multisite_blocked',
				)
			);
			RuntimeSupport::assert_managed_operations_allowed();
		}

		WpPusherCoexistencePolicy::assert_package_mutation_allowed();
	}
}
