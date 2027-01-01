<?php
/**
 * Unit tests for SectionTabs::markup()/print() and standard page-link sub-tabs.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminIcon;
use RAN\Admin\Component\SectionTabs;

/** Contracts for shared SectionTabs rendering and escaping. */
final class SectionTabsTest extends TestCase {

	public function test_markup_renders_semantic_nav_preserves_classes_escapes_values_and_filters_attributes(): void {
		$html = SectionTabs::markup(
			'Views <unsafe>',
			array(
				array(
					'id'         => 'tab-"one"',
					'label'      => 'Repositories & <more>',
					'url'        => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories',
					'current'    => true,
					'attributes' => array(
						'hx-get'      => 'admin.php?page=ran-booster&tab=gh&panel=repositories',
						'data-custom' => 'val"ue',
						'href'        => 'https://evil.example/',
						'class'       => 'hijack',
						'bad attr'    => 'ignored',
					),
				),
				array(
					'label'      => 'Diagnostics',
					'url'        => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics',
					'icon'       => 'pulse',
					'attributes' => array( 'data-flag' => true ),
				),
			),
			classes: array( 'ran-booster-troubleshooting__tabs', 'ran-booster-troubleshooting__tabs', '' ),
			attributes: array(
				'data-ran-booster-ui-navigation' => 'thin',
				'aria-label'                     => 'ignored',
				'bad name'                       => 'ignored',
			),
			progress_label: 'Loading <view>…'
		);

		self::assertStringContainsString(
			'<nav class="' . SectionTabs::STRIP_CLASS . ' ran-booster-troubleshooting__tabs" aria-label="Views &lt;unsafe&gt;" data-ran-booster-ui-navigation="thin"><ul class="' . SectionTabs::LIST_CLASS . '">',
			$html
		);
		self::assertStringContainsString(
			'id="tab-&quot;one&quot;" class="' . SectionTabs::TAB_CLASS . ' current" href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories" aria-current="page" hx-get="admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories" data-custom="val&quot;ue">Repositories &amp; &lt;more&gt;</a>',
			$html
		);
		self::assertStringContainsString(
			'class="' . SectionTabs::TAB_CLASS . '" href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=diagnostics" data-flag>' . AdminIcon::markup( 'pulse', 'ran-booster-icon--muted', 14 ) . '<span>Diagnostics</span></a>',
			$html
		);
		self::assertStringEndsWith( '</ul><p class="ran-booster-provider-task-progress" data-ran-booster-provider-task-progress hidden><span class="spinner is-active" aria-hidden="true"></span><span class="screen-reader-text">Loading &lt;view&gt;…</span></p></nav>', $html );
		self::assertStringNotContainsString( 'evil.example', $html );
		self::assertStringNotContainsString( 'hijack', $html );
		self::assertStringNotContainsString( 'bad attr', $html );
		self::assertStringNotContainsString( 'bad name', $html );
		self::assertSame( 1, substr_count( $html, 'aria-current="page"' ) );
	}

	public function test_print_echoes_markup_verbatim(): void {
		$items = array(
			array(
				'label'   => 'Installation',
				'url'     => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=installation',
				'current' => true,
			),
		);
		ob_start();
		SectionTabs::print( 'Troubleshooting views', $items );
		$printed = (string) ob_get_clean();

		self::assertSame( SectionTabs::markup( 'Troubleshooting views', $items ), $printed );
	}
}
