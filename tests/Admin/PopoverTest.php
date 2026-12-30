<?php
/**
 * Unit and view-integration tests for the shared Popover disclosure component.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\Popover;
use RAN\Tests\Support\{AssertsMarkupStrings, DomXPathTrait};

/** Verifies Popover no-JS fallback, HTML/attribute escaping, print parity, and view translation/safety boundaries. */
final class PopoverTest extends TestCase {
	use AssertsMarkupStrings;
	use DomXPathTrait;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_admin_test_translations'] );
	}

	public function test_no_js_fallback_escaping_and_print_parity(): void {
		$html = Popover::markup( 'About captured events', '<p>Background.</p>' );
		self::assertSame(
			'<details class="ran-booster-popover" data-ran-booster-popover data-ran-booster-popover-close-label="Close">'
			. '<summary class="ran-booster-popover__toggle">'
			. '<svg class="ran-booster-popover__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="14" height="14" fill="none" aria-hidden="true" focusable="false"><circle cx="8" cy="4.4" r="1.1" fill="currentColor"/><path d="M8 7.5V12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>'
			. '<span class="screen-reader-text">About captured events</span></summary>'
			. '<div class="ran-booster-popover__content" data-ran-booster-popover-content><p>Background.</p></div>'
			. '</details>',
			$html
		);
		self::assert_omits_all( $html, array( ' open', 'id=' ) );

		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Close'] = 'Fermer "x"';
		$escaped = Popover::markup( 'A <b>"label"</b> & more', '<p>Already <code>escaped</code> &amp; safe.</p>' );
		self::assert_contains_all(
			$escaped,
			array(
				'<span class="screen-reader-text">A &lt;b&gt;&quot;label&quot;&lt;/b&gt; &amp; more</span>',
				'data-ran-booster-popover-close-label="Fermer &quot;x&quot;"',
				'<p>Already <code>escaped</code> &amp; safe.</p>',
			)
		);
		self::assertStringNotContainsString( '<b>', $escaped );

		ob_start();
		Popover::print( 'Label', '<p>Text</p>' );
		self::assertSame( Popover::markup( 'Label', '<p>Text</p>' ), ob_get_clean() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_popover_views_translate_via_ran_booster_domain_and_keep_safety_warnings_outside(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$views_dir = dirname( __DIR__, 2 ) . '/views/';

		$cases = array(
			'debug-capture.php'                  => array(
				'render'      => static function () use ( $views_dir ): string {
					$debug_capture = array( 'state' => 'inactive' );
					ob_start();
					require $views_dir . 'debug-capture.php';
					return (string) ob_get_clean();
				},
				'msgid'       => 'Booster events also go to PHP’s error log when %1$s and %2$s are enabled. The capture holds Booster events only, not PHP errors.',
				'translation' => 'Translated log popover for %1$s and %2$s.',
				'expected'    => 'Translated log popover for WP_DEBUG and WP_DEBUG_LOG.',
				'visible'     => 'Turn off debugging when done. Review the log privately before sharing it.',
			),
			'portability.php'                    => array(
				'render'      => static function () use ( $views_dir ): string {
					ob_start();
					require $views_dir . 'portability.php';
					return (string) ob_get_clean();
				},
				'msgid'       => 'Includes managed plugin and theme settings. Optionally add saved credentials.',
				'translation' => 'Translated Blueprint popover copy.',
				'expected'    => 'Translated Blueprint popover copy.',
				'visible'     => 'Booster doesn’t store this password; without it the Blueprint cannot be opened.',
			),
			'troubleshooting-support-report.php' => array(
				'render'      => static function () use ( $views_dir ): string {
					$troubleshooting      = array( 'report_generated' => false );
					$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
					ob_start();
					require $views_dir . 'troubleshooting-support-report.php';
					return (string) ob_get_clean();
				},
				'msgid'       => 'Suitably authorized administrators also receive fresh basic diagnostics, which may contact admitted providers without selecting credentials or repositories. Diagnostic runs from the last hour are included automatically.',
				'translation' => 'Translated diagnostic report popover copy.',
				'expected'    => 'Translated diagnostic report popover copy.',
				'visible'     => 'Generate a local, sanitized report. Never transmitted or logged.',
			),
		);

		foreach ( $cases as $view => $case ) {
			$html                   = $case['render']();
			$xpath                  = self::dom_xpath( $html );
			[ $popovers, $outside ] = $this->partition_popover_text( $html );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//p//details[@data-ran-booster-popover] | //h3//details[@data-ran-booster-popover] | //span//details[@data-ran-booster-popover])' ), $view . ' keeps <details> out of phrasing containers' );
			self::assertStringContainsString( $case['visible'], $outside, $view . ' keeps safety copy outside popover' );
			self::assertStringNotContainsString( $case['visible'], implode( "\n", $popovers ), $view . ' does not hide safety copy in popover' );

			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array( $case['msgid'] => $case['translation'] );
			try {
				[ $translated_popovers, $translated_outside ] = $this->partition_popover_text( $case['render']() );
			} finally {
				unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster'] );
			}
			self::assertStringContainsString( $case['expected'], implode( "\n", $translated_popovers ), $view . ' translates popover copy' );
			self::assertStringNotContainsString( $case['expected'], $translated_outside, $view . ' keeps translated copy inside popover' );
		}
	}

	/** @return array{0: list<string>, 1: string} */
	private function partition_popover_text( string $html ): array {
		$xpath         = self::dom_xpath( $html );
		$popover_nodes = $xpath->query( '//*[@data-ran-booster-popover-content]' );
		self::assertInstanceOf( \DOMNodeList::class, $popover_nodes );
		$popovers = array();
		foreach ( $popover_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property in camelCase.
			$popovers[] = trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) );
		}

		$outside_nodes = $xpath->query( '//text()[not(ancestor::*[@data-ran-booster-popover or @data-ran-booster-popover-content])]' );
		self::assertInstanceOf( \DOMNodeList::class, $outside_nodes );
		$outside_chunks = array();
		foreach ( $outside_nodes as $node ) {
			self::assertInstanceOf( \DOMNode::class, $node );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property in camelCase.
			$outside_chunks[] = $node->nodeValue;
		}
		return array( $popovers, trim( (string) preg_replace( '/\s+/u', ' ', implode( ' ', $outside_chunks ) ) ) );
	}
}
