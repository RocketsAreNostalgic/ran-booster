<?php
/**
 * Unit tests for RAN\Admin\Component\AdminDisclosure static primitives and escaping.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminDisclosure;

final class AdminDisclosureTest extends TestCase {

	public function test_markup_emits_explicit_density_accessible_heading_and_host_classes(): void {
		$html = AdminDisclosure::markup(
			'package-release-readiness',
			'Release <readiness>',
			'<p>Body</p>',
			array(
				'open'               => true,
				'heading_tag'        => 'h4',
				'heading_id'         => 'ran-booster-release-management-heading',
				'classes'            => array( 'ran-booster-custom-host' ),
				'attributes'         => array(
					'data-ran-booster-readiness-session-key' => 'k"1',
					'data-ran-booster-ui-disclosure' => 'ignored-override',
				),
				'details_id'         => 'ran-booster-release-readiness',
				'details_attributes' => array( 'data-ran-booster-package-disclosure' => true ),
				'meta_html'          => '<span>Ready</span>',
				'meta_tag'           => 'small',
				'meta_id'            => 'ran-booster-release-readiness-status',
			)
		);

		self::assertStringContainsString( 'class="ran-booster-custom-host"', $html );
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure="package-release-readiness"', $html );
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure-density="compact"', $html );
		self::assertStringContainsString( 'data-ran-booster-readiness-session-key="k&quot;1"', $html );
		self::assertStringContainsString( '<details id="ran-booster-release-readiness" data-ran-booster-ui-disclosure-fallback class="ran-booster-disclosure" data-ran-booster-package-disclosure open>', $html );
		self::assertStringContainsString( '<span id="ran-booster-release-management-heading" data-ran-booster-ui-disclosure-heading="h4" role="heading" aria-level="4">Release &lt;readiness&gt;</span>', $html );
		self::assertDoesNotMatchRegularExpression( '/<summary\b[^>]*>[\s\S]*?<h[1-6]\b/i', $html );
		self::assertStringContainsString( '<small id="ran-booster-release-readiness-status" data-ran-booster-ui-disclosure-meta><span>Ready</span></small>', $html );
		self::assertStringNotContainsString( 'ran-booster-section__title', $html );
		self::assertStringNotContainsString( 'ignored-override', $html );
	}

	public function test_disabled_disclosure_preserves_live_panel_and_suppresses_open_and_force_open(): void {
		$html = AdminDisclosure::markup(
			'package-switch-to-releases',
			'Switch to releases',
			'<div id="ran-booster-switch-to-releases-panel"></div>',
			array(
				'open'                 => true,
				'heading_tag'          => 'h4',
				'heading_id'           => 'ran-booster-switch-to-releases-heading',
				'details_id'           => 'ran-booster-switch-to-releases',
				'meta_tag'             => 'small',
				'meta_id'              => 'ran-booster-switch-to-releases-status',
				'meta_attributes'      => array(
					'data-ran-booster-switch-releases-meta' => true,
					'hidden' => true,
				),
				'force_open'           => true,
				'disabled'             => true,
				'disabled_describedby' => 'ran-booster-branch-saved-repository-status',
			)
		);

		self::assertStringContainsString( 'data-ran-booster-disclosure-disabled="true"', $html );
		self::assertStringContainsString( 'data-ran-booster-disclosure-describedby="ran-booster-branch-saved-repository-status"', $html );
		self::assertStringContainsString( '<summary aria-disabled="true" aria-describedby="ran-booster-branch-saved-repository-status">', $html );
		self::assertStringContainsString( '<small id="ran-booster-switch-to-releases-status" data-ran-booster-ui-disclosure-meta data-ran-booster-switch-releases-meta hidden></small>', $html );
		self::assertStringContainsString( 'id="ran-booster-switch-to-releases-panel"', $html );
		self::assertDoesNotMatchRegularExpression( '/<details[^>]*\sopen\b/', $html );
		self::assertStringNotContainsString( 'data-ran-booster-force-open', $html );
	}

	public function test_card_static_card_and_disabled_trigger_emit_semantic_escaped_markup(): void {
		$card = AdminDisclosure::card(
			'package-update-source',
			esc_html( 'Update source' ),
			'<p>Body</p>',
			array(
				'description_html' => esc_html( 'Branch summary' ),
				'id'               => 'ran-booster-advanced-source-settings',
				'classes'          => array( 'ran-booster-update-source-card' ),
				'open'             => true,
				'heading_id'       => 'ran-booster-update-source-heading',
			)
		);
		self::assertStringContainsString( 'class="ran-booster-disclosure-card ran-booster-update-source-card"', $card );
		self::assertStringContainsString( '<span id="ran-booster-update-source-heading" class="ran-booster-disclosure-card__heading" data-ran-booster-ui-disclosure-heading="h3" role="heading" aria-level="3">', $card );
		self::assertStringContainsString( '<span class="ran-booster-disclosure-card__title">Update source</span><span class="ran-booster-disclosure-card__description">Branch summary</span>', $card );

		$static = AdminDisclosure::static_card(
			esc_html( 'Environment' ),
			array(
				'heading_tag'      => 'h4',
				'description_html' => esc_html( 'PHP 8.3' ),
				'badge_html'       => '<span>Ready</span>',
				'id'               => 'ran-booster-installation-environment',
				'classes'          => array( 'ran-booster-troubleshooting__installation-entry' ),
			)
		);
		self::assertStringContainsString( 'ran-booster-disclosure-card ran-booster-troubleshooting__installation-entry ran-booster-disclosure-card--static', $static );
		self::assertStringContainsString( '<h4 class="ran-booster-disclosure-card__title">Environment</h4>', $static );
		self::assertStringNotContainsString( 'data-ran-booster-ui-disclosure', $static );

		$disabled = AdminDisclosure::disabled_trigger(
			'Switch to <releases>',
			'ran-booster-switch-to-releases',
			'ran-booster-switch-to-releases-heading',
			array(
				'describedby'       => 'ran-booster-working-copy-reason',
				'title'             => 'Working "copy"',
				'classes'           => array( 'ran-booster-switch-releases-disclosure' ),
				'attributes'        => array( 'data-ran-booster-working-copy-switch' => 'releases' ),
				'button_attributes' => array( 'data-ran-booster-working-copy' => '1' ),
			)
		);
		self::assertStringContainsString( 'ran-booster-switch-disclosure--disabled', $disabled );
		self::assertStringContainsString( '<h4 id="ran-booster-switch-to-releases-heading" class="ran-booster-switch-disclosure__heading"><button type="button" id="ran-booster-switch-to-releases" class="ran-booster-switch-disclosure__disabled-trigger" disabled="disabled" aria-disabled="true" aria-describedby="ran-booster-working-copy-reason" title="Working &quot;copy&quot;" data-ran-booster-working-copy="1"><span>Switch to &lt;releases&gt;</span></button></h4>', $disabled );
		self::assertStringNotContainsString( 'ran-booster-section__title', $disabled );
	}

	public function test_icon_option_wraps_disclosure_and_disabled_trigger_labels_in_inline_label(): void {
		$danger = AdminDisclosure::markup(
			'package-danger-zone',
			'Danger zone',
			'<p>Body</p>',
			array(
				'density'     => 'prominent',
				'heading_tag' => 'h3',
				'heading_id'  => 'ran-booster-package-danger-zone-heading',
				'icon'        => 'alert',
				'icon_class'  => 'ran-booster-icon--danger',
				'tone'        => 'danger',
			)
		);
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure-tone="danger"', $danger );
		self::assertStringContainsString(
			'<span id="ran-booster-package-danger-zone-heading" data-ran-booster-ui-disclosure-heading="h3" role="heading" aria-level="3"><span class="ran-booster-inline-label">'
				. \RAN\Admin\Component\AdminIcon::markup( 'alert', 'ran-booster-icon--danger', 16 )
				. '<span>Danger zone</span></span></span>',
			$danger
		);

		$warning = AdminDisclosure::markup(
			'overview-attention',
			'Needs attention',
			'<p>Body</p>',
			array(
				'density'     => 'prominent',
				'heading_tag' => 'h3',
				'heading_id'  => 'ran-booster-overview-attention',
				'icon'        => 'alert',
				'icon_class'  => 'ran-booster-icon--warning',
				'tone'        => 'warning',
			)
		);
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure-tone="warning"', $warning );
		self::assertStringContainsString(
			'<span id="ran-booster-overview-attention" data-ran-booster-ui-disclosure-heading="h3" role="heading" aria-level="3"><span class="ran-booster-inline-label">'
				. \RAN\Admin\Component\AdminIcon::markup( 'alert', 'ran-booster-icon--warning', 16 )
				. '<span>Needs attention</span></span></span>',
			$warning
		);

		$neutral = AdminDisclosure::markup(
			'overview-attention',
			'Neutral',
			'<p>Body</p>',
			array(
				'attributes' => array( 'data-ran-booster-ui-disclosure-tone' => 'warning' ),
			)
		);
		self::assertStringNotContainsString( 'data-ran-booster-ui-disclosure-tone', $neutral );

		$disabled_with_icon = AdminDisclosure::disabled_trigger(
			'Switch to branch',
			'ran-booster-switch-to-branch',
			'ran-booster-switch-to-branch-heading',
			array( 'icon' => 'arrow-switch' )
		);
		self::assertStringContainsString(
			'<span class="ran-booster-inline-label">'
				. \RAN\Admin\Component\AdminIcon::markup( 'arrow-switch', 'ran-booster-icon--muted', 16 )
				. '<span>Switch to branch</span></span>',
			$disabled_with_icon
		);
	}
}
