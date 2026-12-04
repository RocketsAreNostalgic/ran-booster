<?php

declare(strict_types=1);

namespace RAN\Tests\Support;

require_once __DIR__ . '/../Deployment/PackageInstalledActionWordPressFunctions.php';

use PHPUnit\Framework\Assert;
use RAN\Deployment\PackageInstalledAction;

/** Reads what ran_booster_package_installed fired through its recorded plugin API. */
final class PackageInstalledActionRecorder {

	/** The documented context keys, in order; nothing else is ever passed. */
	public const KEYS = array( 'package_type', 'identifier', 'slug', 'path', 'source', 'trigger', 'version', 'previous_version', 'branch', 'commit', 'release_tag' );

	public static function reset(): void {
		unset( $GLOBALS['ran_booster_package_installed_listeners'], $GLOBALS['ran_booster_package_installed_fired'] );
	}

	public static function listen( callable $listener ): void {
		\RAN\Deployment\add_action( PackageInstalledAction::HOOK, $listener );
	}

	/**
	 * WordPress deleting an option row, as its option API announces it.
	 *
	 * @phpstan-impure
	 */
	public static function delete_option( string $option ): void {
		\RAN\Deployment\do_action( 'deleted_option', $option );
	}

	/**
	 * @phpstan-impure
	 * @return list<array<string, mixed>> Every context fired, each checked against the documented shape.
	 */
	public static function fired(): array {
		$contexts = array();
		foreach ( $GLOBALS['ran_booster_package_installed_fired'] ?? array() as $event ) {
			if ( PackageInstalledAction::HOOK === $event[0] ) {
				Assert::assertCount( 1, $event[1] );
				Assert::assertIsArray( $event[1][0] );
				Assert::assertSame( self::KEYS, array_keys( $event[1][0] ) );
				$contexts[] = $event[1][0];
			}
		}

		return $contexts;
	}

	public static function theme_root( string $stylesheet ): string {
		return function_exists( 'RAN\\Deployment\\get_theme_root' ) ? \RAN\Deployment\get_theme_root( $stylesheet ) : \get_theme_root( $stylesheet );
	}
}
