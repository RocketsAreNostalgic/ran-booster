<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use Closure;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

/**
 * Gives a test WordPress's update-call shape on the real call stack: wp_update_plugins() and wp_update_themes()
 * save their transient, run each package's check, then save it again, and set_site_transient() runs its
 * pre-save hook, writes and then fires the save action Booster listens on.
 */
final class UpdateCallDouble {
	/** @var list<string> Each transient save, in order, with an unchanged one marked. */
	public static array $written = array();
	/** Runs where WordPress's pre_set_site_transient_* filter runs, before the write. */
	public static ?Closure $before_write = null;

	/** @param Closure(): mixed ...$packages */
	public static function wp_update_plugins( Closure ...$packages ): void {
		self::set_site_transient( 'update_plugins' );
		foreach ( $packages as $package ) {
			$package();
		}
		self::set_site_transient( 'update_plugins' );
	}

	/** @param Closure(): mixed ...$packages */
	public static function wp_update_themes( Closure ...$packages ): void {
		self::set_site_transient( 'update_themes' );
		foreach ( $packages as $package ) {
			$package();
		}
		self::set_site_transient( 'update_themes', true );
	}

	/** Runs one update call by its transient name. */
	public static function update( string $transient, Closure ...$packages ): void {
		if ( 'update_plugins' === $transient ) {
			self::wp_update_plugins( ...$packages );
		} else {
			self::wp_update_themes( ...$packages );
		}
	}

	/** An unchanged value is skipped before the write, so only the pre-update filter sees it. */
	public static function set_site_transient( string $transient, bool $unchanged = false ): void {
		if ( null !== self::$before_write ) {
			( self::$before_write )();
		}
		if ( $unchanged ) {
			self::$written[] = "{$transient} unchanged";
			$same            = (object) array( 'last_checked' => 1 );
			ManagedReleaseTargetRegistrar::announce_unchanged_update_checks( $same, clone $same, "_site_transient_{$transient}" );
			return;
		}
		self::$written[] = $transient;
		ManagedReleaseTargetRegistrar::announce_update_checks( $transient );
	}
}
