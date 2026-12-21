<?php
/**
 * Closed reason codes and user-facing explanations for Blueprint review items.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Portability;

/** A closed, non-secret explanation for a target package action. */
enum TargetPackageReason: string {
	case NONE                             = 'none';
	case ALREADY_MANAGED                  = 'already_managed';
	case MANAGEMENT_CONFLICT              = 'management_conflict';
	case STALE_MANAGEMENT                 = 'stale_management';
	case MALFORMED_MANAGEMENT             = 'malformed_management';
	case CREDENTIAL_REQUIRED              = 'credential_required';
	case LOCAL_SECRET_STORE_UNAVAILABLE   = 'local_secret_store_unavailable';
	case REPOSITORY_ACCESS_FAILED         = 'repository_access_failed';
	case REPOSITORY_IDENTITY_MISMATCH     = 'repository_identity_mismatch';
	case DESTINATION_CONFLICT             = 'destination_conflict';
	case PACKAGE_FOLDER_MISMATCH          = 'package_folder_mismatch';
	case PROVIDER_UNAVAILABLE             = 'provider_unavailable';
	case PROVIDER_TEMPORARILY_UNAVAILABLE = 'provider_temporarily_unavailable';
	case RELEASE_UNAVAILABLE              = 'release_unavailable';
	case RELEASE_REVIEW_CHANGED           = 'release_review_changed';

	case PREVIEW_RATE_LIMITED            = 'preview_rate_limited';
	case PREVIEW_BUDGET_EXHAUSTED        = 'preview_budget_exhausted';
	case UNSUPPORTED_BLUEPRINT_OPERATION = 'unsupported_blueprint_operation';
	case BRANCH_SOURCES_PAUSED           = 'branch_sources_paused';
	case LOCK_UNAVAILABLE                = 'lock_unavailable';
	case CONFLICTING_PLUGIN_ACTIVE       = 'conflicting_plugin_active';
	case SELF_UPDATE_BLOCKED             = 'self_update_blocked';
	case UNSUPPORTED_PACKAGE_LAYOUT      = 'unsupported_package_layout';
	case REPOSITORY_SOURCE_CONFLICT      = 'repository_source_conflict';

	public function message(): string {
		return match ( $this ) {
			self::PREVIEW_RATE_LIMITED => __( 'Not checked: this credential scope was rate limited during this preview. Review again later.', 'ran-booster' ),
			self::PREVIEW_BUDGET_EXHAUSTED => __( 'Not checked: this preview reached its time budget. Review again before applying.', 'ran-booster' ),
			self::UNSUPPORTED_BLUEPRINT_OPERATION => __( 'This migration record is valid, but its source or exact selection is not supported for application yet.', 'ran-booster' ),
			self::BRANCH_SOURCES_PAUSED => __( 'Branch sources are turned off on this site. Enable them in Settings → General or define RAN_BOOSTER_ALLOW_BRANCH_SOURCES, then review again.', 'ran-booster' ),
			self::LOCK_UNAVAILABLE => __( 'Another package operation is using the WordPress updater lock. Wait for it to finish, check Activity for a pending recovery, then retry.', 'ran-booster' ),
			self::CONFLICTING_PLUGIN_ACTIVE => __( 'Another deployment plugin is active or active plugin state could not be verified. Deactivate conflicting deployment plugins before continuing.', 'ran-booster' ),
			self::SELF_UPDATE_BLOCKED => __( 'Booster cannot manage its own plugin files.', 'ran-booster' ),
			self::UNSUPPORTED_PACKAGE_LAYOUT => __( 'Single-file plugins and unsupported package folder layouts cannot be managed by Booster.', 'ran-booster' ),
			self::REPOSITORY_SOURCE_CONFLICT => __( 'Another managed package uses this repository with an incompatible update source.', 'ran-booster' ),
			self::NONE => __( 'Ready to migrate; all checks passed.', 'ran-booster' ),
			self::ALREADY_MANAGED => __( 'Managed by Booster', 'ran-booster' ),
			self::MANAGEMENT_CONFLICT => __( 'Existing Booster management differs, so this package is protected.', 'ran-booster' ),
			self::STALE_MANAGEMENT => __( 'A stale Booster management record exists, so this package is protected.', 'ran-booster' ),
			self::MALFORMED_MANAGEMENT => __( 'Booster could not safely read existing management, so this package is protected.', 'ran-booster' ),
			self::CREDENTIAL_REQUIRED => __( 'Repository access needs a target credential.', 'ran-booster' ),
			self::LOCAL_SECRET_STORE_UNAVAILABLE => __( 'Target credential storage is unavailable. Configure secure storage, then review and apply this row again.', 'ran-booster' ),
			self::REPOSITORY_ACCESS_FAILED => __( 'Booster could not confirm repository access.', 'ran-booster' ),
			self::REPOSITORY_IDENTITY_MISMATCH => __( 'The repository does not match the requested configuration.', 'ran-booster' ),
			self::DESTINATION_CONFLICT => __( 'The destination package conflicts with the requested configuration.', 'ran-booster' ),
			self::PACKAGE_FOLDER_MISMATCH => __( 'The package folder name does not match the requested subdirectory or configuration.', 'ran-booster' ),
			self::PROVIDER_UNAVAILABLE => __( 'This Git provider is not available on the target.', 'ran-booster' ),
			self::PROVIDER_TEMPORARILY_UNAVAILABLE => __( 'The Git provider is temporarily unavailable.', 'ran-booster' ),
			self::RELEASE_UNAVAILABLE => __( 'No eligible published release is available for this package.', 'ran-booster' ),
			self::RELEASE_REVIEW_CHANGED => __( 'The reviewed release changed. Review again before applying.', 'ran-booster' ),
		};
	}
}
