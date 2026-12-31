<?php
/**
 * Focused view tests for the unavailable managed packages warning banner on Booster -> Plugins and Themes.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/WebhookManagement/Display/WebhookDisplayModelWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\ButtonClasses;
use RAN\Admin\PackagePagePresenter;

/** Verifies streamlined headings, non-duplicated labels, metadata separators, compact Review actions, and capability gates. */
final class UnavailableManagedPackagesBannerTest extends TestCase {

	#[After]
	protected function reset_environment(): void {
		unset(
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_webhook_display_test_multisite']
		);
	}

	/**
	 * @param 'plugin'|'theme'                    $type
	 * @param list<array<string, mixed>>          $unavailable_records
	 * @param list<array{code:string,label:string}> $providers
	 * @param array<string, string>               $return_args
	 * @param array<string, bool>                 $capabilities
	 */
	private function render_index(
		string $type,
		array $unavailable_records,
		array $providers = array(
			array(
				'code'  => 'gh',
				'label' => 'GitHub',
			),
		),
		array $return_args = array(),
		array $capabilities = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		),
		bool $list_unavailable = false
	): string {
		$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
		$package_view                             = 'theme' === $type ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();
		$packages                                 = array();
		$package_providers                        = $providers;
		$package_return_args                      = $return_args;
		$package_list_unavailable                 = $list_unavailable;
		$unavailable_packages                     = $unavailable_records;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		return (string) ob_get_clean();
	}

	/** @param 'plugin'|'theme' $type */
	#[DataProvider( 'banner_copy_cases' )]
	public function test_banner_uses_streamlined_heading_and_single_sentence_intro(
		string $type,
		string $expected_heading,
		string $expected_intro
	): void {
		$html = $this->render_index(
			$type,
			array(
				array(
					'identifier' => 'plugin' === $type ? 'acme-plugin/acme-plugin.php' : 'acme-theme',
					'provider'   => 'gh',
					'repository' => 'owner/acme',
					'source'     => 'release_asset',
				),
			)
		);

		self::assertStringContainsString( 'data-ran-booster-unavailable-packages', $html );
		self::assertStringContainsString( 'role="region"', $html );
		self::assertStringContainsString( 'aria-labelledby="ran-booster-unavailable-packages-heading"', $html );
		self::assertStringContainsString( '<h3 id="ran-booster-unavailable-packages-heading" class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">' . $expected_heading . '</h3>', $html );
		self::assertStringContainsString( $expected_intro, $html );
		self::assertStringNotContainsString( 'Review &amp; stop managing', $html );
		self::assertStringNotContainsString( 'Review each', $html );
	}

	/** @return iterable<string, array{'plugin'|'theme', string, string}> */
	public static function banner_copy_cases(): iterable {
		yield 'plugins' => array(
			'plugin',
			'Unavailable managed plugins',
			'WordPress can’t load these plugins because their files are missing or damaged.',
		);
		yield 'themes' => array(
			'theme',
			'Unavailable managed themes',
			'WordPress can’t load these themes because their files are missing or damaged.',
		);
	}

	public function test_rows_avoid_slug_duplication_and_format_escaped_metadata_with_aria_hidden_separators(): void {
		$html = $this->render_index(
			'plugin',
			array(
				array(
					'identifier' => 'my-plugin/my-plugin.php',
					'provider'   => 'gh',
					'repository' => 'owner/my-plugin',
					'source'     => 'release_asset',
				),
				array(
					'identifier' => 'second/second.php',
					'name'       => 'Second <Plugin>',
					'provider'   => 'custom-git',
					'repository' => 'org/second',
					'source'     => 'branch',
				),
				array(
					'identifier' => 'bare-plugin.php',
					'provider'   => '',
					'repository' => '',
					'source'     => '',
				),
				array( 'identifier' => '' ),
			),
			return_args: array( 'provider' => 'gh' )
		);

		self::assertStringNotContainsString( 'ran-booster-unavailable-packages__slug', $html );
		self::assertStringNotContainsString( 'ran-booster-unavailable-packages__identifier', $html );

		// First row: single plain monospace identifier (no separate slug <code> pill) + GitHub · owner/my-plugin · Releases.
		self::assertStringContainsString( '<strong class="ran-booster-unavailable-packages__name"><code>my-plugin/my-plugin.php</code></strong>', $html );
		self::assertSame( 1, substr_count( $html, '<code>my-plugin/my-plugin.php</code>' ) );
		self::assertStringNotContainsString( '<code>my-plugin</code>', $html );
		self::assertMatchesRegularExpression(
			'/<span class="ran-booster-unavailable-packages__details">\s*<span>GitHub<\/span>\s*<span aria-hidden="true"> · <\/span>\s*<span>owner\/my-plugin<\/span>\s*<span aria-hidden="true"> · <\/span>\s*<span>Releases<\/span>\s*<\/span>/',
			$html
		);

		// Second row: known display name renders escaped without <code>, raw provider code fallback + Branch.
		self::assertStringContainsString( '<strong class="ran-booster-unavailable-packages__name">Second &lt;Plugin&gt;</strong>', $html );
		self::assertMatchesRegularExpression(
			'/<span class="ran-booster-unavailable-packages__details">\s*<span>custom-git<\/span>\s*<span aria-hidden="true"> · <\/span>\s*<span>org\/second<\/span>\s*<span aria-hidden="true"> · <\/span>\s*<span>Branch<\/span>\s*<\/span>/',
			$html
		);

		// Third row: omits empty metadata container and renders only 2 <code> elements total across all 3 valid rows.
		self::assertStringContainsString( '<strong class="ran-booster-unavailable-packages__name"><code>bare-plugin.php</code></strong>', $html );
		self::assertSame( 2, substr_count( $html, 'ran-booster-unavailable-packages__details' ) );
		self::assertSame( 3, substr_count( $html, 'class="ran-booster-unavailable-packages__item"' ) );

		// Compact secondary Review buttons with distinct accessible screen-reader context and preserved recovery URLs.
		$expected_button_class = ButtonClasses::secondary( true, true );
		self::assertStringContainsString( 'is-compact', $expected_button_class );
		self::assertStringContainsString(
			'<a class="' . $expected_button_class . '" href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=my-plugin%2Fmy-plugin.php&amp;provider=gh">Review<span class="screen-reader-text">: my-plugin/my-plugin.php</span></a>',
			$html
		);
		self::assertStringContainsString(
			'<a class="' . $expected_button_class . '" href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=second%2Fsecond.php&amp;provider=gh">Review<span class="screen-reader-text">: Second &lt;Plugin&gt;</span></a>',
			$html
		);
		self::assertStringContainsString(
			'<a class="' . $expected_button_class . '" href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=bare-plugin.php&amp;provider=gh">Review<span class="screen-reader-text">: bare-plugin.php</span></a>',
			$html
		);
	}

	public function test_capability_gate_withholds_review_action_and_unreadable_troubleshooting_link_remains_intact(): void {
		$unauthorized_html = $this->render_index(
			'theme',
			array(
				array(
					'identifier' => 'broken-theme',
					'provider'   => 'gh',
					'repository' => 'owner/broken-theme',
					'source'     => 'branch',
				),
			),
			capabilities: array(
				'manage_options' => false,
				'update_plugins' => true,
				'update_themes'  => false,
			),
			list_unavailable: true
		);

		self::assertStringContainsString( 'Unavailable managed themes', $unauthorized_html );
		self::assertStringContainsString( '<code>broken-theme</code>', $unauthorized_html );
		self::assertStringNotContainsString( '>Review<span', $unauthorized_html );
		self::assertStringContainsString( 'Review Troubleshooting before making management changes.', $unauthorized_html );
		self::assertStringNotContainsString( 'tab=troubleshooting', $unauthorized_html );

		$authorized_html = $this->render_index(
			'plugin',
			array(),
			capabilities: array(
				'manage_options' => true,
				'update_plugins' => true,
			),
			list_unavailable: true
		);

		self::assertStringNotContainsString( 'data-ran-booster-unavailable-packages', $authorized_html );
		self::assertStringContainsString( 'Review <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting">Troubleshooting</a> before making management changes.', $authorized_html );
	}
}
