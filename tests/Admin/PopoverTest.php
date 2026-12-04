<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/AdminViewWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\Popover;

final class PopoverTest extends TestCase {

	public function test_the_no_javascript_fallback_is_a_closed_native_disclosure_with_a_named_toggle(): void {
		$html = Popover::markup( 'About captured events', '<p>Background.</p>' );

		self::assertSame(
			'<details class="ran-booster-popover" data-ran-booster-popover data-ran-booster-popover-close-label="Close">'
			. '<summary class="ran-booster-popover__toggle"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="screen-reader-text">About captured events</span></summary>'
			. '<div class="ran-booster-popover__content" data-ran-booster-popover-content><p>Background.</p></div>'
			. '</details>',
			$html
		);
		// Closed by default, so the background is one activation away and never duplicated.
		self::assertStringNotContainsString( ' open', $html );
		// No id: nothing may point aria-describedby at text the enhanced popover moves out of the page.
		self::assertStringNotContainsString( 'id=', $html );
	}

	public function test_the_label_and_close_label_are_escaped_and_content_is_passed_through(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Close'] = 'Fermer "x"';
		try {
			$html = Popover::markup( 'A <b>"label"</b> & more', '<p>Already <code>escaped</code> &amp; safe.</p>' );
		} finally {
			unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Close'] );
		}

		self::assertStringContainsString( '<span class="screen-reader-text">A &lt;b&gt;&quot;label&quot;&lt;/b&gt; &amp; more</span>', $html );
		self::assertStringContainsString( 'data-ran-booster-popover-close-label="Fermer &quot;x&quot;"', $html );
		self::assertStringContainsString( '<p>Already <code>escaped</code> &amp; safe.</p>', $html );
		self::assertStringNotContainsString( '<b>', $html );
	}

	public function test_print_prints_the_same_markup(): void {
		ob_start();
		Popover::print( 'Label', '<p>Text</p>' );
		self::assertSame( Popover::markup( 'Label', '<p>Text</p>' ), ob_get_clean() );
	}

	/**
	 * The migrated hints keep their existing msgids, each appears once in its
	 * view, and only background moved: the strings that must stay visible are
	 * still printed outside any popover.
	 */
	public function test_migrated_views_keep_msgids_and_leave_decision_copy_visible(): void {
		$views = dirname( __DIR__, 2 ) . '/views/';
		$moved = array(
			'settings-storage.php' => array(
				'Booster checks a private location and, if it is safe, updates wp-config.php. The encrypted file and its separate database key are created when you save the first credential.',
				'This proves decryption, canonical storage and the current registered Git provider credential shape. It does not contact a Git provider or prove that a credential is still active. Adoption changes only Booster’s owned wp-config.php pointer; it does not move or delete files.',
			),
			'settings-general.php' => array(
				'Branch packages have a separate expanded-content ceiling of %1$s MiB (%2$s bytes; 4× the download limit).',
			),
			'debug-capture.php'    => array(
				'Booster events also go to PHP’s error log when %1$s and %2$s are enabled. The capture holds Booster events only, not PHP errors.',
			),
			'portability.php'      => array(
				'Includes managed plugin and theme settings. Optionally add saved credentials.',
			),
		);
		foreach ( $moved as $view => $strings ) {
			$source = (string) file_get_contents( $views . $view ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
			self::assertStringContainsString( 'Component\Popover::print(', $source, $view );
			foreach ( $strings as $string ) {
				self::assertSame( 1, substr_count( $source, "'" . $string . "', 'ran-booster'" ), $view . ': ' . $string );
			}
		}

		$visible = array(
			'settings-storage.php'               => array(
				'When you configure credential storage yourself, you are responsible for keeping it private.',
				'This site does not allow file changes, so Booster cannot change its secure storage.',
				'Resetting abandons every repository credential and webhook secret',
				'A Transporter Blueprint is not a complete credential backup.',
				'If credentials already exist, move the secrets file together with its matching database key',
			),
			'settings-general.php'               => array(
				'Lowering these values does not immediately delete protected records. Pruned records cannot be recovered.',
				'The derived branch expansion ceiling cannot be calculated on this host.',
			),
			'troubleshooting-support-report.php' => array(
				'The report is not transmitted or logged;',
			),
			'debug-capture.php'                  => array(
				'Starting a new capture replaces any retained capture.',
				'Turn off debugging when done. Review the log privately before sharing it.',
			),
			'portability.php'                    => array(
				'Select only credentials that should be copied. Their permissions have not been assessed.',
				'Only transfer this Blueprint between sites you control.',
				'Booster doesn’t store this password; without it the Blueprint cannot be opened.',
			),
			'portability-review.php'             => array(
				'Broader permissions are unassessed.',
				'Booster does not check compatibility or installed files. Dependencies are not installed automatically.',
			),
		);
		foreach ( $visible as $view => $strings ) {
			$source = (string) file_get_contents( $views . $view ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
			foreach ( $strings as $string ) {
				$at = strpos( $source, $string );
				self::assertNotFalse( $at, $view . ': ' . $string );
				$line = substr( $source, (int) strrpos( substr( $source, 0, $at ), "\n" ), 400 );
				self::assertStringNotContainsString( 'Popover::', $line, $view . ' keeps this visible: ' . $string );
			}
		}
	}
}
