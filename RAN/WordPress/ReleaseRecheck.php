<?php

declare(strict_types=1);

namespace RAN\WordPress;

use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use Throwable;

/** Clears cached update offers for specific managed packages without wiping unrelated offers. */
final class ReleaseRecheck {

	/** Per-identity offer maps in WordPress's update transient; `checked` is intentionally preserved. */
	private const OFFER_MAPS = array( 'response', 'no_update', 'ran_wp_release_updater_metadata_offers' );

	public static function would_reset( PackageSource $source, DeploymentPolicy $before, DeploymentPolicy $after ): bool {
		return PackageSource::RELEASE_ASSET === $source
			&& ( DeploymentPolicy::DISABLED === $before ) !== ( DeploymentPolicy::DISABLED === $after );
	}

	/**
	 * Remove cached update offers for the named targets while keeping `checked` and unrelated packages intact.
	 * Falls back to deleting the type transient only when no target identifier is given or persistence fails.
	 * Failure never blocks a committed policy or source change.
	 */
	public static function request( string $package_type, string ...$identifiers ): void {
		$transient_name = 'plugin' === $package_type ? 'update_plugins' : 'update_themes';
		$targets        = array_values( array_unique( array_filter( $identifiers, static fn ( string $id ): bool => '' !== $id ) ) );
		if ( array() === $targets ) {
			self::delete_transient( $transient_name );

			return;
		}
		try {
			$transient = get_site_transient( $transient_name );
			if ( ! is_object( $transient ) ) {
				return;
			}
			$copy    = clone $transient;
			$changed = false;
			foreach ( self::OFFER_MAPS as $map ) {
				if ( ! isset( $copy->{$map} ) || ! is_array( $copy->{$map} ) ) {
					continue;
				}
				foreach ( $targets as $target ) {
					if ( array_key_exists( $target, $copy->{$map} ) ) {
						unset( $copy->{$map}[ $target ] );
						$changed = true;
					}
				}
			}
			if ( ! $changed ) {
				return;
			}
			if ( ! set_site_transient( $transient_name, $copy ) ) {
				$stored = get_site_transient( $transient_name );
				if ( is_object( $stored ) && self::has_any_target( $stored, $targets ) ) {
					self::delete_transient( $transient_name );
				}
			}
		} catch ( Throwable ) {
			self::delete_transient( $transient_name );
		}
	}

	/** @param list<string> $targets */
	private static function has_any_target( object $transient, array $targets ): bool {
		foreach ( self::OFFER_MAPS as $map ) {
			if ( ! isset( $transient->{$map} ) || ! is_array( $transient->{$map} ) ) {
				continue;
			}
			foreach ( $targets as $target ) {
				if ( array_key_exists( $target, $transient->{$map} ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private static function delete_transient( string $transient_name ): void {
		try {
			delete_site_transient( $transient_name );
		} catch ( Throwable ) {
			return;
		}
	}
}
