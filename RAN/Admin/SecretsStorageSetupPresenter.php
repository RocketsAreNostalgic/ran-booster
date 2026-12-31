<?php
/**
 * Privileged Settings -> Secure credential storage presenter.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Deployment\PackageMutationGuard;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Troubleshooting\InstallationFacts;

/**
 * Builds the privileged Settings payload without exposing private paths, UIDs, or
 * open_basedir values to redirects, logs, notices, SupportReport, or unprivileged screens.
 *
 * @phpstan-import-type DiagnosticDetails from SecretsStorageProvisioningResult
 */
final readonly class SecretsStorageSetupPresenter {

	/**
	 * @param array<string, mixed>|null $recovery Recovery state fields, normalized for display.
	 * @param array{
	 *     php_uid?: int|null,
	 *     php_user?: string|null,
	 *     document_root?: string|null,
	 *     open_basedir?: string|null
	 * }|null $environment_override Optional deterministic runtime snapshot for tests; defaults to live PHP/server values.
	 * @return array{
	 *     status: string,
	 *     reason_code: string,
	 *     message: string,
	 *     candidate_path: string|null,
	 *     candidate_directory: string|null,
	 *     path_source: string|null,
	 *     discarded_candidates: list<array{directory:string,code:string,reason:string,component:string|null}>,
	 *     diagnostic_details: array{
	 *         cause_code: string,
	 *         cause_summary: string,
	 *         rule_code: string|null,
	 *         component: string|null,
	 *         ownership_summary: string|null,
	 *         open_basedir: string|null
	 *     }|null,
	 *     environment_context: array{
	 *         php_process_identity: string,
	 *         detected_webroot: string|null,
	 *         webroot_source: 'document_root'|'abspath'|'unavailable',
	 *         open_basedir: string|null
	 *     }|null,
	 *     can_provision: bool,
	 *     site_origin_mismatch: bool,
	 *     can_confirm_site_origin: bool,
	 *     file_mods_disabled: bool,
	 *     file_mods_disabled_cause: string|null,
	 *     action_url: string,
	 *     recovery: array{
	 *         state: string,
	 *         message: string,
	 *         candidate_path: string|null,
	 *         candidate_directory: string|null,
	 *         token: string|null,
	 *         can_adopt: bool,
	 *         can_reset: bool,
	 *         reset_confirmation: string|null,
	 *         config_alternatives: array{define: string, wp_cli: string}|null
	 *     }|null,
	 *     manual_preflight: string|null,
	 *     directory_commands: list<string>,
	 *     config_alternatives: array{define: string, wp_cli: string}|null
	 * }
	 */
	public function build(
		SecretsStorageProvisioningResult $result,
		string $action_url,
		string $wordpress_root = '',
		bool $include_sensitive_details = true,
		?array $recovery = null,
		?array $environment_override = null
	): array {

		$file_mods_disabled       = PackageMutationGuard::file_mods_disabled();
		$file_mods_disabled_cause = $file_mods_disabled
			? self::file_mods_disabled_cause_sentence( $include_sensitive_details )
			: null;
		$candidate                = $include_sensitive_details ? $result->candidate_path() : null;
		$directory_commands       = array();
		$config_alternatives      = null;
		$manual_preflight         = null;
		if ( null !== $candidate
			&& ! $result->has_configured_path()
			&& ! $result->requires_next_request_verification()
		) {
			$directory = dirname( $candidate );
			$parent    = dirname( $directory );

			$manual_preflight    = __( 'Before running these commands, verify every existing path component is a real directory owned by the WordPress account and is not a symbolic link.', 'ran-booster' );
			$directory_commands  = array(
				'test ! -L ' . escapeshellarg( $parent )
					. ' && test ! -L ' . escapeshellarg( $directory )
					. ' && install -d -m 700 -- ' . escapeshellarg( $parent ) . ' ' . escapeshellarg( $directory ),
			);
			$config_alternatives = $this->config_alternatives_for_directory( $directory, $wordpress_root );
		}

		$recovery_payload = null;

		if ( $include_sensitive_details && null !== $recovery ) {
			$recovery_candidate = is_string( $recovery['candidate_path'] ?? null )
				? $recovery['candidate_path']
				: null;
			$recovery_directory = null === $recovery_candidate ? null : dirname( $recovery_candidate );
			$recovery_token     = is_string( $recovery['token'] ?? null )
				? $recovery['token']
				: null;
			$recovery_state     = is_string( $recovery['state'] ?? null )
				? $recovery['state']
				: 'blocked';
			$can_offer_reset    = SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC === $result->path_source();
			if ( 'reset_available' === $recovery_state && ! $can_offer_reset ) {
				$recovery_state = 'blocked';
			}
			$reset_confirmation = $can_offer_reset && is_string( $recovery['confirmation'] ?? null )
				? $recovery['confirmation']
				: null;
			$recovery_payload   = array(
				'state'               => $recovery_state,
				'message'             => is_string( $recovery['message'] ?? null ) ? $recovery['message'] : '',
				'candidate_path'      => $recovery_candidate,
				'candidate_directory' => $recovery_directory,
				'token'               => $recovery_token,
				'can_adopt'           => ! $file_mods_disabled
					&& 'available' === $recovery_state
					&& null !== $recovery_candidate
					&& null !== $recovery_token,
				'can_reset'           => ! $file_mods_disabled
					&& $can_offer_reset
					&& 'reset_available' === $recovery_state
					&& null !== $reset_confirmation,
				'reset_confirmation'  => $reset_confirmation,
				'config_alternatives' => null === $recovery_directory
					? null
					: $this->config_alternatives_for_directory( $recovery_directory, $wordpress_root ),
			);
		}

		$discarded_candidates = $include_sensitive_details
			? $this->localized_discarded_candidates( $result->discarded_candidates() )
			: array();
		$diagnostic_details   = $include_sensitive_details
			? $this->localized_diagnostic_details( $result->diagnostic_details() )
			: null;
		$environment_context  = $include_sensitive_details
			? $this->privileged_environment_context( $wordpress_root, $environment_override )
			: null;

		return array(
			'status'                   => $result->status(),
			'reason_code'              => $result->code(),
			'message'                  => $result->message(),
			'candidate_path'           => $candidate,
			'candidate_directory'      => null === $candidate ? null : dirname( $candidate ),

			'path_source'              => $include_sensitive_details ? $result->path_source() : null,
			'discarded_candidates'     => $discarded_candidates,
			'diagnostic_details'       => $diagnostic_details,
			'environment_context'      => $environment_context,

			'can_provision'            => ! $file_mods_disabled && $include_sensitive_details && $result->can_provision_automatically(),
			'site_origin_mismatch'     => $result->site_origin_mismatch(),
			'can_confirm_site_origin'  => ! $file_mods_disabled && $include_sensitive_details && $result->site_origin_mismatch(),
			'file_mods_disabled'       => $file_mods_disabled,
			'file_mods_disabled_cause' => $file_mods_disabled_cause,

			'action_url'               => $action_url,
			'recovery'                 => $recovery_payload,
			'manual_preflight'         => $manual_preflight,
			'directory_commands'       => $directory_commands,
			'config_alternatives'      => $config_alternatives,
		);
	}

	/**
	 * Display label for a storage provisioning status code.
	 */
	public static function status_label( string $status ): string {
		return match ( $status ) {
			'path_configured'         => __( 'Path configured', 'ran-booster' ),
			'storage_healthy'         => __( 'Healthy', 'ran-booster' ),
			'storage_needs_attention' => __( 'Storage needs attention', 'ran-booster' ),
			'setup_available'         => __( 'Setup available', 'ran-booster' ),
			'manual_required'         => __( 'Needs attention', 'ran-booster' ),
			'unsupported'             => __( 'Unavailable', 'ran-booster' ),
			'pending_verification'    => __( 'Verification pending', 'ran-booster' ),
			default                   => __( 'Status unknown', 'ran-booster' ),
		};
	}

	/**
	 * StatusBadge intent for a storage provisioning status code.
	 */
	public static function status_intent( string $status ): string {
		return match ( $status ) {
			'storage_healthy'                            => 'stable',
			'storage_needs_attention', 'manual_required' => 'medium',
			'unsupported'                                => 'high',
			'pending_verification'                       => 'informational',
			default                                      => 'none',
		};
	}

	/**
	 * Shared plain-English copy for the site-address mismatch warning across Overview, Settings, and Site Health.
	 *
	 * @return array{title: string, body: string}
	 */
	public static function site_origin_warning_copy(): array {
		return array(
			'title' => __( 'This credential storage is recorded for another site address', 'ran-booster' ),
			'body'  => __( 'If another site uses the same storage folder, give this site its own before you change credentials or delete Booster. If this site already has its own folder, or its address changed, confirm that the storage belongs to this site.', 'ran-booster' ),
		);
	}

	/**
	 * Concise constant-vs-filter explanation shown alongside disabled file-modification notices.
	 *
	 * @internal Shared across Settings and provider credential screens; redacts plugin/mu-plugin names unless privileged.
	 */
	public static function file_mods_disabled_cause_sentence( bool $include_sensitive_details ): string {
		list( $source, $attributions ) = InstallationFacts::file_mod_restriction_cause();
		if ( 'constant' === $source ) {
			return __( 'Cause: the DISALLOW_FILE_MODS constant is enabled in wp-config.php.', 'ran-booster' );
		}
		if ( ! $include_sensitive_details || array() === $attributions ) {
			return __( 'Cause: a file_mod_allowed filter callback is disabling file modifications.', 'ran-booster' );
		}
		$labels = array_map(
			static fn ( array $entry ): string => 'mu_plugin' === $entry[0]
				/* translators: %s: must-use plugin filename basename. */
				? sprintf( __( 'must-use plugin %s', 'ran-booster' ), $entry[1] )
				/* translators: %s: plugin directory slug or filename basename. */
				: sprintf( __( 'plugin %s', 'ran-booster' ), $entry[1] ),
			$attributions
		);

		return sprintf(
			/* translators: %s: attributed plugin or must-use plugin label(s). */
			__( 'Cause: a file_mod_allowed filter (registered by %s).', 'ran-booster' ),
			implode( function_exists( 'wp_get_list_item_separator' ) ? wp_get_list_item_separator() : ', ', $labels )
		);
	}

	/** @return array{define: string, wp_cli: string} */
	private function config_alternatives_for_directory( string $directory, string $wordpress_root ): array {
		$quoted   = escapeshellarg( $directory );
		$php_path = str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $directory );
		$root     = realpath( $wordpress_root );

		return array(
			'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . $php_path . "' );",
			'wp_cli' => false === $root
				? ''
				: 'wp --path=' . escapeshellarg( $root )
					. ' config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR ' . $quoted . ' --type=constant',
		);
	}

	/**
	 * Build privileged PHP identity, detected webroot, and open_basedir boundaries for Settings only.
	 *
	 * @param array{
	 *     php_uid?: int|null,
	 *     php_user?: string|null,
	 *     document_root?: string|null,
	 *     open_basedir?: string|null
	 * }|null $override
	 * @return array{
	 *     php_process_identity: string,
	 *     detected_webroot: string|null,
	 *     webroot_source: 'document_root'|'abspath'|'unavailable',
	 *     open_basedir: string|null
	 * }
	 */
	private function privileged_environment_context( string $wordpress_root, ?array $override = null ): array {
		if ( null !== $override && array_key_exists( 'php_uid', $override ) ) {
			$php_uid  = $override['php_uid'];
			$php_user = array_key_exists( 'php_user', $override ) ? $override['php_user'] : null;
		} elseif ( function_exists( 'posix_geteuid' ) ) {
			$php_uid  = posix_geteuid();
			$php_user = null;
			if ( function_exists( 'posix_getpwuid' ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort local passwd lookup falls back cleanly to numeric UID.
				$entry = @posix_getpwuid( $php_uid );
				if ( is_array( $entry ) && '' !== trim( $entry['name'] ) ) {
					$php_user = trim( $entry['name'] );
				}
			}
		} else {
			$php_uid  = null;
			$php_user = null;
		}

		if ( is_int( $php_uid ) ) {
			$php_process_identity = is_string( $php_user ) && '' !== trim( $php_user )
				? sprintf(
					/* translators: 1: PHP process username, 2: numeric POSIX UID. */
					__( '%1$s (UID %2$d)', 'ran-booster' ),
					trim( $php_user ),
					$php_uid
				)
				: sprintf(
					/* translators: %d: numeric POSIX UID. */
					__( 'UID %d', 'ran-booster' ),
					$php_uid
				);
		} else {
			$php_process_identity = __( 'Unavailable (POSIX functions not active)', 'ran-booster' );
		}

		$raw_doc_root = null !== $override && array_key_exists( 'document_root', $override )
			? $override['document_root']
			: ( is_string( $_SERVER['DOCUMENT_ROOT'] ?? null ) ? $_SERVER['DOCUMENT_ROOT'] : null );
		$doc_root     = is_string( $raw_doc_root ) && '' !== trim( $raw_doc_root ) ? trim( $raw_doc_root ) : null;
		if ( null !== $doc_root ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort canonicalization under open_basedir falls back cleanly to raw DOCUMENT_ROOT.
			$resolved         = @realpath( $doc_root );
			$detected_webroot = is_string( $resolved ) ? $resolved : $doc_root;
			$webroot_source   = 'document_root';
		} elseif ( '' !== trim( $wordpress_root ) ) {
			$trimmed_root = trim( $wordpress_root );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort canonicalization under open_basedir falls back cleanly to ABSPATH.
			$resolved         = @realpath( $trimmed_root );
			$detected_webroot = is_string( $resolved ) ? $resolved : $trimmed_root;
			$webroot_source   = 'abspath';
		} else {
			$detected_webroot = null;
			$webroot_source   = 'unavailable';
		}

		$raw_basedir  = null !== $override && array_key_exists( 'open_basedir', $override )
			? $override['open_basedir']
			: ini_get( 'open_basedir' );
		$open_basedir = is_string( $raw_basedir ) && '' !== trim( $raw_basedir ) ? trim( $raw_basedir ) : null;

		return array(
			'php_process_identity' => $php_process_identity,
			'detected_webroot'     => $detected_webroot,
			'webroot_source'       => $webroot_source,
			'open_basedir'         => $open_basedir,
		);
	}

	/**
	 * Localize privileged actionable cause details for Settings -> Secure credential storage.
	 *
	 * @param DiagnosticDetails $details
	 * @return array{
	 *     cause_code: string,
	 *     cause_summary: string,
	 *     rule_code: string|null,
	 *     component: string|null,
	 *     ownership_summary: string|null,
	 *     open_basedir: string|null
	 * }|null
	 */
	private function localized_diagnostic_details( array $details ): ?array {
		$cause_code = is_string( $details['cause_code'] ?? null ) && '' !== $details['cause_code']
			? $details['cause_code']
			: null;
		if ( null === $cause_code ) {
			return null;
		}

		$rule_code         = is_string( $details['rule_code'] ?? null ) && '' !== $details['rule_code']
			? $details['rule_code']
			: null;
		$component         = is_string( $details['component'] ?? null ) && '' !== $details['component']
			? $details['component']
			: null;
		$open_basedir      = is_string( $details['open_basedir'] ?? null ) && '' !== $details['open_basedir']
			? $details['open_basedir']
			: null;
		$observed_uid      = is_int( $details['observed_uid'] ?? null ) ? $details['observed_uid'] : null;
		$expected_uid      = is_int( $details['expected_uid'] ?? null ) ? $details['expected_uid'] : null;
		$ownership_summary = null;
		if ( null !== $observed_uid ) {
			$ownership_summary = null !== $expected_uid
				? sprintf(
					/* translators: 1: observed numeric owner UID, 2: expected PHP process numeric UID. */
					__( 'Observed UID %1$d; expected PHP process UID %2$d.', 'ran-booster' ),
					$observed_uid,
					$expected_uid
				)
				: sprintf(
					/* translators: %d: observed numeric owner UID. */
					__( 'Observed UID %d; expected PHP process UID unavailable (POSIX functions not active).', 'ran-booster' ),
					$observed_uid
				);
		}

		$cause_summary = match ( $cause_code ) {
			'open_basedir_excluded'   => __( 'The configured storage directory is outside PHP’s active open_basedir restriction.', 'ran-booster' ),
			'missing_directory'       => __( 'The configured storage directory does not exist yet.', 'ran-booster' ),
			'missing_parent'          => __( 'A parent directory along the configured path does not exist.', 'ran-booster' ),
			'symlink_parent'          => __( 'A parent directory along the configured path is a symbolic link.', 'ran-booster' ),
			'non_executable_parent'   => __( 'PHP lacks execute/traverse permission on a parent directory along the configured path.', 'ran-booster' ),
			'configured_path_unsafe'  => null !== $rule_code
				? $this->localized_rule_reason( $rule_code, __( 'The configured storage location failed a private-path safety check.', 'ran-booster' ) )
				: __( 'The configured storage location failed a private-path safety check.', 'ran-booster' ),
			'ownership_mismatch'      => __( 'A configured storage item is not owned by the current PHP process UID.', 'ran-booster' ),
			'flock_failed'            => __( 'PHP could not acquire a POSIX advisory file lock (flock) on the lock file.', 'ran-booster' ),
			'posix_open_basedir'      => __( 'PHP’s active open_basedir restriction blocked access to the configured storage files.', 'ran-booster' ),
			'posix_read_only'         => __( 'The filesystem hosting the configured storage directory is mounted read-only (EROFS).', 'ran-booster' ),
			'posix_disk_full'         => __( 'The filesystem hosting the configured storage directory is out of free space or quota (ENOSPC/EDQUOT).', 'ran-booster' ),
			'posix_permission_denied' => __( 'The operating system denied POSIX file access (EACCES/EPERM).', 'ran-booster' ),
			'posix_io_error'          => __( 'A local POSIX filesystem call failed while accessing encrypted credential storage.', 'ran-booster' ),
			default                   => __( 'Review the storage diagnostic details below against your server configuration.', 'ran-booster' ),
		};

		return array(
			'cause_code'        => $cause_code,
			'cause_summary'     => $cause_summary,
			'rule_code'         => $rule_code,
			'component'         => $component,
			'ownership_summary' => $ownership_summary,
			'open_basedir'      => $open_basedir,
		);
	}

	/**
	 * @param list<array{directory:string,code:string,reason:string,component:string|null}> $candidates
	 * @return list<array{directory:string,code:string,reason:string,component:string|null}>
	 */
	private function localized_discarded_candidates( array $candidates ): array {
		foreach ( $candidates as $index => $candidate ) {
			$candidates[ $index ]['reason'] = $this->localized_rule_reason( $candidate['code'], $candidate['reason'] );
		}

		return $candidates;
	}

	private function localized_rule_reason( string $code, string $fallback ): string {
		return match ( $code ) {
			'invalid_candidate_path'                 => __( 'The candidate is not a valid absolute ran-booster-store.json path.', 'ran-booster' ),
			'temporary_storage'                      => __( 'The candidate is inside the operating system temporary directory.', 'ran-booster' ),
			'inside_unsafe_boundary'                 => __( 'The candidate is inside a public web or version-control directory.', 'ran-booster' ),
			'private_anchor_unavailable'             => __( 'The private account directory is missing, is not a directory or is a symbolic link.', 'ran-booster' ),
			'symlink_or_unreadable_component'        => __( 'A path component is a symbolic link or could not be inspected.', 'ran-booster' ),
			'storage_file_not_regular'               => __( 'The existing storage target is not a regular file.', 'ran-booster' ),
			'storage_file_hard_linked'               => __( 'The existing storage target has more than one hard link.', 'ran-booster' ),
			'path_component_not_directory'           => __( 'A path component is not a directory.', 'ran-booster' ),
			'world_writable_host_ancestor'           => __( 'A host directory is writable by every local user, so the private account path could be replaced.', 'ran-booster' ),
			'php_accessible_group_writable_ancestor' => __( 'A group-writable host directory is owned by, writable by or grouped with the PHP process, so the private account path could be replaced.', 'ran-booster' ),
			'broad_private_path_permissions'         => __( 'A private path component is writable by its group or by other users.', 'ran-booster' ),
			'private_anchor_not_owned'               => __( 'The private account directory is not writable and owned by the PHP process user.', 'ran-booster' ),
			'site_boundaries_unresolvable'           => __( 'One or more WordPress or webroot directories could not be resolved to a real non-symlinked path.', 'ran-booster' ),
			'automatic_context_unavailable'          => __( 'Automatic storage validation requires a canonical DOCUMENT_ROOT outside named public webroot directories.', 'ran-booster' ),
			default                                  => $fallback,
		};
	}
}
