<?php

declare(strict_types=1);

namespace RAN\Tests;

use PHPUnit\Framework\TestCase;
use RAN\Plugin;
use RAN\Theme;
use WP_Theme;

require_once __DIR__ . '/Support/WpThemeStub.php';

final class PackageSlugTest extends TestCase {

	public function test_installed_plugin_slug_comes_from_its_word_press_identifier(): void {
		self::assertSame( 'installed-plugin', $this->plugin( 'installed-plugin/plugin.php' )->get_slug() );
		self::assertSame( 'single-plugin', $this->plugin( 'single-plugin.php' )->get_slug() );
	}

	public function test_installed_theme_slug_comes_from_its_stylesheet(): void {
		self::assertSame( 'installed-theme', $this->theme( 'installed-theme' )->get_slug() );
	}

	public function test_installed_folder_overrides_repository_subdirectory(): void {
		foreach ( array(
			$this->plugin( 'myplugin/plugin.php' ),
			$this->theme( 'mytheme' ),
		) as $package ) {
			$installed = $package instanceof Plugin ? 'myplugin' : 'mytheme';
			foreach ( array( 'packages/' . ucfirst( $installed ), 'packages/different-name' ) as $subdirectory ) {
				$package->set_subdirectory( $subdirectory );
				self::assertSame( $installed, $package->get_slug() );
				self::assertSame( $subdirectory, $package->get_subdirectory() );
			}
			$package->set_subdirectory( null );
			self::assertSame( $installed, $package->get_slug() );
		}
	}

	public function test_mixed_case_installed_identity_is_preserved(): void {
		self::assertSame( 'MixedCasePlugin', $this->plugin( 'MixedCasePlugin/plugin.php' )->get_slug() );
		self::assertSame( 'MixedCaseTheme', $this->theme( 'MixedCaseTheme' )->get_slug() );
	}

	private function plugin( string $file ): Plugin {
		return Plugin::from_wp_array( $file, array() );
	}

	private function theme( string $stylesheet ): Theme {
		return Theme::from_wp_theme_object( new WP_Theme( $stylesheet ) );
	}
}
