<?php
/**
 * Focused rendering tests for Activity actionable warning links (TR1–TR6).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ActivityActionLinksViewTest extends TestCase {

	/** @param list<array<string, mixed>> $items */
	private function render_activity( array $items ): string {
		$deployment_activity     = array(
			'items'                 => $items,
			'package_settings_urls' => array(),
			'package_display_names' => array(),
		);
		$deployment_action_error = null;
		$troubleshooting_base    = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) )
			. '?page=ran-booster&tab=troubleshooting';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';

		return (string) ob_get_clean();
	}

	public function test_tr1_wraps_needs_attention_deployment_outcome_in_attempt_detail_link(): void {
		$ref  = str_repeat( 'a', 32 );
		$html = $this->render_activity(
			array(
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => 91,
					'id'                 => 42,
					'correlation_id'     => $ref,
					'state'              => 'needs_attention',
					'operation'          => 'package.deploy',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'demo/demo.php',
					'subject_identity'   => 'demo/demo.php',
					'outcome_code'       => 'restoration_uncertain',
					'created_at'         => '2026-12-20 12:00:00',
				),
			)
		);

		self::assertStringContainsString(
			'<dd><a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;attempt=42&amp;reference=' . $ref . '">Booster could not verify the final package state after the deployment. Inspect the package and Activity recovery evidence before allowing another deployment.</a></dd>',
			$html
		);
		self::assertStringNotContainsString( '&amp;amp;', $html );
		self::assertDoesNotMatchRegularExpression( '/<a\b[^>]*>(?:(?!<\/a>).)*?<a\b/is', $html );
	}

	public function test_tr1_guards_against_nested_links_non_needs_attention_invalid_ids_and_missing_capability(): void {
		$ref = str_repeat( 'b', 32 );

		// Unknown outcome code on needs_attention already renders an inline Troubleshooting logging link; never nest <a>.
		$nested_guard_html = $this->render_activity(
			array(
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => 92,
					'id'                 => 43,
					'correlation_id'     => $ref,
					'state'              => 'needs_attention',
					'operation'          => 'package.deploy',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'demo/demo.php',
					'subject_identity'   => 'demo/demo.php',
					'outcome_code'       => 'unrecognized_outcome_code',
					'created_at'         => '2026-12-20 12:00:00',
				),
			)
		);
		self::assertStringContainsString( 'panel=logging">Troubleshooting logging</a>', $nested_guard_html );
		self::assertStringNotContainsString( 'attempt=43', $nested_guard_html );
		self::assertDoesNotMatchRegularExpression( '/<a\b[^>]*>(?:(?!<\/a>).)*?<a\b/is', $nested_guard_html );

		// Ordinary failed deployment row and malformed correlation ID do not wrap with attempt detail link.
		$non_matching_html = $this->render_activity(
			array(
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => 93,
					'id'                 => 44,
					'correlation_id'     => $ref,
					'state'              => 'failed',
					'operation'          => 'package.deploy',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'demo/demo.php',
					'subject_identity'   => 'demo/demo.php',
					'outcome_code'       => 'lock_unavailable',
					'created_at'         => '2026-12-20 12:00:00',
				),
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => 94,
					'id'                 => 45,
					'correlation_id'     => 'not-a-valid-hex-ref',
					'state'              => 'needs_attention',
					'operation'          => 'package.deploy',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'demo/demo.php',
					'subject_identity'   => 'demo/demo.php',
					'outcome_code'       => 'restoration_uncertain',
					'created_at'         => '2026-12-20 12:00:00',
				),
			)
		);
		self::assertStringNotContainsString( 'attempt=44', $non_matching_html );
		self::assertStringNotContainsString( 'attempt=45', $non_matching_html );

		// Without manage_options, TR1 and TR2–TR6 render plain text with no destination links.
		$capabilities                             = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			$unauthorized_html = $this->render_activity(
				array(
					array(
						'record_source'      => 'deployment',
						'activity_record_id' => 95,
						'id'                 => 46,
						'correlation_id'     => $ref,
						'state'              => 'needs_attention',
						'operation'          => 'package.deploy',
						'provider'           => 'gh',
						'provider_label'     => 'GitHub',
						'package_type'       => 'plugin',
						'package_slug'       => 'demo/demo.php',
						'subject_identity'   => 'demo/demo.php',
						'outcome_code'       => 'restoration_uncertain',
						'created_at'         => '2026-12-20 12:00:00',
					),
					array(
						'record_source'      => 'activity',
						'activity_record_id' => 96,
						'state'              => 'rejected',
						'operation'          => 'branch.check',
						'reason'             => 'credential_expired',
						'provider'           => 'gh',
						'provider_label'     => 'GitHub',
						'package_type'       => 'plugin',
						'package_slug'       => 'demo/demo.php',
						'subject_identity'   => 'demo/demo.php',
						'created_at'         => '2026-12-20 12:00:00',
					),
				)
			);
		} finally {
			if ( null === $capabilities ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
			}
		}
		self::assertStringNotContainsString( 'attempt=46', $unauthorized_html );
		self::assertStringNotContainsString( 'view=credentials', $unauthorized_html );
		self::assertStringContainsString( 'The selected credential has expired. Replace or update it.', $unauthorized_html );
	}

	public function test_activity_view_renders_tr2_through_tr6_inline_links(): void {
		$html = $this->render_activity(
			array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 101,
					'state'              => 'skipped',
					'operation'          => 'webhook.push',
					'reason'             => 'webhook.skipped.needs_attention',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'demo/demo.php',
					'subject_identity'   => 'demo/demo.php',
					'created_at'         => '2026-12-20 12:00:00',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 102,
					'state'              => 'rejected',
					'operation'          => 'webhook.delivery',
					'reason'             => 'webhook.rejected.secret_store_unavailable',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'provider',
					'package_slug'       => 'gh',
					'subject_identity'   => 'gh',
					'created_at'         => '2026-12-20 12:01:00',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 103,
					'state'              => 'rejected',
					'operation'          => 'webhook.delivery',
					'reason'             => 'webhook.rejected.profile_invalid',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'provider',
					'package_slug'       => 'gh',
					'subject_identity'   => 'gh',
					'created_at'         => '2026-12-20 12:02:00',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 104,
					'state'              => 'skipped',
					'operation'          => 'webhook.push',
					'reason'             => 'webhook.unmatched.no_candidate',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'repository',
					'package_slug'       => 'owner/repo',
					'subject_identity'   => 'owner/repo',
					'created_at'         => '2026-12-20 12:03:00',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 105,
					'state'              => 'rejected',
					'operation'          => 'branch.check',
					'reason'             => 'credential_expired',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'demo/demo.php',
					'subject_identity'   => 'demo/demo.php',
					'created_at'         => '2026-12-20 12:04:00',
				),
			)
		);

		self::assertStringContainsString( 'activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'demo/demo.php' ) ) ) . '">earlier deployment</a>', $html );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage">webhook secrets</a>', $html );
		self::assertStringContainsString( 'page=ran-booster&amp;tab=gh&amp;view=signing-secrets">Save it again</a>', $html );
		self::assertStringContainsString( 'page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">debug logging</a>', $html );
		self::assertStringContainsString( 'page=ran-booster&amp;tab=gh&amp;view=credentials">Replace or update it</a>', $html );
		self::assertStringNotContainsString( '&amp;amp;', $html );
		self::assertDoesNotMatchRegularExpression( '/<a\b[^>]*>(?:(?!<\/a>).)*?<a\b/is', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_tr1_link_follows_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_package_view_multisite'] = true;

		$ref  = str_repeat( 'c', 32 );
		$html = $this->render_activity(
			array(
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => 106,
					'id'                 => 47,
					'correlation_id'     => $ref,
					'state'              => 'needs_attention',
					'operation'          => 'package.deploy',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'demo/demo.php',
					'subject_identity'   => 'demo/demo.php',
					'outcome_code'       => 'interrupted',
					'created_at'         => '2026-12-20 12:05:00',
				),
			)
		);

		self::assertStringContainsString(
			'<dd><a href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;attempt=47&amp;reference=' . $ref . '">',
			$html
		);
	}
}
