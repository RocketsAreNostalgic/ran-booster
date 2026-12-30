<?php
/**
 * Shared local runtime and filesystem safety guards for package mutations.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use RAN\Booster;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\Runtime\RuntimeSupport;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\TargetWorkingCopy;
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

		if ( 'unlink-plugin' === $action ) {
			self::assert_core_plugin_file_allowed( $request['file'] ?? null );
		} elseif ( in_array( $action, array( 'edit-plugin', 'update-plugin', 'unlink-delete-plugin' ), true ) ) {
			self::assert_plugin_file_allowed( $request['file'] ?? null );
		}
	}

	/**
	 * Reject package mutations targeting Booster Core or any listed first-party Booster extension.
	 *
	 * @throws RuntimeException When the identifier names Booster Core or a listed Booster extension.
	 */
	public static function assert_plugin_file_allowed( mixed $identifier ): void {
		if ( self::is_protected_plugin_file( $identifier ) ) {
			self::reject_self_update();
		}
	}

	/**
	 * Reject operations targeting Booster Core while allowing non-destructive unlinking of previously managed extensions.
	 *
	 * @throws RuntimeException When the identifier names Booster Core.
	 */
	public static function assert_core_plugin_file_allowed( mixed $identifier ): void {
		if ( self::is_booster_plugin_file( $identifier ) ) {
			self::reject_self_update();
		}
	}

	/** @throws RuntimeException Always rejects protected Booster targets after logging the blocked event. */
	private static function reject_self_update(): never {
		BoosterLogger::log(
			'mutation guard blocked deployment',
			array(
				'step'  => 'plugin_file_guard',
				'event' => 'self_update_blocked',
			)
		);
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		throw new RuntimeException( self::guard_message( 'ran_booster_self_update_blocked' ) );
	}

	/**
	 * @param list<string> $identifiers
	 */
	public static function assert_bulk_admin_allowed( string $package_type, array $identifiers ): void {
		self::assert_package_mutation_allowed();

		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true ) || array() === $identifiers ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
			throw new RuntimeException( self::guard_message( 'ran_booster_bulk_operation_invalid' ) );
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
			throw new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_FILE_MODS_DISABLED, self::guard_message( 'ran_booster_file_mods_disabled' ) );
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
			throw new RuntimeException( self::guard_message( 'ran_booster_target_count_exceeded' ) );
		}
	}

	/** A plugin install folder that a case-folding filesystem would treat as Booster's own or a listed Booster extension's. */
	public static function is_booster_folder( string $type, string $folder ): bool {
		if ( 'plugin' !== $type ) {
			return false;
		}
		if ( PackageDirectory::names_collide( 'ran-booster', $folder ) ) {
			return true;
		}
		foreach ( self::listed_extension_plugin_files() as $plugin_file ) {
			if ( PackageDirectory::names_collide( PackageDirectory::installed_slug( 'plugin', $plugin_file ), $folder ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determine whether an installed plugin or theme identifier points to a version-controlled working copy.
	 */
	public static function is_working_copy_identifier( string $type, string $identifier ): bool {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return false;
		}
		$folder = explode( '/', $identifier, 2 )[0];
		if ( substr_count( $identifier, '/' ) !== ( 'plugin' === $type ? 1 : 0 ) || ! PackageDirectory::is_valid_name( $folder ) ) {
			return false;
		}
		$root = 'plugin' === $type
			? ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' )
			: ( function_exists( __NAMESPACE__ . '\\get_theme_root' ) || function_exists( 'get_theme_root' ) ? get_theme_root( $identifier ) : '' );

		return '' !== $root && TargetWorkingCopy::is_working_copy( rtrim( $root, '/\\' ) . '/' . $folder );
	}

	public static function assert_not_booster_plugin( Package $package ): void {
		$identifier = (string) $package->get_identifier();
		if ( $package instanceof Plugin && str_contains( $identifier, '/' ) && self::is_booster_folder( 'plugin', PackageDirectory::installed_slug( 'plugin', $identifier ) ) ) {
			self::assert_plugin_file_allowed( self::BOOSTER_PLUGIN_FILE );
		}
	}

	public static function maintenance_active( ?string $maintenance_path = null ): bool {
		$path = null !== $maintenance_path && '' !== trim( $maintenance_path )
			? $maintenance_path
			: ( defined( 'ABSPATH' ) ? rtrim( (string) constant( 'ABSPATH' ), '/\\' ) . '/.maintenance' : '' );

		return '' !== $path && ( file_exists( $path ) || is_link( $path ) );
	}

	/**
	 * Shared local pre-install safety guard across Branch, Prospective Release and Switch tracks.
	 *
	 * @param (callable(string, string): (?bool))|null $destination_exists
	 * @param (callable(string, string): bool)|null    $unresolved_attempt
	 * @return 'source_paused'|'file_mods_disabled'|'self_update_blocked'|'destination_exists'|'unresolved_attempt'|'maintenance_active'|null
	 */
	public static function pre_install_blocker( string $type, string $folder, PackageSource $source, ?string $identifier = null, bool $check_file_mods = false, bool $check_destination = false, ?callable $destination_exists = null, ?callable $unresolved_attempt = null, bool $check_maintenance = false, ?string $maintenance_path = null ): ?string {
		return match ( true ) {
			PackageSourceGate::pauses( $source, fresh: true ) => 'source_paused',
			$check_file_mods && self::file_mods_disabled() => 'file_mods_disabled',
			self::is_booster_folder( $type, $folder ) || ( null !== $identifier && self::is_protected_plugin_file( $identifier ) ) => 'self_update_blocked',
			$check_destination && true === ( null !== $destination_exists ? $destination_exists( $type, $folder ) : self::install_destination_exists( $type, $folder ) ) => 'destination_exists',
			null !== $unresolved_attempt && null !== $identifier && $unresolved_attempt( $type, $identifier ) => 'unresolved_attempt',
			$check_maintenance && self::maintenance_active( $maintenance_path ) => 'maintenance_active',
			default => null,
		};
	}

	/**
	 * Anything already at an install destination, including an empty folder, a
	 * dangling link, or an entry whose name differs only in ASCII letter case.
	 */
	public static function install_destination_exists( string $type, string $folder ): bool {
		return true === self::install_destination_state( $type, $folder );
	}

	/**
	 * Probe whether an install destination is occupied (true), positively absent (false),
	 * or unverifiable (null) when any destination root cannot be inspected.
	 */
	public static function install_destination_state( string $type, string $folder ): ?bool {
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

		$unknown = false;
		foreach ( array_unique( $roots ) as $root ) {
			$state = self::root_has_destination_entry( $root, $folder );
			if ( true === $state ) {
				return true;
			}
			if ( null === $state ) {
				$unknown = true;
			}
		}

		return $unknown ? null : false;
	}

	private static function root_has_destination_entry( string $root, string $folder ): ?bool {
		if ( '' === $root ) {
			return null;
		}
		$path = rtrim( $root, '/\\' ) . '/' . $folder;
		if ( file_exists( $path ) || is_link( $path ) ) {
			return true;
		}

		return self::directory_has_colliding_entry( $root, $folder );
	}

	private static function directory_has_colliding_entry( string $root, string $folder ): ?bool {
		if ( ! is_dir( $root ) || ! is_readable( $root ) || ( '/' === DIRECTORY_SEPARATOR && ! is_executable( $root ) ) ) {
			return null;
		}
		$entries = scandir( $root );
		if ( ! is_array( $entries ) ) {
			return null;
		}
		foreach ( $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry && PackageDirectory::names_collide( $entry, $folder ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Read persisted active state from raw options (is_plugin_active() requires wp-admin;
	 * get_stylesheet()/get_template() apply theme-preview filters; managed ops are single-site).
	 */
	public static function is_package_active( string $type, string $identifier ): bool {
		return 'plugin' === $type
			? in_array( $identifier, (array) get_option( 'active_plugins', array() ), true )
			: in_array( $identifier, array( (string) get_option( 'stylesheet', '' ), (string) get_option( 'template', '' ) ), true );
	}

	public static function is_booster_plugin_file( mixed $identifier ): bool {
		return is_string( $identifier ) && self::BOOSTER_PLUGIN_FILE === trim( str_replace( '\\', '/', $identifier ) );
	}

	/** Whether an identifier names a listed first-party Booster extension plugin file from Core's catalogue. */
	public static function is_booster_extension_plugin_file( mixed $identifier ): bool {
		return is_string( $identifier )
			&& in_array( trim( str_replace( '\\', '/', $identifier ) ), self::listed_extension_plugin_files(), true );
	}

	/** Whether an identifier names Booster Core or a listed first-party Booster extension plugin file. */
	public static function is_protected_plugin_file( mixed $identifier ): bool {
		return self::is_booster_plugin_file( $identifier ) || self::is_booster_extension_plugin_file( $identifier );
	}

	/** Whether a plugin identifier targets Booster Core, a listed extension plugin file, or a case-colliding protected folder. */
	public static function is_protected_plugin_identifier( mixed $identifier ): bool {
		return self::is_protected_plugin_file( $identifier )
			|| ( is_string( $identifier ) && str_contains( $identifier, '/' ) && self::is_booster_folder( 'plugin', PackageDirectory::installed_slug( 'plugin', $identifier ) ) );
	}

	/**
	 * Derive protected first-party extension plugin basenames directly from Core's catalogue.
	 *
	 * @return list<string>
	 */
	private static function listed_extension_plugin_files(): array {
		$files = array();
		foreach ( Booster::extension_declarations( false ) as $extension ) {
			$plugin = $extension['plugin'] ?? null;
			if ( is_string( $plugin ) && '' !== trim( $plugin ) ) {
				$files[] = trim( str_replace( '\\', '/', $plugin ) );
			}
		}

		return $files;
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

	private static function guard_message( string $code ): string {
		if ( ! function_exists( '__' ) || ( function_exists( 'did_action' ) && 0 === did_action( 'init' ) ) ) {
			return $code;
		}

		return match ( $code ) {
			'ran_booster_self_update_blocked'    => __( 'Booster cannot manage its own plugin files.', 'ran-booster' ),
			'ran_booster_bulk_operation_invalid' => __( 'The bulk package operation is invalid.', 'ran-booster' ),
			'ran_booster_file_mods_disabled'     => __( 'WordPress file modifications are disabled for this site.', 'ran-booster' ),
			default                              => __( 'A webhook delivery matches too many managed packages.', 'ran-booster' ),
		};
	}
}
