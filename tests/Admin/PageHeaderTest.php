<?php
/**
 * Unit tests for RAN\Admin\Component\PageHeader markup, escaping, slots, and landmark adoption.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminIcon;
use RAN\Admin\Component\PageHeader;
use RAN\Extension\ExtensionMetadata;

/** Verifies PageHeader escaping, balanced <header> output, optional slots, and landmark scoping. */
final class PageHeaderTest extends TestCase {

	public function test_renders_balanced_header_only_and_escapes_owned_attributes_and_text(): void {
		$html = PageHeader::markup(
			'gear',
			'Settings <script>alert(1)</script>',
			'ran-booster-settings-heading',
			'Manage <sites> & "keys".',
			classes: array( 'ran-booster-custom', 'ran-booster-identity-header', ' ' ),
			heading_classes: array( 'ran-booster-extra-title' ),
			heading_attributes: array(
				'data-ran-booster-provider-profile-focus' => true,
				'tabindex'                                => '-1',
				'data-note'                               => '"quoted"',
				'id'                                      => 'forged',
				'class'                                   => 'forged',
				'bad attr'                                => 'ignored',
				'data-skipped'                            => null,
				'data-false'                              => false,
			)
		);

		self::assertStringStartsWith( '<header class="ran-booster-identity-header ran-booster-custom">', $html );
		self::assertStringEndsWith( '</header>', $html );
		self::assertStringNotContainsString( '<section', $html );
		self::assertStringContainsString( AdminIcon::identity_mark( 'gear' ), $html );
		self::assertStringContainsString( '<h2 id="ran-booster-settings-heading" class="ran-booster-page-heading__title ran-booster-extra-title" data-ran-booster-provider-profile-focus tabindex="-1" data-note="&quot;quoted&quot;">Settings &lt;script&gt;alert(1)&lt;/script&gt;</h2>', $html );
		self::assertStringContainsString( '<p class="ran-booster-page-heading__description ran-booster-identity-header__meta">Manage &lt;sites&gt; &amp; &quot;keys&quot;.</p>', $html );
		self::assertStringNotContainsString( 'forged', $html );
		self::assertStringNotContainsString( 'bad attr', $html );
		self::assertStringNotContainsString( 'ran-booster-identity-header__actions', $html );
	}

	public function test_supports_brand_mark_description_html_badges_actions_and_bullet_meta_items(): void {
		$extension = new ExtensionMetadata( version: '1.0.0', primary_color: '#1868db', secondary_color: '#f2efe5' );
		$actions   = '<form method="post"><button type="submit">Return to onboarding</button></form>';
		$badges    = '<span class="ran-wp-ui-badge">Working copy</span>';

		ob_start();
		PageHeader::print( $extension, 'Webhook secrets', 'ran-booster-provider-heading', description_html: 'Manage secrets. <span id="ran-booster-webhook-capacity-note">Limit reached.</span>', actions_html: $actions, badges_html: $badges, use_brand_color: true );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( AdminIcon::identity_mark( $extension, '', true ), $html );
		self::assertStringContainsString( '</h2>' . $badges . '</div>', $html );
		self::assertStringContainsString( '<p class="ran-booster-page-heading__description ran-booster-identity-header__meta">Manage secrets. <span id="ran-booster-webhook-capacity-note">Limit reached.</span></p>', $html );
		self::assertStringContainsString( '<div class="ran-booster-identity-header__actions">' . $actions . '</div></header>', $html );

		$meta_html = PageHeader::markup( 'blocks', 'Edit Sample', 'ran-booster-package-edit-heading', meta_items: array( '<span><code>acme/sample</code></span>', ' ', '<span>v1.2.3 installed</span>' ) );
		self::assertStringContainsString( '<div class="ran-booster-identity-header__meta"><span><code>acme/sample</code></span><span class="ran-booster-identity-header__sep" aria-hidden="true">&bull;</span><span>v1.2.3 installed</span></div>', $meta_html );
		self::assertStringNotContainsString( '&middot;', $meta_html );

		ob_start();
		PageHeader::print( 'blocks', 'Plain fallback <title>', 'ran-booster-recovery-heading', title_html: 'Booster can’t open settings for <code>example</code>' );
		$title_html = (string) ob_get_clean();
		self::assertStringContainsString( '<h2 id="ran-booster-recovery-heading" class="ran-booster-page-heading__title">Booster can’t open settings for <code>example</code></h2>', $title_html );
		self::assertStringNotContainsString( 'Plain fallback', $title_html );

		$blank_title_html = PageHeader::markup( 'blocks', 'Escaped <fallback>', 'ran-booster-recovery-heading', title_html: '   ' );
		self::assertStringContainsString( '<h2 id="ran-booster-recovery-heading" class="ran-booster-page-heading__title">Escaped &lt;fallback&gt;</h2>', $blank_title_html );
	}
}
