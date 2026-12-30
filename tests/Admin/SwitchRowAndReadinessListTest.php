<?php
/**
 * Unit tests for RAN\Admin\Component\SwitchRow and RAN\Admin\Component\ReadinessList.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\ReadinessList;
use RAN\Admin\Component\SwitchRow;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Markup, escaping, and accessibility contracts for SwitchRow and ReadinessList. */
final class SwitchRowAndReadinessListTest extends TestCase {

	public function test_switch_row_separates_checked_from_badge_checked_and_emits_single_label(): void {
		$html = SwitchRow::markup(
			'general-preference',
			'ran-booster-hide-github',
			'ran_booster[preferences][hide_github]',
			'Hide <GitHub> UI',
			array(
				'checked'       => true,
				'badge_checked' => false,
				'disabled'      => true,
				'describedby'   => 'ran-booster-hide-github-help ran-booster-hide-github-error',
				'invalid'       => true,
			)
		);

		self::assertSame( 1, substr_count( $html, '<label ' ) );
		self::assertStringContainsString( '<label id="ran-booster-hide-github-label" class="ran-booster-settings__switch-label" for="ran-booster-hide-github">Hide &lt;GitHub&gt; UI</label>', $html );
		self::assertStringContainsString( '<span data-ran-booster-ui-switch="general-preference"><span class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback><input id="ran-booster-hide-github" type="checkbox" role="switch" aria-labelledby="ran-booster-hide-github-label" aria-describedby="ran-booster-hide-github-help ran-booster-hide-github-error" name="ran_booster[preferences][hide_github]" value="1" checked="checked" disabled="disabled" aria-invalid="true"><span class="ran-booster-settings__switch-control" aria-hidden="true"></span></span><span data-ran-booster-ui-switch-mount></span></span>', $html );
		self::assertStringContainsString( 'is-draft-intent', $html );
		self::assertStringContainsString( 'data-ran-booster-toggle-status role="status">Inactive</span>', $html );
	}

	public function test_switch_row_supports_form_id_and_custom_input_attributes_while_blocking_reserved(): void {
		$html = SwitchRow::markup(
			'release-channel',
			'ran-booster-release-channel',
			'release_channel',
			'Include preview releases',
			array(
				'value'            => 'prerelease',
				'checked'          => true,
				'describedby'      => 'ran-booster-release-track-description',
				'form_id'          => 'ran-booster-track-form',
				'input_attributes' => array(
					'data-ran-booster-release-channel' => true,
					'data-extra'                       => 'v"1',
					'role'                             => 'ignored',
					'id'                               => 'ignored',
				),
			)
		);

		self::assertSame( 1, substr_count( $html, '<label ' ) );
		self::assertStringContainsString( 'value="prerelease" checked="checked" form="ran-booster-track-form" data-ran-booster-release-channel data-extra="v&quot;1">', $html );
		self::assertStringContainsString( 'is-stable-intent', $html );
		self::assertStringContainsString( '>Active</span>', $html );
		self::assertStringNotContainsString( 'ignored', $html );
	}

	public function test_readiness_list_renders_explicit_message_class_fix_links_html_value_id_and_trailing_slot(): void {
		$html = ReadinessList::markup(
			array(
				array(
					'key'       => 'repository_access',
					'state'     => 'is-error',
					'label'     => 'Access <check>',
					'message'   => 'Needs <token>.',
					'fix_url'   => 'https://example.test/fix?a=1&b=2',
					'fix_label' => 'Fix <now>',
				),
				array(
					'state'        => 'is-ok',
					'label'        => 'Saved repository',
					'message_html' => 'Branch <code>main</code>',
					'value_id'     => 'ran-booster-branch-saved-repository-status',
				),
			),
			array(
				'classes'       => array( 'ran-booster-readiness-warnings' ),
				'aria_label'    => 'Release readiness checks',
				'attributes'    => array( 'data-ran-booster-switch-readiness-list' => true ),
				'key_attr'      => 'data-ran-booster-readiness-gate',
				'trailing_html' => '<!-- ran-booster:return-branch-webhook-readiness -->',
			)
		);

		self::assertStringContainsString( '<ul class="ran-booster-readiness-list ran-booster-readiness-warnings" aria-label="Release readiness checks" data-ran-booster-switch-readiness-list>', $html );
		self::assertStringContainsString( '<li class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="repository_access">', $html );
		self::assertStringContainsString( '<strong>Access &lt;check&gt;</strong><span class="ran-booster-readiness-item__message">Needs &lt;token&gt;. <a href="https://example.test/fix?a=1&amp;b=2">Fix &lt;now&gt;</a></span></li>', $html );
		self::assertStringContainsString( '<span id="ran-booster-branch-saved-repository-status" class="ran-booster-readiness-item__message">Branch <code>main</code></span></li>', $html );
		self::assertStringContainsString( '<!-- ran-booster:return-branch-webhook-readiness --></ul>', $html );
	}
}
