<?php
/**
 * Scrollable table landmark, stylesheet consolidation, and cross-primitive a11y
 * contract tests for Booster's unified admin UI shell (#2751).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use RAN\Admin\Component\AdminDisclosure;
use RAN\Admin\Component\SwitchRow;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Verifies cross-primitive a11y invariants, scrollable table landmarks, and stylesheet consolidation. */
final class AdminUiShellParityContractTest extends AdminAssetContractTestCase {

	public function test_disclosure_summary_omits_bare_headings_and_switch_fallback_uses_span_only(): void {
		$disclosure = AdminDisclosure::markup( 'package-branch-settings', 'Branch', '<p>Body</p>', array( 'heading_tag' => 'h4' ) );
		self::assertDoesNotMatchRegularExpression( '/<summary\b[^>]*>[\s\S]*?<h[1-6]\b/i', $disclosure );
		self::assertStringContainsString( 'role="heading" aria-level="4"', $disclosure );

		$switch = SwitchRow::markup( 'general-preference', 'ran-pref', 'ran_pref', 'Enable alerts' );
		self::assertStringContainsString( '<span class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback>', $switch );
		self::assertDoesNotMatchRegularExpression( '/<label\b[^>]*data-ran-booster-ui-switch-fallback/', $switch );
	}

	public function test_every_data_table_wrap_declares_focusable_region_and_no_thead_uses_td(): void {
		$root      = dirname( __DIR__, 2 );
		$wrap_hits = 0;
		$offenders = array();

		foreach ( array( 'views', 'RAN/Admin' ) as $dir ) {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
					continue;
				}
				$relative = substr( $file->getPathname(), strlen( $root ) + 1 );
				$markup   = (string) preg_replace( '/<\?php[\s\S]*?\?>/', 'PHP_EXPR', $this->read_path( $file->getPathname() ) );
				preg_match_all( '/<div\b[^>]*\bclass="[^"]*\bran-booster-data-table-wrap\b[^"]*"[^>]*>/', $markup, $wraps );
				foreach ( $wraps[0] as $tag ) {
					++$wrap_hits;
					if ( ! str_contains( $tag, 'role="region"' ) || ! str_contains( $tag, 'tabindex="0"' ) || ! str_contains( $tag, 'aria-label="' ) ) {
						$offenders[] = $relative . ' missing region/tabindex/aria-label on .ran-booster-data-table-wrap';
					}
				}
				if ( 1 === preg_match( '/<thead\b[^>]*>[\s\S]*?<td\b[\s\S]*?<\/thead>/i', $markup ) ) {
					$offenders[] = $relative . ' uses <td> inside <thead>';
				}
			}
		}

		self::assertGreaterThanOrEqual( 7, $wrap_hits );
		self::assertSame( array(), $offenders );
	}

	public function test_confirm_action_rules_live_in_one_primitive_sheet_and_readiness_values_avoid_last_child(): void {
		$root           = dirname( __DIR__, 2 );
		$stylesheets    = glob( $root . '/assets/{ran-booster/*.css,*.css}', GLOB_BRACE );
		$confirm_owners = array();
		$brittle_items  = array();
		$has_message    = false;
		self::assertIsArray( $stylesheets );

		foreach ( $stylesheets as $file ) {
			$relative = substr( $file, strlen( $root ) + 1 );
			$css      = (string) preg_replace( '#/\*[\s\S]*?\*/#', '', $this->read_path( $file ) );
			if ( 1 === preg_match( '/\.ran-booster-confirm-action(?:\b|__|--)/', $css ) ) {
				$confirm_owners[] = $relative;
			}
			if ( 1 === preg_match( '/\.ran-booster-readiness-item\s*>\s*span:last-child\b/', $css ) ) {
				$brittle_items[] = $relative;
			}
			$has_message = $has_message || 1 === preg_match( '/\.ran-booster-readiness-item__message\s*\{[^}]*color:\s*var\(--ran-booster-text-muted\);/', $css );
		}

		self::assertSame( array( 'assets/ran-booster/25-admin-primitives.css' ), $confirm_owners );
		self::assertSame( array(), $brittle_items );
		self::assertTrue( $has_message );
	}
}
