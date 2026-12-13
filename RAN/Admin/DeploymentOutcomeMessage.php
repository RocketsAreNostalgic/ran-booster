<?php
/**
 * Administrator-facing copy and closed HTML link formatter for deployment outcomes.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Deployment\DeploymentOutcome;
use RAN\RepositoryProvider\ProviderFailure;

/** Administrator-facing copy for the closed deployment outcome set. */
final class DeploymentOutcomeMessage {

	/**
	 * The state to show for a stored deployment state. A run the source pause itself refused is stored as failed but is not a failure, so it reads as skipped.
	 */
	public static function display_state( string $state, ?string $outcome_code ): string {
		return 'failed' === $state && DeploymentOutcome::CODE_SOURCE_PAUSED === $outcome_code ? 'skipped' : $state;
	}

	/**
	 * Closed administrator-facing copy for an Activity status and reason pair, falling back to generic status copy.
	 */
	public static function for_activity( string $status, string $reason, string $message = '' ): string {
		if ( 'incomplete' === $status ) {
			return __( 'Completion not recorded', 'ran-booster' );
		}
		if ( '' !== $message ) {
			return $message;
		}
		$unmatched = match ( $reason ) {
			'webhook.unmatched.no_candidate' => __( 'Push received; no managed package uses this repository.', 'ran-booster' ),
			'webhook.unmatched.release_source' => __( 'Push received; the package updates from releases, not a branch.', 'ran-booster' ),
			'webhook.unmatched.policy_not_automatic' => __( 'Push received; the package\'s updates are not set to Automatic.', 'ran-booster' ),
			'webhook.unmatched.branch_mismatch' => __( 'Push received; the package follows another branch.', 'ran-booster' ),
			'webhook.unmatched.repository_id_mismatch' => __( 'Push received; the repository ID does not match the package\'s.', 'ran-booster' ),
			'webhook.unmatched.paused' => __( 'Push received; updates are paused by a site setting.', 'ran-booster' ),
			'webhook.unmatched.working_copy' => __( 'Push received; the package is a version-controlled working copy.', 'ran-booster' ),
			'webhook.skipped.needs_attention' => __( 'Push received; an earlier deployment needs review first.', 'ran-booster' ),
			'webhook.rejected.secret_store_unavailable' => __( 'Delivery refused; Booster could not read its webhook secrets.', 'ran-booster' ),
			'webhook.rejected.profile_invalid', 'webhook.rejected.secret_invalid' => __( 'Delivery refused; a saved webhook secret is not valid. Save it again.', 'ran-booster' ),
			'webhook.rejected.profiles_over_limit' => __( 'Delivery refused; this Git provider has more webhook secrets than its limit. Remove secrets or raise RAN_BOOSTER_MAX_WEBHOOK_SECRETS.', 'ran-booster' ),
			default => null,
		};
		if ( null !== $unmatched ) {
			return $unmatched . ' ' . __( 'Repeats within an hour are not listed; turn on debug logging to see them.', 'ran-booster' );
		}
		return match ( $reason ) {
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
			'webhook.operation_failed' => __( 'Webhook operation failed.', 'ran-booster' ),
			'webhook.remote_unconfirmed' => __( 'The remote webhook outcome is unconfirmed.', 'ran-booster' ),
			'webhook.local_persistence_conflict', 'webhook.local_persistence_unconfirmed' => __( 'Remote webhook work completed; local persistence is unconfirmed.', 'ran-booster' ),
			'subdirectory_unavailable' => __( 'The configured package subdirectory could not be found or inspected in the repository archive.', 'ran-booster' ),
			'subdirectory_unverified' => __( 'The configured repository subdirectory could not be verified.', 'ran-booster' ),
			'ref_not_found' => __( 'The saved branch could not be found. Check the branch name on the provider.', 'ran-booster' ),
			'redirect_blocked' => __( 'The branch lookup was redirected. The branch may have been renamed or the repository moved. Check the current name on the provider.', 'ran-booster' ),
			'credential_rejected' => self::for_code( 'provider_credential_rejected' ),
			'credential_expired' => __( 'The selected credential has expired. Replace or update it.', 'ran-booster' ),
			'credential_store_unavailable', 'credential_unavailable' => self::for_code( 'provider_credential_unavailable' ),
			'permission_denied', 'access_denied' => self::for_code( 'provider_access_denied' ),
			'repository_not_found_or_no_access', 'not_found_or_no_access' => self::for_code( 'provider_repository_missing' ),
			'repository_identity_changed', 'repository_changed' => self::for_code( 'provider_repository_changed' ),
			'provider_unreachable' => __( 'The Git provider could not be reached during the branch check. Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules, then run the check again.', 'ran-booster' ),
			'unable_to_check' => __( 'The branch check could not complete. Review the package settings and try again.', 'ran-booster' ),
			'provider_unavailable' => self::for_code( 'provider_unavailable' ),
			'verified' => __( 'Repository branch and archive verified.', 'ran-booster' ),
			'update_available' => __( 'A newer release is available.', 'ran-booster' ),
			'newer_release_observed' => __( 'A newer release was found. It was not offered.', 'ran-booster' ),
			'no_candidates' => __( 'No published releases were found.', 'ran-booster' ),
			'no_newer_candidate' => __( 'No newer release was found.', 'ran-booster' ),
			'candidate_not_newer' => __( 'The release candidate is not newer than the installed version.', 'ran-booster' ),
			'candidate_rejected', 'candidate_not_eligible' => __( 'The release candidate is not eligible for installation.', 'ran-booster' ),
			'candidate_admission_rejected' => __( 'The release candidate was not admitted for installation.', 'ran-booster' ),
			'policy_disabled', 'policy_forced_off' => __( 'Release checks are disabled by update policy.', 'ran-booster' ),
			'discovery_not_admitted' => __( 'Release discovery could not start.', 'ran-booster' ),
			'release_list_failed' => __( 'The available releases could not be retrieved.', 'ran-booster' ),
			'candidate_list_invalid' => __( 'The available release list could not be validated.', 'ran-booster' ),
			'rate_limited' => __( 'The Git provider rate-limited this lookup. Try again later.', 'ran-booster' ),
			'runtime_identity_invalid' => __( 'The installed package identity could not be verified.', 'ran-booster' ),
			'filesystem_unavailable' => __( 'The package filesystem is unavailable.', 'ran-booster' ),
			'offer_token_unavailable' => __( 'The release offer could not be recorded.', 'ran-booster' ),
			'candidate_invalid', 'candidate_inspection_failed', 'candidate_descriptor_mismatch', 'candidate_validation_failed' => __( 'The release candidate could not be verified.', 'ran-booster' ),
			default => match ( $status ) {
				'succeeded' => __( 'Check completed.', 'ran-booster' ),
				'skipped' => __( 'Check skipped.', 'ran-booster' ),
				'rejected' => __( 'Check rejected.', 'ran-booster' ),
				default => __( 'Check could not complete.', 'ran-booster' ),
			},
		};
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
		) as $key => [ $label, $allowed ] ) {
			$value = $facts[ $key ] ?? null;
			$date  = 'date' === $allowed && is_string( $value ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $value ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $value ) : false;
			if ( ( 'count' === $allowed && is_int( $value ) && $value >= 0 && $value <= 8 )
				|| ( 'export_count' === $allowed && is_int( $value ) && $value >= 0 && $value <= 999999 )
				|| ( 'addon_slug' === $allowed && is_string( $value ) && \RAN\Activity\ActivityStore::valid_addon_slug( $value ) )
				|| ( 'error_code' === $allowed && is_int( $value ) && $value >= 0 && $value <= 999999 )
				|| ( 'date' === $allowed && is_string( $value ) && $date instanceof \DateTimeImmutable && $date->format( 'Y-m-d\TH:i:s\Z' ) === $value && 'known' === ( $facts['expiry_state'] ?? null ) )
				|| ( 'code' === $allowed && is_string( $value ) && 1 === preg_match( '/\A[a-z0-9][a-z0-9_.-]{0,95}\z/', $value ) )
				|| ( is_array( $allowed ) && is_string( $value ) && in_array( $value, $allowed, true ) ) ) {
				$details[ $label ] = 'export_count' === $allowed
					? self::export_list( (int) $value, $facts[ 'exported_' . str_replace( '_count', 's', $key ) ] ?? null )
					: ( ! is_array( $allowed ) ? (string) $value : match ( $value ) {
						'unknown' => __( 'Unknown', 'ran-booster' ), 'known' => __( 'Known', 'ran-booster' ), 'not_reported' => __( 'Not reported', 'ran-booster' ),
						'succeeded' => __( 'Completed', 'ran-booster' ), 'failed' => __( 'Failed', 'ran-booster' ), 'partial' => __( 'Partially completed', 'ran-booster' ), 'ambiguous' => __( 'Outcome uncertain', 'ran-booster' ),
						'configured_pending_delivery' => __( 'Configured; delivery not yet verified', 'ran-booster' ), 'verified' => __( 'Verified', 'ran-booster' ), 'unverified' => __( 'Not verified', 'ran-booster' ), 'absent' => __( 'Absent', 'ran-booster' ),
						'confirmed' => __( 'Confirmed', 'ran-booster' ), 'unconfirmed', 'not_confirmed' => __( 'Not confirmed', 'ran-booster' ),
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
	 * Usable future rate-limit facts for a rate-limited deployment outcome, or null once passed or absent (#853).
	 *
	 * @return array{provider:string,retry_at:int}|null
	 */
	public static function rate_limit_facts( string $code, mixed $encoded_facts, string $provider_label = '', ?int $now = null ): ?array {
		if ( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED !== $code ) {
			return null;
		}
		$facts = is_string( $encoded_facts ) && strlen( $encoded_facts ) <= 4096 ? json_decode( $encoded_facts, true ) : null;
		if ( ! is_array( $facts )
			|| 'failed' !== ( $facts['deployment_state'] ?? null )
			|| DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED !== ( $facts['deployment_outcome'] ?? null ) ) {
			return null;
		}
		$retry_at = $facts['retry_at'] ?? null;
		$now    ??= time();
		if ( ! is_int( $retry_at ) || $retry_at <= $now || $retry_at > $now + 86400 ) {
			return null;
		}

		return array(
			'provider' => $provider_label,
			'retry_at' => $retry_at,
		);
	}

	public static function for_code( string $code, mixed $encoded_facts = null, string $provider_label = '', ?int $now = null ): string {
		$rate_limit = self::rate_limit_facts( $code, $encoded_facts, $provider_label, $now );
		if ( null !== $rate_limit ) {
			return ProviderFailure::rate_limit_message( $rate_limit, $now );
		}
		$facts = is_string( $encoded_facts ) && strlen( $encoded_facts ) <= 4096 ? json_decode( $encoded_facts, true ) : null;
		if ( 'policy_blocked' === $code && is_array( $facts )
			&& 'target_is_working_copy' === ( $facts['branch_refusal'] ?? null )
			&& 'failed' === ( $facts['deployment_state'] ?? null ) && ( $facts['deployment_outcome'] ?? null ) === $code
			&& is_int( $facts['deployment_attempt_id'] ?? null ) && $facts['deployment_attempt_id'] > 0
			&& in_array( $facts['deployment_source'] ?? null, array( 'manual', 'webhook' ), true )
			&& array_key_exists( 'deployment_mutation_started_at', $facts ) && null === $facts['deployment_mutation_started_at']
			&& ! isset( $facts['deployment_settled_by'] ) && ! isset( $facts['deployment_resolved_by'] ) && ! isset( $facts['deployment_resolved_at'] ) ) {
			return self::working_copy_message();
		}
		return match ( $code ) {
			'deployed'                       => __( 'WordPress completed and Booster verified the package deployment.', 'ran-booster' ),
			'no_change'                      => __( 'The requested package bytes were already installed.', 'ran-booster' ),
			'already_managed'                => __( 'Booster already manages the installed package. Its existing package settings were left unchanged.', 'ran-booster' ),
			'provider_failed'                => sprintf(
				/* translators: %s: the Troubleshooting logging control. */
				__( 'The Git provider could not prepare the deployment, and no exact cause was recorded. Check the repository and credential settings, then retry once. If it repeats, turn on %s and retry to capture the cause.', 'ran-booster' ),
				self::logging_label()
			),
			'provider_request_invalid'       => __( 'The repository or credential configuration is invalid. Review the managed package settings.', 'ran-booster' ),
			'provider_credential_rejected'   => __( 'The Git provider rejected the selected credential. Replace or update it.', 'ran-booster' ),
			'provider_credential_unavailable' => sprintf(
				/* translators: %s: the Secure credential storage section in Booster Settings. */
				__( 'Booster could not read the saved credential. Check %s, confirm the credential is still saved, then retry.', 'ran-booster' ),
				self::credential_storage_label()
			),
			'provider_access_denied'         => __( 'The Git provider denied access. Check the credential permissions and repository access.', 'ran-booster' ),
			'provider_repository_missing'    => __( 'The Git provider could not find the repository or revision. Check that it exists and that the selected credential can access it.', 'ran-booster' ),
			'provider_reference_unavailable' => __( 'The requested repository revision is no longer available. Review the configured branch or reference.', 'ran-booster' ),
			'provider_repository_changed'    => __( 'The repository changed identity. Review the package source.', 'ran-booster' ),
			'provider_redirected'            => __( 'The branch lookup was redirected. The branch may have been renamed or the repository moved. Check the current name on the provider.', 'ran-booster' ),
			'provider_rate_limited'          => __( 'The Git provider rate limit was reached. Wait for its quota to reset or use an authenticated credential.', 'ran-booster' ),
			'provider_selection_changed'     => __( 'The GitHub implementation changed after this deployment was requested. Review the current Git provider and submit a new deployment.', 'ran-booster' ),
			'provider_unavailable'           => __( 'The Git provider could not be reached or returned an invalid response. Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules, confirm the provider is reachable, then retry.', 'ran-booster' ),
			'provider_unregistered'          => __( 'The saved Git provider is not active on this site. Activate the provider add-on and try again.', 'ran-booster' ),
			'archive_compressed_too_large'   => sprintf(
				/* translators: %s: the Download limits control in Booster Settings. */
				__( 'The repository ZIP exceeds this site\'s configured archive download limit. Reduce the repository size or review %s; configuration overrides may lock the value.', 'ran-booster' ),
				self::download_limits_label()
			),
			'archive_expanded_too_large'     => sprintf(
				/* translators: %s: the Download limits control in Booster Settings. */
				__( 'The repository ZIP expands beyond this site\'s configured archive safety limit. Reduce the repository contents or review %s; stricter extraction safeguards still apply.', 'ran-booster' ),
				self::download_limits_label()
			),
			'archive_limit_invalid'          => __( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES is invalid. Set the configured constant to an integer between 1 MiB and 536,870,911 bytes (just under 512 MiB).', 'ran-booster' ),
			'preflight_failed'               => sprintf(
				/* translators: %s: the Troubleshooting logging control. */
				__( 'Booster stopped the package before changing files, and no exact failed check was recorded. Check the package and settings, then retry once. If it repeats, turn on %s and retry to capture the cause.', 'ran-booster' ),
				self::logging_label()
			),
			'downgrade_blocked'              => __( 'Booster blocked an older branch package before changing files. Restore a full-site backup or use a publisher-provided down-migration for intentional recovery.', 'ran-booster' ),
			'lock_unavailable'               => __( 'Another deployment is using the WordPress package lock. Wait for it to finish, check Activity for a pending recovery, then retry.', 'ran-booster' ),
			'policy_blocked'                 => __( 'A package update policy blocked this deployment. Review the package Updates settings and WordPress file modification configuration, then retry.', 'ran-booster' ),
			'target_is_working_copy'         => self::working_copy_message(),
			'repository_source_conflict'     => __( 'This repository conflicts with another managed package source. Review the repository package settings before retrying.', 'ran-booster' ),
			'repository_source_unavailable'  => __( 'Booster could not safely read the repository source relationship. Check package storage and retry.', 'ran-booster' ),
			'stale_event'                    => __( 'The requested repository reference is no longer current. Refresh the package source or start a new deployment from the current reference.', 'ran-booster' ),
			'upgrader_failed'                => __( 'WordPress could not complete the package update; the earlier package should remain intact. Check Activity and WordPress update health, then retry.', 'ran-booster' ),
			'activation_failed'              => __( 'WordPress reported a plugin deployment failure. Check the plugin\'s current activation state and its error log, then retry.', 'ran-booster' ),
			'worker_stopped'                 => __( 'The deployment stopped before WordPress changed the package. Check Activity for a pending recovery, then retry.', 'ran-booster' ),
			'interrupted'                    => __( 'The deployment may have changed package files before it stopped. Inspect the package and Activity recovery evidence before allowing another deployment.', 'ran-booster' ),
			'restoration_uncertain'          => __( 'Booster could not verify the final package state after the deployment. Inspect the package and Activity recovery evidence before allowing another deployment.', 'ran-booster' ),
			'maintenance_remaining'          => __( 'WordPress left maintenance mode active after the deployment. Inspect the package and maintenance state before trying again.', 'ran-booster' ),
			'installed_version_mismatch'     => __( 'WordPress completed the deployment, but the installed package version does not match the verified archive. Inspect the installed package header and Activity before retrying.', 'ran-booster' ),
			'activation_state_changed'       => __( 'WordPress completed the deployment, but the package activation state changed. Check its current activation state before retrying.', 'ran-booster' ),
			'persistence_uncertain'          => __( 'The package changed, but Booster could not verify its management record. Review the deployment activity and any existing package settings before retrying.', 'ran-booster' ),
			'package_version_missing'        => __( 'The package header has no Version value. Add a value such as Version: 0.1.0 to the main plugin header or theme style.css, rebuild the archive, and retry.', 'ran-booster' ),
			'package_version_invalid'        => __( 'The package Version value is invalid. Set a valid value such as Version: 0.1.0 in the main plugin header or theme style.css, rebuild the archive, and retry.', 'ran-booster' ),
			'package_header_unreadable'      => __( 'Booster could not safely read the package header. Check that the main plugin header or theme style.css is readable text, rebuild the archive, and retry.', 'ran-booster' ),
			'package_header_missing'         => __( 'The expected package header was not found. Add the main plugin header or theme style.css, rebuild the archive, and retry.', 'ran-booster' ),
			'package_compatibility_invalid'  => __( 'The package compatibility header is invalid. Correct its Requires PHP or Requires at least value, rebuild the archive, and retry.', 'ran-booster' ),
			'package_requires_newer_php'     => __( 'The package requires a newer PHP version than this site uses. Update the site PHP version or use a compatible package, then retry.', 'ran-booster' ),
			'package_requires_newer_wordpress' => __( 'The package requires a newer WordPress version than this site uses. Update WordPress or use a compatible package, then retry.', 'ran-booster' ),
			'package_subdirectory_missing'   => __( 'The configured package subdirectory is missing from the archive. Correct the package source or subdirectory setting, rebuild the archive, and retry.', 'ran-booster' ),
			'package_plugin_missing'         => __( 'No plugin package was found in the archive. Include the intended main plugin file, rebuild the archive, and retry.', 'ran-booster' ),
			'package_theme_missing'          => __( 'No theme package was found in the archive. Include the intended theme style.css, rebuild the archive, and retry.', 'ran-booster' ),
			'package_multiple_plugins'       => __( 'The selected package directory contains more than one main plugin header. Leave exactly one main plugin header in that directory, rebuild the archive, and retry.', 'ran-booster' ),
			'package_type_mismatch'          => __( 'The archive holds the other package type: a theme instead of a plugin, or a plugin instead of a theme. Check the repository, branch and subdirectory settings, then retry.', 'ran-booster' ),
			'package_identity_mismatch'      => __( 'The archive package does not match the managed package identity. Check the selected repository and package settings, then retry.', 'ran-booster' ),
			'package_single_file_unsupported' => __( 'The installed plugin is a root-level single file, which Booster cannot update safely. Install or manage a directory-based plugin package instead.', 'ran-booster' ),
			'deployment_zip_extension_missing' => __( 'Booster cannot inspect deployment archives because the PHP ZIP extension is unavailable. Enable the ZIP extension on this site, then retry.', 'ran-booster' ),
			'deployment_multisite_unsupported' => __( 'Archive deployment is supported only on a single-site WordPress installation. Use a supported single-site installation for this deployment.', 'ran-booster' ),
			'deployment_file_mods_disabled'  => __( 'WordPress file modifications are disabled. Allow WordPress file modifications in the site configuration, then retry.', 'ran-booster' ),
			'deployment_filesystem_unsupported' => __( 'Booster requires the direct WordPress filesystem method. Configure the direct filesystem method, then retry.', 'ran-booster' ),
			'deployment_directory_unwritable' => __( 'WordPress cannot write to a deployment temporary, upgrade, or destination directory. Correct the directory ownership or permissions, then retry.', 'ran-booster' ),
			'deployment_disk_space_low'      => __( 'The site does not have enough disk space for the deployment. Free sufficient space safely, then retry.', 'ran-booster' ),
			'archive_temporary_file_failed'  => __( 'WordPress could not create a temporary archive file. Check the server temporary directory and available disk space, then retry.', 'ran-booster' ),
			'archive_integrity_failed'       => __( 'The package archive could not be verified. Check its contents, the download and local temporary-file storage, then retry.', 'ran-booster' ),
			'archive_download_failed'        => __( 'Booster could not download the package archive. Check the repository source, local temporary-file storage permissions, available disk space, and server network access, then retry.', 'ran-booster' ),
			'archive_url_invalid'            => __( 'The package archive URL is invalid. Correct the release source or repository configuration, then retry.', 'ran-booster' ),
			'archive_revision_invalid'       => __( 'The requested archive revision is invalid. Choose an available repository revision, then retry.', 'ran-booster' ),
			'archive_zip_invalid'            => __( 'The downloaded package is not a valid ZIP archive. Publish a valid ZIP archive, then retry.', 'ran-booster' ),
			'archive_layout_invalid'         => __( 'The package archive layout is not supported. Publish a package with the expected plugin or theme layout, then retry.', 'ran-booster' ),
			'archive_path_unsafe'            => __( 'The package archive contains an unsafe path, such as ../, an absolute path, or a symlink. Rebuild the archive without unsafe paths, then retry.', 'ran-booster' ),
			'archive_path_collision'         => __( 'The package archive contains conflicting paths. Rebuild the archive with unique paths, then retry.', 'ran-booster' ),
			'archive_entry_invalid'          => __( 'The package archive contains invalid ZIP entry metadata. Rebuild the ZIP with valid file and directory entries, then retry.', 'ran-booster' ),
			'archive_entry_limit'            => __( 'The package archive contains too many entries. Reduce the archive contents, rebuild it, and retry.', 'ran-booster' ),
			'archive_encrypted'              => __( 'The package archive is encrypted and cannot be installed. Publish an unencrypted ZIP archive, then retry.', 'ran-booster' ),
			'archive_entry_unsupported'      => __( 'The package archive contains a link or device entry. Rebuild the archive with only regular files and directories, then retry.', 'ran-booster' ),
			'archive_cleanup_failed'         => __( 'Booster could not safely clean up a temporary archive or Git provider authentication. Check server temporary-file access and the Git provider integration, then retry.', 'ran-booster' ),
			'deployment_snapshot_changed'    => __( 'The package changed while Booster prepared the deployment. Review the current package source, then start a new deployment.', 'ran-booster' ),
			'deployment_destination_exists'  => __( 'The package destination already exists and cannot be replaced safely. Link the installed plugin or theme in Booster if it is correct; otherwise inspect it and Activity before retrying.', 'ran-booster' ),
			'deployment_self_update_blocked' => __( 'Booster cannot update itself during this deployment. Update Booster separately before retrying the managed package.', 'ran-booster' ),
			'deployment_release_source_blocked' => __( 'Branch deployment is unavailable for this release-managed package. Use Published releases or WordPress Updates for the release source, or explicitly switch the package source back to Branch.', 'ran-booster' ),
			'source_paused'                  => __( 'Updates are paused by a site setting.', 'ran-booster' ),
			'deployment_maintenance_active'  => __( 'A maintenance file is present. Check whether an update is still running and inspect the maintenance state and Activity before retrying.', 'ran-booster' ),
			default                          => sprintf(
				/* translators: %s: the Troubleshooting logging control. */
				__( 'Booster recorded an unavailable deployment outcome. Verify the package state before retrying. If it repeats, turn on %s and retry to capture the cause.', 'ran-booster' ),
				self::logging_label()
			),
		};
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
	 * The same copy as for_code() as escaped HTML, linking Troubleshooting logging, Download limits,
	 * Secure credential storage in Settings, and — when explicitly requested by a non-Activity HTML
	 * surface — Activity.
	 *
	 * Only HTML surfaces call this. Plain-text surfaces keep for_code(), and a reader who lacks
	 * authority gets the phrase unlinked.
	 */
	public static function for_code_html(
		string $code,
		mixed $encoded_facts = null,
		string $provider_label = '',
		?int $now = null,
		bool $link_activity = false
	): string {
		$rate_limit = self::rate_limit_facts( $code, $encoded_facts, $provider_label, $now );
		if ( null !== $rate_limit ) {
			return ProviderFailure::rate_limit_html( $rate_limit, $now );
		}
		$text = esc_html( self::for_code( $code, $encoded_facts, $provider_label, $now ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			return $text;
		}
		$admin_url    = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$replacements = array(
			self::logging_label()            => '?page=ran-booster&tab=troubleshooting&panel=logging',
			self::download_limits_label()    => '?page=ran-booster-settings#ran-booster-general-numeric',
			self::credential_storage_label() => '?page=ran-booster-settings#ran-booster-storage',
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

	private static function credential_storage_label(): string {
		return __( 'Secure credential storage in Settings', 'ran-booster' );
	}

	private static function download_limits_label(): string {
		return __( 'Download limits in Booster Settings', 'ran-booster' );
	}

	private static function logging_label(): string {
		return __( 'Troubleshooting logging', 'ran-booster' );
	}

	private static function working_copy_message(): string {
		return __( 'This package is a version-controlled working copy, so the update was blocked; update it through its version-control workflow.', 'ran-booster' );
	}
}
