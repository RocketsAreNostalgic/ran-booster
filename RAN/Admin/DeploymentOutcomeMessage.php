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
	 * Closed administrator-facing copy for an Activity status and reason pair, falling back to generic status copy.
	 */
	public static function for_activity( string $status, string $reason, string $message = '', mixed $encoded_facts = null ): string {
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
			'webhook.unmatched.repository_renamed' => __( 'Push received; the repository appears to have been renamed or moved. Confirm the current name on the provider, then stop managing the package (unlink without deleting) and adopt it again under the new repository name.', 'ran-booster' ),
			'webhook.unmatched.paused' => __( 'Push received; updates are paused by a site setting.', 'ran-booster' ),
			'webhook.unmatched.working_copy' => __( 'Push received; the package is a version-controlled working copy.', 'ran-booster' ),
			'webhook.unmatched.file_mods_disabled' => __( 'Push received; WordPress file modifications are disabled for this site.', 'ran-booster' ),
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
			'webhook.operation_skipped' => __( 'Webhook test ping is not supported by this Git provider.', 'ran-booster' ),
			'webhook.operation_failed' => __( 'Webhook operation failed.', 'ran-booster' ),
			'webhook.remote_unconfirmed' => __( 'The remote webhook outcome is unconfirmed.', 'ran-booster' ),
			'webhook.local_persistence_conflict', 'webhook.local_persistence_unconfirmed' => __( 'Remote webhook work completed; local persistence is unconfirmed.', 'ran-booster' ),
			'subdirectory_unavailable' => __( 'The configured package subdirectory could not be found or inspected in the repository archive.', 'ran-booster' ),
			'subdirectory_unverified' => __( 'The configured repository subdirectory could not be verified.', 'ran-booster' ),
			'ref_not_found' => __( 'The saved branch could not be found. Check the branch name on the provider.', 'ran-booster' ),
			'redirect_blocked' => DeploymentOutcome::message_for_code( 'provider_redirected' ),
			'credential_rejected' => DeploymentOutcome::message_for_code( 'provider_credential_rejected' ),
			'credential_expired' => __( 'The selected credential has expired. Replace or update it.', 'ran-booster' ),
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
			'archive_php_requirement_incompatible' => self::activity_compatibility_message( true, false, $encoded_facts ),
			'archive_wordpress_requirement_incompatible' => self::activity_compatibility_message( false, true, $encoded_facts ),
			'package_compatibility_invalid' => self::activity_compatibility_message( false, false, $encoded_facts ),
			'package_requires_newer_php' => DeploymentOutcome::message_for_code( DeploymentOutcome::CODE_PACKAGE_REQUIRES_NEWER_PHP, $encoded_facts ),
			'package_requires_newer_wordpress' => DeploymentOutcome::message_for_code( DeploymentOutcome::CODE_PACKAGE_REQUIRES_NEWER_WORDPRESS, $encoded_facts ),
			'release_updated' => __( 'Installed published release update.', 'ran-booster' ),
			'release_enabled' => __( 'Switched package to published releases.', 'ran-booster' ),
			'release_switch_refused' => __( 'Switch to published releases was refused before installation.', 'ran-booster' ),
			'release_switch_failed' => __( 'Switch to published releases did not complete.', 'ran-booster' ),
			'authority_changed' => __( 'Published release update was refused because package settings changed.', 'ran-booster' ),
			'unsupported_context' => __( 'Published release update was refused in this update context.', 'ran-booster' ),
			'upgrader_failed' => __( 'Published release update failed during WordPress installation.', 'ran-booster' ),
			'install_rejected' => __( 'Published release installation was refused before installation.', 'ran-booster' ),
			'install_failed' => __( 'Published release installation did not complete.', 'ran-booster' ),
			'package_unlinked' => __( 'Package unlinked from Booster.', 'ran-booster' ),
			'package_recovery_unlinked' => __( 'Package unlinked through recovery.', 'ran-booster' ),
			'package_deleted' => __( 'Package deleted and unlinked from Booster.', 'ran-booster' ),
			'package_unlink_failed' => __( 'Package unlink failed.', 'ran-booster' ),
			'package_recovery_failed' => __( 'Package recovery unlink failed.', 'ran-booster' ),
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
			'storage_reset_refused', 'storage_reset_failed', 'recovery_write_failed', 'provisioner_unavailable', 'provisioning_failed', 'storage_recovery_failed' => __( 'Secure storage operation did not complete.', 'ran-booster' ),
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
			'branch_detail'             => array( __( 'Branch detail', 'ran-booster' ), 'branch_detail' ),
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
						default => (string) $value,
					} );
			}
		}
		$versions = self::versions_from_facts( $facts );
		if ( '' !== $versions['requires_php'] ) {
			$details[ __( 'Requires PHP', 'ran-booster' ) ] = '' !== $versions['site_php']
				/* translators: 1: required PHP version, 2: current site PHP version. */
				? sprintf( __( '%1$s (this site runs PHP %2$s)', 'ran-booster' ), $versions['requires_php'], $versions['site_php'] )
				: $versions['requires_php'];
		}
		if ( '' !== $versions['requires_wordpress'] ) {
			$details[ __( 'Requires WordPress', 'ran-booster' ) ] = '' !== $versions['site_wordpress']
				/* translators: 1: required WordPress version, 2: current site WordPress version. */
				? sprintf( __( '%1$s (this site runs WordPress %2$s)', 'ran-booster' ), $versions['requires_wordpress'], $versions['site_wordpress'] )
				: $versions['requires_wordpress'];
		}
		return $details;
	}

	private static function activity_compatibility_message( bool $php_unmet, bool $wp_unmet, mixed $encoded_facts ): string {
		$facts = is_string( $encoded_facts ) && strlen( $encoded_facts ) <= 4096 ? json_decode( $encoded_facts, true ) : null;
		if ( is_array( $facts ) ) {
			$versions = self::versions_from_facts( $facts );
			$both     = '' !== $versions['requires_php'] && '' !== $versions['requires_wordpress'];
			$sentence = DeploymentOutcome::compatibility_requirement_sentence(
				'release_zip',
				$php_unmet || $both,
				$wp_unmet || $both,
				$versions
			);
			if ( null !== $sentence ) {
				return $sentence;
			}
		}

		return match ( true ) {
			$php_unmet => __( 'The release ZIP requires a different PHP version.', 'ran-booster' ),
			$wp_unmet  => __( 'The release ZIP requires a different WordPress version.', 'ran-booster' ),
			default    => DeploymentOutcome::message_for_code( DeploymentOutcome::CODE_PACKAGE_COMPATIBILITY_INVALID ),
		};
	}

	/**
	 * @param array<array-key, mixed> $facts
	 * @return array{requires_php: string, requires_wordpress: string, site_php: string, site_wordpress: string}
	 */
	private static function versions_from_facts( array $facts ): array {
		return DeploymentOutcome::compatibility_versions(
			$facts['requires_php'] ?? null,
			$facts['requires_wordpress'] ?? null,
			is_string( $facts['branch_detail'] ?? null ) ? $facts['branch_detail'] : '',
			$facts['site_php'] ?? null,
			$facts['site_wordpress'] ?? null
		);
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
	 * logging, Download limits, Secure credential storage in Settings, and — when explicitly requested
	 * by a non-Activity HTML surface — Activity.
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
		$text = esc_html( DeploymentOutcome::message_for_code( $code, $encoded_facts, $provider_label, $now ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			return $text;
		}
		$admin_url    = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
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
