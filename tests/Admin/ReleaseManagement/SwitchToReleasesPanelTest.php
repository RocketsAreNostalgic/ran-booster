<?php
/**
 * Switch-to-releases panel rendering, HTMX check, preflight choice, and dialog tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';
require_once __DIR__ . '/../../Storage/StorageTestEnvironment.php';
require_once __DIR__ . '/../../Activity/ActivityConnection.php';
require_once __DIR__ . '/../../Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\{ReleaseTrackingEligibility, ReleaseTrackingPreflight, ReleaseTrackingStatus};
use RAN\Admin\ReleaseManagement\{ReleaseManagementControls, ReleaseManagementDisplay};
use RAN\RepositoryProvider\{RepositoryReleaseCandidate, RepositoryReleaseCandidateList};
use RAN\Tests\Admin\ReleaseManagement\Support\{PackageProjection, ReleaseManagementFixture, ReleaseTrackingFacadeDouble};
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Uninstall\LocalDataRemover;
use RAN\WordPress\SwitchToReleasesCheckStore;
use ReflectionClass;

/** Verifies Switch to releases panel states, HTMX readiness checks, release choice consent, and transition dialogs. */
final class SwitchToReleasesPanelTest extends TestCase {
	use AssertsMarkupStrings;

	/** @var array<string, string> */
	private const DEFAULT_NONCES = array(
		'enable'               => 'nonce-enable',
		'preflight_stable'     => 'nonce-pf-stable',
		'preflight_prerelease' => 'nonce-pf-preview',
	);

	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
	}

	public function test_kept_switch_check_renders_closed_summary_eight_gates_and_zero_provider_calls(): void {
		$checked_at = gmmktime( 14, 30, 0, 12, 2, 2026 );
		self::assertIsInt( $checked_at );

		$tracking                    = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$tracking->kept_switch_check = self::kept_record( 7, 'stable', 'v1.4.0', '1.4.0', $checked_at );
		$html                        = self::render_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection() );

		self::assertSame( array(), $tracking->calls, 'Rendering with kept switch check makes zero provider calls.' );
		self::assertSame( 8, substr_count( $html, 'data-ran-booster-readiness-gate="' ) );
		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-switch-releases-has-kept="1"',
				'7 of 8 ready · checked 2026-12-02',
				'>Recheck</button>',
				'Checked release v1.4.0',
				'Checked <time datetime="2026-12-02T14:30:00Z">2026-12-02 14:30</time>',
				'class="ran-booster-readiness-item is-pending" data-ran-booster-readiness-gate="site_compatibility"',
				'Checked once version header matches.',
				'data-ran-booster-use-releases-ready="false" aria-disabled="true"',
				'role="alert" data-ran-booster-switch-fail-notice',
				'Can&#039;t switch yet. Fix the failed item, then Recheck.',
				'Adds alpha, beta and release-candidate builds to the release offered here and to update offers.',
			)
		);
		self::assert_omits_all(
			$html,
			array(
				'ran-booster-readiness-warnings',
				'Switching resets Automatic to Manual.',
				'package-switch-advanced-release',
				'Advanced: release track',
				'to the releases below',
			)
		);
		self::assert_substrings_in_order(
			$html,
			array( 'data-ran-booster-switch-readiness-list', 'Include preview releases', 'data-ran-booster-switch-fail-notice', 'data-ran-booster-switch-check-form' )
		);
	}

	public function test_switch_panel_omits_automatic_reset_warning_and_renders_plural_fail_notice(): void {
		$gates             = self::sample_gates( 6 );
		$gates[6]['state'] = 'is-error';
		$gates[7]['state'] = 'is-warning';

		$tracking                    = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'automatic' ) );
		$tracking->kept_switch_check = self::kept_record( 6, 'stable', '', '', 1796212800, $gates );
		$html                        = self::render_section(
			ReleaseManagementFixture::controls( $tracking ),
			new PackageProjection( 'branch', 'plugin', 3, '', 'main' )
		);

		self::assertStringNotContainsString( 'Switching resets Automatic to Manual.', $html );
		self::assertStringContainsString( 'Can&#039;t switch yet. Fix the 2 failed items, then Recheck.', $html );
	}

	public function test_switch_confirmation_renders_what_changes_same_version_label_and_confirm_first_footer(): void {
		$package = new PackageProjection( 'branch', 'plugin', 3, '', 'main', 'abc1234' );
		$html    = self::capture_output(
			static fn () => ( new ReleaseManagementDisplay() )->render_settings(
				$package,
				self::release_status( 'branch', '1.0.0', '1.0.0' ),
				$package->settings_url(),
				'stable',
				self::DEFAULT_NONCES,
				switch_confirmation: array(
					'relationship'                => 'same',
					'channel'                     => 'stable',
					'installed_version'           => '1.0.0',
					'release_version'             => '1.0.0',
					'release_identity'            => 'rel-1',
					'release_tag'                 => 'v1.0.0',
					'artifact_identity'           => 'asset-1',
					'artifact_sha256'             => str_repeat( 'a', 64 ),
					'confirmed_release_nonce'     => 'nonce-confirmed',
					'fallback_message'            => '',
					'confirmed_installed_version' => '1.0.0',
				)
			)
		);

		// One info notice and one consent gate the switch for a same-version reinstall.
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-switch-notice' ) );
		self::assert_contains_all(
			$html,
			array(
				'ran-booster-switch-confirmation__summary',
				'ran-booster-switch-confirmation__overview',
				'ran-booster-switch-confirmation__note" data-ran-booster-switch-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"',
				'Same version: this replaces the installed files with the release.',
				'<input type="checkbox" form="ran-booster-switch-confirmation-form-0" required data-ran-booster-switch-consent>',
				'I understand this will immediately replace the installed files with the release build. Updates will be set to Manual.',
				'<form id="ran-booster-switch-confirmation-form-0"',
				'<h5>What changes</h5>',
				'main @ abc1234 → v1.0.0 (built ZIP)',
				'Pushes to main are ignored on this site.',
				'>Install the 1.0.0 release</button>',
			)
		);
		self::assertStringNotContainsString( 'ran-booster-switch-confirmation__database', $html );
		self::assertStringNotContainsString( 'Reinstall 1.0.0 (current)', $html );

		$confirm_section = substr( $html, (int) strpos( $html, 'data-ran-booster-switch-confirmation' ) );
		self::assert_substrings_in_order(
			$confirm_section,
			array( '>Install the 1.0.0 release</button>', '>Cancel</a>', 'data-ran-booster-release-setup-guide-open="switch_panel"' ),
			'Confirm button must precede Cancel and the right-aligned Release setup guide.'
		);
	}

	public function test_switch_panel_omits_closed_count_before_first_check_and_renders_setup_guide_in_both_placements(): void {
		// Placement 1: Branch Switch to releases Cancel row end slot.
		$branch_html = self::render_section(
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( self::release_status( 'branch' ) ) ),
			new PackageProjection( 'branch', 'plugin' )
		);
		self::assert_contains_all(
			$branch_html,
			array(
				'data-ran-booster-switch-releases-has-kept="0"',
				'data-ran-booster-use-releases-ready="true" aria-disabled="false"',
				'>Check</button>',
				'ran-booster-switch-panel__footer-end',
				'data-ran-booster-release-setup-guide-open="switch_panel"',
				'data-ran-booster-release-setup-guide-source',
			)
		);
		self::assertMatchesRegularExpression( '/id="ran-booster-switch-to-releases-status"[^>]*hidden[^>]*><\/small>/', $branch_html );
		self::assertStringNotContainsString( 'package-release-workflow-yaml', $branch_html );
		self::assertStringNotContainsString( 'Set up automated releases with GitHub Actions', $branch_html );

		// Placement 2: Releases Release readiness footer band end slot.
		$release_html = self::render_section(
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( self::release_status( 'release_asset' ) ) ),
			new PackageProjection( 'release_asset', 'plugin' ),
			'release_asset'
		);
		self::assert_contains_all(
			$release_html,
			array( 'data-ran-booster-readiness-actions-end', 'data-ran-booster-release-setup-guide-open="readiness"', 'data-ran-booster-release-setup-guide-source' )
		);
		self::assertStringNotContainsString( 'package-release-workflow-yaml', $release_html );
	}

	public function test_changed_repository_state_disables_switch_to_releases_disclosure_and_points_aria_describedby(): void {
		$html = self::render_settings(
			new PackageProjection( 'branch', 'plugin' ),
			ReleaseManagementFixture::status( 'branch', 'plugin' ),
			repository_state: array(
				'blocked'   => true,
				'notice_id' => 'ran-booster-branch-saved-repository-status',
			),
			switch_releases_open: true
		);

		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-disclosure-disabled="true"',
				'data-ran-booster-disclosure-describedby="ran-booster-branch-saved-repository-status"',
				'<summary aria-disabled="true" aria-describedby="ran-booster-branch-saved-repository-status">',
				'disabled="disabled" data-ran-booster-repository-changed="1"',
			)
		);
		self::assertDoesNotMatchRegularExpression( '/<details\s+id="ran-booster-switch-to-releases"[^>]*\sopen\b/', $html );
	}

	public function test_htmx_switch_check_enforces_authority_ticks_and_returns_panel_fragment_oob_summary_and_cooldown_state(): void {
		$checked_at = gmmktime( 10, 0, 0, 12, 7, 2026 );
		self::assertIsInt( $checked_at );
		$record = self::kept_record( 8, 'stable', 'v2.0.0', '2.0.0', $checked_at );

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
			'branch'          => 'main',
		);
		$tracking->candidate_list      = new RepositoryReleaseCandidateList(
			array(
				self::candidate( '2.0.0', '2026-12-01T00:00:00Z', 'a' ),
				self::candidate( '0.9.0', '2026-11-01T00:00:00Z', 'b' ),
			)
		);
		$controls                      = ReleaseManagementFixture::controls( $tracking );
		$valid_request                 = self::switch_request( $tracking, 'preflight', 'stable' );

		// Bad nonce fails closed (400, empty fragment) without calling facade.
		self::assert_empty_htmx_error( 400, $controls->process_switch_check_htmx_request( array_merge( $valid_request, array( '_wpnonce' => 'wrong' ) ) ) );
		self::assertSame( array(), $tracking->calls );

		// Missing capability fails closed (403, empty fragment) without calling facade.
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		$forbidden = $controls->process_switch_check_htmx_request( $valid_request );
		unset( $GLOBALS['ran_booster_release_management_test_denied_capabilities'] );
		self::assert_empty_htmx_error( 403, $forbidden );
		self::assertSame( array(), $tracking->calls );

		// Nonce tick 2 is accepted (AdminHttpTransport::verify_nonce) and returns inner panel + OOB summary + PHP release picker.
		$GLOBALS['ran_booster_release_management_test_nonce_age'] = 2;
		$response = $controls->process_switch_check_htmx_request( $valid_request );
		unset( $GLOBALS['ran_booster_release_management_test_nonce_age'] );
		self::assertSame( 200, $response['status'] );
		self::assertSame( 8, substr_count( $response['html'], 'data-ran-booster-readiness-gate="' ) );
		self::assert_contains_all(
			$response['html'],
			array(
				'id="ran-booster-switch-to-releases-panel"',
				'hx-post="/wp-admin/admin-post.php" hx-target="#ran-booster-switch-to-releases-panel" hx-swap="outerHTML show:none" hx-sync="this:replace"',
				'data-ran-booster-switch-announce="8 of 8 ready · checked 2026-12-07"',
				'id="ran-booster-switch-to-releases-status"',
				'hx-swap-oob="outerHTML">8 of 8 ready · checked 2026-12-07</small>',
				'Checked release v2.0.0',
				'data-ran-booster-use-releases-ready="true" aria-disabled="false"',
				'<option value="rel-2.0.0" data-ran-booster-release-tag="v2.0.0" data-ran-booster-release-latest="1" selected="selected">2.0.0 · Latest stable · Newer than installed</option>',
			)
		);
		self::assertStringNotContainsString( 'data-ran-booster-switch-check-status', $response['html'] );
		self::assertStringNotContainsString( '<details', $response['html'], 'HTMX fragment swaps only the inner panel and leaves the outer CollapsibleCard intact.' );
		self::assertSame( array( 'check_switch_readiness', 'save_switch_check', 'list_candidates' ), array_column( $tracking->calls, 0 ) );

		// Selected release survives Recheck and kept_only loads the picker without re-running readiness.
		$recheck_selected = $controls->process_switch_check_htmx_request( $valid_request + array( 'selected_release_id' => 'rel-0.9.0' ) );
		self::assertSame( 200, $recheck_selected['status'] );
		self::assertStringContainsString( '<option value="rel-0.9.0" data-ran-booster-release-tag="v0.9.0" selected="selected">', $recheck_selected['html'] );
		self::assertStringContainsString( 'name="selected_release_id" value="rel-0.9.0"', $recheck_selected['html'] );

		$tracking->kept_switch_check = $record;
		$calls_before_kept           = count( $tracking->calls );
		$kept_picker                 = $controls->process_switch_check_htmx_request( $valid_request + array( 'kept_only' => '1' ) );
		self::assertSame( 200, $kept_picker['status'] );
		self::assertStringContainsString( 'id="ran-booster-switch-release-picker"', $kept_picker['html'] );
		self::assertStringContainsString( 'id="ran-booster-switch-release-select"', $kept_picker['html'] );
		self::assertStringNotContainsString( 'ran-booster-switch-to-releases-panel', $kept_picker['html'] );
		self::assertSame( array( 'list_candidates' ), array_column( array_slice( $tracking->calls, $calls_before_kept ), 0 ) );

		$tracking->kept_switch_check = null;
		self::assert_empty_htmx_error( 409, $controls->process_switch_check_htmx_request( $valid_request + array( 'kept_only' => '1' ) ) );

		// Cooldown response replays the kept check + OOB summary when the stored channel matches.
		$tracking->kept_switch_check   = $record;
		$tracking->switch_check_result = array(
			'successful'      => true,
			'code'            => 'cooldown_active',
			'cooldown_active' => true,
		);
		$cooldown                      = $controls->process_switch_check_htmx_request( $valid_request );
		self::assertSame( 200, $cooldown['status'] );
		self::assert_contains_all(
			$cooldown['html'],
			array( 'Checked just now. Showing the last check result.', 'hx-swap-oob="outerHTML">8 of 8 ready · checked 2026-12-07</small>', 'data-ran-booster-use-releases-ready="true" aria-disabled="false"' )
		);

		// Stable -> Preview -> Stable within cooldown must NOT replay Preview's kept observation for Stable.
		$tracking->kept_switch_check = self::kept_record( 8, 'prerelease', 'v2.1.0-beta.1', '2.1.0-beta.1', $checked_at );
		$mismatched_cooldown         = $controls->process_switch_check_htmx_request( $valid_request );
		self::assertSame( 200, $mismatched_cooldown['status'] );
		self::assert_contains_all(
			$mismatched_cooldown['html'],
			array(
				'Checked just now. Try again in a minute.',
				'data-ran-booster-switch-releases-has-kept="0"',
				'data-ran-booster-use-releases-ready="false" aria-disabled="true"',
				'hx-swap-oob="outerHTML" hidden></small>',
			)
		);
		self::assertStringNotContainsString( 'v2.1.0-beta.1', $mismatched_cooldown['html'] );

		// Failed HTMX check (successful: false, has-kept="0") also keeps Use releases locked.
		$tracking->kept_switch_check   = null;
		$tracking->switch_check_result = array(
			'successful' => false,
			'code'       => 'unable_to_check',
		);
		$failed_check                  = $controls->process_switch_check_htmx_request( $valid_request );
		self::assertSame( 200, $failed_check['status'] );
		self::assertStringContainsString( 'data-ran-booster-switch-releases-has-kept="0"', $failed_check['html'] );
		self::assertStringContainsString( 'data-ran-booster-use-releases-ready="false" aria-disabled="true"', $failed_check['html'] );
	}

	public function test_switch_check_controller_fails_closed_when_facade_returns_non_ready_without_failure_facts(): void {
		$tracking                      = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
		$tracking->switch_check_result = array(
			'successful'      => true,
			'code'            => 'checked',
			'cooldown_active' => false,
			'checked'         => true,
			'checked_at'      => 1796212800,
			'failure_code'    => '',
			'failure_reason'  => '',
			'provider_code'   => 'gh',
		);

		$response = ReleaseManagementFixture::controls( $tracking )
			->process_switch_check_htmx_request( self::switch_request( $tracking, 'preflight', 'stable' ) );
		self::assertSame( 200, $response['status'] );
		self::assertStringContainsString( '1 of 8 ready', $response['html'] );
		self::assertStringContainsString( 'data-ran-booster-use-releases-ready="false" aria-disabled="true"', $response['html'] );
		self::assertStringNotContainsString(
			'role="alert" data-ran-booster-switch-fail-notice',
			$response['html'],
			'HTMX fragment avoids duplicate alert announcement alongside ranBoosterAnnounce.'
		);
		self::assertNotNull( $tracking->kept_switch_check );
		self::assertFalse( $tracking->kept_switch_check['is_ready'] );
	}

	public function test_no_js_switch_check_post_redirects_back_to_branch_with_switch_panel_open(): void {
		$checked_at = gmmktime( 10, 0, 0, 12, 7, 2026 );
		self::assertIsInt( $checked_at );

		$tracking                      = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
		$tracking->kept_switch_check   = self::kept_record( 8, 'stable', 'v2.0.0', '2.0.0', $checked_at );
		$tracking->switch_check_result = array(
			'successful'      => true,
			'code'            => 'cooldown_active',
			'cooldown_active' => true,
		);

		$redirect_url = ReleaseManagementFixture::controls( $tracking )
			->process_switch_check_post_request( self::switch_request( $tracking, 'preflight', 'stable' ) );

		self::assert_contains_all( $redirect_url, array( 'source_view=branch', 'ran_booster_switch_releases_open=1', 'ran_booster_release_result=switch_check_recent' ) );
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

	public function test_switch_choices_offers_newest_older_release_when_no_same_version_exists_and_binds_consent_strictly_to_older_target(): void {
		$status                   = self::release_status( 'branch', '1.4.0', '2.0.0' );
		$tracking                 = new ReleaseTrackingFacadeDouble( $status );
		$tracking->candidate_list = new RepositoryReleaseCandidateList(
			array(
				self::candidate( '2.0.0', '2026-07-20T00:00:00Z', 'a' ),
				self::candidate( '1.3.9-beta.1', '2026-07-19T00:00:00Z', 'b', prerelease: true ),
				self::candidate( '1.2.0', '2026-07-10T00:00:00Z', 'c' ),
				self::candidate( '1.3.5', '2026-07-15T00:00:00Z', 'd', assets: array( 'one.zip', 'two.zip' ) ),
				self::candidate( '1.3.0', '2026-07-12T00:00:00Z', 'e' ),
			)
		);
		$controls                 = ReleaseManagementFixture::controls( $tracking );

		$preflight = $controls->process_switch_preflight_request( self::switch_request( $tracking, 'preflight', 'stable' ) );
		self::assertTrue( $preflight['successful'] );
		$data = $preflight['data'];
		self::assertSame( '2.0.0', $data['release_version'] );
		self::assertSame( 'newer', $data['relationship'] );
		self::assertArrayHasKey( 'matching_release', $data );
		self::assertSame( '1.3.0', $data['matching_release']['release_version'] );
		self::assertSame( 'older', $data['matching_release']['relationship'] );
		self::assertSame( 'older', $data['matching_release']['version_relationship'] );

		// Same-version release still wins over an older release when both exist.
		$tracking_same                 = new ReleaseTrackingFacadeDouble( $status );
		$tracking_same->candidate_list = new RepositoryReleaseCandidateList(
			array(
				self::candidate( '2.0.0', '2026-07-20T00:00:00Z', 'a' ),
				self::candidate( '1.4.0', '2026-07-15T00:00:00Z', 'f' ),
				self::candidate( '1.3.0', '2026-07-12T00:00:00Z', 'e' ),
			)
		);
		$preflight_same                = ReleaseManagementFixture::controls( $tracking_same )->process_switch_preflight_request(
			self::switch_request( $tracking_same, 'preflight', 'stable' )
		);
		self::assertTrue( $preflight_same['successful'] );
		self::assertArrayHasKey( 'matching_release', $preflight_same['data'] );
		self::assertSame( '1.4.0', $preflight_same['data']['matching_release']['release_version'] );
		self::assertSame( 'same', $preflight_same['data']['matching_release']['relationship'] );

		// No-JS confirmation renders Upgrade without consent and Install 1.3.0 inside the older-target block with its own required checkbox.
		$choose_url = $controls->process_admin_post_request( 'enable', self::switch_request( $tracking, 'enable' ) );
		$query      = array();
		$parts      = wp_parse_url( $choose_url );
		parse_str( is_array( $parts ) && is_string( $parts['query'] ?? null ) ? $parts['query'] : '', $query );
		$_GET            = $query;
		$_GET['page']    = 'ran-booster-plugins';
		$_GET['package'] = 'example/example.php';
		$html            = self::render_section( $controls, new PackageProjection( 'branch', 'plugin', 3, '', 'main', 'abc1234' ) );
		$_GET            = array();

		self::assert_contains_all(
			$html,
			array(
				'main @ abc1234 → v2.0.0 or v1.3.0 (built ZIP)',
				'>Upgrade to 2.0.0 (latest)</button>',
				'>Install 1.3.0</button>',
				'<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Install 1.3.0</div><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>This release is older than what&#039;s installed.',
			)
		);
		self::assert_omits_all(
			$html,
			array( '>Install 1.3.0 (latest)</button>', 'Same version: this replaces the installed files with the release.', '<strong>Install 1.3.0:</strong>' )
		);

		$dom = new DOMDocument();
		$dom->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath        = new DOMXPath( $dom );
		$older_notice = $xpath->query( '//div[@data-ran-booster-switch-older-target]//div[@data-ran-booster-ui-notice-intent="warning" and contains(@class,"notice-warning") and contains(@class,"is-warning")]' );
		self::assertNotFalse( $older_notice );
		self::assertCount( 1, $older_notice );
		$upgrade_form = $xpath->query( '//div[@data-ran-booster-switch-confirmation]//form[button[normalize-space(.)="Upgrade to 2.0.0 (latest)"]]' );
		$older_form   = $xpath->query( '//div[@data-ran-booster-switch-older-target]//form[.//button[normalize-space(.)="Install 1.3.0"]]' );
		self::assertNotFalse( $upgrade_form );
		self::assertNotFalse( $older_form );
		self::assertCount( 1, $upgrade_form );
		self::assertCount( 1, $older_form );
		$upgrade_el = $upgrade_form->item( 0 );
		$older_el   = $older_form->item( 0 );
		self::assertInstanceOf( DOMElement::class, $upgrade_el );
		self::assertInstanceOf( DOMElement::class, $older_el );

		// Upgrade form has zero older checkboxes and submits cleanly without confirm_older_release.
		$upgrade_checks = $xpath->query( './/input[@type="checkbox"]', $upgrade_el );
		self::assertNotFalse( $upgrade_checks );
		self::assertCount( 0, $upgrade_checks );
		$upgrade_request = self::hidden_inputs_of( $xpath, $upgrade_el );
		self::assertSame( '0', $upgrade_request['confirmed_release_older'] ?? null );
		$before_upgrade = count( $tracking->calls );
		$controls->process_admin_post_request( 'enable', $upgrade_request );
		self::assert_enable_call( $tracking, $before_upgrade, 'rel-2.0.0' );

		// Older form requires confirm_older_release and passes confirmed older identity/tag when checked.
		$older_checks = $xpath->query( './/input[@type="checkbox" and @name="confirm_older_release" and @required]', $older_el );
		self::assertNotFalse( $older_checks );
		self::assertCount( 1, $older_checks );
		$older_request = self::hidden_inputs_of( $xpath, $older_el );
		self::assertSame( '1', $older_request['confirmed_release_older'] ?? null );
		self::assertSame( 'older', $older_request['switch_release_choice'] ?? null );
		$before_older = count( $tracking->calls );
		self::assertStringContainsString( 'ran_booster_release_result=release_older', $controls->process_admin_post_request( 'enable', $older_request ) );
		self::assertCount( $before_older, $tracking->calls );

		$older_request['confirm_older_release'] = '1';
		$controls->process_admin_post_request( 'enable', $older_request );
		self::assert_enable_call( $tracking, $before_older, 'rel-1.3.0', 'rel-1.3.0', 'v1.3.0' );
	}

	public function test_policy_disabled_and_forced_off_render_warning_notice_with_updates_link_and_plain_tooltip(): void {
		$package = new PackageProjection( 'branch', 'plugin' );

		$disabled_html = self::render_section(
			ReleaseManagementFixture::controls(
				new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'disabled' ) )
			),
			$package
		);
		self::assertMatchesRegularExpression(
			'/<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Updates are disabled for this package\. Set <a href="#ran-booster-deployment-policy">Updates<\/a> to Manual to switch\.<\/p>/s',
			$disabled_html
		);
		self::assertStringContainsString(
			'<span id="ran-booster-release-use-releases-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip" data-ran-booster-use-releases-reason hidden>Updates are disabled for this package. Set Updates to Manual to switch.</span>',
			$disabled_html
		);
		self::assert_substrings_in_order(
			$disabled_html,
			array( 'href="#ran-booster-deployment-policy">Updates</a>', 'data-ran-booster-switch-readiness-list' ),
			'Blocked warning notice must appear above the readiness list.'
		);

		$forced_html = self::render_section(
			ReleaseManagementFixture::controls(
				new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'manual' ) ),
				updates_forced_off: static fn (): bool => true
			),
			$package
		);
		self::assertMatchesRegularExpression(
			'/<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Updates are turned off by this site&#039;s configuration, so this package can&#039;t switch to releases\.<\/p>/s',
			$forced_html
		);
		self::assertStringNotContainsString( 'href="#ran-booster-deployment-policy"', $forced_html );

		// When the repository changed identity, the disclosure is disabled and omits the policy-disabled notice.
		$changed_html = self::render_settings(
			$package,
			ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'disabled' ),
			nonces: array(),
			repository_state: array(
				'blocked'   => true,
				'notice_id' => 'ran-booster-branch-saved-repository-status',
			)
		);
		self::assertStringNotContainsString( 'href="#ran-booster-deployment-policy"', $changed_html );
	}

	public function test_switch_panel_renders_on_off_status_pill_beside_preview_releases_toggle(): void {
		$package = new PackageProjection( 'branch', 'plugin', 3, '', 'main' );
		$status  = ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'manual' );

		foreach ( array(
			'stable'     => array( 'Off', 'none' ),
			'prerelease' => array( 'On', 'stable' ),
		) as $channel => $expected ) {
			$html = self::render_settings( $package, $status, $channel );

			self::assertMatchesRegularExpression(
				'/<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="release-channel">.*?<\/span><\/span>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-' . $expected[1] . '-intent" data-ran-booster-badge data-ran-booster-badge-intent="' . $expected[1] . '" data-ran-booster-toggle-status role="status">' . $expected[0] . '<\/span>\s*<\/div>/s',
				$html,
				$channel
			);
		}
	}

	public function test_switch_panel_renders_php_release_select_in_htmx_fragment_and_omits_when_blocked_or_empty(): void {
		$package    = new PackageProjection( 'branch', 'plugin', 3, '', 'main' );
		$sha        = str_repeat( 'a', 64 );
		$row        = static fn ( string $version, string $tag, bool $prerelease, string $published_at, string $rel, string $asset_id, bool $latest = false ): array => array(
			'release_id'           => 'rel-' . $version,
			'tag'                  => $tag,
			'version'              => $version,
			'prerelease'           => $prerelease,
			'published_at'         => $published_at,
			'version_relationship' => $rel,
			'zip_count'            => 1,
			'artifact_identity'    => $asset_id,
			'artifact_sha256'      => $sha,
			'latest_eligible'      => $latest,
		);
		$candidates = array(
			$row( '2.0.0', 'v2.0.0', false, '2026-12-01T00:00:00Z', 'newer', 'a-2', true ),
			$row( '2.1.0-beta.1', 'v2.1.0-beta.1', true, '2026-12-02T00:00:00Z', 'newer', 'a-b' ),
			$row( '1.4.0', 'release-1.4.0', false, '2026-11-01T00:00:00Z', 'same', 'a-14' ),
			$row( '1.3.0', 'v1.3.0', false, '2026-10-01T00:00:00Z', 'older', 'a-13' ),
		);
		$render     = static fn ( string $policy, ?array $htmx_fragment = null ): string => self::capture_output(
			static fn () => ( new ReleaseManagementDisplay() )->render_switch_to_releases_panel(
				$package,
				ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: $policy ),
				$package->settings_url(),
				'stable',
				self::DEFAULT_NONCES,
				htmx_fragment: $htmx_fragment
			)
		);

		// Initial render without provider listing omits empty select and AJAX list attributes.
		$initial = $render( 'manual' );
		self::assertStringNotContainsString( 'data-ran-booster-switch-release-field', $initial );
		self::assertStringNotContainsString( 'data-ran-booster-switch-list-nonces', $initial );

		// HTMX fragment renders eligible stable options, filters prereleases, and selects the same-version option.
		$html = $render( 'manual', array( 'release_candidates' => $candidates ) );
		self::assert_contains_all(
			$html,
			array(
				'<label for="ran-booster-switch-release-select">Release</label>',
				'<option value="rel-2.0.0" data-ran-booster-release-tag="v2.0.0" data-ran-booster-release-latest="1">2.0.0 · Latest stable · Newer than installed</option>',
				'<option value="rel-1.4.0" data-ran-booster-release-tag="release-1.4.0" selected="selected">1.4.0 · release-1.4.0 · Installed</option>',
				'<option value="rel-1.3.0" data-ran-booster-release-tag="v1.3.0">1.3.0 · Older than installed</option>',
			)
		);
		self::assertStringNotContainsString( 'rel-2.1.0-beta.1', $html );
		self::assertStringNotContainsString(
			'data-ran-booster-switch-release-field',
			$render( 'disabled', array( 'release_candidates' => $candidates ) ),
			'A blocked switch offers no release to choose.'
		);
	}

	public function test_switch_preflight_confirms_the_selected_release_and_keeps_latest_behaviour_when_omitted(): void {
		$tracking                 = new ReleaseTrackingFacadeDouble( self::release_status( 'branch', '1.4.0', '2.0.0' ) );
		$tracking->candidate_list = new RepositoryReleaseCandidateList(
			array(
				self::candidate( '2.0.0', '2026-07-20T00:00:00Z', 'a' ),
				self::candidate( '1.9.0', '2026-07-18T00:00:00Z', 'b' ),
				self::candidate( '1.8.0', '2026-07-16T00:00:00Z', 'c', assets: array( 'one.zip', 'two.zip' ) ),
				self::candidate( '1.3.0', '2026-07-12T00:00:00Z', 'e' ),
			)
		);
		$controls                 = ReleaseManagementFixture::controls( $tracking );
		$preflight                = static fn ( array $extra ): array => $controls->process_switch_preflight_request(
			$extra + self::switch_request( $tracking, 'preflight', 'stable' )
		);

		// Omitted, and naming the latest release, both offer the latest with its fallback choice.
		foreach ( array(
			'omitted' => array(),
			'latest'  => array(
				'release_id'  => 'rel-2.0.0',
				'release_tag' => 'v2.0.0',
			),
		) as $label => $extra ) {
			$latest = $preflight( $extra );
			self::assertTrue( $latest['successful'], $label );
			self::assertSame( 'rel-2.0.0', $latest['data']['release_identity'], $label );
			self::assertArrayHasKey( 'matching_release', $latest['data'], $label );
			self::assertSame( 'rel-1.3.0', $latest['data']['matching_release']['release_identity'], $label );
		}

		// An earlier newer release is confirmed on its own, bound to its own tuple.
		$newer = $preflight(
			array(
				'release_id'  => 'rel-1.9.0',
				'release_tag' => 'v1.9.0',
			)
		);
		self::assertTrue( $newer['successful'] );
		self::assertSame( 'rel-1.9.0', $newer['data']['release_identity'] );
		self::assertSame( 'newer', $newer['data']['relationship'] );
		self::assertSame( 'asset-1.9.0', $newer['data']['artifact_identity'] );
		self::assertArrayNotHasKey( 'matching_release', $newer['data'] );

		$older = $preflight(
			array(
				'release_id'  => 'rel-1.3.0',
				'release_tag' => 'v1.3.0',
			)
		);
		self::assertTrue( $older['successful'] );
		self::assertSame( 'older', $older['data']['relationship'] );
		self::assertSame( 'older', $older['data']['version_relationship'] );
		self::assertArrayNotHasKey( 'matching_release', $older['data'] );

		// A release that is not offered, a mismatched tag or half a tuple fails closed.
		foreach ( array(
			'ineligible'   => array(
				'release_selection_changed',
				array(
					'release_id'  => 'rel-1.8.0',
					'release_tag' => 'v1.8.0',
				),
			),
			'tag mismatch' => array(
				'release_selection_changed',
				array(
					'release_id'  => 'rel-1.9.0',
					'release_tag' => 'v2.0.0',
				),
			),
			'half tuple'   => array( 'invalid_request', array( 'release_id' => 'rel-1.9.0' ) ),
			'control byte' => array(
				'invalid_request',
				array(
					'release_id'  => "rel\n1",
					'release_tag' => 'v1.9.0',
				),
			),
		) as $label => $case ) {
			self::assertSame( $case[0], $preflight( $case[1] )['code'], $label );
		}

		// The confirmed switch installs exactly the chosen release; an older one still needs its consent.
		$confirm      = static fn ( array $option, string $choice ): array => self::switch_request( $tracking, 'enable' ) + array(
			'confirm_switch'              => '1',
			'switch_release_choice'       => $choice,
			'confirmed_release_identity'  => $option['release_identity'],
			'confirmed_release_tag'       => $option['release_tag'],
			'confirmed_release_version'   => $option['release_version'],
			'confirmed_release_nonce'     => $option['confirmed_release_nonce'],
			'confirmed_release_older'     => 'older' === $option['relationship'] ? '1' : '0',
			'confirmed_installed_version' => $option['confirmed_installed_version'],
			'artifact_identity'           => $option['artifact_identity'],
			'artifact_sha256'             => $option['artifact_sha256'],
		);
		$before_newer = count( $tracking->calls );
		$controls->process_admin_post_request( 'enable', $confirm( $newer['data'], 'latest' ) );
		self::assert_enable_call( $tracking, $before_newer, 'rel-1.9.0' );

		$calls        = count( $tracking->calls );
		$older_fields = $confirm( $older['data'], 'older' );
		self::assertStringContainsString( 'ran_booster_release_result=release_older', $controls->process_admin_post_request( 'enable', $older_fields ) );
		self::assertCount( $calls, $tracking->calls );
		$controls->process_admin_post_request( 'enable', $older_fields + array( 'confirm_older_release' => '1' ) );
		self::assert_enable_call( $tracking, $calls, 'rel-1.3.0', 'rel-1.3.0', 'v1.3.0' );

		// A signed tuple for one release cannot install another.
		$forged                               = $confirm( $newer['data'], 'latest' );
		$forged['confirmed_release_identity'] = 'rel-2.0.0';
		self::assertStringContainsString( 'ran_booster_release_result=release_selection_changed', $controls->process_admin_post_request( 'enable', $forged ) );
	}

	public function test_uninstall_local_data_remover_lists_switch_to_releases_check_option(): void {
		$reflection = new ReflectionClass( LocalDataRemover::class );
		$options    = $reflection->getConstant( 'OPTION_NAMES' );
		self::assertIsArray( $options );
		self::assertContains( SwitchToReleasesCheckStore::OPTION_NAME, $options );
	}

	public function test_tier_one_transition_dialogs_render_tinted_cards_inline_matching_radios_and_caution_cta(): void {
		$display = new ReleaseManagementDisplay();
		$package = new PackageProjection( 'branch', 'plugin', 3, '', 'main', 'abc1234' );

		// 1. Connect Working Copy (.git) renders sage tone, lock connector, zero consent checkboxes, and enabled CTA.
		$working_html = self::capture_output(
			static fn () => $display->render_prospective_inspect_fragment(
				array(
					'type'       => 'plugin',
					'identifier' => 'example/example.php',
					'code'       => 'release_ready',
					'successful' => true,
					'data'       => array(
						'release_id'        => 'rel-1',
						'tag'               => 'v1.0.0',
						'fingerprint'       => str_repeat( 'a', 64 ),
						'install_nonce'     => 'nonce-install',
						'working_copy'      => true,
						'is_older'          => false,
						'installed_version' => '1.0.0',
					),
				),
				'plugin',
				'v1.0.0',
				false,
				true,
				'Example Plugin',
				'GitHub',
				'.git',
				'https://example.test/docs',
				''
			)
		);
		self::assert_contains_all(
			$working_html,
			array( 'data-ran-booster-dialog-tone="sage"', 'ran-booster-transition-card__connector--lock', 'data-ran-booster-connect-release-confirm>Connect plugin</button>' )
		);
		self::assertStringNotContainsString( 'type="checkbox"', $working_html );

		// 2. Branch -> Releases with hasMatching renders inline target radio group in Target card, one consent checkbox, one form, and zero stacked duplicate older-target blocks.
		$switch_html = self::capture_output(
			static fn () => $display->render_switch_confirmation_dialog(
				$package,
				array(
					'relationship'            => 'newer',
					'channel'                 => 'stable',
					'installed_version'       => '1.5.0',
					'release_version'         => '2.0.0',
					'release_identity'        => 'rel-2.0.0',
					'release_tag'             => 'v2.0.0',
					'artifact_identity'       => 'asset-2.0.0',
					'artifact_sha256'         => str_repeat( 'b', 64 ),
					'confirmed_release_nonce' => 'nonce-2.0.0',
					'fallback_message'        => '',
					'matching_release'        => array(
						'relationship'                => 'older',
						'release_version'             => '1.3.0',
						'release_identity'            => 'rel-1.3.0',
						'release_tag'                 => 'v1.3.0',
						'artifact_identity'           => 'asset-1.3.0',
						'artifact_sha256'             => str_repeat( 'c', 64 ),
						'confirmed_release_nonce'     => 'nonce-1.3.0',
						'confirmed_installed_version' => '1.5.0',
					),
				),
				'nonce-enable',
				true
			)
		);
		self::assert_contains_all(
			$switch_html,
			array( 'data-ran-booster-dialog-tone="mist"', 'data-ran-booster-switch-target-radios', 'data-ran-booster-switch-choice-fields="1"', 'data-ran-booster-switch-choice-notice="1"' )
		);
		self::assertStringNotContainsString( 'data-ran-booster-switch-older-target', $switch_html );
		self::assertSame( 1, substr_count( $switch_html, '<form id="ran-booster-switch-dialog-form"' ) );
		self::assertSame( 1, substr_count( $switch_html, 'type="checkbox"' ) );
		self::assertSame( 1, substr_count( $switch_html, 'data-ran-booster-switch-consent>' ) );

		// 3. Releases -> Branch downgrade renders warm amber wash, warning notice, and amber caution CTA.
		$release_package = new PackageProjection( 'release_asset', 'plugin', 3, '', '', '' );
		$return_html     = self::capture_output(
			static fn () => $display->render_return_readiness_step_fragment(
				$release_package,
				array(
					'branch'                 => 'main',
					'commit'                 => str_repeat( 'd', 40 ),
					'short_commit'           => 'ddddddd',
					'branch_version'         => '1.0.0',
					'installed_version'      => '2.0.0',
					'relationship'           => 'older',
					'version_relationship'   => 'older',
					'is_older'               => true,
					'return_nonce'           => 'nonce-return-action',
					'confirmed_return_nonce' => 'nonce-return',
				),
				'nonce-return-action',
				$release_package->settings_url()
			)
		);
		self::assert_contains_all( $return_html, array( 'data-ran-booster-dialog-tone="amber"', 'data-ran-booster-ui-notice-intent="warning"', 'ran-booster-button--caution' ) );
	}

	private static function release_status( string $source = 'branch', string $installed = '1.0.0', string $latest = '1.1.0' ): ReleaseTrackingStatus {
		return new ReleaseTrackingStatus(
			'plugin',
			'example/example.php',
			$source,
			3,
			'101',
			'manual',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/example/example', 'example' ),
			new ReleaseTrackingPreflight(
				ReleaseTrackingPreflight::READY,
				'example',
				$latest,
				'https://github.com/example/example/releases/tag/v' . $latest
			),
			'example',
			$installed,
			$latest,
			false,
			'2026-07-24T20:00:00+00:00',
			'',
			'',
			'stable'
		);
	}

	/** @param list<string>|null $assets */
	private static function candidate(
		string $version,
		string $published_at,
		string $sha_char,
		bool $prerelease = false,
		?array $assets = null
	): RepositoryReleaseCandidate {
		return new RepositoryReleaseCandidate(
			'rel-' . $version,
			'v' . $version,
			$version,
			$prerelease,
			$published_at,
			$assets ?? array( 'example-' . $version . '.zip' ),
			'asset-' . $version,
			str_repeat( $sha_char, 64 )
		);
	}

	/** @return array<string, string> */
	private static function switch_request( ReleaseTrackingFacadeDouble $tracking, string $operation, string $nonce_channel = '' ): array {
		return array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'release_channel'          => 'stable',
			'_wpnonce'                 => 'nonce-for-' . $tracking->nonce_action( $operation, 'plugin', 'example/example.php', 3, $nonce_channel ),
		);
	}

	/** @param array{status: int, html: string} $response */
	private static function assert_empty_htmx_error( int $expected_status, array $response ): void {
		self::assertSame(
			array(
				'status' => $expected_status,
				'html'   => '',
			),
			$response
		);
	}

	private static function assert_enable_call(
		ReleaseTrackingFacadeDouble $tracking,
		int $index,
		string $release_id,
		string $older_id = '',
		string $older_tag = ''
	): void {
		self::assertCount( $index + 1, $tracking->calls );
		$call = $tracking->calls[ $index ];
		self::assertSame( 'enable', $call[0] );
		self::assertSame( $older_id, $call[5] );
		self::assertSame( $older_tag, $call[6] );
		self::assertIsArray( $call[7] );
		self::assertSame( $release_id, $call[7]['identity'] );
	}

	private static function render_section( ReleaseManagementControls $controls, PackageProjection $package, string $source = 'branch' ): string {
		return self::capture_output(
			static fn () => $controls->render_advanced_source_section( 'edit', 'plugin', $source, $package, $package->settings_url() )
		);
	}

	/**
	 * @param array<string, string>|null                   $nonces
	 * @param array{blocked: bool, notice_id: string}|null $repository_state
	 */
	private static function render_settings(
		PackageProjection $package,
		ReleaseTrackingStatus $status,
		string $channel = 'stable',
		?array $nonces = null,
		?array $repository_state = null,
		bool $switch_releases_open = false
	): string {
		return self::capture_output(
			static fn () => ( new ReleaseManagementDisplay() )->render_settings(
				$package,
				$status,
				$package->settings_url(),
				$channel,
				$nonces ?? self::DEFAULT_NONCES,
				repository_state: $repository_state,
				switch_releases_open: $switch_releases_open
			)
		);
	}

	/** @param callable(): void $render */
	private static function capture_output( callable $render ): string {
		ob_start();
		try {
			$render();

			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/** @param list<string> $needles */
	private static function assert_substrings_in_order( string $html, array $needles, string $message = '' ): void {
		$previous_pos = -1;
		foreach ( $needles as $needle ) {
			$pos = strpos( $html, $needle );
			self::assertIsInt( $pos, '' !== $message ? $message : 'Missing expected substring: ' . $needle );
			self::assertTrue( $previous_pos < $pos, '' !== $message ? $message : 'Out-of-order substring: ' . $needle );
			$previous_pos = $pos;
		}
	}

	/** @return array<string, string> */
	private static function hidden_inputs_of( DOMXPath $xpath, DOMElement $form ): array {
		$fields  = $xpath->query( './/input[@type="hidden"]', $form );
		$request = array();
		if ( false !== $fields ) {
			foreach ( $fields as $field ) {
				if ( $field instanceof DOMElement ) {
					$request[ $field->getAttribute( 'name' ) ] = $field->getAttribute( 'value' );
				}
			}
		}

		return $request;
	}

	/**
	 * @param list<array<string, mixed>>|null $gates
	 * @return array{checked_at:int,channel:'stable'|'prerelease',release_tag:string,release_version:string,passed_count:int,total_count:int,is_ready:bool,gates:list<array{key:string,label:string,state:'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral',passed:bool,message:string,fix_url:?string,fix_label:?string}>}
	 */
	private static function kept_record(
		int $passed,
		string $channel,
		string $tag,
		string $version,
		int $checked_at,
		?array $gates = null
	): array {
		$record = SwitchToReleasesCheckStore::normalize_record(
			array(
				'checked_at'      => $checked_at,
				'channel'         => $channel,
				'release_tag'     => $tag,
				'release_version' => $version,
				'gates'           => $gates ?? self::sample_gates( $passed ),
			)
		);
		self::assertNotNull( $record );

		return $record;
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
