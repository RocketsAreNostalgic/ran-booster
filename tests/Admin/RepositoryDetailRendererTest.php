<?php
/**
 * Behavioral, escaping, buffer-safety, and action-rendering tests for RepositoryDetailRenderer.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminActionNormalizer;
use RAN\Admin\Component\RepositoryDetailRenderer;

final class RepositoryDetailRendererTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_package_view_multisite'] );
		parent::tearDown();
	}
	public function test_detail_badges_escape_labels_map_known_tones_and_hide_card_when_only_core_webhook_details_exist(): void {
		$details = array();
		$tones   = array(
			'neutral' => 'none',
			'pending' => 'none',
			'ok'      => 'stable',
			'success' => 'stable',
			'warning' => 'medium',
			'error'   => 'high',
			'info'    => 'informational',
			'future'  => 'none',
		);
		foreach ( array_keys( $tones ) as $tone ) {
			$details[] = array_combine(
				array( 'key', 'label', 'value', 'tone' ),
				array( 'provider:' . $tone, 'Tone ' . $tone, 'Exact <' . $tone . '> "q"', $tone )
			);
		}
		$details[] = array_combine(
			array( 'key', 'label', 'value', 'tone' ),
			array( 'core:webhook-recorded-status', 'Webhook verification', 'Signed delivery received', 'ok' )
		);

		$html = $this->render_detail(
			array(
				'repository' => 'owner/tones',
				'source_key' => 'branch',
				'details'    => $details,
			)
		);
		foreach ( $tones as $tone => $intent ) {
			self::assertStringContainsString( 'data-ran-booster-badge-intent="' . $intent . '">Exact &lt;' . $tone . '&gt; &quot;q&quot;</span>', $html, $tone );
		}
		self::assertStringContainsString( '<h3 id="ran-booster-repository-details-heading"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'repo', 'ran-booster-icon--muted', 16 ) . '<span>Repository details</span></span></h3>', $html );
		self::assertStringNotContainsString( 'Webhook verification', $html );

		$clean_html = $this->render_detail(
			array(
				'repository' => 'owner/clean',
				'source_key' => 'branch',
				'details'    => array(),
			)
		);
		self::assertStringNotContainsString( 'Repository details', $clean_html );
	}

	public function test_unified_view_renders_read_only_packages_parent_of_active_branch_only_counts_and_hides_releases_only_fields(): void {
		$mixed_row  = array(
			'repository'            => 'owner/shared',
			'repository_url'        => 'https://github.com/owner/shared',
			'source_key'            => 'mixed',
			'local_secret_coverage' => 'repository',
			'package_summaries'     => array(
				$this->pkg( 'plugin', 'owner/plugin.php', 'Plugin <script>x</script>', 'branch', 'automatic', 'Active', 'stable', 'main', 'packages/plugin' ),
				array_merge(
					$this->pkg( 'theme', 'owner-parent', 'Parent <script>y</script>', 'release_asset', 'automatic', 'Parent of active', 'informational' ),
					array( 'settings_url' => '' )
				),
			),
			'details'               => array(
				array_combine(
					array( 'key', 'label', 'value', 'datetime' ),
					array( 'core:webhook-last-verified', 'Last verified', '2026-08-20T01:02:03Z', '2026-08-20T01:02:03Z' )
				),
			),
		);
		$mixed_html = $this->render_detail( $mixed_row, 'GitHub', true, '', null, array( 'webhook_secret_label' => 'Repo hook (Repository)' ) );
		self::assertStringContainsString( 'data-ran-booster-badge-intent="stable">Active</span>', RepositoryDetailRenderer::header_markup( $mixed_row, 'GitHub', null, array(), true ) );

		self::assertStringContainsString( 'Conflicting sources.', $mixed_html );
		self::assertStringContainsString( '<h3 id="ran-booster-repository-packages-heading"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'layers', 'ran-booster-icon--muted', 16 ) . '<span>Packages (2)</span></span></h3>', $mixed_html );
		self::assertStringContainsString( '<h3 id="ran-booster-repository-webhook-heading"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'broadcast', 'ran-booster-icon--muted', 16 ) . '<span>Push-to-Deploy</span></span></h3>', $mixed_html );
		self::assertStringContainsString( 'Plugin &lt;script&gt;x&lt;/script&gt;', $mixed_html );
		self::assertStringContainsString( 'Parent &lt;script&gt;y&lt;/script&gt;', $mixed_html );
		self::assertStringNotContainsString( '<script>', $mixed_html );
		self::assertStringContainsString( 'href="https://example.test/plugins?package=owner%2Fplugin.php#ran-booster-deployment-policy"', $mixed_html );
		self::assertStringContainsString( '>Parent of active</span>', $mixed_html );
		self::assertStringContainsString( 'Branch · main · packages/plugin', $mixed_html );
		self::assertStringContainsString( 'Ignores pushes', $mixed_html );
		self::assertStringNotContainsString( '<select', $mixed_html );
		self::assertStringContainsString( '2 packages · 1 of 1 set to Automatic', $mixed_html );
		self::assertStringContainsString( '<time datetime="2026-08-20T01:02:03Z">2026-08-20T01:02:03Z</time>', $mixed_html );
		self::assertStringContainsString( 'Repo hook (Repository)', $mixed_html );

		$releases_html = $this->render_detail(
			array(
				'repository'            => 'acme/releases-only',
				'source_key'            => 'release_asset',
				'has_branch_consumer'   => false,
				'local_secret_coverage' => 'repository',
				'package_summaries'     => array( $this->pkg( 'plugin', 'acme/gamma.php', 'Gamma', 'release_asset', 'automatic', 'Active', 'stable' ) ),
				'actions'               => array(
					'core:webhook-cleanup-review' => array_combine(
						array( 'key', 'label', 'type', 'url', 'hidden', 'disabled', 'external', 'described_by' ),
						array( 'core:webhook-cleanup-review', 'Review webhook cleanup', 'link', 'https://example.test/repo', array(), false, false, '' )
					),
				),
			)
		);
		self::assertStringNotContainsString( 'set to Automatic', $releases_html );
		self::assertStringNotContainsString( 'Last verified', $releases_html );
		self::assertStringNotContainsString( 'Review webhook cleanup', $releases_html );
	}

	public function test_incomplete_inventory_suppresses_webhook_callback_and_throwing_or_empty_fragments_restore_buffers(): void {
		$called = false;
		$html   = $this->render_detail(
			array(
				'repository'                => 'owner/incomplete',
				'source_key'                => 'branch',
				'package_summaries'         => array(),
				'package_summaries_omitted' => 2,
			),
			'GitHub',
			true,
			'',
			static function () use ( &$called ): bool {
				$called = true;
				return true;
			}
		);
		self::assertFalse( $called );
		self::assertStringContainsString( '<h3 id="ran-booster-repository-incomplete-inventory-heading"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'alert', 'ran-booster-icon--muted', 16 ) . '<span>Package inventory incomplete</span></span></h3>', $html );
		self::assertStringContainsString( 'disabled aria-disabled="true">Manage webhook</button>', $html );

		foreach ( array( false, true ) as $throws ) {
			$this->start_log_capture();
			$fragment                                 = static function () use ( $throws ): bool {
				if ( $throws ) {
					echo 'discarded partial fragment';
					ob_start();
					throw new \RuntimeException( 'private callback failure', 42 );
				}
				echo '   ';
				return true;
			};
			$level                                    = ob_get_level();
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
			ob_start();
			try {
				( new RepositoryDetailRenderer() )->render(
					array(
						'repository' => 'owner/repo',
						'source_key' => 'branch',
					),
					'Fixture',
					'',
					true,
					'',
					$fragment
				);
				self::assertSame( $level + 1, ob_get_level() );
				$out = (string) ob_get_contents();
				self::assertStringNotContainsString( 'discarded partial fragment', $out );
				self::assertStringNotContainsString( 'private callback failure', $out );
				self::assertStringContainsString( 'Repository webhook management is temporarily unavailable for this repository; manual updates still work.', $out );
				self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">logging in Troubleshooting</a>', $out );
				self::assertStringNotContainsString( 'panel=installation', $out );
			} finally {
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
			}
			self::assertSame( $level, ob_get_level() );
			$lines = $this->captured_log_lines();
			$this->stop_log_capture();
			if ( $throws ) {
				self::assertCount( 1, $lines );
				self::assertStringContainsString( '"step":"webhook_panel_render"', $lines[0] );
				self::assertStringContainsString( '"outcome_code":"webhook_panel_render_failed"', $lines[0] );
				self::assertStringContainsString( '"exception_class":"RuntimeException"', $lines[0] );
				self::assertStringContainsString( '"exception_code":"42"', $lines[0] );
				self::assertStringNotContainsString( 'private callback failure', $lines[0] );
				self::assertStringNotContainsString( 'owner/repo', $lines[0] );
			} else {
				self::assertSame( array(), $lines );
			}
		}

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$plain_html                               = $this->render_detail(
			array(
				'repository' => 'owner/repo',
				'source_key' => 'branch',
			),
			'Fixture',
			true,
			'',
			static fn (): bool => false
		);
		self::assertStringContainsString( 'Turn on logging in Troubleshooting to record why.', $plain_html );
		self::assertStringNotContainsString( 'panel=logging', $plain_html );
	}

	public function test_escapes_owned_values_preserves_preescaped_panel_and_deduplicates_or_confirms_provider_actions(): void {
		$unsafe      = '<script>alert("x")</script>';
		$header_html = RepositoryDetailRenderer::header_markup(
			array(
				'repository'                => $unsafe,
				'source_key'                => 'branch',
				'package_summaries'         => array( $this->pkg( 'plugin', 'acme/a.php', 'Alpha', 'branch', 'automatic', 'Active', 'stable' ) ),
				'package_summaries_omitted' => 1,
			),
			$unsafe,
			null,
			array(
				'data-ran-booster-provider-profile-focus' => true,
				'tabindex'                                => '-1',
			),
			false
		);
		self::assertStringNotContainsString( $unsafe, $header_html );
		self::assertStringContainsString( 'id="ran-booster-provider-heading"', $header_html );
		self::assertStringContainsString( 'data-ran-booster-provider-profile-focus tabindex="-1">' . esc_html( $unsafe ) . '</h2>', $header_html );
		self::assertStringContainsString( '<span>' . esc_html( $unsafe ) . '</span>', $header_html );
		self::assertStringContainsString( '<span class="ran-booster-identity-header__sep" aria-hidden="true">&bull;</span><span>2 connected packages</span>', $header_html );
		self::assertStringContainsString( 'data-ran-booster-badge-intent="medium">Not ready</span>', $header_html );
		self::assertStringNotContainsString( '&middot;', $header_html );

		$html = $this->render_detail(
			array(
				'repository' => $unsafe,
				'source_key' => 'branch',
			),
			$unsafe,
			true,
			'',
			static function () use ( $unsafe ): bool {
				echo '<form method="post"><input name="_wpnonce" value="n"><span>' . esc_html( $unsafe ) . '</span></form>';
				return true;
			}
		);
		self::assertStringNotContainsString( '<header class="ran-booster-identity-header', $html );
		self::assertStringNotContainsString( $unsafe, $html );
		self::assertStringContainsString( esc_html( $unsafe ), $html );
		self::assertStringContainsString( '<form method="post"><input name="_wpnonce" value="n">', $html );

		$actions                           = ( new AdminActionNormalizer() )->normalize(
			array(
				'addon:purge' => array(
					'type'            => 'post',
					'label'           => 'Purge',
					'url'             => admin_url( 'admin-post.php' ),
					'hidden'          => array(
						'action'   => 'purge',
						'_wpnonce' => 'n1',
						'id'       => 'a&amp;b',
					),
					'confirm_message' => 'Purge "owner/repo"?',
				),
				'addon:ping'  => array(
					'type'   => 'post',
					'label'  => 'Ping',
					'url'    => admin_url( 'admin-post.php' ),
					'hidden' => array(
						'action'   => 'ping',
						'_wpnonce' => 'n2',
					),
				),
			)
		);
		$actions['core:provider-webhooks'] = array_combine(
			array( 'key', 'label', 'type', 'url', 'hidden', 'disabled', 'external', 'described_by' ),
			array( 'core:provider-webhooks', 'GitHub webhooks', 'link', 'https://github.com/owner/actions/settings/hooks', array(), false, true, '' )
		);
		$actions['fixture:disabled']       = array_combine(
			array( 'key', 'label', 'type', 'url', 'hidden', 'disabled', 'external', 'described_by' ),
			array( 'fixture:disabled', 'Custom', 'link', 'https://example.test/c', array(), true, false, 'reason-id' )
		);

		$action_html = $this->render_detail(
			array(
				'repository' => 'owner/actions',
				'source_key' => 'branch',
				'actions'    => $actions,
			),
			'GitHub',
			true,
			'',
			static function (): string {
				echo '<section>Panel</section>';
				return 'https://github.com/owner/actions/settings/hooks';
			}
		);
		self::assertStringNotContainsString( 'Manage repo webhooks on GitHub', $action_html );
		self::assertStringContainsString( 'disabled aria-disabled="true" aria-describedby="reason-id">Custom</button>', $action_html );
		self::assertStringContainsString( 'data-reinstall-confirm-message="Purge &quot;owner/repo&quot;?"', $action_html );
		self::assertSame( 1, substr_count( $action_html, 'data-reinstall-confirm-message=' ) );
		self::assertStringContainsString( 'name="id" value="a&amp;amp;b"', $action_html );
	}

	/**
	 * @param array<string, mixed>          $row
	 * @param callable():(bool|string)|null $panel
	 * @param array<string, mixed>          $context
	 */
	private function render_detail( array $row, string $provider = 'GitHub', bool $ready = true, string $msg = '', ?callable $panel = null, array $context = array() ): string {
		ob_start();
		( new RepositoryDetailRenderer() )->render( $row, $provider, 'https://example.test/activity', $ready, $msg, $panel, $context );
		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private function pkg( string $type, string $id, string $name, string $source, string $policy, string $wp_label, string $wp_intent, string $branch = '', string $subdir = '' ): array {
		return array_combine(
			array( 'type', 'identifier', 'display_name', 'settings_url', 'source', 'source_revision', 'branch', 'subdirectory', 'deployment_policy', 'wordpress_state' ),
			array(
				$type,
				$id,
				$name,
				'https://example.test/' . $type . 's?package=' . rawurlencode( $id ),
				$source,
				1,
				$branch,
				$subdir,
				$policy,
				array(
					'active' => 'Active' === $wp_label,
					'label'  => $wp_label,
					'intent' => $wp_intent,
				),
			)
		);
	}
}
