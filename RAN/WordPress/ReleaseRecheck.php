<?php
/**
 * Targeted cache eviction and conditional ETag invalidation for WordPress update transients.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\WordPress;

use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use Throwable;

/** Clears cached update offers and conditional ETags for managed packages without wiping unrelated offers. */
final class ReleaseRecheck {

	/** Shared updater sidecar storing per-target conditional ETag state on WordPress update transients. */
	private const CONDITIONAL_MAP = 'ran_wp_release_updater_conditional';

	/** Per-identity offer and conditional-request maps in WordPress's update transient; `checked` is intentionally preserved. */
	private const OFFER_MAPS = array( 'response', 'no_update', 'ran_wp_release_updater_metadata_offers', self::CONDITIONAL_MAP );

	public static function would_reset( PackageSource $source, DeploymentPolicy $before, DeploymentPolicy $after ): bool {
		return PackageSource::RELEASE_ASSET === $source
			&& ( DeploymentPolicy::DISABLED === $before ) !== ( DeploymentPolicy::DISABLED === $after );
	}

	/**
	 * Remove cached update offers for the named targets and mark the type transient stale so
	 * the next WordPress administration load runs a fresh update check, while keeping `checked`,
	 * `translations`, and unrelated packages' offers intact until that check replaces them.
	 * Falls back to deleting the type transient only when no target identifier is given or persistence fails.
	 * Failure never blocks a committed policy or source change.
	 */
	public static function request( string $package_type, string ...$identifiers ): void {
		self::update_transient( $package_type, true, ...$identifiers );
	}

	/**
	 * Remove cached update offers for the named targets without forcing a fresh site-wide check,
	 * keeping `checked`, `last_checked`, `translations`, and unrelated packages' offers intact.
	 * Falls back to deleting the type transient only when no target identifier is given or persistence fails.
	 */
	public static function evict( string $package_type, string ...$identifiers ): void {
		self::update_transient( $package_type, false, ...$identifiers );
	}

	/**
	 * Clear conditional ETag sidecars across plugin and theme update transients (or for specific targets
	 * when $package_type and $identifiers are supplied) so the next check fetches fresh data instead of
	 * a stale 304 not_modified. Preserves cached offers, `checked`, `last_checked`, and `translations`,
	 * and never throws.
	 */
	public static function clear_conditional_etags( ?string $package_type = null, string ...$identifiers ): void {
		$transients = null === $package_type ? array( 'update_plugins', 'update_themes' ) : array( 'plugin' === $package_type ? 'update_plugins' : 'update_themes' );
		$targets    = array_values( array_unique( array_filter( $identifiers, static fn ( string $id ): bool => '' !== $id ) ) );
		$property   = self::CONDITIONAL_MAP;
		foreach ( $transients as $transient_name ) {
			try {
				for ( $attempt = 0; $attempt < 2; ++$attempt ) {
					$transient = self::read_raw_transient( $transient_name );
					if ( ! is_object( $transient ) || ! isset( $transient->{$property} ) || array() === $transient->{$property} ) {
						break;
					}
					$copy = clone $transient;
					if ( array() === $targets || ! isset( $copy->{$property} ) || ! is_array( $copy->{$property} ) ) {
						unset( $copy->{$property} );
					} else {
						$removed = 0;
						$total   = count( $copy->{$property} );
						foreach ( $targets as $target ) {
							if ( array_key_exists( $target, $copy->{$property} ) ) {
								unset( $copy->{$property}[ $target ] );
								++$removed;
							}
						}
						if ( 0 === $removed ) {
							break;
						}
						if ( $removed === $total ) {
							unset( $copy->{$property} );
						}
					}
					if ( self::write_raw_transient( $transient_name, $copy ) ) {
						break;
					}
				}
			} catch ( Throwable ) {
				continue;
			}
		}
	}

	private static function update_transient( string $package_type, bool $schedule_recheck, string ...$identifiers ): void {
		$normalized_type = 'plugin' === $package_type ? 'plugin' : 'theme';
		ManagedReleaseTargetRegistrar::invalidate_cached_offers( $normalized_type );
		$transient_name = 'plugin' === $normalized_type ? 'update_plugins' : 'update_themes';
		$targets        = array_values( array_unique( array_filter( $identifiers, static fn ( string $id ): bool => '' !== $id ) ) );
		if ( array() === $targets ) {
			self::delete_transient( $transient_name );

			return;
		}
		try {
			$transient = self::read_raw_transient( $transient_name );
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
			if ( $schedule_recheck && isset( $copy->last_checked ) ) {
				unset( $copy->last_checked );
				$changed = true;
			}
			if ( ! $changed ) {
				return;
			}
			if ( ! self::write_raw_transient( $transient_name, $copy ) ) {
				$stored = self::read_raw_transient( $transient_name );
				if ( is_object( $stored ) && ( self::has_any_target( $stored, $targets ) || ( $schedule_recheck && isset( $stored->last_checked ) ) ) ) {
					self::delete_transient( $transient_name );
				}
			}
		} catch ( Throwable ) {
			self::delete_transient( $transient_name );
		}
	}

	/**
	 * Read the stored update transient without running offer-projection read filters
	 * (`site_transient_update_*`), which may already hide unauthorized targets in memory.
	 */
	private static function read_raw_transient( string $transient_name ): mixed {
		if ( ( function_exists( __NAMESPACE__ . '\\wp_using_ext_object_cache' ) || function_exists( 'wp_using_ext_object_cache' ) )
			&& wp_using_ext_object_cache()
			&& ( function_exists( __NAMESPACE__ . '\\wp_cache_get' ) || function_exists( 'wp_cache_get' ) ) ) {
			return wp_cache_get( $transient_name, 'site-transient' );
		}
		if ( function_exists( __NAMESPACE__ . '\\get_site_option' ) || function_exists( 'get_site_option' ) ) {
			return get_site_option( '_site_transient_' . $transient_name );
		}

		return ( function_exists( __NAMESPACE__ . '\\get_site_transient' ) || function_exists( 'get_site_transient' ) ) ? get_site_transient( $transient_name ) : false;
	}

	/**
	 * Persist the updated snapshot without firing `pre_set_site_transient_update_*`
	 * check hooks, falling back to `set_site_transient()` when raw option APIs are absent.
	 */
	private static function write_raw_transient( string $transient_name, object $value ): bool {
		if ( ( function_exists( __NAMESPACE__ . '\\wp_using_ext_object_cache' ) || function_exists( 'wp_using_ext_object_cache' ) )
			&& wp_using_ext_object_cache()
			&& ( function_exists( __NAMESPACE__ . '\\wp_cache_set' ) || function_exists( 'wp_cache_set' ) ) ) {
			return wp_cache_set( $transient_name, $value, 'site-transient', 0 );
		}
		if ( function_exists( __NAMESPACE__ . '\\update_site_option' ) || function_exists( 'update_site_option' ) ) {
			return update_site_option( '_site_transient_' . $transient_name, $value );
		}

		return ( function_exists( __NAMESPACE__ . '\\set_site_transient' ) || function_exists( 'set_site_transient' ) ) ? set_site_transient( $transient_name, $value ) : false;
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
