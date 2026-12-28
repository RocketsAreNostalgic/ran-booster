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
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentState;
use RAN\Tests\Support\AssertsMarkupStrings;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class DeploymentOutcomeMessageTest extends TestCase {
	use AssertsMarkupStrings;

	public function test_only_failed_source_paused_and_stale_event_runs_display_as_skipped(): void {
		foreach ( array(
			array( 'failed', DeploymentOutcome::CODE_SOURCE_PAUSED, 'skipped' ),
			array( 'failed', DeploymentOutcome::CODE_STALE_EVENT, 'skipped' ),
			array( 'failed', DeploymentOutcome::CODE_POLICY_BLOCKED, 'failed' ),
			array( 'failed', null, 'failed' ),
			array( 'needs_attention', DeploymentOutcome::CODE_SOURCE_PAUSED, 'needs_attention' ),
			array( 'needs_attention', DeploymentOutcome::CODE_STALE_EVENT, 'needs_attention' ),
			array( 'queued', null, 'queued' ),
		) as [$state, $code, $expected] ) {
			self::assertSame( $expected, DeploymentOutcome::display_state( $state, $code ), $state . ':' . ( $code ?? 'null' ) );
		}

		// Persisted schema and stored outcome state stay unchanged (presentation-only).
		self::assertSame( DeploymentState::FAILED, DeploymentOutcome::from_code( DeploymentOutcome::CODE_STALE_EVENT )->get_state() );
		self::assertSame(
			array( 'queued', 'running', 'succeeded', 'failed', 'needs_attention' ),
			array_column( DeploymentState::cases(), 'value' )
		);

		$stale_copy = DeploymentOutcome::message_for_code( DeploymentOutcome::CODE_STALE_EVENT );
		self::assert_contains_all(
			$stale_copy,
			array(
				'a newer commit or an earlier attempt that needs review replaced this queued run',
				'latest Activity entry, then run Reinstall if needed',
			)
		);
		self::assertStringNotContainsString( 'newer commit was deployed', $stale_copy );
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
			self::assertSame(
				$generic,
				DeploymentOutcome::message_for_code( 'policy_blocked', wp_json_encode( array_replace( $facts, $invalid ) ) ),
				'Invalid override: ' . (string) wp_json_encode( $invalid )
			);
		}
		unset( $facts['deployment_mutation_started_at'] );
		foreach ( array(
			'missing_mutation_started_at' => wp_json_encode( $facts ),
			'null'                        => null,
			'false'                       => false,
			'array'                       => array(),
			'malformed_json'              => '{invalid',
			'empty_list'                  => '[]',
			'oversized'                   => str_repeat( 'x', 4097 ),
		) as $label => $invalid ) {
			self::assertSame( $generic, DeploymentOutcome::message_for_code( 'policy_blocked', $invalid ), 'Malformed facts: ' . $label );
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
		foreach ( array(
			array( 'rejected', 'credential_rejected', 'provider_credential_rejected' ),
			array( 'failed', 'credential_store_unavailable', 'provider_credential_unavailable' ),
			array( 'rejected', 'permission_denied', 'provider_access_denied' ),
			array( 'rejected', 'repository_not_found_or_no_access', 'provider_repository_missing' ),
			array( 'rejected', 'repository_identity_changed', 'provider_repository_changed' ),
			array( 'rejected', 'redirect_blocked', 'provider_redirected' ),
		) as [$status, $reason, $outcome_code] ) {
			self::assertSame(
				DeploymentOutcome::message_for_code( $outcome_code ),
				DeploymentOutcomeMessage::for_activity( $status, $reason ),
				$status . ':' . $reason
			);
		}
		self::assertSame( 'The selected credential has expired. Replace or update it.', DeploymentOutcomeMessage::for_activity( 'rejected', 'credential_expired' ) );
		self::assert_contains_all(
			DeploymentOutcomeMessage::for_activity( 'rejected', 'redirect_blocked' ),
			array(
				'stop managing the package without deleting it, and connect it again under the new repository name',
				'update the branch in package settings',
			)
		);
		$unreachable = DeploymentOutcomeMessage::for_activity( 'failed', 'provider_unreachable' );
		self::assertSame(
			'The Git provider could not be reached during the branch check. Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules, then run the check again.',
			$unreachable
		);
		self::assertStringNotContainsString( 'Try again later', $unreachable );
		self::assertNotSame( DeploymentOutcomeMessage::for_activity( 'failed', 'provider_unavailable' ), $unreachable );
	}

	public function test_each_unmatched_push_reason_has_its_own_sentence_and_the_shared_note(): void {
		$note      = ' Repeats within an hour are not listed; turn on debug logging to see them.';
		$sentences = array();
		foreach ( DeploymentCoordinator::UNMATCHED_REASONS as $reason ) {
			$copy = DeploymentOutcomeMessage::for_activity( 'skipped', 'webhook.unmatched.' . $reason );
			self::assertStringStartsWith( 'Push received; ', $copy, $reason );
			self::assertStringEndsWith( $note, $copy, $reason );
			$sentences[] = $copy;
		}
		self::assertCount( count( DeploymentCoordinator::UNMATCHED_REASONS ), array_unique( $sentences ) );
		self::assertSame(
			'Push received; the repository appears to have been renamed or moved. Confirm the current name on the provider, then stop managing the package without deleting it and connect it again under the new repository name.' . $note,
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
		foreach ( DeploymentCoordinator::REJECTED_DELIVERY_REASONS as $reason ) {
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

		self::assert_contains_all( $message, array( 'rate limit', 'quota to reset' ) );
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
			'provider_redirected'               => 'stop managing the package without deleting it, and connect it again under the new repository name',
			'provider_rate_limited'             => 'Wait for its quota to reset',
			'provider_selection_changed'        => 'submit a new deployment',
			'provider_unavailable'              => 'Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules',
			'provider_unregistered'             => 'Activate the provider add-on',
			'archive_compressed_too_large'      => 'Reduce the repository size',
			'archive_expanded_too_large'        => 'Reduce the repository contents',
			'archive_limit_invalid'             => 'Set the configured constant',
			'preflight_failed'                  => 'turn on Troubleshooting logging',
			'downgrade_blocked'                 => 'Push the code with a higher Version',
			'lock_unavailable'                  => 'Wait for it to finish',
			'policy_blocked'                    => 'Review the package Updates settings',
			'repository_source_conflict'        => 'Review the repository package settings',
			'repository_source_unavailable'     => 'Check package storage',
			'stale_event'                       => 'latest Activity entry',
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
			'deployment_destination_exists'     => 'Connect the installed plugin or theme',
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

	public function test_branch_compatibility_outcomes_include_site_php_and_wordpress_versions(): void {
		$site_php = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $match )
			? $match[1]
			: PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;

		self::with_wp_version(
			'6.8.1',
			static function () use ( $site_php ): void {
				self::assertSame(
					'The package required a newer PHP version than this site had. This site currently runs PHP ' . $site_php . '. Update the site PHP version or use a compatible package, then retry.',
					DeploymentOutcome::message_for_code( 'package_requires_newer_php' )
				);
				self::assertSame(
					'The package required a newer WordPress version than this site had. This site currently runs WordPress 6.8.1. Update WordPress or use a compatible package, then retry.',
					DeploymentOutcome::message_for_code( 'package_requires_newer_wordpress' )
				);
				self::assertStringContainsString( 'This site currently runs WordPress 6.8.1.', DeploymentOutcomeMessage::for_code_html( 'package_requires_newer_wordpress' ) );
			}
		);

		// Invalid or unparseable site WordPress version falls back cleanly without leaking raw strings.
		self::with_wp_version(
			'6.8-evil.example',
			static function (): void {
				$fallback_wp = DeploymentOutcome::message_for_code( 'package_requires_newer_wordpress' );
				self::assertSame(
					'The package required a newer WordPress version than this site had. Update WordPress or use a compatible package, then retry.',
					$fallback_wp
				);
				self::assertStringNotContainsString( 'evil.example', $fallback_wp );
			}
		);
	}

	public function test_generic_failures_escalate_without_leaking_input(): void {
		$preflight = DeploymentOutcome::message_for_code( 'preflight_failed' );
		$unknown   = DeploymentOutcome::message_for_code( 'Authorization: Bearer secret-canary' );

		self::assert_contains_all( $preflight, array( 'no exact failed check was recorded', 'Troubleshooting logging', 'retry to capture the cause' ) );
		self::assertStringNotContainsString( 'report', $preflight );
		self::assertStringContainsString( 'Verify the package state', $unknown );
		self::assert_omits_all( $unknown, array( 'Authorization', 'secret-canary' ) );
	}

	public function test_html_surfaces_link_only_troubleshooting_logging_and_only_for_those_who_can_open_it(): void {
		foreach ( array( 'provider_failed', 'preflight_failed', 'Authorization: Bearer secret-canary' ) as $code ) {
			self::assert_single_link_html(
				DeploymentOutcomeMessage::for_code_html( $code ),
				'panel=logging">Troubleshooting logging</a>',
				array( 'secret-canary' ),
				$code
			);
		}
		self::assertStringNotContainsString( '<a ', DeploymentOutcomeMessage::for_code_html( 'lock_unavailable' ) );
		foreach ( array( 'archive_compressed_too_large', 'archive_expanded_too_large' ) as $code ) {
			self::assert_single_link_html(
				DeploymentOutcomeMessage::for_code_html( $code ),
				'review <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-numeric">Download limits in Booster Settings</a>;',
				label: $code
			);
			self::assertStringNotContainsString( '<a ', DeploymentOutcome::message_for_code( $code ), $code );
		}
		self::assert_single_link_html(
			DeploymentOutcomeMessage::for_code_html( 'provider_credential_unavailable' ),
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage in Settings</a>'
		);
		self::assertStringNotContainsString( '<a ', DeploymentOutcome::message_for_code( 'provider_credential_unavailable' ) );
		self::assertStringNotContainsString( 'Try again later', DeploymentOutcome::message_for_code( 'provider_unavailable' ) );

		self::with_capabilities(
			array( 'manage_options' => false ),
			static function (): void {
				$plain = DeploymentOutcomeMessage::for_code_html( 'provider_failed' );
				self::assertStringNotContainsString( '<a ', $plain );
				self::assertStringContainsString( 'turn on Troubleshooting logging and retry', $plain );
			}
		);
	}

	public function test_the_troubleshooting_logging_link_follows_the_network_admin_on_multisite(): void {
		// Booster's pages exist only in the network admin on multisite.
		self::with_multisite(
			static function (): void {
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
		);
	}

	public function test_opt_in_activity_links_respect_authority_and_keep_plain_text_copy(): void {
		self::assertStringContainsString(
			'check <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Activity</a> for a pending recovery',
			DeploymentOutcomeMessage::for_code_html( 'lock_unavailable', link_activity: true )
		);
		self::assertStringNotContainsString( '<a ', DeploymentOutcome::message_for_code( 'lock_unavailable' ) );

		self::assertStringContainsString(
			'Review the <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">deployment activity</a>',
			DeploymentOutcomeMessage::for_code_html( 'persistence_uncertain', link_activity: true )
		);
	}

	public function test_archive_limit_messages_explain_the_target_local_remedy(): void {
		$compressed = DeploymentOutcome::message_for_code( 'archive_compressed_too_large' );
		$expanded   = DeploymentOutcome::message_for_code( 'archive_expanded_too_large' );
		$invalid    = DeploymentOutcome::message_for_code( 'archive_limit_invalid' );

		self::assert_contains_all( $compressed, array( 'repository ZIP', 'Download limits in Booster Settings' ) );
		self::assert_contains_all( $expanded, array( 'expands beyond', 'stricter extraction safeguards' ) );
		self::assert_contains_all( $invalid, array( '1 MiB and 536,870,911 bytes', 'just under 512 MiB' ) );
		self::assertStringNotContainsString( 'Authorization', $compressed . $expanded . $invalid );
	}

	public function test_postcondition_messages_explain_the_specific_safe_failure(): void {
		self::assertStringContainsString( 'maintenance mode', DeploymentOutcome::message_for_code( 'maintenance_remaining' ) );
		self::assertStringContainsString( 'version', DeploymentOutcome::message_for_code( 'installed_version_mismatch' ) );
		self::assertStringContainsString( 'activation state', DeploymentOutcome::message_for_code( 'activation_state_changed' ) );
	}

	public function test_persistence_uncertain_message_directs_the_operator_to_both_recovery_surfaces(): void {
		self::assert_contains_all(
			DeploymentOutcome::message_for_code( 'persistence_uncertain' ),
			array( 'activity', 'existing package settings', 'before retrying' )
		);
	}

	public function test_already_managed_outcome_does_not_claim_the_requested_bytes_were_installed(): void {
		$message = DeploymentOutcome::message_for_code( 'already_managed' );

		self::assertStringContainsString( 'already manages', $message );
		self::assertStringNotContainsString( 'requested package bytes', $message );
	}

	public function test_install_subdirectory_copy_names_missing_folder_and_missing_headers(): void {
		$cases = array(
			array( 'package_subdirectory_missing', 'plugin', 'plugins/my-plugn', 'main', 'No folder plugins/my-plugn on main.' ),
			array( 'package_subdirectory_missing', 'theme', 'themes/my-them', 'release/1.0', 'No folder themes/my-them on release/1.0.' ),
			array( 'package_subdirectory_missing', 'plugin', 'plugins/my-plugn', '', 'No folder plugins/my-plugn in the repository archive.' ),
			array( 'package_subdirectory_missing', 'plugin', '', 'main', null ),
			array( 'package_header_missing', 'plugin', 'plugins/forms', 'main', 'plugins/forms has no plugin header. Enter the folder that holds the main plugin file.' ),
			array( 'package_plugin_missing', 'plugin', 'plugins/forms', 'main', 'plugins/forms has no plugin header. Enter the folder that holds the main plugin file.' ),
			array( 'package_header_missing', 'plugin', null, 'main', 'The repository root has no plugin. Enter the folder that contains it.' ),
			array( 'package_plugin_missing', 'plugin', null, 'main', 'The repository root has no plugin. Enter the folder that contains it.' ),
			array( 'package_header_missing', 'theme', 'themes/starter', 'main', 'themes/starter has no theme header. Enter the folder that holds the main stylesheet (style.css).' ),
			array( 'package_theme_missing', 'theme', 'themes/starter', 'main', 'themes/starter has no theme header. Enter the folder that holds the main stylesheet (style.css).' ),
			array( 'package_header_missing', 'theme', '', 'main', 'The repository root has no theme. Enter the folder that contains it.' ),
			array( 'package_theme_missing', 'theme', '', 'main', 'The repository root has no theme. Enter the folder that contains it.' ),
			array( 'package_plugin_missing', 'theme', 'themes/starter', 'main', null ),
			array( 'package_theme_missing', 'plugin', 'plugins/forms', 'main', null ),
			array( 'archive_zip_invalid', 'plugin', 'plugins/forms', 'main', null ),
			array( 'package_header_missing', 'other', 'plugins/forms', 'main', null ),
			array( 'package_type_mismatch', 'plugin', 'plugins/forms', 'main', null ),
		);

		foreach ( $cases as [$code, $type, $subdirectory, $branch, $expected] ) {
			self::assertSame(
				$expected,
				DeploymentOutcomeMessage::for_install_subdirectory( $code, $type, $subdirectory, $branch ),
				$code . ':' . $type . ':' . ( $subdirectory ?? 'null' )
			);
		}
	}

	public function test_other_package_type_copy_links_only_the_install_form(): void {
		$url = 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&provider=gh&return_repository=owner%2Frepo';
		foreach ( array(
			array( 'plugin', $url, 'This repository holds a theme. Install it from <a href="' . esc_url( $url ) . '">Install a theme</a>.' ),
			array( 'theme', 'https://example.test/p', 'This repository holds a plugin. Install it from <a href="https://example.test/p">Install a plugin</a>.' ),
			array( 'plugin', null, 'This branch holds a theme, not a plugin. Check the branch and subdirectory settings.' ),
			array( 'theme', null, 'This branch holds a plugin, not a theme. Check the branch and subdirectory settings.' ),
		) as [$type, $install_url, $expected] ) {
			self::assertSame( $expected, DeploymentOutcomeMessage::for_package_type_mismatch( $type, $install_url ), $type );
		}
	}

	public function test_addon_failure_reasons_use_core_owned_copy_and_bounded_facts(): void {
		foreach ( array(
			'addon.source_tables_missing'     => 'The add-on could not find the expected source plugin database tables.',
			'addon.source_schema_unsupported' => 'The installed source plugin schema or API version is not supported by this add-on.',
			'addon.source_read_failed'        => 'The add-on encountered a database error while reading source plugin records.',
		) as $reason => $expected ) {
			self::assertSame( $expected, DeploymentOutcomeMessage::for_activity( 'failed', $reason ), $reason );
		}
		foreach ( array(
			'{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}' => array(
				'Add-on'     => 'wp-pusher-migrator',
				'Error code' => '1146',
			),
			'{"addon_slug":"unknown"}' => array( 'Add-on' => 'unknown' ),
			'{"addon_slug":"Bad Slug","error_code":"SELECT * FROM wp_users"}' => array(),
			'{"addon_slug":"ghp-0123456789abcdef","error_code":-1}' => array(),
		) as $json => $expected ) {
			self::assertSame( $expected, DeploymentOutcomeMessage::activity_facts( $json ), $json );
		}
	}

	public function test_activity_html_links_tr2_through_tr6_with_single_link_discipline_and_plain_fallbacks(): void {
		$package_param = rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'demo/demo.php' ) ) );

		// TR2: links earlier deployment to package-filtered Activity and suppresses TR5 debug logging link.
		$tr2 = DeploymentOutcomeMessage::for_activity_html( 'skipped', 'webhook.skipped.needs_attention', '', 'gh', 'plugin', 'demo/demo.php' );
		self::assert_single_link_html(
			$tr2,
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' . $package_param . '">earlier deployment</a>',
			array( 'panel=logging' ),
			'TR2'
		);
		self::assertStringContainsString( 'turn on debug logging to see them.', $tr2 );
		self::assertStringNotContainsString( '<a ', DeploymentOutcomeMessage::for_activity( 'skipped', 'webhook.skipped.needs_attention' ) );

		// TR2 without package context falls back to plain sentence 1 so TR5 links debug logging.
		$tr2_no_pkg = DeploymentOutcomeMessage::for_activity_html( 'skipped', 'webhook.skipped.needs_attention', '', 'gh', 'repository', 'owner/repo' );
		self::assert_single_link_html(
			$tr2_no_pkg,
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">debug logging</a>',
			label: 'TR2 fallback'
		);
		self::assertStringContainsString( 'an earlier deployment needs review first.', $tr2_no_pkg );

		// TR3: links webhook secrets to Storage and suppresses TR5 debug logging link.
		self::assert_single_link_html(
			DeploymentOutcomeMessage::for_activity_html( 'rejected', 'webhook.rejected.secret_store_unavailable', '', 'gh' ),
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">webhook secrets</a>',
			array( 'panel=logging' ),
			'TR3'
		);
		self::assertStringNotContainsString( '<a ', DeploymentOutcomeMessage::for_activity( 'rejected', 'webhook.rejected.secret_store_unavailable' ) );

		// TR4: links Save it again / Remove secrets to provider Webhook secrets and suppresses TR5.
		foreach ( array( 'webhook.rejected.profile_invalid', 'webhook.rejected.secret_invalid' ) as $reason ) {
			self::assert_single_link_html(
				DeploymentOutcomeMessage::for_activity_html( 'rejected', $reason, '', 'gh' ),
				'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=signing-secrets">Save it again</a>',
				array( 'panel=logging' ),
				$reason
			);

			// Missing or invalid provider falls back to plain sentence 1 so TR5 links debug logging.
			$tr4_no_provider = DeploymentOutcomeMessage::for_activity_html( 'rejected', $reason, '', 'overview' );
			self::assert_single_link_html( $tr4_no_provider, 'panel=logging">debug logging</a>', label: $reason . ' fallback' );
			self::assertStringContainsString( 'Save it again.', $tr4_no_provider, $reason );
		}

		self::assert_single_link_html(
			DeploymentOutcomeMessage::for_activity_html( 'rejected', 'webhook.rejected.profiles_over_limit', '', 'bb' ),
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=bb&amp;view=signing-secrets">Remove secrets</a>',
			array( 'panel=logging' ),
			'TR4 limit'
		);

		$tr4_limit_no_provider = DeploymentOutcomeMessage::for_activity_html( 'rejected', 'webhook.rejected.profiles_over_limit' );
		self::assert_single_link_html( $tr4_limit_no_provider, 'panel=logging">debug logging</a>', label: 'TR4 limit fallback' );
		self::assertStringContainsString( 'Remove secrets or raise RAN_BOOSTER_MAX_WEBHOOK_SECRETS.', $tr4_limit_no_provider );

		// TR5: unmatched webhook rows have no other link, so debug logging links to Logging.
		foreach ( DeploymentCoordinator::UNMATCHED_REASONS as $reason ) {
			self::assert_single_link_html(
				DeploymentOutcomeMessage::for_activity_html( 'skipped', 'webhook.unmatched.' . $reason, '', 'gh' ),
				'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">debug logging</a>',
				array( '&amp;amp;' ),
				$reason
			);
		}

		// TR6: credential_expired links Replace or update it to provider Credentials when provider is valid.
		$tr6 = DeploymentOutcomeMessage::for_activity_html( 'rejected', 'credential_expired', '', 'gh' );
		self::assertSame( 1, substr_count( $tr6, '<a ' ) );
		self::assertSame(
			'The selected credential has expired. <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials">Replace or update it</a>.',
			$tr6
		);
		self::assertSame( 'The selected credential has expired. Replace or update it.', DeploymentOutcomeMessage::for_activity_html( 'rejected', 'credential_expired' ) );
		self::assertSame( 'The selected credential has expired. Replace or update it.', DeploymentOutcomeMessage::for_activity_html( 'rejected', 'credential_expired', '', '../evil' ) );
		self::assertSame( 'The selected credential has expired. Replace or update it.', DeploymentOutcomeMessage::for_activity( 'rejected', 'credential_expired' ) );

		// Custom stored messages and incomplete status remain escaped plain text without links.
		self::assertSame(
			'Custom &lt;a href=&quot;https://evil.test&quot;&gt;link&lt;/a&gt;',
			DeploymentOutcomeMessage::for_activity_html( 'failed', 'credential_expired', 'Custom <a href="https://evil.test">link</a>', 'gh' )
		);
		self::assertSame( 'Completion not recorded', DeploymentOutcomeMessage::for_activity_html( 'incomplete', 'credential_expired', '', 'gh' ) );
	}

	public function test_activity_html_falls_back_to_plain_text_without_manage_options(): void {
		self::with_capabilities(
			array( 'manage_options' => false ),
			static function (): void {
				foreach ( array(
					array( 'skipped', 'webhook.skipped.needs_attention', 'gh', 'plugin', 'demo/demo.php' ),
					array( 'rejected', 'webhook.rejected.secret_store_unavailable', 'gh', 'provider', 'gh' ),
					array( 'rejected', 'webhook.rejected.profile_invalid', 'gh', 'provider', 'gh' ),
					array( 'rejected', 'webhook.rejected.profiles_over_limit', 'gh', 'provider', 'gh' ),
					array( 'skipped', 'webhook.unmatched.no_candidate', 'gh', 'repository', 'owner/repo' ),
					array( 'rejected', 'credential_expired', 'gh', 'plugin', 'demo/demo.php' ),
				) as [$status, $reason, $provider, $type, $identifier] ) {
					$html = DeploymentOutcomeMessage::for_activity_html( $status, $reason, '', $provider, $type, $identifier );
					self::assertStringNotContainsString( '<a ', $html, $reason );
					self::assertSame( esc_html( DeploymentOutcomeMessage::for_activity( $status, $reason ) ), $html, $reason );
				}
			}
		);
	}

	public function test_activity_html_gates_tr4_and_tr6_on_credential_authority_while_keeping_tr2_tr3_and_tr5(): void {
		self::with_capabilities(
			array(
				'manage_options'   => true,
				'activate_plugins' => false,
			),
			static function (): void {
				// TR4 falls back to plain sentence 1 without CredentialAuthority::held(), allowing TR5 debug logging link.
				foreach ( array( 'webhook.rejected.profile_invalid', 'webhook.rejected.secret_invalid', 'webhook.rejected.profiles_over_limit' ) as $reason ) {
					self::assert_single_link_html(
						DeploymentOutcomeMessage::for_activity_html( 'rejected', $reason, '', 'gh' ),
						'panel=logging">debug logging</a>',
						array( 'view=signing-secrets' ),
						$reason
					);
				}

				// TR6 falls back to plain text without CredentialAuthority::held().
				$tr6 = DeploymentOutcomeMessage::for_activity_html( 'rejected', 'credential_expired', '', 'gh' );
				self::assertSame( 'The selected credential has expired. Replace or update it.', $tr6 );
				self::assertStringNotContainsString( '<a ', $tr6 );

				// TR2, TR3, and TR5 only require manage_options and remain linked.
				self::assert_single_link_html(
					DeploymentOutcomeMessage::for_activity_html( 'skipped', 'webhook.skipped.needs_attention', '', 'gh', 'plugin', 'demo/demo.php' ),
					'>earlier deployment</a>',
					label: 'TR2'
				);
				self::assert_single_link_html(
					DeploymentOutcomeMessage::for_activity_html( 'rejected', 'webhook.rejected.secret_store_unavailable', '', 'gh' ),
					'page=ran-booster-settings#ran-booster-storage">webhook secrets</a>',
					label: 'TR3'
				);
				self::assert_single_link_html(
					DeploymentOutcomeMessage::for_activity_html( 'skipped', 'webhook.unmatched.no_candidate', '', 'gh' ),
					'panel=logging">debug logging</a>',
					label: 'TR5'
				);
			}
		);
	}

	public function test_activity_html_links_follow_network_admin_on_multisite(): void {
		self::with_multisite(
			static function (): void {
				foreach ( array(
					array( 'skipped', 'webhook.skipped.needs_attention', 'plugin', 'demo/demo.php', 'page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_package=' ),
					array( 'rejected', 'webhook.rejected.secret_store_unavailable', '', '', 'page=ran-booster-settings#ran-booster-storage' ),
					array( 'rejected', 'webhook.rejected.secret_invalid', '', '', 'page=ran-booster&amp;tab=gh&amp;view=signing-secrets' ),
					array( 'skipped', 'webhook.unmatched.no_candidate', '', '', 'page=ran-booster&amp;tab=troubleshooting&amp;panel=logging' ),
					array( 'rejected', 'credential_expired', '', '', 'page=ran-booster&amp;tab=gh&amp;view=credentials' ),
				) as [$status, $reason, $type, $identifier, $expected_query] ) {
					self::assertStringContainsString(
						'https://example.test/wp-admin/network/admin.php?' . $expected_query,
						DeploymentOutcomeMessage::for_activity_html( $status, $reason, '', 'gh', $type, $identifier ),
						$reason
					);
				}
			}
		);
	}

	public function test_parent_vcs_checkout_and_filesystem_unsupported_copy(): void {
		self::assertSame(
			'Booster requires the direct WordPress filesystem method. Configure the direct filesystem method, then retry.',
			DeploymentOutcomeMessage::for_activity( 'failed', 'filesystem_unsupported' )
		);
		self::assertSame(
			DeploymentOutcome::message_for_code( 'parent_vcs_checkout' ),
			DeploymentOutcomeMessage::for_activity( 'failed', 'parent_vcs_checkout' )
		);
		self::assertStringContainsString( 'parent directory', DeploymentOutcome::message_for_code( 'parent_vcs_checkout' ) );
		$parent_facts = wp_json_encode(
			array(
				'deployment_state'               => 'failed',
				'deployment_outcome'             => 'policy_blocked',
				'deployment_attempt_id'          => 1,
				'deployment_source'              => 'manual',
				'deployment_mutation_started_at' => null,
				'branch_reason'                  => 'parent_vcs_checkout',
			)
		);
		self::assertIsString( $parent_facts );
		self::assertSame(
			DeploymentOutcome::message_for_code( 'parent_vcs_checkout' ),
			DeploymentOutcome::message_for_code( 'policy_blocked', $parent_facts )
		);
		$fs_facts = wp_json_encode(
			array(
				'deployment_state'      => 'failed',
				'deployment_outcome'    => 'preflight_failed',
				'deployment_attempt_id' => 1,
				'deployment_source'     => 'manual',
				'branch_reason'         => 'filesystem_unsupported',
			)
		);
		self::assertIsString( $fs_facts );
		self::assertSame(
			DeploymentOutcome::message_for_code( DeploymentOutcome::CODE_DEPLOYMENT_FILESYSTEM_UNSUPPORTED ),
			DeploymentOutcome::message_for_code( 'preflight_failed', $fs_facts )
		);
	}

	public function test_refined_release_check_copy_and_closed_fault_reason_activity_facts(): void {
		foreach ( array(
			array( 'succeeded', 'not_modified', 'No release changes since the last check.' ),
			array( 'failed', 'repository_access_unavailable', 'The Git provider could not access this repository. Check that the repository exists and the saved credential has access.' ),
			array( 'failed', 'search_exhausted', 'Booster reached its search limit before finding a matching release.' ),
			array( 'failed', 'operation_failed', 'Booster could not finish the release check. Review the failure cause if shown, or try again later.' ),
			array( 'failed', 'cleanup_failed', 'Temporary release files could not be cleaned up after the check. Check temporary-file permissions and try again.' ),
			array( 'failed', 'package_incompatible', 'The published release package is not compatible with this package or site.' ),
		) as [$status, $reason, $expected] ) {
			self::assertSame( $expected, DeploymentOutcomeMessage::for_activity( $status, $reason ), $status . ':' . $reason );
		}

		foreach ( array(
			'{"diagnostic_code":"http_timeout"}'           => array( 'Failure cause' => 'Request timed out' ),
			'{"diagnostic_code":"dns_failed"}'             => array( 'Failure cause' => 'DNS lookup failed' ),
			'{"diagnostic_code":"blocked_by_site"}'        => array( 'Failure cause' => 'Outbound request blocked by this site' ),
			'{"diagnostic_code":"credential_missing"}'     => array( 'Failure cause' => 'No credential is saved for this request' ),
			'{"diagnostic_code":"http_401"}'               => array( 'Failure cause' => 'Authentication rejected (HTTP 401)' ),
			'{"diagnostic_code":"http_404"}'               => array( 'Failure cause' => 'Repository or release not found (HTTP 404)' ),
			'{"diagnostic_code":"not_modified"}'           => array(),
			'{"diagnostic_code":"unclosed_secret_canary"}' => array(),
		) as $json => $expected ) {
			self::assertSame( $expected, DeploymentOutcomeMessage::activity_facts( $json ), $json );
		}
	}

	/** @param list<string> $omitted */
	private static function assert_single_link_html( string $html, string $expected_fragment, array $omitted = array(), string $label = '' ): void {
		self::assertSame( 1, substr_count( $html, '<a ' ), $label );
		self::assertStringContainsString( $expected_fragment, $html, $label );
		if ( array() !== $omitted ) {
			self::assert_omits_all( $html, $omitted, $label );
		}
	}

	/**
	 * @param array<string, bool> $capabilities
	 * @param callable(): void    $callback
	 */
	private static function with_capabilities( array $capabilities, callable $callback ): void {
		$previous                                 = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
		try {
			$callback();
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous;
			}
		}
	}

	/** @param callable(): void $callback */
	private static function with_multisite( callable $callback ): void {
		$previous                                      = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		try {
			$callback();
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			} else {
				$GLOBALS['ran_booster_package_view_multisite'] = $previous;
			}
		}
	}

	/** @param callable(): void $callback */
	private static function with_wp_version( string $version, callable $callback ): void {
		$had_wp  = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp = $GLOBALS['wp_version'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated site WordPress version for branch compatibility assertions.
		$GLOBALS['wp_version'] = $version;
		try {
			$callback();
		} finally {
			if ( $had_wp ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores prior WordPress version fixture.
				$GLOBALS['wp_version'] = $prev_wp;
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}
}
