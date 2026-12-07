<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';
require_once __DIR__ . '/../../Storage/StorageTestEnvironment.php';
require_once __DIR__ . '/../../Activity/ActivityConnection.php';
require_once __DIR__ . '/../../Activity/ActivityWordPressFunctions.php';

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Admin\ReleaseManagement\SwitchToReleasesCheckStore;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;
use RAN\Uninstall\LocalDataRemover;

final class SwitchToReleasesPanelTest extends TestCase {

	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
	}

	public function test_kept_switch_check_renders_closed_summary_eight_gates_and_zero_provider_calls(): void {
		$checked_at = gmmktime( 14, 30, 0, 12, 2, 2026 );
		self::assertIsInt( $checked_at );
		$kept = SwitchToReleasesCheckStore::normalize_record(
			array(
				'checked_at'      => $checked_at,
				'channel'         => 'stable',
				'release_tag'     => 'v1.4.0',
				'release_version' => '1.4.0',
				'gates'           => self::sample_gates( 7 ),
			)
		);
		self::assertNotNull( $kept );

		$tracking                    = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$tracking->kept_switch_check = $kept;
		$controls                    = ReleaseManagementFixture::controls( $tracking );
		$package                     = new PackageProjection();

		ob_start();
		$controls->render_advanced_source_section( 'edit', 'plugin', 'branch', $package, $package->settings_url() );
		$html = (string) ob_get_clean();

		self::assertSame( array(), $tracking->calls, 'Rendering with kept switch check makes zero provider calls.' );
		self::assertStringContainsString( 'data-ran-booster-switch-releases-has-kept="1"', $html );
		self::assertStringContainsString( '7 of 8 ready · checked <time datetime="2026-12-02T14:30:00Z">2026-12-02</time>', $html );
		self::assertStringContainsString( '>Recheck</button>', $html );
		self::assertStringContainsString( 'Checked release v1.4.0', $html );
		self::assertStringContainsString( 'Checked <time datetime="2026-12-02T14:30:00Z">2026-12-02 14:30</time>', $html );
		self::assertSame( 8, substr_count( $html, 'data-ran-booster-readiness-gate="' ) );
		self::assertStringContainsString( 'class="ran-booster-readiness-item is-pending" data-ran-booster-readiness-gate="site_compatibility"', $html );
		self::assertStringContainsString( 'Checked once version header matches.', $html );
		self::assertStringNotContainsString( 'ran-booster-readiness-warnings', $html, 'Warnings are never shown in Switch to releases.' );
		self::assertStringContainsString( 'data-ran-booster-use-releases-ready="false" aria-disabled="true"', $html );
	}

	public function test_switch_panel_omits_closed_count_before_first_check_and_renders_setup_guide_in_both_placements(): void {
		$github_status = static fn ( string $source ): \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus => new \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus(
			'plugin',
			'example/example.php',
			$source,
			3,
			'101',
			'manual',
			new \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility(
				\RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility::ELIGIBLE,
				'https://github.com/example/example',
				'example'
			),
			new \RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight(
				\RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight::READY,
				'example',
				'1.1.0',
				'https://github.com/example/example/releases/tag/v1.1.0'
			),
			'example',
			'1.0.0',
			'1.1.0',
			false,
			'2026-07-24T20:00:00+00:00',
			'',
			'',
			'stable'
		);

		// Placement 1: Branch Switch to releases Cancel row end slot.
		$branch_tracking = new ReleaseTrackingFacadeDouble( $github_status( 'branch' ) );
		$branch_controls = ReleaseManagementFixture::controls( $branch_tracking );
		$branch_package  = new PackageProjection( 'branch', 'plugin' );
		ob_start();
		$branch_controls->render_advanced_source_section( 'edit', 'plugin', 'branch', $branch_package, $branch_package->settings_url() );
		$branch_html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-switch-releases-has-kept="0"', $branch_html );
		self::assertMatchesRegularExpression( '/id="ran-booster-switch-to-releases-status"[^>]*hidden[^>]*><\/small>/', $branch_html );
		self::assertStringContainsString( '>Check</button>', $branch_html );
		self::assertStringContainsString( 'ran-booster-switch-panel__footer-end', $branch_html );
		self::assertStringContainsString( 'data-ran-booster-release-setup-guide-open="switch_panel"', $branch_html );
		self::assertStringContainsString( 'data-ran-booster-release-setup-guide-source', $branch_html );
		self::assertStringNotContainsString( 'package-release-workflow-yaml', $branch_html );
		self::assertStringNotContainsString( 'Set up automated releases with GitHub Actions', $branch_html );

		// Placement 2: Releases Release readiness footer band end slot.
		$release_tracking = new ReleaseTrackingFacadeDouble( $github_status( 'release_asset' ) );
		$release_controls = ReleaseManagementFixture::controls( $release_tracking );
		$release_package  = new PackageProjection( 'release_asset', 'plugin' );
		ob_start();
		$release_controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $release_package, $release_package->settings_url() );
		$release_html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-readiness-actions-end', $release_html );
		self::assertStringContainsString( 'data-ran-booster-release-setup-guide-open="readiness"', $release_html );
		self::assertStringContainsString( 'data-ran-booster-release-setup-guide-source', $release_html );
		self::assertStringNotContainsString( 'package-release-workflow-yaml', $release_html );
	}

	public function test_changed_repository_state_disables_switch_to_releases_disclosure_and_points_aria_describedby(): void {
		$package = new PackageProjection( 'branch', 'plugin' );
		$status  = ReleaseManagementFixture::status( 'branch', 'plugin' );
		ob_start();
		( new ReleaseManagementDisplay() )->render_settings(
			$package,
			$status,
			$package->settings_url(),
			'stable',
			array(
				'enable'               => 'nonce-enable',
				'preflight_stable'     => 'nonce-pf-stable',
				'preflight_prerelease' => 'nonce-pf-preview',
			),
			repository_state: array(
				'blocked'   => true,
				'notice_id' => 'ran-booster-branch-saved-repository-status',
			),
			switch_releases_open: true
		);
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-disclosure-disabled="true"', $html );
		self::assertStringContainsString( 'data-ran-booster-disclosure-describedby="ran-booster-branch-saved-repository-status"', $html );
		self::assertStringContainsString( '<summary aria-disabled="true" aria-describedby="ran-booster-branch-saved-repository-status">', $html );
		self::assertDoesNotMatchRegularExpression( '/<details\s+id="ran-booster-switch-to-releases"[^>]*\sopen\b/', $html );
		self::assertStringContainsString( 'disabled="disabled" data-ran-booster-repository-changed="1"', $html );
	}

	public function test_ajax_switch_check_enforces_authority_and_returns_kept_record_and_cooldown_state(): void {
		$checked_at = gmmktime( 10, 0, 0, 12, 7, 2026 );
		self::assertIsInt( $checked_at );
		$record = SwitchToReleasesCheckStore::normalize_record(
			array(
				'checked_at'      => $checked_at,
				'channel'         => 'stable',
				'release_tag'     => 'v2.0.0',
				'release_version' => '2.0.0',
				'gates'           => self::sample_gates( 8 ),
			)
		);
		self::assertNotNull( $record );

		$tracking                      = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
		$tracking->switch_check_result = array(
			'successful'      => true,
			'code'            => 'ready',
			'cooldown_active' => false,
			'checked'         => true,
			'checked_at'      => $checked_at,
			'release_tag'     => 'v2.0.0',
			'release_version' => '2.0.0',
			'provider_code'   => 'gh',
		);
		$controls                      = ReleaseManagementFixture::controls( $tracking );
		$nonce                         = 'nonce-for-' . $tracking->nonce_action( 'preflight', 'plugin', 'example/example.php', 3, 'stable' );

		// Bad nonce fails closed without calling facade.
		$denied = $controls->process_switch_check_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'_wpnonce'                 => 'wrong',
			)
		);
		self::assertFalse( $denied['successful'] );
		self::assertSame( array(), $tracking->calls );

		// Valid AJAX request persists kept check and returns all 8 gates, formatted summary, release line, and can_switch=true.
		$response = $controls->process_switch_check_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'_wpnonce'                 => $nonce,
			)
		);
		self::assertTrue( $response['successful'] );
		self::assertSame( '8 of 8 ready · checked 2026-12-07', $response['data']['summary_text'] );
		self::assertSame( 'Checked release v2.0.0', $response['data']['release_line'] );
		self::assertTrue( $response['data']['can_switch'] );
		self::assertFalse( $response['data']['cooldown_active'] );
		self::assertCount( 8, $response['data']['gates'] );
		self::assertSame( array( 'check_switch_readiness', 'save_switch_check' ), array_column( $tracking->calls, 0 ) );

		// Cooldown response replays the kept check with cooldown_active=true and cooldown notice message.
		$tracking->kept_switch_check   = $record;
		$tracking->switch_check_result = array(
			'successful'      => true,
			'code'            => 'cooldown_active',
			'cooldown_active' => true,
		);
		$cooldown                      = $controls->process_switch_check_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'_wpnonce'                 => $nonce,
			)
		);
		self::assertTrue( $cooldown['successful'] );
		self::assertTrue( $cooldown['data']['cooldown_active'] );
		self::assertSame( 'Checked just now. Showing the last check result.', $cooldown['data']['message'] );
	}

	public function test_no_js_switch_check_post_redirects_back_to_branch_with_switch_panel_open(): void {
		$checked_at = gmmktime( 10, 0, 0, 12, 7, 2026 );
		self::assertIsInt( $checked_at );
		$record = SwitchToReleasesCheckStore::normalize_record(
			array(
				'checked_at'      => $checked_at,
				'channel'         => 'stable',
				'release_tag'     => 'v2.0.0',
				'release_version' => '2.0.0',
				'gates'           => self::sample_gates( 8 ),
			)
		);
		self::assertNotNull( $record );

		$tracking                      = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
		$tracking->kept_switch_check   = $record;
		$tracking->switch_check_result = array(
			'successful'      => true,
			'code'            => 'cooldown_active',
			'cooldown_active' => true,
		);
		$controls                      = ReleaseManagementFixture::controls( $tracking );
		$nonce                         = 'nonce-for-' . $tracking->nonce_action( 'preflight', 'plugin', 'example/example.php', 3, 'stable' );

		$redirect_url = $controls->process_switch_check_post_request(
			array(
				'expected_type'            => 'plugin',
				'expected_identifier'      => 'example/example.php',
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'_wpnonce'                 => $nonce,
			)
		);

		self::assertStringContainsString( 'source_view=branch', $redirect_url );
		self::assertStringContainsString( 'ran_booster_switch_releases_open=1', $redirect_url );
		self::assertStringContainsString( 'ran_booster_release_result=switch_check_recent', $redirect_url );
		self::assertStringEndsWith( '#ran-booster-switch-to-releases', $redirect_url );
	}

	public function test_package_list_rows_show_no_release_readiness_for_branch_packages(): void {
		$display  = new ReleaseManagementDisplay();
		$package  = new PackageProjection( 'branch', 'plugin' );
		$status   = ReleaseManagementFixture::status( 'branch', 'plugin' );
		$rows     = array(
			$package->identifier() => array(
				'status' => 'Branch up to date',
			),
		);
		$filtered = $display->present_management( $rows, 'plugin', array( $package ), array( $package->identifier() => $status ) );

		self::assertSame( $rows, $filtered, 'Branch package list rows must not carry release readiness.' );
	}

	public function test_uninstall_local_data_remover_lists_switch_to_releases_check_option(): void {
		$reflection = new \ReflectionClass( LocalDataRemover::class );
		$options    = $reflection->getConstant( 'OPTION_NAMES' );
		self::assertIsArray( $options );
		self::assertContains( SwitchToReleasesCheckStore::OPTION_NAME, $options );
	}

	/** @return list<array{key:string,label:string,state:'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral',passed:bool,message:string,fix_url:?string,fix_label:?string}> */
	private static function sample_gates( int $passed ): array {
		$gates = array();
		foreach ( SwitchToReleasesCheckStore::GATE_KEYS as $index => $key ) {
			$ok      = $index < $passed;
			$gates[] = array(
				'key'       => $key,
				'label'     => ucfirst( str_replace( '_', ' ', $key ) ),
				'state'     => $ok ? 'is-ok' : 'is-pending',
				'passed'    => $ok,
				'message'   => $ok ? 'Passed.' : 'Checked once version header matches.',
				'fix_url'   => null,
				'fix_label' => null,
			);
		}

		return $gates;
	}
}
