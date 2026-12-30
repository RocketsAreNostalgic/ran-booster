<?php
/**
 * Tests when the extension catalogue may translate display text.
 */

declare(strict_types=1);

namespace RAN\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionsController;
use RAN\Booster;
use RAN\Internal\CoreContainer;

/**
 * The extension catalogue is read while the plugin file loads (to register native updates for installed
 * extensions), before the textdomain is available. That path must not translate anything.
 * One isolated process keeps the global WordPress functions out of the rest of the suite.
 */
final class BoosterExtensionCatalogueEarlyTranslationTest extends TestCase {

	/** Update registration must stay untranslated until display text is available after init. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_catalogue_only_translates_for_display_after_init(): void {
		$GLOBALS['ran_booster_test_init_has_run'] = false;
		require_once __DIR__ . '/BoosterExtensionCatalogueEarlyTranslationFunctions.php';

		$declarations = Booster::extension_declarations( false );

		self::assertNotSame( array(), $declarations );
		foreach ( $declarations as $extension ) {
			self::assertSame( '', $extension['description'] );
			self::assertSame( '', $extension['availability'] );
			self::assertSame( array(), $extension['requirements'] );
			self::assertSame( array(), $extension['features'] );
			self::assertIsArray( $extension['changelog'] );
			self::assertNotSame( array(), $extension['changelog'] );
			foreach ( $extension['changelog'] as $entry ) {
				self::assertIsArray( $entry );
				self::assertSame( array(), $entry['changes'] );
			}
			self::assertIsString( $extension['plugin'] );
			self::assertNotSame( '', $extension['plugin'] );
		}

		$cards = $this->cards( false );

		self::assertNotSame( array(), $cards );
		foreach ( $cards as $card ) {
			// The keys the native update registration requires (ExtensionUpdates::valid()).
			foreach ( array( 'plugin', 'release_version', 'asset_sha256', 'repository', 'repository_id', 'canonical_update_uri', 'state' ) as $key ) {
				self::assertIsString( $card[ $key ] );
				self::assertNotSame( '', $card[ $key ], $key );
			}
			self::assertIsBool( $card['compatible'] );
			self::assertSame( '', $card['compatibility_label'] );
		}

		$GLOBALS['ran_booster_test_init_has_run'] = true;

		foreach ( Booster::extension_declarations() as $extension ) {
			self::assertStringStartsWith( '[translated] ', $extension['description'] );
			self::assertStringStartsWith( '[translated] ', $extension['availability'] );
			self::assertNotSame( array(), $extension['requirements'] );
			self::assertIsArray( $extension['changelog'] );
			self::assertNotSame( array(), $extension['changelog'] );
			foreach ( $extension['changelog'] as $entry ) {
				self::assertIsArray( $entry );
				self::assertIsArray( $entry['changes'] );
				self::assertNotSame( array(), $entry['changes'] );
				foreach ( $entry['changes'] as $change ) {
					self::assertIsString( $change );
					self::assertStringStartsWith( '[translated] ', $change );
				}
			}
		}
		foreach ( $this->cards( true ) as $card ) {
			self::assertStringStartsWith( '[translated] ', $card['compatibility_label'] );
		}
	}

	/** @return list<array<string, mixed>> */
	private function cards( bool $translated ): array {
		return ( new ExtensionsController( new CoreContainer() ) )->cards( array(), $translated );
	}
}
