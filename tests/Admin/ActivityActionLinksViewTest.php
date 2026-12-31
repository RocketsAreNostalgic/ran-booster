<?php
/**
 * Focused rendering tests for Activity actionable warning links (TR1–TR6).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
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

	/** @return iterable<string, array{int, string, string, string, ?string}> */
	public static function needs_attention_review_link_provider(): iterable {
		yield 'plain failure outcome' => array(
			42,
			str_repeat( 'a', 32 ),
			'restoration_uncertain',
			'<dd>Booster could not verify the final package state after the deployment. Inspect the package and Activity recovery evidence before allowing another deployment.</dd>',
			null,
		);
		yield 'outcome with Troubleshooting logging link keeps both links unnested' => array(
			43,
			str_repeat( 'b', 32 ),
			'unrecognized_outcome_code',
			'panel=logging">Troubleshooting logging</a>',
			'panel=logging">Troubleshooting logging</a>',
		);
		yield 'outcome with source_paused link keeps both links unnested' => array(
			48,
			str_repeat( 'd', 32 ),
			'source_paused',
			'page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>',
			'page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>',
		);
		yield 'outcome with provider_unregistered link keeps both links unnested' => array(
			49,
			str_repeat( 'e', 32 ),
			'provider_unregistered',
			'page=ran-booster-extensions">provider add-on</a>',
			'page=ran-booster-extensions">provider add-on</a>',
		);
	}

	#[DataProvider( 'needs_attention_review_link_provider' )]
	public function test_tr1_renders_single_summary_review_link_on_needs_attention_deployment_rows(
		int $attempt_id,
		string $ref,
		string $outcome_code,
		string $expected_detail_fragment,
		?string $expected_inline_link
	): void {
		$html = $this->render_activity(
			array(
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => 91,
					'id'                 => $attempt_id,
					'correlation_id'     => $ref,
					'state'              => 'needs_attention',
					'operation'          => 'package.deploy',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'demo/demo.php',
					'subject_identity'   => 'demo/demo.php',
					'outcome_code'       => $outcome_code,
					'resolved_at'        => null,
					'resolved_by'        => null,
					'created_at'         => '2026-12-20 12:00:00',
				),
			)
		);

		$expected_href = 'https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;attempt=' . $attempt_id . '&amp;reference=' . $ref;
		self::assertStringContainsString(
			'<span class="ran-booster-attempt-row__message"><a href="' . $expected_href . '">Review and allow retry<span class="screen-reader-text">: Plugin: demo/demo.php, December 20, 2026 12:00 pm</span></a></span>',
			$html
		);
		self::assertSame( 1, substr_count( $html, 'attempt=' . $attempt_id . '&amp;reference=' . $ref ) );
		self::assertStringContainsString( $expected_detail_fragment, $html );
		if ( null !== $expected_inline_link ) {
			self::assertStringContainsString( $expected_inline_link, $html );
		}
		self::assertStringNotContainsString( '<dd><a href="' . $expected_href, $html );
		self::assertStringNotContainsString( '&amp;amp;', $html );
		self::assertDoesNotMatchRegularExpression( '/<a\b[^>]*>(?:(?!<\/a>).)*?<a\b/is', $html );
	}

	public function test_tr1_guards_non_needs_attention_invalid_ids_and_missing_capability(): void {
		$ref = str_repeat( 'b', 32 );

		// Ordinary failed deployment row and malformed correlation ID do not render a Review and allow retry link.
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
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => 98,
					'id'                 => 50,
					'correlation_id'     => $ref,
					'state'              => 'needs_attention',
					'operation'          => 'package.deploy',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'demo/demo.php',
					'subject_identity'   => 'demo/demo.php',
					'outcome_code'       => 'restoration_uncertain',
					'resolved_at'        => '2026-12-20 12:30:00',
					'resolved_by'        => 1,
					'created_at'         => '2026-12-20 12:00:00',
				),
			)
		);
		self::assertStringNotContainsString( 'Review and allow retry', $non_matching_html );
		self::assertStringNotContainsString( 'attempt=44', $non_matching_html );
		self::assertStringNotContainsString( 'attempt=45', $non_matching_html );
		self::assertStringNotContainsString( 'attempt=50', $non_matching_html );
		self::assertStringContainsString( 'by user #1', $non_matching_html );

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
					array(
						'record_source'      => 'activity',
						'activity_record_id' => 97,
						'state'              => 'skipped',
						'operation'          => 'webhook.push',
						'reason'             => 'webhook.unmatched.paused',
						'provider'           => 'gh',
						'provider_label'     => 'GitHub',
						'package_type'       => 'repository',
						'package_slug'       => 'owner/repo',
						'subject_identity'   => 'owner/repo',
						'created_at'         => '2026-12-20 12:01:00',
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
		self::assertStringNotContainsString( 'Review and allow retry', $unauthorized_html );
		self::assertStringNotContainsString( 'attempt=46', $unauthorized_html );
		self::assertStringNotContainsString( 'view=credentials', $unauthorized_html );
		self::assertStringNotContainsString( 'ran-booster-general-branch_sources', $unauthorized_html );
		self::assertStringContainsString( 'The selected credential has expired. Replace or update it.', $unauthorized_html );
		self::assertStringContainsString( 'Push received; updates are paused by a site setting.', $unauthorized_html );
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
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 107,
					'state'              => 'skipped',
					'operation'          => 'webhook.push',
					'reason'             => 'webhook.unmatched.paused',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'repository',
					'package_slug'       => 'owner/repo',
					'subject_identity'   => 'owner/repo',
					'created_at'         => '2026-12-20 12:05:00',
				),
			)
		);

		self::assertStringContainsString( 'activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'demo/demo.php' ) ) ) . '">earlier deployment</a>', $html );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage">webhook secrets</a>', $html );
		self::assertStringContainsString( 'page=ran-booster&amp;tab=gh&amp;view=signing-secrets">Save it again</a>', $html );
		self::assertStringContainsString( 'page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">debug logging</a>', $html );
		self::assertStringContainsString( 'page=ran-booster&amp;tab=gh&amp;view=credentials">Replace or update it</a>', $html );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-general-branch_sources">site setting</a>. Repeats within an hour are not listed; turn on debug logging to see them.', $html );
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
			'<span class="ran-booster-attempt-row__message"><a href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;attempt=47&amp;reference=' . $ref . '">Review and allow retry<span class="screen-reader-text">: Plugin: demo/demo.php, December 20, 2026 12:05 pm</span></a></span>',
			$html
		);
	}
}
