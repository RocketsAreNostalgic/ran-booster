<?php
/**
 * Closed terminal deployment outcome codes and plain-text operator messages.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\StaleDeployment;
use RAN\RepositoryProvider\UnknownProvider;
use Throwable;

/** A closed terminal result; no provider text or arbitrary evidence is stored. */
final readonly class DeploymentOutcome {

	public const CODE_DEPLOYED                          = 'deployed';
	public const CODE_NO_CHANGE                         = 'no_change';
	public const CODE_ALREADY_MANAGED                   = 'already_managed';
	public const CODE_PROVIDER_FAILED                   = 'provider_failed';
	public const CODE_PROVIDER_REQUEST_INVALID          = 'provider_request_invalid';
	public const CODE_PROVIDER_CREDENTIAL_REJECTED      = 'provider_credential_rejected';
	public const CODE_PROVIDER_CREDENTIAL_UNAVAILABLE   = 'provider_credential_unavailable';
	public const CODE_PROVIDER_ACCESS_DENIED            = 'provider_access_denied';
	public const CODE_PROVIDER_REPOSITORY_MISSING       = 'provider_repository_missing';
	public const CODE_PROVIDER_REFERENCE_UNAVAILABLE    = 'provider_reference_unavailable';
	public const CODE_PROVIDER_REPOSITORY_CHANGED       = 'provider_repository_changed';
	public const CODE_PROVIDER_REDIRECTED               = 'provider_redirected';
	public const CODE_PROVIDER_RATE_LIMITED             = 'provider_rate_limited';
	public const CODE_PROVIDER_PLAN_FEATURE_UNAVAILABLE = 'provider_plan_feature_unavailable';
	public const CODE_PROVIDER_SELECTION_CHANGED        = 'provider_selection_changed';
	public const CODE_PROVIDER_UNAVAILABLE              = 'provider_unavailable';
	public const CODE_PROVIDER_UNREGISTERED             = 'provider_unregistered';
	public const CODE_ARCHIVE_COMPRESSED_TOO_LARGE      = 'archive_compressed_too_large';
	public const CODE_ARCHIVE_EXPANDED_TOO_LARGE        = 'archive_expanded_too_large';
	public const CODE_ARCHIVE_LIMIT_INVALID             = 'archive_limit_invalid';
	public const CODE_PREFLIGHT_FAILED                  = 'preflight_failed';
	public const CODE_DOWNGRADE_BLOCKED                 = 'downgrade_blocked';
	public const CODE_LOCK_UNAVAILABLE                  = 'lock_unavailable';
	public const CODE_POLICY_BLOCKED                    = 'policy_blocked';
	public const CODE_REPOSITORY_SOURCE_CONFLICT        = 'repository_source_conflict';
	public const CODE_REPOSITORY_SOURCE_UNAVAILABLE     = 'repository_source_unavailable';
	public const CODE_STALE_EVENT                       = 'stale_event';
	public const CODE_UPGRADER_FAILED                   = 'upgrader_failed';
	public const CODE_ACTIVATION_FAILED                 = 'activation_failed';
	public const CODE_WORKER_STOPPED                    = 'worker_stopped';
	public const CODE_INTERRUPTED                       = 'interrupted';
	public const CODE_RESTORATION_UNCERTAIN             = 'restoration_uncertain';
	public const CODE_MAINTENANCE_REMAINING             = 'maintenance_remaining';
	public const CODE_INSTALLED_VERSION_MISMATCH        = 'installed_version_mismatch';
	public const CODE_ACTIVATION_STATE_CHANGED          = 'activation_state_changed';
	public const CODE_PERSISTENCE_UNCERTAIN             = 'persistence_uncertain';
	public const CODE_PACKAGE_VERSION_MISSING           = 'package_version_missing';
	public const CODE_PACKAGE_VERSION_INVALID           = 'package_version_invalid';
	public const CODE_PACKAGE_HEADER_UNREADABLE         = 'package_header_unreadable';
	public const CODE_PACKAGE_HEADER_MISSING            = 'package_header_missing';
	public const CODE_PACKAGE_COMPATIBILITY_INVALID     = 'package_compatibility_invalid';
	public const CODE_PACKAGE_REQUIRES_NEWER_PHP        = 'package_requires_newer_php';
	public const CODE_PACKAGE_REQUIRES_NEWER_WORDPRESS  = 'package_requires_newer_wordpress';
	public const CODE_PACKAGE_SUBDIRECTORY_MISSING      = 'package_subdirectory_missing';
	public const CODE_PACKAGE_PLUGIN_MISSING            = 'package_plugin_missing';
	public const CODE_PACKAGE_THEME_MISSING             = 'package_theme_missing';
	public const CODE_PACKAGE_MULTIPLE_PLUGINS          = 'package_multiple_plugins';
	public const CODE_PACKAGE_TYPE_MISMATCH             = 'package_type_mismatch';
	public const CODE_PACKAGE_IDENTITY_MISMATCH         = 'package_identity_mismatch';
	public const CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED   = 'package_single_file_unsupported';
	public const CODE_DEPLOYMENT_ZIP_EXTENSION_MISSING  = 'deployment_zip_extension_missing';
	public const CODE_DEPLOYMENT_MULTISITE_UNSUPPORTED  = 'deployment_multisite_unsupported'; // Retained as multisite refusal groundwork (#573).
	public const CODE_DEPLOYMENT_FILE_MODS_DISABLED     = 'deployment_file_mods_disabled';
	public const CODE_DEPLOYMENT_FILESYSTEM_UNSUPPORTED = 'deployment_filesystem_unsupported';
	public const CODE_DEPLOYMENT_DIRECTORY_UNWRITABLE   = 'deployment_directory_unwritable';
	public const CODE_DEPLOYMENT_DISK_SPACE_LOW         = 'deployment_disk_space_low';
	public const CODE_ARCHIVE_TEMPORARY_FILE_FAILED     = 'archive_temporary_file_failed';
	public const CODE_ARCHIVE_INTEGRITY_FAILED          = 'archive_integrity_failed';
	public const CODE_ARCHIVE_DOWNLOAD_FAILED           = 'archive_download_failed';
	public const CODE_ARCHIVE_URL_INVALID               = 'archive_url_invalid';
	public const CODE_ARCHIVE_REVISION_INVALID          = 'archive_revision_invalid';
	public const CODE_ARCHIVE_ZIP_INVALID               = 'archive_zip_invalid';
	public const CODE_ARCHIVE_LAYOUT_INVALID            = 'archive_layout_invalid';
	public const CODE_ARCHIVE_PATH_UNSAFE               = 'archive_path_unsafe';
	public const CODE_ARCHIVE_PATH_COLLISION            = 'archive_path_collision';
	public const CODE_ARCHIVE_ENTRY_INVALID             = 'archive_entry_invalid';
	public const CODE_ARCHIVE_ENTRY_LIMIT               = 'archive_entry_limit';
	public const CODE_ARCHIVE_ENCRYPTED                 = 'archive_encrypted';
	public const CODE_ARCHIVE_ENTRY_UNSUPPORTED         = 'archive_entry_unsupported';
	public const CODE_ARCHIVE_CLEANUP_FAILED            = 'archive_cleanup_failed';
	public const CODE_DEPLOYMENT_SNAPSHOT_CHANGED       = 'deployment_snapshot_changed';
	public const CODE_DEPLOYMENT_DESTINATION_EXISTS     = 'deployment_destination_exists';
	public const CODE_DEPLOYMENT_SELF_UPDATE_BLOCKED    = 'deployment_self_update_blocked';
	public const CODE_DEPLOYMENT_RELEASE_SOURCE_BLOCKED = 'deployment_release_source_blocked';
	public const CODE_DEPLOYMENT_MAINTENANCE_ACTIVE     = 'deployment_maintenance_active';
	public const CODE_SOURCE_PAUSED                     = 'source_paused';

	/** @var array<string, DeploymentState> */
	private const STATES = array(
		self::CODE_DEPLOYED                          => DeploymentState::SUCCEEDED,
		self::CODE_NO_CHANGE                         => DeploymentState::SUCCEEDED,
		self::CODE_ALREADY_MANAGED                   => DeploymentState::SUCCEEDED,
		self::CODE_PROVIDER_FAILED                   => DeploymentState::FAILED,
		self::CODE_PROVIDER_REQUEST_INVALID          => DeploymentState::FAILED,
		self::CODE_PROVIDER_CREDENTIAL_REJECTED      => DeploymentState::FAILED,
		self::CODE_PROVIDER_CREDENTIAL_UNAVAILABLE   => DeploymentState::FAILED,
		self::CODE_PROVIDER_ACCESS_DENIED            => DeploymentState::FAILED,
		self::CODE_PROVIDER_REPOSITORY_MISSING       => DeploymentState::FAILED,
		self::CODE_PROVIDER_REFERENCE_UNAVAILABLE    => DeploymentState::FAILED,
		self::CODE_PROVIDER_REPOSITORY_CHANGED       => DeploymentState::FAILED,
		self::CODE_PROVIDER_REDIRECTED               => DeploymentState::FAILED,
		self::CODE_PROVIDER_RATE_LIMITED             => DeploymentState::FAILED,
		self::CODE_PROVIDER_PLAN_FEATURE_UNAVAILABLE => DeploymentState::FAILED,
		self::CODE_PROVIDER_SELECTION_CHANGED        => DeploymentState::FAILED,
		self::CODE_PROVIDER_UNAVAILABLE              => DeploymentState::FAILED,
		self::CODE_PROVIDER_UNREGISTERED             => DeploymentState::FAILED,
		self::CODE_ARCHIVE_COMPRESSED_TOO_LARGE      => DeploymentState::FAILED,
		self::CODE_ARCHIVE_EXPANDED_TOO_LARGE        => DeploymentState::FAILED,
		self::CODE_ARCHIVE_LIMIT_INVALID             => DeploymentState::FAILED,
		self::CODE_PREFLIGHT_FAILED                  => DeploymentState::FAILED,
		self::CODE_DOWNGRADE_BLOCKED                 => DeploymentState::FAILED,
		self::CODE_LOCK_UNAVAILABLE                  => DeploymentState::FAILED,
		self::CODE_POLICY_BLOCKED                    => DeploymentState::FAILED,
		self::CODE_REPOSITORY_SOURCE_CONFLICT        => DeploymentState::FAILED,
		self::CODE_REPOSITORY_SOURCE_UNAVAILABLE     => DeploymentState::FAILED,
		self::CODE_STALE_EVENT                       => DeploymentState::FAILED,
		self::CODE_UPGRADER_FAILED                   => DeploymentState::FAILED,
		self::CODE_ACTIVATION_FAILED                 => DeploymentState::FAILED,
		self::CODE_WORKER_STOPPED                    => DeploymentState::FAILED,
		self::CODE_INTERRUPTED                       => DeploymentState::NEEDS_ATTENTION,
		self::CODE_RESTORATION_UNCERTAIN             => DeploymentState::NEEDS_ATTENTION,
		self::CODE_MAINTENANCE_REMAINING             => DeploymentState::NEEDS_ATTENTION,
		self::CODE_INSTALLED_VERSION_MISMATCH        => DeploymentState::NEEDS_ATTENTION,
		self::CODE_ACTIVATION_STATE_CHANGED          => DeploymentState::NEEDS_ATTENTION,
		self::CODE_PERSISTENCE_UNCERTAIN             => DeploymentState::NEEDS_ATTENTION,
		self::CODE_PACKAGE_VERSION_MISSING           => DeploymentState::FAILED,
		self::CODE_PACKAGE_VERSION_INVALID           => DeploymentState::FAILED,
		self::CODE_PACKAGE_HEADER_UNREADABLE         => DeploymentState::FAILED,
		self::CODE_PACKAGE_HEADER_MISSING            => DeploymentState::FAILED,
		self::CODE_PACKAGE_COMPATIBILITY_INVALID     => DeploymentState::FAILED,
		self::CODE_PACKAGE_REQUIRES_NEWER_PHP        => DeploymentState::FAILED,
		self::CODE_PACKAGE_REQUIRES_NEWER_WORDPRESS  => DeploymentState::FAILED,
		self::CODE_PACKAGE_SUBDIRECTORY_MISSING      => DeploymentState::FAILED,
		self::CODE_PACKAGE_PLUGIN_MISSING            => DeploymentState::FAILED,
		self::CODE_PACKAGE_THEME_MISSING             => DeploymentState::FAILED,
		self::CODE_PACKAGE_MULTIPLE_PLUGINS          => DeploymentState::FAILED,
		self::CODE_PACKAGE_TYPE_MISMATCH             => DeploymentState::FAILED,
		self::CODE_PACKAGE_IDENTITY_MISMATCH         => DeploymentState::FAILED,
		self::CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED   => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_ZIP_EXTENSION_MISSING  => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_MULTISITE_UNSUPPORTED  => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_FILE_MODS_DISABLED     => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_FILESYSTEM_UNSUPPORTED => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_DIRECTORY_UNWRITABLE   => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_DISK_SPACE_LOW         => DeploymentState::FAILED,
		self::CODE_ARCHIVE_TEMPORARY_FILE_FAILED     => DeploymentState::FAILED,
		self::CODE_ARCHIVE_INTEGRITY_FAILED          => DeploymentState::FAILED,
		self::CODE_ARCHIVE_DOWNLOAD_FAILED           => DeploymentState::FAILED,
		self::CODE_ARCHIVE_URL_INVALID               => DeploymentState::FAILED,
		self::CODE_ARCHIVE_REVISION_INVALID          => DeploymentState::FAILED,
		self::CODE_ARCHIVE_ZIP_INVALID               => DeploymentState::FAILED,
		self::CODE_ARCHIVE_LAYOUT_INVALID            => DeploymentState::FAILED,
		self::CODE_ARCHIVE_PATH_UNSAFE               => DeploymentState::FAILED,
		self::CODE_ARCHIVE_PATH_COLLISION            => DeploymentState::FAILED,
		self::CODE_ARCHIVE_ENTRY_INVALID             => DeploymentState::FAILED,
		self::CODE_ARCHIVE_ENTRY_LIMIT               => DeploymentState::FAILED,
		self::CODE_ARCHIVE_ENCRYPTED                 => DeploymentState::FAILED,
		self::CODE_ARCHIVE_ENTRY_UNSUPPORTED         => DeploymentState::FAILED,
		self::CODE_ARCHIVE_CLEANUP_FAILED            => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_SNAPSHOT_CHANGED       => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_DESTINATION_EXISTS     => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_SELF_UPDATE_BLOCKED    => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_RELEASE_SOURCE_BLOCKED => DeploymentState::FAILED,
		self::CODE_DEPLOYMENT_MAINTENANCE_ACTIVE     => DeploymentState::FAILED,
		self::CODE_SOURCE_PAUSED                     => DeploymentState::FAILED,
	);

	private function __construct( private string $code, private DeploymentState $state, private ?ProviderFailure $provider_failure = null ) {
	}

	public static function is_valid_code( string $code ): bool {
		return isset( self::STATES[ $code ] );
	}

	public static function from_code( string $code ): self {
		$state = self::STATES[ $code ] ?? null;
		if ( null === $state ) {
			throw new InvalidArgumentException( 'The deployment outcome code is not recognised.' );
		}

		return new self( $code, $state );
	}

	/**
	 * Convert a provider's normalized status into a safe durable outcome.
	 *
	 * Provider messages and response bodies remain outside the attempt record.
	 */
	public static function from_provider_failure( Throwable $failure ): self {
		if ( $failure instanceof StaleDeployment ) {
			return self::from_code( self::CODE_STALE_EVENT );
		}
		if ( $failure instanceof UnknownProvider ) {
			return self::from_code( self::CODE_PROVIDER_UNREGISTERED );
		}

		// A provider's reason wins; otherwise the reason Core derives from the legacy integer code.
		$outcome = self::from_code( ProviderFailure::from_throwable( $failure )?->deployment_outcome_code() ?? self::CODE_PROVIDER_FAILED );
		return new self( $outcome->code, $outcome->state, ProviderFailure::carried( $failure ) );
	}

	public function get_provider_failure(): ?ProviderFailure {
		return $this->provider_failure;
	}

	public function get_code(): string {
		return $this->code;
	}

	public function get_state(): DeploymentState {
		return $this->state;
	}

	/**
	 * The state to show for a stored deployment state. A run the source pause itself refused is stored as failed but is not a failure, so it reads as skipped.
	 */
	public static function display_state( string $state, ?string $outcome_code ): string {
		return 'failed' === $state && self::CODE_SOURCE_PAUSED === $outcome_code ? 'skipped' : $state;
	}

	/**
	 * Usable future rate-limit facts for a rate-limited deployment outcome, or null once passed or absent (#853).
	 *
	 * @return array{provider:string,retry_at:int}|null
	 */
	public static function rate_limit_facts( string $code, mixed $encoded_facts, string $provider_label = '', ?int $now = null ): ?array {
		if ( self::CODE_PROVIDER_RATE_LIMITED !== $code ) {
			return null;
		}
		$facts = is_string( $encoded_facts ) && strlen( $encoded_facts ) <= 4096 ? json_decode( $encoded_facts, true ) : null;
		if ( ! is_array( $facts )
			|| 'failed' !== ( $facts['deployment_state'] ?? null )
			|| self::CODE_PROVIDER_RATE_LIMITED !== ( $facts['deployment_outcome'] ?? null ) ) {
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

	/** Closed plain-text operator message for a terminal deployment outcome code. */
	public static function message_for_code( string $code, mixed $encoded_facts = null, string $provider_label = '', ?int $now = null ): string {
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
			'deployed'                          => __( 'WordPress completed and Booster verified the package deployment.', 'ran-booster' ),
			'no_change'                         => __( 'The requested package bytes were already installed.', 'ran-booster' ),
			'already_managed'                   => __( 'Booster already manages the installed package. Its existing package settings were left unchanged.', 'ran-booster' ),
			'provider_failed'                   => sprintf(
				/* translators: %s: the Troubleshooting logging control. */
				__( 'The Git provider could not prepare the deployment, and no exact cause was recorded. Check the repository and credential settings, then retry once. If it repeats, turn on %s and retry to capture the cause.', 'ran-booster' ),
				self::logging_label()
			),
			'provider_request_invalid'          => __( 'The repository or credential configuration is invalid. Review the managed package settings.', 'ran-booster' ),
			'provider_credential_rejected'      => __( 'The Git provider rejected the selected credential. Replace or update it.', 'ran-booster' ),
			'provider_credential_unavailable'   => sprintf(
				/* translators: %s: the Secure credential storage section in Booster Settings. */
				__( 'Booster could not read the saved credential. Check %s, confirm the credential is still saved, then retry.', 'ran-booster' ),
				self::credential_storage_label()
			),
			'provider_access_denied'            => __( 'The Git provider denied access. Check the credential permissions and repository access.', 'ran-booster' ),
			'provider_repository_missing'       => __( 'The Git provider could not find the repository or revision. Check that it exists and that the selected credential can access it.', 'ran-booster' ),
			'provider_reference_unavailable'    => __( 'The requested repository revision is no longer available. Review the configured branch or reference.', 'ran-booster' ),
			'provider_repository_changed'       => __( 'The repository changed identity. Review the package source.', 'ran-booster' ),
			'provider_redirected'               => __( 'The repository or branch lookup was redirected. If the branch was renamed, update the branch in package settings; if the repository was renamed or moved, confirm the current name on the provider, stop managing the package (unlink without deleting), and adopt it again under the new repository name.', 'ran-booster' ),
			'provider_rate_limited'             => __( 'The Git provider rate limit was reached. Wait for its quota to reset or use an authenticated credential.', 'ran-booster' ),
			'provider_plan_feature_unavailable' => __( 'The Git provider plan does not include this feature.', 'ran-booster' ),
			'provider_selection_changed'        => __( 'The GitHub implementation changed after this deployment was requested. Review the current Git provider and submit a new deployment.', 'ran-booster' ),
			'provider_unavailable'              => __( 'The Git provider could not be reached or returned an invalid response. Check outbound HTTPS access, WP_HTTP_BLOCK_EXTERNAL and host firewall rules, confirm the provider is reachable, then retry.', 'ran-booster' ),
			'provider_unregistered'             => __( 'The saved Git provider is not active on this site. Activate the provider add-on and try again.', 'ran-booster' ),
			'archive_compressed_too_large'      => sprintf(
				/* translators: %s: the Download limits control in Booster Settings. */
				__( 'The repository ZIP exceeds this site\'s configured archive download limit. Reduce the repository size or review %s; configuration overrides may lock the value.', 'ran-booster' ),
				self::download_limits_label()
			),
			'archive_expanded_too_large'        => sprintf(
				/* translators: %s: the Download limits control in Booster Settings. */
				__( 'The repository ZIP expands beyond this site\'s configured archive safety limit. Reduce the repository contents or review %s; stricter extraction safeguards still apply.', 'ran-booster' ),
				self::download_limits_label()
			),
			'archive_limit_invalid'             => __( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES is invalid. Set the configured constant to an integer between 1 MiB and 536,870,911 bytes (just under 512 MiB).', 'ran-booster' ),
			'preflight_failed'                  => sprintf(
				/* translators: %s: the Troubleshooting logging control. */
				__( 'Booster stopped the package before changing files, and no exact failed check was recorded. Check the package and settings, then retry once. If it repeats, turn on %s and retry to capture the cause.', 'ran-booster' ),
				self::logging_label()
			),
			'downgrade_blocked'                 => __( 'Booster blocked an older branch package before changing files. Restore a full-site backup or use a publisher-provided down-migration for intentional recovery.', 'ran-booster' ),
			'lock_unavailable'                  => __( 'Another deployment is using the WordPress package lock. Wait for it to finish, check Activity for a pending recovery, then retry.', 'ran-booster' ),
			'policy_blocked'                    => __( 'A package update policy blocked this deployment. Review the package Updates settings and WordPress file modification configuration, then retry.', 'ran-booster' ),
			'target_is_working_copy'            => self::working_copy_message(),
			'repository_source_conflict'        => __( 'This repository conflicts with another managed package source. Review the repository package settings before retrying.', 'ran-booster' ),
			'repository_source_unavailable'     => __( 'Booster could not safely read the repository source relationship. Check package storage and retry.', 'ran-booster' ),
			'stale_event'                       => __( 'The requested repository reference is no longer current. Refresh the package source or start a new deployment from the current reference.', 'ran-booster' ),
			'upgrader_failed'                   => __( 'WordPress could not complete the package update; the earlier package should remain intact. Check Activity and WordPress update health, then retry.', 'ran-booster' ),
			'activation_failed'                 => __( 'WordPress reported a plugin deployment failure. Check the plugin\'s current activation state and its error log, then retry.', 'ran-booster' ),
			'worker_stopped'                    => __( 'The deployment stopped before WordPress changed the package. Check Activity for a pending recovery, then retry.', 'ran-booster' ),
			'interrupted'                       => __( 'The deployment may have changed package files before it stopped. Inspect the package and Activity recovery evidence before allowing another deployment.', 'ran-booster' ),
			'restoration_uncertain'             => __( 'Booster could not verify the final package state after the deployment. Inspect the package and Activity recovery evidence before allowing another deployment.', 'ran-booster' ),
			'maintenance_remaining'             => __( 'WordPress left maintenance mode active after the deployment. Inspect the package and maintenance state before trying again.', 'ran-booster' ),
			'installed_version_mismatch'        => __( 'WordPress completed the deployment, but the installed package version does not match the verified archive. Inspect the installed package header and Activity before retrying.', 'ran-booster' ),
			'activation_state_changed'          => __( 'WordPress completed the deployment, but the package activation state changed. Check its current activation state before retrying.', 'ran-booster' ),
			'persistence_uncertain'             => __( 'The package changed, but Booster could not verify its management record. Review the deployment activity and any existing package settings before retrying.', 'ran-booster' ),
			'package_version_missing'           => __( 'The package header has no Version value. Add a value such as Version: 0.1.0 to the main plugin header or theme style.css, rebuild the archive, and retry.', 'ran-booster' ),
			'package_version_invalid'           => __( 'The package Version value is invalid. Set a valid value such as Version: 0.1.0 in the main plugin header or theme style.css, rebuild the archive, and retry.', 'ran-booster' ),
			'package_header_unreadable'         => __( 'Booster could not safely read the package header. Check that the main plugin header or theme style.css is readable text, rebuild the archive, and retry.', 'ran-booster' ),
			'package_header_missing'            => __( 'The expected package header was not found. Add the main plugin header or theme style.css, rebuild the archive, and retry.', 'ran-booster' ),
			'package_compatibility_invalid'     => __( 'The package compatibility header is invalid. Correct its Requires PHP or Requires at least value, rebuild the archive, and retry.', 'ran-booster' ),
			'package_requires_newer_php'        => self::compatibility_outcome_message( $code, $facts ),
			'package_requires_newer_wordpress'  => self::compatibility_outcome_message( $code, $facts ),
			'package_subdirectory_missing'      => __( 'The configured package subdirectory is missing from the archive. Correct the package source or subdirectory setting, rebuild the archive, and retry.', 'ran-booster' ),
			'package_plugin_missing'            => __( 'No plugin package was found in the archive. Include the intended main plugin file, rebuild the archive, and retry.', 'ran-booster' ),
			'package_theme_missing'             => __( 'No theme package was found in the archive. Include the intended theme style.css, rebuild the archive, and retry.', 'ran-booster' ),
			'package_multiple_plugins'          => __( 'The selected package directory contains more than one main plugin header. Leave exactly one main plugin header in that directory, rebuild the archive, and retry.', 'ran-booster' ),
			'package_type_mismatch'             => __( 'The archive holds the other package type: a theme instead of a plugin, or a plugin instead of a theme. Check the repository, branch and subdirectory settings, then retry.', 'ran-booster' ),
			'package_identity_mismatch'         => __( 'The archive package does not match the managed package identity. Check the selected repository and package settings, then retry.', 'ran-booster' ),
			'package_single_file_unsupported'   => __( 'The installed plugin is a root-level single file, which Booster cannot update safely. Install or manage a directory-based plugin package instead.', 'ran-booster' ),
			'deployment_zip_extension_missing'  => __( 'Booster cannot inspect deployment archives because the PHP ZIP extension is unavailable. Enable the ZIP extension on this site, then retry.', 'ran-booster' ),
			'deployment_multisite_unsupported'  => __( 'Archive deployment is supported only on a single-site WordPress installation. Use a supported single-site installation for this deployment.', 'ran-booster' ),
			'deployment_file_mods_disabled'     => __( 'WordPress file modifications are disabled. Allow WordPress file modifications in the site configuration, then retry.', 'ran-booster' ),
			'deployment_filesystem_unsupported' => __( 'Booster requires the direct WordPress filesystem method. Configure the direct filesystem method, then retry.', 'ran-booster' ),
			'deployment_directory_unwritable'   => __( 'WordPress cannot write to a deployment temporary, upgrade, or destination directory. Correct the directory ownership or permissions, then retry.', 'ran-booster' ),
			'deployment_disk_space_low'         => __( 'The site does not have enough disk space for the deployment. Free sufficient space safely, then retry.', 'ran-booster' ),
			'archive_temporary_file_failed'     => __( 'WordPress could not create a temporary archive file. Check the server temporary directory and available disk space, then retry.', 'ran-booster' ),
			'archive_integrity_failed'          => __( 'The package archive could not be verified. Check its contents, the download and local temporary-file storage, then retry.', 'ran-booster' ),
			'archive_download_failed'           => __( 'Booster could not download the package archive. Check the repository source, local temporary-file storage permissions, available disk space, and server network access, then retry.', 'ran-booster' ),
			'archive_url_invalid'               => __( 'The package archive URL is invalid. Correct the release source or repository configuration, then retry.', 'ran-booster' ),
			'archive_revision_invalid'          => __( 'The requested archive revision is invalid. Choose an available repository revision, then retry.', 'ran-booster' ),
			'archive_zip_invalid'               => __( 'The downloaded package is not a valid ZIP archive. Publish a valid ZIP archive, then retry.', 'ran-booster' ),
			'archive_layout_invalid'            => __( 'The package archive layout is not supported. Publish a package with the expected plugin or theme layout, then retry.', 'ran-booster' ),
			'archive_path_unsafe'               => __( 'The package archive contains an unsafe path, such as ../, an absolute path, or a symlink. Rebuild the archive without unsafe paths, then retry.', 'ran-booster' ),
			'archive_path_collision'            => __( 'The package archive contains conflicting paths. Rebuild the archive with unique paths, then retry.', 'ran-booster' ),
			'archive_entry_invalid'             => __( 'The package archive contains invalid ZIP entry metadata. Rebuild the ZIP with valid file and directory entries, then retry.', 'ran-booster' ),
			'archive_entry_limit'               => __( 'The package archive contains too many entries. Reduce the archive contents, rebuild it, and retry.', 'ran-booster' ),
			'archive_encrypted'                 => __( 'The package archive is encrypted and cannot be installed. Publish an unencrypted ZIP archive, then retry.', 'ran-booster' ),
			'archive_entry_unsupported'         => __( 'The package archive contains a link or device entry. Rebuild the archive with only regular files and directories, then retry.', 'ran-booster' ),
			'archive_cleanup_failed'            => __( 'Booster could not safely clean up a temporary archive or Git provider authentication. Check server temporary-file access and the Git provider integration, then retry.', 'ran-booster' ),
			'deployment_snapshot_changed'       => __( 'The package changed while Booster prepared the deployment. Review the current package source, then start a new deployment.', 'ran-booster' ),
			'deployment_destination_exists'     => __( 'The package destination already exists and cannot be replaced safely. Link the installed plugin or theme in Booster if it is correct; otherwise inspect it and Activity before retrying.', 'ran-booster' ),
			'deployment_self_update_blocked'    => __( 'Booster cannot update itself during this deployment. Update Booster separately before retrying the managed package.', 'ran-booster' ),
			'deployment_release_source_blocked' => __( 'Branch deployment is unavailable for this release-managed package. Use Published releases or WordPress Updates for the release source, or explicitly switch the package source back to Branch.', 'ran-booster' ),
			'source_paused'                     => __( 'Updates are paused by a site setting.', 'ran-booster' ),
			'deployment_maintenance_active'     => __( 'A maintenance file is present. Check whether an update is still running and inspect the maintenance state and Activity before retrying.', 'ran-booster' ),
			default                             => sprintf(
				/* translators: %s: the Troubleshooting logging control. */
				__( 'Booster recorded an unavailable deployment outcome. Verify the package state before retrying. If it repeats, turn on %s and retry to capture the cause.', 'ran-booster' ),
				self::logging_label()
			),
		};
	}

	/** @internal Shared Settings label referenced by outcome copy and Admin HTML links. */
	public static function credential_storage_label(): string {
		return __( 'Secure credential storage in Settings', 'ran-booster' );
	}

	/** @internal Shared Settings label referenced by outcome copy and Admin HTML links. */
	public static function download_limits_label(): string {
		return __( 'Download limits in Booster Settings', 'ran-booster' );
	}

	/** @internal Shared Troubleshooting label referenced by outcome copy and Admin HTML links. */
	public static function logging_label(): string {
		return __( 'Troubleshooting logging', 'ran-booster' );
	}

	private static function working_copy_message(): string {
		return __( 'This package is a version-controlled working copy, so the update was blocked; update it through its version-control workflow.', 'ran-booster' );
	}

	/**
	 * Parse bounded required and site PHP/WordPress version tokens from explicit values or header detail text.
	 *
	 * @internal Shared by DeploymentOutcome, DeploymentOutcomeMessage, PackageStatusProjection, and ReleaseDiagnosticPresenter.
	 * @return array{requires_php: string, requires_wordpress: string, site_php: string, site_wordpress: string}
	 */
	public static function compatibility_versions(
		mixed $requires_php = null,
		mixed $requires_wordpress = null,
		string $detail = '',
		mixed $site_php = null,
		mixed $site_wordpress = null
	): array {
		$parsed_php = self::validated_version( $requires_php );
		$parsed_wp  = self::validated_version( $requires_wordpress );
		if ( '' !== $detail ) {
			$pattern = self::version_pattern();
			if ( '' === $parsed_php && 1 === preg_match( '/(?:^|[,;\n])\s*Requires\s+PHP\s*:\s*(' . $pattern . ')(?=\s*(?:$|[,;\n]))/i', $detail, $match ) ) {
				$parsed_php = self::validated_version( $match[1] );
			}
			if ( '' === $parsed_wp && 1 === preg_match( '/(?:^|[,;\n])\s*Requires\s+at\s+least\s*:\s*(' . $pattern . ')(?=\s*(?:$|[,;\n]))/i', $detail, $match ) ) {
				$parsed_wp = self::validated_version( $match[1] );
			}
		}

		$resolved_site_php = self::validated_version( $site_php );
		if ( '' === $resolved_site_php && 1 === preg_match( '/\A([0-9]+(?:\.[0-9]+){1,3}(?:-(?:alpha|beta|rc|dev)[0-9.]*)?)/i', trim( PHP_VERSION ), $match ) ) {
			$resolved_site_php = $match[1];
		}

		$resolved_site_wp = self::validated_version( $site_wordpress );
		if ( '' === $resolved_site_wp ) {
			$raw_wp           = $GLOBALS['wp_version'] ?? ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : null );
			$resolved_site_wp = self::validated_version( $raw_wp );
		}

		return array(
			'requires_php'       => $parsed_php,
			'requires_wordpress' => $parsed_wp,
			'site_php'           => $resolved_site_php,
			'site_wordpress'     => $resolved_site_wp,
		);
	}

	/**
	 * Format a required-vs-site compatibility sentence, or null when no required version is available.
	 *
	 * @internal Shared across release readiness, diagnostic notices, and Activity details.
	 * @param 'release_zip'|'package'                                                                        $subject
	 * @param array{requires_php: string, requires_wordpress: string, site_php: string, site_wordpress: string} $versions
	 */
	public static function compatibility_requirement_sentence(
		string $subject,
		bool $php_unmet,
		bool $wp_unmet,
		array $versions
	): ?string {
		$req_php  = $versions['requires_php'];
		$req_wp   = $versions['requires_wordpress'];
		$site_php = $versions['site_php'];
		$site_wp  = $versions['site_wordpress'];

		if ( ! $php_unmet && ! $wp_unmet ) {
			$php_unmet = '' !== $req_php;
			$wp_unmet  = '' !== $req_wp;
		}
		$is_release = 'release_zip' === $subject;

		if ( $php_unmet && $wp_unmet ) {
			return self::both_unmet_compatibility_sentence( $is_release, $req_wp, $req_php, $site_wp, $site_php );
		}

		if ( $php_unmet && '' !== $req_php ) {
			return match ( true ) {
				'' !== $site_php && $is_release => sprintf(
					/* translators: 1: required PHP version, 2: current site PHP version. */
					__( 'The release ZIP requires PHP %1$s (this site runs PHP %2$s).', 'ran-booster' ),
					$req_php,
					$site_php
				),
				'' !== $site_php => sprintf(
					/* translators: 1: required PHP version, 2: current site PHP version. */
					__( 'The package requires PHP %1$s (this site runs PHP %2$s).', 'ran-booster' ),
					$req_php,
					$site_php
				),
				$is_release => sprintf(
					/* translators: %s: required PHP version. */
					__( 'The release ZIP requires PHP %s.', 'ran-booster' ),
					$req_php
				),
				default => sprintf(
					/* translators: %s: required PHP version. */
					__( 'The package requires PHP %s.', 'ran-booster' ),
					$req_php
				),
			};
		}

		if ( $wp_unmet && '' !== $req_wp ) {
			return match ( true ) {
				'' !== $site_wp && $is_release => sprintf(
					/* translators: 1: required WordPress version, 2: current site WordPress version. */
					__( 'The release ZIP requires WordPress %1$s (this site runs WordPress %2$s).', 'ran-booster' ),
					$req_wp,
					$site_wp
				),
				'' !== $site_wp => sprintf(
					/* translators: 1: required WordPress version, 2: current site WordPress version. */
					__( 'The package requires WordPress %1$s (this site runs WordPress %2$s).', 'ran-booster' ),
					$req_wp,
					$site_wp
				),
				$is_release => sprintf(
					/* translators: %s: required WordPress version. */
					__( 'The release ZIP requires WordPress %s.', 'ran-booster' ),
					$req_wp
				),
				default => sprintf(
					/* translators: %s: required WordPress version. */
					__( 'The package requires WordPress %s.', 'ran-booster' ),
					$req_wp
				),
			};
		}

		return null;
	}

	private static function both_unmet_compatibility_sentence(
		bool $is_release,
		string $req_wp,
		string $req_php,
		string $site_wp,
		string $site_php
	): ?string {
		if ( '' !== $req_wp && '' !== $req_php ) {
			return match ( true ) {
				'' !== $site_wp && '' !== $site_php && $is_release => sprintf(
					/* translators: 1: required WordPress version, 2: required PHP version, 3: current site WordPress version, 4: current site PHP version. */
					__( 'The release ZIP requires WordPress %1$s and PHP %2$s (this site runs WordPress %3$s and PHP %4$s).', 'ran-booster' ),
					$req_wp,
					$req_php,
					$site_wp,
					$site_php
				),
				'' !== $site_wp && '' !== $site_php => sprintf(
					/* translators: 1: required WordPress version, 2: required PHP version, 3: current site WordPress version, 4: current site PHP version. */
					__( 'The package requires WordPress %1$s and PHP %2$s (this site runs WordPress %3$s and PHP %4$s).', 'ran-booster' ),
					$req_wp,
					$req_php,
					$site_wp,
					$site_php
				),
				'' !== $site_wp && $is_release => sprintf(
					/* translators: 1: required WordPress version, 2: required PHP version, 3: current site WordPress version. */
					__( 'The release ZIP requires WordPress %1$s and PHP %2$s (this site runs WordPress %3$s).', 'ran-booster' ),
					$req_wp,
					$req_php,
					$site_wp
				),
				'' !== $site_wp => sprintf(
					/* translators: 1: required WordPress version, 2: required PHP version, 3: current site WordPress version. */
					__( 'The package requires WordPress %1$s and PHP %2$s (this site runs WordPress %3$s).', 'ran-booster' ),
					$req_wp,
					$req_php,
					$site_wp
				),
				'' !== $site_php && $is_release => sprintf(
					/* translators: 1: required WordPress version, 2: required PHP version, 3: current site PHP version. */
					__( 'The release ZIP requires WordPress %1$s and PHP %2$s (this site runs PHP %3$s).', 'ran-booster' ),
					$req_wp,
					$req_php,
					$site_php
				),
				'' !== $site_php => sprintf(
					/* translators: 1: required WordPress version, 2: required PHP version, 3: current site PHP version. */
					__( 'The package requires WordPress %1$s and PHP %2$s (this site runs PHP %3$s).', 'ran-booster' ),
					$req_wp,
					$req_php,
					$site_php
				),
				$is_release => sprintf(
					/* translators: 1: required WordPress version, 2: required PHP version. */
					__( 'The release ZIP requires WordPress %1$s and PHP %2$s.', 'ran-booster' ),
					$req_wp,
					$req_php
				),
				default => sprintf(
					/* translators: 1: required WordPress version, 2: required PHP version. */
					__( 'The package requires WordPress %1$s and PHP %2$s.', 'ran-booster' ),
					$req_wp,
					$req_php
				),
			};
		}

		if ( '' !== $req_wp ) {
			return match ( true ) {
				'' !== $site_wp && $is_release => sprintf(
					/* translators: 1: required WordPress version, 2: current site WordPress version. */
					__( 'The release ZIP requires WordPress %1$s (this site runs WordPress %2$s) and a different PHP version.', 'ran-booster' ),
					$req_wp,
					$site_wp
				),
				'' !== $site_wp => sprintf(
					/* translators: 1: required WordPress version, 2: current site WordPress version. */
					__( 'The package requires WordPress %1$s (this site runs WordPress %2$s) and a different PHP version.', 'ran-booster' ),
					$req_wp,
					$site_wp
				),
				$is_release => sprintf(
					/* translators: %s: required WordPress version. */
					__( 'The release ZIP requires WordPress %s and a different PHP version.', 'ran-booster' ),
					$req_wp
				),
				default => sprintf(
					/* translators: %s: required WordPress version. */
					__( 'The package requires WordPress %s and a different PHP version.', 'ran-booster' ),
					$req_wp
				),
			};
		}

		if ( '' !== $req_php ) {
			return match ( true ) {
				'' !== $site_php && $is_release => sprintf(
					/* translators: 1: required PHP version, 2: current site PHP version. */
					__( 'The release ZIP requires a different WordPress version and PHP %1$s (this site runs PHP %2$s).', 'ran-booster' ),
					$req_php,
					$site_php
				),
				'' !== $site_php => sprintf(
					/* translators: 1: required PHP version, 2: current site PHP version. */
					__( 'The package requires a different WordPress version and PHP %1$s (this site runs PHP %2$s).', 'ran-booster' ),
					$req_php,
					$site_php
				),
				$is_release => sprintf(
					/* translators: %s: required PHP version. */
					__( 'The release ZIP requires a different WordPress version and PHP %s.', 'ran-booster' ),
					$req_php
				),
				default => sprintf(
					/* translators: %s: required PHP version. */
					__( 'The package requires a different WordPress version and PHP %s.', 'ran-booster' ),
					$req_php
				),
			};
		}

		return null;
	}

	private static function compatibility_outcome_message( string $code, mixed $facts ): string {
		$is_php    = self::CODE_PACKAGE_REQUIRES_NEWER_PHP === $code;
		$fact_list = is_array( $facts ) ? $facts : null;
		$matching  = null !== $fact_list
			&& ( ! isset( $fact_list['deployment_state'] ) || 'failed' === $fact_list['deployment_state'] )
			&& ( ! isset( $fact_list['deployment_outcome'] ) || $code === $fact_list['deployment_outcome'] );
		if ( $matching ) {
			$versions = self::compatibility_versions(
				$fact_list['requires_php'] ?? null,
				$fact_list['requires_wordpress'] ?? null,
				is_string( $fact_list['branch_detail'] ?? null ) ? $fact_list['branch_detail'] : '',
				$fact_list['site_php'] ?? null,
				$fact_list['site_wordpress'] ?? null
			);
			$both     = '' !== $versions['requires_php'] && '' !== $versions['requires_wordpress'];
			$lead     = self::compatibility_requirement_sentence(
				'package',
				$is_php || $both,
				! $is_php || $both,
				$versions
			);
			if ( null !== $lead ) {
				$remedy = match ( true ) {
					$both   => __( 'Update WordPress and the site PHP version or use a compatible package, then retry.', 'ran-booster' ),
					$is_php => __( 'Update the site PHP version or use a compatible package, then retry.', 'ran-booster' ),
					default => __( 'Update WordPress or use a compatible package, then retry.', 'ran-booster' ),
				};

				return $lead . ' ' . $remedy;
			}
		}

		return $is_php
			? __( 'The package requires a newer PHP version than this site uses. Update the site PHP version or use a compatible package, then retry.', 'ran-booster' )
			: __( 'The package requires a newer WordPress version than this site uses. Update WordPress or use a compatible package, then retry.', 'ran-booster' );
	}

	private static function validated_version( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$trimmed = trim( $value );
		if ( '' === $trimmed || strlen( $trimmed ) > 32 ) {
			return '';
		}

		return 1 === preg_match( '/\A' . self::version_pattern() . '\z/D', $trimmed )
			? $trimmed
			: '';
	}

	private static function version_pattern(): string {
		return '[0-9]+(?:\.[0-9]+){0,3}(?:[-._][A-Za-z0-9.-]+)?';
	}
}
