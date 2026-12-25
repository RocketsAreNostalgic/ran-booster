<?php
/**
 * Encrypted secrets-storage discovery, provisioning, recovery, and on-demand write bootstrap.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Secrets;

// Native metadata reads verify local inode, permission and device boundaries.

use RAN\Logging\BoosterLogger;
use Throwable;

/**
 * Composes private-location discovery, destructive POST-only probing and the
 * constrained wp-config.php writer.
 *
 * status() may authenticate configured material. Explicit protected storage
 * actions perform provisioning/recovery and return bounded diagnostic codes.
 *
 * @phpstan-import-type DiagnosticDetails from SecretsStorageProvisioningResult
 */
class SecretsStorageProvisioner {

	private const RECOVERY_MAX_ENTRIES           = 64;
	public const RESET_CONFIRMATION              = 'RESET STORAGE';
	public const RESET_DATABASE_KEY_CONFIRMATION = 'RESET DATABASE KEY';

	public const string LOCATION_KIND_UNCONFIGURED = 'unconfigured';
	public const string LOCATION_KIND_AUTO_DEFAULT = 'auto_default';
	public const string LOCATION_KIND_CUSTOM_DIR   = 'custom_dir';

	/** @var list<'unconfigured'|'auto_default'|'custom_dir'> */
	public const array LOCATION_KINDS = array(
		self::LOCATION_KIND_UNCONFIGURED,
		self::LOCATION_KIND_AUTO_DEFAULT,
		self::LOCATION_KIND_CUSTOM_DIR,
	);

	/** @var array{code:string,message:string,component:string|null}|null */
	private ?array $last_unsafe_candidate_failure = null;

	private bool $last_site_origin_mismatch = false;

	/** @var list<string> */
	private const array WP_CONFIG_WRITE_CODES = array(
		'wp_config_not_writable',
		'config_directory_invalid',
		'config_file_invalid',
		'config_owner_invalid',
		'config_permissions_unsafe',
		'lock_open_failed',
		'lock_permissions_failed',
		'lock_failed',
		'temporary_create_failed',
		'temporary_write_failed',
		'temporary_permissions_failed',
		'temporary_ownership_failed',
		'temporary_flush_failed',
		'temporary_sync_failed',
		'replace_failed',
		'wp_config_write_failed',
	);

	public function __construct(
		private readonly PrivateLocationCandidateResolver $resolver = new PrivateLocationCandidateResolver(),
		private readonly PosixFilesystemProbe $probe = new PosixFilesystemProbe(),
		private readonly WpConfigSecretsPathWriter $writer = new WpConfigSecretsPathWriter(),
		private readonly ?SecretsFile $secrets = null,
		private readonly ?SiteKeyStore $key_store = null
	) {
	}

	/** @internal Read configuration without authenticating or modifying storage.
	 * @return array{path:string,source:string}|null
	 */
	public function configuration_facts(): ?array {
		$configured = $this->configured_path();
		if ( ! is_string( $configured ) ) {
			return null;
		}
		return array(
			'path'   => $configured,
			'source' => $this->configured_path_source( $configured ),
		);
	}

	/**
	 * Classify the active configured secrets path against Booster's automatic candidate layout.
	 *
	 * Emits only a closed zero-path enum token suitable for Troubleshooting and support reports.
	 *
	 * @internal
	 * @return 'unconfigured'|'auto_default'|'custom_dir'
	 */
	public function location_kind(): string {
		try {
			$configured = $this->configured_path();
			if ( null === $configured ) {
				return self::LOCATION_KIND_UNCONFIGURED;
			}
			if ( ! is_string( $configured ) ) {
				return self::LOCATION_KIND_CUSTOM_DIR;
			}
			$base          = EncryptedSecretsStore::automatic_storage_base_for( $configured );
			$expected_base = $this->expected_automatic_storage_base();

			return null !== $base && null !== $expected_base && hash_equals( $expected_base, $base )
				? self::LOCATION_KIND_AUTO_DEFAULT
				: self::LOCATION_KIND_CUSTOM_DIR;
		} catch ( Throwable ) {
			return defined( PosixLockedFile::DIRECTORY_CONSTANT_NAME )
				? self::LOCATION_KIND_CUSTOM_DIR
				: self::LOCATION_KIND_UNCONFIGURED;
		}
	}

	public function status(): SecretsStorageProvisioningResult {
		$environment = $this->runtime_failure();
		if ( null !== $environment ) {
			return $environment;
		}

		$configured = $this->configured_path();
		if ( false === $configured ) {
			return SecretsStorageProvisioningResult::manual_required(
				'configured_path_invalid',
				__( 'The encrypted secrets path constant is not a valid absolute path.', 'ran-booster' )
			);
		}
		if ( is_string( $configured ) ) {
			$source             = $this->configured_path_source( $configured );
			$is_manual          = SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL === $source;
			$verified_automatic = SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC === $source
				&& $this->has_verified_automatic_definition( $configured );
			$path_is_safe       = $this->validate_configured_candidate(
				$configured,
				$is_manual,
				$verified_automatic
			);
			if ( ! $path_is_safe ) {
				$unsafe  = $this->consume_unsafe_candidate_failure();
				$details = null === $unsafe
					? array( 'cause_code' => 'configured_path_unsafe' )
					: array(
						'cause_code' => 'configured_path_unsafe',
						'rule_code'  => $unsafe['code'],
						'component'  => $unsafe['component'],
					);

				return SecretsStorageProvisioningResult::storage_needs_attention(
					$configured,
					$source,
					'configured_path_unsafe',
					__( 'Booster could not verify this configured storage location. Review the manual storage instructions and the path against your server configuration before continuing.', 'ran-booster' ),
					$details
				);
			}

			$path_failure = $this->inspect_ready_path( $configured );
			if ( null !== $path_failure ) {
				return SecretsStorageProvisioningResult::storage_needs_attention(
					$configured,
					$source,
					$path_failure['code'],
					$path_failure['message'],
					$path_failure['details']
				);
			}

			try {
				$this->last_site_origin_mismatch = false;

				return $this->managed_storage_healthy()
					? SecretsStorageProvisioningResult::storage_healthy( $configured, $source, $this->last_site_origin_mismatch )
					: SecretsStorageProvisioningResult::path_configured( $configured, $source );
			} catch ( SecretsStorageUnavailable $failure ) {
				$diagnostic = $this->managed_storage_diagnostic( $failure );

				return SecretsStorageProvisioningResult::storage_needs_attention(
					$configured,
					$source,
					$diagnostic['code'],
					$diagnostic['message'],
					$diagnostic['details']
				);
			} catch ( Throwable ) {
				return SecretsStorageProvisioningResult::storage_needs_attention( $configured, $source );
			}
		}

		try {
			if ( $this->has_database_site_key() ) {
				return SecretsStorageProvisioningResult::manual_required(
					'storage_key_present_without_path',
					__( 'An existing database encryption key is present, but no encrypted storage path constant is configured. Point RAN_BOOSTER_ENCRYPTED_SECRETS_DIR at this site\'s own copy of the encrypted file, or reset the database key in Settings → Secure credential storage to start fresh with isolated storage.', 'ran-booster' )
				);
			}
		} catch ( Throwable ) {
			return SecretsStorageProvisioningResult::manual_required(
				'storage_key_unavailable',
				__( 'Booster could not read the database-held encryption key. Restore the database and encrypted files from the same backup.', 'ran-booster' )
			);
		}

		if ( ! $this->supported_local_platform() ) {
			return SecretsStorageProvisioningResult::unsupported(
				'local_posix_unavailable',
				__( 'Automatic secure storage setup requires a direct local POSIX filesystem.', 'ran-booster' )
			);
		}

		$discarded = array();
		try {
			$candidate = $this->resolve_candidate( $discarded );
		} catch ( Throwable ) {
			$candidate = null;
		}
		if ( null === $candidate ) {
			return SecretsStorageProvisioningResult::manual_required(
				'location_unavailable',
				__( 'Booster could not determine a safe private storage location. Follow the manual storage instructions.', 'ran-booster' ),
				null,
				$discarded
			);
		}

		$config = $this->loaded_wp_config_path();
		if ( null === $config ) {
			return SecretsStorageProvisioningResult::manual_required(
				'wp_config_unavailable',
				__( 'Booster could not safely identify the wp-config.php loaded by WordPress.', 'ran-booster' ),
				$candidate
			);
		}
		if ( ! $this->wp_config_is_writable( $config ) ) {
			return SecretsStorageProvisioningResult::manual_required(
				'wp_config_not_writable',
				__( 'wp-config.php is not writable by PHP. Add the checked path manually to wp-config.php.', 'ran-booster' ),
				$candidate
			);
		}

		return SecretsStorageProvisioningResult::setup_available( $candidate );
	}

	public function provision(): SecretsStorageProvisioningResult {
		$status = $this->status();
		if ( ! $status->can_provision_automatically() ) {
			return $status;
		}

		$candidate = $status->candidate_path();
		$config    = $this->loaded_wp_config_path();
		if ( null === $candidate || null === $config ) {
			return SecretsStorageProvisioningResult::manual_required(
				'wp_config_unavailable',
				__( 'Booster could not safely identify the wp-config.php loaded by WordPress.', 'ran-booster' ),
				$candidate
			);
		}

		$owned_leaf            = null;
		$replacement_attempted = false;
		try {
			try {
				$passed = $this->probe_candidate( $candidate, $owned_leaf );
			} catch ( Throwable ) {
				$passed = false;
			}
			if ( ! $passed || null === $owned_leaf ) {
				return SecretsStorageProvisioningResult::manual_required(
					'filesystem_probe_failed',
					__( 'The private storage filesystem did not pass Booster\'s safety checks.', 'ran-booster' ),
					$candidate
				);
			}
			if ( ! $this->validate_configured_candidate( $candidate ) ) {
				return SecretsStorageProvisioningResult::manual_required(
					'candidate_path_unsafe',
					__( 'The private storage location changed or did not pass Booster\'s final path-safety check.', 'ran-booster' ),
					$candidate
				);
			}

			if ( ! $this->same_filesystem_device( dirname( $candidate ), $config ) ) {
				return SecretsStorageProvisioningResult::manual_required(
					'filesystem_device_mismatch',
					__( 'The private storage location and WordPress configuration are not on one verified local filesystem.', 'ran-booster' ),
					$candidate
				);
			}

			$replacement_attempted = null;
			try {
				$this->write_configuration( $config, $candidate, $replacement_attempted );
			} catch ( WpConfigPathWriteException $exception ) {
				return SecretsStorageProvisioningResult::manual_required(
					$this->stable_code( $exception->reason(), 'wp_config_write_failed' ),
					$this->wp_config_write_failure_message( $exception->reason() ),
					$candidate
				);
			} catch ( Throwable ) {
				return SecretsStorageProvisioningResult::manual_required(
					'wp_config_write_failed',
					__( 'The WordPress configuration could not be updated safely.', 'ran-booster' ),
					$candidate
				);
			}

			return SecretsStorageProvisioningResult::pending_verification( $candidate );
		} finally {
			if ( false === $replacement_attempted && null !== $owned_leaf ) {
				$this->probe->remove_owned_empty_leaf( $candidate, $owned_leaf );
			}
		}
	}

	/**
	 * Provision default encrypted storage on demand and bind the resulting path onto $secrets.
	 *
	 * Returns null on success, or the bounded failure code and optional cause after logging.
	 *
	 * @param array<string, scalar> $extra_context Optional non-secret log context fields.
	 * @return array{code: string, cause: ?Throwable}|null
	 */
	public static function provision_for_write(
		SecretsFile $secrets,
		?self $provisioner = null,
		string $operation = 'credential_profile',
		bool $verify_ready = false,
		array $extra_context = array()
	): ?array {
		$provisioner ??= new self( secrets: $secrets );
		$code          = 'storage_status_failed';
		$message       = 'Encrypted storage setup status check failed.';
		$cause         = null;
		try {
			$status = $provisioner->status();
			if ( ! $status->can_provision_automatically() ) {
				$code    = $status->code();
				$message = 'Encrypted storage setup refused.';
			} else {
				$code      = 'provisioning_failed';
				$message   = 'Encrypted storage setup failed.';
				$result    = $provisioner->provision();
				$candidate = $result->candidate_path();
				if ( ! $result->requires_next_request_verification() || ! is_string( $candidate ) || '' === $candidate ) {
					$code    = $result->code();
					$message = 'Encrypted storage setup did not complete.';
				} else {
					$secrets->bind_provisioned_path( $candidate );
					if ( $verify_ready ) {
						$secrets->assert_managed_storage_ready();
					}
					return null;
				}
			}
		} catch ( Throwable $failure ) {
			$cause = $failure;
		}
		$context = $extra_context + array(
			'operation'    => $operation,
			'outcome_code' => $code,
			'step'         => 'storage_setup',
		);
		if ( null !== $cause ) {
			BoosterLogger::log_exception( $message, $cause, $context );
		} else {
			BoosterLogger::log( $message, $context );
		}
		return array(
			'code'  => $code,
			'cause' => $cause,
		);
	}

	/**
	 * Persist via $save, automatically provisioning encrypted storage once when no path is configured yet.
	 *
	 * @param callable(): string                         $save
	 * @param array<string, scalar>                      $extra_context Optional non-secret log context fields.
	 * @param (callable(): void)|null                    $before_provision Optional pre-provisioning guard.
	 * @param (callable(string, ?Throwable): never)|null $on_failure Optional caller failure mapper; defaults to SecretsStorageUnavailable.
	 * @return array{id: string, storage_created: bool}
	 * @throws Throwable Propagates $save failures or invokes $on_failure when provisioning fails.
	 */
	public static function save_with_auto_provision(
		SecretsFile $secrets,
		callable $save,
		?self $provisioner = null,
		string $operation = 'credential_profile',
		array $extra_context = array(),
		?callable $before_provision = null,
		?callable $on_failure = null
	): array {
		try {
			return array(
				'id'              => $save(),
				'storage_created' => false,
			);
		} catch ( SecretsStorageUnavailable $failure ) {
			if ( SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED !== $failure->reason() ) {
				throw $failure;
			}
			if ( null !== $before_provision ) {
				$before_provision();
			}
			$failed = self::provision_for_write( $secrets, $provisioner, $operation, extra_context: $extra_context );
			if ( null !== $failed ) {
				if ( null !== $on_failure ) {
					$on_failure( $failed['code'], $failed['cause'] );
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated storage guidance is escaped by the response boundary.
				throw new SecretsStorageUnavailable( self::auto_provision_failure_message( $failed['code'] ), $failed['code'] );
			}
			return array(
				'id'              => $save(),
				'storage_created' => true,
			);
		}
	}

	/**
	 * Fixed translated storage-setup failure templates with `%1$s`/`%2$s` link slots around "Secure credential storage".
	 *
	 * Stays free of admin URLs and HTML; plain-text callers format with empty slots while admin HTML surfaces link them.
	 *
	 * @return array{wp_config_not_writable: string, wp_config_unavailable: string, storage_key_present_without_path: string, default: string}
	 */
	public static function auto_provision_failure_templates(): array {
		return array(
			/* translators: 1: opening link tag to Secure credential storage, or empty string; 2: closing link tag, or empty string. Keep under 255 UTF-8 bytes without tags. */
			'wp_config_not_writable'           => __( 'Nothing was saved. wp-config.php is not writable, so Booster cannot set up encrypted storage automatically. Open %1$sSecure credential storage%2$s in Settings for manual setup instructions.', 'ran-booster' ),
			/* translators: 1: opening link tag to Secure credential storage, or empty string; 2: closing link tag, or empty string. Keep under 255 UTF-8 bytes without tags. */
			'wp_config_unavailable'            => __( 'Nothing was saved. Booster could not safely identify wp-config.php, so it cannot set up encrypted storage automatically. Open %1$sSecure credential storage%2$s in Settings for manual setup instructions.', 'ran-booster' ),
			/* translators: 1: opening link tag to Secure credential storage, or empty string; 2: closing link tag, or empty string. Keep under 255 UTF-8 bytes without tags. */
			'storage_key_present_without_path' => __( 'Nothing was saved. An existing database encryption key is present without a configured storage path. Open %1$sSecure credential storage%2$s in Settings to configure this site\'s own encrypted file or reset the database key.', 'ran-booster' ),
			/* translators: 1: opening link tag to Secure credential storage, or empty string; 2: closing link tag, or empty string. Keep under 255 UTF-8 bytes without tags. */
			'default'                          => __( 'Nothing was saved. Booster could not set up encrypted storage automatically. Open %1$sSecure credential storage%2$s in Settings for manual setup instructions.', 'ran-booster' ),
		);
	}

	/**
	 * Actionable storage-setup failure copy for a bounded provision_for_write() failure code.
	 */
	public static function auto_provision_failure_message( string $code ): string {
		$templates = self::auto_provision_failure_templates();
		$key       = match ( true ) {
			in_array( $code, self::WP_CONFIG_WRITE_CODES, true ) => 'wp_config_not_writable',
			'wp_config_unavailable' === $code                    => 'wp_config_unavailable',
			'storage_key_present_without_path' === $code         => 'storage_key_present_without_path',
			default                                              => 'default',
		};

		return sprintf( $templates[ $key ], '', '' );
	}

	/**
	 * Find authenticated sibling storage without mutating or weakening policy.
	 *
	 * @return array{
	 *     state: 'available'|'blocked'|'ambiguous'|'manual_required'|'reset_available',
	 *     message: string,
	 *     candidate_path: string|null,
	 *     token: string|null,
	 *     confirmation: string|null
	 * }|null
	 */
	public function recovery_state( SecretsStorageProvisioningResult $status ): ?array {
		$current = $status->candidate_path();
		if ( SecretsStorageProvisioningResult::MANUAL_REQUIRED === $status->status() && null === $current ) {
			return $this->unconfigured_database_key_recovery_state( $status );
		}
		if ( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION !== $status->status()
			|| null === $current
			|| in_array( $status->code(), array( 'configured_path_unsafe', 'storage_key_unavailable' ), true )
		) {
			return null;
		}

		$missing_ciphertext = $this->current_ciphertext_is_absent( $current );
		$missing_key        = 'storage_key_missing' === $status->code();
		if ( ! $missing_key && ! $missing_ciphertext && 'storage_reset_request_invalid' === $status->code() ) {
			try {
				$missing_key = $this->orphaned_ciphertext_reset_available( $current );
			} catch ( Throwable ) {
				$missing_key = false;
			}
		}
		if ( ! $missing_ciphertext && ! $missing_key ) {
			return null;
		}

		$scan_complete = true;
		$candidates    = $this->recovery_candidates( $current, $scan_complete );
		if ( ! $scan_complete ) {
			return $this->recovery_offer(
				'blocked',
				__(
					'Booster found plausible prior storage material that it could not inspect completely. Restore or review that material manually before resetting credential storage.',
					'ran-booster'
				)
			);
		}
		if ( array() === $candidates ) {
			try {
				$can_reset_here = $this->can_offer_orphaned_storage_reset( $status, $current );
				if ( $missing_key && $this->orphaned_ciphertext_reset_available( $current ) ) {
					return $can_reset_here
						? $this->recovery_offer(
							'reset_available',
							__(
								'Booster found encrypted credential storage at the configured path without its matching database key. Restore the matching database key if possible, or verify that RAN_BOOSTER_ENCRYPTED_SECRETS_DIR is not shared with another WordPress site (such as a live site after copying wp-config.php to staging) before explicitly resetting storage or deleting Booster, which deletes the unauthenticated encrypted file on disk.',
								'ran-booster'
							),
							confirmation: self::RESET_CONFIRMATION
						)
						: $this->recovery_offer(
							'blocked',
							__(
								'Booster found encrypted credential storage at this configured path without its matching database key. Because this path is not a Booster-managed default location, resetting storage is refused here. Restore the matching database key or verify that RAN_BOOSTER_ENCRYPTED_SECRETS_DIR is not shared with another WordPress site (such as a live site after copying wp-config.php to staging) before modifying or deleting files.',
								'ran-booster'
							)
						);
				}
				if ( $missing_ciphertext && $this->orphaned_key_reset_available( $current ) ) {
					return $can_reset_here
						? $this->recovery_offer(
							'reset_available',
							__(
								'Booster found a database encryption key, but no matching encrypted file was found at the configured path. Restore the matching file if possible, or explicitly reset storage to delete the database encryption key; any matching encrypted file elsewhere will become permanently unreadable.',
								'ran-booster'
							),
							confirmation: self::RESET_CONFIRMATION
						)
						: $this->recovery_offer(
							'blocked',
							__(
								'Booster found a database encryption key, but no encrypted file was found at this configured path. Because Booster cannot verify whether a custom storage path was moved or mistyped, resetting storage is refused here to protect the existing key. Verify your configured path or restore the matching encrypted file.',
								'ran-booster'
							)
						);
				}
			} catch ( Throwable ) {
				return null;
			}

			return null;
		}
		if ( $missing_key ) {
			return $this->recovery_offer(
				'blocked',
				__(
					'Booster found prior storage material, but no database key is available to authenticate it. Restore the matching database key before reconnecting or resetting storage.',
					'ran-booster'
				)
			);
		}
		if ( 1 !== count( $candidates ) ) {
			return $this->recovery_offer(
				'ambiguous',
				__(
					'Booster found more than one authenticated prior storage set. Choose and configure the correct private location manually.',
					'ran-booster'
				)
			);
		}

		$candidate = $candidates[0];
		if ( ! $candidate['safe'] || ! $candidate['fit'] ) {
			return $this->recovery_offer(
				'blocked',
				! $candidate['safe']
					? __( 'Booster authenticated prior credential storage, but its location does not pass the current private-path policy. Move the matching storage set to a verified private location before using it.', 'ran-booster' )
					: __( 'Booster authenticated prior credential storage, but one or more credentials do not pass their current Git provider policy. Review or restore the matching storage set before using it.', 'ran-booster' )
			);
		}

		$config = $this->loaded_wp_config_path();
		if ( null === $config || ! $this->wp_config_is_writable( $config ) ) {
			return $this->recovery_offer(
				'manual_required',
				null === $config
					? __( 'Booster authenticated one prior storage set whose credentials pass their current Git provider policies, but Booster could not safely identify the wp-config.php loaded by WordPress. Verify that this storage directory is not shared with another WordPress site (such as a live site after copying its database to staging) before updating wp-config.php manually to reconnect this verified storage path.', 'ran-booster' )
					: __( 'Booster authenticated one prior storage set whose credentials pass their current Git provider policies, but wp-config.php is not writable by PHP. Verify that this storage directory is not shared with another WordPress site (such as a live site after copying its database to staging) before updating wp-config.php manually to reconnect this verified storage path.', 'ran-booster' ),
				$candidate['candidate_path']
			);
		}

		$owned       = false;
		$same_device = false;
		try {
			$owned       = $this->writer->assert_owned_definition_removable( $config, $current );
			$same_device = $this->same_filesystem_device( dirname( $candidate['candidate_path'] ), $config );
		} catch ( Throwable ) {
			$owned = false;
		}

		if ( ! $owned || ! $same_device ) {
			return $this->recovery_offer(
				'blocked',
				! $owned
					? __( 'Booster authenticated prior credential storage, but the active wp-config.php definition is operator-managed. Configure the verified private path manually.', 'ran-booster' )
					: __( 'Booster authenticated prior credential storage, but it crosses an unsupported filesystem boundary. Configure the verified private path manually.', 'ran-booster' )
			);
		}

		return $this->recovery_offer(
			'available',
			__( 'Booster found one prior storage set that authenticates with this site\'s database key and whose credentials pass their current Git provider policies. Verify that this storage directory is not shared with another WordPress site (such as a live site after copying its database to staging) before reconnecting it.', 'ran-booster' ),
			$candidate['candidate_path'],
			$candidate['token']
		);
	}

	/**
	 * @param 'available'|'blocked'|'ambiguous'|'manual_required'|'reset_available' $state
	 * @return array{
	 *     state: 'available'|'blocked'|'ambiguous'|'manual_required'|'reset_available',
	 *     message: string,
	 *     candidate_path: string|null,
	 *     token: string|null,
	 *     confirmation: string|null
	 * }
	 */
	private function recovery_offer(
		string $state,
		string $message,
		?string $candidate_path = null,
		#[\SensitiveParameter] ?string $token = null,
		#[\SensitiveParameter] ?string $confirmation = null
	): array {
		return array(
			'state'          => $state,
			'message'        => $message,
			'candidate_path' => $candidate_path,
			'token'          => $token,
			'confirmation'   => $confirmation,
		);
	}

	/**
	 * Reset an orphaned key or ciphertext half only for a verified automatic storage path.
	 */
	public function reset_orphaned_storage( string $confirmation ): SecretsStorageProvisioningResult {
		$status  = $this->status();
		$current = $status->candidate_path();
		$source  = $status->path_source();
		if ( null === $current
			|| null === $source
			|| ! hash_equals( self::RESET_CONFIRMATION, $confirmation )
		) {
			return $this->reset_failure( $status, 'storage_reset_request_invalid', __( 'The empty-storage reset request is invalid. Review the current storage state and try again.', 'ran-booster' ) );
		}
		if ( ! $this->can_offer_orphaned_storage_reset( $status, $current ) ) {
			return $this->reset_failure( $status, 'storage_reset_refused', __( 'Storage reset is not available for a custom or unverified storage path. Verify the configured path or restore the matching storage set manually.', 'ran-booster' ) );
		}

		$offer = $this->recovery_state( $status );
		if ( null === $offer || 'reset_available' !== $offer['state'] ) {
			return $this->reset_failure( $status, 'storage_reset_state_changed', __( 'The credential storage state changed and was not reset. Review it again before continuing.', 'ran-booster' ) );
		}

		try {
			if ( 'storage_key_missing' === $status->code() ) {
				$this->reset_orphaned_ciphertext( $current );
			} else {
				$this->reset_orphaned_key( $current );
			}
		} catch ( Throwable ) {
			return $this->reset_failure( $status, 'storage_reset_failed', __( 'The incomplete credential storage could not be reset safely. No storage reset was confirmed.', 'ran-booster' ) );
		}

		return SecretsStorageProvisioningResult::storage_reset( $current, $source );
	}

	/**
	 * Remove only the orphaned database encryption key when no encrypted storage path constant is configured.
	 */
	public function reset_unconfigured_database_key( string $phrase ): SecretsStorageProvisioningResult {
		$status = $this->status();
		if ( null !== $this->configured_path() ) {
			return $this->reset_failure(
				$status,
				'storage_reset_refused',
				__( 'Database key reset is only available when no encrypted storage path is configured.', 'ran-booster' )
			);
		}
		if ( ! hash_equals( self::RESET_DATABASE_KEY_CONFIRMATION, $phrase ) ) {
			return $this->reset_failure(
				$status,
				'storage_reset_request_invalid',
				__( 'The database key reset request is invalid. Review the current storage state and try again.', 'ran-booster' )
			);
		}
		$offer = $this->recovery_state( $status );
		if ( SecretsStorageProvisioningResult::MANUAL_REQUIRED !== $status->status()
			|| 'storage_key_present_without_path' !== $status->code()
			|| null === $offer
			|| 'reset_available' !== $offer['state']
		) {
			return $this->reset_failure(
				$status,
				'storage_reset_state_changed',
				__( 'The credential storage state changed and was not reset. Review it again before continuing.', 'ran-booster' )
			);
		}

		try {
			$this->delete_unconfigured_database_site_key();
		} catch ( Throwable ) {
			return $this->reset_failure(
				$status,
				'storage_reset_failed',
				__( 'The database encryption key could not be reset safely. No reset was confirmed.', 'ran-booster' )
			);
		}

		return SecretsStorageProvisioningResult::manual_required(
			'storage_reset',
			__( 'The orphaned database encryption key was removed. You can now set up fresh encrypted storage.', 'ran-booster' )
		);
	}

	/** Report whether healthy encrypted storage was initialized by a different normalized site address, without modifying files. */
	public function has_site_origin_mismatch(): bool {
		try {
			return $this->status()->site_origin_mismatch();
		} catch ( Throwable ) {
			return false;
		}
	}

	/** Record the current normalized site address in existing healthy encrypted storage after explicit confirmation. */
	public function confirm_site_origin(): SecretsStorageProvisioningResult {
		$status  = $this->status();
		$current = $status->candidate_path();
		$source  = $status->path_source();
		if ( SecretsStorageProvisioningResult::STORAGE_HEALTHY !== $status->status() || null === $current || null === $source ) {
			return SecretsStorageProvisioningResult::manual_required( 'site_origin_confirm_unavailable', __( 'Credential storage is not ready to confirm for this site address.', 'ran-booster' ) );
		}
		try {
			if ( $this->require_secrets()->confirm_site_origin() ) {
				return SecretsStorageProvisioningResult::site_origin_confirmed( $current, $source );
			}
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Fall through to the fixed pathless failure result.
		} catch ( Throwable ) {
			// Fall through to the fixed pathless failure result.
		}

		return SecretsStorageProvisioningResult::storage_needs_attention( $current, $source, 'site_origin_confirm_failed', __( 'Booster could not update the recorded site address for this credential storage.', 'ran-booster' ) );
	}

	public function adopt_recovery( string $token ): SecretsStorageProvisioningResult {
		$status  = $this->status();
		$current = $status->candidate_path();
		if ( 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $token ) || null === $current ) {
			return $this->recovery_failure( $current, 'recovery_request_invalid', __( 'The storage recovery request is invalid. Review the current storage state and try again.', 'ran-booster' ) );
		}

		$offer = $this->recovery_state( $status );
		if ( null === $offer
			|| 'available' !== $offer['state']
			|| ! is_string( $offer['candidate_path'] )
			|| ! is_string( $offer['token'] )
			|| ! hash_equals( $offer['token'], $token )
		) {
			return $this->recovery_failure( $current, 'recovery_candidate_changed', __( 'The recoverable storage candidate is no longer uniquely safe and authenticated. Review the current storage state again.', 'ran-booster' ) );
		}

		$config = $this->loaded_wp_config_path();
		if ( null === $config ) {
			return $this->recovery_failure( $current, 'wp_config_unavailable', __( 'Booster could not safely identify the wp-config.php loaded by WordPress.', 'ran-booster' ) );
		}

		try {
			$result = $this->retarget_configuration( $config, $current, $offer['candidate_path'] );
		} catch ( WpConfigPathWriteException $exception ) {
			return $this->recovery_failure(
				$current,
				$this->stable_code( $exception->reason(), 'recovery_write_failed' ),
				$this->wp_config_write_failure_message( $exception->reason() )
			);
		} catch ( Throwable ) {
			return $this->recovery_failure( $current, 'recovery_write_failed', __( 'The recoverable storage path could not be reconnected safely.', 'ran-booster' ) );
		}

		if ( ! $result ) {
			return $this->recovery_failure( $current, 'wp_config_verification_unavailable', __( 'Booster could not require a fresh WordPress configuration check.', 'ran-booster' ) );
		}

		$this->cleanup_superseded_automatic_leaf( $current, $offer['candidate_path'] );

		return SecretsStorageProvisioningResult::pending_verification( $offer['candidate_path'] );
	}

	/**
	 * Report whether the selected wp-config.php contains Booster's exclusive unmodified
	 * automatic definition for the configured path.
	 *
	 * @internal
	 */
	public function has_verified_automatic_definition( string $configured ): bool {
		try {
			$config = $this->loaded_wp_config_path( true );

			return null !== $config && $this->writer->has_exclusive_owned_definition( $config, $configured );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * @param list<array{directory:string,code:string,reason:string,component:string|null}>|null $discarded
	 * @param-out list<array{directory:string,code:string,reason:string,component:string|null}> $discarded
	 */
	protected function resolve_candidate( ?array &$discarded = null ): ?string {
		return $this->resolver->resolve(
			$this->wordpress_root(),
			$this->content_directory(),
			$this->plugin_directory(),
			$this->document_root(),
			$discarded,
			$this->extra_unsafe_boundaries()
		);
	}

	/**
	 * Validate a configured or newly provisioned secrets path against runtime boundaries.
	 */
	protected function validate_configured_candidate(
		string $candidate,
		bool $operator_configured = false,
		bool $verified_automatic = false
	): bool {
		$failure = null;
		$valid   = $this->resolver->validate_configured(
			$candidate,
			$this->wordpress_root(),
			$this->content_directory(),
			$this->plugin_directory(),
			$this->document_root(),
			$operator_configured,
			$verified_automatic,
			$this->extra_unsafe_boundaries(),
			$failure
		);

		$this->last_unsafe_candidate_failure = $valid ? null : $failure;

		return $valid;
	}

	/** @return array{code:string,message:string,component:string|null}|null */
	private function consume_unsafe_candidate_failure(): ?array {
		$failure                             = $this->last_unsafe_candidate_failure;
		$this->last_unsafe_candidate_failure = null;

		return $failure;
	}

	/**
	 * @param array{dev:int,ino:int}|null $owned_leaf
	 * @param-out array{dev:int,ino:int}|null $owned_leaf
	 */
	protected function probe_candidate( string $candidate, ?array &$owned_leaf ): bool {
		return $this->probe->probe( $candidate, $owned_leaf );
	}

	protected function write_configuration( string $config, string $candidate, ?bool &$replacement_attempted ): void {
		$this->writer->write( $config, $candidate, $replacement_attempted );
	}

	protected function retarget_configuration(
		string $config,
		string $current,
		string $replacement
	): bool {
		return $this->writer->retarget_owned_definition( $config, $current, $replacement );
	}

	protected function recovery_credentials_fit( string $candidate ): bool {
		return $this->require_secrets()->recovery_credentials_fit_at( $candidate );
	}

	protected function orphaned_key_reset_available( string $current ): bool {
		return null !== $this->secrets && $this->secrets->can_reset_orphaned_key_at( $current );
	}

	protected function reset_orphaned_key( string $current ): void {
		$this->require_secrets()->reset_orphaned_key_at( $current );
	}

	protected function orphaned_ciphertext_reset_available( string $current ): bool {
		return null !== $this->secrets && $this->secrets->can_reset_orphaned_ciphertext_at( $current );
	}

	protected function reset_orphaned_ciphertext( string $current ): void {
		$this->require_secrets()->reset_orphaned_ciphertext_at( $current );
	}

	private function require_secrets(): SecretsFile {
		if ( null === $this->secrets ) {
			throw new SecretsStorageUnavailable( 'Encrypted storage is unavailable.' );
		}

		return $this->secrets;
	}

	protected function wordpress_root(): string {
		// Validate actual configured values even when WordPress analysis stubs declare strings.
		return defined( 'ABSPATH' ) && is_string( constant( 'ABSPATH' ) ) ? ABSPATH : '';
	}

	protected function content_directory(): string {
		// Validate actual configured values even when WordPress analysis stubs declare strings.
		return defined( 'WP_CONTENT_DIR' ) && is_string( constant( 'WP_CONTENT_DIR' ) ) ? WP_CONTENT_DIR : '';
	}

	protected function plugin_directory(): string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted plugin paths fall back cleanly without path-bearing warnings.
		$path = @realpath( dirname( __DIR__, 2 ) );

		return false === $path ? dirname( __DIR__, 2 ) : $path;
	}

	/**
	 * Return the canonical WordPress plugins root when defined as an existing directory.
	 */
	protected function plugins_directory(): ?string {
		$plugins_dir = defined( 'WP_PLUGIN_DIR' ) && is_string( constant( 'WP_PLUGIN_DIR' ) )
			? constant( 'WP_PLUGIN_DIR' )
			: null;
		if ( ! is_string( $plugins_dir ) || '' === trim( $plugins_dir ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted WP_PLUGIN_DIR values return null without path-bearing warnings.
		$canonical = @realpath( $plugins_dir );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir-restricted directories fail closed without path-bearing warnings.
		return false !== $canonical && @is_dir( $canonical ) ? $canonical : null;
	}

	/**
	 * Return additional site-level unsafe boundary directories such as a relocated WP_PLUGIN_DIR.
	 *
	 * @return list<string>
	 */
	private function extra_unsafe_boundaries(): array {
		$plugins_dir = $this->plugins_directory();

		return null === $plugins_dir ? array() : array( $plugins_dir );
	}

	protected function document_root(): ?string {
		$root = $_SERVER['DOCUMENT_ROOT'] ?? null;

		return is_string( $root ) && '' !== trim( $root ) ? $root : null;
	}

	/** Read active PHP open_basedir restriction for storage reachability diagnostics. */
	protected function open_basedir_setting(): string {
		$value = ini_get( 'open_basedir' );

		return is_string( $value ) ? trim( $value ) : '';
	}

	/** Read effective POSIX UID of the current PHP process when POSIX functions are active. */
	protected function effective_uid(): ?int {
		return function_exists( 'posix_geteuid' ) ? posix_geteuid() : null;
	}

	/** @return list<string> */
	protected function included_files(): array {
		return get_included_files();
	}

	/** @return string|false|null False means defined with an invalid value. */
	protected function configured_path(): string|false|null {
		return PosixLockedFile::configured_secrets_file_path();
	}

	protected function is_multisite_installation(): bool {
		return function_exists( 'is_multisite' ) && is_multisite();
	}

	protected function sodium_available(): bool {
		return extension_loaded( 'sodium' )
			&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' );
	}

	protected function supported_local_platform(): bool {
		if ( ! $this->supported_posix_platform() ) {
			return false;
		}
		if ( defined( 'FS_METHOD' ) && 'direct' !== constant( 'FS_METHOD' ) ) {
			return false;
		}

		$root = $this->wordpress_root();

		return '' !== $root && stream_is_local( $root );
	}

	protected function managed_storage_healthy(): bool {
		$mismatch                        = false;
		$healthy                         = null !== $this->secrets && $this->secrets->has_healthy_managed_storage( $mismatch );
		$this->last_site_origin_mismatch = $healthy && $mismatch;

		return $healthy;
	}

	/** Report whether a site encryption key already exists in the database without mutating storage. */
	protected function has_database_site_key(): bool {
		if ( null !== $this->key_store ) {
			return null !== $this->key_store->load( false );
		}

		return null !== $this->secrets && $this->secrets->has_site_key();
	}

	/** Remove only the exact database site-key option without touching any filesystem path. */
	protected function delete_unconfigured_database_site_key(): void {
		$store = $this->key_store ?? ( null !== $this->secrets ? new SiteKeyStore() : null );
		if ( null === $store ) {
			throw new SecretsStorageUnavailable( 'Encrypted storage is unavailable.' );
		}
		$key = $store->load( false );
		if ( null === $key ) {
			throw new SecretsStorageUnavailable( 'The database encryption key is no longer present.' );
		}
		if ( ! $store->delete_exact( $key ) ) {
			throw new SecretsStorageUnavailable( 'The database encryption key changed before reset.' );
		}
	}

	/**
	 * Offer an explicit database-key reset only when no storage path is configured and the DB key exists.
	 *
	 * @return array{
	 *     state: 'reset_available',
	 *     message: string,
	 *     candidate_path: null,
	 *     token: null,
	 *     confirmation: string
	 * }|null
	 */
	private function unconfigured_database_key_recovery_state( SecretsStorageProvisioningResult $status ): ?array {
		if ( ! in_array( $status->code(), array( 'storage_key_present_without_path', 'storage_reset_request_invalid', 'storage_reset_failed' ), true )
			|| null !== $this->configured_path()
		) {
			return null;
		}
		try {
			if ( ! $this->has_database_site_key() ) {
				return null;
			}
		} catch ( Throwable ) {
			return null;
		}

		return array(
			'state'          => 'reset_available',
			'message'        => __(
				'Booster found a database encryption key, but no encrypted storage path constant is configured on this site. Point wp-config.php at this site\'s own copy of the encrypted file to keep existing credentials, or reset the database key to remove only the ran_booster_secrets_key_v1 option without touching any files on disk.',
				'ran-booster'
			),
			'candidate_path' => null,
			'token'          => null,
			'confirmation'   => self::RESET_DATABASE_KEY_CONFIRMATION,
		);
	}

	private function supported_posix_platform(): bool {
		return 'Windows' !== PHP_OS_FAMILY
			&& '\\' !== DIRECTORY_SEPARATOR
			&& function_exists( 'flock' )
			&& function_exists( 'posix_geteuid' );
	}

	private function runtime_failure(): ?SecretsStorageProvisioningResult {
		if ( ! $this->sodium_available() ) {
			return SecretsStorageProvisioningResult::unsupported(
				'sodium_unavailable',
				'The Sodium extension is required for encrypted secrets storage.'
			);
		}
		if ( $this->is_multisite_installation() ) {
			return SecretsStorageProvisioningResult::unsupported(
				'multisite_unsupported',
				'Encrypted file-backed secrets storage is not available on multisite in this Beta release.'
			);
		}
		if ( ! $this->supported_posix_platform() ) {
			return SecretsStorageProvisioningResult::unsupported(
				'local_posix_unavailable',
				'Encrypted secrets storage requires a local POSIX environment.'
			);
		}

		return null;
	}

	private function configured_path_source( string $configured ): string {
		try {
			$config = $this->loaded_wp_config_path( true );

			return null === $config
				? SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN
				: $this->writer->storage_path_provenance( $config, dirname( $configured ) );
		} catch ( Throwable ) {
			return SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN;
		}
	}

	/**
	 * @param-out bool $complete
	 * @return list<array{candidate_path:string,token:string,safe:bool,fit:bool}>
	 */
	private function recovery_candidates( string $current, ?bool &$complete = null ): array {
		$complete = true;
		$base     = EncryptedSecretsStore::automatic_storage_base_for( $current );
		if ( null === $base ) {
			return array();
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable or open_basedir-restricted recovery roots report an incomplete scan without path-bearing warnings.
		if ( ! @is_dir( $base ) || @is_link( $base ) || ! stream_is_local( $base ) || ! @is_executable( $base ) ) {
			$complete = false;

			return array();
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Report an incomplete scan without disclosing runtime paths.
		$entries = @scandir( $base );
		if ( false === $entries || count( $entries ) > self::RECOVERY_MAX_ENTRIES + 2 ) {
			$complete = false;

			return array();
		}

		$candidates = array();
		foreach ( $entries as $entry ) {
			if ( ! PosixFilesystemProbe::is_managed_leaf_name( $entry )
				|| dirname( $current ) === $base . '/' . $entry
			) {
				continue;
			}

			$directory = $base . '/' . $entry;
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable or open_basedir-restricted candidate directories fail closed without path-bearing warnings.
			if ( @is_link( $directory ) || ! @is_dir( $directory ) ) {
				$complete = false;

				continue;
			}
			$candidate = $directory . '/ran-booster-store.json';
			$lock      = $candidate . '.lock';
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted candidate files fail closed without path-bearing warnings.
			if ( ! @file_exists( $candidate ) && ! @is_link( $candidate ) && ! @file_exists( $lock ) && ! @is_link( $lock ) ) {
				if ( ! SecretsFile::managed_files_are_absent( $candidate ) ) {
					$complete = false;
				}
				continue;
			}
			try {
				if ( null !== $this->inspect_ready_path( $candidate ) ) {
					$complete = false;

					continue;
				}
				$fit      = $this->recovery_credentials_fit( $candidate );
				$revision = $this->recovery_revision( $candidate );
				if ( null === $revision ) {
					$complete = false;

					continue;
				}
				$candidates[] = array(
					'candidate_path' => $candidate,
					'token'          => $revision,
					'safe'           => $this->validate_configured_candidate( $candidate ),
					'fit'            => $fit,
				);
			} catch ( Throwable ) {
				$complete = false;

				continue;
			}
		}

		return $candidates;
	}

	protected function expected_automatic_storage_base(): ?string {
		return $this->resolver->automatic_storage_base(
			$this->wordpress_root(),
			$this->content_directory(),
			$this->plugin_directory(),
			$this->document_root(),
			$this->extra_unsafe_boundaries()
		);
	}

	private function can_offer_orphaned_storage_reset( SecretsStorageProvisioningResult $status, string $current ): bool {
		if ( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC !== $status->path_source() ) {
			return false;
		}
		$base          = EncryptedSecretsStore::automatic_storage_base_for( $current );
		$expected_base = $this->expected_automatic_storage_base();
		if ( null === $base || null === $expected_base || ! hash_equals( $expected_base, $base ) ) {
			return false;
		}

		return $this->has_verified_automatic_definition( $current );
	}

	/**
	 * Remove a vacated automatic .ran-booster/ leaf directory after recovery retargets wp-config.php.
	 *
	 * Delegates to EncryptedSecretsStore's shared lock-protected leaf-custody cleanup;
	 * never touches ciphertext, custom paths, symlinks or unrelated files.
	 */
	private function cleanup_superseded_automatic_leaf( string $superseded, string $adopted ): void {
		$expected_base = $this->expected_automatic_storage_base();
		if ( null === $expected_base ) {
			return;
		}

		try {
			EncryptedSecretsStore::cleanup_vacated_automatic_leaf( $superseded, $adopted, $expected_base );
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best-effort superseded leaf cleanup must never fail an already-committed recovery.
		} catch ( Throwable ) {
		}
	}

	protected function current_ciphertext_is_absent( string $current ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted ciphertext paths are treated as absent here without path-bearing warnings.
		if ( @file_exists( $current ) || @is_link( $current ) ) {
			return false;
		}
		if ( null === $this->secrets ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted lock paths are treated as absent when no SecretsFile is bound without path-bearing warnings.
			return ! @file_exists( $current . '.lock' ) && ! @is_link( $current . '.lock' );
		}

		try {
			return $this->secrets->can_recover_from_missing_ciphertext_at( $current );
		} catch ( Throwable ) {
			return false;
		}
	}

	private function recovery_revision( string $candidate ): ?string {
		$parts = array( $candidate );
		foreach ( array( dirname( $candidate ), $candidate, $candidate . '.lock' ) as $path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed recovery files fail closed without path-bearing lstat warnings.
			$stat = @lstat( $path );
			if ( false === $stat ) {
				return null;
			}
			foreach ( array( 'dev', 'ino', 'mode', 'uid', 'gid', 'nlink', 'size', 'mtime', 'ctime' ) as $key ) {
				$parts[] = (string) $stat[ $key ];
			}
		}

		return hash( 'sha256', implode( "\0", $parts ) );
	}

	private function recovery_failure( ?string $current, string $code, string $message ): SecretsStorageProvisioningResult {
		return null === $current
			? SecretsStorageProvisioningResult::manual_required( $code, $message )
			: SecretsStorageProvisioningResult::storage_needs_attention(
				$current,
				SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN,
				$code,
				$message
			);
	}

	private function reset_failure( SecretsStorageProvisioningResult $status, string $code, string $message ): SecretsStorageProvisioningResult {
		$current = $status->candidate_path();
		$source  = $status->path_source();

		return null === $current || null === $source
			? SecretsStorageProvisioningResult::manual_required( $code, $message )
			: SecretsStorageProvisioningResult::storage_needs_attention( $current, $source, $code, $message );
	}

	/** @return array{code: string, message: string, details: DiagnosticDetails}|null */
	private function inspect_ready_path( string $candidate ): ?array {
		$directory = dirname( $candidate );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted storage directories fail closed without path-bearing warnings.
		if ( ! @file_exists( $directory ) && ! @is_link( $directory ) ) {
			return $this->diagnose_unavailable_directory( $directory );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid or open_basedir-restricted storage directories fail closed without path-bearing warnings.
		if ( @is_link( $directory ) || ! @is_dir( $directory ) || ! stream_is_local( $directory ) ) {
			return $this->path_failure(
				'storage_directory_invalid',
				__( 'The configured secrets directory must be a real directory on a supported local filesystem, not a symbolic link.', 'ran-booster' )
			);
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed storage directories fail closed without path-bearing lstat warnings.
		$stat = @lstat( $directory );
		if ( false === $stat || 0040000 !== ( $stat['mode'] & 0170000 ) ) {
			return $this->path_failure(
				'storage_directory_inspection_failed',
				__( 'Booster could not verify the configured secrets directory.', 'ran-booster' )
			);
		}
		$ownership_details = array();
		$issues            = $this->access_issues( $directory, $stat, 0700, 'directory', $ownership_details );
		if ( array() !== $issues ) {
			return $this->path_failure(
				'storage_directory_unusable',
				implode( ' ', $issues ),
				$ownership_details
			);
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted storage files fail closed without path-bearing warnings.
		if ( ! @file_exists( $candidate ) && ! @is_link( $candidate ) ) {
			return null;
		}
		$file_failure = $this->inspect_ready_file(
			$candidate,
			'storage_file',
			'file',
			__( 'The configured secrets file must be a regular file, not a symbolic link.', 'ran-booster' ),
			__( 'Booster could not verify the configured secrets file.', 'ran-booster' ),
			__( 'The configured secrets file has additional hard links.', 'ran-booster' )
		);
		if ( null !== $file_failure ) {
			return $file_failure;
		}

		$lock = $candidate . '.lock';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted lock files fail closed without path-bearing warnings.
		if ( ! @file_exists( $lock ) && ! @is_link( $lock ) ) {
			return $this->path_failure(
				'storage_lock_missing',
				__( 'The secrets file exists, but its matching lock file is missing. Restore the matching storage set from one backup.', 'ran-booster' )
			);
		}

		return $this->inspect_ready_file(
			$lock,
			'storage_lock',
			'lock file',
			__( 'The configured secrets lock must be a regular file, not a symbolic link.', 'ran-booster' ),
			__( 'Booster could not verify the configured secrets lock file.', 'ran-booster' ),
			__( 'The configured secrets lock file has additional hard links.', 'ran-booster' )
		);
	}

	/**
	 * Distinguish open_basedir exclusion from missing, symlinked, or non-executable parent directories without PHP warnings.
	 *
	 * @return array{code: string, message: string, details: DiagnosticDetails}
	 */
	private function diagnose_unavailable_directory( string $directory ): array {
		$open_basedir = $this->open_basedir_setting();
		if ( '' !== $open_basedir && PrivateLocationCandidateResolver::is_excluded_by_open_basedir( $directory, $open_basedir ) ) {
			return $this->path_failure(
				'storage_directory_unavailable',
				__( 'PHP cannot see the configured storage directory because open_basedir excludes it. Update open_basedir or choose a private directory inside the allowed boundary with mode 0700.', 'ran-booster' ),
				array(
					'cause_code'   => 'open_basedir_excluded',
					'component'    => $directory,
					'open_basedir' => $open_basedir,
				)
			);
		}

		$normalized = PosixLockedFile::normalize_path( $directory );
		$parts      = array_values( array_filter( explode( '/', ltrim( $normalized, '/' ) ), static fn ( string $part ): bool => '' !== $part ) );
		$current    = '';
		foreach ( $parts as $part ) {
			$current .= '/' . $part;
			if ( '' !== $open_basedir && PrivateLocationCandidateResolver::is_excluded_by_open_basedir( $current, $open_basedir ) ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Ancestor probes must never emit open_basedir or missing-path warnings.
			if ( @is_link( $current ) ) {
				return $this->path_failure(
					'storage_directory_unavailable',
					__( 'PHP cannot see the configured storage directory because a parent directory is a symbolic link. Use a real, non-symlinked directory with mode 0700.', 'ran-booster' ),
					array(
						'cause_code' => 'symlink_parent',
						'component'  => $current,
					)
				);
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Ancestor probes must never emit open_basedir or missing-path warnings.
			if ( ! @file_exists( $current ) ) {
				return $this->path_failure(
					'storage_directory_unavailable',
					__( 'PHP cannot see the configured storage directory. It may be absent, or PHP may lack execute/traverse permission on a parent directory. Keep the storage directory itself owner-only with mode 0700.', 'ran-booster' ),
					array(
						'cause_code' => $current === $normalized ? 'missing_directory' : 'missing_parent',
						'component'  => $current,
					)
				);
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Ancestor probes must never emit open_basedir or permission warnings.
			if ( ! @is_executable( $current ) ) {
				return $this->path_failure(
					'storage_directory_unavailable',
					__( 'PHP cannot see the configured storage directory because PHP lacks execute/traverse permission on a parent directory. Grant execute/traverse permission on parent directories while keeping the storage directory itself owner-only with mode 0700.', 'ran-booster' ),
					array(
						'cause_code' => 'non_executable_parent',
						'component'  => $current,
					)
				);
			}
		}

		return $this->path_failure(
			'storage_directory_unavailable',
			__( 'PHP cannot see the configured storage directory. It may be absent, or PHP may lack execute/traverse permission on a parent directory. Keep the storage directory itself owner-only with mode 0700.', 'ran-booster' ),
			array(
				'cause_code' => 'missing_directory',
				'component'  => $directory,
			)
		);
	}

	/** @return array{code: string, message: string, details: DiagnosticDetails}|null */
	private function inspect_ready_file(
		string $path,
		string $code_prefix,
		string $label,
		string $invalid_message,
		string $inspection_message,
		string $hard_link_message
	): ?array {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid or open_basedir-restricted storage files fail closed without path-bearing warnings.
		if ( @is_link( $path ) || ! @is_file( $path ) ) {
			return $this->path_failure( $code_prefix . '_invalid', $invalid_message );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed storage files fail closed without path-bearing lstat warnings.
		$stat = @lstat( $path );
		if ( false === $stat || 0100000 !== ( $stat['mode'] & 0170000 ) ) {
			return $this->path_failure( $code_prefix . '_inspection_failed', $inspection_message );
		}
		$ownership_details = array();
		$issues            = $this->access_issues( $path, $stat, 0600, $label, $ownership_details );
		if ( 1 !== $stat['nlink'] ) {
			$issues[] = $hard_link_message;
		}

		return array() !== $issues ? $this->path_failure( $code_prefix . '_unusable', implode( ' ', $issues ), $ownership_details ) : null;
	}

	/**
	 * @param array{mode: int, uid: int} $stat
	 * @param DiagnosticDetails          $ownership_details
	 * @param-out DiagnosticDetails      $ownership_details
	 * @return list<string>
	 */
	private function access_issues( string $path, array $stat, int $required_mode, string $label, array &$ownership_details = array() ): array {
		$ownership_details = array();
		$display_label     = match ( $label ) {
			'directory' => _x( 'directory', 'Configured secrets storage item', 'ran-booster' ),
			'file' => _x( 'file', 'Configured secrets storage item', 'ran-booster' ),
			'lock file' => _x( 'lock file', 'Configured secrets storage item', 'ran-booster' ),
			default => $label,
		};
		$issues = array();
		$mode   = $stat['mode'] & 0777;
		if ( $required_mode !== $mode ) {
			$issues[] = sprintf(
				/* translators: 1: configured secrets storage item, 2: current octal mode, 3: required octal mode. */
				__( 'The configured secrets %1$s uses mode %2$04o; mode %3$04o is required.', 'ran-booster' ),
				$display_label,
				$mode,
				$required_mode
			);
		}
		$expected_uid = $this->effective_uid();
		if ( null === $expected_uid || $expected_uid !== $stat['uid'] ) {
			$issues[] = sprintf(
				/* translators: %s: configured secrets storage item. */
				__( 'The configured secrets %s is not owned by the PHP process user.', 'ran-booster' ),
				$display_label
			);

			$ownership_details = array(
				'cause_code'   => 'ownership_mismatch',
				'component'    => $path,
				'observed_uid' => $stat['uid'],
				'expected_uid' => $expected_uid,
				'item'         => $label,
			);
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable or open_basedir-restricted storage items report structured issues without path-bearing warnings.
		if ( ! @is_readable( $path ) ) {
			$issues[] = sprintf(
				/* translators: %s: configured secrets storage item. */
				__( 'The configured secrets %s is not readable by PHP.', 'ran-booster' ),
				$display_label
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- Report actual PHP-process access alongside native owner and mode checks without path-bearing warnings.
		if ( ! @is_writable( $path ) ) {
			$issues[] = sprintf(
				/* translators: %s: configured secrets storage item. */
				__( 'The configured secrets %s is not writable by PHP.', 'ran-booster' ),
				$display_label
			);
		}

		return $issues;
	}

	/**
	 * @param DiagnosticDetails $details
	 * @return array{code: string, message: string, details: DiagnosticDetails}
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- compact() reads code, message and details to preserve the bounded storage diagnostic shape.
	private function path_failure( string $code, string $message, array $details = array() ): array {
		return compact( 'code', 'message', 'details' );
	}

	/** @return array{code: string, message: string, details: DiagnosticDetails} */
	private function managed_storage_diagnostic( SecretsStorageUnavailable $failure ): array {
		$cause = $failure->cause_code();
		if ( SecretsStorageUnavailable::REASON_GENERIC === $failure->reason() && null !== $cause ) {
			return $this->diagnostic_for_posix_cause( $cause );
		}

		if ( SecretsStorageUnavailable::REASON_LOCK_UNUSABLE === $failure->reason() ) {
			if ( SecretsStorageUnavailable::CAUSE_FLOCK_FAILED === $cause ) {
				return $this->diagnostic_for_posix_cause( $cause );
			}

			return $this->path_failure(
				'storage_lock_unusable',
				__( 'The secrets lock file could not be used safely. Verify its ownership and mode 0600.', 'ran-booster' ),
				null !== $cause ? $this->posix_cause_details( $cause ) : array()
			);
		}

		if ( SecretsStorageUnavailable::REASON_FILE_UNUSABLE === $failure->reason() ) {
			return $this->path_failure(
				'storage_file_unusable',
				__( 'The secrets file could not be read safely. Verify its ownership, mode 0600 and that it is a non-empty Booster-managed file.', 'ran-booster' ),
				null !== $cause ? $this->posix_cause_details( $cause ) : array()
			);
		}

		return match ( $failure->reason() ) {
			SecretsStorageUnavailable::REASON_KEY_MISSING => $this->path_failure(
				'storage_key_missing',
				__( 'ran-booster-store.json and ran-booster-store.json.lock exist, but the matching database encryption key is missing. Restore the file and database key from the same backup; Booster will not delete unauthenticated ciphertext automatically.', 'ran-booster' )
			),
			SecretsStorageUnavailable::REASON_FILE_MISSING => $this->path_failure(
				'storage_file_missing',
				__( 'The database encryption key exists, but no ran-booster-store.json file was found at the configured path. Verify the configured path or restore the matching encrypted file from the same backup before using or uninstalling Booster.', 'ran-booster' )
			),
			SecretsStorageUnavailable::REASON_LOCK_MISSING => $this->path_failure(
				'storage_lock_missing',
				__( 'Managed secrets material exists, but ran-booster-store.json.lock is missing. Restore the matching storage set from one backup.', 'ran-booster' )
			),
			SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED => $this->path_failure(
				'storage_authentication_failed',
				__( 'The secrets file could not be authenticated with this site\'s database key. Restore both from the same backup.', 'ran-booster' )
			),
			SecretsStorageUnavailable::REASON_DOCUMENT_INVALID => $this->path_failure(
				'storage_document_invalid',
				__( 'The secrets file authenticated but its encrypted document is invalid.', 'ran-booster' )
			),
			SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE => $this->path_failure(
				'storage_key_unavailable',
				__( 'Booster could not read the database-held encryption key. Restore the database and encrypted files from the same backup.', 'ran-booster' )
			),
			SecretsStorageUnavailable::REASON_GENERIC => $this->path_failure(
				'storage_unavailable',
				__( 'Booster could not classify the storage failure. Verify PHP owns the directories, ran-booster-store.json and ran-booster-store.json.lock; directories require mode 0700 and both files require mode 0600.', 'ran-booster' )
			),
			default => $this->path_failure(
				$failure->reason(),
				__( 'Booster could not safely use the encrypted secrets store.', 'ran-booster' )
			),
		};
	}

	/**
	 * Map a closed POSIX/flock cause captured at the filesystem boundary to an actionable diagnostic.
	 *
	 * @return array{code: string, message: string, details: DiagnosticDetails}
	 */
	private function diagnostic_for_posix_cause( string $cause ): array {
		return match ( $cause ) {
			SecretsStorageUnavailable::CAUSE_FLOCK_FAILED => $this->path_failure(
				'storage_flock_failed',
				__( 'PHP could not acquire a POSIX file lock (flock) on ran-booster-store.json.lock. Ensure the storage directory is on a local filesystem that supports advisory file locking and that PHP flock() is enabled.', 'ran-booster' ),
				$this->posix_cause_details( $cause )
			),
			SecretsStorageUnavailable::CAUSE_POSIX_OPEN_BASEDIR => $this->path_failure(
				'storage_open_basedir_restricted',
				__( 'PHP open_basedir prevented accessing the configured storage directory or files. Update open_basedir or move RAN_BOOSTER_ENCRYPTED_SECRETS_DIR inside an allowed private directory.', 'ran-booster' ),
				$this->posix_cause_details( $cause )
			),
			SecretsStorageUnavailable::CAUSE_POSIX_READ_ONLY => $this->path_failure(
				'storage_filesystem_read_only',
				__( 'The filesystem hosting the configured storage directory is mounted read-only (EROFS). Move RAN_BOOSTER_ENCRYPTED_SECRETS_DIR to writable local storage.', 'ran-booster' ),
				$this->posix_cause_details( $cause )
			),
			SecretsStorageUnavailable::CAUSE_POSIX_DISK_FULL => $this->path_failure(
				'storage_disk_full',
				__( 'The filesystem hosting the configured storage directory has no free space or exceeded its disk quota (ENOSPC/EDQUOT). Free disk space before retrying.', 'ran-booster' ),
				$this->posix_cause_details( $cause )
			),
			SecretsStorageUnavailable::CAUSE_POSIX_PERMISSION_DENIED => $this->path_failure(
				'storage_permission_denied',
				__( 'The operating system denied POSIX file access to the configured storage directory or files (EACCES/EPERM). Check directory ownership, mode 0700/0600, ACLs, and SELinux or AppArmor rules for the PHP process user.', 'ran-booster' ),
				$this->posix_cause_details( $cause )
			),
			default => $this->path_failure(
				'storage_posix_error',
				__( 'A local POSIX filesystem operation failed while accessing encrypted credential storage. Verify the storage directory is on healthy local storage owned by the PHP process user with mode 0700 (and 0600 on files).', 'ran-booster' ),
				$this->posix_cause_details( $cause )
			),
		};
	}

	/** @return DiagnosticDetails */
	private function posix_cause_details( string $cause ): array {
		if ( SecretsStorageUnavailable::CAUSE_POSIX_OPEN_BASEDIR !== $cause ) {
			return array( 'cause_code' => $cause );
		}
		$open_basedir = $this->open_basedir_setting();

		return array(
			'cause_code'   => $cause,
			'open_basedir' => '' !== $open_basedir ? $open_basedir : null,
		);
	}

	private function loaded_wp_config_path( bool $read_only = false ): ?string {
		return PosixLockedFile::resolve_loaded_wp_config_path(
			$this->wordpress_root(),
			$this->included_files(),
			$read_only
		);
	}

	private function wp_config_is_writable( string $config ): bool {
		$directory = dirname( $config );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- Check actual PHP-process writability before offering automatic wp-config.php writes without path-bearing warnings.
		return @is_writable( $config ) && @is_dir( $directory ) && ! @is_link( $directory ) && @is_writable( $directory );
	}

	private function same_filesystem_device( string $candidate_directory, string $config ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted paths fail closed without path-bearing warnings.
		if ( ! @is_dir( $candidate_directory ) || ! @is_file( $config ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed paths fail closed without path-bearing stat warnings.
		$directory_stat = @stat( $candidate_directory );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed paths fail closed without path-bearing stat warnings.
		$config_stat = @stat( $config );

		return false !== $directory_stat
			&& false !== $config_stat
			&& isset( $directory_stat['dev'], $config_stat['dev'] )
			&& $directory_stat['dev'] === $config_stat['dev'];
	}

	private function stable_code( mixed $code, string $fallback ): string {
		return is_string( $code ) && preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $code ) === 1
			? $code
			: $fallback;
	}

	private function wp_config_write_failure_message( string $reason ): string {
		return match ( $reason ) {
			'sidecar_path_unchanged' => __( 'The encrypted secrets path is already configured.', 'ran-booster' ),
			'config_directory_invalid' => __( 'The WordPress configuration directory is not safe and writable.', 'ran-booster' ),
			'sidecar_path_invalid' => __( 'The encrypted secrets path is not safe for automatic configuration.', 'ran-booster' ),
			'config_path_invalid' => __( 'The supplied WordPress configuration path is not an absolute safe POSIX file path.', 'ran-booster' ),
			'config_changed' => __( 'The WordPress configuration changed before it could be edited.', 'ran-booster' ),
			'lock_permissions_failed' => __( 'Could not secure the WordPress configuration edit lock.', 'ran-booster' ),
			'lock_failed' => __( 'Could not lock the WordPress configuration for editing.', 'ran-booster' ),
			'config_file_invalid' => __( 'The WordPress configuration does not pass Booster\'s writable private regular-file checks.', 'ran-booster' ),
			'config_permissions_unsafe' => __( 'The WordPress configuration is group- or world-writable.', 'ran-booster' ),
			'config_size_unsupported' => __( 'The WordPress configuration has an unsupported size.', 'ran-booster' ),
			'config_owner_invalid' => __( 'The WordPress configuration is not owned by the current process owner.', 'ran-booster' ),
			'config_read_failed' => __( 'Could not read the complete WordPress configuration.', 'ran-booster' ),
			'marker_invalid' => __( 'The WordPress configuration must contain one standard stop-editing marker.', 'ran-booster' ),
			'constant_exists' => __( 'The encrypted secrets path constant is already defined.', 'ran-booster' ),
			'owned_definition_ambiguous' => __( 'The automatic encrypted secrets definition is ambiguous.', 'ran-booster' ),
			'candidate_parse_failed' => __( 'The edited WordPress configuration did not pass the expected definition check.', 'ran-booster' ),
			'temporary_permissions_failed' => __( 'Could not secure the temporary WordPress configuration.', 'ran-booster' ),
			'temporary_ownership_failed' => __( 'Could not preserve WordPress configuration ownership.', 'ran-booster' ),
			'temporary_flush_failed' => __( 'Could not flush the edited WordPress configuration.', 'ran-booster' ),
			'temporary_sync_failed' => __( 'Could not synchronize the edited WordPress configuration.', 'ran-booster' ),
			'temporary_readback_failed' => __( 'The edited WordPress configuration failed its read-back check.', 'ran-booster' ),
			'temporary_metadata_invalid' => __( 'The edited WordPress configuration metadata could not be verified.', 'ran-booster' ),
			'replace_failed' => __( 'Could not atomically replace the WordPress configuration.', 'ran-booster' ),
			'replacement_readback_failed' => __( 'The installed WordPress configuration failed verification.', 'ran-booster' ),
			'filesystem_failure' => __( 'The WordPress configuration could not be updated safely.', 'ran-booster' ),
			'config_parse_failed' => __( 'The WordPress configuration does not parse as supported PHP.', 'ran-booster' ),
			'line_endings_unsupported' => __( 'The WordPress configuration uses unsupported line endings.', 'ran-booster' ),
			'lock_invalid' => __( 'The WordPress configuration edit lock is not safe.', 'ran-booster' ),
			'temporary_write_failed' => __( 'Could not write the complete edited WordPress configuration.', 'ran-booster' ),
			'temporary_file_invalid' => __( 'The temporary WordPress configuration is not safe.', 'ran-booster' ),
			'lock_open_failed' => __( 'Could not open the WordPress configuration edit lock.', 'ran-booster' ),
			'temporary_create_failed' => __( 'Could not create a private temporary WordPress configuration.', 'ran-booster' ),
			default => __( 'The WordPress configuration could not be updated safely.', 'ran-booster' ),
		};
	}
}
