<?php
/**
 * Release readiness gate matrix, simultaneous failures, fail-closed codes, and tri-state automatic eligibility tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use RAN\AddOn\ReleaseTracking\{ReleaseTrackingEligibility, ReleaseTrackingPreflight, ReleaseTrackingStatus};
use RAN\Admin\PackageStatusProjection;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\Tests\Admin\Support\PackageStatusProjectionTestCase;

final class PackageReleaseReadinessProjectionTest extends PackageStatusProjectionTestCase {

	public function test_release_readiness_gates_for_package_switch_and_install_surfaces(): void {
		$plugin_gates    = array(
			array( 'repository_access', 'Repository access' ),
			array( 'installed_identity', 'Installed identity and Update URI' ),
			array( 'published_releases', 'Repository has published releases' ),
			array( 'single_zip', 'Latest release has one ZIP' ),
			array( 'zip_folder', 'ZIP folder matches this plugin' ),
			array( 'update_uri_header', 'Update URI header' ),
			array( 'version_header', 'Version header matches tag' ),
			array( 'site_compatibility', 'Compatible with this site' ),
		);
		$theme_gates     = $plugin_gates;
		$theme_gates[4]  = array( 'zip_folder', 'ZIP folder matches this theme' );
		$checked         = array_combine( array( 'id', 'status', 'reason', 'checked_at' ), array( 7, 'succeeded', 'no_newer_candidate', 1795000000 ) );
		$extract_summary = static fn ( array $gates ): array => array_map( static fn ( array $g ): array => array( $g['key'], $g['label'] ), $gates );

		foreach ( array(
			'plugin' => $plugin_gates,
			'theme'  => $theme_gates,
		) as $type => $expected ) {
			$status = $this->release_status( $type, 'plugin' === $type ? 'example/example.php' : 'example-theme' );
			foreach ( array( 'package_page', 'switch_panel' ) as $surface ) {
				$r = PackageStatusProjection::release_readiness( $surface, $type, $status->eligibility(), $status, $checked, DeploymentPolicy::MANUAL );
				self::assertSame( $expected, $extract_summary( $r['gates'] ), $surface . ' ' . $type );
				self::assertSame( array( 8, 8, true, '8 of 8 ready', 'stable', array(), 1795000000 ), array( $r['total_count'], $r['passed_count'], $r['is_ready'], $r['badge_label'], $r['badge_intent'], $r['warnings'], $r['checked_at'] ) );
			}
			$inst = PackageStatusProjection::release_readiness( 'install_form', $type, null, null, null, DeploymentPolicy::MANUAL, null, array( 'checked' => true ) );
			self::assertSame( array_values( array_filter( $expected, static fn ( array $item ): bool => 'installed_identity' !== $item[0] ) ), $extract_summary( $inst['gates'] ) );
			self::assertSame( array( 7, 7, true, '7 of 7 ready', 'stable' ), array( $inst['total_count'], $inst['passed_count'], $inst['is_ready'], $inst['badge_label'], $inst['badge_intent'] ) );
		}
	}

	public function test_blocking_gates_local_independence_and_simultaneous_group_six_failures(): void {
		$status = $this->release_status( 'plugin', 'example/example.php' );

		// Gate 1 failure: provider_access_reason detail preserved; credential link shown only when authorized; local Gate 2 stays ok; gates 3-8 pending.
		$credentials_url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
		$with_link       = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			array(
				'id'         => 1,
				'status'     => 'failed',
				'reason'     => 'credential_rejected',
				'checked_at' => 1795000000,
			),
			DeploymentPolicy::MANUAL,
			null,
			array(
				'provider_access_reason' => 'GitHub returned 401 Bad credentials.',
				'manage_credentials_url' => $credentials_url,
			)
		);
		self::assertSame(
			array( '1 of 8 ready', 'high', false, 'is-error', 'GitHub returned 401 Bad credentials.', 'Manage credentials', $credentials_url, 'is-ok' ),
			array(
				$with_link['badge_label'],
				$with_link['badge_intent'],
				$with_link['is_ready'],
				$with_link['gates'][0]['state'],
				$with_link['gates'][0]['message'],
				$with_link['gates'][0]['fix_label'],
				$with_link['gates'][0]['fix_url'],
				$with_link['gates'][1]['state'],
			)
		);
		for ( $i = 2; $i < 8; ++$i ) {
			self::assertSame( array( 'is-pending', 'Can\'t check until repository access is confirmed.' ), array( $with_link['gates'][ $i ]['state'], $with_link['gates'][ $i ]['message'] ) );
		}
		$no_link = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'                => true,
				'failure_reason'         => 'credential_rejected',
				'provider_access_reason' => 'GitHub returned 401 Bad credentials.',
				'manage_credentials_url' => null,
			)
		);
		self::assertSame( 'GitHub returned 401 Bad credentials.', $no_link['gates'][0]['message'] );
		self::assertNull( $no_link['gates'][0]['fix_url'] );
		self::assertNull( $no_link['gates'][0]['fix_label'] );

		// Blocking gates 3-5 pass earlier gates and name exact blocker downstream.
		foreach ( array(
			array( 2, 'published_releases', 'no_releases', null, 'Can\'t check until the repository has published releases.', '2 of 8 ready' ),
			array( 3, 'single_zip', 'package_asset_ambiguous', 'v1.4.0', 'Can\'t check until the release has one ZIP.', '3 of 8 ready' ),
			array( 4, 'zip_folder', 'release_identity_mismatch', 'wrong/wrong.php', 'Can\'t check until the ZIP folder matches this plugin.', '4 of 8 ready' ),
		) as list( $idx, $key, $reason, $detail, $blocked_msg, $badge ) ) {
			$ctx = array_filter( array_combine( array( 'checked', 'failure_reason', 'failure_detail' ), array( true, $reason, $detail ) ), static fn ( mixed $v ): bool => null !== $v );
			$r   = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, null, DeploymentPolicy::MANUAL, null, $ctx );
			self::assertSame( array( $badge, 'high', false, $key, 'is-error' ), array( $r['badge_label'], $r['badge_intent'], $r['is_ready'], $r['gates'][ $idx ]['key'], $r['gates'][ $idx ]['state'] ), $key );
			for ( $i = 0; $i < $idx; ++$i ) {
				self::assertSame( 'is-ok', $r['gates'][ $i ]['state'] );
			}
			for ( $i = $idx + 1; $i < 8; ++$i ) {
				self::assertSame( array( 'is-pending', $blocked_msg ), array( $r['gates'][ $i ]['state'], $r['gates'][ $i ]['message'] ) );
			}
		}

		// Local Gate 2 failure stays independent; install_form uses 7 gates.
		$local_fail = PackageStatusProjection::release_readiness( 'package_page', 'plugin', new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISSING_UPDATE_URI, 'https://github.com/owner/example', 'example' ), $status, null, DeploymentPolicy::MANUAL, null, array( 'checked' => true ) );
		self::assertSame( array( '7 of 8 ready', 'is-ok', 'is-error', 'is-ok' ), array( $local_fail['badge_label'], $local_fail['gates'][0]['state'], $local_fail['gates'][1]['state'], $local_fail['gates'][7]['state'] ) );
		$inst_fail = PackageStatusProjection::release_readiness( 'install_form', 'theme', null, null, null, DeploymentPolicy::MANUAL, null, array_combine( array( 'checked', 'failure_reason' ), array( true, 'release_identity_mismatch' ) ) );
		self::assertSame( array( '3 of 7 ready', 'Can\'t check until the ZIP folder matches this theme.' ), array( $inst_fail['badge_label'], $inst_fail['gates'][4]['message'] ) );

		// Simultaneous local + remote and Group 6 failures (with & without layout_verified, plus legacy single-code record).
		$both = PackageStatusProjection::release_readiness( 'package_page', 'plugin', new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISSING_UPDATE_URI, 'https://github.com/owner/example', 'example' ), $status, null, DeploymentPolicy::MANUAL, null, array_combine( array( 'checked', 'failure_reason', 'failure_reasons' ), array( true, 'package_asset_missing', array( 'package_asset_missing' ) ) ) );
		self::assertSame( array( '2 of 8 ready', 'is-error', 'is-error', 'is-pending' ), array( $both['badge_label'], $both['gates'][1]['state'], $both['gates'][3]['state'], $both['gates'][4]['state'] ) );

		$g6 = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, null, DeploymentPolicy::MANUAL, null, array_combine( array( 'checked', 'failure_reason', 'failure_reasons' ), array( true, 'package_update_uri_invalid', array( 'package_update_uri_invalid', 'release_version_mismatch', 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ) ) ) );
		self::assertSame( array( '4 of 8 ready', 'is-pending', 'is-error', 'is-error', 'is-error', 'The release ZIP requires a different WordPress and PHP version.' ), array( $g6['badge_label'], $g6['gates'][4]['state'], $g6['gates'][5]['state'], $g6['gates'][6]['state'], $g6['gates'][7]['state'], $g6['gates'][7]['message'] ) );

		$verified_layout = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, null, DeploymentPolicy::MANUAL, null, array_combine( array( 'checked', 'layout_verified', 'failure_reason', 'failure_reasons' ), array( true, true, 'package_update_uri_invalid', array( 'package_update_uri_invalid' ) ) ) );
		self::assertSame( array( '7 of 8 ready', 'is-ok', 'is-error' ), array( $verified_layout['badge_label'], $verified_layout['gates'][4]['state'], $verified_layout['gates'][5]['state'] ) );

		$legacy = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, array_combine( array( 'id', 'status', 'reason', 'checked_at' ), array( 15, 'rejected', 'release_version_mismatch', 1795000000 ) ), DeploymentPolicy::MANUAL );
		self::assertSame( array( '6 of 8 ready', 'is-pending', 'is-ok', 'is-error', 'is-ok' ), array( $legacy['badge_label'], $legacy['gates'][4]['state'], $legacy['gates'][5]['state'], $legacy['gates'][6]['state'], $legacy['gates'][7]['state'] ) );
	}

	public function test_fail_closed_codes_and_generic_preflight_reason_unwrapping(): void {
		$checked = array_combine( array( 'id', 'status', 'reason', 'checked_at' ), array( 11, 'succeeded', 'no_newer_candidate', 1795000000 ) );
		$status  = static fn ( string $code, ?ReleaseTrackingPreflight $pf = null ): ReleaseTrackingStatus => new ReleaseTrackingStatus( 'plugin', 'example/example.php', 'release_asset', 3, 'repo-example', 'manual', new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/owner/example', 'example' ), $pf, 'example', '1.0.0', '2.0.0', false, '2026-07-24T20:00:00+00:00', '', $code, 'stable' );

		foreach ( array(
			'github_updater_installed_header_invalid'   => 'The installed package header is invalid or unreadable.',
			'github_updater_installed_header_ambiguous' => 'The installed package contains more than one possible WordPress package header.',
		) as $code => $msg ) {
			$s = $status( $code );
			$r = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $s->eligibility(), $s, $checked, DeploymentPolicy::MANUAL );
			self::assertSame( array( false, '7 of 8 ready', 'high', 'is-error', $msg ), array( $r['is_ready'], $r['badge_label'], $r['badge_intent'], $r['gates'][1]['state'], $r['gates'][1]['message'] ), $code );
		}

		foreach ( array(
			'github_updater_status_unavailable' => array( 'is-warning', 'medium' ),
			'target_is_working_copy'            => array( 'is-error', 'high' ),
			'outcome_uncertain'                 => array( 'is-warning', 'medium' ),
			'remote_release_changed'            => array( 'is-warning', 'medium' ),
			'release_changed'                   => array( 'is-warning', 'medium' ),
			'synthetic_future_failure_code'     => array( 'is-warning', 'medium' ),
		) as $code => list( $state, $intent ) ) {
			$s = $status( $code );
			$r = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $s->eligibility(), $s, $checked, DeploymentPolicy::MANUAL );
			self::assertSame( array( false, '1 of 8 ready', $intent, $state, 'is-ok', 'is-pending' ), array( $r['is_ready'], $r['badge_label'], $r['badge_intent'], $r['gates'][0]['state'], $r['gates'][1]['state'], $r['gates'][2]['state'] ), $code );
		}

		foreach ( array(
			array( 'release_unavailable', 'release_version_mismatch', '6 of 8 ready', array( 'is-ok', 'is-error', 'is-ok' ) ),
			array( 'release_unavailable', 'package_header_missing', '4 of 8 ready', array( 'is-pending', 'is-error', 'is-pending' ) ),
			array( 'release_unavailable', 'package_header_invalid', '4 of 8 ready', array( 'is-pending', 'is-error', 'is-pending' ) ),
			array( 'release_unavailable', 'package_header_ambiguous', '4 of 8 ready', array( 'is-pending', 'is-error', 'is-pending' ) ),
			array( 'invalid_release_assets', 'package_update_uri_missing', '4 of 8 ready', array( 'is-error', 'is-pending', 'is-pending' ) ),
			array( 'invalid_release_assets', 'package_update_uri_invalid', '6 of 8 ready', array( 'is-error', 'is-ok', 'is-ok' ) ),
			array( 'invalid_release_assets', 'release_version_invalid', '6 of 8 ready', array( 'is-ok', 'is-error', 'is-ok' ) ),
			array( 'invalid_release_assets', 'package_compatibility_invalid', '6 of 8 ready', array( 'is-ok', 'is-ok', 'is-error' ) ),
		) as list( $code, $reason, $badge, $g6_states ) ) {
			$pf = new ReleaseTrackingPreflight( $code, 'example', '2.0.0', 'https://github.com/owner/example/releases/tag/v2.0.0', 'v2.0.0', '1.9.0', 'invalid', $reason );
			$s  = $status( $code, $pf );
			$r  = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $s->eligibility(), $s, $checked, DeploymentPolicy::MANUAL );
			self::assertSame( array( false, $badge, 'is-pending', $g6_states[0], $g6_states[1], $g6_states[2] ), array( $r['is_ready'], $r['badge_label'], $r['gates'][4]['state'], $r['gates'][5]['state'], $r['gates'][6]['state'], $r['gates'][7]['state'] ), $code . ':' . $reason );
		}
	}

	public function test_tri_state_automatic_eligibility_agrees_with_updater_and_readiness_warnings(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/runtime.php';
		foreach ( array(
			array( true, true, true, 'eligible' ),
			array( false, true, false, 'not_immutable' ),
			array( true, false, true, 'eligible' ),
			array( false, false, false, 'not_immutable' ),
			array( false, null, false, 'not_immutable' ),
			array( null, false, null, 'unknown' ),
			array( null, null, null, 'unknown' ),
			array( true, null, null, 'unknown' ),
			array( null, true, null, 'unknown' ),
		) as list( $imm, $prov, $eligible, $reason ) ) {
			$updater = \RAN\WPReleaseUpdater\V1\Contract\AutomaticEligibility::evaluate( $imm, $prov );
			$verdict = PackageStatusProjection::release_automatic_eligibility( $imm, $prov );
			self::assertSame( array( $eligible, $reason, $updater['reason'], $updater['eligible'] ), array( $verdict['eligible'], $verdict['reason'], $verdict['reason'], true === $verdict['eligible'] ) );
			$warn = PackageStatusProjection::release_not_immutable_warning( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, $imm, $prov, '1.2.3' );
			if ( 'not_immutable' === $reason ) {
				self::assertSame( 'Automatic won\'t install 1.2.3: the release isn\'t immutable.', $warn['message'] ?? null );
				self::assertSame( PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL, $warn['docs_url'] ?? null );
			} else {
				self::assertNull( $warn );
			}
		}

		$empty = PackageStatusProjection::release_not_immutable_warning( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, false, true, '' );
		self::assertSame( array( 'Automatic won\'t install this release: the release isn\'t immutable.', true ), array( $empty['message'] ?? null, $empty['docs_external'] ?? null ) );
		$bb = PackageStatusProjection::release_not_immutable_warning( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, false, false, '1.2.3', 'bb' );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates', (string) ( $bb['docs_url'] ?? '' ) );
		self::assertFalse( $bb['docs_external'] ?? true );

		// Warnings keep badge amber on package_page/install_form and never appear on switch_panel/Manual/Disabled/null/true.
		$status  = $this->release_status( 'plugin', 'example/example.php' );
		$checked = array_combine( array( 'id', 'status', 'reason', 'checked_at' ), array( 9, 'succeeded', 'no_newer_candidate', 1795000000 ) );
		$warned  = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, $checked, DeploymentPolicy::AUTOMATIC, false );
		self::assertSame( array( '8 of 8 ready', 'medium', false, 'release_not_immutable' ), array( $warned['badge_label'], $warned['badge_intent'], $warned['is_ready'], $warned['warnings'][0]['key'] ?? null ) );
		$prov_eligible = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, $checked, DeploymentPolicy::AUTOMATIC, null, array_combine( array( 'publication_immutable', 'provenance_verified', 'release_version' ), array( true, false, 'v2.0.0' ) ) );
		self::assertSame( array( array(), true, 'stable' ), array( $prov_eligible['warnings'], $prov_eligible['is_ready'], $prov_eligible['badge_intent'] ) );
		$inst_warn = PackageStatusProjection::release_readiness( 'install_form', 'plugin', null, null, null, DeploymentPolicy::AUTOMATIC, false, array( 'checked' => true ) );
		self::assertSame( array( '7 of 7 ready', 'medium', false ), array( $inst_warn['badge_label'], $inst_warn['badge_intent'], $inst_warn['is_ready'] ) );
		foreach ( array( array( 'switch_panel', DeploymentPolicy::AUTOMATIC, false ), array( 'package_page', DeploymentPolicy::MANUAL, false ), array( 'package_page', DeploymentPolicy::DISABLED, false ), array( 'package_page', DeploymentPolicy::AUTOMATIC, null ), array( 'package_page', DeploymentPolicy::AUTOMATIC, true ) ) as list( $surface, $policy, $imm ) ) {
			$clean = PackageStatusProjection::release_readiness( $surface, 'plugin', $status->eligibility(), $status, $checked, $policy, $imm );
			self::assertSame( array( array(), true, 'stable' ), array( $clean['warnings'], $clean['is_ready'], $clean['badge_intent'] ) );
		}
	}

	public function test_package_page_checked_through_single_zip_counts_four_metadata_gates_and_preserves_zip_failures(): void {
		$status  = $this->release_status( 'plugin', 'example/example.php' );
		$checked = array(
			'id'         => 21,
			'status'     => 'succeeded',
			'reason'     => 'no_newer_candidate',
			'checked_at' => 1795000000,
		);
		$ctx     = array( 'checked_through' => 'single_zip' );

		$ready = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, $checked, DeploymentPolicy::MANUAL, null, $ctx );
		self::assertSame(
			array( 'repository_access', 'installed_identity', 'published_releases', 'single_zip' ),
			array_column( $ready['gates'], 'key' )
		);
		self::assertSame( array( 4, 4, true, '4 of 4 ready', 'stable' ), array( $ready['passed_count'], $ready['total_count'], $ready['is_ready'], $ready['badge_label'], $ready['badge_intent'] ) );

		$unchecked = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, null, DeploymentPolicy::MANUAL, null, $ctx );
		self::assertSame( array( 1, 4, false, '1 of 4 ready', 'medium' ), array( $unchecked['passed_count'], $unchecked['total_count'], $unchecked['is_ready'], $unchecked['badge_label'], $unchecked['badge_intent'] ) );

		$meta_fail = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			$ctx + array(
				'checked'        => true,
				'failure_reason' => 'package_asset_missing',
			)
		);
		self::assertSame( array( 3, 4, false, '3 of 4 ready', 'high' ), array( $meta_fail['passed_count'], $meta_fail['total_count'], $meta_fail['is_ready'], $meta_fail['badge_label'], $meta_fail['badge_intent'] ) );

		$zip_folder_fail = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			$ctx + array(
				'checked'        => true,
				'failure_reason' => 'release_identity_mismatch',
			)
		);
		self::assertSame(
			array( 'repository_access', 'installed_identity', 'published_releases', 'single_zip', 'zip_folder' ),
			array_column( $zip_folder_fail['gates'], 'key' )
		);
		self::assertSame( array( 4, 5, false, '4 of 5 ready', 'high', 'is-error' ), array( $zip_folder_fail['passed_count'], $zip_folder_fail['total_count'], $zip_folder_fail['is_ready'], $zip_folder_fail['badge_label'], $zip_folder_fail['badge_intent'], $zip_folder_fail['gates'][4]['state'] ) );

		$header_fail = PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			$ctx + array(
				'checked'         => true,
				'failure_reason'  => 'package_update_uri_invalid',
				'failure_reasons' => array( 'package_update_uri_invalid', 'release_version_mismatch', 'archive_php_requirement_incompatible' ),
			)
		);
		self::assertSame(
			array( 'repository_access', 'installed_identity', 'published_releases', 'single_zip', 'update_uri_header', 'version_header', 'site_compatibility' ),
			array_column( $header_fail['gates'], 'key' )
		);
		self::assertSame( array( 4, 7, false, '4 of 7 ready', 'high' ), array( $header_fail['passed_count'], $header_fail['total_count'], $header_fail['is_ready'], $header_fail['badge_label'], $header_fail['badge_intent'] ) );

		$warned = PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, $checked, DeploymentPolicy::AUTOMATIC, false, $ctx );
		self::assertSame( array( 4, 4, false, '4 of 4 ready', 'medium', 'release_not_immutable' ), array( $warned['passed_count'], $warned['total_count'], $warned['is_ready'], $warned['badge_label'], $warned['badge_intent'], $warned['warnings'][0]['key'] ?? null ) );
	}
}
