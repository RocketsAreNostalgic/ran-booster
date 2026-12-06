<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once __DIR__ . '/WebhookManagement/Display/WebhookDisplayModelWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/RAN/Admin/Component/AdminActionRenderer.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\PublicRepositoryLookupProfileStore;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Admin\WebhookManagement\WebhookStateStore;
use RAN\Booster;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

final class AutomaticBranchNoPushReceivedTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		unset(
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_repository_webhook_management_test_options'],
			$GLOBALS['ran_booster_bulk_active_plugins']
		);
		$_GET  = array();
		$_POST = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_repository_webhook_management_test_options'],
			$GLOBALS['ran_booster_bulk_active_plugins']
		);
		$_GET  = array();
		$_POST = array();
	}

	public function test_shared_derived_state_and_push_to_deploy_url_cover_all_conditions(): void {
		self::assertTrue( PackagePagePresenter::awaiting_first_push( 'branch', 'automatic', true, true, null ) );
		self::assertTrue( PackagePagePresenter::awaiting_first_push( 'branch', 'automatic', true, true, '' ) );
		self::assertFalse( PackagePagePresenter::awaiting_first_push( 'branch', 'automatic', true, true, '2026-11-29 12:00:00' ) );
		self::assertFalse( PackagePagePresenter::awaiting_first_push( 'branch', 'automatic', false, true, null ) );
		self::assertFalse( PackagePagePresenter::awaiting_first_push( 'branch', 'automatic', true, false, null ) );
		self::assertFalse( PackagePagePresenter::awaiting_first_push( 'branch', 'manual', true, true, null ) );
		self::assertFalse( PackagePagePresenter::awaiting_first_push( 'branch', 'disabled', true, true, null ) );
		self::assertFalse( PackagePagePresenter::awaiting_first_push( 'release_asset', 'automatic', true, true, null ) );

		$url = PackagePagePresenter::push_to_deploy_url( 'https://example.test/wp-admin/admin.php', 'gh', 'repo-42', true );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-42&repository_view=branch',
			$url
		);
		self::assertNull( PackagePagePresenter::push_to_deploy_url( 'https://example.test/wp-admin/admin.php', 'gh', '', true ) );
		self::assertNull( PackagePagePresenter::push_to_deploy_url( 'https://example.test/wp-admin/admin.php', 'gh', 'repo-42', false ) );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertNull( PackagePagePresenter::push_to_deploy_url( 'https://example.test/wp-admin/admin.php', 'gh', 'repo-42', true ) );
	}

	public function test_package_list_shows_neutral_linked_no_push_state_only_when_automatic_branch_and_no_signed_push(): void {
		$no_push           = $this->plugin( 'no-push/no-push.php', 'No Push Plugin', 'gh', 'repo-no-push', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );
		$with_push         = $this->plugin( 'with-push/with-push.php', 'With Push Plugin', 'gh', 'repo-with-push', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );
		$manual            = $this->plugin( 'manual/manual.php', 'Manual Plugin', 'gh', 'repo-manual', DeploymentPolicy::MANUAL, PackageSource::BRANCH );
		$disabled          = $this->plugin( 'disabled/disabled.php', 'Disabled Plugin', 'gh', 'repo-disabled', DeploymentPolicy::DISABLED, PackageSource::BRANCH );
		$releases          = $this->plugin( 'releases/releases.php', 'Releases Plugin', 'gh', 'repo-releases', DeploymentPolicy::AUTOMATIC, PackageSource::RELEASE_ASSET );
		$unreachable       = $this->plugin( 'unreachable/unreachable.php', 'Unreachable Plugin', 'bb', 'repo-bb', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );
		$missing_repo_id   = $this->plugin( 'missing-id/missing-id.php', 'Missing Repo ID Plugin', 'gh', '', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );
		$package_providers = array(
			array(
				'code'                => 'gh',
				'label'               => 'GitHub',
				'deploy'              => true,
				'webhooks'            => true,
				'credential_profiles' => array(),
			),
			array(
				'code'                => 'bb',
				'label'               => 'Bitbucket',
				'deploy'              => true,
				'webhooks'            => true,
				'credential_profiles' => array(),
			),
		);
		$presenter         = PackagePagePresenter::plugin();
		$projected         = $presenter->index(
			array( $no_push, $with_push, $manual, $disabled, $releases, $unreachable, $missing_repo_id ),
			$package_providers,
			array(
				'search'    => '',
				'provider'  => '',
				'source'    => '',
				'policy'    => '',
				'attention' => '',
			),
			new DeploymentAdminPresenter(),
			array(
				'gh' => array(
					'receiver_ready' => true,
					'available'      => true,
					'deliveries'     => array(
						'repo-with-push' => '2026-11-29 10:00:00',
					),
				),
				'bb' => array(
					'receiver_ready' => false,
					'available'      => true,
					'deliveries'     => array(),
				),
			)
		);

		self::assertSame(
			array( 'no-push/no-push.php', 'missing-id/missing-id.php' ),
			$projected['package_awaiting_first_push']
		);

		$html = $this->render_package_index( $projected );

		self::assertSame( 2, substr_count( $html, 'No push received yet' ) );
		self::assertStringContainsString(
			'<a class="ran-booster-package-row__push-state" href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories&amp;repository=repo-no-push&amp;repository_view=branch">No push received yet</a>',
			$html
		);
		self::assertStringContainsString(
			'<span class="ran-booster-package-row__push-state">No push received yet</span>',
			$html
		);
		self::assertStringNotContainsString( 'ExternalLinkMarker', $html );
		self::assertStringNotContainsString( 'target="_blank"', $html );
		// Every Branch row (including the two "No push received yet" rows) renders neutrally without warning/error badges.
		preg_match_all( '/<tr\b[^>]*data-package-source="branch"[^>]*>.*?<\/tr>/s', $html, $branch_rows );
		self::assertCount( 6, $branch_rows[0] );
		foreach ( $branch_rows[0] as $branch_row_html ) {
			self::assertStringNotContainsString( 'is-medium-intent', $branch_row_html );
			self::assertStringNotContainsString( 'is-high-intent', $branch_row_html );
		}
		self::assertStringNotContainsString( 'is-high-intent', $html );

		// Without manage_options capability, the hint renders neutrally without a link.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$unlinked_html                            = $this->render_package_index( $projected );
		self::assertSame( 2, substr_count( $unlinked_html, '<span class="ran-booster-package-row__push-state">No push received yet</span>' ) );
		self::assertStringNotContainsString( 'panel=repositories', $unlinked_html );
	}

	public function test_package_edit_and_branch_readiness_reflect_verified_push_evidence_neutrally(): void {
		$package_view = PackagePagePresenter::plugin();
		$providers    = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
					'available'                  => true,
					'browse'                     => true,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'credential_profiles'        => array(),
					'public_lookup'              => null,
				),
			),
		);
		$base_ready   = array(
			'provider_code'           => 'gh',
			'retained'                => false,
			'site'                    => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://site.example/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repository'              => array(
				'repository_id'         => 'repo-42',
				'repository'            => 'owner/example',
				'status'                => 'ready',
				'reason_codes'          => array(),
				'local_secret_coverage' => 'repository',
			),
			'webhook_settings_url'    => 'https://github.com/owner/example/settings/hooks',
			'verified_push_available' => true,
			'verified_push_at'        => null,
		);

		// 1. Automatic + Branch + reachable + no push on record (also covers pruned/empty history).
		$automatic = $this->plugin( 'example/example.php', 'Example Plugin', 'gh', 'repo-42', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );
		$no_push   = $this->render_package_edit( $package_view, $automatic, $providers, $base_ready );
		self::assertStringContainsString(
			'<p class="ran-booster-package-summary__meta ran-booster-package-summary__push-state">',
			$no_push
		);
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories&amp;repository=repo-42&amp;repository_view=branch">No push received yet</a>',
			$no_push
		);
		self::assertMatchesRegularExpression(
			'/<li class="ran-booster-readiness-item is-neutral">\s*<svg class="ran-booster-status-icon is-not-applicable"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Webhook health<\/strong>\s*<span>\s*Local webhook requirements are ready\. <a href="https:\/\/example\.test\/wp-admin\/admin\.php\?page=ran-booster&amp;tab=gh&amp;panel=repositories&amp;repository=repo-42&amp;repository_view=branch">No push received yet<\/a>\./s',
			$no_push
		);
		self::assertStringNotContainsString( 'Needs attention', $no_push );
		self::assertStringNotContainsString( 'is-high-intent', $no_push );
		self::assertStringNotContainsString( 'is-medium-intent', $no_push );

		// 2. Signed push delivery on record (works for hand-made webhooks too) clears the hint.
		$delivered_readiness                     = $base_ready;
		$delivered_readiness['verified_push_at'] = '2026-11-29 14:30:00';
		$delivered                               = $this->render_package_edit( $package_view, $automatic, $providers, $delivered_readiness );
		self::assertStringNotContainsString( 'No push received yet', $delivered );
		self::assertMatchesRegularExpression(
			'/<li class="ran-booster-readiness-item is-ok">\s*<svg class="ran-booster-status-icon is-success"[^>]*aria-hidden="true"[^>]*>(?:<path[^>]*><\/path>)+<\/svg>\s*<strong>Webhook health<\/strong>\s*<span>\s*Signed delivery received; last push recorded on 2026-11-29 14:30:00 UTC\./s',
			$delivered
		);

		// 3. Unreachable site never shows "No push received yet".
		$unreachable_readiness                   = $base_ready;
		$unreachable_readiness['site']['status'] = 'blocked';
		$unreachable                             = $this->render_package_edit( $package_view, $automatic, $providers, $unreachable_readiness );
		self::assertStringNotContainsString( 'No push received yet', $unreachable );

		// 4. Manual / Disabled Branch packages and Releases packages never show "No push received yet".
		foreach ( array(
			$this->plugin( 'example/example.php', 'Example Plugin', 'gh', 'repo-42', DeploymentPolicy::MANUAL, PackageSource::BRANCH ),
			$this->plugin( 'example/example.php', 'Example Plugin', 'gh', 'repo-42', DeploymentPolicy::DISABLED, PackageSource::BRANCH ),
			$this->plugin( 'example/example.php', 'Example Plugin', 'gh', 'repo-42', DeploymentPolicy::AUTOMATIC, PackageSource::RELEASE_ASSET ),
		) as $other_package ) {
			$other_html = $this->render_package_edit( $package_view, $other_package, $providers, $base_ready );
			self::assertStringNotContainsString( 'No push received yet', $other_html );
		}

		// 5. Missing manage_options capability renders neutral unlinked "No push received yet".
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$no_cap_html                              = $this->render_package_edit( $package_view, $automatic, $providers, $base_ready );
		self::assertStringContainsString( 'No push received yet', $no_cap_html );
		self::assertStringNotContainsString( '>No push received yet</a>', $no_cap_html );
	}

	public function test_repository_page_projects_and_renders_neutral_no_push_beside_automatic_branch_packages(): void {
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$data       = array(
			'provider'                     => array(
				'code'         => 'gh',
				'label'        => 'GitHub',
				'owner_label'  => 'Owner',
				'capabilities' => array( 'webhooks' => true ),
			),
			'provider_repositories'        => array(
				'available'    => true,
				'repositories' => array(
					array(
						'target'                        => 'owner/example',
						'repository_id'                 => 'repo-42',
						'source'                        => 'mixed',
						'package_references'            => array( 'auto-branch/plugin.php', 'manual-branch/plugin.php', 'auto-release/plugin.php' ),
						'branch_package_references'     => array( 'auto-branch/plugin.php', 'manual-branch/plugin.php' ),
						'has_automatic_branch_consumer' => true,
						'deployment_policies'           => array(
							'automatic' => 2,
							'manual'    => 1,
							'disabled'  => 0,
						),
						'package_summaries'             => array(
							array(
								'type'              => 'plugin',
								'identifier'        => 'auto-branch/plugin.php',
								'display_name'      => 'Auto Branch Plugin',
								'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=auto-branch%2Fplugin.php',
								'source'            => 'branch',
								'source_revision'   => 1,
								'branch'            => 'main',
								'subdirectory'      => '',
								'deployment_policy' => 'automatic',
							),
							array(
								'type'              => 'plugin',
								'identifier'        => 'manual-branch/plugin.php',
								'display_name'      => 'Manual Branch Plugin',
								'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=manual-branch%2Fplugin.php',
								'source'            => 'branch',
								'source_revision'   => 1,
								'branch'            => 'main',
								'subdirectory'      => '',
								'deployment_policy' => 'manual',
							),
							array(
								'type'              => 'plugin',
								'identifier'        => 'auto-release/plugin.php',
								'display_name'      => 'Auto Release Plugin',
								'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=auto-release%2Fplugin.php',
								'source'            => 'release_asset',
								'source_revision'   => 2,
								'branch'            => '',
								'subdirectory'      => '',
								'deployment_policy' => 'automatic',
							),
						),
					),
				),
			),
			'webhook_assistance_readiness' => array(
				'site'         => array(
					'status'       => 'ready',
					'reason_codes' => array(),
					'callback_url' => 'https://site.example/wp-json/ran-booster/v1/webhooks/gh',
				),
				'repositories' => array(
					array(
						'provider_code'         => 'gh',
						'repository_id'         => 'repo-42',
						'repository'            => 'owner/example',
						'eligible'              => true,
						'reason_codes'          => array(),
						'local_secret_coverage' => 'repository',
					),
				),
			),
			'requested_repository_id'      => 'repo-42',
			'verified_repository_pushes'   => array(),
		);

		$projected = $normalizer->project_page( $data );
		$row       = $projected['selected_repository_row'];
		self::assertIsArray( $row );
		self::assertTrue( $row['verified_push_available'] );
		self::assertNull( $row['verified_push_at'] );
		self::assertArrayNotHasKey( 'awaiting_first_push', $row );

		$branch_url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-42&repository_view=branch';
		$html       = $this->render_repository_detail( $row, true, $branch_url );

		self::assertSame( 1, substr_count( $html, 'No push received yet' ) );
		self::assertMatchesRegularExpression(
			'#<td data-label="Updates">\s*<div>Automatic<br><span class="description">\s*<a href="https://example\.test/wp-admin/admin\.php\?page=ran-booster&amp;tab=gh&amp;panel=repositories&amp;repository=repo-42&amp;repository_view=branch">No push received yet</a>\s*</span></div>\s*</td>#',
			$html
		);
		self::assertStringNotContainsString( 'No push received yet</a></span></div></td><td>', $html );

		// Unreachable site suppresses "No push received yet".
		self::assertStringNotContainsString( 'No push received yet', $this->render_repository_detail( $row, false, $branch_url ) );

		// Signed push delivery on record clears "No push received yet".
		$data['verified_repository_pushes'] = array( 'repo-42' => '2026-11-29 14:30:00' );
		$delivered                          = $normalizer->project_page( $data )['selected_repository_row'];
		self::assertIsArray( $delivered );
		self::assertSame( '2026-11-29 14:30:00', $delivered['verified_push_at'] );
		self::assertStringNotContainsString( 'No push received yet', $this->render_repository_detail( $delivered, true, $branch_url ) );

		// Without manage_options capability, the hint stays plain neutral text.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$unlinked                                 = $this->render_repository_detail( $row, true, $branch_url );
		self::assertMatchesRegularExpression( '#<span class="description">\s*No push received yet\s*</span>#', $unlinked );
		self::assertStringNotContainsString( '>No push received yet</a>', $unlinked );
	}

	public function test_dashboard_uses_signed_push_deliveries_only_and_ignores_ping_only_webhook_state_store(): void {
		// Use numeric GitHub repository IDs to prove deduplication preserves string IDs for strict-mode queries.
		// Seed a ping-only verification timestamp in WebhookStateStore: pings MUST NOT clear "No push received yet".
		$GLOBALS['ran_booster_repository_webhook_management_test_options'][ WebhookStateStore::OPTION_NAME ] = array(
			'gh:565105478' => array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => '2026-11-29T12:00:00Z',
				'last_verified_secret_id' => 'wh_0123456789abcdef01234567',
				'created_secret_id'       => 'wh_0123456789abcdef01234567',
				'created_secret_revision' => 1,
			),
		);

		$ping_only_plugin = $this->plugin( 'ping-only/plugin.php', 'Ping Only Plugin', 'gh', '565105478', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );
		$handmade_plugin  = $this->plugin( 'handmade/plugin.php', 'Handmade Webhook Plugin', 'gh', '565105479', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );

		$attempt_db = new class() implements \RAN\Storage\SqlReadConnection {
			/** @var list<object> */
			public array $rows = array();

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );

				return $query;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );

				return $this->rows;
			}
		};
		// Only the hand-made webhook repository has a verified signed push; the ping-only repository has none.
		$attempt_db->rows = array(
			(object) array(
				'provider_repository_id' => '565105479',
				'received_at'            => '2026-11-29 13:45:00',
			),
		);

		$dashboard = $this->build_dashboard( array( $ping_only_plugin, $handmade_plugin ), $attempt_db );

		// 1. Package list: ping-only repository still awaits first push; hand-made webhook with signed push clears it.
		$_GET       = array();
		$index_data = $dashboard->get_plugins()['data'];
		self::assertSame( array( 'ping-only/plugin.php' ), $index_data['package_awaiting_first_push'] );

		// 2. Package edit (ping-only): verified_push_at is null despite WebhookStateStore::$last_verified_at.
		$_GET      = array( 'package' => 'ping-only/plugin.php' );
		$edit_ping = $dashboard->get_plugins()['data']['package_branch_readiness'];
		self::assertIsArray( $edit_ping );
		self::assertTrue( $edit_ping['verified_push_available'] );
		self::assertNull( $edit_ping['verified_push_at'] );

		// 3. Package edit (hand-made webhook with signed push): verified_push_at is populated.
		$_GET          = array( 'package' => 'handmade/plugin.php' );
		$edit_handmade = $dashboard->get_plugins()['data']['package_branch_readiness'];
		self::assertIsArray( $edit_handmade );
		self::assertTrue( $edit_handmade['verified_push_available'] );
		self::assertSame( '2026-11-29 13:45:00', $edit_handmade['verified_push_at'] );

		// 4. Repository page: rendered detail shows "No push received yet" for ping-only repo and clears it for hand-made push.
		$_GET       = array(
			'tab'   => 'gh',
			'panel' => 'repositories',
		);
		$repo_rows  = $dashboard->get_index( 'gh' )['data']['repository_table_rows'];
		$rows_by_id = array_column( $repo_rows, null, 'repository_id' );
		self::assertArrayNotHasKey( 'awaiting_first_push', $rows_by_id['565105478'] );
		self::assertTrue( $rows_by_id['565105478']['verified_push_available'] );
		self::assertNull( $rows_by_id['565105478']['verified_push_at'] );
		self::assertTrue( $rows_by_id['565105479']['verified_push_available'] );
		self::assertSame( '2026-11-29 13:45:00', $rows_by_id['565105479']['verified_push_at'] );

		$ping_html     = $this->render_repository_detail( $rows_by_id['565105478'], true, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=565105478&repository_view=branch' );
		$handmade_html = $this->render_repository_detail( $rows_by_id['565105479'], true, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=565105479&repository_view=branch' );
		self::assertStringContainsString( 'No push received yet', $ping_html );
		self::assertStringNotContainsString( 'No push received yet', $handmade_html );

		// 5. Pruned / empty history: both repositories report awaiting first push (neutral).
		$attempt_db->rows = array();
		$_GET             = array();
		self::assertSame(
			array( 'ping-only/plugin.php', 'handmade/plugin.php' ),
			$dashboard->get_plugins()['data']['package_awaiting_first_push']
		);

		// 6. Provider without webhook support never reports awaiting first push.
		$no_webhook_dashboard = $this->build_dashboard( array( $ping_only_plugin ), $attempt_db, false );
		$_GET                 = array();
		self::assertSame( array(), $no_webhook_dashboard->get_plugins()['data']['package_awaiting_first_push'] );
	}

	public function test_dashboard_fails_closed_when_delivery_history_read_fails(): void {
		$plugin = $this->plugin( 'fail-closed/plugin.php', 'Fail Closed Plugin', 'gh', '565105480', DeploymentPolicy::AUTOMATIC, PackageSource::BRANCH );

		$failing_db = new class() implements \RAN\Storage\SqlReadConnection {
			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );

				return $query;
			}

			public function get_results( string $query ): mixed {
				unset( $query );

				throw new \RuntimeException( 'Database unavailable.' );
			}
		};

		$dashboard = $this->build_dashboard( array( $plugin ), $failing_db );

		$_GET = array();
		self::assertSame( array(), $dashboard->get_plugins()['data']['package_awaiting_first_push'] );

		$_GET           = array( 'package' => 'fail-closed/plugin.php' );
		$edit_readiness = $dashboard->get_plugins()['data']['package_branch_readiness'];
		self::assertIsArray( $edit_readiness );
		self::assertArrayNotHasKey( 'verified_push_available', $edit_readiness );

		$_GET      = array(
			'tab'   => 'gh',
			'panel' => 'repositories',
		);
		$repo_rows = $dashboard->get_index( 'gh' )['data']['repository_table_rows'];
		self::assertNotEmpty( $repo_rows );
		foreach ( $repo_rows as $repo_row ) {
			self::assertFalse( $repo_row['verified_push_available'] );
			self::assertNull( $repo_row['verified_push_at'] );
			self::assertStringNotContainsString(
				'No push received yet',
				$this->render_repository_detail( $repo_row, true, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=565105480&repository_view=branch' )
			);
		}
	}

	private function plugin(
		string $identifier,
		string $name,
		string $provider,
		string $repository_id,
		DeploymentPolicy $policy,
		PackageSource $source
	): Plugin {
		$wp_data     = array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' )
			+ array(
				'Name'    => $name,
				'Network' => false,
			);
		$plugin      = '' === $repository_id
			? ( new class() extends Plugin {
				public function get_provider_repository_id(): ?string {
					return null;
				}
			} )::from_wp_array( $identifier, $wp_data )
			: Plugin::from_wp_array( $identifier, $wp_data );
		$resolved_id = '' === $repository_id ? 'placeholder-id' : $repository_id;
		$plugin->set_repository( new ManagedRepository( $provider, 'owner/' . dirname( $identifier ), $resolved_id, 'main' ) );
		$plugin->set_adoption_token( $provider . ':' . $resolved_id . ':11111111-1111-4111-8111-111111111111' );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_source( $source, 1 );

		return $plugin;
	}

	/** @param array<string, mixed> $projected */
	private function render_package_index( array $projected ): string {
		$packages                    = $projected['packages'];
		$package_providers           = $projected['package_providers'];
		$package_view                = $projected['package_view'];
		$package_activity            = $projected['package_activity'];
		$package_paused              = $projected['package_paused'];
		$package_awaiting_first_push = $projected['package_awaiting_first_push'];
		$package_working_copies      = $projected['package_working_copies'];
		$package_list_total          = $projected['package_list_total'];
		$package_list_state          = $projected['package_list_state'];
		$package_attention_enabled   = $projected['package_attention_enabled'];
		$package_provider_options    = $projected['package_provider_options'];
		$package_extension_rows      = $projected['package_extension_rows'];
		$package_extension_actions   = $projected['package_extension_actions'];

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $providers
	 * @param array<string, mixed> $readiness
	 */
	private function render_package_edit(
		PackagePagePresenter $package_view,
		Plugin $package,
		array $providers,
		array $readiness
	): string {
		$edit                      = $package_view->edit( $package, $providers, $readiness, $package->get_source()->value, true );
		$package_provider_settings = $edit['package_provider_settings'];
		$package_branch_readiness  = $edit['package_branch_readiness'];
		$package_extension_panels  = $edit['package_extension_panels'];
		$package_source            = $edit['package_source'];
		$package_paused            = $edit['package_paused'];
		$package_working_copy      = $edit['package_working_copy'];

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';

		return (string) ob_get_clean();
	}

	/** @param array<string, mixed> $row */
	private function render_repository_detail( array $row, bool $receiver_ready, string $branch_url ): string {
		$urls = array(
			'status'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-42&repository_view=status',
			'branch'   => $branch_url,
			'releases' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-42&repository_view=releases',
		);
		ob_start();
		( new RepositoryDetailRenderer() )->render(
			$row,
			'GitHub',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity',
			$receiver_ready,
			$receiver_ready ? 'Receiver ready.' : 'Receiver unavailable.',
			'status',
			$urls,
			$urls,
			null,
			null
		);

		return (string) ob_get_clean();
	}

	/**
	 * @param list<Plugin> $managed_plugins
	 */
	private function build_dashboard( array $managed_plugins, \RAN\Storage\SqlReadConnection $attempt_db, bool $supports_webhooks = true ): RoutingDashboard {
		$policies   = ShippedSecretPolicyCatalog::create();
		$interfaces = $supports_webhooks
			? array(
				RepositoryProvider::class,
				ProviderCredentialPolicySupplier::class,
				WebhookNormalizer::class,
			)
			: array(
				RepositoryProvider::class,
				ProviderCredentialPolicySupplier::class,
			);
		$provider   = $this->createStubForIntersectionOfInterfaces( $interfaces );
		$provider->method( 'get_metadata' )->willReturn(
			new ProviderMetadata(
				ProviderCode::parse( 'gh' ),
				'GitHub',
				'https://github.com/',
				'Owner',
				new ProviderAdminMetadata( array(), array(), null )
			)
		);
		$provider->method( 'get_credential_policy' )->willReturn( $policies->credential_policy( ProviderCode::parse( 'gh' ) ) );
		if ( $supports_webhooks ) {
			$provider->method( 'get_webhook_policy' )->willReturn( $policies->webhook_policy( ProviderCode::parse( 'gh' ) ) );
		}
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$providers = new ProviderRegistry( array( $provider ) );

		$secrets = new class( $policies ) extends SecretsFile {
			public function __construct( \RAN\RepositoryProvider\ProviderSecretPolicyCatalog $policies ) {
				parent::__construct( '/nonexistent/secrets.php', array(), $policies );
			}

			public function assert_managed_storage_ready(): void {
			}

			/** @return array<string, array<string, mixed>> */
			public function credential_profiles( ProviderCode|string $provider ): array {
				unset( $provider );

				return array();
			}

			/** @return array<string, array<string, mixed>> */
			public function webhook_profiles( ProviderCode|string $provider ): array {
				unset( $provider );

				return array();
			}
		};

		$database = new class() extends Database {
			public function __construct() {
			}

			public function require_ready(): void {
			}
		};

		$plugins = new class( $managed_plugins ) extends PluginRepository {
			/** @param list<Plugin> $items */
			public function __construct( private readonly array $items ) {
			}

			/** @return list<Plugin> */
			public function all_booster_plugins(): array {
				return $this->items;
			}

			/** @return array<string, Plugin> */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture keeps the repository contract.
			public function all_deployment_plugins( ?PackageSource $source = null ): array {
				$keyed = array();
				foreach ( $this->items as $item ) {
					$keyed[ (string) $item->get_identifier() ] = $item;
				}

				return $keyed;
			}

			public function booster_plugin_from_file( $file ): Plugin {
				foreach ( $this->items as $item ) {
					if ( $item->get_identifier() === $file ) {
						return $item;
					}
				}
				throw new \RAN\Storage\PluginNotFound( 'Missing fixture plugin.' );
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}
		};

		$themes = new class() extends ThemeRepository {
			public function __construct() {
			}

			/** @return array{} */
			public function all_booster_themes(): array {
				return array();
			}

			/** @return array{} */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture keeps the repository contract.
			public function all_deployment_themes( ?PackageSource $source = null ): array {
				return array();
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}
		};

		$readiness = new WebhookReadiness(
			$plugins,
			$themes,
			$secrets,
			$database,
			static fn (): bool => true,
			static fn ( string $code ): string => 'https://site.example/wp-json/ran-booster/v1/webhooks/' . rawurlencode( $code )
		);

		$usage_db = new class() {
			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );

				return $query;
			}

			/** @return array{} */
			public function get_results( string $query ): array {
				unset( $query );

				return array();
			}
		};

		$attempts = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			database_lifecycle: $database
		);

		$settings = new ProviderSettingsPresenter(
			$providers,
			$secrets,
			new CredentialUsageReader( $usage_db, 'wp_ran_booster_packages' ),
			new PublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			null,
			$plugins,
			$themes,
			$readiness
		);

		return new RoutingDashboard(
			$database,
			$plugins,
			new Booster(),
			$themes,
			$settings,
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ),
			new AdminTabRegistry( $providers ),
			new ProviderDocumentationPresenter( $providers ),
			null,
			$attempts
		);
	}
}
