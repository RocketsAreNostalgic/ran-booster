<?php

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Deployment\PackageMutationGuard;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Troubleshooting\InstallationFacts;

/**
 * Builds the privileged Settings payload without exposing private paths to
 * redirects, logs, notices or other admin screens.
 */
final readonly class SecretsStorageSetupPresenter {

	/**
	 * @param array<string, mixed>|null $recovery Recovery state fields, normalized for display.
	 * @return array{
	 *     status: string,
	 *     reason_code: string,
	 *     message: string,
	 *     candidate_path: string|null,
	 *     candidate_directory: string|null,
	 *     path_source: string|null,
	 *     discarded_candidates: list<array{directory:string,code:string,reason:string,component:string|null}>,
	 *     can_provision: bool,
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
		?array $recovery = null
	): array {

		$file_mods_disabled       = PackageMutationGuard::file_mods_disabled();
		$file_mods_disabled_cause = $file_mods_disabled
			? $this->file_mods_disabled_cause( $include_sensitive_details )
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

		return array(
			'status'                   => $result->status(),
			'reason_code'              => $result->code(),
			'message'                  => $result->message(),
			'candidate_path'           => $candidate,
			'candidate_directory'      => null === $candidate ? null : dirname( $candidate ),

			'path_source'              => $include_sensitive_details ? $result->path_source() : null,
			'discarded_candidates'     => $discarded_candidates,

			'can_provision'            => ! $file_mods_disabled && $include_sensitive_details && $result->can_provision_automatically(),
			'file_mods_disabled'       => $file_mods_disabled,
			'file_mods_disabled_cause' => $file_mods_disabled_cause,

			'action_url'               => $action_url,
			'recovery'                 => $recovery_payload,
			'manual_preflight'         => $manual_preflight,
			'directory_commands'       => $directory_commands,
			'config_alternatives'      => $config_alternatives,
		);
	}

	/** Concise constant-vs-filter explanation shown alongside the disabled storage-action notice. */
	private function file_mods_disabled_cause( bool $include_sensitive_details ): string {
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
	 * @param list<array{directory:string,code:string,reason:string,component:string|null}> $candidates
	 * @return list<array{directory:string,code:string,reason:string,component:string|null}>
	 */
	private function localized_discarded_candidates( array $candidates ): array {
		foreach ( $candidates as $index => $candidate ) {
			$candidates[ $index ]['reason'] = match ( $candidate['code'] ) {
				'invalid_candidate_path' => __( 'The candidate is not a valid absolute ran-booster-store.json path.', 'ran-booster' ),
				'temporary_storage' => __( 'The candidate is inside the operating system temporary directory.', 'ran-booster' ),
				'inside_unsafe_boundary' => __( 'The candidate is inside a public web or version-control directory.', 'ran-booster' ),
				'private_anchor_unavailable' => __( 'The private account directory is missing, is not a directory or is a symbolic link.', 'ran-booster' ),
				'symlink_or_unreadable_component' => __( 'A path component is a symbolic link or could not be inspected.', 'ran-booster' ),
				'storage_file_not_regular' => __( 'The existing storage target is not a regular file.', 'ran-booster' ),
				'storage_file_hard_linked' => __( 'The existing storage target has more than one hard link.', 'ran-booster' ),
				'path_component_not_directory' => __( 'A path component is not a directory.', 'ran-booster' ),
				'world_writable_host_ancestor' => __( 'A host directory is writable by every local user, so the private account path could be replaced.', 'ran-booster' ),
				'php_accessible_group_writable_ancestor' => __( 'A group-writable host directory is owned by, writable by or grouped with the PHP process, so the private account path could be replaced.', 'ran-booster' ),
				'broad_private_path_permissions' => __( 'A private path component is writable by its group or by other users.', 'ran-booster' ),
				'private_anchor_not_owned' => __( 'The private account directory is not writable and owned by the PHP process user.', 'ran-booster' ),
				default => $candidate['reason'],
			};
		}

		return $candidates;
	}
}
