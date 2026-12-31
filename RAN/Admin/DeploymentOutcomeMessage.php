<?php
/**
 * Administrator-facing copy and closed HTML link formatter for deployment outcomes.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentOutcome;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\Secrets\CredentialAuthority;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

/** Administrator-facing copy for the closed deployment outcome set. */
final class DeploymentOutcomeMessage {

	/**
	 * Badge tone map for Activity and deployment states across Overview, Dashboard widget, and Activity tables.
	 *
	 * @var array<string, 'pending'|'ok'|'error'>
	 */
	public const array ACTIVITY_STATE_TONES = array(
		'queued'          => 'pending',
		'running'         => 'pending',
		'succeeded'       => 'ok',
		'updated'         => 'ok',
		'failed'          => 'error',
		'needs_attention' => 'error',
	);

	/**
	 * Stripe tone map for compact Recent Activity lists (Overview and Dashboard widget).
	 *
	 * @var array<string, 'pending'|'warning'|'ok'|'error'>
	 */
	public const array ACTIVITY_STRIPE_TONES = array(
		'queued'          => 'pending',
		'running'         => 'pending',
		'incomplete'      => 'warning',
		'partial'         => 'warning',
		'needs_review'    => 'warning',
		'warning'         => 'warning',
		'succeeded'       => 'ok',
		'updated'         => 'ok',
		'failed'          => 'error',
		'needs_attention' => 'error',
	);

	/** StatusBadge tone for an Activity or deployment state, defaulting to `neutral`. */
	public static function activity_state_tone( string $state ): string {
		return self::ACTIVITY_STATE_TONES[ $state ] ?? 'neutral';
	}

	/** Accent stripe tone for compact Activity rows, defaulting to `neutral`. */
	public static function activity_stripe_tone( string $state ): string {
		return self::ACTIVITY_STRIPE_TONES[ $state ] ?? 'neutral';
	}

	/** Display label for an Activity or deployment state, using `$fallback` (or `Unknown`) when unmapped. */
	public static function activity_state_label( string $state, ?string $fallback = null ): string {
		return match ( $state ) {
			'queued'          => __( 'Queued', 'ran-booster' ),
			'running'         => __( 'Running', 'ran-booster' ),
			'incomplete'      => __( 'Unconfirmed', 'ran-booster' ),
			'succeeded'       => __( 'Succeeded', 'ran-booster' ),
			'updated'         => __( 'Updated', 'ran-booster' ),
			'failed'          => __( 'Failed', 'ran-booster' ),
			'rejected'        => __( 'Rejected', 'ran-booster' ),
			'skipped'         => __( 'Skipped', 'ran-booster' ),
			'needs_attention' => __( 'Needs attention', 'ran-booster' ),
			default           => $fallback ?? __( 'Unknown', 'ran-booster' ),
		};
	}

	/** Display label for a deployment attempt origin (`manual` or `webhook`). */
	public static function activity_origin_label( string $origin ): string {
		return match ( $origin ) {
			'manual'  => __( 'Manual administrator action', 'ran-booster' ),
			'webhook' => __( 'Repository webhook', 'ran-booster' ),
			default   => $origin,
		};
	}

	/**
	 * Closed administrator-facing copy for an Activity status and reason pair, falling back to generic status copy.
	 */
	public static function for_activity( string $status, string $reason, string $message = '', mixed $encoded_facts = null ): string {
		return self::resolve_activity_copy( $status, $reason, $message, false, encoded_facts: $encoded_facts );
	}

	/**
	 * Escaped HTML copy for an Activity status and reason pair, linking actionable recovery destinations
	 * when the current user holds the target destination capability and context is available.
	 *
	 * Plain-text callers keep for_activity(); unauthorized users or rows without context fall back to plain text.
	 */
	public static function for_activity_html(
		string $status,
		string $reason,
		string $message = '',
		string $provider_code = '',
		string $package_type = '',
		string $package_identifier = '',
		mixed $encoded_facts = null
	): string {
		return self::resolve_activity_copy( $status, $reason, $message, true, $provider_code, $package_type, $package_identifier, $encoded_facts );
	}

	/**
	 * Shared resolver for plain-text and HTML Activity outcome copy so both surfaces stay aligned.
	 */
	private static function resolve_activity_copy(
		string $status,
		string $reason,
		string $message,
		bool $as_html,
		string $provider_code = '',
		string $package_type = '',
		string $package_identifier = '',
		mixed $encoded_facts = null
	): string {
		if ( 'incomplete' === $status && 'release_update.unconfirmed' !== $reason ) {
			$incomplete = __( 'Completion not recorded', 'ran-booster' );
			return $as_html ? esc_html( $incomplete ) : $incomplete;
		}
		if ( '' !== $message ) {
			return $as_html ? esc_html( $message ) : $message;
		}
		$release_update = self::release_update_activity_copy( $status, $reason, $encoded_facts );
		if ( null !== $release_update ) {
			return $as_html ? esc_html( $release_update ) : $release_update;
		}

		$can_link               = $as_html && current_user_can( 'manage_options' );
		$can_manage_credentials = $can_link && CredentialAuthority::held();
		$admin_url              = $can_link ? AdminRoutes::admin_url() : '';
		$unmatched              = null;
		$has_link               = false;

		switch ( $reason ) {
			case 'webhook.skipped.needs_attention':
				$url       = $can_link ? self::package_activity_url( $provider_code, $package_type, $package_identifier ) : null;
				$has_link  = null !== $url;
				$unmatched = self::format_linked_sentence(
					/* translators: 1: opening link tag to package Activity, or empty string; 2: closing link tag, or empty string. */
					__( 'Push received; an %1$searlier deployment%2$s needs review first.', 'ran-booster' ),
					$as_html,
					$url
				);
				break;
			case 'webhook.rejected.secret_store_unavailable':
				$url       = $can_link ? $admin_url . '?page=ran-booster-settings#ran-booster-storage' : null;
				$has_link  = null !== $url;
				$unmatched = self::format_linked_sentence(
					/* translators: 1: opening link tag to Secure credential storage in Settings, or empty string; 2: closing link tag, or empty string. */
					__( 'Delivery refused; Booster could not read its %1$swebhook secrets%2$s.', 'ran-booster' ),
					$as_html,
					$url
				);
				break;
			case 'webhook.rejected.profile_invalid':
			case 'webhook.rejected.secret_invalid':
				$url       = $can_manage_credentials ? self::provider_view_url( $admin_url, $provider_code, 'signing-secrets' ) : null;
				$has_link  = null !== $url;
				$unmatched = self::format_linked_sentence(
					/* translators: 1: opening link tag to provider Webhook secrets, or empty string; 2: closing link tag, or empty string. */
					__( 'Delivery refused; a saved webhook secret is not valid. %1$sSave it again%2$s.', 'ran-booster' ),
					$as_html,
					$url
				);
				break;
			case 'webhook.rejected.profiles_over_limit':
				$url       = $can_manage_credentials ? self::provider_view_url( $admin_url, $provider_code, 'signing-secrets' ) : null;
				$has_link  = null !== $url;
				$unmatched = self::format_linked_sentence(
					/* translators: 1: opening link tag to provider Webhook secrets, or empty string; 2: closing link tag, or empty string. */
					__( 'Delivery refused; this Git provider has more webhook secrets than its limit. %1$sRemove secrets%2$s or raise RAN_BOOSTER_MAX_WEBHOOK_SECRETS.', 'ran-booster' ),
					$as_html,
					$url
				);
				break;
			case 'webhook.unmatched.paused':
				$url       = $can_link ? $admin_url . '?page=ran-booster-settings#ran-booster-general-branch_sources' : null;
				$has_link  = null !== $url;
				$unmatched = self::format_linked_sentence(
					/* translators: 1: opening link tag to Branch sources in Booster Settings, or empty string; 2: closing link tag, or empty string. */
					__( 'Push received; updates are paused by a %1$ssite setting%2$s.', 'ran-booster' ),
					$as_html,
					$url
				);
				break;
			default:
				$plain_unmatched = match ( $reason ) {
					'webhook.unmatched.no_candidate' => __( 'Push received; no managed package uses this repository.', 'ran-booster' ),
					'webhook.unmatched.release_source' => __( 'Push received; the package updates from releases, not a branch.', 'ran-booster' ),
					'webhook.unmatched.policy_not_automatic' => __( 'Push received; the package\'s updates are not set to Automatic.', 'ran-booster' ),
					'webhook.unmatched.branch_mismatch' => __( 'Push received; the package follows another branch.', 'ran-booster' ),
					'webhook.unmatched.repository_id_mismatch' => __( 'Push received; the repository ID does not match the package\'s.', 'ran-booster' ),
					'webhook.unmatched.repository_renamed' => __( 'Push received; the repository appears to have been renamed or moved. Confirm the current name on the provider, then stop managing the package without deleting it and connect it again under the new repository name.', 'ran-booster' ),
					'webhook.unmatched.working_copy' => __( 'Push received; the package is a version-controlled working copy.', 'ran-booster' ),
					'webhook.unmatched.file_mods_disabled' => __( 'Push received; WordPress file modifications are disabled for this site.', 'ran-booster' ),
					default => null,
				};
				if ( null !== $plain_unmatched ) {
					$unmatched = $as_html ? esc_html( $plain_unmatched ) : $plain_unmatched;
				}
				break;
		}

		if ( null !== $unmatched ) {
			$logging_url = ( $can_link && ! $has_link ) ? $admin_url . '?page=ran-booster&tab=troubleshooting&panel=logging' : null;
			$note        = self::format_linked_sentence(
				/* translators: 1: opening link tag to Troubleshooting logging, or empty string; 2: closing link tag, or empty string. */
				__( 'Repeats within an hour are not listed; turn on %1$sdebug logging%2$s to see them.', 'ran-booster' ),
				$as_html,
				$logging_url
			);

			return $unmatched . ' ' . $note;
		}

		if ( 'credential_expired' === $reason ) {
			$credentials_url = $can_manage_credentials ? self::provider_view_url( $admin_url, $provider_code, 'credentials' ) : null;

			return self::format_linked_sentence(
				/* translators: 1: opening link tag to provider Credentials, or empty string; 2: closing link tag, or empty string. */
				__( 'The selected credential has expired. %1$sReplace or update it%2$s.', 'ran-booster' ),
				$as_html,
				$credentials_url
			);
		}

		$plain = match ( $reason ) {
			'addon.source_tables_missing' => __( 'The add-on could not find the expected source plugin database tables.', 'ran-booster' ),
			'addon.source_schema_unsupported' => __( 'The installed source plugin schema or API version is not supported by this add-on.', 'ran-booster' ),
			'addon.source_read_failed' => __( 'The add-on encountered a database error while reading source plugin records.', 'ran-booster' ),
			'blueprint.exported' => __( 'Blueprint exported.', 'ran-booster' ),
			'diagnostics.partial' => __( 'Diagnostics returned a partial report.', 'ran-booster' ),
			'diagnostics.passed' => __( 'Diagnostics passed.', 'ran-booster' ),
			'diagnostics.failed' => __( 'Diagnostics reported failures.', 'ran-booster' ),
			'diagnostics.warning' => __( 'Diagnostics reported warnings.', 'ran-booster' ),
			'diagnostics.not_configured' => __( 'Diagnostics found missing configuration.', 'ran-booster' ),
			'webhook.operation_succeeded' => __( 'Webhook operation completed.', 'ran-booster' ),
			'webhook.operation_skipped' => __( 'Webhook test ping is not supported by this Git provider.', 'ran-booster' ),
			'webhook.operation_failed' => __( 'Webhook operation failed.', 'ran-booster' ),
			'webhook.remote_unconfirmed' => __( 'The remote webhook outcome is unconfirmed.', 'ran-booster' ),
			'webhook.local_persistence_conflict', 'webhook.local_persistence_unconfirmed' => __( 'Remote webhook work completed; local persistence is unconfirmed.', 'ran-booster' ),
			'subdirectory_unavailable' => __( 'The configured package subdirectory could not be found or inspected in the repository archive.', 'ran-booster' ),
			'subdirectory_unverified' => __( 'The configured repository subdirectory could not be verified.', 'ran-booster' ),
			'ref_not_found' => __( 'The saved branch could not be found. Check the branch name on the provider.', 'ran-booster' ),
			'redirect_blocked' => DeploymentOutcome::message_for_code( 'provider_redirected' ),
			'credential_rejected' => DeploymentOutcome::message_for_code( 'provider_credential_rejected' ),
			'credential_store_unavailable', 'credential_unavailable' => DeploymentOutcome::message_for_code( 'provider_credential_unavailable' ),
			'permission_denied', 'access_denied' => DeploymentOutcome::message_for_code( 'provider_access_denied' ),
			'repository_not_found_or_no_access', 'not_found_or_no_access' => DeploymentOutcome::message_for_code( 'provider_repository_missing' ),
			'repository_identity_changed', 'repository_changed' => DeploymentOutcome::message_for_code( 'provider_repository_changed' ),
			'plan_feature_unavailable' => DeploymentOutcome::message_for_code( 'provider_plan_feature_unavailable' ),
			'provider_unreachable' => __( 'The Git provider could not be reached during the branch check. Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules, then run the check again.', 'ran-booster' ),
			'unable_to_check' => __( 'The branch check could not complete. Review the package settings and try again.', 'ran-booster' ),
			'provider_unavailable' => DeploymentOutcome::message_for_code( 'provider_unavailable' ),
			'verified' => __( 'Repository branch and archive verified.', 'ran-booster' ),
			'update_available' => __( 'A newer release is available.', 'ran-booster' ),
			'newer_release_observed' => __( 'A newer release was found. It was not offered.', 'ran-booster' ),
			'no_candidates' => __( 'No published releases were found.', 'ran-booster' ),
			'no_newer_candidate' => __( 'No newer release was found.', 'ran-booster' ),
			'candidate_not_newer' => __( 'The release candidate is not newer than the installed version.', 'ran-booster' ),
			'not_modified' => __( 'No release changes since the last check.', 'ran-booster' ),
			'candidate_rejected', 'candidate_not_eligible' => __( 'The release candidate is not eligible for installation.', 'ran-booster' ),
			'candidate_admission_rejected' => __( 'The release candidate was not admitted for installation.', 'ran-booster' ),
			'policy_disabled', 'policy_forced_off' => __( 'Release checks are disabled by update policy.', 'ran-booster' ),
			'discovery_not_admitted', 'runtime_not_ready', 'runtime_unavailable', 'invalid_configuration', 'unsupported_provider' => __( 'Release discovery could not start.', 'ran-booster' ),
			'release_list_failed', 'release_unavailable' => __( 'The available releases could not be retrieved.', 'ran-booster' ),
			'repository_access_unavailable' => __( 'The Git provider could not access this repository. Check that the repository exists and the saved credential has access.', 'ran-booster' ),
			'search_exhausted' => __( 'Booster reached its search limit before finding a matching release.', 'ran-booster' ),
			'operation_failed' => __( 'Booster could not finish the release check. Review the failure cause if shown, or try again later.', 'ran-booster' ),
			'cleanup_failed' => __( 'Temporary release files could not be cleaned up after the check. Check temporary-file permissions and try again.', 'ran-booster' ),
			'candidate_list_invalid' => __( 'The available release list could not be validated.', 'ran-booster' ),
			'rate_limited' => __( 'The Git provider rate-limited this lookup. Try again later.', 'ran-booster' ),
			'runtime_identity_invalid' => __( 'The installed package identity could not be verified.', 'ran-booster' ),
			'filesystem_unavailable', 'filesystem_unsupported' => __( 'Booster requires the direct WordPress filesystem method. Configure the direct filesystem method, then retry.', 'ran-booster' ),
			'parent_vcs_checkout' => DeploymentOutcome::message_for_code( 'parent_vcs_checkout' ),
			'offer_token_unavailable' => __( 'The release offer could not be recorded.', 'ran-booster' ),
			'package_incompatible' => __( 'The published release package is not compatible with this package or site.', 'ran-booster' ),
			'candidate_invalid', 'candidate_inspection_failed', 'candidate_descriptor_mismatch', 'candidate_validation_failed', 'invalid_release', 'release_changed' => __( 'The release candidate could not be verified.', 'ran-booster' ),
			'release_updated' => __( 'Installed published release update.', 'ran-booster' ),
			'release_enabled' => __( 'Switched package to published releases.', 'ran-booster' ),
			'release_switch_refused' => __( 'Switch to published releases was refused before installation.', 'ran-booster' ),
			'release_switch_failed' => __( 'Switch to published releases did not complete.', 'ran-booster' ),
			'branch_restored' => __( 'Switched package to branch.', 'ran-booster' ),
			'branch_switch_refused' => __( 'Switch to branch was refused before installation.', 'ran-booster' ),
			'branch_switch_failed' => __( 'Switch to branch did not complete.', 'ran-booster' ),
			'authority_changed' => __( 'Published release update was refused because package settings changed.', 'ran-booster' ),
			'unsupported_context' => __( 'Published release update was refused in this update context.', 'ran-booster' ),
			'upgrader_failed' => __( 'Published release update failed during WordPress installation.', 'ran-booster' ),
			'install_rejected' => __( 'Published release installation was refused before installation.', 'ran-booster' ),
			'install_failed' => __( 'Published release installation did not complete.', 'ran-booster' ),
			'package_unlinked' => __( 'Booster stopped managing this package.', 'ran-booster' ),
			'package_recovery_unlinked' => __( 'Booster stopped managing this package through recovery.', 'ran-booster' ),
			'package_deleted' => __( 'Package deleted and no longer managed by Booster.', 'ran-booster' ),
			'package_unlink_failed' => __( 'Stopping management for this package failed.', 'ran-booster' ),
			'package_recovery_failed' => __( 'Stopping management through recovery failed.', 'ran-booster' ),
			'stale' => __( 'Package settings changed before removal started.', 'ran-booster' ),
			'unsafe_path', 'shared_plugin_directory' => __( 'Package deletion was blocked because the installed path is not isolated.', 'ran-booster' ),
			'working_copy' => __( 'Package deletion was blocked because the installed package is a version-controlled working copy.', 'ran-booster' ),
			'active_dependents' => __( 'Plugin deletion was blocked because active plugins depend on it.', 'ran-booster' ),
			'deactivation_failed' => __( 'Plugin could not be deactivated before deletion.', 'ran-booster' ),
			'files_still_present', 'deletion_failed' => __( 'WordPress could not confirm package file deletion.', 'ran-booster' ),
			'management_state_uncertain', 'operation_lock_failed' => __( 'Package removal state could not be confirmed.', 'ran-booster' ),
			'operation_in_progress' => __( 'Another package operation is in progress.', 'ran-booster' ),
			'theme_active', 'theme_has_children', 'theme_parent_in_use' => __( 'Theme deletion was blocked because the theme is still in use.', 'ran-booster' ),
			'credential.deleted' => __( 'Repository credential removed.', 'ran-booster' ),
			'credential.delete_failed' => __( 'Repository credential could not be removed.', 'ran-booster' ),
			'storage_configured' => __( 'Encrypted credential storage created.', 'ran-booster' ),
			'storage_adopted' => __( 'Encrypted credential storage recovered.', 'ran-booster' ),
			'storage_reset' => __( 'Empty credential storage reset.', 'ran-booster' ),
			'storage_site_origin_confirmed' => __( 'Credential storage confirmed for this site address.', 'ran-booster' ),
			'storage_reset_refused', 'storage_reset_failed', 'recovery_write_failed', 'provisioner_unavailable', 'provisioning_failed', 'storage_recovery_failed', 'site_origin_confirm_failed' => __( 'Secure storage operation did not complete.', 'ran-booster' ),
			default => match ( $status ) {
				'succeeded' => __( 'Check completed.', 'ran-booster' ),
				'skipped' => __( 'Check skipped.', 'ran-booster' ),
				'rejected' => __( 'Check rejected.', 'ran-booster' ),
				default => __( 'Check could not complete.', 'ran-booster' ),
			},
		};

		return $as_html ? esc_html( $plain ) : $plain;
	}

	private static function release_update_activity_copy( string $status, string $reason, mixed $encoded_facts ): ?string {
		$facts = match ( true ) {
			is_array( $encoded_facts ) => $encoded_facts,
			is_string( $encoded_facts ) && strlen( $encoded_facts ) <= 4096 => json_decode( $encoded_facts, true ),
			default => null,
		};
		$raw     = is_array( $facts ) ? ( $facts['offered_version'] ?? null ) : null;
		$version = is_string( $raw ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $raw ) && ! CredentialShapedRef::matches( $raw ) ? $raw : null;

		return match ( true ) {
			/* translators: %s: offered release version. */
			'release_update.unconfirmed' === $reason && in_array( $status, array( 'incomplete', 'needs_attention', 'needs_review' ), true ) => null !== $version ? sprintf( __( 'Update to %s may not have finished. Check the installed version.', 'ran-booster' ), $version ) : __( 'The latest release update may not have finished. Check the installed version.', 'ran-booster' ),
			/* translators: %s: offered release version. */
			'failed' === $status && in_array( $reason, array( 'upgrader_failed', 'install_failed' ), true ) => null !== $version ? sprintf( __( 'Update to %s failed.', 'ran-booster' ), $version ) : __( 'The latest release update failed.', 'ran-booster' ),
			/* translators: %s: offered release version. */
			'rejected' === $status && in_array( $reason, array( 'install_rejected', 'authority_changed', 'unsupported_context', 'target_is_working_copy', 'policy_blocked', 'binding_fence_lost', 'maintenance_active' ), true ) => null !== $version ? sprintf( __( 'Update to %s was refused.', 'ran-booster' ), $version ) : __( 'The latest release update was refused.', 'ran-booster' ),
			default => null,
		};
	}

	private static function format_linked_sentence( string $template, bool $as_html, ?string $url = null ): string {
		if ( ! $as_html ) {
			return sprintf( $template, '', '' );
		}
		$escaped = esc_html( $template );
		if ( null === $url || '' === $url ) {
			return sprintf( $escaped, '', '' );
		}

		return sprintf( $escaped, '<a href="' . esc_url( $url ) . '">', '</a>' );
	}

	private static function package_activity_url( string $provider_code, string $package_type, string $package_identifier ): ?string {
		$url = FeedbackFlash::activity_url( $provider_code, $package_type, $package_identifier );

		return str_contains( $url, '&activity_package=' ) ? $url : null;
	}

	private static function provider_view_url( string $admin_url, string $provider_code, string $view ): ?string {
		if ( '' === $provider_code ) {
			return null;
		}
		try {
			$normalized = ProviderCode::parse( $provider_code )->value;
		} catch ( InvalidProviderCode ) {
			return null;
		}

		return ProviderTabLinks::link( null, $admin_url, $normalized, '&view=' . rawurlencode( $view ) );
	}

	/** @return array<string, string> Closed, display-safe observation details. */
	public static function activity_facts( mixed $encoded ): array {
		$facts = is_string( $encoded ) && strlen( $encoded ) <= 4096 ? json_decode( $encoded, true ) : null;
		if ( ! is_array( $facts ) ) {
			return array();
		}
		$details = array();
		foreach ( array(
			'addon_slug'                => array( __( 'Add-on', 'ran-booster' ), 'addon_slug' ),
			'error_code'                => array( __( 'Error code', 'ran-booster' ), 'error_code' ),
			'plugin_count'              => array( __( 'Plugins', 'ran-booster' ), 'export_count' ),
			'theme_count'               => array( __( 'Themes', 'ran-booster' ), 'export_count' ),
			'credential_count'          => array( __( 'Credentials', 'ran-booster' ), 'export_count' ),
			'diagnostic_passed'         => array( __( 'Diagnostics passed', 'ran-booster' ), 'count' ),
			'diagnostic_warning'        => array( __( 'Diagnostic warnings', 'ran-booster' ), 'count' ),
			'diagnostic_failed'         => array( __( 'Diagnostics failed', 'ran-booster' ), 'count' ),
			'diagnostic_not_configured' => array( __( 'Diagnostics not configured', 'ran-booster' ), 'count' ),
			'expiry_state'              => array( __( 'Credential expiry', 'ran-booster' ), array( 'not_reported', 'unknown', 'known' ) ),
			'expires_at'                => array( __( 'Credential expires (UTC)', 'ran-booster' ), 'date' ),
			'webhook_state'             => array( __( 'Webhook operation', 'ran-booster' ), array( 'succeeded', 'partial', 'ambiguous', 'failed' ) ),
			'webhook_delivery'          => array( __( 'Webhook delivery', 'ran-booster' ), array( 'configured_pending_delivery', 'verified', 'unverified', 'unknown', 'absent' ) ),
			'webhook_persistence'       => array( __( 'Webhook local record', 'ran-booster' ), array( 'partial', 'unconfirmed', 'confirmed', 'not_confirmed' ) ),
			'webhook_local_code'        => array( __( 'Webhook local result code', 'ran-booster' ), 'code' ),
			'partial_reason'            => array( __( 'Diagnostic partial-result reason', 'ran-booster' ), array( 'local_incomplete', 'deadline_exhausted', 'remote_calls_exhausted', 'provider_unavailable', 'provider_results_invalid', 'result_limit_exhausted' ) ),
			'branch_detail'             => array( __( 'Branch detail', 'ran-booster' ), 'branch_detail' ),
			'diagnostic_code'           => array( __( 'Failure cause', 'ran-booster' ), ManagedReleaseTargetRegistrar::CHECK_FAULT_REASONS ),
		) as $key => [ $label, $allowed ] ) {
			$value = $facts[ $key ] ?? null;
			$date  = 'date' === $allowed && is_string( $value ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value ) : false;
			if ( ( 'count' === $allowed && is_int( $value ) && $value >= 0 && $value <= 8 )
				|| ( 'export_count' === $allowed && is_int( $value ) && $value >= 0 && $value <= 999999 )
				|| ( 'addon_slug' === $allowed && is_string( $value ) && \RAN\Activity\ActivityStore::valid_addon_slug( $value ) )
				|| ( 'error_code' === $allowed && is_int( $value ) && $value >= 0 && $value <= 999999 )
				|| ( 'date' === $allowed && is_string( $value ) && $date instanceof \DateTimeImmutable && $date->format( 'Y-m-d\TH:i:s\Z' ) === $value && 'known' === ( $facts['expiry_state'] ?? null ) )
				|| ( 'code' === $allowed && is_string( $value ) && 1 === preg_match( '/\A[a-z0-9][a-z0-9_.-]{0,95}\z/', $value ) )
				|| ( 'branch_detail' === $allowed && null !== \RAN\Logging\BoosterLogger::screened_branch_detail( $value ) )
				|| ( is_array( $allowed ) && is_string( $value ) && in_array( $value, $allowed, true ) ) ) {
				$details[ $label ] = 'export_count' === $allowed
					? self::export_list( (int) $value, $facts[ 'exported_' . str_replace( '_count', 's', $key ) ] ?? null )
					: ( ! is_array( $allowed ) ? (string) $value : match ( $value ) {
						'unknown' => __( 'Unknown', 'ran-booster' ), 'known' => __( 'Known', 'ran-booster' ), 'not_reported' => __( 'Not reported', 'ran-booster' ),
						'succeeded' => __( 'Completed', 'ran-booster' ), 'failed' => __( 'Failed', 'ran-booster' ), 'partial' => __( 'Partially completed', 'ran-booster' ), 'ambiguous' => __( 'Outcome uncertain', 'ran-booster' ),
						'configured_pending_delivery' => __( 'Configured; delivery not yet verified', 'ran-booster' ), 'verified' => __( 'Verified', 'ran-booster' ), 'unverified' => __( 'Not verified', 'ran-booster' ), 'absent' => __( 'Absent', 'ran-booster' ),
						'confirmed' => __( 'Confirmed', 'ran-booster' ), 'unconfirmed', 'not_confirmed' => __( 'Not confirmed', 'ran-booster' ),
						'http_timeout' => __( 'Request timed out', 'ran-booster' ), 'dns_failed' => __( 'DNS lookup failed', 'ran-booster' ), 'tls_failed' => __( 'TLS connection failed', 'ran-booster' ), 'blocked_by_site' => __( 'Outbound request blocked by this site', 'ran-booster' ), 'transport_other' => __( 'Network transport error', 'ran-booster' ), 'redirect_blocked' => __( 'Redirect blocked', 'ran-booster' ), 'signed_url_expired' => __( 'Download link expired', 'ran-booster' ),
						'http_401' => __( 'Authentication rejected (HTTP 401)', 'ran-booster' ), 'http_403' => __( 'Access denied (HTTP 403)', 'ran-booster' ), 'http_404' => __( 'Repository or release not found (HTTP 404)', 'ran-booster' ), 'http_422' => __( 'Provider rejected request (HTTP 422)', 'ran-booster' ), 'http_5xx' => __( 'Git provider server error (HTTP 5xx)', 'ran-booster' ),
						'rate_limited' => __( 'Rate limited', 'ran-booster' ), 'rate_limited_secondary' => __( 'Secondary rate limit', 'ran-booster' ), 'plan_feature_unavailable' => __( 'Provider plan feature unavailable', 'ran-booster' ), 'repository_identity_changed' => __( 'Repository identity changed', 'ran-booster' ),
						'response_invalid' => __( 'Unexpected provider response', 'ran-booster' ), 'response_too_large' => __( 'Provider response exceeded size limit', 'ran-booster' ), 'credential_missing' => __( 'No credential is saved for this request', 'ran-booster' ), 'credential_resolver_failed' => __( 'Saved credential could not be read', 'ran-booster' ), 'credential_format_invalid' => __( 'Saved credential format is invalid', 'ran-booster' ),
						'runtime_unavailable' => __( 'Updater runtime unavailable', 'ran-booster' ), 'operation_failed' => __( 'Release check operation failed', 'ran-booster' ), 'search_exhausted' => __( 'Release search limit reached', 'ran-booster' ), 'temp_unwritable' => __( 'Temporary directory is not writable', 'ran-booster' ),
						default => (string) $value,
					} );
			}
		}
		return $details;
	}

	/** An export count, followed by the names recorded with it; never more names than the count. */
	private static function export_list( int $count, mixed $names ): string {
		$listed = array_slice( is_string( $names ) && '' !== $names ? explode( "\x1F", $names ) : array(), 0, $count );
		if ( array() === $listed ) {
			return (string) $count;
		}
		$more = $count - count( $listed );
		if ( 0 === $more ) {
			// One name is used as is: wp_sprintf() would read a name such as "%l" as a directive.
			$text = 1 === count( $listed ) ? $listed[0] : wp_sprintf( '%l', $listed );
		} else {
			/* translators: 1: names of the listed items, joined by the site's list separator, 2: number of further items that are not listed. */
			$text = sprintf( _n( '%1$s and %2$d more', '%1$s and %2$d more', $more, 'ran-booster' ), implode( wp_get_list_item_separator(), $listed ), $more );
		}
		/* translators: 1: number of items exported, 2: their names. */
		return sprintf( __( '%1$d (%2$s)', 'ran-booster' ), $count, $text );
	}

	/**
	 * Field-level install error copy for missing subfolders or missing plugin/theme headers (#928).
	 *
	 * Returns plain text; HTML surfaces escape the returned message before output.
	 */
	public static function for_install_subdirectory(
		string $code,
		string $package_type,
		?string $subdirectory,
		?string $branch = null
	): ?string {
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true ) ) {
			return null;
		}
		$path        = null === $subdirectory ? '' : trim( $subdirectory );
		$branch_name = null === $branch ? '' : trim( $branch );

		if ( DeploymentOutcome::CODE_PACKAGE_SUBDIRECTORY_MISSING === $code ) {
			if ( '' === $path ) {
				return null;
			}

			return '' !== $branch_name
				? sprintf(
					/* translators: 1: repository subdirectory path, 2: branch name. */
					__( 'No folder %1$s on %2$s.', 'ran-booster' ),
					$path,
					$branch_name
				)
				: sprintf(
					/* translators: %s: repository subdirectory path. */
					__( 'No folder %s in the repository archive.', 'ran-booster' ),
					$path
				);
		}

		$is_header_missing = DeploymentOutcome::CODE_PACKAGE_HEADER_MISSING === $code
			|| ( 'plugin' === $package_type && DeploymentOutcome::CODE_PACKAGE_PLUGIN_MISSING === $code )
			|| ( 'theme' === $package_type && DeploymentOutcome::CODE_PACKAGE_THEME_MISSING === $code );
		if ( ! $is_header_missing ) {
			return null;
		}

		if ( '' !== $path ) {
			return 'plugin' === $package_type
				? sprintf(
					/* translators: %s: repository subdirectory path. */
					__( '%s has no plugin header. Enter the folder that holds the main plugin file.', 'ran-booster' ),
					$path
				)
				: sprintf(
					/* translators: %s: repository subdirectory path. */
					__( '%s has no theme header. Enter the folder that holds the main stylesheet (style.css).', 'ran-booster' ),
					$path
				);
		}

		return 'plugin' === $package_type
			? __( 'The repository root has no plugin. Enter the folder that contains it.', 'ran-booster' )
			: __( 'The repository root has no theme. Enter the folder that contains it.', 'ran-booster' );
	}

	/**
	 * Escaped HTML for an archive that holds the other package type (#1534).
	 *
	 * Install links the other type's Install form. A managed package (no URL) points at its own branch settings instead.
	 */
	public static function for_package_type_mismatch( string $package_type, ?string $install_url ): string {
		$theme_held = 'theme' !== $package_type;
		if ( null === $install_url ) {
			return esc_html(
				$theme_held
					? __( 'This branch holds a theme, not a plugin. Check the branch and subdirectory settings.', 'ran-booster' )
					: __( 'This branch holds a plugin, not a theme. Check the branch and subdirectory settings.', 'ran-booster' )
			);
		}
		$link = '<a href="' . esc_url( $install_url ) . '">'
			. esc_html( $theme_held ? __( 'Install a theme', 'ran-booster' ) : __( 'Install a plugin', 'ran-booster' ) )
			. '</a>';

		return $theme_held
			/* translators: %s: link to the Install a theme form. */
			? sprintf( esc_html__( 'This repository holds a theme. Install it from %s.', 'ran-booster' ), $link )
			/* translators: %s: link to the Install a plugin form. */
			: sprintf( esc_html__( 'This repository holds a plugin. Install it from %s.', 'ran-booster' ), $link );
	}

	/**
	 * The same copy as DeploymentOutcome::message_for_code() as escaped HTML, linking Troubleshooting
	 * logging, Download limits, Secure credential storage, Branch sources in Settings, Booster
	 * Extensions, and — when explicitly requested by a non-Activity HTML surface — Activity.
	 *
	 * Only HTML surfaces call this. Plain-text surfaces keep DeploymentOutcome::message_for_code(),
	 * and a reader who lacks authority gets the phrase unlinked.
	 */
	public static function for_code_html(
		string $code,
		mixed $encoded_facts = null,
		string $provider_label = '',
		?int $now = null,
		bool $link_activity = false
	): string {
		$rate_limit = DeploymentOutcome::rate_limit_facts( $code, $encoded_facts, $provider_label, $now );
		if ( null !== $rate_limit ) {
			return ProviderFailure::rate_limit_html( $rate_limit, $now );
		}
		$can_link  = current_user_can( 'manage_options' );
		$admin_url = $can_link ? AdminRoutes::admin_url() : '';
		if ( 'source_paused' === $code ) {
			return self::format_linked_sentence(
				/* translators: 1: opening link tag to the setting, or nothing; 2: closing link tag, or nothing. */
				__( 'Updates are paused by a %1$ssite setting%2$s.', 'ran-booster' ),
				true,
				$can_link ? $admin_url . '?page=ran-booster-settings#ran-booster-general-branch_sources' : null
			);
		}
		if ( 'provider_unregistered' === $code ) {
			return self::format_linked_sentence(
				/* translators: 1: opening link tag to Booster Extensions, or empty string; 2: closing link tag, or empty string. */
				__( 'The saved Git provider is not active on this site. Activate the %1$sprovider add-on%2$s and try again.', 'ran-booster' ),
				true,
				$can_link ? $admin_url . '?page=ran-booster-extensions' : null
			);
		}
		$text = esc_html( DeploymentOutcome::message_for_code( $code, $encoded_facts, $provider_label, $now ) );
		if ( ! $can_link ) {
			return $text;
		}
		$replacements = array(
			DeploymentOutcome::logging_label()            => '?page=ran-booster&tab=troubleshooting&panel=logging',
			DeploymentOutcome::download_limits_label()    => '?page=ran-booster-settings#ran-booster-general-numeric',
			DeploymentOutcome::credential_storage_label() => '?page=ran-booster-settings#ran-booster-storage',
		);
		if ( $link_activity ) {
			if ( 'persistence_uncertain' === $code ) {
				$replacements[ __( 'deployment activity', 'ran-booster' ) ] = '?page=ran-booster&tab=troubleshooting&panel=activity';
			} elseif ( in_array( $code, self::ACTIVITY_OUTCOME_CODES, true ) ) {
				$replacements[ __( 'Activity', 'ran-booster' ) ] = '?page=ran-booster&tab=troubleshooting&panel=activity';
			}
		}
		foreach ( $replacements as $label => $query ) {
			$text = str_replace( esc_html( $label ), '<a href="' . esc_url( $admin_url . $query ) . '">' . esc_html( $label ) . '</a>', $text );
		}

		return $text;
	}

	/** Closed deployment outcomes whose copy directs operators to Activity. */
	private const ACTIVITY_OUTCOME_CODES = array(
		'lock_unavailable',
		'upgrader_failed',
		'worker_stopped',
		'interrupted',
		'restoration_uncertain',
		'installed_version_mismatch',
		'deployment_destination_exists',
		'deployment_maintenance_active',
	);
}
