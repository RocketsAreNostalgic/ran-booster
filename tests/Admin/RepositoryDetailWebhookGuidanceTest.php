<?php
/**
 * Non-managed webhook guidance, releases-only cleanup, last_verified_at derivation, and null-row fallback tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Webhook\WebhookStateStore;

final class RepositoryDetailWebhookGuidanceTest extends TestCase {
	public function test_non_managed_manual_inline_releases_cleanup_last_verified_derivation_and_null_row_fallback(): void {
		$manual        = '<div data-ran-booster-manual-setup-content><p>Manual steps</p></div>';
		$active_secret = array(
			'id'                 => 'wh_manual_1',
			'label'              => 'Manual org hook',
			'scope'              => 'owner',
			'scope_label'        => 'Owner',
			'target'             => 'owner',
			'can_edit'           => true,
			'file_mods_disabled' => false,
			'config_managed'     => false,
			'edit_url'           => 'https://example.test/edit-manual-secret',
		);
		$ready         = $this->render_detail(
			array(
				'repository'            => 'owner/m',
				'source_key'            => 'branch',
				'has_branch_consumer'   => true,
				'local_secret_coverage' => 'repository',
			),
			'Forge',
			true,
			'',
			array(
				'manual_setup_html'     => $manual,
				'active_webhook_secret' => $active_secret,
			)
		);
		self::assertStringContainsString( 'data-ran-booster-manual-setup-inline', $ready );
		self::assertStringContainsString( 'ran-booster-repository-webhook-management__secret-cue">Active secret</span>', $ready );
		self::assertStringContainsString( 'ran-booster-repository-webhook-management__secret-name">Manual org hook</span>', $ready );
		self::assertStringContainsString( 'is-minimal is-compact ran-booster-open-credential-modal ran-booster-repository-webhook-management__secret-action" data-modal="webhook" data-id="wh_manual_1"', $ready );
		self::assertStringNotContainsString( '<strong>Manual org hook</strong>', $ready );

		$blocked = $this->render_detail(
			array(
				'repository'            => 'owner/m',
				'source_key'            => 'branch',
				'has_branch_consumer'   => true,
				'local_secret_coverage' => 'repository',
			),
			'Forge',
			false,
			'Needs <a href="https://example.test/wp-admin/options-general.php">HTTPS</a>.',
			array(
				'manual_setup_html'     => $manual,
				'active_webhook_secret' => $active_secret,
			)
		);
		self::assertStringContainsString( 'id="ran-booster-repository-webhook-site-notice"', $blocked );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-inline', $blocked );
		self::assertStringContainsString( 'ran-booster-repository-webhook-management__secret-cue">Active secret</span>', $blocked );
		self::assertStringContainsString( 'ran-booster-repository-webhook-management__secret-name">Manual org hook</span>', $blocked );
		self::assertStringContainsString( 'data-modal="webhook" data-id="wh_manual_1"', $blocked );

		$release_pkg = $this->pkg( 'acme/r.php', 'Rel', 'release_asset', 'manual' );
		$unused      = $this->render_detail(
			array(
				'repository'            => 'acme/rel',
				'source_key'            => 'release_asset',
				'has_branch_consumer'   => false,
				'local_secret_coverage' => 'none',
				'package_summaries'     => array( $release_pkg ),
			),
			'Forge',
			false,
			'Blocked.'
		);
		self::assertStringContainsString( '>Not in use</span>', $unused );
		self::assertStringNotContainsString( 'id="ran-booster-repository-webhook-site-notice"', $unused );
		self::assertStringNotContainsString( '>Remove</button>', $unused );

		foreach ( array(
			'secret'   => array(
				'local_secret_coverage' => 'repository',
				'details'               => array(),
			),
			'verified' => array(
				'local_secret_coverage' => 'none',
				'details'               => array(
					array(
						'key'      => 'core:webhook-last-verified',
						'label'    => 'Last verified',
						'value'    => '2026-08-20T01:02:03Z',
						'datetime' => '2026-08-20T01:02:03Z',
					),
				),
			),
		) as $case => $extra ) {
			foreach ( array( true, false ) as $is_ready ) {
				$cleanup = $this->render_detail(
					array(
						'repository'          => 'acme/rel',
						'source_key'          => 'release_asset',
						'has_branch_consumer' => false,
						'package_summaries'   => array( $release_pkg ),
					) + $extra,
					'Forge',
					$is_ready,
					$is_ready ? '' : 'Site blocked.',
					array( 'webhooks_url' => 'https://forge.example/hooks' )
				);
				self::assertStringContainsString( 'data-ran-booster-repository-webhook-cleanup-notice', $cleanup, $case );
				self::assertStringContainsString( 'href="https://forge.example/hooks" target="_blank" rel="noopener noreferrer"', $cleanup, $case );
				$expected_ref = $is_ready ? 'repository-webhook-management-disabled-reason-remove' : 'ran-booster-repository-webhook-site-notice';
				self::assertStringContainsString( $expected_ref, $cleanup, $case );
			}
		}

		// Sidebar derives verification from last_verified_at rather than stale verified_push_at.
		$stored = array();
		$exists = false;
		$store  = new WebhookStateStore(
			static function ( string $o, mixed $e, mixed $r, bool $a ) use ( &$stored, &$exists ): bool {
				unset( $o, $e, $a );
				$stored = is_array( $r ) ? $r : array();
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
		$model  = new WebhookDisplayModel(
			new WebhookReadiness(
				$this->createStub( PluginRepository::class ),
				$this->createStub( ThemeRepository::class ),
				$this->createStub( SecretsFile::class ),
				$this->createStub( Database::class )
			),
			$store
		);
		$store->record_verified( 'gh', '101', '2026-08-20T01:02:03Z', 'wh_' . str_repeat( 'a', 24 ) );
		$store->record_upsert( 'gh', '101', 'wh_' . str_repeat( 'b', 24 ), 1 );
		$rec  = $store->find( 'gh', '101' );
		$base = array(
			'repository'              => 'owner/auto',
			'source_key'              => 'branch',
			'local_secret_coverage'   => 'repository',
			'verified_push_available' => true,
			'verified_push_at'        => '2026-08-20T01:02:03Z',
			'package_summaries'       => array( $this->pkg( 'owner/auto.php', 'Auto', 'branch', 'automatic' ) ),
		);

		$after_upsert = $this->render_detail( $base + array( 'details' => $model->history_details( is_array( $rec ) ? $rec['last_verified_at'] : null ) ) );
		self::assertMatchesRegularExpression( '/<p class="ran-booster-package-summary__value">\s*Never\s*<\/p>/', $after_upsert );
		self::assertStringNotContainsString( '<time datetime="2026-08-20T01:02:03Z">', $after_upsert );

		$store->record_verified( 'gh', '101', '2026-09-01T09:10:11Z', 'wh_' . str_repeat( 'b', 24 ) );
		$reverified = $store->find( 'gh', '101' );
		$after_ping = $this->render_detail( $base + array( 'details' => $model->history_details( is_array( $reverified ) ? $reverified['last_verified_at'] : null ) ) );
		self::assertStringContainsString( '<time datetime="2026-09-01T09:10:11Z">2026-09-01T09:10:11Z</time>', $after_ping );

		$selected_repository_row = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/repository-detail.php';
		$unavail = (string) ob_get_clean();
		self::assertStringNotContainsString( '<header', $unavail );
		self::assertStringContainsString( 'That managed repository is no longer available.', $unavail );
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $context
	 */
	private function render_detail( array $row, string $provider = 'GitHub', bool $ready = true, string $msg = '', array $context = array() ): string {
		ob_start();
		( new RepositoryDetailRenderer() )->render( $row, $provider, 'https://example.test/activity', $ready, $msg, null, $context );
		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private function pkg( string $id, string $name, string $source, string $policy ): array {
		return array_combine(
			array( 'type', 'identifier', 'display_name', 'settings_url', 'source', 'source_revision', 'branch', 'subdirectory', 'deployment_policy', 'wordpress_state' ),
			array(
				'plugin',
				$id,
				$name,
				'https://example.test/plugins?package=' . rawurlencode( $id ),
				$source,
				1,
				'branch' === $source ? 'main' : '',
				'',
				$policy,
				array(
					'active' => true,
					'label'  => 'Active',
					'intent' => 'stable',
				),
			)
		);
	}
}
