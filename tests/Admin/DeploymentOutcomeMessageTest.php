<?php
/**
 * Unit tests for closed deployment and Activity outcome copy formatting.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentState;


require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class DeploymentOutcomeMessageTest extends TestCase {

	public function test_only_a_failed_run_the_pause_refused_displays_as_skipped(): void {
		self::assertSame( 'skipped', DeploymentOutcome::display_state( 'failed', DeploymentOutcome::CODE_SOURCE_PAUSED ) );
		self::assertSame( 'failed', DeploymentOutcome::display_state( 'failed', DeploymentOutcome::CODE_POLICY_BLOCKED ) );
		self::assertSame( 'failed', DeploymentOutcome::display_state( 'failed', null ) );
		self::assertSame( 'needs_attention', DeploymentOutcome::display_state( 'needs_attention', DeploymentOutcome::CODE_SOURCE_PAUSED ) );
		self::assertSame( 'queued', DeploymentOutcome::display_state( 'queued', null ) );
	}

	public function test_only_a_terminal_pre_fence_working_copy_fact_refines_policy_copy(): void {
		$facts = array(
			'branch_refusal'                 => 'target_is_working_copy',
			'deployment_attempt_id'          => 17,
			'deployment_source'              => 'manual',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'policy_blocked',
			'deployment_mutation_started_at' => null,
		);
		$copy  = 'This package is a version-controlled working copy, so the update was blocked; update it through its version-control workflow.';
		self::assertSame( $copy, DeploymentOutcome::message_for_code( 'policy_blocked', wp_json_encode( $facts ) ) );
		self::assertSame( $copy, DeploymentOutcome::message_for_code( 'target_is_working_copy' ) );
		$generic = DeploymentOutcome::message_for_code( 'policy_blocked' );
		foreach ( array(
			array( 'branch_refusal' => 'future_reason' ),
			array( 'branch_refusal' => true ),
			array( 'branch_refusal' => 'target_is_working_copy password=canary' ),
			array( 'deployment_state' => 'succeeded' ),
			array( 'deployment_outcome' => 'deployed' ),
			array( 'deployment_mutation_started_at' => '2026-11-17 00:00:00' ),
			array( 'deployment_attempt_id' => '17' ),
			array( 'deployment_source' => 'unknown' ),
			array( 'deployment_settled_by' => 'runner_throw' ),
			array( 'deployment_resolved_by' => 7 ),
		) as $invalid ) {
			self::assertSame( $generic, DeploymentOutcome::message_for_code( 'policy_blocked', wp_json_encode( array_replace( $facts, $invalid ) ) ) );
		}
		unset( $facts['deployment_mutation_started_at'] );
		foreach ( array( wp_json_encode( $facts ), null, false, array(), '{invalid', '[]', str_repeat( 'x', 4097 ) ) as $invalid ) {
			self::assertSame( $generic, DeploymentOutcome::message_for_code( 'policy_blocked', $invalid ) );
		}
		self::assertSame( DeploymentOutcome::message_for_code( 'deployed' ), DeploymentOutcome::message_for_code( 'deployed', wp_json_encode( $facts ) ) );
	}

	public function test_a_rate_limited_release_check_reads_as_the_check_releases_notice(): void {
		self::assertSame( 'The Git provider rate-limited this lookup. Try again later.', DeploymentOutcomeMessage::for_activity( 'failed', 'rate_limited' ) );
		self::assertSame( 'The available releases could not be retrieved.', DeploymentOutcomeMessage::for_activity( 'failed', 'release_list_failed' ) );
	}

	public function test_release_check_candidate_completion_reasons_return_operator_friendly_copy(): void {
		$cases = array(
			'candidate_admission_rejected' => 'The release candidate was not admitted for installation.',
			'candidate_list_invalid'       => 'The available release list could not be validated.',
			'candidate_not_newer'          => 'The release candidate is not newer than the installed version.',
		);
		foreach ( $cases as $reason => $expected ) {
			foreach ( array( 'failed', 'rejected', 'skipped' ) as $status ) {
				$copy = DeploymentOutcomeMessage::for_activity( $status, $reason );
				self::assertSame( $expected, $copy, $status . ':' . $reason );
				self::assertNotSame( 'Check could not complete.', $copy );
				self::assertNotSame( 'Unknown', $copy );
			}
		}
	}

	public function test_branch_check_provider_failure_activity_reasons_reuse_actionable_outcome_messages(): void {
		self::assertSame( DeploymentOutcome::message_for_code( 'provider_credential_rejected' ), DeploymentOutcomeMessage::for_activity( 'rejected', 'credential_rejected' ) );
		self::assertSame( 'The selected credential has expired. Replace or update it.', DeploymentOutcomeMessage::for_activity( 'rejected', 'credential_expired' ) );
		self::assertSame( DeploymentOutcome::message_for_code( 'provider_credential_unavailable' ), DeploymentOutcomeMessage::for_activity( 'failed', 'credential_store_unavailable' ) );
		self::assertSame( DeploymentOutcome::message_for_code( 'provider_access_denied' ), DeploymentOutcomeMessage::for_activity( 'rejected', 'permission_denied' ) );
		self::assertSame( DeploymentOutcome::message_for_code( 'provider_repository_missing' ), DeploymentOutcomeMessage::for_activity( 'rejected', 'repository_not_found_or_no_access' ) );
		self::assertSame( DeploymentOutcome::message_for_code( 'provider_repository_changed' ), DeploymentOutcomeMessage::for_activity( 'rejected', 'repository_identity_changed' ) );
		self::assertSame( DeploymentOutcome::message_for_code( 'provider_redirected' ), DeploymentOutcomeMessage::for_activity( 'rejected', 'redirect_blocked' ) );
		self::assertStringContainsString( 'stop managing the package (unlink without deleting), and adopt it again under the new repository name', DeploymentOutcomeMessage::for_activity( 'rejected', 'redirect_blocked' ) );
		self::assertStringContainsString( 'update the branch in package settings', DeploymentOutcomeMessage::for_activity( 'rejected', 'redirect_blocked' ) );
		self::assertSame(
			'The Git provider could not be reached during the branch check. Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules, then run the check again.',
			DeploymentOutcomeMessage::for_activity( 'failed', 'provider_unreachable' )
		);
		self::assertStringNotContainsString( 'Try again later', DeploymentOutcomeMessage::for_activity( 'failed', 'provider_unreachable' ) );
		self::assertNotSame( DeploymentOutcomeMessage::for_activity( 'failed', 'provider_unavailable' ), DeploymentOutcomeMessage::for_activity( 'failed', 'provider_unreachable' ) );
	}

	public function test_each_unmatched_push_reason_has_its_own_sentence_and_the_shared_note(): void {
		$note      = ' Repeats within an hour are not listed; turn on debug logging to see them.';
		$sentences = array();
		foreach ( \RAN\Deployment\DeploymentCoordinator::UNMATCHED_REASONS as $reason ) {
			$copy = DeploymentOutcomeMessage::for_activity( 'skipped', 'webhook.unmatched.' . $reason );
			self::assertStringStartsWith( 'Push received; ', $copy, $reason );
			self::assertStringEndsWith( $note, $copy, $reason );
			$sentences[] = $copy;
		}
		self::assertCount( count( \RAN\Deployment\DeploymentCoordinator::UNMATCHED_REASONS ), array_unique( $sentences ) );
		self::assertSame(
			'Push received; the repository appears to have been renamed or moved. Confirm the current name on the provider, then stop managing the package (unlink without deleting) and adopt it again under the new repository name.' . $note,
			DeploymentOutcomeMessage::for_activity( 'skipped', 'webhook.unmatched.repository_renamed' )
		);
		self::assertStringNotContainsString( $note, DeploymentOutcomeMessage::for_activity( 'skipped', 'policy_disabled' ) );
		self::assertSame(
			'Push received; an earlier deployment needs review first.' . $note,
			DeploymentOutcomeMessage::for_activity( 'skipped', 'webhook.skipped.needs_attention' )
		);
	}

	public function test_each_recorded_delivery_refusal_has_its_approved_sentence_and_the_shared_note(): void {
		$note = ' Repeats within an hour are not listed; turn on debug logging to see them.';
		$copy = array();
		foreach ( \RAN\Deployment\DeploymentCoordinator::REJECTED_DELIVERY_REASONS as $reason ) {
			$copy[ $reason ] = DeploymentOutcomeMessage::for_activity( 'rejected', 'webhook.rejected.' . $reason );
		}
		self::assertSame(
			array(
				'secret_store_unavailable' => 'Delivery refused; Booster could not read its webhook secrets.' . $note,
				'profile_invalid'          => 'Delivery refused; a saved webhook secret is not valid. Save it again.' . $note,
				'profiles_over_limit'      => 'Delivery refused; this Git provider has more webhook secrets than its limit. Remove secrets or raise RAN_BOOSTER_MAX_WEBHOOK_SECRETS.' . $note,
				'secret_invalid'           => 'Delivery refused; a saved webhook secret is not valid. Save it again.' . $note,
			),
			$copy
		);
	}

	public function test_uncertain_outcomes_do_not_claim_unrecorded_results(): void {
		self::assertStringNotContainsString( 'completed the update', DeploymentOutcome::message_for_code( 'restoration_uncertain' ) );
		self::assertStringNotContainsString( 'restore the plugin activation state', DeploymentOutcome::message_for_code( 'activation_failed' ) );
		self::assertStringContainsString( 'maintenance file', DeploymentOutcome::message_for_code( 'deployment_maintenance_active' ) );
	}

	public function test_rate_limit_message_is_actionable_and_contains_no_provider_evidence(): void {
		$message = DeploymentOutcome::message_for_code( 'provider_rate_limited' );

		self::assertStringContainsString( 'rate limit', $message );
		self::assertStringContainsString( 'quota to reset', $message );
		self::assertStringNotContainsString( 'Authorization', $message );
	}

	public function test_rate_limit_retry_at_renders_time_only_while_future_and_preserves_plain_text_boundary(): void {
		$now      = 1765480000;
		$retry_at = $now + 600;
		$facts    = array(
			'deployment_attempt_id' => 17,
			'deployment_source'     => 'manual',
			'deployment_state'      => 'failed',
			'deployment_outcome'    => 'provider_rate_limited',
			'retry_at'              => $retry_at,
		);
		$encoded  = wp_json_encode( $facts );
		$base     = 'The Git provider rate limit was reached. Wait for its quota to reset or use an authenticated credential.';

		// Future retry_at: plain text stays plain text; HTML uses ProviderFailure::rate_limit_html() without double-escaping.
		$plain = DeploymentOutcome::message_for_code( 'provider_rate_limited', $encoded, 'GitHub', $now );
		self::assertSame( 'GitHub is limiting lookups from this site. Try again in about 10 minutes.', $plain );
		self::assertStringNotContainsString( '<time', $plain );

		$html = DeploymentOutcomeMessage::for_code_html( 'provider_rate_limited', $encoded, 'GitHub', $now );
		self::assertSame(
			'<time datetime="' . gmdate( 'Y-m-d\TH:i:s\Z', $retry_at ) . '" data-ran-booster-rate-limit="GitHub">GitHub is limiting lookups from this site. Try again in about 10 minutes.</time>',
			$html
		);
		self::assertStringNotContainsString( '&lt;time', $html );

		// Provider label HTML characters are escaped once, never injected raw.
		$escaped_provider = DeploymentOutcomeMessage::for_code_html( 'provider_rate_limited', $encoded, 'Git"<script>', $now );
		self::assertStringNotContainsString( '<script>', $escaped_provider );
		self::assertStringContainsString( 'data-ran-booster-rate-limit="Git&quot;&lt;script&gt;"', $escaped_provider );

		// Passed, beyond-24h, absent, invalid, or mismatched facts keep the unchanged base sentence with no <time>.
		foreach ( array(
			array( 'retry_at' => $now ),
			array( 'retry_at' => $now - 60 ),
			array( 'retry_at' => $now + 86401 ),
			array( 'retry_at' => 'soon secret-canary' ),
			array( 'deployment_state' => 'succeeded' ),
			array( 'deployment_outcome' => 'provider_failed' ),
		) as $override ) {
			$case = wp_json_encode( array_replace( $facts, $override ) );
			self::assertSame( $base, DeploymentOutcome::message_for_code( 'provider_rate_limited', $case, 'GitHub', $now ) );
			self::assertSame( esc_html( $base ), DeploymentOutcomeMessage::for_code_html( 'provider_rate_limited', $case, 'GitHub', $now ) );
		}
		unset( $facts['retry_at'] );
		self::assertSame( $base, DeploymentOutcome::message_for_code( 'provider_rate_limited', wp_json_encode( $facts ), 'GitHub', $now ) );
		self::assertSame( esc_html( $base ), DeploymentOutcomeMessage::for_code_html( 'provider_rate_limited', wp_json_encode( $facts ), 'GitHub', $now ) );
		self::assertSame(
			DeploymentOutcome::message_for_code( 'provider_unavailable' ),
			DeploymentOutcome::message_for_code( 'provider_unavailable', $encoded, 'GitHub', $now )
		);
	}

	public function test_unknown_outcome_uses_safe_fallback_copy(): void {
		self::assertSame(
			'Booster recorded an unavailable deployment outcome. Verify the package state before retrying. If it repeats, turn on Troubleshooting logging and retry to capture the cause.',
			DeploymentOutcome::message_for_code( 'provider said Authorization: Bearer secret-canary' )
		);
	}

	public function test_every_failed_outcome_has_independent_actionable_remediation(): void {
		$expected_remediation = array(
			'provider_failed'                   => 'Check the repository and credential settings',
			'provider_request_invalid'          => 'Review the managed package settings',
			'provider_credential_rejected'      => 'Replace or update it',
			'provider_credential_unavailable'   => 'Secure credential storage in Settings',
			'provider_access_denied'            => 'Check the credential permissions',
			'provider_repository_missing'       => 'Check that it exists',
			'provider_reference_unavailable'    => 'Review the configured branch or reference',
			'provider_repository_changed'       => 'Review the package source',
			'provider_redirected'               => 'stop managing the package (unlink without deleting), and adopt it again under the new repository name',
			'provider_rate_limited'             => 'Wait for its quota to reset',
			'provider_selection_changed'        => 'submit a new deployment',
			'provider_unavailable'              => 'Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules',
			'provider_unregistered'             => 'Activate the provider add-on',
			'archive_compressed_too_large'      => 'Reduce the repository size',
			'archive_expanded_too_large'        => 'Reduce the repository contents',
			'archive_limit_invalid'             => 'Set the configured constant',
			'preflight_failed'                  => 'turn on Troubleshooting logging',
			'downgrade_blocked'                 => 'Restore a full-site backup',
			'lock_unavailable'                  => 'Wait for it to finish',
			'policy_blocked'                    => 'Review the package Updates settings',
			'repository_source_conflict'        => 'Review the repository package settings',
			'repository_source_unavailable'     => 'Check package storage',
			'stale_event'                       => 'Refresh the package source',
			'upgrader_failed'                   => 'Check Activity',
			'activation_failed'                 => 'Check the plugin\'s current activation state',
			'worker_stopped'                    => 'Check Activity',
			'interrupted'                       => 'Inspect the package',
			'restoration_uncertain'             => 'Inspect the package',
			'maintenance_remaining'             => 'Inspect the package',
			'installed_version_mismatch'        => 'Inspect the installed package header',
			'activation_state_changed'          => 'Check its current activation state',
			'persistence_uncertain'             => 'Review the deployment activity',
			'package_version_missing'           => 'Add a value such as Version: 0.1.0',
			'package_version_invalid'           => 'Set a valid value such as Version: 0.1.0',
			'package_header_unreadable'         => 'Check that the main plugin header',
			'package_header_missing'            => 'Add the main plugin header',
			'package_compatibility_invalid'     => 'Correct its Requires PHP or Requires at least value',
			'package_requires_newer_php'        => 'Update the site PHP version',
			'package_requires_newer_wordpress'  => 'Update WordPress',
			'package_subdirectory_missing'      => 'Correct the package source or subdirectory setting',
			'package_plugin_missing'            => 'Include the intended main plugin file',
			'package_theme_missing'             => 'Include the intended theme style.css',
			'package_multiple_plugins'          => 'Leave exactly one main plugin header',
			'package_type_mismatch'             => 'Check the repository, branch and subdirectory settings',
			'package_identity_mismatch'         => 'Check the selected repository and package settings',
			'package_single_file_unsupported'   => 'root-level single file',
			'deployment_zip_extension_missing'  => 'Enable the ZIP extension',
			'deployment_multisite_unsupported'  => 'single-site WordPress installation',
			'deployment_file_mods_disabled'     => 'Allow WordPress file modifications',
			'deployment_filesystem_unsupported' => 'direct WordPress filesystem method',
			'deployment_directory_unwritable'   => 'temporary, upgrade, or destination directory',
			'deployment_disk_space_low'         => 'Free sufficient space safely',
			'archive_temporary_file_failed'     => 'Check the server temporary directory',
			'archive_integrity_failed'          => 'download and local temporary-file storage',
			'archive_download_failed'           => 'local temporary-file storage',
			'archive_url_invalid'               => 'Correct the release source or repository configuration',
			'archive_revision_invalid'          => 'Choose an available repository revision',
			'archive_zip_invalid'               => 'Publish a valid ZIP archive',
			'archive_layout_invalid'            => 'Publish a package with the expected plugin or theme layout',
			'archive_path_unsafe'               => 'Rebuild the archive without unsafe paths',
			'archive_path_collision'            => 'Rebuild the archive with unique paths',
			'archive_entry_invalid'             => 'valid file and directory entries',
			'archive_entry_limit'               => 'Reduce the archive contents',
			'archive_encrypted'                 => 'Publish an unencrypted ZIP archive',
			'archive_entry_unsupported'         => 'only regular files and directories',
			'archive_cleanup_failed'            => 'temporary-file access and the Git provider integration',
			'deployment_snapshot_changed'       => 'Review the current package source',
			'deployment_destination_exists'     => 'Link the installed plugin or theme',
			'deployment_self_update_blocked'    => 'Update Booster separately',
			'deployment_release_source_blocked' => 'Use Published releases or WordPress Updates',
			'deployment_maintenance_active'     => 'Check whether an update is still running',
			'source_paused'                     => 'paused by a site setting',
			'provider_plan_feature_unavailable' => 'plan',
		);
		$defined_failed_codes = array_filter(
			( new \ReflectionClass( DeploymentOutcome::class ) )->getConstants(),
			static function ( mixed $code ): bool {
				if ( ! is_string( $code ) ) {
					return false;
				}

				return in_array(
					DeploymentOutcome::from_code( $code )->get_state(),
					array( DeploymentState::FAILED, DeploymentState::NEEDS_ATTENTION ),
					true
				);
			}
		);
		$expected_codes       = array_keys( $expected_remediation );

		sort( $defined_failed_codes );
		sort( $expected_codes );

		self::assertSame( $expected_codes, $defined_failed_codes );

		foreach ( $expected_remediation as $code => $fragment ) {
			self::assertStringContainsString( $fragment, DeploymentOutcome::message_for_code( $code ), $code );
		}
	}

	public function test_new_preflight_codes_describe_the_specific_problem(): void {
		self::assertStringContainsString( 'Version: 0.1.0', DeploymentOutcome::message_for_code( 'package_version_missing' ) );
		self::assertStringContainsString( 'subdirectory is missing', DeploymentOutcome::message_for_code( 'package_subdirectory_missing' ) );
		self::assertStringContainsString( 'newer PHP version', DeploymentOutcome::message_for_code( 'package_requires_newer_php' ) );
		self::assertStringContainsString( 'contents', DeploymentOutcome::message_for_code( 'archive_integrity_failed' ) );
	}

	public function test_generic_failures_escalate_without_leaking_input(): void {
		$preflight = DeploymentOutcome::message_for_code( 'preflight_failed' );
		$unknown   = DeploymentOutcome::message_for_code( 'Authorization: Bearer secret-canary' );

		self::assertStringContainsString( 'no exact failed check was recorded', $preflight );
		self::assertStringContainsString( 'Troubleshooting logging', $preflight );
		self::assertStringContainsString( 'retry to capture the cause', $preflight );
		self::assertStringNotContainsString( 'report', $preflight );
		self::assertStringContainsString( 'Verify the package state', $unknown );
		self::assertStringNotContainsString( 'Authorization', $unknown );
		self::assertStringNotContainsString( 'secret-canary', $unknown );
	}

	public function test_html_surfaces_link_only_troubleshooting_logging_and_only_for_those_who_can_open_it(): void {
		foreach ( array( 'provider_failed', 'preflight_failed', 'Authorization: Bearer secret-canary' ) as $code ) {
			$html = DeploymentOutcomeMessage::for_code_html( $code );
			self::assertSame( 1, substr_count( $html, '<a ' ), $code );
			self::assertStringContainsString( 'panel=logging">Troubleshooting logging</a>', $html, $code );
			self::assertStringNotContainsString( 'secret-canary', $html );
		}
		self::assertStringNotContainsString( '<a ', DeploymentOutcomeMessage::for_code_html( 'lock_unavailable' ) );
		foreach ( array( 'archive_compressed_too_large', 'archive_expanded_too_large' ) as $code ) {
			$html = DeploymentOutcomeMessage::for_code_html( $code );
			self::assertSame( 1, substr_count( $html, '<a ' ), $code );
			self::assertStringContainsString( 'review <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-numeric">Download limits in Booster Settings</a>;', $html, $code );
			self::assertStringNotContainsString( '<a ', DeploymentOutcome::message_for_code( $code ) );
		}
		$storage_html = DeploymentOutcomeMessage::for_code_html( 'provider_credential_unavailable' );
		self::assertSame( 1, substr_count( $storage_html, '<a ' ) );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage in Settings</a>', $storage_html );
		self::assertStringNotContainsString( '<a ', DeploymentOutcome::message_for_code( 'provider_credential_unavailable' ) );
		self::assertStringNotContainsString( 'Try again later', DeploymentOutcome::message_for_code( 'provider_unavailable' ) );

		$capabilities = $GLOBALS['ran_booster_test_capabilities'] ?? null;

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			$plain = DeploymentOutcomeMessage::for_code_html( 'provider_failed' );
		} finally {
			if ( null === $capabilities ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
			}
		}
		self::assertStringNotContainsString( '<a ', $plain );
		self::assertStringContainsString( 'turn on Troubleshooting logging and retry', $plain );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_the_troubleshooting_logging_link_follows_the_network_admin_on_multisite(): void {
		// Booster's pages exist only in the network admin on multisite.
		$GLOBALS['ran_booster_package_view_multisite'] = true;

		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">Troubleshooting logging</a>',
			DeploymentOutcomeMessage::for_code_html( 'provider_failed' )
		);
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-general-numeric">Download limits in Booster Settings</a>',
			DeploymentOutcomeMessage::for_code_html( 'archive_compressed_too_large' )
		);
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Activity</a>',
			DeploymentOutcomeMessage::for_code_html( 'lock_unavailable', link_activity: true )
		);
	}

	public function test_opt_in_activity_links_respect_authority_and_keep_plain_text_copy(): void {
		$lock_html = DeploymentOutcomeMessage::for_code_html( 'lock_unavailable', link_activity: true );
		self::assertStringContainsString(
			'check <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Activity</a> for a pending recovery',
			$lock_html
		);
		self::assertStringNotContainsString( '<a ', DeploymentOutcome::message_for_code( 'lock_unavailable' ) );

		$persistence_html = DeploymentOutcomeMessage::for_code_html( 'persistence_uncertain', link_activity: true );
		self::assertStringContainsString(
			'Review the <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">deployment activity</a>',
			$persistence_html
		);
	}

	public function test_archive_limit_messages_explain_the_target_local_remedy(): void {
		$compressed = DeploymentOutcome::message_for_code( 'archive_compressed_too_large' );
		$expanded   = DeploymentOutcome::message_for_code( 'archive_expanded_too_large' );
		$invalid    = DeploymentOutcome::message_for_code( 'archive_limit_invalid' );

		self::assertStringContainsString( 'repository ZIP', $compressed );
		self::assertStringContainsString( 'Download limits in Booster Settings', $compressed );
		self::assertStringContainsString( 'expands beyond', $expanded );
		self::assertStringContainsString( 'stricter extraction safeguards', $expanded );
		self::assertStringContainsString( '1 MiB and 536,870,911 bytes', $invalid );
		self::assertStringContainsString( 'just under 512 MiB', $invalid );
		self::assertStringNotContainsString( 'Authorization', $compressed . $expanded . $invalid );
	}

	public function test_postcondition_messages_explain_the_specific_safe_failure(): void {
		self::assertStringContainsString( 'maintenance mode', DeploymentOutcome::message_for_code( 'maintenance_remaining' ) );
		self::assertStringContainsString( 'version', DeploymentOutcome::message_for_code( 'installed_version_mismatch' ) );
		self::assertStringContainsString( 'activation state', DeploymentOutcome::message_for_code( 'activation_state_changed' ) );
	}

	public function test_persistence_uncertain_message_directs_the_operator_to_both_recovery_surfaces(): void {
		$message = DeploymentOutcome::message_for_code( 'persistence_uncertain' );

		self::assertStringContainsString( 'activity', $message );
		self::assertStringContainsString( 'existing package settings', $message );
		self::assertStringContainsString( 'before retrying', $message );
	}

	public function test_already_managed_outcome_does_not_claim_the_requested_bytes_were_installed(): void {
		$message = DeploymentOutcome::message_for_code( 'already_managed' );

		self::assertStringContainsString( 'already manages', $message );
		self::assertStringNotContainsString( 'requested package bytes', $message );
	}

	public function test_install_subdirectory_copy_names_missing_folder_and_missing_headers(): void {
		self::assertSame(
			'No folder plugins/my-plugn on main.',
			DeploymentOutcomeMessage::for_install_subdirectory( 'package_subdirectory_missing', 'plugin', 'plugins/my-plugn', 'main' )
		);
		self::assertSame(
			'No folder themes/my-them on release/1.0.',
			DeploymentOutcomeMessage::for_install_subdirectory( 'package_subdirectory_missing', 'theme', 'themes/my-them', 'release/1.0' )
		);
		self::assertSame(
			'No folder plugins/my-plugn in the repository archive.',
			DeploymentOutcomeMessage::for_install_subdirectory( 'package_subdirectory_missing', 'plugin', 'plugins/my-plugn', '' )
		);
		self::assertNull(
			DeploymentOutcomeMessage::for_install_subdirectory( 'package_subdirectory_missing', 'plugin', '', 'main' )
		);

		foreach ( array( 'package_header_missing', 'package_plugin_missing' ) as $plugin_code ) {
			self::assertSame(
				'plugins/forms has no plugin header. Enter the folder that holds the main plugin file.',
				DeploymentOutcomeMessage::for_install_subdirectory( $plugin_code, 'plugin', 'plugins/forms', 'main' ),
				$plugin_code
			);
			self::assertSame(
				'The repository root has no plugin. Enter the folder that contains it.',
				DeploymentOutcomeMessage::for_install_subdirectory( $plugin_code, 'plugin', null, 'main' ),
				$plugin_code
			);
		}

		foreach ( array( 'package_header_missing', 'package_theme_missing' ) as $theme_code ) {
			self::assertSame(
				'themes/starter has no theme header. Enter the folder that holds the main stylesheet (style.css).',
				DeploymentOutcomeMessage::for_install_subdirectory( $theme_code, 'theme', 'themes/starter', 'main' ),
				$theme_code
			);
			self::assertSame(
				'The repository root has no theme. Enter the folder that contains it.',
				DeploymentOutcomeMessage::for_install_subdirectory( $theme_code, 'theme', '', 'main' ),
				$theme_code
			);
		}

		self::assertNull( DeploymentOutcomeMessage::for_install_subdirectory( 'package_plugin_missing', 'theme', 'themes/starter', 'main' ) );
		self::assertNull( DeploymentOutcomeMessage::for_install_subdirectory( 'package_theme_missing', 'plugin', 'plugins/forms', 'main' ) );
		self::assertNull( DeploymentOutcomeMessage::for_install_subdirectory( 'archive_zip_invalid', 'plugin', 'plugins/forms', 'main' ) );
		self::assertNull( DeploymentOutcomeMessage::for_install_subdirectory( 'package_header_missing', 'other', 'plugins/forms', 'main' ) );
		self::assertNull( DeploymentOutcomeMessage::for_install_subdirectory( 'package_type_mismatch', 'plugin', 'plugins/forms', 'main' ) );
	}

	public function test_other_package_type_copy_links_only_the_install_form(): void {
		$url = 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&provider=gh&return_repository=owner%2Frepo';
		self::assertSame(
			'This repository holds a theme. Install it from <a href="' . esc_url( $url ) . '">Install a theme</a>.',
			DeploymentOutcomeMessage::for_package_type_mismatch( 'plugin', $url )
		);
		self::assertSame(
			'This repository holds a plugin. Install it from <a href="https://example.test/p">Install a plugin</a>.',
			DeploymentOutcomeMessage::for_package_type_mismatch( 'theme', 'https://example.test/p' )
		);
		self::assertSame(
			'This branch holds a theme, not a plugin. Check the branch and subdirectory settings.',
			DeploymentOutcomeMessage::for_package_type_mismatch( 'plugin', null )
		);
		self::assertSame(
			'This branch holds a plugin, not a theme. Check the branch and subdirectory settings.',
			DeploymentOutcomeMessage::for_package_type_mismatch( 'theme', null )
		);
	}

	public function test_addon_failure_reasons_use_core_owned_copy_and_bounded_facts(): void {
		self::assertSame(
			'The add-on could not find the expected source plugin database tables.',
			DeploymentOutcomeMessage::for_activity( 'failed', 'addon.source_tables_missing' )
		);
		self::assertSame(
			'The installed source plugin schema or API version is not supported by this add-on.',
			DeploymentOutcomeMessage::for_activity( 'failed', 'addon.source_schema_unsupported' )
		);
		self::assertSame(
			'The add-on encountered a database error while reading source plugin records.',
			DeploymentOutcomeMessage::for_activity( 'failed', 'addon.source_read_failed' )
		);
		self::assertSame(
			array(
				'Add-on'     => 'wp-pusher-migrator',
				'Error code' => '1146',
			),
			DeploymentOutcomeMessage::activity_facts( '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}' )
		);
		self::assertSame(
			array( 'Add-on' => 'unknown' ),
			DeploymentOutcomeMessage::activity_facts( '{"addon_slug":"unknown"}' )
		);
		self::assertSame(
			array(),
			DeploymentOutcomeMessage::activity_facts( '{"addon_slug":"Bad Slug","error_code":"SELECT * FROM wp_users"}' )
		);
		self::assertSame(
			array(),
			DeploymentOutcomeMessage::activity_facts( '{"addon_slug":"ghp-0123456789abcdef","error_code":-1}' )
		);
	}

	public function test_compatibility_outcomes_and_activity_details_show_required_vs_site_versions_and_fall_back_cleanly(): void {
		$had_wp_version  = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp_version = $GLOBALS['wp_version'] ?? null;
		$site_php        = DeploymentOutcome::compatibility_versions()['site_php'];

		try {
			$GLOBALS['wp_version'] = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test fixture pins the simulated site WordPress version for compatibility copy assertions.

			$php_facts = (string) wp_json_encode(
				array(
					'deployment_state'   => 'failed',
					'deployment_outcome' => 'package_requires_newer_php',
					'requires_php'       => '9.0',
				)
			);
			self::assertSame(
				'The package requires PHP 9.0 (this site runs PHP ' . $site_php . '). Update the site PHP version or use a compatible package, then retry.',
				DeploymentOutcome::message_for_code( 'package_requires_newer_php', $php_facts )
			);
			self::assertSame(
				esc_html( 'The package requires PHP 9.0 (this site runs PHP ' . $site_php . '). Update the site PHP version or use a compatible package, then retry.' ),
				DeploymentOutcomeMessage::for_code_html( 'package_requires_newer_php', $php_facts )
			);

			$wp_facts = (string) wp_json_encode(
				array(
					'deployment_state'   => 'failed',
					'deployment_outcome' => 'package_requires_newer_wordpress',
					'requires_wordpress' => '7.4',
				)
			);
			self::assertSame(
				'The package requires WordPress 7.4 (this site runs WordPress 6.7.2). Update WordPress or use a compatible package, then retry.',
				DeploymentOutcome::message_for_code( 'package_requires_newer_wordpress', $wp_facts )
			);

			$both_facts = (string) wp_json_encode(
				array(
					'deployment_state'   => 'failed',
					'deployment_outcome' => 'package_requires_newer_php',
					'requires_php'       => '9.0',
					'requires_wordpress' => '7.4',
					'site_php'           => '8.3.12',
					'site_wordpress'     => '6.6.1',
				)
			);
			self::assertSame(
				'The package requires WordPress 7.4 and PHP 9.0 (this site runs WordPress 6.6.1 and PHP 8.3.12). Update WordPress and the site PHP version or use a compatible package, then retry.',
				DeploymentOutcome::message_for_code( 'package_requires_newer_php', $both_facts )
			);

			// Activity summary and View details rows surface versions and fail closed on empty/invalid values.
			self::assertSame(
				'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').',
				DeploymentOutcomeMessage::for_activity( 'rejected', 'archive_php_requirement_incompatible', '', '{"requires_php":"9.0"}' )
			);
			self::assertSame(
				'The release ZIP requires WordPress 7.4 (this site runs WordPress 6.7.2).',
				DeploymentOutcomeMessage::for_activity( 'rejected', 'archive_wordpress_requirement_incompatible', '', '{"requires_wordpress":"7.4"}' )
			);
			self::assertSame(
				'The release ZIP requires a different PHP version.',
				DeploymentOutcomeMessage::for_activity( 'rejected', 'archive_php_requirement_incompatible' )
			);
			self::assertSame(
				array(
					'Requires PHP'       => '9.0 (this site runs PHP 8.3.12)',
					'Requires WordPress' => '7.4 (this site runs WordPress 6.6.1)',
				),
				DeploymentOutcomeMessage::activity_facts( $both_facts )
			);
			self::assertSame(
				array(),
				DeploymentOutcomeMessage::activity_facts( '{"requires_php":"","requires_wordpress":"Authorization: Bearer secret-canary"}' )
			);

			// Missing required version, mismatched outcome/state, or invalid version fall back cleanly.
			$fallback_php = 'The package requires a newer PHP version than this site uses. Update the site PHP version or use a compatible package, then retry.';
			foreach ( array(
				null,
				'{}',
				'{"requires_php":""}',
				'{"requires_php":"8.4<script>"}',
				'{"deployment_state":"succeeded","deployment_outcome":"package_requires_newer_php","requires_php":"9.0"}',
				'{"deployment_state":"failed","deployment_outcome":"deployed","requires_php":"9.0"}',
			) as $bad_facts ) {
				self::assertSame( $fallback_php, DeploymentOutcome::message_for_code( 'package_requires_newer_php', $bad_facts ) );
			}

			unset( $GLOBALS['wp_version'] );
			self::assertSame(
				'The package requires WordPress 7.4. Update WordPress or use a compatible package, then retry.',
				DeploymentOutcome::message_for_code( 'package_requires_newer_wordpress', $wp_facts )
			);
		} finally {
			if ( $had_wp_version ) {
				$GLOBALS['wp_version'] = $prev_wp_version; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the prior WordPress version fixture after the test.
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}
}
