<?php

declare(strict_types=1);

namespace RAN\Deployment;

use RAN\Logging\BoosterLogger;
use Throwable;

/**
 * The public `ran_booster_package_installed` action. Callers fire it once a managed package's files are installed
 * and the updater lock is released, so a listener can neither hold the lock nor turn the install into a failure.
 */
final class PackageInstalledAction {

	public const HOOK = 'ran_booster_package_installed';

	private const TRIGGERS = array( 'manual', 'reinstall', 'push', 'update', 'switch' );

	/**
	 * Fire the action with a read-only context of Booster's own package facts; a listener's exception is logged by
	 * class and code only.
	 */
	public static function announce( string $type, string $identifier, string $source, string $trigger, ?string $version, ?string $previous_version, ?string $branch = null, ?string $commit = null, ?string $release_tag = null ): void {
		try {
			if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ! in_array( $source, array( 'branch', 'releases' ), true )
				|| ! in_array( $trigger, self::TRIGGERS, true ) || null === self::text( $identifier ) ) {
				return;
			}
			$folder = 'plugin' === $type ? strstr( $identifier, '/', true ) : $identifier;
			$root   = 'plugin' === $type ? WP_PLUGIN_DIR : get_theme_root( $identifier );
			if ( false === $folder || '' === $folder || ! is_string( $root ) ) {
				return;
			}
			$branch_source = 'branch' === $source;
			do_action(
				'ran_booster_package_installed',
				array(
					'package_type'     => $type,
					'identifier'       => $identifier,
					'slug'             => $folder,
					'path'             => rtrim( $root, '/\\' ) . '/' . $folder,
					'source'           => $source,
					'trigger'          => $trigger,
					'version'          => self::text( $version ),
					'previous_version' => self::text( $previous_version ),
					'branch'           => $branch_source ? self::text( $branch ) : null,
					'commit'           => $branch_source && null !== $commit && 1 === preg_match( '/\A[0-9a-f]{7,64}\z/D', $commit ) ? $commit : null,
					'release_tag'      => $branch_source ? null : self::text( $release_tag ),
				)
			);
		} catch ( Throwable $failure ) {
			// A listener that throws leaves the hook on WordPress's current-filter stack; later doing_action() checks would misreport it.
			if ( isset( $GLOBALS['wp_current_filter'] ) && is_array( $GLOBALS['wp_current_filter'] ) && self::HOOK === end( $GLOBALS['wp_current_filter'] ) ) {
				array_pop( $GLOBALS['wp_current_filter'] );
			}
			BoosterLogger::log_exception(
				'package installed listener failed',
				$failure,
				array(
					'step'      => 'package_installed_action',
					'operation' => $trigger,
					'source'    => $type,
				)
			);
		}
	}

	/**
	 * WordPress's automatic updater holds its lock past upgrader completion and releases it with delete_option(),
	 * so an automatic update announces only once that option row is gone.
	 *
	 * @param array{type: string, identifier: string, source: string, trigger: string, version: ?string, previous_version: ?string, branch?: ?string, commit?: ?string, release_tag?: ?string} $arguments
	 */
	public static function announce_after_wordpress_lock( array $arguments ): void {
		$listener = static function ( mixed $option ) use ( &$listener, $arguments ): void {
			if ( 'auto_updater.lock' !== $option ) {
				return;
			}
			remove_action( 'deleted_option', $listener );
			self::announce( ...$arguments );
		};
		add_action( 'deleted_option', $listener );
	}

	private static function text( ?string $value ): ?string {
		return null === $value || '' === $value || strlen( $value ) > 255 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ? null : $value;
	}
}
