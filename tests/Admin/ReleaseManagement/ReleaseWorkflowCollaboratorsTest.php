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
use RAN\AddOn\ReleaseTracking\ReleaseTrackingReadService;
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
		$operations = new ReleaseTrackingOperations( $tracking );
		$browser    = new ManagedReleaseBrowserOperations( $tracking );
		$controller = new ReleaseSwitchWorkflowController(
			$tracking,
			$operations,
			$browser,
			$display,
			null,
			static fn (): bool => false,
			null,
			null,
			null
		);

		$enable_nonce      = \RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'enable', 'plugin', 'example/example.php', 3 ) );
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
		self::assertTrue( ReleaseTrackingReadService::is_valid_branch_ref( 'release/1.0' ) );
		self::assertFalse( ReleaseTrackingReadService::is_valid_branch_ref( 'ghp_' . str_repeat( 'a', 36 ) ) );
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

	public function test_diagnostic_presenter_digest_missing_copy_reflects_invalid_or_required_digests(): void {
		$presenter = new ReleaseDiagnosticPresenter();

		self::assertSame(
			'The release ZIP has an invalid digest or is missing a required digest.',
			$presenter->diagnostic_message( 'release_unavailable', 'digest_missing' )
		);
		self::assertSame(
			'The release ZIP has an invalid digest or is missing a required digest. Publish a new release version with a valid ZIP digest, then check again.',
			$presenter->managed_inspection_rejection_message( 'digest_missing' )
		);
		self::assertSame(
			"Version v1.2.3 didn't pass its checks. Its published ZIP digest is invalid or missing where required, so Booster cannot verify it. No files were changed. Choose a different release, or use Branch.",
			$presenter->prospective_field_error_message( 'digest_missing', 'plugin', 'v1.2.3', false )
		);
		ob_start();
		$presenter->render_failure_help( 'release_unavailable', '', 'digest_missing' );
		$help = (string) ob_get_clean();
		self::assertStringContainsString( 'The release ZIP has an invalid digest or is missing a required digest.', $help );
		self::assertStringContainsString( 'Publish a new release version with a valid ZIP digest, then use Check releases.', $help );
	}

	public function test_diagnostic_presenter_compatibility_notices_show_required_vs_site_versions_and_fall_back_cleanly(): void {
		$presenter       = new ReleaseDiagnosticPresenter();
		$had_wp_version  = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp_version = $GLOBALS['wp_version'] ?? null;
		$site_php        = \RAN\Deployment\DeploymentOutcome::compatibility_versions()['site_php'];

		try {
			$GLOBALS['wp_version'] = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test fixture pins the simulated site WordPress version for compatibility copy assertions.

			self::assertSame(
				'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').',
				$presenter->diagnostic_message( 'release_unavailable', 'archive_php_requirement_incompatible', 'Requires PHP: 9.0' )
			);
			self::assertSame(
				'The release ZIP requires WordPress 7.4 (this site runs WordPress 6.7.2).',
				$presenter->diagnostic_message( 'archive_wordpress_requirement_incompatible', '', 'Requires at least: 7.4' )
			);
			self::assertSame(
				'The release ZIP requires WordPress 7.4 and PHP 9.0 (this site runs WordPress 6.7.2 and PHP ' . $site_php . ').',
				$presenter->diagnostic_message( 'package_compatibility_invalid', '', 'Requires PHP: 9.0, Requires at least: 7.4' )
			);
			self::assertSame(
				'The package requires PHP 9.0 (this site runs PHP ' . $site_php . ').',
				$presenter->diagnostic_message( 'installed_requirement_incompatible', '', 'Requires PHP: 9.0' )
			);
			self::assertSame(
				'The release ZIP requires a different PHP version.',
				$presenter->diagnostic_message( 'archive_php_requirement_incompatible', '', 'v1.2.3' )
			);

			self::assertSame(
				'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . '). Update the package’s Requires PHP header or upgrade PHP on this site, then check again.',
				$presenter->managed_inspection_rejection_message( 'archive_php_requirement_incompatible', '', 'Requires PHP: 9.0' )
			);
			self::assertSame(
				'The release ZIP requires WordPress 7.4 (this site runs WordPress 6.7.2). Update the package’s Requires at least header or upgrade WordPress on this site, then check again.',
				$presenter->managed_inspection_rejection_message( 'archive_wordpress_requirement_incompatible', '', 'Requires at least: 7.4' )
			);
			self::assertSame(
				'The release ZIP requires WordPress 7.4 and PHP 9.0 (this site runs WordPress 6.7.2 and PHP ' . $site_php . '). Adjust the package’s Requires at least or Requires PHP headers, or upgrade this site before checking again.',
				$presenter->managed_inspection_rejection_message( 'package_compatibility_invalid', '', 'Requires PHP: 9.0, Requires at least: 7.4' )
			);
			self::assertSame(
				'The published release requires a different PHP version than this site runs. Update the package’s Requires PHP header or upgrade PHP on this site, then check again.',
				$presenter->managed_inspection_rejection_message( 'archive_php_requirement_incompatible', '', '' )
			);

			self::assertSame(
				"Version v1.2.3 didn't pass its checks. The release ZIP requires PHP 9.0 (this site runs PHP " . $site_php . '). No files were changed. Choose a different release, or use Branch.',
				$presenter->prospective_field_error_message( 'archive_php_requirement_incompatible', 'plugin', 'v1.2.3', false, 'Requires PHP: 9.0' )
			);
			self::assertSame(
				"Version v1.2.3 didn't pass its checks. The release ZIP requires WordPress 7.4 and PHP 9.0 (this site runs WordPress 6.7.2 and PHP " . $site_php . '). No files were changed. Choose a different release.',
				$presenter->prospective_field_error_message( 'package_compatibility_invalid', 'plugin', 'v1.2.3', true, 'Requires PHP: 9.0, Requires at least: 7.4' )
			);
			self::assertSame(
				"Version v1.2.3 didn't pass its checks. The published release is not compatible with this WordPress site. No files were changed. Choose a different release, or use Branch.",
				$presenter->prospective_field_error_message( 'package_compatibility_invalid', 'plugin', 'v1.2.3', false, '' )
			);

			ob_start();
			$presenter->render_failure_help( 'archive_php_requirement_incompatible', '', '', 'Requires PHP: 9.0' );
			$help = (string) ob_get_clean();
			self::assertStringContainsString( 'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', $help );
		} finally {
			if ( $had_wp_version ) {
				$GLOBALS['wp_version'] = $prev_wp_version; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the prior WordPress version fixture after the test.
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}
}
