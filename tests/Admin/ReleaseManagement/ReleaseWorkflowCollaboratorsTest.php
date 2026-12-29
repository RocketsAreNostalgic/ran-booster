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
use RAN\Deployment\DeploymentOutcome;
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

	public function test_switch_check_controller_and_status_notice_forward_validated_compatibility_versions(): void {
		$status   = ReleaseManagementFixture::status( source: 'branch', revision: 3, installed_version: '1.0.0' );
		$tracking = new ReleaseTrackingFacadeDouble( $status );
		$site_php = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$display  = new ReleaseManagementDisplay();
		$had_wp   = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp  = $GLOBALS['wp_version'] ?? null;

		$controller = new ReleaseSwitchWorkflowController(
			$tracking,
			new ReleaseTrackingOperations( $tracking ),
			new ManagedReleaseBrowserOperations( $tracking ),
			$display,
			null,
			static fn (): bool => false,
			null,
			null,
			null
		);
		$nonce      = \RAN\Admin\ReleaseManagement\wp_create_nonce( $tracking->nonce_action( 'preflight', 'plugin', 'example/example.php', 3, 'stable' ) );
		$run_check  = static function ( array $override ) use ( $tracking, $controller, $nonce ): string {
			$tracking->switch_check_result = array_merge(
				array(
					'successful'             => true,
					'code'                   => 'checked',
					'checked'                => true,
					'checked_at'             => 1796212800,
					'channel'                => 'stable',
					'cooldown_active'        => false,
					'release_tag'            => 'v2.0.0',
					'release_version'        => '2.0.0',
					'failure_code'           => '',
					'failure_reason'         => 'archive_php_requirement_incompatible',
					'failure_reasons'        => array( 'archive_php_requirement_incompatible' ),
					'failure_detail'         => 'v2.0.0',
					'provider_access_reason' => null,
					'provider_code'          => 'gh',
				),
				$override
			);
			$response                      = $controller->process_switch_check_request(
				array(
					'expected_type'            => 'plugin',
					'expected_identifier'      => 'example/example.php',
					'expected_source_revision' => '3',
					'release_channel'          => 'stable',
					'_wpnonce'                 => $nonce,
				)
			);
			$gates                         = is_array( $response['data']['record']['gates'] ?? null ) ? $response['data']['record']['gates'] : array();
			foreach ( $gates as $gate ) {
				if ( 'site_compatibility' === ( $gate['key'] ?? null ) ) {
					return (string) ( $gate['message'] ?? '' );
				}
			}
			return '';
		};

		try {
			$GLOBALS['wp_version'] = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated site WordPress version for switch readiness assertions.

			self::assertSame(
				'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').',
				$run_check( array( 'requires_php' => '9.0' ) )
			);
			self::assertSame(
				'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2).',
				$run_check(
					array(
						'failure_reason'     => 'archive_wordpress_requirement_incompatible',
						'failure_reasons'    => array( 'archive_wordpress_requirement_incompatible' ),
						'requires_wordpress' => '9.9',
					)
				)
			);
			self::assertSame(
				'The release ZIP requires a different PHP version.',
				$run_check( array( 'requires_php' => '9.0-visit.evil.example' ) )
			);

			$presenter = new ReleaseDiagnosticPresenter();
			self::assertSame(
				'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').',
				$presenter->diagnostic_message( 'release_unavailable', 'archive_php_requirement_incompatible', 'php:9.0' )
			);
			self::assertSame(
				'The release ZIP requires a different PHP version.',
				$presenter->diagnostic_message( 'archive_php_requirement_incompatible', '', 'v2.0.0' )
			);
			self::assertSame(
				'The installed package requires WordPress 9.9 (this site runs WordPress 6.7.2). The installed package requires PHP 9.0 (this site runs PHP ' . $site_php . ').',
				$presenter->diagnostic_message( 'github_updater_installed_requirement_incompatible', '', 'php:9.0,wp:9.9' )
			);
			self::assertSame(
				'This site does not meet the PHP or WordPress version required by the installed package header.',
				$presenter->diagnostic_message( 'github_updater_installed_requirement_incompatible' )
			);
		} finally {
			if ( $had_wp ) {
				$GLOBALS['wp_version'] = $prev_wp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores prior WordPress version fixture.
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}

	public function test_diagnostic_presenter_maps_all_updater_codes_and_rejection_reasons_without_generic_fallback(): void {
		$presenter   = new ReleaseDiagnosticPresenter();
		$generic     = 'Published release status needs attention.';
		$generic_op  = 'The published release operation could not be completed.';
		$render_help = static function ( string $code, string $reason = '', string $detail = '' ) use ( $presenter ): string {
			ob_start();
			$presenter->render_failure_help( $code, '', $reason, $detail );
			return (string) ob_get_clean();
		};

		// 1. All 35 GitHub updater codes map to specific copy with expected documentation anchor and troubleshooting panel.
		$github_buckets = array(
			'ran-booster-release-requirements|logging' => array( 'github_updater_declaration_invalid', 'github_updater_repository_locator_invalid', 'github_updater_repository_identity_invalid', 'github_updater_maximum_artifact_bytes_invalid', 'github_updater_installed_header_missing', 'github_updater_installed_header_ambiguous', 'github_updater_installed_header_invalid', 'github_updater_installed_update_uri_mismatch', 'github_updater_release_incompatible' ),
			'ran-booster-package-requirements|logging' => array( 'github_updater_installed_file_invalid', 'github_updater_installed_file_missing', 'github_updater_installed_file_unreadable', 'github_updater_installed_file_not_regular', 'github_updater_installed_file_symlink', 'github_updater_installed_file_outside_root', 'github_updater_installed_file_root_ambiguous', 'github_updater_installed_file_changed', 'github_updater_plugin_root_level_unsupported', 'github_updater_theme_header_file_invalid', 'github_updater_theme_nested_identity_unsupported' ),
			'|logging'                                 => array( 'github_updater_provider_code_invalid', 'github_updater_release_channel_invalid', 'github_updater_update_policy_invalid', 'github_updater_credential_resolver_invalid', 'github_updater_unsupported_provider', 'github_updater_target_declaration_conflict', 'github_updater_target_composition_failed' ),
			'ran-booster-requirements|installation'    => array( 'github_updater_installed_requirement_incompatible' ),
			'ran-booster-release-runtime|installation' => array( 'github_updater_activation_boundary_missed', 'github_updater_runtime_environment_invalid', 'github_updater_runtime_selection_inactive', 'github_updater_runtime_load_failed', 'github_updater_runtime_handoff_invalid', 'github_updater_protocol_conflict_inactive', 'github_updater_status_unavailable' ),
		);
		$github_checked = 0;
		foreach ( $github_buckets as $spec => $codes ) {
			list( $anchor, $panel ) = explode( '|', $spec );
			foreach ( $codes as $code ) {
				++$github_checked;
				self::assertNotSame( $generic, $presenter->diagnostic_message( $code ), $code );
				$help = $render_help( $code );
				self::assertStringNotContainsString( 'Ask the site administrator', $help, $code );
				self::assertStringContainsString( 'tab=troubleshooting&amp;panel=' . $panel, $help, $code );
				self::assertSame( '' !== $anchor, str_contains( $help, 'tab=documentation#' . $anchor ), $code );
			}
		}
		self::assertSame( 35, $github_checked );

		// 2. All 48 native updater failure codes avoid generic fallback; uncertain codes never advise retry.
		$native_codes = array( 'acquisition_failed', 'acquisition_identity_invalid', 'archive_changed_before_extraction', 'archive_encrypted', 'archive_entry_limit', 'archive_entry_unreadable', 'archive_file_identity_mismatch', 'archive_header_duplicate', 'archive_header_missing', 'archive_header_unreadable', 'archive_metadata_identity_mismatch', 'archive_path_duplicate', 'archive_path_unsafe', 'archive_php_requirement_incompatible', 'archive_root_mismatch', 'archive_size_limit', 'archive_target_policy_invalid', 'archive_unreadable', 'archive_update_uri_mismatch', 'archive_version_mismatch', 'archive_wordpress_requirement_incompatible', 'archive_zip_extension_unavailable', 'binding_fence_lost', 'descriptor_admission_rejected', 'download_digest_mismatch', 'download_size_mismatch', 'installed_file_changed', 'installed_file_missing', 'installed_file_not_regular', 'installed_file_outside_root', 'installed_file_symlink', 'installed_file_unreadable', 'installed_header_ambiguous', 'installed_header_invalid', 'installed_header_missing', 'installed_requirement_incompatible', 'installed_update_uri_mismatch', 'outcome_uncertain', 'policy_blocked', 'remote_release_changed', 'runtime_liveness_lost', 'runtime_package_identity_invalid', 'staged_package_identity_invalid', 'target_is_working_copy', 'unverified_install_result', 'unverified_pre_download', 'unverified_pre_download_result', 'unverified_pre_install' );
		self::assertCount( 48, $native_codes );
		foreach ( $native_codes as $code ) {
			self::assertNotSame( $generic, $presenter->diagnostic_message( $code ), $code );
			self::assertNotSame( $generic_op, $presenter->result_message( $code, false, 'plugin', 'stable', null ), $code );
		}
		self::assertSame( DeploymentOutcome::message_for_code( 'restoration_uncertain' ), $presenter->diagnostic_message( 'outcome_uncertain' ) );
		foreach ( array( 'outcome_uncertain', 'runtime_liveness_lost', 'descriptor_admission_rejected', 'unverified_install_result' ) as $uncertain ) {
			$help = $render_help( $uncertain );
			self::assertStringContainsString( 'Booster could not verify the final package state after the deployment.', $help, $uncertain );
			self::assertStringContainsString( 'tab=documentation#ran-booster-deployment-recovery', $help, $uncertain );
			self::assertStringNotContainsString( 'then retry', strtolower( $help ), $uncertain );
		}

		// 3. All 20 GitHub rejection reasons map to distinct non-generic copy and remedies; archive remedies never suggest re-upload.
		$reasons  = array( 'digest_missing', 'download_digest_mismatch', 'package_asset_missing', 'package_asset_ambiguous', 'package_type_mismatch', 'package_header_missing', 'package_header_invalid', 'package_header_ambiguous', 'release_version_mismatch', 'release_version_invalid', 'package_update_uri_missing', 'package_update_uri_invalid', 'package_compatibility_invalid', 'package_archive_too_large', 'package_archive_size_invalid', 'package_archive_unreadable', 'package_archive_entry_limit', 'package_archive_path_unsafe', 'package_archive_path_duplicate', 'package_archive_root_invalid' );
		$messages = array();
		$remedies = array();
		foreach ( $reasons as $reason ) {
			$msg = $presenter->preflight_failure_message( 'release_unavailable', $reason, '' );
			self::assertNotSame( 'Booster could not confirm an eligible published release for this track.', $msg, $reason );
			self::assertNotSame( 'A published release was found, but it does not have exactly one package ZIP, or its header or Update URI does not match.', $msg, $reason );
			$help = $render_help( 'release_unavailable', $reason, 'v2.0.0' );
			self::assertSame( 1, preg_match( '/<strong>What to do:<\/strong>\s*([^<]+)<\/p>/', $help, $m ), $reason );
			$messages[ $reason ] = $msg;
			$remedies[ $reason ] = trim( html_entity_decode( $m[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}
		self::assertCount( 20, array_unique( $messages ) );
		self::assertCount( 20, array_unique( $remedies ) );
		foreach ( array( 'digest_missing', 'download_digest_mismatch', 'package_asset_missing', 'package_asset_ambiguous', 'package_type_mismatch', 'package_archive_unreadable', 'package_archive_size_invalid', 'package_archive_too_large', 'package_archive_path_unsafe', 'package_archive_path_duplicate', 'package_archive_root_invalid', 'package_archive_entry_limit' ) as $archive_reason ) {
			self::assertStringNotContainsString( 're-upload', strtolower( $remedies[ $archive_reason ] ?? '' ), $archive_reason );
			$inspection = strtolower( $presenter->managed_inspection_rejection_message( $archive_reason ) );
			self::assertStringContainsString( 'publish a new release version', $inspection, $archive_reason );
			self::assertStringNotContainsString( 're-upload', $inspection, $archive_reason );
		}
	}
}
