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
			'unrecognized failure code'          => array( 'unrecognized_release_failure_code', '', null, 'logging' ),
			'transient download failure'         => array( 'acquisition_failed', '', null, 'logging' ),
			'release changed mid-flight'         => array( 'remote_release_changed', '', null, 'logging' ),
			'preflight rate limited'             => array( 'preflight_unavailable', 'rate_limited', null, 'logging' ),
			'no eligible releases skipped'       => array( 'release_unavailable', 'no_releases', 'ran-booster-skipped-releases', 'logging' ),
			'release digest missing'             => array( 'release_unavailable', 'digest_missing', 'ran-booster-release-requirements', 'logging' ),
			'release php requirement mismatch'   => array( 'release_unavailable', 'archive_php_requirement_incompatible', 'ran-booster-requirements', 'installation' ),
			'release unavailable unknown reason' => array( 'release_unavailable', 'unexpected_reason', null, 'logging' ),
			'missing update uri header'          => array( 'package_update_uri_missing', '', 'ran-booster-release-requirements', 'logging' ),
			'installed file missing'             => array( 'installed_file_missing', '', 'ran-booster-package-requirements', 'logging' ),
			'protocol conflict runtime'          => array( 'github_updater_protocol_conflict_inactive', '', 'ran-booster-release-runtime', 'installation' ),
		);
	}
}
