<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminActionNormalizer;
use RAN\Admin\Component\ButtonClasses;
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
					'key'      => 'core:webhook-last-verified',
					'label'    => 'Last verified',
					'value'    => '2026-08-20T01:02:03Z',
					'datetime' => '2026-08-20T01:02:03Z',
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

		// Page heading uses single-icon Git repo identity mark and unobstructed provider mark + orientation metadata in Row 2.
		self::assertStringContainsString( '<header class="ran-booster-package-settings__heading ran-booster-identity-header">', $html );
		self::assertStringContainsString( 'class="ran-booster-identity-mark" aria-hidden="true"', $html );
		self::assertStringNotContainsString( 'ran-booster-identity-mark--composite', $html );
		self::assertStringNotContainsString( 'ran-booster-identity-mark__badge', $html );
		self::assertStringContainsString( '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">owner/shared</h2>', $html );
		self::assertStringContainsString( '<span>GitHub</span>', $html );
		self::assertStringContainsString( '<span>Packages (2)</span>', $html );
		self::assertStringNotContainsString( 'data-ran-booster-badge-intent="none">GitHub</span>', $html );

		// Conflicting sources warning notice uses static Notice title and description parts.
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Conflicting sources.</div>', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>Review the package settings before using release workflow.</p></div>', $html );
		self::assertStringNotContainsString( '<p><strong>Conflicting sources.</strong>', $html );

		// Card 1: Packages (n) read-only description sits in the header above the table, Package cell drops code identifier, Updates StatusBadge linked to #ran-booster-deployment-policy, Parent of active preserved, no Save updates or selects.
		self::assertStringContainsString( '<h3 id="ran-booster-repository-packages-heading">Packages (2)</h3>', $html );
		self::assertStringContainsString( '<div class="ran-booster-data-table-wrap" role="region" tabindex="0" aria-label="Packages (2)">', $html );
		self::assertStringContainsString( '<th scope="col">Package</th><th scope="col">Update source</th><th scope="col">Updates</th><th scope="col">WordPress state</th>', $html );
		$note_pos  = strpos( $html, '<p class="ran-booster-section__description">Repository relationships are read-only here. Change package-owned settings from the linked plugin or theme.</p>' );
		$table_pos = strpos( $html, '<table class="ran-booster-data-table ran-booster-data-table--rows ran-booster-repository-detail__packages">' );
		self::assertIsInt( $note_pos );
		self::assertIsInt( $table_pos );
		self::assertLessThan( $table_pos, $note_pos );
		self::assertStringContainsString( '<span class="description">Plugin</span>', $html );
		self::assertStringContainsString( '<span class="description">Theme</span>', $html );
		self::assertStringNotContainsString( '<code>owner/plugin.php</code>', $html );
		self::assertStringNotContainsString( '<code>owner-parent-theme</code>', $html );
		self::assertStringContainsString( 'href="https://example.test/plugins?package=owner%2Fplugin.php#ran-booster-deployment-policy"', $html );
		self::assertStringContainsString( 'href="https://example.test/themes?package=owner-parent-theme#ran-booster-deployment-policy"', $html );
		self::assertStringContainsString( '>Automatic</span>', $html );
		self::assertStringContainsString( '>Manual</span>', $html );
		self::assertStringContainsString( '>Active</span>', $html );
		self::assertStringContainsString( '>Parent of active</span>', $html );
		self::assertStringNotContainsString( 'ran-booster-icon--subtle', $html );
		self::assertStringContainsString( 'width="14" height="14"', $html );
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

		// Repository summary sidebar matches Package summary markup and required facts (counting Branch packages only).
		self::assertStringContainsString( '<aside class="ran-booster-package-summary ran-booster-summary-grid ran-booster-summary-grid--standalone ran-booster-repository-detail__sidebar" aria-label="Repository summary" data-ran-booster-repository-summary>', $html );
		self::assertStringContainsString( '2 packages · 1 of 1 set to Automatic', $html );
		self::assertStringNotContainsString( 'update on push', $html );
		self::assertStringContainsString( '<time datetime="2026-08-20T01:02:03Z">2026-08-20T01:02:03Z</time>', $html );
		self::assertStringContainsString( 'Repo hook (Repository)', $html );
		self::assertStringContainsString( 'href="https://github.com/owner/shared"', $html );
		self::assertStringContainsString( 'Open repository', $html );
		self::assertStringContainsString( '(opens in a new tab)', $html );
		self::assertMatchesRegularExpression( '/href="https:\/\/example\.test\/activity"[^>]*>.*?<span>View activity<\/span><\/a>/s', $html );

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
		self::assertStringNotContainsString( 'data-ran-booster-repository-webhook-state', $blocked_html );
		self::assertStringNotContainsString( 'No signed delivery recorded yet.', $blocked_html );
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
				self::assertStringNotContainsString( 'Manage repository webhook', $html );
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
				'id'     => 'wh_repo_1',
				'label'  => 'Repo hook',
				'target' => 'Owner/Repo',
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
		// With a saved secret selected initially, the saved-secret hint is visible, the editable secret wrapper is hidden, and the dialog footer shows only Close.
		self::assertStringContainsString( 'class="ran-booster-copy-value" data-copy-value-tools', $html );
		self::assertStringContainsString( '<code>application/json</code>', $html );
		self::assertStringContainsString( 'Replace &quot;Repo hook&quot; with a new value', $html );
		self::assertStringContainsString( 'name="ran_booster[target]" value="Owner/Repo" data-ran-booster-manual-secret-target', $html );
		self::assertStringContainsString( 'data-profile-target="Owner/Repo"', $html );
		self::assertStringContainsString( 'data-ran-booster-manual-saved-hint>Saved secrets can’t be shown again.</p>', $html );
		self::assertStringContainsString( 'data-ran-booster-manual-secret-editor data-webhook-secret-tools data-copy-value-tools hidden>', $html );
		self::assertStringContainsString( 'id="ran-booster-manual-webhook-secret" type="password"', $html );
		$dom = new \DOMDocument();
		@$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Legacy DOM parser does not recognize HTML5 view elements.
		$xpath = new \DOMXPath( $dom );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-manual-webhook-secret" and @required])' ) );
		self::assertStringContainsString( 'data-webhook-secret-visibility', $html );
		self::assertStringContainsString( 'hidden disabled><span class="ran-booster-secret-visibility-icon" data-webhook-secret-visibility-icon data-icon-state="eye"', $html );
		self::assertStringContainsString( 'aria-label="Copy secret" title="Copy secret" disabled', $html );
		self::assertStringContainsString( '<strong>Copy the secret before saving.</strong> Booster won’t show it again.', $html );
		self::assertStringNotContainsString( 'Booster will not reveal a saved secret again.', $html );
		self::assertStringContainsString( '>Save webhook secret</button>', $html );
		self::assertStringContainsString( 'Just the push event', $html );
		self::assertStringContainsString( 'class="' . ButtonClasses::for( 'neutral', 'outline' ) . '" data-ran-booster-manual-secret-cancel hidden>Cancel</button>', $html );
		self::assertStringContainsString( 'data-ran-booster-manual-secret-save data-ran-booster-busy-label="Saving…" hidden>Save webhook secret</button>', $html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-close', $html );
		$closing_pos = strpos( $html, 'Booster verifies the webhook when its first delivery arrives.' );
		self::assertIsInt( $closing_pos );
		self::assertGreaterThan( $events_pos, $closing_pos );

		// When a non-replaceable repository secret (e.g. Booster-created) exists, NEITHER New nor Replace nor an editable form is rendered.
		$assisted_setup                       = $manual_setup;
		$assisted_setup['repository_profile'] = null;
		$manual_setup_backup                  = $manual_setup;
		$manual_setup                         = $assisted_setup;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$assisted_html = (string) ob_get_clean();
		self::assertStringContainsString( 'data-ran-booster-manual-saved-hint>Saved secrets can’t be shown again.</p>', $assisted_html );
		self::assertStringNotContainsString( '>New repository secret</option>', $assisted_html );
		self::assertStringNotContainsString( 'value="__replace__"', $assisted_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-secret-form', $assisted_html );
		self::assertStringNotContainsString( 'Save webhook secret', $assisted_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-close', $assisted_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-footer', $assisted_html );

		// When the repository has only an owner secret (no repository secret yet), shows "New repository secret" and leaves hidden id empty.
		$manual_setup                        = $manual_setup_backup;
		$manual_setup['profiles']            = array( $manual_setup_backup['profiles'][1] );
		$manual_setup['selected_profile_id'] = 'wh_owner_1';
		$manual_setup['repository_profile']  = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$new_html = (string) ob_get_clean();
		self::assertStringContainsString( '>New repository secret</option>', $new_html );
		self::assertStringContainsString( 'name="ran_booster[id]" value="" data-ran-booster-manual-secret-id', $new_html );
		self::assertStringContainsString( 'name="ran_booster[target]" value="owner/repo" data-ran-booster-manual-secret-target', $new_html );
		self::assertStringContainsString( 'data-ran-booster-manual-secret-editor data-webhook-secret-tools data-copy-value-tools hidden>', $new_html );

		// When no saved secrets exist, "New repository secret" is selected and the editable secret field is visible initially.
		$manual_setup['profiles']            = array();
		$manual_setup['selected_profile_id'] = '';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$empty_html            = (string) ob_get_clean();
		$expected_create_nonce = wp_create_nonce(
			\RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh' )
		);
		self::assertStringContainsString( 'value="__new__" data-profile-id="" data-profile-nonce="' . $expected_create_nonce . '" data-profile-label="owner/repo" data-profile-target="owner/repo" selected="selected">New repository secret</option>', $empty_html );
		self::assertStringContainsString( 'data-ran-booster-manual-saved-hint hidden>Saved secrets can’t be shown again.</p>', $empty_html );
		self::assertStringContainsString( 'data-ran-booster-manual-secret-editor data-webhook-secret-tools data-copy-value-tools>', $empty_html );
		self::assertStringContainsString( 'class="' . ButtonClasses::for( 'neutral', 'outline' ) . '" data-ran-booster-manual-secret-cancel>Cancel</button>', $empty_html );
		self::assertStringContainsString( 'data-ran-booster-manual-secret-save data-ran-booster-busy-label="Saving…">Save webhook secret</button>', $empty_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-close', $empty_html );

		// When saving is disabled without a disabled reason (e.g. provider has no repository scope), omit "Copy the secret before saving." and Save.
		$manual_setup['can_save_secret']      = false;
		$manual_setup['save_disabled_reason'] = '';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$no_scope_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Copy the secret before saving.', $no_scope_html );
		self::assertStringNotContainsString( 'Save webhook secret', $no_scope_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-secret-form', $no_scope_html );
	}

	public function test_sidebar_counts_branch_packages_only_and_hides_automatic_count_and_last_verified_on_releases_only_repos(): void {
		$package = static fn ( string $name, string $source, string $policy ): array => array(
			'type'              => 'plugin',
			'identifier'        => 'acme/' . $name . '.php',
			'display_name'      => ucfirst( $name ),
			'settings_url'      => 'https://example.test/plugins?package=acme%2F' . $name . '.php',
			'source'            => $source,
			'source_revision'   => 1,
			'branch'            => 'branch' === $source ? 'main' : '',
			'subdirectory'      => '',
			'deployment_policy' => $policy,
			'wordpress_state'   => array(
				'active' => true,
				'label'  => 'Active',
				'intent' => 'stable',
			),
		);

		// (a) Branch-only repo.
		ob_start();
		( new RepositoryDetailRenderer() )->render(
			array(
				'repository'            => 'acme/branch-only',
				'source_key'            => 'branch',
				'local_secret_coverage' => 'repository',
				'package_summaries'     => array( $package( 'alpha', 'branch', 'manual' ) ),
				'details'               => array(),
				'actions'               => array(),
			),
			'GitHub',
			'https://example.test/activity',
			true,
			'',
			null
		);
		$branch_only = (string) ob_get_clean();
		self::assertStringContainsString( '1 package · 0 of 1 set to Automatic', $branch_only );
		self::assertStringContainsString( 'Last verified', $branch_only );

		// (b) Mixed Branch + Releases repo where Releases package is Automatic: only Branch packages are counted.
		ob_start();
		( new RepositoryDetailRenderer() )->render(
			array(
				'repository'            => 'acme/mixed',
				'source_key'            => 'mixed',
				'local_secret_coverage' => 'repository',
				'package_summaries'     => array(
					$package( 'alpha', 'branch', 'manual' ),
					$package( 'beta', 'release_asset', 'automatic' ),
				),
				'details'               => array(),
				'actions'               => array(),
			),
			'GitHub',
			'https://example.test/activity',
			true,
			'',
			null
		);
		$mixed = (string) ob_get_clean();
		self::assertStringContainsString( '2 packages · 0 of 1 set to Automatic', $mixed );
		self::assertStringContainsString( 'Last verified', $mixed );

		// (c) Releases-only repo: no Automatic count, no Last verified row, and no Review webhook cleanup button.
		ob_start();
		( new RepositoryDetailRenderer() )->render(
			array(
				'repository'            => 'acme/releases-only',
				'source_key'            => 'release_asset',
				'has_branch_consumer'   => false,
				'local_secret_coverage' => 'repository',
				'package_summaries'     => array( $package( 'gamma', 'release_asset', 'automatic' ) ),
				'details'               => array(),
				'actions'               => array(
					'core:webhook-cleanup-review' => array(
						'key'          => 'core:webhook-cleanup-review',
						'label'        => 'Review webhook cleanup',
						'type'         => 'link',
						'url'          => 'https://example.test/repo#ran-booster-repository-webhook-heading',
						'hidden'       => array(),
						'disabled'     => false,
						'external'     => false,
						'described_by' => '',
					),
				),
			),
			'GitHub',
			'https://example.test/activity',
			true,
			'',
			null
		);
		$releases_only = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<p class="ran-booster-package-summary__value">.*?<span>1 package<\/span>.*?<\/p>/s', $releases_only );
		self::assertStringNotContainsString( 'set to Automatic', $releases_only );
		self::assertStringNotContainsString( 'Last verified', $releases_only );
		self::assertStringNotContainsString( 'Review webhook cleanup', $releases_only );
	}

	public function test_sidebar_derives_verification_from_last_verified_at_not_historical_verified_push_at(): void {
		$stored   = array();
		$exists   = false;
		$store    = new \RAN\Webhook\WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $already_exists ) use ( &$stored, &$exists ): bool {
				unset( $option, $expected, $already_exists );
				$stored = is_array( $replacement ) ? $replacement : array();
				$exists = true;
				return true;
			},
			static function () use ( &$stored, &$exists ): array {
				return array(
					'exists' => $exists,
					'value'  => $stored,
				);
			}
		);
		$secret_1 = 'wh_' . str_repeat( 'a', 24 );
		$secret_2 = 'wh_' . str_repeat( 'b', 24 );
		// Initial verified delivery followed by upsert that clears last_verified_at.
		self::assertSame( \RAN\Webhook\WebhookStateStore::WRITE_APPLIED, $store->record_verified( 'gh', '101', '2026-08-20T01:02:03Z', $secret_1 ) );
		self::assertSame( \RAN\Webhook\WebhookStateStore::WRITE_APPLIED, $store->record_upsert( 'gh', '101', $secret_2, 1 ) );
		$record = $store->find( 'gh', '101' );
		self::assertIsArray( $record );
		self::assertNull( $record['last_verified_at'] );

		$model_ref = ( new \ReflectionClass( \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::class ) )->newInstanceWithoutConstructor();
		$base_row  = array(
			'repository'              => 'owner/auto',
			'source_key'              => 'branch',
			'local_secret_coverage'   => 'repository',
			'verified_push_available' => true,
			'verified_push_at'        => '2026-08-20T01:02:03Z',
			'package_summaries'       => array(
				array(
					'type'              => 'plugin',
					'identifier'        => 'owner/auto.php',
					'display_name'      => 'Auto Plugin',
					'settings_url'      => 'https://example.test/plugins?package=owner%2Fauto.php',
					'source'            => 'branch',
					'source_revision'   => 1,
					'branch'            => 'main',
					'subdirectory'      => '',
					'deployment_policy' => 'automatic',
				),
			),
			'actions'                 => array(),
		);

		$row_after_upsert            = $base_row;
		$row_after_upsert['details'] = $model_ref->history_details( $record['last_verified_at'] );
		ob_start();
		( new RepositoryDetailRenderer() )->render( $row_after_upsert, 'GitHub', 'https://example.test/activity', true, '', null );
		$after_upsert_html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<p class="ran-booster-package-summary__value">\s*Never\s*<\/p>/', $after_upsert_html );
		self::assertStringNotContainsString( '<time datetime="2026-08-20T01:02:03Z">', $after_upsert_html );
		self::assertStringNotContainsString( 'data-ran-booster-badge-intent="stable">Active</span>', $after_upsert_html );

		// Subsequent Validate ping records a newer last_verified_at; sidebar advances to it.
		self::assertSame( \RAN\Webhook\WebhookStateStore::WRITE_APPLIED, $store->record_verified( 'gh', '101', '2026-09-01T09:10:11Z', $secret_2 ) );
		$reverified_record = $store->find( 'gh', '101' );
		self::assertIsArray( $reverified_record );
		$row_after_ping            = $base_row;
		$row_after_ping['details'] = $model_ref->history_details( $reverified_record['last_verified_at'] );
		ob_start();
		( new RepositoryDetailRenderer() )->render( $row_after_ping, 'GitHub', 'https://example.test/activity', true, '', null );
		$after_ping_html = (string) ob_get_clean();

		self::assertStringContainsString( '<time datetime="2026-09-01T09:10:11Z">2026-09-01T09:10:11Z</time>', $after_ping_html );
		self::assertStringContainsString( 'data-ran-booster-badge-intent="stable">Active</span>', $after_ping_html );
		self::assertStringNotContainsString( '<time datetime="2026-08-20T01:02:03Z">', $after_ping_html );
	}

	public function test_releases_only_push_to_deploy_card_renders_unused_copy_and_cleanup_cases_for_non_managed_provider(): void {
		$release_package = array(
			'type'              => 'plugin',
			'identifier'        => 'acme/release.php',
			'display_name'      => 'Release Plugin',
			'settings_url'      => 'https://example.test/plugins?package=acme%2Frelease.php',
			'source'            => 'release_asset',
			'source_revision'   => 1,
			'branch'            => '',
			'subdirectory'      => '',
			'deployment_policy' => 'manual',
			'wordpress_state'   => array(
				'active' => true,
				'label'  => 'Active',
				'intent' => 'stable',
			),
		);
		$site_reason     = 'This site needs a <a href="https://example.test/wp-admin/options-general.php">public HTTPS URL</a> to receive webhooks; manual updates still work.';
		$webhooks_url    = 'https://forge.example/acme/release/settings/hooks';

		// Case 1: Releases-only, no verified webhook, no secret coverage (both ready and site-blocked).
		$clean_row = array(
			'repository'            => 'acme/release',
			'source_key'            => 'release_asset',
			'has_branch_consumer'   => false,
			'local_secret_coverage' => 'none',
			'package_summaries'     => array( $release_package ),
			'details'               => array(),
			'actions'               => array(
				'core:provider-webhooks' => array(
					'key'          => 'core:provider-webhooks',
					'label'        => 'Forge',
					'type'         => 'link',
					'url'          => 'https://example.test/repo#ran-booster-repository-webhook-heading',
					'hidden'       => array(),
					'disabled'     => false,
					'external'     => true,
					'described_by' => '',
				),
			),
		);
		foreach ( array( true, false ) as $receiver_ready ) {
			ob_start();
			( new RepositoryDetailRenderer() )->render(
				$clean_row,
				'Forge',
				'https://example.test/activity',
				$receiver_ready,
				$receiver_ready ? '' : $site_reason,
				null,
				array(
					'manual_setup_html' => '<div data-ran-booster-manual-setup-content>Manual</div>',
					'webhooks_url'      => $webhooks_url,
				)
			);
			$html = (string) ob_get_clean();

			self::assertStringContainsString( '<h3 id="ran-booster-repository-webhook-heading">Push-to-Deploy</h3>', $html );
			self::assertStringContainsString( '>Not in use</span>', $html );
			self::assertStringContainsString( 'Every package here uses Releases, so pushes aren’t used and no webhook is needed.', $html );
			self::assertStringNotContainsString( 'id="ran-booster-repository-webhook-site-notice"', $html );
			self::assertStringNotContainsString( 'Published-release packages ignore pushes', $html );
			self::assertStringNotContainsString( '<select', $html );
			self::assertStringNotContainsString( '>Set up</button>', $html );
			self::assertStringNotContainsString( '>Validate</button>', $html );
			self::assertStringNotContainsString( '>Remove</button>', $html );
			self::assertStringNotContainsString( '>Manual setup</button>', $html );
			self::assertStringNotContainsString( 'data-ran-booster-manual-setup-inline', $html );
			self::assertStringNotContainsString( 'Manage repo webhooks on Forge', $html );
		}

		// Case 2: Cleanup case (secret coverage OR verified webhook) for both ready and site-blocked sites.
		$cleanup_rows = array(
			'secret coverage'  => array(
				'repository'            => 'acme/release',
				'source_key'            => 'release_asset',
				'has_branch_consumer'   => false,
				'local_secret_coverage' => 'repository',
				'package_summaries'     => array( $release_package ),
				'details'               => array(),
				'actions'               => array(),
			),
			'verified webhook' => array(
				'repository'            => 'acme/release',
				'source_key'            => 'release_asset',
				'has_branch_consumer'   => false,
				'local_secret_coverage' => 'none',
				'package_summaries'     => array( $release_package ),
				'details'               => array(
					array(
						'key'      => 'core:webhook-last-verified',
						'label'    => 'Last verified',
						'value'    => '2026-08-20T01:02:03Z',
						'datetime' => '2026-08-20T01:02:03Z',
					),
				),
				'actions'               => array(),
			),
		);
		foreach ( $cleanup_rows as $case_name => $cleanup_row ) {
			foreach ( array( true, false ) as $receiver_ready ) {
				ob_start();
				( new RepositoryDetailRenderer() )->render(
					$cleanup_row,
					'Forge',
					'https://example.test/activity',
					$receiver_ready,
					$receiver_ready ? '' : $site_reason,
					null,
					array(
						'manual_setup_html' => '<div data-ran-booster-manual-setup-content>Manual</div>',
						'webhooks_url'      => $webhooks_url,
					)
				);
				$html = (string) ob_get_clean();

				self::assertStringContainsString( '<h3 id="ran-booster-repository-webhook-heading">Push-to-Deploy</h3>', $html, $case_name );
				self::assertStringContainsString( '>Not in use</span>', $html, $case_name );
				self::assertStringContainsString( 'Published-release packages ignore pushes; no Branch package currently uses this repository webhook.', $html, $case_name );
				self::assertStringContainsString( 'data-ran-booster-repository-webhook-cleanup-notice', $html, $case_name );
				self::assertStringContainsString( 'href="' . $webhooks_url . '" target="_blank" rel="noopener noreferrer">Manage repo webhooks on Forge', $html, $case_name );
				self::assertStringContainsString( '<span aria-hidden="true">↗</span><span class="screen-reader-text"> (opens in a new tab)</span>', $html, $case_name );
				self::assertStringNotContainsString( 'Every package here uses Releases', $html, $case_name );
				self::assertStringNotContainsString( '<select', $html, $case_name );
				self::assertStringNotContainsString( '>Set up</button>', $html, $case_name );
				self::assertStringNotContainsString( '>Validate</button>', $html, $case_name );
				self::assertStringNotContainsString( '>Manual setup</button>', $html, $case_name );
				self::assertStringNotContainsString( 'ran-booster-card-footer', $html, $case_name );

				$document = new \DOMDocument();
				$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
				$xpath   = new \DOMXPath( $document );
				$buttons = $xpath->query( '//button[normalize-space(.)="Remove"]' );
				self::assertInstanceOf( \DOMNodeList::class, $buttons );
				self::assertSame( 1, $buttons->length, $case_name );
				$remove = $buttons->item( 0 );
				self::assertInstanceOf( \DOMElement::class, $remove );
				self::assertTrue( $remove->hasAttribute( 'disabled' ), $case_name );
				self::assertSame( 'true', $remove->getAttribute( 'aria-disabled' ), $case_name );
				$described_raw = preg_split( '/\s+/', trim( $remove->getAttribute( 'aria-describedby' ) ) );
				$described_by  = is_array( $described_raw ) ? $described_raw : array();
				if ( $receiver_ready ) {
					self::assertStringNotContainsString( 'id="ran-booster-repository-webhook-site-notice"', $html, $case_name );
					self::assertContains( 'repository-webhook-management-disabled-reason-remove', $described_by, $case_name );
				} else {
					self::assertSame( 1, substr_count( $html, 'id="ran-booster-repository-webhook-site-notice"' ), $case_name );
					self::assertContains( 'ran-booster-repository-webhook-site-notice', $described_by, $case_name );
				}
			}
		}
	}

	public function test_provider_post_action_emits_confirm_message_only_when_non_empty(): void {
		$actions = ( new AdminActionNormalizer() )->normalize(
			array(
				'addon:purge' => array(
					'type'            => 'post',
					'label'           => 'Purge cache',
					'url'             => admin_url( 'admin-post.php' ),
					'hidden'          => array(
						'action'   => 'addon_purge',
						'_wpnonce' => 'nonce-1',
					),
					'confirm_message' => 'Purge "owner/repo" cache?',
				),
				'addon:ping'  => array(
					'type'   => 'post',
					'label'  => 'Ping',
					'url'    => admin_url( 'admin-post.php' ),
					'hidden' => array(
						'action'   => 'addon_ping',
						'_wpnonce' => 'nonce-2',
					),
				),
			)
		);

		ob_start();
		( new RepositoryDetailRenderer() )->render(
			array(
				'repository'        => 'owner/repo',
				'source_key'        => 'branch',
				'package_summaries' => array(),
				'details'           => array(),
				'actions'           => $actions,
			),
			'GitHub',
			'https://example.test/activity',
			true,
			'',
			null
		);
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-reinstall-confirm-message="Purge &quot;owner/repo&quot; cache?"', $html );
		self::assertSame( 1, substr_count( $html, 'data-reinstall-confirm-message=' ) );
	}

	public function test_unavailable_repository_detail_view_keeps_repo_identity_header_and_description(): void {
		$selected_repository_row = null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/repository-detail.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<header class="ran-booster-page-shell__header ran-booster-provider__header ran-booster-identity-header">', $html );
		self::assertStringContainsString( '<span class="ran-booster-identity-mark" aria-hidden="true">', $html );
		self::assertStringContainsString( '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">Repository unavailable</h2>', $html );
		self::assertStringContainsString( '<p class="ran-booster-page-heading__description ran-booster-identity-header__meta">Managed repository details and Push-to-Deploy status.</p>', $html );
		self::assertStringContainsString( 'That managed repository is no longer available.', $html );
	}
}
