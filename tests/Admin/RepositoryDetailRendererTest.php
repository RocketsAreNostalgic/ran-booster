<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\RepositoryDetailRenderer;

final class RepositoryDetailRendererTest extends TestCase {
	public function test_detail_badges_preserve_exact_labels_and_map_only_known_tones(): void {
		$renderer = new RepositoryDetailRenderer();
		$render   = new \ReflectionMethod( $renderer, 'render_detail_value' );
		foreach ( array(
			'neutral' => 'none',
			'pending' => 'none',
			'ok'      => 'stable',
			'success' => 'stable',
			'warning' => 'medium',
			'error'   => 'high',
			'info'    => 'informational',
			'future'  => 'none',
		) as $tone => $intent ) {
			ob_start();
			$render->invoke(
				$renderer,
				array(
					'value' => 'Exact <status> "quoted"',
					'tone'  => $tone,
				)
			);
			$html = (string) ob_get_clean();
			self::assertStringContainsString( '<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-' . $intent . '-intent" data-ran-booster-badge data-ran-booster-badge-intent="' . $intent . '">Exact &lt;status&gt; &quot;quoted&quot;</span>', $html );
		}
	}

	public function test_unified_page_renders_packages_read_only_table_parent_of_active_and_repository_summary(): void {
		$row = array(
			'repository'            => 'owner/shared',
			'repository_url'        => 'https://github.com/owner/shared',
			'source_label'          => 'Conflicting sources',
			'source_key'            => 'mixed',
			'local_secret_coverage' => 'repository',
			'verified_push_at'      => '2026-08-20T01:02:03Z',
			'package_summaries'     => array(
				array(
					'type'              => 'plugin',
					'identifier'        => 'owner/plugin.php',
					'display_name'      => 'Plugin',
					'settings_url'      => 'https://example.test/plugins?package=owner%2Fplugin.php',
					'source'            => 'branch',
					'source_revision'   => 2,
					'branch'            => 'main',
					'subdirectory'      => 'packages/plugin',
					'deployment_policy' => 'automatic',
					'wordpress_state'   => array(
						'active' => true,
						'label'  => 'Active',
						'intent' => 'stable',
					),
				),
				array(
					'type'              => 'theme',
					'identifier'        => 'owner-parent-theme',
					'display_name'      => 'Parent Theme',
					'settings_url'      => 'https://example.test/themes?package=owner-parent-theme',
					'source'            => 'release_asset',
					'source_revision'   => 4,
					'branch'            => '',
					'subdirectory'      => '',
					'deployment_policy' => 'manual',
					'wordpress_state'   => array(
						'active' => false,
						'label'  => 'Parent of active',
						'intent' => 'informational',
					),
				),
			),
			'details'               => array(
				array(
					'key'   => 'core:webhook-recorded-status',
					'label' => 'Webhook verification',
					'value' => 'Signed delivery received',
					'tone'  => 'ok',
				),
				array(
					'key'   => 'provider:custom-detail',
					'label' => 'Default branch',
					'value' => 'main',
				),
			),
			'actions'               => array(),
		);

		ob_start();
		( new RepositoryDetailRenderer() )->render(
			$row,
			'GitHub',
			'https://example.test/activity',
			true,
			'Receiver ready.',
			null,
			array(
				'webhook_secret_label' => 'Repo hook (Repository)',
			)
		);
		$html = (string) ob_get_clean();

		// Page heading uses package heading style with neutral provider StatusBadge.
		self::assertStringContainsString( '<div class="ran-booster-package-settings__heading">', $html );
		self::assertStringContainsString( '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">owner/shared</h2>', $html );
		self::assertStringContainsString( 'data-ran-booster-badge-intent="none">GitHub</span>', $html );

		// Conflicting sources warning notice preserved.
		self::assertStringContainsString( 'Conflicting sources.', $html );

		// Card 1: Packages (n) read-only table, Updates StatusBadge linked to #ran-booster-deployment-policy, Parent of active preserved, no Save updates or selects.
		self::assertStringContainsString( '<h3 id="ran-booster-repository-packages-heading">Packages (2)</h3>', $html );
		self::assertStringContainsString( '<th scope="col">Package</th><th scope="col">Update source</th><th scope="col">Updates</th><th scope="col">WordPress state</th>', $html );
		self::assertStringContainsString( 'Repository relationships are read-only here. Change package-owned settings from the linked plugin or theme.', $html );
		self::assertStringContainsString( 'href="https://example.test/plugins?package=owner%2Fplugin.php#ran-booster-deployment-policy"', $html );
		self::assertStringContainsString( 'href="https://example.test/themes?package=owner-parent-theme#ran-booster-deployment-policy"', $html );
		self::assertStringContainsString( '>Automatic</span>', $html );
		self::assertStringContainsString( '>Manual</span>', $html );
		self::assertStringContainsString( '>Active</span>', $html );
		self::assertStringContainsString( '>Parent of active</span>', $html );
		self::assertStringContainsString( 'Branch · main · packages/plugin', $html );
		self::assertStringContainsString( 'Releases', $html );
		self::assertStringContainsString( 'Ignores pushes', $html );
		self::assertStringNotContainsString( 'Save updates', $html );
		self::assertStringNotContainsString( '<select', $html );

		// Removed legacy UI: tabs, Integration status, Add repository secret (#1412), Management history, fallback rows.
		self::assertStringNotContainsString( 'ran-booster-repository-detail__tabs', $html );
		self::assertStringNotContainsString( 'Integration status', $html );
		self::assertStringNotContainsString( 'Add repository secret', $html );
		self::assertStringNotContainsString( 'Management history', $html );
		self::assertStringNotContainsString( 'Recorded hook status', $html );
		self::assertStringNotContainsString( 'Recorded hook profile', $html );

		// Repository summary sidebar matches Package summary markup and required facts.
		self::assertStringContainsString( '<aside class="ran-booster-package-summary ran-booster-summary-grid ran-booster-summary-grid--standalone ran-booster-repository-detail__sidebar" aria-label="Repository summary" data-ran-booster-repository-summary>', $html );
		self::assertStringContainsString( '2 packages', $html );
		self::assertStringContainsString( '1 of 2 set to Automatic', $html );
		self::assertStringNotContainsString( 'update on push', $html );
		self::assertStringContainsString( '<time datetime="2026-08-20T01:02:03Z">2026-08-20T01:02:03Z</time>', $html );
		self::assertStringContainsString( 'Repo hook (Repository)', $html );
		self::assertStringContainsString( 'href="https://github.com/owner/shared"', $html );
		self::assertStringContainsString( 'Open repository', $html );
		self::assertStringContainsString( '(opens in a new tab)', $html );
		self::assertStringContainsString( 'href="https://example.test/activity">View activity</a>', $html );

		// Repository details card renders provider-supplied rows and excludes core:webhook-* rows.
		self::assertStringContainsString( '<h3 id="ran-booster-repository-details-heading">Repository details</h3>', $html );
		self::assertStringContainsString( 'Default branch', $html );
		self::assertStringNotContainsString( 'Webhook verification', $html );
	}

	public function test_repository_details_card_is_hidden_when_no_provider_details_exist(): void {
		ob_start();
		( new RepositoryDetailRenderer() )->render(
			array(
				'repository'        => 'owner/clean',
				'source_key'        => 'branch',
				'package_summaries' => array(),
				'details'           => array(),
				'actions'           => array(),
			),
			'GitHub',
			'https://example.test/activity',
			true,
			'',
			null
		);
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Repository details', $html );
	}

	public function test_non_managed_provider_renders_manual_setup_inline_and_hides_it_when_site_cannot_receive_webhooks(): void {
		$row          = array(
			'repository'            => 'owner/manual-repo',
			'source_key'            => 'branch',
			'has_branch_consumer'   => true,
			'local_secret_coverage' => 'repository',
			'package_summaries'     => array(),
			'details'               => array(),
			'actions'               => array(),
		);
		$manual_setup = '<div data-ran-booster-manual-setup-content><p>Add a webhook on Forge with these values.</p></div>';

		ob_start();
		( new RepositoryDetailRenderer() )->render(
			$row,
			'Forge',
			'https://example.test/activity',
			true,
			'',
			null,
			array(
				'manual_setup_html' => $manual_setup,
				'webhooks_url'      => 'https://forge.example/owner/manual-repo/hooks',
			)
		);
		$ready_html = (string) ob_get_clean();

		self::assertStringContainsString( '<h3 id="ran-booster-repository-webhook-heading">Push-to-Deploy</h3>', $ready_html );
		self::assertStringContainsString( '>Ready</span>', $ready_html );
		self::assertStringContainsString( 'No signed delivery recorded yet. Set up or Validate to test delivery.', $ready_html );
		self::assertStringContainsString( 'data-ran-booster-manual-setup-inline', $ready_html );
		self::assertStringContainsString( 'Add a webhook on Forge with these values.', $ready_html );
		self::assertStringNotContainsString( 'hide-if-js', $ready_html );

		// When the site cannot receive webhooks, show the single site info notice and omit inline manual setup.
		ob_start();
		( new RepositoryDetailRenderer() )->render(
			$row,
			'Forge',
			'https://example.test/activity',
			false,
			'This site needs a <a href="https://example.test/wp-admin/options-general.php">public HTTPS URL</a> to receive webhooks; manual updates still work.',
			null,
			array(
				'manual_setup_html' => $manual_setup,
			)
		);
		$blocked_html = (string) ob_get_clean();

		self::assertStringContainsString( '>Not ready</span>', $blocked_html );
		self::assertStringContainsString( 'id="ran-booster-repository-webhook-site-notice"', $blocked_html );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="info"', $blocked_html );
		self::assertStringContainsString( 'https://example.test/wp-admin/options-general.php', $blocked_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-inline', $blocked_html );
	}

	public function test_incomplete_package_inventory_disables_repository_workflow_controls(): void {
		$webhook_called = false;
		ob_start();
		( new RepositoryDetailRenderer() )->render(
			array(
				'repository'                => 'owner/incomplete',
				'source_key'                => 'branch',
				'package_summaries'         => array(),
				'package_summaries_omitted' => 2,
				'details'                   => array(),
				'actions'                   => array(),
			),
			'GitHub',
			'https://example.test/activity',
			true,
			'',
			static function () use ( &$webhook_called ): bool {
				$webhook_called = true;
				return true;
			}
		);
		$html = (string) ob_get_clean();

		self::assertFalse( $webhook_called );
		self::assertStringContainsString( '<h3 id="ran-booster-repository-packages-heading">Packages (2)</h3>', $html );
		self::assertStringContainsString( 'id="ran-booster-repository-incomplete-inventory-heading">Package inventory incomplete</h3>', $html );
		self::assertStringContainsString( '2 connected package is not shown.', $html );
		self::assertStringContainsString( 'disabled aria-disabled="true">Manage webhook</button>', $html );
	}

	public function test_provider_actions_preserve_normalized_descriptions_and_deduplicate_webhooks_link(): void {
		$row = array(
			'repository'        => 'owner/actions',
			'source_key'        => 'branch',
			'package_summaries' => array(),
			'details'           => array(),
			'actions'           => array(
				'core:provider-webhooks' => array(
					'key'          => 'core:provider-webhooks',
					'label'        => 'GitHub webhooks',
					'type'         => 'link',
					'url'          => 'https://github.com/owner/actions/settings/hooks',
					'hidden'       => array(),
					'disabled'     => false,
					'external'     => true,
					'described_by' => '',
				),
				'fixture:custom'         => array(
					'key'          => 'fixture:custom',
					'label'        => 'Custom action',
					'type'         => 'link',
					'url'          => 'https://example.test/custom',
					'hidden'       => array(),
					'disabled'     => true,
					'external'     => false,
					'described_by' => 'reason-id',
				),
			),
		);

		ob_start();
		( new RepositoryDetailRenderer() )->render(
			$row,
			'GitHub',
			'https://example.test/activity',
			true,
			'',
			static function (): string {
				echo '<section data-test-panel>Panel</section>';
				return 'https://github.com/owner/actions/settings/hooks';
			}
		);
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Manage repo webhooks on GitHub', $html );
		self::assertStringContainsString( 'disabled aria-disabled="true" aria-describedby="reason-id">Custom action</button>', $html );
	}

	public function test_bounded_fragments_preserve_preescaped_markup_and_escape_owned_row_values(): void {
		$unsafe   = '<script>alert("fixture")</script>';
		$fragment = static function () use ( $unsafe ): bool {
			echo '<form method="post" hx-post="https://example.test/action" hx-target="#result"><input name="_wpnonce" value="fixture-nonce"><span>';
			echo esc_html( $unsafe );
			echo '</span></form>';
			return true;
		};
		ob_start();
		( new RepositoryDetailRenderer() )->render(
			array(
				'repository' => $unsafe,
				'source_key' => 'branch',
			),
			$unsafe,
			'',
			true,
			'',
			$fragment
		);
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( $unsafe, $html );
		self::assertStringContainsString( esc_html( $unsafe ), $html );
		self::assertStringContainsString( '<form method="post" hx-post="https://example.test/action" hx-target="#result">', $html );
		self::assertStringContainsString( '<input name="_wpnonce" value="fixture-nonce">', $html );
		self::assertStringNotContainsString( '&lt;form', $html );
	}

	public function test_empty_or_throwing_fragments_restore_buffers_and_show_bounded_fallbacks(): void {
		foreach ( array( false, true ) as $throws ) {
			$fragment = static function () use ( $throws ): bool {
				if ( $throws ) {
					echo 'discarded partial fragment';
					ob_start();
					throw new \RuntimeException( 'private callback failure' );
				}
				echo '  ';
				return true;
			};
			$level    = ob_get_level();
			ob_start();
			try {
				( new RepositoryDetailRenderer() )->render(
					array(
						'repository' => 'owner/repository',
						'source_key' => 'branch',
					),
					'Fixture',
					'',
					true,
					'',
					$fragment
				);
				self::assertSame( $level + 1, ob_get_level() );
				$html = (string) ob_get_contents();
				self::assertStringNotContainsString( 'discarded partial fragment', $html );
				self::assertStringNotContainsString( 'private callback failure', $html );
				self::assertStringContainsString( 'Repository webhook management is temporarily unavailable', $html );
				self::assertStringContainsString( 'data-ran-booster-card="provider" aria-labelledby="ran-booster-repository-webhook-heading"', $html );
			} finally {
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
			}
			self::assertSame( $level, ob_get_level() );
		}
	}

	public function test_manual_setup_partial_renders_provider_row_order_shared_secret_field_and_replace_option(): void {
		$manual_setup = array(
			'provider_code'         => 'gh',
			'provider_label'        => 'GitHub',
			'repository'            => 'owner/repo',
			'webhooks_url'          => 'https://github.com/owner/repo/settings/hooks',
			'payload_url'           => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
			'event'                 => 'Just the push event',
			'profiles'              => array(
				array(
					'id'            => 'wh_repo_1',
					'label'         => 'Repo hook',
					'scope'         => 'repository',
					'scope_label'   => 'Repository',
					'is_repository' => true,
				),
				array(
					'id'            => 'wh_owner_1',
					'label'         => 'Org hook',
					'scope'         => 'owner',
					'scope_label'   => 'Owner',
					'is_repository' => false,
				),
			),
			'selected_profile_id'   => 'wh_repo_1',
			'repository_profile'    => array(
				'id'    => 'wh_repo_1',
				'label' => 'Repo hook',
			),
			'can_save_secret'       => true,
			'save_disabled_reason'  => '',
			'storage_setup_on_save' => false,
			'interaction_values'    => '{}',
			'field_prefix'          => 'ran-booster-manual-webhook',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$html = (string) ob_get_clean();

		// Instruction with linked provider name + external link marker.
		self::assertStringContainsString( 'Add a webhook on <a href="https://github.com/owner/repo/settings/hooks" target="_blank" rel="noopener noreferrer">GitHub', $html );
		self::assertStringContainsString( '(opens in a new tab)', $html );

		// Exact row order: Payload URL -> Content type -> Secret -> Events.
		$payload_pos = strpos( $html, '<dt>Payload URL</dt>' );
		$ctype_pos   = strpos( $html, '<dt>Content type</dt>' );
		$secret_pos  = strpos( $html, 'Secret</label></dt>' );
		$events_pos  = strpos( $html, '<dt>Events</dt>' );
		self::assertIsInt( $payload_pos );
		self::assertIsInt( $ctype_pos );
		self::assertIsInt( $secret_pos );
		self::assertIsInt( $events_pos );
		self::assertLessThan( $ctype_pos, $payload_pos );
		self::assertLessThan( $secret_pos, $ctype_pos );
		self::assertLessThan( $events_pos, $secret_pos );

		// Reuses copy-displayed-value for Payload URL and secret-field pattern (masked input, hidden/disabled eye, disabled copy).
		self::assertStringContainsString( 'class="ran-booster-copy-value" data-copy-value-tools', $html );
		self::assertStringContainsString( '<code>application/json</code>', $html );
		self::assertStringContainsString( 'Replace &quot;Repo hook&quot; with a new value', $html );
		self::assertStringContainsString( 'id="ran-booster-manual-webhook-secret" type="password"', $html );
		self::assertStringContainsString( 'data-webhook-secret-visibility', $html );
		self::assertStringContainsString( 'hidden disabled><span class="dashicons dashicons-visibility" data-webhook-secret-visibility-icon', $html );
		self::assertStringContainsString( 'aria-label="Copy secret" title="Copy secret" disabled', $html );
		self::assertStringContainsString( '>Save webhook secret</button>', $html );
		self::assertStringContainsString( 'Just the push event', $html );

		// When the repository has no repository-scoped secret yet, shows "New repository secret".
		$manual_setup['repository_profile'] = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$new_html = (string) ob_get_clean();
		self::assertStringContainsString( '>New repository secret</option>', $new_html );
	}
}
