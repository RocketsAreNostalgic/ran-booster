<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminRoutes;
use RAN\Admin\BoosterNoticeScope;

final class BoosterNoticeScopeTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_current_screen_is_observed_fresh_and_malformed_ids_are_rejected(): void {
		require_once dirname( __DIR__ ) . '/Support/BoosterNoticeScopeWordPressFunctions.php';

		foreach ( array( null, 'plugins', array( 'id' => 'plugins' ), (object) array(), (object) array( 'id' => null ), (object) array( 'id' => 1 ), (object) array( 'id' => array( 'plugins' ) ) ) as $screen ) {
			$GLOBALS['ran_booster_notice_scope_screen'] = $screen;
			self::assertFalse( BoosterNoticeScope::allows() );
			self::assertFalse( BoosterNoticeScope::is_booster_screen() );
		}

		$screen                                     = (object) array( 'id' => 'plugins' );
		$GLOBALS['ran_booster_notice_scope_screen'] = $screen;
		self::assertTrue( BoosterNoticeScope::allows() );
		self::assertFalse( BoosterNoticeScope::is_booster_screen() );
		$screen->id = 'toplevel_page_ran-booster';
		self::assertTrue( BoosterNoticeScope::allows() );
		self::assertTrue( BoosterNoticeScope::is_booster_screen() );
		$screen->id = 'booster_page_ran-booster-plugins';
		self::assertTrue( BoosterNoticeScope::allows() );
		self::assertTrue( BoosterNoticeScope::is_booster_screen() );
		foreach ( array( 'booster_page_unrelated', 'ran-booster_page_ran-booster-plugins', 'settings_page_ran-booster' ) as $unrelated_screen ) {
			$screen->id = $unrelated_screen;
			self::assertFalse( BoosterNoticeScope::allows(), $unrelated_screen );
			self::assertFalse( BoosterNoticeScope::is_booster_screen(), $unrelated_screen );
		}
		unset( $screen->id );
		self::assertFalse( BoosterNoticeScope::allows() );
		self::assertFalse( BoosterNoticeScope::is_booster_screen() );
		$GLOBALS['ran_booster_notice_scope_screen'] = new class() {
			public function __isset( string $name ): bool {
				return 'id' === $name;
			}

			public function __get( string $name ): mixed {
				return 'id' === $name ? 'toplevel_page_ran-booster' : null;
			}
		};
		self::assertTrue( BoosterNoticeScope::allows() );
		self::assertTrue( BoosterNoticeScope::is_booster_screen() );
	}
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_render_defers_only_booster_output_and_cleans_up_after_exceptions(): void {
		require_once dirname( __DIR__ ) . '/Support/BoosterNoticeScopeWordPressFunctions.php';
		$GLOBALS['ran_booster_notice_scope_screen'] = (object) array( 'id' => 'plugins' );
		ob_start();
		BoosterNoticeScope::render(
			static function (): void {
				echo 'global';
			}
		);
		self::assertSame( 'global', ob_get_clean() );
		$GLOBALS['ran_booster_notice_scope_screen']->id = 'toplevel_page_ran-booster';
		ob_start();
		BoosterNoticeScope::render(
			static function (): void {
				echo 'first';
			}
		);
		BoosterNoticeScope::render(
			static function (): void {
				echo 'second';
			}
		);
		self::assertSame( '', ob_get_clean() );
		$level = ob_get_level();
		try {
			BoosterNoticeScope::render(
				static function (): void {
					echo 'discard';
					throw new \RuntimeException( 'failure' );
				}
			);
			self::fail( 'Expected exception' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'failure', $exception->getMessage() );
		}
		self::assertSame( $level, ob_get_level() );
		ob_start();
		BoosterNoticeScope::render_shell_notices();
		BoosterNoticeScope::render_shell_notices();
		self::assertSame( 'firstsecond', ob_get_clean() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_submenu_scope_tracks_wordpress_translated_menu_hook_prefix_and_falls_back_when_unregistered(): void {
		require_once dirname( __DIR__ ) . '/Support/BoosterNoticeScopeWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/PluginPageHooknameWordPressFunctions.php';

		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;
		self::assertSame( 'propulseur_page_ran-booster-plugins', AdminRoutes::submenu_hook( 'ran-booster-plugins' ) );

		$GLOBALS['ran_booster_notice_scope_screen'] = (object) array( 'id' => 'propulseur_page_ran-booster-plugins' );
		self::assertTrue( BoosterNoticeScope::allows() );
		self::assertTrue( BoosterNoticeScope::is_booster_screen() );

		foreach ( array( 'propulseur_page_unrelated', 'booster_page_ran-booster-plugins', 'ran-booster_page_ran-booster-plugins' ) as $rejected ) {
			$GLOBALS['ran_booster_notice_scope_screen'] = (object) array( 'id' => $rejected );
			self::assertFalse( BoosterNoticeScope::allows(), $rejected );
			self::assertFalse( BoosterNoticeScope::is_booster_screen(), $rejected );
		}

		// Empty or unregistered `admin_page_*` WordPress responses fall back to the default Booster prefix.
		foreach (
			array(
				static fn ( string $slug ): string => 'admin_page_' . $slug,
				static fn (): string => '',
			) as $fallback_resolver
		) {
			$GLOBALS['ran_booster_test_plugin_page_hookname'] = $fallback_resolver;
			self::assertSame( 'booster_page_ran-booster-settings', AdminRoutes::submenu_hook( 'ran-booster-settings' ) );
		}
	}
}
