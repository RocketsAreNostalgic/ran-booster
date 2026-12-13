<?php
/**
 * Focused headless tests for ReleaseSwitchWorkflowController and ReleaseDiagnosticPresenter.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingResult;
use RAN\Admin\ReleaseManagement\ManagedReleaseBrowserOperations;
use RAN\Admin\ReleaseManagement\ReleaseDiagnosticPresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Admin\ReleaseManagement\ReleaseSwitchWorkflowController;
use RAN\Admin\ReleaseManagement\ReleaseTrackingOperations;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;

/**
 * Verifies switch workflow request boundaries, unslashing, and diagnostic presenter behavior directly.
 */
final class ReleaseWorkflowCollaboratorsTest extends TestCase {
	#[Before]
	public function reset_environment(): void {
		ReleaseManagementFixture::reset_word_press();
	}

	public function test_switch_workflow_unslashes_artifact_identity_and_digest_before_verifying_confirmation_nonce(): void {
		$status                  = ReleaseManagementFixture::status( source: 'branch', revision: 3, installed_version: '1.0.0' );
		$tracking                = new ReleaseTrackingFacadeDouble( $status );
		$tracking->enable_result = ReleaseTrackingResult::succeeded( 'release_enabled', 'Release tracking enabled' );

		$display    = new ReleaseManagementDisplay();
		$operations = new ReleaseTrackingOperations( $tracking, array( $tracking, 'enable' ) );
		$browser    = new ManagedReleaseBrowserOperations( $tracking, $tracking );
		$controller = new ReleaseSwitchWorkflowController(
			$operations,
			$browser,
			$display,
			null,
			static fn (): bool => false,
			null,
			null,
			null,
			static fn (): ?\Closure => null,
			static fn (): ?\Closure => null
		);

		$enable_nonce      = \RAN\Admin\ReleaseManagement\wp_create_nonce( $operations->nonce_action( 'enable', 'plugin', 'example/example.php', 3 ) );
		$artifact_identity = "asset'101";
		$artifact_sha256   = str_repeat( 'a', 64 );
		$facts             = array( 'plugin', 'example/example.php', 3, 'stable', 'rel-1', 'v1.1.0', '1.1.0', false, '1.0.0', $enable_nonce, $artifact_identity, $artifact_sha256 );
		$release_nonce     = \RAN\Admin\ReleaseManagement\wp_create_nonce( 'ran-booster-older-switch-' . hash( 'sha256', (string) wp_json_encode( $facts ) ) );

		// Simulate WordPress magic-quoted $_POST values for artifact_identity and artifact_sha256.
		$outcome = $controller->process_enable_post(
			'plugin',
			'example/example.php',
			3,
			'stable',
			$enable_nonce,
			array(
				'confirm_switch'              => '1',
				'switch_release_choice'       => 'latest',
				'confirmed_release_identity'  => 'rel-1',
				'confirmed_release_tag'       => 'v1.1.0',
				'confirmed_release_version'   => '1.1.0',
				'confirmed_release_older'     => '0',
				'confirmed_installed_version' => '1.0.0',
				'artifact_identity'           => addslashes( $artifact_identity ),
				'artifact_sha256'             => addslashes( $artifact_sha256 ),
				'confirmed_release_nonce'     => $release_nonce,
			)
		);

		self::assertTrue( $outcome['successful'] );
		self::assertSame( 'release_enabled', $outcome['code'] );
	}

	public function test_switch_workflow_helpers_validate_branch_tokens_and_clean_output_on_exception(): void {
		self::assertTrue( ReleaseSwitchWorkflowController::valid_target_branch( 'release/1.0' ) );
		self::assertFalse( ReleaseSwitchWorkflowController::valid_target_branch( 'ghp_' . str_repeat( 'a', 36 ) ) );
		self::assertSame( 'v1.2.0', ReleaseSwitchWorkflowController::bounded_release_token( 'v1.2.0', 64 ) );
		self::assertSame( '', ReleaseSwitchWorkflowController::bounded_release_token( "bad\nvalue", 64 ) );
		self::assertTrue( ReleaseSwitchWorkflowController::is_top_level_switch_outcome( 'release_enabled' ) );
		self::assertTrue( ReleaseSwitchWorkflowController::is_switch_confirmation_code( 'switch_choose' ) );
		self::assertTrue( ReleaseSwitchWorkflowController::is_return_panel_code( 'invalid_branch', '' ) );

		ob_start();
		$result  = ReleaseSwitchWorkflowController::request_boundary(
			static function (): string {
				echo 'partial output that must be discarded';
				throw new \RuntimeException( 'boom' );
			},
			'fallback'
		);
		$emitted = (string) ob_get_clean();

		self::assertSame( 'fallback', $result );
		self::assertSame( '', $emitted );
	}

	public function test_diagnostic_presenter_normalizes_codes_and_formats_operator_copy(): void {
		$presenter = new ReleaseDiagnosticPresenter();

		self::assertSame(
			'The installed plugin or theme is missing a required header (such as Version or Update URI).',
			$presenter->diagnostic_message( 'installed_header_missing' )
		);
		self::assertSame(
			'Release v2.0.0 has no .zip package asset.',
			$presenter->preflight_failure_message( 'release_unavailable', 'package_asset_missing', 'v2.0.0' )
		);
		self::assertSame(
			'Release 2.0.0 was skipped. Release 2.0.0 has no .zip package asset.',
			$presenter->switch_fallback_message( 'package_asset_missing', '2.0.0' )
		);
		self::assertTrue( ReleaseDiagnosticPresenter::is_return_branch_field_error_code( 'invalid_branch' ) );
		self::assertFalse( ReleaseDiagnosticPresenter::is_return_branch_field_error_code( 'source_changed' ) );
		self::assertSame(
			'Branch not found.',
			$presenter->extract_return_branch_field_error(
				'<div data-ran-booster-return-branch-error-code="provider_reference_unavailable"><div data-ran-booster-ui-notice-content><p>Branch not found.</p></div></div>'
			)
		);
		self::assertSame( 'stable', ReleaseDiagnosticPresenter::normalize_release_channel( 'stable' ) );
		self::assertNull( ReleaseDiagnosticPresenter::normalize_release_channel( 'nightly' ) );
		self::assertSame( 'abcde', ReleaseDiagnosticPresenter::bounded_string( 'abcdefgh', 5 ) );

		$missing_uri_status = ReleaseManagementFixture::status(
			source: 'release_asset',
			eligibility_code: ReleaseTrackingEligibility::MISSING_UPDATE_URI,
			failure_code: 'installed_header_missing'
		);
		self::assertTrue( $presenter->eligibility_explains_failure( $missing_uri_status ) );
	}
}
