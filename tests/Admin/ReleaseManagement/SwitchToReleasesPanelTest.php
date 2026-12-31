<?php
/**
 * Switch-to-releases panel rendering, HTMX check, preflight choice, and consent tests.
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

use DOMElement;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\{ReleaseTrackingEligibility, ReleaseTrackingPreflight, ReleaseTrackingStatus};
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\RepositoryProvider\{RepositoryReleaseCandidate, RepositoryReleaseCandidateList};
use RAN\Tests\Admin\ReleaseManagement\Support\{PackageProjection, ReleaseManagementFixture, ReleaseTrackingFacadeDouble};
use RAN\Tests\Support\{AssertsMarkupStrings, DomXPathTrait};
use RAN\Uninstall\LocalDataRemover;
use RAN\WordPress\SwitchToReleasesCheckStore;
use ReflectionClass;

/** Verifies Switch to releases panel states, HTMX readiness checks, and release choice consent. */
final class SwitchToReleasesPanelTest extends TestCase {
	use AssertsMarkupStrings;
	use DomXPathTrait;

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

	public function test_kept_switch_check_renders_eight_gates_zero_provider_calls_and_singular_plural_fail_notices(): void {
		$checked_at = gmmktime( 14, 30, 0, 12, 2, 2026 );
		self::assertIsInt( $checked_at );

		// Before first check: has-kept="0" and Use releases remains ready.
		$fresh_html = ReleaseManagementTestHelpers::render_release_section(
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( self::release_status( 'branch' ) ) ),
			new PackageProjection( 'branch', 'plugin' )
		);
		self::assert_contains_all( $fresh_html, array( 'data-ran-booster-switch-releases-has-kept="0"', 'data-ran-booster-use-releases-ready="true" aria-disabled="false"', '>Check</button>' ) );

		// Kept partial check: zero provider calls, 8 gates, singular fail notice, Use releases locked.
		$tracking                    = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status() );
		$tracking->kept_switch_check = self::kept_record( 7, 'stable', 'v1.4.0', '1.4.0', $checked_at );
		$html                        = ReleaseManagementTestHelpers::render_release_section( ReleaseManagementFixture::controls( $tracking ), new PackageProjection() );

		self::assertSame( array(), $tracking->calls, 'Rendering with kept switch check makes zero provider calls.' );
		self::assertSame( 8, substr_count( $html, 'data-ran-booster-readiness-gate="' ) );
		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-switch-releases-has-kept="1"',
				'7 of 8 ready · checked 2026-12-02',
				'>Recheck</button>',
				'Checked release v1.4.0',
				'data-ran-booster-use-releases-ready="false" aria-disabled="true"',
				'role="alert" data-ran-booster-switch-fail-notice',
				'Can&#039;t switch yet. Fix the failed item, then Recheck.',
			)
		);
		self::assert_omits_all( $html, array( 'Switching resets Automatic to Manual.', 'package-switch-advanced-release', 'data-feedback-key=' ) );

		// Plural failed items on Automatic policy omits Automatic-reset warning and pluralizes count.
		$gates                              = self::sample_gates( 6 );
		$gates[6]['state']                  = 'is-error';
		$gates[7]['state']                  = 'is-warning';
		$plural_tracking                    = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'automatic' ) );
		$plural_tracking->kept_switch_check = self::kept_record( 6, 'stable', '', '', 1796212800, $gates );
		$plural_html                        = ReleaseManagementTestHelpers::render_release_section( ReleaseManagementFixture::controls( $plural_tracking ), new PackageProjection( 'branch', 'plugin', 3, '', 'main' ) );
		self::assertStringNotContainsString( 'Switching resets Automatic to Manual.', $plural_html );
		self::assertStringContainsString( 'Can&#039;t switch yet. Fix the 2 failed items, then Recheck.', $plural_html );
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
			array( self::candidate( '2.0.0', '2026-12-01T00:00:00Z', 'a' ), self::candidate( '0.9.0', '2026-11-01T00:00:00Z', 'b' ) )
		);
		$controls                      = ReleaseManagementFixture::controls( $tracking );
		$valid_request                 = self::switch_request( $tracking, 'preflight', 'stable' );

		// Bad nonce (400) and missing capability (403) fail closed with empty HTML and zero facade calls.
		self::assert_empty_htmx_error( 400, $controls->process_switch_check_htmx_request( array_merge( $valid_request, array( '_wpnonce' => 'wrong' ) ) ) );
		$GLOBALS['ran_booster_release_management_test_denied_capabilities'] = array( 'update_plugins' );
		$forbidden = $controls->process_switch_check_htmx_request( $valid_request );
		unset( $GLOBALS['ran_booster_release_management_test_denied_capabilities'] );
		self::assert_empty_htmx_error( 403, $forbidden );
		self::assertSame( array(), $tracking->calls );

		// Nonce tick 2 is accepted and returns inner panel + OOB summary + release picker without outer <details>.
		$GLOBALS['ran_booster_release_management_test_nonce_age'] = 2;
		$response = $controls->process_switch_check_htmx_request( $valid_request );
		unset( $GLOBALS['ran_booster_release_management_test_nonce_age'] );
		self::assertSame( 200, $response['status'] );
		self::assertSame( 8, substr_count( $response['html'], 'data-ran-booster-readiness-gate="' ) );
		self::assert_contains_all(
			$response['html'],
			array(
				'id="ran-booster-switch-to-releases-panel"',
				'hx-swap-oob="outerHTML">8 of 8 ready · checked 2026-12-07</small>',
				'data-ran-booster-use-releases-ready="true" aria-disabled="false"',
				'<option value="rel-2.0.0" data-ran-booster-release-tag="v2.0.0" data-ran-booster-release-latest="1" selected="selected">',
				'data-feedback-key="release_switch_check_ready" data-intent="success" role="status">Release readiness check complete. Ready to switch to releases.</div>',
			)
		);
		self::assert_omits_all( $response['html'], array( '<details', 'data-ran-booster-switch-announce=' ) );
		self::assertSame( array( 'check_switch_readiness', 'save_switch_check', 'list_candidates' ), array_column( $tracking->calls, 0 ) );

		// Selected release survives Recheck; kept_only=1 loads picker without readiness check (or 409 when absent).
		$recheck_selected = $controls->process_switch_check_htmx_request( $valid_request + array( 'selected_release_id' => 'rel-0.9.0' ) );
		self::assertSame( 200, $recheck_selected['status'] );
		self::assert_contains_all( $recheck_selected['html'], array( '<option value="rel-0.9.0" data-ran-booster-release-tag="v0.9.0" selected="selected">', 'name="selected_release_id" value="rel-0.9.0"' ) );

		$tracking->kept_switch_check = $record;
		$calls_before_kept           = count( $tracking->calls );
		$kept_picker                 = $controls->process_switch_check_htmx_request( $valid_request + array( 'kept_only' => '1' ) );
		self::assertSame( 200, $kept_picker['status'] );
		self::assert_contains_all( $kept_picker['html'], array( 'id="ran-booster-switch-release-picker"', 'id="ran-booster-switch-release-select"' ) );
		self::assertStringNotContainsString( 'ran-booster-switch-to-releases-panel', $kept_picker['html'] );
		self::assertSame( array( 'list_candidates' ), array_column( array_slice( $tracking->calls, $calls_before_kept ), 0 ) );

		$tracking->kept_switch_check = null;
		self::assert_empty_htmx_error( 409, $controls->process_switch_check_htmx_request( $valid_request + array( 'kept_only' => '1' ) ) );

		// Cooldown replays kept check only when stored channel matches; channel mismatch fails closed.
		$tracking->kept_switch_check   = $record;
		$tracking->switch_check_result = array(
			'successful'      => true,
			'code'            => 'cooldown_active',
			'cooldown_active' => true,
		);
		$cooldown                      = $controls->process_switch_check_htmx_request( $valid_request );
		self::assertSame( 200, $cooldown['status'] );
		self::assert_contains_all( $cooldown['html'], array( 'Checked just now. Showing the last check result.', 'data-ran-booster-use-releases-ready="true" aria-disabled="false"', 'data-feedback-key="release_switch_check_notice"' ) );
		self::assertStringNotContainsString( 'data-feedback-key="release_switch_check_ready"', $cooldown['html'] );

		// Cooldown on a partial kept check emits only the cooldown notice key, never stacking a second fail-notice toast.
		$tracking->kept_switch_check = self::kept_record( 7, 'stable', 'v2.0.0', '2.0.0', $checked_at );
		$partial_cooldown            = $controls->process_switch_check_htmx_request( $valid_request );
		self::assertSame( 200, $partial_cooldown['status'] );
		self::assertSame( 1, substr_count( $partial_cooldown['html'], 'data-feedback-key=' ) );
		self::assertStringContainsString( 'data-feedback-key="release_switch_check_notice"', $partial_cooldown['html'] );

		$tracking->kept_switch_check = self::kept_record( 8, 'prerelease', 'v2.1.0-beta.1', '2.1.0-beta.1', $checked_at );
		$mismatched_cooldown         = $controls->process_switch_check_htmx_request( $valid_request );
		self::assertSame( 200, $mismatched_cooldown['status'] );
		self::assert_contains_all(
			$mismatched_cooldown['html'],
			array( 'Checked just now. Try again in a minute.', 'data-ran-booster-switch-releases-has-kept="0"', 'data-ran-booster-use-releases-ready="false" aria-disabled="true"', 'hx-swap-oob="outerHTML" hidden></small>' )
		);
		self::assertStringNotContainsString( 'v2.1.0-beta.1', $mismatched_cooldown['html'] );

		// Failed check keeps Use releases locked.
		$tracking->kept_switch_check   = null;
		$tracking->switch_check_result = array(
			'successful' => false,
			'code'       => 'unable_to_check',
		);
		$failed_check                  = $controls->process_switch_check_htmx_request( $valid_request );
		self::assertSame( 200, $failed_check['status'] );
		self::assert_contains_all( $failed_check['html'], array( 'data-ran-booster-switch-releases-has-kept="0"', 'data-ran-booster-use-releases-ready="false" aria-disabled="true"' ) );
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
		self::assert_contains_all( $response['html'], array( '1 of 8 ready', 'data-ran-booster-use-releases-ready="false" aria-disabled="true"', 'data-feedback-key="release_switch_check"' ) );
		self::assert_omits_all( $response['html'], array( 'role="alert" data-ran-booster-switch-fail-notice', 'data-feedback-key="release_switch_check_ready"' ) );
		self::assertNotNull( $tracking->kept_switch_check );
		self::assertFalse( $tracking->kept_switch_check['is_ready'] );
	}

	public function test_no_js_switch_check_post_redirects_back_to_branch_with_switch_panel_open(): void {
		$GLOBALS['ran_booster_feedback_test'] = array(
			'user' => 1,
			'blog' => 1,
			'caps' => array( 'manage_options' ),
			'meta' => array(),
		);
		try {
			$tracking                      = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin' ) );
			$tracking->kept_switch_check   = self::kept_record( 8, 'stable', 'v2.0.0', '2.0.0', 1796637600 );
			$tracking->switch_check_result = array(
				'successful'      => true,
				'code'            => 'cooldown_active',
				'cooldown_active' => true,
			);

			$redirect_url = ReleaseManagementFixture::controls( $tracking )
				->process_switch_check_post_request( self::switch_request( $tracking, 'preflight', 'stable' ) );

			self::assert_contains_all( $redirect_url, array( 'source_view=branch', 'ran_booster_switch_releases_open=1', 'ran_booster_release_result=switch_check_recent' ) );
			self::assertStringEndsWith( '#ran-booster-switch-to-releases', $redirect_url );
			self::assertSame( '', ReleaseManagementTestHelpers::capture_output( static fn () => FeedbackFlash::render() ) );

			// Ready no-JS switch check enqueues the closed success flash so completion confirms even when gates did not change.
			$tracking->switch_check_result = array(
				'successful'      => true,
				'code'            => 'ready',
				'cooldown_active' => false,
				'checked'         => true,
				'checked_at'      => 1796637600,
				'release_tag'     => 'v2.0.0',
				'release_version' => '2.0.0',
				'provider_code'   => 'gh',
				'branch'          => 'main',
			);
			$ready_redirect                = ReleaseManagementFixture::controls( $tracking )
				->process_switch_check_post_request( self::switch_request( $tracking, 'preflight', 'stable' ) );
			self::assert_contains_all( $ready_redirect, array( 'source_view=branch', 'ran_booster_switch_releases_open=1' ) );
			self::assertStringEndsWith( '#ran-booster-switch-to-releases', $ready_redirect );
			self::assertStringContainsString(
				'data-feedback-key="release_switch_check_ready" data-intent="success" role="status">Release readiness check complete. Ready to switch to releases.</div>',
				ReleaseManagementTestHelpers::capture_output( static fn () => FeedbackFlash::render() )
			);
		} finally {
			unset( $GLOBALS['ran_booster_feedback_test'] );
		}
	}

	public function test_package_list_rows_show_no_release_readiness_for_branch_packages(): void {
		$package = new PackageProjection( 'branch', 'plugin' );
		$rows    = array( $package->identifier() => array( 'status' => 'Branch up to date' ) );

		self::assertSame(
			$rows,
			( new ReleaseManagementDisplay() )->present_management( $rows, 'plugin', array( $package ), array( $package->identifier() => ReleaseManagementFixture::status( 'branch', 'plugin' ) ) )
		);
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
		self::assertSame( array( '2.0.0', 'newer', '1.3.0', 'older', 'older' ), array( $preflight['data']['release_version'], $preflight['data']['relationship'], $preflight['data']['matching_release']['release_version'] ?? null, $preflight['data']['matching_release']['relationship'] ?? null, $preflight['data']['matching_release']['version_relationship'] ?? null ) );

		// Same-version release still wins over an older release when both exist.
		$tracking_same                 = new ReleaseTrackingFacadeDouble( $status );
		$tracking_same->candidate_list = new RepositoryReleaseCandidateList(
			array( self::candidate( '2.0.0', '2026-07-20T00:00:00Z', 'a' ), self::candidate( '1.4.0', '2026-07-15T00:00:00Z', 'f' ), self::candidate( '1.3.0', '2026-07-12T00:00:00Z', 'e' ) )
		);
		$preflight_same                = ReleaseManagementFixture::controls( $tracking_same )->process_switch_preflight_request( self::switch_request( $tracking_same, 'preflight', 'stable' ) );
		self::assertSame( array( true, '1.4.0', 'same' ), array( $preflight_same['successful'], $preflight_same['data']['matching_release']['release_version'] ?? null, $preflight_same['data']['matching_release']['relationship'] ?? null ) );

		// No-JS confirmation renders Upgrade (0 older checkboxes) and Older (required confirm_older_release checkbox).
		$choose_url = $controls->process_admin_post_request( 'enable', self::switch_request( $tracking, 'enable' ) );
		$_GET       = ReleaseManagementTestHelpers::parse_url_query( $choose_url ) + array(
			'page'    => 'ran-booster-plugins',
			'package' => 'example/example.php',
		);
		$html       = ReleaseManagementTestHelpers::render_release_section( $controls, new PackageProjection( 'branch', 'plugin', 3, '', 'main', 'abc1234' ) );
		$_GET       = array();

		$xpath      = self::dom_xpath( $html );
		$upgrade_el = self::xpath_element( $xpath, '//div[@data-ran-booster-switch-confirmation]//form[button[normalize-space(.)="Upgrade to 2.0.0 (latest)"]]' );
		$older_el   = self::xpath_element( $xpath, '//div[@data-ran-booster-switch-older-target]//form[.//button[normalize-space(.)="Install 1.3.0"]]' );

		self::assert_xpath_count( 0, $xpath, './/input[@type="checkbox"]', '', $upgrade_el );
		$upgrade_request = ReleaseManagementTestHelpers::hidden_inputs_of( $xpath, $upgrade_el );
		self::assertSame( '0', $upgrade_request['confirmed_release_older'] ?? null );
		$before_upgrade = count( $tracking->calls );
		$controls->process_admin_post_request( 'enable', $upgrade_request );
		self::assert_enable_call( $tracking, $before_upgrade, 'rel-2.0.0' );

		self::assert_xpath_count( 1, $xpath, './/input[@type="checkbox" and @name="confirm_older_release" and @required]', '', $older_el );
		$older_request = ReleaseManagementTestHelpers::hidden_inputs_of( $xpath, $older_el );
		self::assertSame( array( '1', 'older' ), array( $older_request['confirmed_release_older'] ?? null, $older_request['switch_release_choice'] ?? null ) );
		$before_older = count( $tracking->calls );
		self::assertStringContainsString( 'ran_booster_release_result=release_older', $controls->process_admin_post_request( 'enable', $older_request ) );
		self::assertCount( $before_older, $tracking->calls );

		$controls->process_admin_post_request( 'enable', $older_request + array( 'confirm_older_release' => '1' ) );
		self::assert_enable_call( $tracking, $before_older, 'rel-1.3.0', 'rel-1.3.0', 'v1.3.0' );
	}

	public function test_policy_disabled_and_forced_off_render_blocked_notice_with_updates_link_only_when_configurable(): void {
		$package       = new PackageProjection( 'branch', 'plugin' );
		$disabled_html = ReleaseManagementTestHelpers::render_release_section(
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'disabled' ) ) ),
			$package
		);
		self::assert_contains_all( $disabled_html, array( 'data-ran-booster-ui-notice-intent="warning"', 'href="#ran-booster-deployment-policy">Updates</a>', 'data-ran-booster-use-releases-reason' ) );

		$forced_html = ReleaseManagementTestHelpers::render_release_section(
			ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: 'manual' ) ), updates_forced_off: static fn (): bool => true ),
			$package
		);
		self::assertStringContainsString( 'Updates are turned off by this site&#039;s configuration', $forced_html );
		self::assertStringNotContainsString( 'href="#ran-booster-deployment-policy"', $forced_html );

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

	public function test_switch_panel_renders_php_release_select_in_htmx_fragment_and_omits_when_blocked_or_empty(): void {
		$package    = new PackageProjection( 'branch', 'plugin', 3, '', 'main' );
		$sha        = str_repeat( 'a', 64 );
		$row        = static fn ( string $v, string $tag, bool $pre, string $pub, string $rel, string $asset, bool $latest = false ): array => array(
			'release_id'           => 'rel-' . $v,
			'tag'                  => $tag,
			'version'              => $v,
			'prerelease'           => $pre,
			'published_at'         => $pub,
			'version_relationship' => $rel,
			'zip_count'            => 1,
			'artifact_identity'    => $asset,
			'artifact_sha256'      => $sha,
			'latest_eligible'      => $latest,
		);
		$candidates = array(
			$row( '2.0.0', 'v2.0.0', false, '2026-12-01T00:00:00Z', 'newer', 'a-2', true ),
			$row( '2.1.0-beta.1', 'v2.1.0-beta.1', true, '2026-12-02T00:00:00Z', 'newer', 'a-b' ),
			$row( '1.4.0', 'release-1.4.0', false, '2026-11-01T00:00:00Z', 'same', 'a-14' ),
			$row( '1.3.0', 'v1.3.0', false, '2026-10-01T00:00:00Z', 'older', 'a-13' ),
		);
		$render     = static fn ( string $policy, ?array $htmx_fragment = null ): string => ReleaseManagementTestHelpers::capture_output(
			static fn () => ( new ReleaseManagementDisplay() )->render_switch_to_releases_panel(
				$package,
				ReleaseManagementFixture::status( 'branch', 'plugin', deployment_policy: $policy ),
				$package->settings_url(),
				'stable',
				self::DEFAULT_NONCES,
				htmx_fragment: $htmx_fragment
			)
		);

		self::assert_omits_all( $render( 'manual' ), array( 'data-ran-booster-switch-release-field', 'data-ran-booster-switch-list-nonces' ) );

		$html = $render( 'manual', array( 'release_candidates' => $candidates ) );
		self::assert_contains_all( $html, array( 'id="ran-booster-switch-release-select"', 'value="rel-2.0.0"', 'value="rel-1.4.0" data-ran-booster-release-tag="release-1.4.0" selected="selected"', 'value="rel-1.3.0"' ) );
		self::assertStringNotContainsString( 'rel-2.1.0-beta.1', $html );
		self::assertStringNotContainsString( 'data-ran-booster-switch-release-field', $render( 'disabled', array( 'release_candidates' => $candidates ) ) );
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

		foreach ( array(
			'omitted' => array(),
			'latest'  => array(
				'release_id'  => 'rel-2.0.0',
				'release_tag' => 'v2.0.0',
			),
		) as $label => $extra ) {
			$latest = $preflight( $extra );
			self::assertSame( array( true, 'rel-2.0.0', 'rel-1.3.0' ), array( $latest['successful'], $latest['data']['release_identity'], $latest['data']['matching_release']['release_identity'] ?? null ), $label );
		}

		$newer = $preflight(
			array(
				'release_id'  => 'rel-1.9.0',
				'release_tag' => 'v1.9.0',
			)
		);
		self::assertSame( array( true, 'rel-1.9.0', 'newer', 'asset-1.9.0' ), array( $newer['successful'], $newer['data']['release_identity'], $newer['data']['relationship'], $newer['data']['artifact_identity'] ) );
		self::assertArrayNotHasKey( 'matching_release', $newer['data'] );

		$older = $preflight(
			array(
				'release_id'  => 'rel-1.3.0',
				'release_tag' => 'v1.3.0',
			)
		);
		self::assertSame( array( true, 'older', 'older' ), array( $older['successful'], $older['data']['relationship'], $older['data']['version_relationship'] ) );
		self::assertArrayNotHasKey( 'matching_release', $older['data'] );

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
		) as $label => list( $expected_code, $extra ) ) {
			self::assertSame( $expected_code, $preflight( $extra )['code'], $label );
		}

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

		$forged                               = $confirm( $newer['data'], 'latest' );
		$forged['confirmed_release_identity'] = 'rel-2.0.0';
		self::assertStringContainsString( 'ran_booster_release_result=release_selection_changed', $controls->process_admin_post_request( 'enable', $forged ) );
	}

	public function test_uninstall_local_data_remover_lists_switch_to_releases_check_option(): void {
		$options = ( new ReflectionClass( LocalDataRemover::class ) )->getConstant( 'OPTION_NAMES' );
		self::assertIsArray( $options );
		self::assertContains( SwitchToReleasesCheckStore::OPTION_NAME, $options );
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
			new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, 'example', $latest, 'https://github.com/example/example/releases/tag/v' . $latest ),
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
	private static function candidate( string $version, string $published_at, string $sha_char, bool $prerelease = false, ?array $assets = null ): RepositoryReleaseCandidate {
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

	public function test_switch_confirmation_copy_tones_and_banners_across_releases_and_branch(): void {
		$display = new ReleaseManagementDisplay();
		$package = new PackageProjection( 'branch', 'plugin', 3, '', 'main', 'abc1234' );
		$sha     = str_repeat( 'a', 64 );
		$base    = array(
			'channel'                 => 'stable',
			'installed_version'       => '1.4.0',
			'release_version'         => '1.4.0',
			'release_identity'        => 'rel-1.4.0',
			'release_tag'             => 'v1.4.0',
			'artifact_identity'       => 'asset-14',
			'artifact_sha256'         => $sha,
			'confirmed_release_nonce' => 'nonce-14',
			'fallback_message'        => '',
		);

		// Switch to releases (same version, JS dialog): amber tone, caution CTA, empty notice slot, concise copy.
		$same_dialog = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_switch_confirmation_dialog( $package, $base + array( 'relationship' => 'same' ), 'enable-nonce' )
		);
		self::assert_contains_all(
			$same_dialog,
			array(
				'data-ran-booster-dialog-tone="amber"',
				'is-tone-amber',
				'ran-booster-button--caution',
				'>Built ZIP<',
				'Replaces installed files with the selected release ZIP.',
				'Pushes to main are ignored; updates will be set to Manual.',
				'I understand this immediately replaces the installed files.',
				'data-ran-booster-switch-notice-slot></div>',
			)
		);
		self::assert_omits_all( $same_dialog, array( 'is-tone-mist', 'is-tone-danger', 'ran-booster-button--danger', 'notice-info', 'Same version:', 'Updates: Manual' ) );

		// Switch to releases (older downgrade, JS dialog): danger tone, solid danger CTA, red error notice, downgrade consent.
		$older_dialog = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_switch_confirmation_dialog(
				$package,
				array_merge(
					$base,
					array(
						'relationship'     => 'older',
						'release_version'  => '1.3.0',
						'release_identity' => 'rel-1.3.0',
						'release_tag'      => 'v1.3.0',
					)
				),
				'enable-nonce'
			)
		);
		self::assert_contains_all(
			$older_dialog,
			array(
				'data-ran-booster-dialog-tone="danger"',
				'is-tone-danger',
				'ran-booster-button--danger',
				'data-ran-booster-ui-notice-intent="error"',
				'cannot roll back database changes',
				'I understand this downgrades and replaces the installed files.',
			)
		);
		self::assert_omits_all( $older_dialog, array( 'ran-booster-button--caution', 'data-ran-booster-ui-notice-intent="warning"', 'notice-info' ) );

		// Switch to releases with fallback_message (non-older): amber tone + warning banner, plus dynamic radio amber/danger choices.
		$mixed_dialog = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_switch_confirmation_dialog(
				$package,
				array_merge(
					$base,
					array(
						'relationship'     => 'newer',
						'release_version'  => '2.0.0',
						'fallback_message' => 'Fallback release selected.',
						'matching_release' => array(
							'relationship'                => 'older',
							'release_version'             => '1.3.0',
							'release_identity'            => 'rel-1.3.0',
							'release_tag'                 => 'v1.3.0',
							'artifact_identity'           => 'asset-13',
							'artifact_sha256'             => $sha,
							'confirmed_release_nonce'     => 'nonce-13',
							'confirmed_installed_version' => '1.4.0',
						),
					)
				),
				'enable-nonce'
			)
		);
		self::assert_contains_all(
			$mixed_dialog,
			array(
				'data-choice-tone="amber"',
				'data-choice-tone="danger"',
				'data-ran-booster-ui-notice-intent="warning"',
				'Fallback release selected.',
				'data-ran-booster-ui-notice-intent="error"',
			)
		);

		// Switch to branch (newer + older, JS dialog + no-JS inline): amber vs danger tone, no info banner, no Updates: Manual in After card.
		$release_pkg  = new PackageProjection( 'release_asset', 'plugin', 4 );
		$return_base  = array(
			'branch'                 => 'develop',
			'commit'                 => str_repeat( 'b', 40 ),
			'short_commit'           => 'bbbbbbb',
			'installed_version'      => '2.0.0',
			'return_nonce'           => 'ret-form-nonce',
			'confirmed_return_nonce' => 'ret-nonce',
		);
		$newer_return = $return_base + array(
			'branch_version'       => '2.1.0',
			'relationship'         => 'newer',
			'version_relationship' => 'newer',
			'is_older'             => false,
		);
		$older_return = $return_base + array(
			'branch_version'       => '1.9.0',
			'relationship'         => 'older',
			'version_relationship' => 'older',
			'is_older'             => true,
		);
		$return_newer = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_return_readiness_step_fragment( $release_pkg, $newer_return, 'return-nonce', $release_pkg->settings_url() )
		);
		self::assert_contains_all(
			$return_newer,
			array(
				'data-ran-booster-dialog-tone="amber"',
				'is-tone-amber',
				'ran-booster-button--caution',
				'>Version 2.1.0<',
				'Replaces installed files with develop @ bbbbbbb.',
				'New releases are no longer offered; updates will be set to Manual. Existing Push-to-Deploy webhooks stay unchanged.',
				'I understand this immediately replaces the installed files.',
				'data-ran-booster-switch-notice-slot></div>',
			)
		);
		self::assert_omits_all( $return_newer, array( 'is-tone-mist', 'notice-info', 'Updates: Manual', 'webhook configuration will not be changed' ) );

		$return_older = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_return_readiness_step_fragment( $release_pkg, $older_return, 'return-nonce', $release_pkg->settings_url() )
		);
		self::assert_contains_all(
			$return_older,
			array(
				'data-ran-booster-dialog-tone="danger"',
				'is-tone-danger',
				'ran-booster-button--danger',
				'data-ran-booster-ui-notice-intent="error"',
				'I understand this downgrades and replaces the installed files.',
			)
		);
		self::assert_omits_all( $return_older, array( 'ran-booster-button--caution', 'notice-info' ) );

		// No-JS inline Switch to branch (newer + older) carries the same button tones and zero info banners.
		$release_status    = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$return_nonces     = self::DEFAULT_NONCES + array( 'return_to_branch' => 'return-nonce' );
		$return_nojs_newer = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_settings( $release_pkg, $release_status, $release_pkg->settings_url(), 'stable', $return_nonces, return_confirmation: $newer_return )
		);
		self::assert_contains_all( $return_nojs_newer, array( 'ran-booster-button--caution', 'Replaces installed files with develop @ bbbbbbb.', 'I understand this immediately replaces the installed files.' ) );
		self::assert_omits_all( $return_nojs_newer, array( 'notice-info', 'ran-booster-button--danger' ) );

		$return_nojs_older = ReleaseManagementTestHelpers::capture_output(
			static fn () => $display->render_settings( $release_pkg, $release_status, $release_pkg->settings_url(), 'stable', $return_nonces, return_confirmation: $older_return )
		);
		self::assert_contains_all( $return_nojs_older, array( 'ran-booster-button--danger', 'data-ran-booster-ui-notice-intent="error"', 'I understand this downgrades and replaces the installed files.' ) );
		self::assert_omits_all( $return_nojs_older, array( 'ran-booster-button--caution', 'notice-info' ) );
	}

	private static function assert_enable_call( ReleaseTrackingFacadeDouble $tracking, int $index, string $release_id, string $older_id = '', string $older_tag = '' ): void {
		self::assertCount( $index + 1, $tracking->calls );
		$call = $tracking->calls[ $index ];
		self::assertSame( array( 'enable', $older_id, $older_tag ), array( $call[0], $call[5], $call[6] ) );
		self::assertIsArray( $call[7] );
		self::assertSame( $release_id, $call[7]['identity'] );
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
		return ReleaseManagementTestHelpers::capture_output(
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

	/**
	 * @param list<array<string, mixed>>|null $gates
	 * @return array{checked_at:int,channel:'stable'|'prerelease',release_tag:string,release_version:string,passed_count:int,total_count:int,is_ready:bool,gates:list<array{key:string,label:string,state:'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral',passed:bool,message:string,fix_url:?string,fix_label:?string}>}
	 */
	private static function kept_record( int $passed, string $channel, string $tag, string $version, int $checked_at, ?array $gates = null ): array {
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
