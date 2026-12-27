<?php
/**
 * Focused tests for failure help documentation anchor selection, omission, and recovery guidance.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ReleaseManagement\ReleaseDiagnosticPresenter;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;

/** Verifies release failure help links only open matching Documentation articles and omit links when none applies. */
final class ReleaseDiagnosticDocsAnchorTest extends TestCase {
	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
	}

	#[DataProvider( 'failure_help_anchor_cases' )]
	public function test_render_failure_help_links_only_matching_documentation_articles(
		string $code,
		string $reason,
		?string $expected_anchor,
		string $expected_panel
	): void {
		$presenter = new ReleaseDiagnosticPresenter();
		ob_start();
		$presenter->render_failure_help( $code, '', $reason );
		$html = (string) ob_get_clean();

		self::assertStringContainsString(
			'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=' . $expected_panel . '"',
			$html
		);
		self::assertStringContainsString( '<code>' . $code . '</code>', $html );

		if ( null === $expected_anchor ) {
			self::assertStringNotContainsString( 'Read documentation', $html );
			self::assertStringNotContainsString( 'tab=documentation', $html );
			self::assertStringNotContainsString( 'ran-booster-release-requirements', $html );
			self::assertStringNotContainsString( ' · ', $html );
			self::assertStringNotContainsString( 'href=""', $html );
			return;
		}

		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=documentation#' . $expected_anchor . '">Read documentation</a>',
			$html
		);
		self::assertStringContainsString( '<span aria-hidden="true"> · </span>', $html );
	}

	/** @return array<string, array{string, string, ?string, string}> */
	public static function failure_help_anchor_cases(): array {
		return array(
			'working copy'                       => array( 'target_is_working_copy', '', 'ran-booster-working-copies', 'logging' ),
			'update already running'             => array( 'operation_in_progress', '', null, 'logging' ),
			'lock unavailable'                   => array( 'lock_unavailable', '', null, 'logging' ),
			'runtime busy'                       => array( 'runtime_busy', '', null, 'logging' ),
			'preflight busy'                     => array( 'preflight_unavailable', 'operation_in_progress', null, 'logging' ),
			'policy block'                       => array( 'policy_blocked', '', null, 'logging' ),
			'archive target policy invalid'      => array( 'archive_target_policy_invalid', '', null, 'logging' ),
			'policy disabled'                    => array( 'policy_disabled', '', null, 'logging' ),
			'policy forced off'                  => array( 'policy_forced_off', '', null, 'logging' ),
			'unconfirmed install result'         => array( 'unverified_install_result', '', 'ran-booster-deployment-recovery', 'logging' ),
			'unconfirmed outcome uncertain'      => array( 'outcome_uncertain', '', 'ran-booster-deployment-recovery', 'logging' ),
			'unconfirmed descriptor rejected'    => array( 'descriptor_admission_rejected', '', 'ran-booster-deployment-recovery', 'logging' ),
			'unconfirmed runtime liveness lost'  => array( 'runtime_liveness_lost', '', 'ran-booster-deployment-recovery', 'logging' ),
			'maintenance active'                 => array( 'maintenance_active', '', 'ran-booster-deployment-recovery', 'logging' ),
			'unrecognized failure code'          => array( 'unrecognized_release_failure_code', '', null, 'logging' ),
			'transient download failure'         => array( 'acquisition_failed', '', null, 'logging' ),
			'release changed mid-flight'         => array( 'remote_release_changed', '', null, 'logging' ),
			'preflight rate limited'             => array( 'preflight_unavailable', 'rate_limited', null, 'logging' ),
			'no eligible releases skipped'       => array( 'release_unavailable', 'no_releases', 'ran-booster-skipped-releases', 'logging' ),
			'release digest missing'             => array( 'release_unavailable', 'digest_missing', null, 'logging' ),
			'standalone digest missing'          => array( 'digest_missing', '', null, 'logging' ),
			'release package type mismatch'      => array( 'release_unavailable', 'package_type_mismatch', null, 'logging' ),
			'standalone package type mismatch'   => array( 'package_type_mismatch', '', null, 'logging' ),
			'release asset missing'              => array( 'release_unavailable', 'package_asset_missing', 'ran-booster-release-requirements', 'logging' ),
			'release php requirement mismatch'   => array( 'release_unavailable', 'archive_php_requirement_incompatible', 'ran-booster-release-requirements', 'logging' ),
			'release wp requirement mismatch'    => array( 'release_unavailable', 'archive_wordpress_requirement_incompatible', 'ran-booster-release-requirements', 'logging' ),
			'package compatibility invalid'      => array( 'package_compatibility_invalid', '', 'ran-booster-release-requirements', 'logging' ),
			'release compatibility invalid'      => array( 'release_unavailable', 'package_compatibility_invalid', 'ran-booster-release-requirements', 'logging' ),
			'release compatibility missing'      => array( 'release_unavailable', 'package_compatibility_missing', 'ran-booster-release-requirements', 'logging' ),
			'release download size mismatch'     => array( 'release_unavailable', 'download_size_mismatch', 'ran-booster-release-requirements', 'logging' ),
			'release duplicate archive entry'    => array( 'release_unavailable', 'package_archive_entry_duplicate', 'ran-booster-release-requirements', 'logging' ),
			'release zip extension unavailable'  => array( 'release_unavailable', 'package_zip_extension_unavailable', 'ran-booster-requirements', 'installation' ),
			'release unavailable self reason'    => array( 'release_unavailable', 'release_unavailable', null, 'logging' ),
			'release unavailable unknown reason' => array( 'release_unavailable', 'unexpected_reason', null, 'logging' ),
			'missing update uri header'          => array( 'package_update_uri_missing', '', 'ran-booster-release-requirements', 'logging' ),
			'installed file missing'             => array( 'installed_file_missing', '', 'ran-booster-package-requirements', 'logging' ),
			'protocol conflict runtime'          => array( 'github_updater_protocol_conflict_inactive', '', 'ran-booster-release-runtime', 'installation' ),
			'unrelated provider code invalid'    => array( 'github_updater_provider_code_invalid', '', null, 'logging' ),
			'unrelated release channel invalid'  => array( 'github_updater_release_channel_invalid', '', null, 'logging' ),
			'unrelated update policy invalid'    => array( 'github_updater_update_policy_invalid', '', null, 'logging' ),
			'unrelated credential resolver'      => array( 'github_updater_credential_resolver_invalid', '', null, 'logging' ),
			'unrelated unsupported provider'     => array( 'github_updater_unsupported_provider', '', null, 'logging' ),
			'unrelated target conflict'          => array( 'github_updater_target_declaration_conflict', '', null, 'logging' ),
			'unrelated target composition'       => array( 'github_updater_target_composition_failed', '', null, 'logging' ),
		);
	}
}
