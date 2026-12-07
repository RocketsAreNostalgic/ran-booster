<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\WebhookManagement\WebhookReadiness;

require_once __DIR__ . '/AdminViewWordPressFunctions.php';

final class ProviderConnectionsReadinessTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle hook.
	protected function setUp(): void {
		$GLOBALS['ran_booster_admin_view_filters']         = array();
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$GLOBALS['ran_booster_test_capabilities']          = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
		$GLOBALS['ran_booster_admin_view_actions']         = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle hook.
	protected function tearDown(): void {
		$GLOBALS['ran_booster_admin_view_filters']         = array();
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$GLOBALS['ran_booster_test_capabilities']          = array();
	}

	public function test_repositories_list_links_packages_bounded_and_respects_capabilities(): void {
		$make_summary = static fn ( int $n, string $type = 'plugin' ): array => array(
			'type'              => $type,
			'identifier'        => 'pkg-' . $n . ( 'plugin' === $type ? '/pkg.php' : '' ),
			'display_name'      => 'Package ' . $n,
			'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-' . $type . 's&package=pkg-' . $n,
			'source'            => 'branch',
			'source_revision'   => 1,
			'branch'            => 'main',
			'subdirectory'      => '',
			'deployment_policy' => 'manual',
		);

		$renderer = new RepositoryTableRenderer();

		// 1 package: rendered as link.
		ob_start();
		$renderer->render(
			'heading',
			array(
				array(
					'key'                => 'repo-1',
					'repository'         => 'owner/one',
					'detail_url'         => 'https://example.test/repo-1',
					'package_references' => array( 'pkg-1/pkg.php' ),
					'package_summaries'  => array( $make_summary( 1 ) ),
				),
			)
		);
		$one_html = (string) ob_get_clean();
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=pkg-1">Package 1</a>', $one_html );
		self::assertStringNotContainsString( 'more package', $one_html );

		// 5 packages: bounded to first 3 + "2 more packages" linking to repository detail.
		ob_start();
		$renderer->render(
			'heading',
			array(
				array(
					'key'                => 'repo-5',
					'repository'         => 'owner/five',
					'detail_url'         => 'https://example.test/repo-5',
					'package_references' => array( 'pkg-1/pkg.php', 'pkg-2/pkg.php', 'pkg-3/pkg.php', 'pkg-4/pkg.php', 'pkg-5/pkg.php' ),
					'package_summaries'  => array(
						$make_summary( 1 ),
						$make_summary( 2 ),
						$make_summary( 3 ),
						$make_summary( 4 ),
						$make_summary( 5 ),
					),
				),
			)
		);
		$five_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Package 1', $five_html );
		self::assertStringContainsString( 'Package 3', $five_html );
		self::assertStringNotContainsString( 'Package 4', $five_html );
		self::assertStringContainsString( '<a href="https://example.test/repo-5">2 more packages</a>', $five_html );

		// Without update_plugins capability: presenter omits settings_url and renderer prints plain text.
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = false;
		$presenter       = ( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor();
		$package_summary = new \ReflectionMethod( $presenter, 'package_summary' );
		$package         = $this->createStub( \RAN\Package::class );
		$package->method( 'get_identifier' )->willReturn( 'pkg-1/pkg.php' );
		$package->method( 'get_display_name' )->willReturn( 'Package 1' );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'get_subdirectory' )->willReturn( '' );
		$package->method( 'get_deployment_policy' )->willReturn( \RAN\Deployment\DeploymentPolicy::MANUAL );
		$denied_summary = $package_summary->invoke( $presenter, $package, \RAN\PackageSource::BRANCH, 'plugin' );
		self::assertIsArray( $denied_summary );
		self::assertSame( '', $denied_summary['settings_url'] ?? null );

		ob_start();
		$renderer->render(
			'heading',
			array(
				array(
					'key'                => 'repo-1',
					'repository'         => 'owner/one',
					'detail_url'         => 'https://example.test/repo-1',
					'package_references' => array( 'pkg-1/pkg.php' ),
					'package_summaries'  => array( $denied_summary ),
				),
			)
		);
		$unlinked_html = (string) ob_get_clean();
		self::assertStringContainsString( '<li>Package 1</li>', $unlinked_html );
		self::assertStringNotContainsString( 'page=ran-booster-plugins', $unlinked_html );
	}

	public function test_automatic_rows_on_unready_site_show_automatic_unavailable_and_drop_red_disabled_status(): void {
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$base_data  = array(
			'provider'                     => $this->provider(),
			'webhook_assistance_readiness' => array(
				'site'         => array(
					'status'       => 'blocked',
					'reason_codes' => array( 'callback_requires_public_https' ),
					'callback_url' => 'http://site.local/wp-json/ran-booster/v1/webhooks/gh',
				),
				'repositories' => array(),
			),
			'provider_repositories'        => array(
				'available'    => true,
				'owners'       => array( 'owner' ),
				'repositories' => array(
					array(
						'target'                        => 'owner/auto-only',
						'repository_id'                 => '101',
						'source'                        => 'branch',
						'package_references'            => array( 'auto/auto.php' ),
						'deployment_policies'           => array(
							'automatic' => 1,
							'manual'    => 0,
							'disabled'  => 0,
						),
						'automatic_count'               => 1,
						'has_automatic_branch_consumer' => true,
					),
					array(
						'target'                        => 'owner/mixed',
						'repository_id'                 => '102',
						'source'                        => 'branch',
						'package_references'            => array( 'auto/auto.php', 'manual/manual.php' ),
						'deployment_policies'           => array(
							'automatic' => 1,
							'manual'    => 1,
							'disabled'  => 0,
						),
						'automatic_count'               => 1,
						'has_automatic_branch_consumer' => true,
					),
					array(
						'target'              => 'owner/manual-only',
						'repository_id'       => '103',
						'source'              => 'branch',
						'package_references'  => array( 'manual/manual.php' ),
						'deployment_policies' => array(
							'automatic' => 0,
							'manual'    => 1,
							'disabled'  => 0,
						),
						'automatic_count'     => 0,
					),
					array(
						'target'              => 'owner/release-only',
						'repository_id'       => '104',
						'source'              => 'release_asset',
						'package_references'  => array( 'rel/rel.php' ),
						'deployment_policies' => array(
							'automatic' => 1,
							'manual'    => 0,
							'disabled'  => 0,
						),
						'automatic_count'     => 1,
					),
				),
			),
		);

		$projected = $normalizer->project_page( $base_data );
		$rows      = array_column( $projected['repository_table_rows'], null, 'repository_id' );

		// All-Automatic Branch row: "Automatic — unavailable", neutral, no red "Push-to-Deploy disabled".
		self::assertSame( 'Automatic — unavailable', $rows['101']['management_label'] );
		self::assertSame( 'neutral', $rows['101']['management_label_tone'] );
		self::assertSame( 'Automatic — unavailable', $rows['101']['policies'][0]['label'] );
		self::assertSame( 'neutral', $rows['101']['policies'][0]['tone'] );
		self::assertNotContains( 'Push-to-Deploy disabled', array_column( $rows['101']['statuses'], 'label' ) );

		// Mixed policies with Automatic: keeps "Mixed policies" and adds muted detail "Automatic unavailable on this site".
		self::assertSame( 'Mixed policies', $rows['102']['management_label'] );
		self::assertSame( 'Automatic unavailable on this site', $rows['102']['policy_detail'] );
		self::assertNotContains( 'Push-to-Deploy disabled', array_column( $rows['102']['statuses'], 'label' ) );

		// Manual and Releases rows unchanged, with no red "Push-to-Deploy disabled".
		self::assertSame( 'Manual', $rows['103']['management_label'] );
		self::assertSame( '', $rows['103']['policy_detail'] );
		self::assertNotContains( 'Push-to-Deploy disabled', array_column( $rows['103']['statuses'], 'label' ) );
		self::assertSame( 'Releases', $rows['104']['management_label'] );
		self::assertSame( '', $rows['104']['policy_detail'] );
	}

	public function test_credentials_table_used_by_covers_empty_one_three_and_more_than_three_packages_with_capabilities(): void {
		$make_pkg = static fn ( int $n ): array => array(
			'type'       => 'plugin',
			'identifier' => 'pkg-' . $n . '/pkg.php',
			'installed'  => true,
			'edit_url'   => 'admin.php?page=ran-booster-plugins&package=pkg-' . $n . '%2Fpkg.php',
		);

		$html = $this->render_provider_view(
			array(
				'provider_view'       => 'credentials',
				'credential_profiles' => array(
					array(
						'id'            => 'cred_zero',
						'label'         => 'Zero',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 0,
							'packages'  => array(),
						),
					),
					array(
						'id'            => 'cred_one',
						'label'         => 'One',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $make_pkg( 1 ) ),
						),
					),
					array(
						'id'            => 'cred_three',
						'label'         => 'Three',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 3,
							'packages'  => array( $make_pkg( 1 ), $make_pkg( 2 ), $make_pkg( 3 ) ),
						),
					),
					array(
						'id'            => 'cred_five',
						'label'         => 'Five',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 5,
							'packages'  => array( $make_pkg( 1 ), $make_pkg( 2 ), $make_pkg( 3 ), $make_pkg( 4 ), $make_pkg( 5 ) ),
						),
					),
				),
			)
		);

		self::assertStringContainsString( '>0 packages</td>', $html );
		self::assertStringContainsString( '1 package', $html );
		self::assertStringContainsString( '3 packages', $html );
		self::assertStringContainsString( '5 packages', $html );
		self::assertStringContainsString( '>Show all 5</button>', $html );
		self::assertStringNotContainsString( 'Show all 3', $html );
		self::assertStringContainsString( 'id="ran-booster-credential-usage-all-cred_five"', $html );
		self::assertStringContainsString( 'Packages using Five (5)', $html );
		self::assertStringContainsString( 'pkg-5/pkg.php', $html );

		// Without update_plugins capability, presenter omits edit_url and Used by renders plain text without "(not installed)".
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = false;
		$presenter  = ( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor();
		$usage_link = new \ReflectionMethod( $presenter, 'package_usage_link' );
		$denied_pkg = $usage_link->invoke(
			$presenter,
			array(
				'type'       => 'plugin',
				'identifier' => 'pkg-1/pkg.php',
				'installed'  => true,
			)
		);
		self::assertIsArray( $denied_pkg );
		self::assertArrayHasKey( 'edit_url', $denied_pkg );
		self::assertNull( $denied_pkg['edit_url'] );

		$no_cap_html = $this->render_provider_view(
			array(
				'provider_view'       => 'credentials',
				'credential_profiles' => array(
					array(
						'id'            => 'cred_one',
						'label'         => 'One',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $denied_pkg ),
						),
					),
				),
			)
		);
		self::assertStringContainsString( '<span>Plugin: pkg-1/pkg.php</span>', $no_cap_html );
		self::assertStringNotContainsString( '(not installed)', $no_cap_html );
		self::assertStringNotContainsString( 'href="admin.php?page=ran-booster-plugins&amp;package=pkg-1', $no_cap_html );
	}

	public function test_repository_access_summary_replaces_ready_rollup_with_expiry_alerts_and_affected_packages(): void {
		$pkg = array(
			'type'       => 'plugin',
			'identifier' => 'affected/plugin.php',
			'installed'  => true,
			'edit_url'   => 'admin.php?page=ran-booster-plugins&package=affected%2Fplugin.php',
		);

		// Healthy credential: no "Ready" roll-up, shows "No expiry alerts".
		$healthy = $this->render_provider_view(
			array(
				'provider_view'       => 'overview',
				'credential_profiles' => array(
					array(
						'id'            => 'healthy',
						'label'         => 'Healthy token',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Expires 2027-06-01',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $pkg ),
						),
					),
				),
			)
		);
		self::assertStringContainsString( 'No expiry alerts', $healthy );
		self::assertStringContainsString( 'No saved credentials are expired or expiring within 30 days.', $healthy );
		self::assertStringNotContainsString( '>Ready</span>', $healthy );

		// Expiring within 30 days: shows count and affected package link.
		$expiring = $this->render_provider_view(
			array(
				'provider_view'       => 'overview',
				'credential_profiles' => array(
					array(
						'id'            => 'soon',
						'label'         => 'Soon token',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'warning',
							'badge_label' => 'Expires in 14 days',
							'badge_tone'  => 'warning',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $pkg ),
						),
					),
				),
			)
		);
		self::assertStringContainsString( '1 credential expiring within 30 days', $expiring );
		self::assertStringContainsString( 'Expiring soon', $expiring );
		self::assertStringContainsString( '1 managed package affected.', $expiring );
		self::assertStringContainsString( 'affected/plugin.php', $expiring );

		// Expired + expiring together.
		$both = $this->render_provider_view(
			array(
				'provider_view'       => 'overview',
				'credential_profiles' => array(
					array(
						'id'            => 'expired',
						'label'         => 'Old token',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'expired',
							'badge_label' => 'Expired 2026-11-01',
							'badge_tone'  => 'error',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 1,
							'packages'  => array( $pkg ),
						),
					),
					array(
						'id'            => 'soon',
						'label'         => 'Soon token',
						'kind'          => 'token',
						'configured'    => true,
						'source'        => 'file',
						'editable'      => true,
						'expiry_status' => array(
							'stage'       => 'urgent',
							'badge_label' => 'Expires in 3 days',
							'badge_tone'  => 'error',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 0,
							'packages'  => array(),
						),
					),
				),
			)
		);
		self::assertStringContainsString( '1 expired, 1 expiring within 30 days', $both );
		self::assertStringContainsString( '>Expired</span>', $both );
	}

	public function test_push_to_deploy_readiness_disclosure_rollup_order_badge_open_state_and_wording(): void {
		// 1. Blocked by webhook receiver first -> open, "Not ready", names receiver blocker.
		$receiver_blocked = WebhookReadiness::push_readiness_summary( true, false, array( 'callback_requires_public_https' ), false, 0, false, 2, 0 );
		self::assertSame( 'This site needs a public HTTPS address', $receiver_blocked['summary'] );
		self::assertSame( 'Not ready', $receiver_blocked['badge'] );
		self::assertTrue( $receiver_blocked['open'] );

		// 2. Receiver passes, no webhook secret -> open, "Not ready", "No webhook secret yet".
		$no_secret = WebhookReadiness::push_readiness_summary( true, true, array(), false, 0, false, 2, 0 );
		self::assertSame( 'No webhook secret yet', $no_secret['summary'] );
		self::assertSame( 'Not ready', $no_secret['badge'] );
		self::assertTrue( $no_secret['open'] );

		// 3. Receiver & secret pass, 1 of 4 Branch repositories verified -> open, "Not ready".
		$partial = WebhookReadiness::push_readiness_summary( true, true, array(), false, 1, false, 4, 1 );
		self::assertSame( '1 of 4 Branch repositories verified', $partial['summary'] );
		self::assertSame( 'Not ready', $partial['badge'] );
		self::assertTrue( $partial['open'] );

		// 4. All counted rows pass -> closed, badge reads "Set up" (NOT "Ready").
		$all_pass = WebhookReadiness::push_readiness_summary( true, true, array(), false, 1, false, 2, 2 );
		self::assertSame( '2 of 2 Branch repositories verified', $all_pass['summary'] );
		self::assertSame( 'Set up', $all_pass['badge'] );
		self::assertSame( 'stable', $all_pass['badge_intent'] );
		self::assertFalse( $all_pass['open'] );

		// 5. No Branch repositories -> neutral, closed.
		$no_branch = WebhookReadiness::push_readiness_summary( true, true, array(), false, 0, false, 0, 0 );
		self::assertSame( 'No Branch repositories yet', $no_branch['summary'] );
		self::assertSame( 'none', $no_branch['badge_intent'] );
		self::assertFalse( $no_branch['open'] );

		// Render the Status panel with passing receiver and 1 verified Manual Branch repo (no Automatic packages):
		// Packages set to Automatic is informational only -> still "Set up" and closed!
		$html = $this->render_provider_view(
			array(
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'webhook_profiles'             => array(
					array(
						'id'         => 'wh_0123456789abcdef01234567',
						'label'      => 'Repo secret',
						'scope'      => 'repository',
						'target'     => 'owner/repo',
						'configured' => true,
						'source'     => 'file',
						'editable'   => true,
						'retired'    => false,
						'usage'      => array(
							'available'    => true,
							'total'        => 1,
							'repositories' => array(),
						),
					),
				),
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'ready',
						'reason_codes' => array(),
						'callback_url' => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
					),
					'repositories' => array(
						array(
							'provider_code'         => 'gh',
							'repository_id'         => '101',
							'repository'            => 'owner/repo',
							'local_secret_coverage' => 'repository',
							'last_verified_at'      => '2026-12-04T12:00:00Z',
							'verified'              => true,
						),
					),
				),
				'provider_repositories'        => array(
					'available'    => true,
					'owners'       => array( 'owner' ),
					'repositories' => array(
						array(
							'target'              => 'owner/repo',
							'repository_id'       => '101',
							'source'              => 'branch',
							'package_references'  => array( 'manual/manual.php' ),
							'deployment_policies' => array(
								'automatic' => 0,
								'manual'    => 1,
								'disabled'  => 0,
							),
							'automatic_count'     => 0,
						),
					),
				),
			)
		);
		self::assertStringContainsString( 'Webhook receiver: this site has a public HTTPS address.', $html );
		self::assertStringContainsString( '1 of 1 Branch repositories verified', $html );
		self::assertStringContainsString( '>Set up</span>', $html );
		self::assertStringNotContainsString( 'ran-booster-push-readiness-disclosure" open>', $html );
		self::assertSame( 1, substr_count( $html, 'View Activity' ) );
		self::assertLessThan( (int) strpos( $html, 'id="ran-booster-webhook-secrets-heading"' ), (int) strpos( $html, 'data-ran-booster-receiver-setup' ) );
		self::assertLessThan( (int) strpos( $html, 'ran-booster-standalone-link-row' ), (int) strpos( $html, 'id="ran-booster-webhook-secrets-heading"' ) );
	}

	public function test_repository_row_enrichment_fallback_shows_exact_warnings_with_logging_link(): void {
		$throw_extension = static function (): array {
			throw new \RuntimeException( 'Extension exploded.' );
		};
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_provider_repository_rows'][]         = $throw_extension;
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_provider_repository_rows'][] = $throw_extension;
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$data       = array(
			'provider'              => $this->provider(),
			'provider_repositories' => array(
				'available'    => true,
				'owners'       => array( 'owner' ),
				'repositories' => array(
					array(
						'target'              => 'owner/repo',
						'repository_id'       => '101',
						'source'              => 'branch',
						'package_references'  => array( 'pkg/pkg.php' ),
						'deployment_policies' => array(
							'automatic' => 0,
							'manual'    => 1,
							'disabled'  => 0,
						),
						'automatic_count'     => 0,
					),
				),
			),
		);
		$projected  = $normalizer->project_page( $data );
		self::assertCount( 1, $projected['repository_enrichment_warnings'] );
		self::assertSame( 'provider_repository_row_enrichment', $projected['repository_enrichment_warnings'][0]['step'] );
		self::assertStringContainsString( 'An extension&#039;s repository details couldn&#039;t be added, so rows show Booster&#039;s own details only. Turn on ', $projected['repository_enrichment_warnings'][0]['message_html'] );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=logging">logging in Troubleshooting</a> to record why.', $projected['repository_enrichment_warnings'][0]['message_html'] );

		// Render repositories panel to verify the warning renders above the rows.
		$html = $this->render_provider_view(
			array(
				'provider_view'         => 'overview',
				'provider_task'         => 'repositories',
				'provider_repositories' => $data['provider_repositories'],
			)
		);
		self::assertStringContainsString( 'data-ran-booster-repository-enrichment-warning="provider_repository_row_enrichment"', $html );
		self::assertLessThan( (int) strpos( $html, 'ran-booster-repository-list' ), (int) strpos( $html, 'data-ran-booster-repository-enrichment-warning' ) );

		// Push-to-Deploy enrichment pass fallback reports exact approved sentence and Troubleshooting -> Logging link.
		$GLOBALS['ran_booster_admin_view_filters']         = array();
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$throwing_state                                    = new \RAN\Admin\WebhookManagement\WebhookStateStore(
			static fn (): bool => true,
			static function (): array {
				throw new \RuntimeException( 'Webhook state read failed.' );
			}
		);
		$readiness               = new WebhookReadiness(
			$this->createStub( \RAN\Storage\PluginRepository::class ),
			$this->createStub( \RAN\Storage\ThemeRepository::class ),
			$this->createStub( \RAN\Secrets\SecretsFile::class ),
			$this->createStub( \RAN\Storage\Database::class ),
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
			$throwing_state
		);
		$broken_webhook_controls = new \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls(
			$readiness,
			$throwing_state,
			$this->createStub( \RAN\Secrets\SecretsFile::class ),
			$this->createStub( \RAN\Admin\Interaction\AdminInteractionFacade::class ),
			new \RAN\RepositoryProvider\ProviderRegistry(),
			dirname( __DIR__, 2 ) . '/',
			'https://example.test/wp-content/plugins/ran-booster/',
			new \RAN\Admin\ManagedPackageWebhookAuthorityResolver(
				$this->createStub( \RAN\Storage\PluginRepository::class ),
				$this->createStub( \RAN\Storage\ThemeRepository::class )
			)
		);
		$webhook_projected       = $normalizer->project_page( $data, $broken_webhook_controls );
		self::assertCount( 1, $webhook_projected['repository_enrichment_warnings'] );
		self::assertSame( 'webhook_repository_row_enrichment', $webhook_projected['repository_enrichment_warnings'][0]['step'] );
		self::assertStringContainsString( 'Push-to-Deploy details couldn&#039;t be loaded, so no repository on this page shows its webhook status. Reload to try again, or turn on ', $webhook_projected['repository_enrichment_warnings'][0]['message_html'] );
		self::assertStringContainsString( 'tab=troubleshooting&amp;panel=logging">logging in Troubleshooting</a> to record why.', $webhook_projected['repository_enrichment_warnings'][0]['message_html'] );
	}

	public function test_push_to_deploy_readiness_lists_automatic_branch_packages_by_name_as_informational(): void {
		$html = $this->render_provider_view(
			array(
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'webhook_profiles'             => array(
					array(
						'id'         => 'wh_0123456789abcdef01234567',
						'label'      => 'Repo secret',
						'scope'      => 'repository',
						'target'     => 'owner/repo',
						'configured' => true,
						'source'     => 'file',
						'editable'   => true,
						'retired'    => false,
						'usage'      => array(
							'available'    => true,
							'total'        => 1,
							'repositories' => array(),
						),
					),
				),
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'ready',
						'reason_codes' => array(),
						'callback_url' => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
					),
					'repositories' => array(
						array(
							'provider_code'         => 'gh',
							'repository_id'         => '101',
							'repository'            => 'owner/repo',
							'local_secret_coverage' => 'repository',
							'last_verified_at'      => '2026-12-04T12:00:00Z',
							'verified'              => true,
						),
					),
				),
				'provider_repositories'        => array(
					'available'    => true,
					'owners'       => array( 'owner' ),
					'repositories' => array(
						array(
							'target'              => 'owner/repo',
							'repository_id'       => '101',
							'source'              => 'branch',
							'package_references'  => array( 'auto/plugin.php' ),
							'package_summaries'   => array(
								array(
									'type'              => 'plugin',
									'identifier'        => 'auto/plugin.php',
									'display_name'      => 'Auto Deploy Plugin',
									'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=auto%2Fplugin.php',
									'source'            => 'branch',
									'source_revision'   => 1,
									'branch'            => 'main',
									'subdirectory'      => '',
									'deployment_policy' => 'automatic',
								),
							),
							'deployment_policies' => array(
								'automatic' => 1,
								'manual'    => 0,
								'disabled'  => 0,
							),
							'automatic_count'     => 1,
						),
					),
				),
			)
		);
		self::assertStringContainsString( '<dt>Packages set to Automatic</dt>', $html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=auto%2Fplugin.php">Auto Deploy Plugin</a>', $html );
	}

	/**
	 * @param array<string, mixed> $overrides
	 */
	private function render_provider_view( array $overrides ): string {
		$presenter = ( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor();
		$data      = array_merge(
			array(
				'provider'                     => $this->provider(),
				'credential_profiles'          => array(),
				'webhook_profiles'             => array(),
				'managed_webhook_repositories' => array(
					'available'    => true,
					'owners'       => array(),
					'repositories' => array(),
				),
				'provider_repositories'        => array(
					'available'    => true,
					'owners'       => array(),
					'repositories' => array(),
				),
				'public_lookup_profile'        => null,
				'secrets_storage_unavailable'  => false,
				'webhook_assistance_readiness' => null,
				'provider_view'                => 'overview',
				'provider_task'                => 'push-to-deploy',
				'provider_list_state'          => array(
					'search'   => '',
					'kind'     => '',
					'scope'    => '',
					'status'   => '',
					'orderby'  => 'name',
					'order'    => 'asc',
					'paged'    => 1,
					'per_page' => 20,
				),
			),
			$overrides
		);

		$projected = array_merge(
			$data,
			( new ProviderRepositoryRowsNormalizer() )->project_page( $data ),
			$presenter->build_profile_list_projection( $data ),
			array(
				'webhook_management'                 => null,
				'status_summary_renderer'            => new AdminStatusSummaryRenderer(),
				'provider_management_table_renderer' => new ProviderManagementTableRenderer(),
				'repository_detail_renderer'         => new RepositoryDetailRenderer(),
				'repository_table_renderer'          => new RepositoryTableRenderer(),
			)
		);

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed view projection to its production template.
		extract( $projected );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';

		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private function provider(): array {
		return array(
			'code'             => 'gh',
			'label'            => 'GitHub',
			'owner_label'      => 'Owner',
			'credential_kinds' => array(
				array(
					'code'               => 'token',
					'label'              => 'Token',
					'short_label'        => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => array(
				array(
					'code'               => 'repository',
					'label'              => 'Repository',
					'requires_target'    => true,
					'target_label'       => 'Repository',
					'target_placeholder' => 'owner/repo',
					'description'        => '',
				),
			),
			'webhook_setup'    => null,
			'capabilities'     => array(
				'browse'            => true,
				'archive'           => true,
				'webhooks'          => true,
				'webhook_lifecycle' => true,
				'package'           => true,
				'credentials'       => true,
			),
		);
	}
}
