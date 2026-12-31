<?php
/**
 * Closed-code diagnostic normalization, operator notices, and failure remediation presenter for release management.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\AdminRoutes;
use RAN\Admin\Component\NoticeIcon;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ProviderTabLinks;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Deployment\DeploymentOutcome;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\WordPress\ManagedReleaseSourceBridge;

/**
 * Formats and renders release operation notices, diagnostic failure explanations, remediation help, and eligibility copy.
 *
 * @internal Core admin diagnostic presenter backing ReleaseManagementDisplay.
 */
final readonly class ReleaseDiagnosticPresenter {
	/**
	 * Closed archive and header rejection reasons that unwrap directly onto their own diagnostic key.
	 *
	 * @var list<string>
	 */
	private const array ARCHIVE_DIAGNOSTIC_REASONS = array(
		'download_digest_mismatch',
		'package_archive_unreadable',
		'package_archive_size_invalid',
		'package_archive_too_large',
		'package_archive_path_unsafe',
		'package_archive_path_duplicate',
		'package_archive_root_invalid',
		'package_archive_entry_limit',
		'package_header_missing',
		'package_header_invalid',
		'package_header_ambiguous',
		'package_update_uri_missing',
		'package_update_uri_invalid',
		'package_compatibility_invalid',
		'archive_php_requirement_incompatible',
		'archive_wordpress_requirement_incompatible',
		'release_version_mismatch',
		'release_version_invalid',
	);

	public function switch_fallback_message( string $reason, string $skipped_version ): string {
		if ( '' === $reason ) {
			return '';
		}
		$explanation = match ( $reason ) {
			'digest_missing', 'package_asset_missing', 'package_asset_ambiguous', 'release_incompatible' => $this->preflight_failure_message( 'release_unavailable', $reason, $skipped_version ),
			'release_identity_mismatch' => __( 'The ZIP’s folder or main file does not match this package.', 'ran-booster' ),
			'package_header_missing' => $this->preflight_failure_message( 'release_header_missing' ),
			'package_header_invalid' => $this->preflight_failure_message( 'release_header_invalid' ),
			'package_archive_unreadable' => $this->preflight_failure_message( 'release_archive_unreadable' ),
			default => $this->diagnostic_message( $reason, default_message: __( 'Booster could not validate that release.', 'ran-booster' ) ),
		};
		if ( '' === $skipped_version ) {
			return sprintf(
				/* translators: %s: reason the newer release was skipped. */
				__( 'A newer release was skipped. %s', 'ran-booster' ),
				$explanation
			);
		}
		return sprintf(
			/* translators: 1: skipped release version, 2: reason it was skipped. */
			__( 'Release %1$s was skipped. %2$s', 'ran-booster' ),
			$skipped_version,
			$explanation
		);
	}

	public static function is_return_branch_field_error_code( string $code ): bool {
		return in_array(
			$code,
			array(
				'invalid_branch',
				'provider_reference_unavailable',
				'package_type_mismatch',
			),
			true
		);
	}

	public function extract_return_branch_field_error( string $operation_notice_html ): string {
		if ( '' === $operation_notice_html || ! str_contains( $operation_notice_html, 'data-ran-booster-return-branch-error-code="' ) ) {
			return '';
		}
		if ( 1 !== preg_match( '/data-ran-booster-ui-notice-content[^>]*>\s*<p>([^<]+)<\/p>/s', $operation_notice_html, $matches ) ) {
			return '';
		}

		return trim( html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	public function preflight_failure_message( string $code, string $reason = '', string $detail = '' ): string {
		return $this->result_message( $code, false, '', '', null, $reason, $detail );
	}

	/** Format escaped HTML with one capability-gated remediation link for actionable switch/operation notices, or null for plain text. */
	public function linked_switch_result_html(
		string $code,
		bool $successful,
		string $type,
		string $identifier,
		string $reload_url,
		string $provider_code = '',
		?string $credential_id = null,
		?ProviderTabLinks $links = null,
		string $reason = '',
		string $detail = ''
	): ?string {
		if ( 'switch_not_confirmed' === $code ) {
			if ( '' === $reload_url && '' !== $identifier && in_array( $type, array( 'plugin', 'theme' ), true ) ) {
				$reload_url = add_query_arg(
					array(
						'page'    => 'plugin' === $type ? 'ran-booster-plugins' : 'ran-booster-themes',
						'package' => $identifier,
					),
					is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
				);
			}
			$label = esc_html__( 'Reload this page', 'ran-booster' );
			$link  = '' !== $reload_url
				? '<a href="' . esc_url( $reload_url ) . '">' . $label . '</a>'
				: $label;

			return sprintf(
				/* translators: %s: link to reload the package settings page. */
				esc_html__( 'Booster hasn\'t confirmed the switch yet. %s to check.', 'ran-booster' ),
				$link
			);
		}

		if ( $successful ) {
			return null;
		}

		if ( in_array( $code, array( 'provider_credential_unavailable', 'provider_credential_rejected', 'provider_access_denied' ), true ) ) {
			$credential_link = ProviderTabLinks::credential_link( $links, $provider_code, $credential_id );
			if ( null !== $credential_link ) {
				$link = '<a href="' . esc_url( $credential_link['url'] ) . '">' . esc_html__( 'saved credential', 'ran-booster' ) . '</a>';

				return sprintf(
					/* translators: %s: link to the Git provider's Credentials page. */
					esc_html__( 'The Git provider rejected access to this repository. Check the %s and try again.', 'ran-booster' ),
					$link
				);
			}
		}

		if ( 'lookup_rate_limited' === $code ) {
			return ProviderFailure::rate_limit_html( $this->rate_limit_from_detail( $detail ) )
				. ' '
				. WebhookDisplayModel::link_sentence(
					/* translators: 1: opening link tag to provider settings, 2: closing link tag. */
					__( 'Or choose a dedicated lookup credential in %1$sprovider settings%2$s.', 'ran-booster' ),
					$this->provider_settings_url( $provider_code, $links ),
					true,
					false
				);
		}

		$can_manage    = current_user_can( 'manage_options' );
		$linked_notice = match ( true ) {
			'source_paused' === $code => array(
				/* translators: 1: opening link tag to the Branch sources setting, or nothing; 2: closing link tag, or nothing. */
				__( 'Updates are paused by a %1$ssite setting%2$s. No files were changed.', 'ran-booster' ),
				$can_manage ? AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings' ) . '#ran-booster-general-branch_sources' : null,
			),
			'operation_in_progress' === $code || ( 'preflight_unavailable' === $code && 'operation_in_progress' === $reason ) => array(
				/* translators: 1: opening link tag to Booster Activity, 2: closing link tag. */
				__( '%1$sAnother deployment%2$s is still running or needs attention. No package was installed.', 'ran-booster' ),
				$can_manage ? FeedbackFlash::activity_url( $provider_code, $type, $identifier ) : null,
			),
			'lock_unavailable' === $code => array(
				/* translators: 1: opening link tag to Booster Activity, 2: closing link tag. */
				__( 'The WordPress package updater lock blocked the switch to Branch. Wait for any running update or deployment to finish, then choose Check branch again. If the lock remains, ask your site administrator to check for an %1$sinterrupted update%2$s.', 'ran-booster' ),
				$can_manage ? FeedbackFlash::activity_url() : null,
			),
			'branch_switch_unavailable' === $code => array(
				/* translators: 1: opening link tag to Troubleshooting Installation, 2: closing link tag. */
				__( 'Booster could not verify the switch to Branch. Reload this page to check the current source. If the problem continues, ask your site administrator to check %1$sBooster’s storage%2$s.', 'ran-booster' ),
				$can_manage ? AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=troubleshooting&panel=installation' ) : null,
			),
			'chosen_self_target' === $code => array(
				/* translators: 1: opening link tag to WordPress Updates, 2: closing link tag. */
				__( 'Booster itself cannot be installed from this picker. Use %1$sWordPress Updates%2$s instead. No settings were changed.', 'ran-booster' ),
				current_user_can( 'update_plugins' ) ? AdminRoutes::admin_url( 'update-core.php' ) : null,
			),
			default => null,
		};

		return null !== $linked_notice && null !== $linked_notice[1]
			? WebhookDisplayModel::link_sentence( $linked_notice[0], $linked_notice[1], true, false )
			: null;
	}

	private function provider_settings_url( string $provider_code, ?ProviderTabLinks $links ): ?string {
		if ( '' === $provider_code || ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		try {
			$normalized = ProviderCode::parse( $provider_code )->value;
		} catch ( InvalidProviderCode ) {
			return null;
		}
		if ( null !== $links && ! $links->available( $normalized ) ) {
			return null;
		}

		return ProviderTabLinks::link( $links, AdminRoutes::admin_url(), $normalized );
	}

	public function result_message( string $code, bool $successful, string $type, string $channel, ?ReleaseTrackingStatus $status, string $reason = '', string $detail = '' ): string {
		if ( ! $successful && $this->is_diagnostic_code( $code ) ) {
			return $this->diagnostic_message( $code, $reason, $detail );
		}

		return match ( $code ) {
			'release_repository_conflict',
			'repository_release_owner_exists' => __( 'Releases require exclusive use of this repository. Stop managing the other packages in Booster before switching; their files can stay installed.', 'ran-booster' ),
			'chosen_installed' => __( 'The chosen release was installed.', 'ran-booster' ),
			'chosen_installed_manual_set' => __( 'The chosen release was installed. Updates are set to Manual.', 'ran-booster' ),
			'confirmation_changed' => __( 'The release or installed version changed. Inspect the release again.', 'ran-booster' ),
			'confirmation_changed_manual_set' => __( 'The release or installed version changed. Inspect the release again. Updates stayed on Manual.', 'ran-booster' ),
			'install_refused_manual_set' => __( 'The chosen release was not installed. Updates stayed on Manual.', 'ran-booster' ),
			'install_failed_manual_set' => __( 'The install request could not be completed. Review installed packages before retrying because the final state was not reported. Updates stayed on Manual.', 'ran-booster' ),
			'chosen_forced_off' => __( 'Updates are turned off by this site\'s configuration. No settings were changed.', 'ran-booster' ),
			'chosen_blocked' => __( 'Resolve the repository notice above before installing a release. No settings were changed.', 'ran-booster' ),
			'chosen_ineligible' => __( 'The installed plugin or theme identity is not eligible for published release tracking. No settings were changed.', 'ran-booster' ),
			'chosen_self_target' => __( 'Booster itself cannot be installed from this picker. Use WordPress Updates instead. No settings were changed.', 'ran-booster' ),
			'chosen_native_offer' => __( 'This release is the update WordPress offers, so it installs as an update. No settings were changed.', 'ran-booster' ),
			'chosen_older_manual_required' => __( 'Older releases need Updates set to Manual. No settings were changed.', 'ran-booster' ),
			'chosen_lock_unavailable' => __( 'The WordPress package updater lock is busy. Wait for any running update or deployment to finish, then try again. No settings were changed.', 'ran-booster' ),
			'installed' => __( 'The published release was installed and is now managed by Booster. WordPress activation was not changed.', 'ran-booster' ),
			'connected' => 'theme' === $type
				? __( 'Theme connected. Booster replaced its files with the published release. WordPress activation was not changed.', 'ran-booster' )
				: __( 'Plugin connected. Booster replaced its files with the published release. WordPress activation was not changed.', 'ran-booster' ),
			'connected_unchanged' => 'theme' === $type
				? __( 'Theme connected with updates disabled. Its files were not changed.', 'ran-booster' )
				: __( 'Plugin connected with updates disabled. Its files were not changed.', 'ran-booster' ),
			'connect_ineligible' => 'theme' === $type
				? __( 'This theme can\'t be connected to this release. No files were changed. Refresh the page and try again.', 'ran-booster' )
				: __( 'This plugin can\'t be connected to this release. No files were changed. Refresh the page and try again.', 'ran-booster' ),
			'connect_not_confirmed' => __( 'Confirm that Booster should replace the installed files. No files were changed.', 'ran-booster' ),
			'connect_release_older' => __( 'This release is older than what\'s installed. Connecting replaces the code but cannot roll back database changes. Have a recent database backup ready. No files were changed.', 'ran-booster' ),
			'working_copy_policy_required' => __( 'A working copy connects with Updates set to Disabled. No files were changed.', 'ran-booster' ),
			'release_enabled' => $this->switch_enabled_message( $status ),
			'switch_failed_unchanged' => $this->switch_failed_unchanged_message( $type, $status ),
			'switch_superseded' => __( 'This switch result no longer matches the current package settings. Review the current source and installed version.', 'ran-booster' ),
			'switch_not_confirmed' => __( 'Booster hasn\'t confirmed the switch yet. Reload this page to check.', 'ran-booster' ),
			'switch_check_recent' => __( 'Checked just now. Showing the last check result.', 'ran-booster' ),
			'policy_disabled' => __( 'Updates are disabled for this package. Set Updates to Manual to switch.', 'ran-booster' ),
			'policy_forced_off' => __( 'Updates are turned off by this site\'s configuration, so this package can\'t switch to releases.', 'ran-booster' ),
			'release_selection_changed' => __( 'The selected release changed or your confirmation expired. Choose Use releases to open a new confirmation.', 'ran-booster' ),
			'release_older' => __( 'This release is older than what\'s installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.', 'ran-booster' ),
			'release_channel_changed',
			'branch_restored' => FeedbackFlash::release_operation_success( $code ) ?? '',
			'release_channel_current' => sprintf(
				/* translators: 1: package type, 2: release track. */
				__( 'This %1$s is already using the %2$s release track. No settings were changed.', 'ran-booster' ),
				( 'theme' === $type ? __( 'theme', 'ran-booster' ) : __( 'plugin', 'ran-booster' ) ),
				self::release_track_label( $channel )
			),
			'release_current',
			'release_update_available' => $this->refreshed_result_message( $status ),
			'refresh_unchecked',
			'refresh_failed',
			'refresh_skipped_disabled',
			'refresh_skipped_forced_off',
			'refresh_recent',
			'refresh_newer_while_off',
			'refresh_current_while_off',
			'refresh_rejected',
			'refresh_rate_limited',
			'refresh_check_failed' => FeedbackFlash::check_result( $code, $detail )[1] ?? '',
			'source_changed' => __( 'Package settings changed after this browser page was opened. Refresh the page, review the current settings, then try again.', 'ran-booster' ),
			'lock_unavailable' => __( 'The WordPress package updater lock blocked the switch to Branch. Wait for any running update or deployment to finish, then choose Check branch again. If the lock remains, ask your site administrator to check for an interrupted update.', 'ran-booster' ),
			'branch_switch_unavailable' => __( 'Booster could not verify the switch to Branch. Reload this page to check the current source. If the problem continues, ask your site administrator to check Booster’s storage.', 'ran-booster' ),
			'invalid_branch' => __( 'Enter a valid Git branch name, or leave Target branch empty to use the repository’s default branch.', 'ran-booster' ),
			'branch_selection_changed' => __( 'The branch build or installed version changed, or your confirmation expired. Choose Check branch to open a new confirmation.', 'ran-booster' ),
			'downgrade_blocked' => __( 'This branch version is older than what\'s installed. Confirm the older branch build before switching.', 'ran-booster' ),
			'provider_unavailable' => __( 'The Git provider or its branch archive support is unavailable. No files were changed.', 'ran-booster' ),
			'provider_reference_unavailable' => __( 'Branch not found in the repository. Check the branch name and try again.', 'ran-booster' ),
			'provider_repository_changed' => __( 'The live repository no longer matches the saved repository identity. No files were changed.', 'ran-booster' ),
			'provider_repository_missing' => __( 'The configured repository could not be found on the Git provider. No files were changed.', 'ran-booster' ),
			'provider_credential_unavailable', 'provider_credential_rejected', 'provider_access_denied' => __( 'The Git provider rejected access to this repository. Check the saved credential and try again.', 'ran-booster' ),
			'provider_failed' => __( 'The Git provider could not supply the branch archive. Try again.', 'ran-booster' ),
			'archive_download_failed', 'archive_integrity_failed', 'archive_zip_invalid', 'archive_layout_invalid', 'archive_path_unsafe', 'archive_path_collision', 'archive_entry_invalid', 'archive_entry_limit', 'archive_encrypted', 'archive_entry_unsupported', 'archive_compressed_too_large', 'archive_expanded_too_large', 'archive_url_invalid', 'archive_revision_invalid', 'archive_cleanup_failed', 'archive_limit_invalid' => __( 'The branch archive failed Booster’s safety and integrity checks. No files were changed.', 'ran-booster' ),
			'package_type_mismatch' => match ( $type ) {
				'theme' => __( 'The selected branch holds a plugin, not a theme. Check the branch and subdirectory. No files were changed.', 'ran-booster' ),
				'plugin' => __( 'The selected branch holds a theme, not a plugin. Check the branch and subdirectory. No files were changed.', 'ran-booster' ),
				default => __( 'The selected branch does not contain a compatible installable build for this package. No files were changed.', 'ran-booster' ),
			},
			'package_subdirectory_missing', 'package_plugin_missing', 'package_theme_missing', 'package_multiple_plugins', 'package_identity_mismatch', 'package_header_missing', 'package_header_unreadable', 'package_version_missing', 'package_version_invalid', 'package_compatibility_invalid', 'package_requires_newer_php', 'package_requires_newer_wordpress', 'package_single_file_unsupported' => __( 'The selected branch does not contain a compatible installable build for this package. No files were changed.', 'ran-booster' ),
			'deployment_zip_extension_missing', 'deployment_filesystem_unsupported', 'deployment_directory_unwritable', 'deployment_disk_space_low', 'deployment_maintenance_active', 'policy_blocked' => __( 'This site could not prepare the branch installation. No files were changed.', 'ran-booster' ),
			'source_paused' => __( 'Updates are paused by a site setting. No files were changed.', 'ran-booster' ),
			'target_already_uses_ran_updater' => __( 'This package already registers its own release updater. Use one release owner only.', 'ran-booster' ),
			'forbidden' => __( 'You are not authorized to perform this published release operation. No package was installed or connected.', 'ran-booster' ),
			'unsupported_provider' => __( 'Published releases are not available for this Git provider. Use Branch tracking instead.', 'ran-booster' ),
			'invalid_request' => __( 'The published release request was invalid. No package was installed or connected. Reload and try again.', 'ran-booster' ),
			'service_unavailable' => __( 'Published release controls are temporarily unavailable. No package settings were changed. No package was installed.', 'ran-booster' ),
			'package_already_exists' => __( 'That plugin or theme is already installed or managed. No package was overwritten.', 'ran-booster' ),
			'operation_in_progress' => __( 'Another deployment is still running or needs attention. No package was installed.', 'ran-booster' ),
			'installed_but_unmanaged' => __( 'A package is present, but Booster did not establish management for it.', 'ran-booster' ),
			'management_state_uncertain',
			'wordpress_uncertain' => __( 'Booster could not confirm the final installation or management state.', 'ran-booster' ),
			'installation_cleanup_failed' => __( 'Booster could not confirm the installation or management state after finalization failed.', 'ran-booster' ),
			'wordpress_refused',
			'wordpress_failed',
			'wordpress_restored',
			'operation_mismatch' => __( 'WordPress did not install the selected published release, and Booster did not connect it.', 'ran-booster' ),
			'install_failed' => __( 'The install request could not be completed. Review installed packages before retrying because the final state was not reported.', 'ran-booster' ),
			'no_releases' => __( 'No eligible published release is available for the selected track. No package was installed.', 'ran-booster' ),
			'release_invalid' => __( 'The selected release does not satisfy the selected track requirements. No package was installed.', 'ran-booster' ),
			'release_changed' => __( 'The release changed after it was inspected. No package was installed. Use Check releases and try again.', 'ran-booster' ),
			'rate_limited' => ProviderFailure::rate_limit_message( $this->rate_limit_from_detail( $detail ) ),
			'lookup_rate_limited' => trim(
				ProviderFailure::rate_limit_message( $this->rate_limit_from_detail( $detail ) )
				. ' '
				. __( 'Or choose a dedicated lookup credential in provider settings.', 'ran-booster' )
			),
			'version_comparison_unavailable' => __( 'Booster could not compare the installed version with the published release version. No package was installed.', 'ran-booster' ),
			'unable_to_check' => $this->unable_to_check_message( $reason, $detail ),
			default => $successful
				? __( 'The published release operation completed.', 'ran-booster' )
				: __( 'The published release operation could not be completed.', 'ran-booster' ),
		};
	}

	private function switch_enabled_message( ?ReleaseTrackingStatus $status ): string {
		$version = null !== $status ? self::bounded_string( $status->installed_version(), 64 ) : '';

		$message = '' !== $version
			/* translators: %s: installed release version. */
			? sprintf( __( 'Switched to releases. Version %s is installed.', 'ran-booster' ), $version )
			: __( 'Switched to releases.', 'ran-booster' );
		return null !== $status && 'manual' === $status->deployment_policy()
			? $message . ' ' . __( 'Updates are set to Manual. You choose when to install the next release.', 'ran-booster' )
			: $message;
	}

	private function switch_failed_unchanged_message( string $type, ?ReleaseTrackingStatus $status ): string {
		$version = null !== $status ? self::bounded_string( $status->installed_version(), 64 ) : '';
		if ( 'theme' === $type ) {
			return '' !== $version
				/* translators: %s: currently installed version. */
				? sprintf( __( 'Install couldn\'t complete before any files changed. This theme is still on Branch, version %s. Choose Use releases to try again.', 'ran-booster' ), $version )
				: __( 'Install couldn\'t complete before any files changed. This theme is still on Branch. Choose Use releases to try again.', 'ran-booster' );
		}

		return '' !== $version
			/* translators: %s: currently installed version. */
			? sprintf( __( 'Install couldn\'t complete before any files changed. This plugin is still on Branch, version %s. Choose Use releases to try again.', 'ran-booster' ), $version )
			: __( 'Install couldn\'t complete before any files changed. This plugin is still on Branch. Choose Use releases to try again.', 'ran-booster' );
	}

	public function diagnostic_message( string $code, string $reason = '', string $detail = '', ?string $default_message = null ): string {
		$code = $this->normalize_diagnostic_code( $code );
		if ( 'release_unavailable' === $code ) {
			if ( in_array( $reason, self::ARCHIVE_DIAGNOSTIC_REASONS, true ) ) {
				return $this->diagnostic_message( $reason, detail: $detail );
			}

			return match ( $reason ) {
				'no_releases' => __( 'No eligible releases were found in this search.', 'ran-booster' ),
				'digest_missing' => __( 'The release ZIP has an invalid digest or is missing a required digest.', 'ran-booster' ),
				'package_asset_missing' => '' !== $detail
					/* translators: %s: release tag, for example v1.2.0. */
					? sprintf( __( 'Release %s has no .zip package asset.', 'ran-booster' ), $detail )
					: __( 'The published release has no .zip package asset.', 'ran-booster' ),
				'package_asset_ambiguous' => '' !== $detail
					/* translators: %s: release tag, for example v1.2.0. */
					? sprintf( __( 'Release %s has more than one .zip package asset.', 'ran-booster' ), $detail )
					: __( 'The published release has more than one .zip package asset.', 'ran-booster' ),
				'release_incompatible' => __( 'A published release was found, but it does not have exactly one package ZIP, or its header or Update URI does not match.', 'ran-booster' ),
				'package_type_mismatch' => DeploymentOutcome::message_for_code( 'package_type_mismatch' ),
				default => __( 'Booster could not confirm an eligible published release for this track.', 'ran-booster' ),
			};
		}
		if ( 'invalid_release_assets' === $code && 'release_identity_mismatch' === $reason && '' !== $detail ) {
			/* translators: %s: package folder and main file name found in the ZIP, for example example/example.php. */
			return sprintf( __( 'The ZIP’s folder or main file (%s) does not match this package.', 'ran-booster' ), $detail );
		}
		$outcome_code = $this->native_failure_outcome_code( $code );
		if ( null !== $outcome_code ) {
			return DeploymentOutcome::message_for_code( $outcome_code );
		}

		return match ( $code ) {
			'release_repository_conflict',
			'repository_release_owner_exists' => __( 'Releases require exclusive use of this repository. Stop managing the other packages in Booster before switching; their files can stay installed.', 'ran-booster' ),
			'subdirectory_not_supported' => __( 'Published releases require this plugin or theme to be at the repository root. Return to Branch to keep using its configured repository subdirectory.', 'ran-booster' ),
			'release_configuration_invalid',
			'target_registration_failed' => __( 'This package uses retired published-release settings, so Booster could not start its release checker. Return it to Branch, then validate and switch it back to Published releases.', 'ran-booster' ),
			'release_version_mismatch' => __( 'Release version mismatch — check published releases.', 'ran-booster' ),
			'release_header_missing' => __( 'The published package is missing its WordPress version header.', 'ran-booster' ),
			'package_header_missing' => __( 'The published package is missing a required WordPress plugin or theme header.', 'ran-booster' ),
			'release_header_invalid' => __( 'The published package has an invalid WordPress version header.', 'ran-booster' ),
			'package_header_invalid' => __( 'The published package has an invalid WordPress plugin or theme header.', 'ran-booster' ),
			'release_archive_unreadable',
			'package_archive_unreadable' => __( 'The published release archive could not be inspected.', 'ran-booster' ),
			'invalid_release_assets' => __( 'The published release assets could not be validated.', 'ran-booster' ),
			'preflight_unavailable' => match ( true ) {
				'operation_in_progress' === $reason => __( 'Another deployment is still running or needs attention. No package was installed.', 'ran-booster' ),
				in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) => ProviderFailure::rate_limit_message( $this->rate_limit_from_detail( $detail ) ),
				in_array( $reason, ProviderFailure::REQUEST_REASONS, true ) => ( new ProviderFailure( $reason ) )->message(),
				default => __( 'Published release validation is temporarily unavailable.', 'ran-booster' ),
			},
			'release_runtime_unavailable' => __( 'This server cannot currently run the published-release validator.', 'ran-booster' ),
			'package_update_uri_missing' => __( 'The published ZIP is missing the required Update URI header.', 'ran-booster' ),
			'package_update_uri_invalid' => __( 'The published ZIP’s Update URI does not match its configured repository.', 'ran-booster' ),
			'package_compatibility_missing',
			'package_compatibility_invalid' => $this->compatibility_detail_message( false, false, $detail )
				?? __( 'The published release is not compatible with this WordPress site.', 'ran-booster' ),
			'download_digest_mismatch' => __( 'The downloaded ZIP does not match the published digest.', 'ran-booster' ),
			'download_size_mismatch' => __( 'The downloaded ZIP does not match the published size.', 'ran-booster' ),
			'archive_php_requirement_incompatible' => $this->compatibility_detail_message( true, false, $detail )
				?? __( 'The release ZIP requires a different PHP version.', 'ran-booster' ),
			'archive_wordpress_requirement_incompatible' => $this->compatibility_detail_message( false, true, $detail )
				?? __( 'The release ZIP requires a different WordPress version.', 'ran-booster' ),
			'package_zip_extension_unavailable' => __( 'This server cannot inspect ZIP packages because its ZIP extension is unavailable.', 'ran-booster' ),
			'package_archive_size_invalid' => __( 'The downloaded release ZIP size does not match the size reported by the release.', 'ran-booster' ),
			'package_archive_too_large' => __( 'The published ZIP exceeds the maximum allowed size.', 'ran-booster' ),
			'package_archive_path_unsafe' => __( 'The published ZIP contains an unsafe file path.', 'ran-booster' ),
			'package_archive_path_duplicate',
			'package_archive_entry_duplicate' => __( 'The published ZIP contains duplicate file paths.', 'ran-booster' ),
			'package_archive_root_invalid' => __( 'The published ZIP does not have a single top-level package folder.', 'ran-booster' ),
			'package_archive_entry_limit' => __( 'The published ZIP exceeds the maximum allowed number of files.', 'ran-booster' ),
			'package_header_ambiguous' => __( 'The published ZIP contains multiple or duplicate WordPress package headers.', 'ran-booster' ),
			'release_version_invalid' => __( 'The published release tag does not contain a valid package version.', 'ran-booster' ),
			// Grouped operator-actionable buckets for the 35 github_updater_* status and registration codes (#1134).
			'github_updater_installed_header_missing' => __( 'The installed plugin or theme is missing a required header (such as Version or Update URI).', 'ran-booster' ),
			'github_updater_installed_update_uri_mismatch' => __( 'The installed package Update URI header does not match its configured repository.', 'ran-booster' ),
			'github_updater_installed_header_ambiguous',
			'github_updater_installed_header_invalid' => __( 'The installed plugin or theme header is invalid or ambiguous.', 'ran-booster' ),
			'github_updater_installed_requirement_incompatible' => $this->compatibility_detail_message( false, false, $detail, true )
				?? __( 'This site does not meet the PHP or WordPress version required by the installed package header.', 'ran-booster' ),
			'github_updater_installed_file_invalid',
			'github_updater_installed_file_missing',
			'github_updater_installed_file_unreadable',
			'github_updater_installed_file_not_regular',
			'github_updater_installed_file_symlink',
			'github_updater_installed_file_outside_root',
			'github_updater_installed_file_root_ambiguous',
			'github_updater_installed_file_changed',
			'github_updater_plugin_root_level_unsupported',
			'github_updater_theme_header_file_invalid',
			'github_updater_theme_nested_identity_unsupported' => __( 'The installed package files or folder layout do not meet WordPress release-update requirements.', 'ran-booster' ),
			'github_updater_declaration_invalid',
			'github_updater_provider_code_invalid',
			'github_updater_repository_locator_invalid',
			'github_updater_repository_identity_invalid',
			'github_updater_release_channel_invalid',
			'github_updater_update_policy_invalid',
			'github_updater_credential_resolver_invalid',
			'github_updater_maximum_artifact_bytes_invalid' => __( 'This package’s saved release configuration or site download limit is invalid.', 'ran-booster' ),
			'github_updater_unsupported_provider',
			'github_updater_target_declaration_conflict',
			'github_updater_target_composition_failed' => __( 'The release updater could not attach to this package’s Git provider or target.', 'ran-booster' ),
			'github_updater_release_incompatible' => __( 'A published release was found, but its ZIP asset, folder layout, version or Update URI does not match this package.', 'ran-booster' ),
			'github_updater_activation_boundary_missed',
			'github_updater_runtime_environment_invalid',
			'github_updater_runtime_selection_inactive',
			'github_updater_runtime_load_failed',
			'github_updater_runtime_handoff_invalid',
			'github_updater_protocol_conflict_inactive',
			'github_updater_status_unavailable' => __( 'Booster’s published-release runtime is inactive or unavailable for this package.', 'ran-booster' ),
			default => $default_message ?? __( 'Published release status needs attention.', 'ran-booster' ),
		};
	}

	public function is_diagnostic_code( string $code ): bool {
		if ( in_array( $code, array( 'release_repository_conflict', 'repository_release_owner_exists', 'release_changed', 'release_selection_changed', 'release_invalid', 'release_older', 'package_already_exists', 'package_type_mismatch' ), true ) ) {
			return false;
		}
		$normalized = $this->normalize_diagnostic_code( $code );
		return str_starts_with( $normalized, 'package_' )
			|| str_starts_with( $normalized, 'release_' )
			|| str_starts_with( $normalized, 'github_updater_' )
			|| null !== $this->native_failure_outcome_code( $normalized )
			|| in_array( $normalized, array( 'invalid_release_assets', 'preflight_unavailable', 'subdirectory_not_supported', 'target_registration_failed', 'download_digest_mismatch', 'download_size_mismatch', 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ), true );
	}

	/**
	 * Normalize bare native release-updater codes onto their canonical single-source diagnostic keys.
	 */
	private function normalize_diagnostic_code( string $code ): string {
		return match ( $code ) {
			'installed_file_changed',
			'installed_file_missing',
			'installed_file_not_regular',
			'installed_file_outside_root',
			'installed_file_symlink',
			'installed_file_unreadable',
			'installed_header_ambiguous',
			'installed_header_invalid',
			'installed_header_missing',
			'installed_requirement_incompatible',
			'installed_update_uri_mismatch' => 'github_updater_' . $code,
			'archive_header_duplicate' => 'package_header_ambiguous',
			'archive_update_uri_mismatch' => 'package_update_uri_invalid',
			'archive_version_mismatch' => 'release_version_mismatch',
			default => $code,
		};
	}

	/**
	 * Map native release-updater failure codes onto their single-source DeploymentOutcomeMessage buckets.
	 */
	private function native_failure_outcome_code( string $code ): ?string {
		return match ( $code ) {
			'acquisition_failed',
			'acquisition_identity_invalid' => 'archive_download_failed',
			'archive_changed_before_extraction',
			'binding_fence_lost',
			'release_changed',
			'remote_release_changed' => 'deployment_snapshot_changed',
			'archive_encrypted' => 'archive_encrypted',
			'archive_entry_limit' => 'archive_entry_limit',
			'archive_entry_unreadable',
			'archive_unreadable' => 'archive_zip_invalid',
			'archive_file_identity_mismatch',
			'archive_metadata_identity_mismatch',
			'runtime_package_identity_invalid',
			'staged_package_identity_invalid' => 'package_identity_mismatch',
			'archive_header_missing' => 'package_header_missing',
			'archive_header_unreadable' => 'package_header_unreadable',
			'archive_path_duplicate' => 'archive_path_collision',
			'archive_path_unsafe' => 'archive_path_unsafe',
			'archive_root_mismatch' => 'archive_layout_invalid',
			'archive_size_limit' => 'archive_expanded_too_large',
			'archive_target_policy_invalid',
			'policy_blocked' => 'policy_blocked',
			'archive_zip_extension_unavailable' => 'deployment_zip_extension_missing',
			'cleanup_failed' => 'archive_cleanup_failed',
			'filesystem_unsupported' => 'deployment_filesystem_unsupported',
			'maintenance_active' => 'deployment_maintenance_active',
			'descriptor_admission_rejected',
			'outcome_uncertain',
			'runtime_liveness_lost',
			'unverified_install_result' => 'restoration_uncertain',
			'target_is_working_copy' => 'target_is_working_copy',
			'unverified_pre_download',
			'unverified_pre_download_result',
			'unverified_pre_install' => 'worker_stopped',
			default => null,
		};
	}

	private function diagnostic_action( string $code, string $reason = '', string $detail = '' ): string {
		$code = $this->normalize_diagnostic_code( $code );
		if ( 'release_unavailable' === $code ) {
			if ( in_array( $reason, self::ARCHIVE_DIAGNOSTIC_REASONS, true ) ) {
				return $this->diagnostic_action( $reason );
			}

			return match ( $reason ) {
				'digest_missing' => __( 'Publish a new release version with a valid ZIP digest, then use Check releases.', 'ran-booster' ),
				'no_releases' => __( 'Review the release picker for skipped releases and the selected track, then use Check releases.', 'ran-booster' ),
				'package_asset_missing' => __( 'Publish a new release version with exactly one .zip package asset, then use Check releases.', 'ran-booster' ),
				'package_asset_ambiguous' => __( 'Publish a new release version with only one .zip package asset, then use Check releases.', 'ran-booster' ),
				'release_incompatible' => __( 'Make sure the release has exactly one package ZIP asset, and that its plugin or theme header and Update URI match this repository. Then use Check releases.', 'ran-booster' ),
				'package_type_mismatch' => __( 'Publish a new release version with a plugin ZIP for a plugin repository or a theme ZIP for a theme repository, then use Check releases.', 'ran-booster' ),
				default => __( 'Publish a release for the selected Stable or Preview track, make sure it has one package ZIP whose header and Update URI match this repository, then use Check releases.', 'ran-booster' ),
			};
		}

		if ( 'invalid_release_assets' === $code && 'release_identity_mismatch' === $reason && '' !== $detail ) {
			return __( 'Publish a ZIP whose folder and main file name match this package, then use Check releases.', 'ran-booster' );
		}

		return match ( $code ) {
			'release_repository_conflict',
			'repository_release_owner_exists' => __( 'Stop managing the other packages in Booster before switching this package to releases. Their files can stay installed.', 'ran-booster' ),
			'subdirectory_not_supported' => __( 'Return the package to Branch to keep its configured repository subdirectory.', 'ran-booster' ),
			'package_update_uri_missing' => __( 'Add the exact Update URI header for this repository to the main plugin file or theme style.css, publish a new release ZIP, then use Check releases.', 'ran-booster' ),
			'package_update_uri_invalid' => __( 'Change the Update URI header in the main plugin file or theme style.css to match this repository’s canonical HTTPS URL, publish a new release ZIP, then use Check releases.', 'ran-booster' ),
			'download_digest_mismatch',
			'download_size_mismatch' => __( 'Fix the package build and publish a new release version with a valid ZIP asset, then use Check releases.', 'ran-booster' ),
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
			'package_compatibility_missing',
			'package_compatibility_invalid' => __( 'Publish a package whose WordPress and PHP compatibility headers include this site, or choose a compatible release track.', 'ran-booster' ),
			'release_version_mismatch' => __( 'Align the packaged WordPress Version header with the release tag, publish a corrected ZIP, then use Check releases.', 'ran-booster' ),
			'release_version_invalid' => __( 'Publish the release under a valid version tag (for example v1.2.0) with a matching packaged Version header, then use Check releases.', 'ran-booster' ),
			'package_archive_unreadable',
			'release_archive_unreadable' => __( 'Rebuild a valid, readable release .zip asset and publish a new release version, then use Check releases.', 'ran-booster' ),
			'package_archive_size_invalid' => __( 'Verify the release ZIP is not truncated or corrupted, fix the build and publish a new release version, then use Check releases.', 'ran-booster' ),
			'package_archive_too_large' => __( 'Reduce the release ZIP size by removing unneeded files so it fits within the allowed limit, publish a new release version, then use Check releases.', 'ran-booster' ),
			'package_archive_path_unsafe' => __( 'Rebuild the release ZIP without symlinks, absolute paths, or parent-directory segments (..), publish a new release version, then use Check releases.', 'ran-booster' ),
			'package_archive_path_duplicate',
			'package_archive_entry_duplicate' => __( 'Rebuild the release ZIP without duplicate or case-colliding file paths, publish a new release version, then use Check releases.', 'ran-booster' ),
			'package_archive_root_invalid' => __( 'Repackage the release ZIP so all package files live inside a single matching top-level directory, publish a new release version, then use Check releases.', 'ran-booster' ),
			'package_archive_entry_limit' => __( 'Reduce the number of files packaged in the release ZIP (for example by excluding development or build files), publish a new release version, then use Check releases.', 'ran-booster' ),
			'release_header_missing',
			'release_header_invalid' => __( 'Correct the plugin or theme header in the distributable ZIP, publish a new release asset, then recheck.', 'ran-booster' ),
			'package_header_missing' => __( 'Add the required WordPress plugin or theme header fields (such as Plugin Name or Theme Name and Version) to the main plugin file or theme style.css in the distributable ZIP, publish a new release asset, then use Check releases.', 'ran-booster' ),
			'package_header_invalid' => __( 'Fix malformed WordPress plugin or theme header values (such as Version, Template, or compatibility fields) in the main plugin file or theme style.css, publish a new release ZIP, then use Check releases.', 'ran-booster' ),
			'package_header_ambiguous' => __( 'Remove extra header files or duplicate header declarations so the distributable ZIP declares one unambiguous plugin or theme header, publish a new release asset, then use Check releases.', 'ran-booster' ),
			'release_runtime_unavailable',
			'package_zip_extension_unavailable',
			'archive_zip_extension_unavailable' => __( 'Enable the PHP ZIP extension and confirm temporary-file storage is writable on this server, then retry.', 'ran-booster' ),
			'release_configuration_invalid',
			'target_registration_failed' => __( 'Return the package to Branch, verify its repository settings, then validate and switch it back to Published releases.', 'ran-booster' ),
			'github_updater_installed_header_missing' => __( 'Check that the main plugin file or theme style.css declares a valid Plugin Name or Theme Name, Version and Update URI header, deploy the corrected package, then run Check now.', 'ran-booster' ),
			'github_updater_installed_update_uri_mismatch' => __( 'Add or update the exact Update URI header for this repository in the main plugin file or theme style.css, deploy the corrected package, then run Check now.', 'ran-booster' ),
			'github_updater_installed_header_ambiguous',
			'github_updater_installed_header_invalid' => __( 'Ensure the package has one valid Plugin Name or Theme Name, Version and Update URI header in its main plugin file or theme style.css, then run Check now.', 'ran-booster' ),
			'github_updater_installed_requirement_incompatible' => __( 'Update this site’s PHP or WordPress version to meet Requires PHP and Requires at least, or install a compatible package version, then run Check now.', 'ran-booster' ),
			'github_updater_installed_file_invalid',
			'github_updater_installed_file_missing',
			'github_updater_installed_file_unreadable',
			'github_updater_installed_file_not_regular',
			'github_updater_installed_file_symlink',
			'github_updater_installed_file_outside_root',
			'github_updater_installed_file_root_ambiguous',
			'github_updater_installed_file_changed',
			'github_updater_plugin_root_level_unsupported',
			'github_updater_theme_header_file_invalid',
			'github_updater_theme_nested_identity_unsupported' => __( 'Verify the plugin or theme is installed as regular readable files inside its own directory under wp-content/plugins/ or wp-content/themes/ (no symlinks or loose root-level plugin files), then run Check now.', 'ran-booster' ),
			'github_updater_declaration_invalid',
			'github_updater_provider_code_invalid',
			'github_updater_repository_locator_invalid',
			'github_updater_repository_identity_invalid',
			'github_updater_release_channel_invalid',
			'github_updater_update_policy_invalid',
			'github_updater_credential_resolver_invalid',
			'github_updater_maximum_artifact_bytes_invalid' => __( 'Check this package’s repository, credential, release track and RAN_BOOSTER_MAX_DOWNLOAD_BYTES setting, or switch the package to Branch and back to Published releases.', 'ran-booster' ),
			'github_updater_unsupported_provider',
			'github_updater_target_declaration_conflict',
			'github_updater_target_composition_failed' => __( 'Confirm the Git provider is active and no other plugin registers a release updater for this same package, then run Check now.', 'ran-booster' ),
			'github_updater_release_incompatible' => __( 'Confirm the release has one .zip asset whose top-level folder, Version, Update URI, Requires PHP and Requires at least headers match this package, then run Check now.', 'ran-booster' ),
			'github_updater_activation_boundary_missed',
			'github_updater_runtime_environment_invalid',
			'github_updater_runtime_selection_inactive',
			'github_updater_runtime_load_failed',
			'github_updater_runtime_handoff_invalid',
			'github_updater_protocol_conflict_inactive',
			'github_updater_status_unavailable' => __( 'No package-level fix applies here. Check the site’s published-release runtime and protocol status using the technical reason below.', 'ran-booster' ),
			'descriptor_admission_rejected',
			'outcome_uncertain',
			'runtime_liveness_lost',
			'unverified_install_result' => __( 'Verify the installed plugin or theme version and activation state before allowing another update. If it still needs attention, use the technical reason below to investigate.', 'ran-booster' ),
			'preflight_unavailable' => 'operation_in_progress' === $reason
				? __( 'Wait for the running deployment to finish or resolve it before switching this package to releases.', 'ran-booster' )
				: __( 'Review the release, repository access and packaged WordPress headers, then retry. If it still fails, use the technical reason below to investigate.', 'ran-booster' ),
			default => __( 'Review the release, repository access and packaged WordPress headers, then retry. If it still fails, use the technical reason below to investigate.', 'ran-booster' ),
		};
	}

	private function unable_to_check_message( string $reason, string $detail ): string {
		if ( in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
			return ProviderFailure::rate_limit_message( $this->rate_limit_from_detail( $detail ) );
		}
		if ( in_array( $reason, ProviderFailure::REQUEST_REASONS, true ) ) {
			return ( new ProviderFailure( $reason ) )->message();
		}

		return __( 'Published releases could not be checked. No package was installed and no package settings were changed.', 'ran-booster' );
	}

	/**
	 * Parse a bounded PRG detail payload (`<retry_at>`, `<retry_at>:<provider>`, or `:<provider>`) back into rate-limit facts.
	 *
	 * @return array{provider:string,retry_at:int|null}|null
	 */
	public function rate_limit_from_detail( string $detail ): ?array {
		if ( '' === $detail ) {
			return null;
		}
		if ( 1 === preg_match( '/\A([1-9][0-9]{0,14})(?::(.*))?\z/D', $detail, $matches ) ) {
			return array(
				'provider' => $matches[2] ?? '',
				'retry_at' => (int) $matches[1],
			);
		}
		if ( str_starts_with( $detail, ':' ) ) {
			return array(
				'provider' => substr( $detail, 1 ),
				'retry_at' => null,
			);
		}

		return null;
	}

	private function refreshed_result_message( ?ReleaseTrackingStatus $status ): string {
		return null === $status
			? __( 'The release check completed, but its version result is unavailable. Review the package status below.', 'ran-booster' )
			: FeedbackFlash::release_checked();
	}

	/**
	 * Project a persisted native release update outcome into a static inline AdminNotice specification, or null when clear.
	 *
	 * @param array{available:bool,state:'needs_review'|'failed'|'refused'|null,record:?array<string,int|string|null>}|null $outcome
	 * @return array{state:'needs_review'|'failed'|'refused',intent:'error'|'warning',title:string,description_html:string}|null
	 */
	public function release_update_outcome_notice( ?array $outcome, string $provider_code, string $type, string $identifier, bool $working_copy_blocked = false ): ?array {
		$state  = is_array( $outcome ) && true === ( $outcome['available'] ?? false ) ? ( $outcome['state'] ?? null ) : null;
		$record = is_array( $outcome['record'] ?? null ) ? $outcome['record'] : null;
		if ( null === $record || ! in_array( $state, array( 'needs_review', 'failed', 'refused' ), true ) ) {
			return null;
		}
		[$msg_status, $msg_reason, $intent, $title] = match ( $state ) {
			'needs_review' => array( 'incomplete', 'release_update.unconfirmed', 'error', __( 'Needs review', 'ran-booster' ) ),
			'failed'       => array( 'failed', 'install_failed', 'error', __( 'Update failed', 'ran-booster' ) ),
			'refused'      => array( 'rejected', 'install_rejected', 'warning', __( 'Update refused', 'ran-booster' ) ),
		};
		$encoded  = $record['facts'] ?? null;
		$facts    = is_string( $encoded ) && strlen( $encoded ) <= 4096 ? json_decode( $encoded, true ) : null;
		$diag     = is_array( $facts ) && is_string( $facts['diagnostic_code'] ?? null ) ? $facts['diagnostic_code'] : '';
		$lead     = DeploymentOutcomeMessage::for_activity( $msg_status, $msg_reason, '', $encoded );
		$detail   = '' === $diag || ( $working_copy_blocked && 'target_is_working_copy' === $diag ) || in_array( $diag, array( 'descriptor_admission_rejected', 'outcome_uncertain', 'runtime_liveness_lost', 'unverified_install_result', 'unverified_pre_download', 'unverified_pre_download_result', 'unverified_pre_install' ), true ) ? '' : $this->diagnostic_message( $diag, default_message: '' );
		$time     = PackageStatusProjection::site_time_html( (string) ( $record['completed_at'] ?? $record['sort_at'] ?? '' ) );
		$activity = current_user_can( 'manage_options' ) ? '<a href="' . esc_url( FeedbackFlash::activity_url( $provider_code, $type, $identifier ) ) . '">' . esc_html__( 'View activity', 'ran-booster' ) . '</a>' : '';
		$meta     = implode( '<span aria-hidden="true"> · </span>', array_filter( array( $time, $activity ), static fn ( string $part ): bool => '' !== $part ) );
		return array(
			'state'            => $state,
			'intent'           => $intent,
			'title'            => $title,
			'description_html' => '<p>' . esc_html( '' !== $detail ? $lead . ' ' . $detail : $lead ) . '</p>' . ( '' !== $meta ? '<p>' . $meta . '</p>' : '' ),
		);
	}

	public function release_status_message( ReleaseTrackingStatus $status, string $offered_version ): string {
		$installed = self::bounded_string( $status->installed_version(), 64 );
		$latest    = self::bounded_string( $offered_version, 64 );
		if ( '' !== $latest ) {
			return sprintf(
				/* translators: 1: installed version, 2: available version. */
				__( 'You have version %1$s. An update to version %2$s is available.', 'ran-booster' ),
				'' !== $installed ? $installed : __( 'unknown', 'ran-booster' ),
				$latest
			);
		}

		$message = match ( true ) {
			/* translators: %s is the installed version. */
			'disabled' === $status->deployment_policy() => __( 'Version %s is installed. Updates are off for this package.', 'ran-booster' ),
			/* translators: %s is the installed version. */
			$status->update_available() => __( 'Version %s is installed. WordPress has no current update offer.', 'ran-booster' ),
			/* translators: %s is the installed version. */
			default => __( 'Version %s is installed. No newer eligible release was found.', 'ran-booster' ),
		};
		return sprintf( $message, '' !== $installed ? $installed : __( 'unknown', 'ran-booster' ) );
	}

	/** Render the exact Update URI header copy notice for an ineligible package. */
	public function render_update_uri_remediation( string $package_type, string $expected_update_uri ): void {
		$file_hint = 'theme' === $package_type
			? __( 'Add this line to style.css in the theme header:', 'ran-booster' )
			: __( 'Add this line to the main plugin file header:', 'ran-booster' );
		?>
		<div class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info ran-booster-release-remediation" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info">
			<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php esc_html_e( 'Add this exact header, deploy the corrected package, then check again:', 'ran-booster' ); ?></div>
			<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p><?php echo esc_html( $file_hint ); ?></p>
				<?php
				$copy_value = 'Update URI: ' . $expected_update_uri;
				$copy_label = __( 'Copy Update URI header', 'ran-booster' );
				include dirname( __DIR__, 3 ) . '/views/copy-displayed-value.php';
				?>
			</div>
			<?php NoticeIcon::print_intent( 'info' ); ?>
		</div>
		<?php
	}

	/** Map a release diagnostic code to its matching Documentation anchor, or an empty string when none applies. */
	private function diagnostic_docs_anchor( string $code, string $reason = '' ): string {
		$normalized = $this->normalize_diagnostic_code( $code );
		if ( 'release_unavailable' === $normalized ) {
			return match ( $reason ) {
				'no_releases' => 'ran-booster-skipped-releases',
				'package_asset_missing',
				'package_asset_ambiguous',
				'release_incompatible',
				'' => 'ran-booster-release-requirements',
				default => 'release_unavailable' !== $reason ? $this->diagnostic_docs_anchor( $reason ) : '',
			};
		}

		return match ( $normalized ) {
			'github_updater_activation_boundary_missed',
			'github_updater_runtime_environment_invalid',
			'github_updater_runtime_selection_inactive',
			'github_updater_runtime_load_failed',
			'github_updater_runtime_handoff_invalid',
			'github_updater_protocol_conflict_inactive',
			'github_updater_status_unavailable' => 'ran-booster-release-runtime',
			'github_updater_installed_requirement_incompatible',
			'release_runtime_unavailable',
			'package_zip_extension_unavailable',
			'archive_zip_extension_unavailable' => 'ran-booster-requirements',
			'github_updater_installed_file_invalid',
			'github_updater_installed_file_missing',
			'github_updater_installed_file_unreadable',
			'github_updater_installed_file_not_regular',
			'github_updater_installed_file_symlink',
			'github_updater_installed_file_outside_root',
			'github_updater_installed_file_root_ambiguous',
			'github_updater_installed_file_changed',
			'github_updater_plugin_root_level_unsupported',
			'github_updater_theme_header_file_invalid',
			'github_updater_theme_nested_identity_unsupported' => 'ran-booster-package-requirements',
			'target_is_working_copy' => 'ran-booster-working-copies',
			'descriptor_admission_rejected',
			'maintenance_active',
			'outcome_uncertain',
			'runtime_liveness_lost',
			'unverified_install_result' => 'ran-booster-deployment-recovery',
			'github_updater_installed_header_missing',
			'github_updater_installed_header_ambiguous',
			'github_updater_installed_header_invalid',
			'github_updater_installed_update_uri_mismatch',
			'github_updater_declaration_invalid',
			'github_updater_repository_locator_invalid',
			'github_updater_repository_identity_invalid',
			'github_updater_maximum_artifact_bytes_invalid',
			'github_updater_release_incompatible',
			'subdirectory_not_supported',
			'release_header_missing',
			'release_header_invalid',
			'package_compatibility_missing',
			'archive_header_missing',
			'archive_header_unreadable',
			'release_archive_unreadable',
			'archive_unreadable',
			'archive_entry_unreadable',
			'archive_encrypted',
			'archive_size_limit',
			'download_size_mismatch',
			'archive_path_unsafe',
			'package_archive_entry_duplicate',
			'archive_path_duplicate',
			'archive_entry_limit',
			'archive_root_mismatch',
			'archive_file_identity_mismatch',
			'archive_metadata_identity_mismatch',
			'staged_package_identity_invalid',
			'runtime_package_identity_invalid',
			'invalid_release_assets' => 'ran-booster-release-requirements',
			default => in_array( $normalized, self::ARCHIVE_DIAGNOSTIC_REASONS, true )
				? 'ran-booster-release-requirements'
				: '',
		};
	}

	/** Render the expandable failure remediation panel with capability-gated Documentation and Troubleshooting links. */
	public function render_failure_help( string $code, string $message = '', string $reason = '', string $detail = '' ): void {
		$links_html = '';
		if ( current_user_can( 'manage_options' ) ) {
			$admin_base            = AdminRoutes::admin_url();
			$docs_anchor           = $this->diagnostic_docs_anchor( $code, $reason );
			$troubleshooting_panel = in_array( $docs_anchor, array( 'ran-booster-release-runtime', 'ran-booster-requirements' ), true )
				? 'installation'
				: 'logging';
			$troubleshooting_url   = $admin_base . '?page=ran-booster&tab=troubleshooting&panel=' . $troubleshooting_panel;
			$troubleshooting_label = 'installation' === $troubleshooting_panel
				? __( 'Open Troubleshooting installation', 'ran-booster' )
				: __( 'Open Troubleshooting', 'ran-booster' );
			$docs_link             = '' !== $docs_anchor
				? '<a href="' . esc_url( $admin_base . '?page=ran-booster&tab=documentation#' . $docs_anchor ) . '">' . esc_html__( 'Read documentation', 'ran-booster' ) . '</a><span aria-hidden="true"> · </span>'
				: '';
			$links_html            = '<p>' . $docs_link . '<a href="' . esc_url( $troubleshooting_url ) . '">' . esc_html( $troubleshooting_label ) . '</a></p>';
		}
		ob_start();
		?>
		<p><strong><?php esc_html_e( 'What Booster found:', 'ran-booster' ); ?></strong> <?php echo esc_html( '' !== $message ? $message : $this->diagnostic_message( $code, $reason, $detail ) ); ?></p>
		<p><strong><?php esc_html_e( 'What to do:', 'ran-booster' ); ?></strong> <?php echo esc_html( $this->diagnostic_action( $code, $reason, $detail ) ); ?></p>
		<?php echo $links_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every interpolated URL and text fragment inside is escaped with esc_url() and esc_html*(). ?>
		<p><strong><?php esc_html_e( 'Technical reason:', 'ran-booster' ); ?></strong> <code><?php echo esc_html( $code ); ?></code></p>
		<?php
		\RAN\Admin\Component\AdminDisclosure::print(
			'release-failure-help',
			__( 'Why this happened and how to fix it', 'ran-booster' ),
			(string) ob_get_clean()
		);
	}

	/** @param ReleaseTrackingEligibility $eligibility */
	public function eligibility_message( object $eligibility, string $source ): string {
		return match ( $eligibility->code() ) {
			'subdirectory_not_supported' => 'branch' === $source
				? __( 'Published releases require this plugin or theme to be at the repository root. This package can continue using its configured repository subdirectory with Branch deployments.', 'ran-booster' )
				: __( 'Published releases require this plugin or theme to be at the repository root. Return to Branch to keep using its configured repository subdirectory.', 'ran-booster' ),
			'missing_update_uri' => __( 'This package header does not declare an Update URI for its configured repository.', 'ran-booster' ),
			'mismatched_update_uri' => __( 'This package header Update URI does not match its configured repository.', 'ran-booster' ),
			'unsupported_provider' => __( 'The Git provider does not support published release tracking.', 'ran-booster' ),
			'invalid_repository' => __( 'The configured repository is invalid.', 'ran-booster' ),
			'target_already_uses_ran_updater' => __( 'This package already registers its own release updater. Use either that updater or Booster published-release tracking, not both.', 'ran-booster' ),
			default => __( 'The installed plugin or theme identity is not eligible for published release tracking.', 'ran-booster' ),
		};
	}

	/** A status failure whose condition the package's own eligibility check already states, in its own sentence. */
	public function eligibility_explains_failure( ReleaseTrackingStatus $status ): bool {
		return match ( $this->normalize_diagnostic_code( $status->failure_code() ) ) {
			'github_updater_installed_header_missing' => 'missing_update_uri' === $status->eligibility()->code(),
			'github_updater_installed_update_uri_mismatch' => 'mismatched_update_uri' === $status->eligibility()->code(),
			default => false,
		};
	}

	/** @param ReleaseTrackingEligibility $eligibility */
	public function requires_update_uri_remediation( object $eligibility ): bool {
		return '' !== $eligibility->expected_update_uri()
			&& in_array( $eligibility->code(), array( 'missing_update_uri', 'mismatched_update_uri' ), true );
	}

	/** Normalize an arbitrary track input to its closed release-channel identifier, or null. */
	public static function normalize_release_channel( mixed $channel ): ?string {
		return is_string( $channel )
			&& in_array( $channel, array( 'stable', 'prerelease' ), true )
				? $channel
				: null;
	}

	/** Format a release track identifier into its localized short display label. */
	public static function release_track_label( mixed $channel ): string {
		return PackageStatusProjection::release_track_label( self::normalize_release_channel( $channel ) );
	}

	/** Bound a UTF-8 display string to a fixed byte length. */
	public static function bounded_string( string $value, int $maximum_bytes ): string {
		if ( strlen( $value ) <= $maximum_bytes ) {
			return $value;
		}

		return function_exists( 'mb_strcut' )
			? mb_strcut( $value, 0, $maximum_bytes, 'UTF-8' )
			: substr( $value, 0, $maximum_bytes );
	}

	/** Format a closed ProviderFailure reason code using Core's canonical ProviderFailure vocabulary. */
	public function provider_failure_message( string $reason ): string {
		if ( '' === $reason || ! in_array( $reason, ProviderFailure::REASONS, true ) ) {
			return '';
		}

		return ( new ProviderFailure( $reason ) )->message();
	}

	/** Render escaped HTML for an optional Core-generated lookup-credential hint sentence. */
	public static function lookup_hint_html( mixed $hint ): string {
		if ( ! is_array( $hint ) || ! is_string( $hint['url'] ?? null ) || '' === $hint['url'] ) {
			return '';
		}
		$query = wp_parse_url( $hint['url'], PHP_URL_QUERY );
		if ( is_string( $query ) ) {
			$args = array();
			parse_str( $query, $args );
			if ( 'overview' === ( $args['tab'] ?? null ) ) {
				return '';
			}
		}
		$safe_url = esc_url( $hint['url'] );
		if ( '' === $safe_url ) {
			return '';
		}
		$link = '<a href="' . $safe_url . '">' . esc_html__( 'provider settings', 'ran-booster' ) . '</a>';

		/* translators: %s: link to provider settings. */
		return ' ' . sprintf( esc_html__( 'Or choose a dedicated lookup credential in %s.', 'ran-booster' ), $link );
	}

	/** Closed operator-facing copy for managed release inspection rejections.
	 * @param list<string> $rejection_reasons */
	public function managed_inspection_rejection_message( string $reason, string $code = '', string $requires_php = '', string $requires_wordpress = '', array $rejection_reasons = array() ): string {
		if ( 'repository_identity_changed' === $reason || 'provider_repository_changed' === $code ) {
			return __( 'The live repository no longer matches the saved repository identity. No files were changed.', 'ran-booster' );
		}

		return match ( $reason ) {
			'digest_missing' => __( 'The release ZIP has an invalid digest or is missing a required digest. Publish a new release version with a valid ZIP digest, then check again.', 'ran-booster' ),
			'download_digest_mismatch' => __( 'The downloaded ZIP does not match the published digest. Fix the package build and publish a new release version, then check again.', 'ran-booster' ),
			'package_asset_missing' => __( 'This release has no qualifying ZIP. Publish a new release version with one qualifying package ZIP, then check again.', 'ran-booster' ),
			'package_asset_ambiguous' => __( 'This release has multiple qualifying ZIP assets. Publish a new release version with only one qualifying package ZIP, then check again.', 'ran-booster' ),
			'package_type_mismatch' => __( 'The release ZIP holds the other package type: a theme instead of a plugin, or a plugin instead of a theme. Publish a new release version with a matching plugin or theme ZIP, then check again.', 'ran-booster' ),
			'package_header_missing' => __( 'The published package is missing a required WordPress plugin or theme header. Add the required header fields (such as Plugin Name or Theme Name and Version) to the main plugin file or theme style.css, publish a new release version, then check again.', 'ran-booster' ),
			'package_header_invalid' => __( 'The published package has an invalid WordPress plugin or theme header. Fix malformed header values (such as Version, Template, or compatibility fields) in the main plugin file or theme style.css, publish a new release version, then check again.', 'ran-booster' ),
			'package_header_ambiguous' => __( 'The published ZIP contains multiple or duplicate WordPress package headers. Keep only one plugin or theme header file with no duplicate header declarations, publish a new release version, then check again.', 'ran-booster' ),
			'release_version_mismatch' => __( 'The release ZIP version does not match the release tag. Align the packaged Version header with the release tag, publish a new release version, then check again.', 'ran-booster' ),
			'release_version_invalid' => __( 'The published release tag does not contain a valid package version. Publish the release using a valid version tag, then check again.', 'ran-booster' ),
			'package_update_uri_missing' => __( 'The published ZIP is missing the required Update URI header. Add the repository’s Update URI header to the main plugin file or theme style.css, publish a new release version, then check again.', 'ran-booster' ),
			'package_update_uri_invalid' => __( 'The published ZIP’s Update URI does not match its configured repository. Update the Update URI header to match this repository, publish a new release version, then check again.', 'ran-booster' ),
			'package_compatibility_invalid',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible' => $this->managed_compatibility_rejection_message( $reason, $requires_php, $requires_wordpress, $rejection_reasons ),
			'package_archive_unreadable' => __( 'The published release archive could not be inspected. Rebuild a valid, readable ZIP asset and publish a new release version, then check again.', 'ran-booster' ),
			'package_archive_size_invalid' => __( 'The downloaded release ZIP size does not match the size reported by the release. Verify the build is not truncated or corrupted and publish a new release version, then check again.', 'ran-booster' ),
			'package_archive_too_large' => __( 'The published ZIP exceeds the maximum allowed size. Remove unnecessary files to shrink the ZIP and publish a new release version, then check again.', 'ran-booster' ),
			'package_archive_path_unsafe' => __( 'The published ZIP contains an unsafe file path. Remove symlinks, absolute paths, or parent-directory segments from the ZIP and publish a new release version, then check again.', 'ran-booster' ),
			'package_archive_path_duplicate' => __( 'The published ZIP contains duplicate file paths. Remove colliding or case-duplicate entries from the ZIP and publish a new release version, then check again.', 'ran-booster' ),
			'package_archive_root_invalid' => __( 'The published ZIP does not have a single top-level package folder. Package all files inside one matching top-level directory and publish a new release version, then check again.', 'ran-booster' ),
			'package_archive_entry_limit' => __( 'The published ZIP exceeds the maximum allowed number of files. Reduce the file count in the ZIP (for example by excluding development or build files) and publish a new release version, then check again.', 'ran-booster' ),
			default => '',
		};
	}

	/** Closed operator-facing copy for prospective Create/Connect release field rejections. */
	public function prospective_field_error_message( string $reason, string $type, string $version_label, bool $branch_paused, string $requires_php = '', string $requires_wordpress = '' ): string {
		$is_theme = 'theme' === $type;
		if ( 'package_type_mismatch' === $reason ) {
			return $is_theme
				? __( 'This repository holds a plugin.', 'ran-booster' )
				: __( 'This repository holds a theme.', 'ran-booster' );
		}
		if ( 'connect_folder_mismatch' === $reason ) {
			$base = $is_theme
				? __( 'This release installs into a different folder than the installed theme. No files were changed.', 'ran-booster' )
				: __( 'This release installs into a different folder or main file than the installed plugin. No files were changed.', 'ran-booster' );

			return $branch_paused ? $base : $base . ' ' . __( 'Use Branch to connect it.', 'ran-booster' );
		}
		if ( 'installed_update_uri_missing' === $reason ) {
			$base = __( "This working copy's installed header has no Update URI for this repository, so Releases can't connect without changing files. No files were changed.", 'ran-booster' );

			return $branch_paused ? $base : $base . ' ' . __( 'Use Branch to connect it.', 'ran-booster' );
		}
		if ( 'installed_update_uri_mismatch' === $reason ) {
			$base = __( "This working copy's installed Update URI doesn't match this repository, so Releases can't connect without changing files. No files were changed.", 'ran-booster' );

			return $branch_paused ? $base : $base . ' ' . __( 'Use Branch to connect it.', 'ran-booster' );
		}

		$next_step = $branch_paused
			? __( 'Choose a different release.', 'ran-booster' )
			: __( 'Choose a different release, or use Branch.', 'ran-booster' );
		$detail    = match ( $reason ) {
			'digest_missing' => __( 'Its published ZIP digest is invalid or missing where required, so Booster cannot verify it.', 'ran-booster' ),
			'download_digest_mismatch' => __( 'The downloaded ZIP does not match the published digest.', 'ran-booster' ),
			'package_asset_missing' => __( 'It has no installable ZIP asset.', 'ran-booster' ),
			'package_asset_ambiguous' => __( 'It has more than one ZIP asset, so Booster cannot tell which to install.', 'ran-booster' ),
			'package_header_missing' => $is_theme
				? __( 'The release ZIP is missing a required theme header.', 'ran-booster' )
				: __( 'The release ZIP is missing a required plugin header.', 'ran-booster' ),
			'package_header_invalid' => $is_theme
				? __( 'The release ZIP has an invalid theme header.', 'ran-booster' )
				: __( 'The release ZIP has an invalid plugin header.', 'ran-booster' ),
			'package_header_ambiguous' => $is_theme
				? __( 'The release ZIP contains multiple or duplicate theme headers.', 'ran-booster' )
				: __( 'The release ZIP contains multiple or duplicate plugin headers.', 'ran-booster' ),
			'release_version_mismatch' => __( 'The release ZIP version does not match the release tag.', 'ran-booster' ),
			'release_version_invalid' => __( 'The published release tag does not contain a valid package version.', 'ran-booster' ),
			'package_update_uri_missing' => __( 'The published ZIP is missing the required Update URI header.', 'ran-booster' ),
			'package_update_uri_invalid' => __( 'The published ZIP’s Update URI does not match its configured repository.', 'ran-booster' ),
			'package_compatibility_invalid' => PackageStatusProjection::format_release_compatibility_message( false, false, $requires_php, $requires_wordpress )
				?? __( 'The published release is not compatible with this WordPress site.', 'ran-booster' ),
			'archive_php_requirement_incompatible' => PackageStatusProjection::format_release_compatibility_message( true, false, $requires_php )
				?? __( 'The release ZIP requires a different PHP version.', 'ran-booster' ),
			'archive_wordpress_requirement_incompatible' => PackageStatusProjection::format_release_compatibility_message( false, true, null, $requires_wordpress )
				?? __( 'The release ZIP requires a different WordPress version.', 'ran-booster' ),
			'package_archive_unreadable' => __( 'The published release archive could not be inspected.', 'ran-booster' ),
			'package_archive_size_invalid' => __( 'The downloaded release ZIP size does not match the size reported by the release.', 'ran-booster' ),
			'package_archive_too_large' => __( 'The published ZIP exceeds the maximum allowed size.', 'ran-booster' ),
			'package_archive_path_unsafe' => __( 'The published ZIP contains an unsafe file path.', 'ran-booster' ),
			'package_archive_path_duplicate' => __( 'The published ZIP contains duplicate file paths.', 'ran-booster' ),
			'package_archive_root_invalid' => __( 'The published ZIP does not have a single top-level package folder.', 'ran-booster' ),
			'package_archive_entry_limit' => __( 'The published ZIP exceeds the maximum allowed number of files.', 'ran-booster' ),
			'package_identity_mismatch' => $is_theme
				? __( 'The release folder does not match an installable theme layout.', 'ran-booster' )
				: __( 'The release folder does not match an installable plugin layout.', 'ran-booster' ),
			'release_identity_mismatch' => __( 'The release changed on the Git provider while checking.', 'ran-booster' ),
			default => '',
		};

		if ( '' !== $version_label && '' !== $detail ) {
			/* translators: 1: release version such as v0.3.0; 2: specific check failure reason; 3: next-step guidance. */
			return sprintf( __( "Version %1\$s didn't pass its checks. %2\$s No files were changed. %3\$s", 'ran-booster' ), $version_label, $detail, $next_step );
		}
		if ( '' !== $version_label ) {
			/* translators: 1: release version such as v0.3.0; 2: next-step guidance. */
			return sprintf( __( "Version %1\$s didn't pass its checks. No files were changed. %2\$s", 'ran-booster' ), $version_label, $next_step );
		}
		if ( '' !== $detail ) {
			/* translators: 1: specific check failure reason; 2: next-step guidance. */
			return sprintf( __( "The selected release didn't pass its checks. %1\$s No files were changed. %2\$s", 'ran-booster' ), $detail, $next_step );
		}

		/* translators: %s: next-step guidance. */
		return sprintf( __( "The selected release didn't pass its checks. No files were changed. %s", 'ran-booster' ), $next_step );
	}

	private function compatibility_detail_message( bool $php_unmet, bool $wp_unmet, string $detail, bool $installed = false ): ?string {
		$compat = ManagedReleaseSourceBridge::decode_compatibility_requirements( $detail );
		return PackageStatusProjection::format_release_compatibility_message( $php_unmet, $wp_unmet, $compat['requires_php'], $compat['requires_wordpress'], $installed );
	}

	/** @param list<string> $rejection_reasons */
	private function managed_compatibility_rejection_message( string $reason, string $requires_php, string $requires_wordpress, array $rejection_reasons ): string {
		$php_unmet = 'archive_php_requirement_incompatible' === $reason || in_array( 'archive_php_requirement_incompatible', $rejection_reasons, true );
		$wp_unmet  = 'archive_wordpress_requirement_incompatible' === $reason || in_array( 'archive_wordpress_requirement_incompatible', $rejection_reasons, true );
		if ( ! $php_unmet && ! $wp_unmet ) {
			$php_unmet = '' !== ManagedReleaseSourceBridge::valid_compatibility_version( $requires_php );
			$wp_unmet  = '' !== ManagedReleaseSourceBridge::valid_compatibility_version( $requires_wordpress );
		}
		$lead = PackageStatusProjection::format_release_compatibility_message( $php_unmet, $wp_unmet, $requires_php, $requires_wordpress );
		if ( null !== $lead ) {
			return $lead . ' ' . match ( true ) {
				$php_unmet && $wp_unmet => __( 'Adjust the package’s Requires at least or Requires PHP headers, or upgrade this site before checking again.', 'ran-booster' ),
				$php_unmet => __( 'Update the package’s Requires PHP header or upgrade PHP on this site, then check again.', 'ran-booster' ),
				default    => __( 'Update the package’s Requires at least header or upgrade WordPress on this site, then check again.', 'ran-booster' ),
			};
		}

		return match ( $reason ) {
			'archive_php_requirement_incompatible'       => __( 'The published release requires a different PHP version than this site runs. Update the package’s Requires PHP header or upgrade PHP on this site, then check again.', 'ran-booster' ),
			'archive_wordpress_requirement_incompatible' => __( 'The published release requires a different WordPress version than this site runs. Update the package’s Requires at least header or upgrade WordPress on this site, then check again.', 'ran-booster' ),
			default                                      => __( 'The published release is not compatible with this WordPress site. Adjust the package’s Requires at least or Requires PHP headers, or upgrade this site before checking again.', 'ran-booster' ),
		};
	}
}
