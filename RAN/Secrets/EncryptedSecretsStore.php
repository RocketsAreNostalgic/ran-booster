<?php
/**
 * Lock-protected encrypted secrets document repository, recovery reset, and uninstall deletion.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Secrets;

use RAN\Settings\GeneralPreferenceStore;

// Native local filesystem operations are required to verify inode, lock and atomic-replacement semantics.

/**
 * Lock-protected encrypted secrets document repository, recovery reset and uninstall deletion.
 *
 * @internal Core encrypted storage collaborator owned by SecretsFile.
 * @phpstan-import-type SecretsDocument from SecretsDocumentCodec
 */
final class EncryptedSecretsStore {

	public const int STALE_TEMP_TTL_SECONDS  = 300;
	private const array AUTOMATIC_DENY_STUBS = array(
		'.htaccess' => "Require all denied\n",
		'index.php' => "<?php\n// Silence is golden.\n",
	);

	/**
	 * @param \Closure(string, int): bool             $change_permissions
	 * @param \Closure(string, string): bool          $replace_file
	 * @param \Closure(string): bool                  $remove_file
	 * @param \Closure(resource, string): (int|false) $write_handle
	 * @param \Closure(): ?int                        $effective_user_id
	 */
	public function __construct(
		private readonly ?string $path,
		private readonly bool $validate_configured_path,
		private readonly SiteKeyStore $key_store,
		private readonly EncryptedSecretsEnvelopeCodec $codec,
		private readonly PrivateLocationCandidateResolver $location_resolver,
		private readonly SecretsRuntimeAvailability $availability,
		private readonly SecretsDocumentCodec $documents,
		private readonly \Closure $change_permissions,
		private readonly \Closure $replace_file,
		private readonly \Closure $remove_file,
		private readonly \Closure $write_handle,
		private readonly \Closure $effective_user_id
	) {
	}

	public function with_path( string $path ): self {
		return new self(
			$path,
			false,
			$this->key_store,
			$this->codec,
			$this->location_resolver,
			$this->availability,
			$this->documents,
			$this->change_permissions,
			$this->replace_file,
			$this->remove_file,
			$this->write_handle,
			$this->effective_user_id
		);
	}

	public function verify_and_secure(): bool {
		if ( ! $this->availability->is_available() || ! $this->has_managed_material() ) {
			return false;
		}

		return $this->inspect_locked_storage( LOCK_EX, true, true );
	}

	public function assert_managed_storage_ready(): void {
		$this->assert_available();
		$this->assert_configured_location();
		$this->file_document();
	}

	/**
	 * Verify encrypted storage health under a shared read lock and optionally report site-origin mismatch.
	 *
	 * @param bool|null $site_origin_mismatch Set true only when a recorded site_origin differs from this site's normalized address.
	 * @param-out bool  $site_origin_mismatch
	 */
	public function has_healthy_managed_storage( ?bool &$site_origin_mismatch = null ): bool {
		$site_origin_mismatch = false;
		$this->assert_available();
		$this->assert_configured_location();

		return $this->has_managed_material( false )
			&& $this->inspect_locked_storage( LOCK_SH, false, false, $site_origin_mismatch );
	}

	/**
	 * Record the current site address in an existing encrypted secrets file without creating new storage.
	 */
	public function confirm_site_origin( string $origin ): bool {
		$this->assert_available();
		$this->assert_configured_location();
		if ( '' === $origin || ! $this->has_managed_material( false ) ) {
			return false;
		}

		return $this->mutate(
			function ( #[\SensitiveParameter] array $document ) use ( $origin ): array {
				if ( ! $this->has_file() ) {
					return array( $document, false, false );
				}
				$changed                              = ! isset( $document[ SecretsFile::SITE_ORIGIN ] ) || ! hash_equals( $document[ SecretsFile::SITE_ORIGIN ], $origin );
				$document[ SecretsFile::SITE_ORIGIN ] = $origin;

				return array( $document, true, $changed );
			}
		);
	}

	/** Report whether a site encryption key already exists in the database without repairing autoload. */
	public function has_site_key(): bool {
		return null !== $this->load_key( false );
	}

	public function can_reset_orphaned_key_at( string $expected_path ): bool {
		return $this->can_recover_from_missing_ciphertext_at( $expected_path )
			&& null !== $this->load_key( false );
	}

	public function can_recover_from_missing_ciphertext_at( string $expected_path ): bool {
		if ( ! $this->matches_expected_path( $expected_path ) ) {
			return false;
		}
		$this->assert_configured_location();
		if ( $this->has_file() ) {
			return false;
		}

		$lock = $this->lock_path();
		if ( ! self::path_present( $lock ) ) {
			return true;
		}

		return $this->with_lock( LOCK_SH, false, fn (): bool => ! $this->has_file() );
	}

	public function reset_orphaned_key_at( string $expected_path ): void {
		$this->matches_expected_path( $expected_path, true );
		$lock = $this->lock_path();
		$this->with_lock(
			LOCK_EX,
			! self::path_present( $lock ),
			function (): void {
				$key = $this->load_key( false );
				if ( null === $key || $this->has_file() ) {
					throw $this->unavailable( 'The encrypted Booster secrets state changed before reset.' );
				}

				$this->delete_exact_key( $key );
				$this->sweep_configured_temporaries();
			}
		);
	}

	public function can_reset_orphaned_ciphertext_at( string $expected_path ): bool {
		if ( ! $this->matches_expected_path( $expected_path ) ) {
			return false;
		}
		$this->assert_configured_location();
		if ( null !== $this->load_key( false ) || ! $this->has_file() ) {
			return false;
		}

		return $this->with_lock(
			LOCK_SH,
			false,
			function (): bool {
				if ( null !== $this->load_key( false ) || ! $this->has_file() ) {
					return false;
				}
				$this->deletable_file_stat( (string) $this->path, 'encrypted Booster secrets file' );

				return true;
			}
		);
	}

	public function reset_orphaned_ciphertext_at( string $expected_path ): void {
		$this->matches_expected_path( $expected_path, true );
		$this->with_lock(
			LOCK_EX,
			false,
			function (): void {
				if ( null !== $this->load_key( false ) || ! $this->has_file() ) {
					throw $this->unavailable( 'The encrypted Booster secrets state changed before reset.' );
				}

				$ciphertext = $this->deletable_file_stat( (string) $this->path, 'encrypted Booster secrets file' );
				$this->delete_exact_file( (string) $this->path, $ciphertext, 'Could not remove the orphaned encrypted Booster secrets file safely.' );
				$this->sweep_configured_temporaries();
			}
		);
	}

	public function assert_managed_storage_deletable(): void {
		$has_lock = $this->deletion_lock_state( true );
		if ( null === $has_lock ) {
			return;
		}
		if ( ! $has_lock ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'The encrypted Booster secrets store is incomplete because its lock is missing.', SecretsStorageUnavailable::REASON_LOCK_MISSING );
		}

		$this->with_lock(
			LOCK_SH,
			false,
			function ( mixed $lock ): void {
				$key      = $this->load_key( false );
				$has_file = $this->has_file();
				if ( ( null !== $key ) !== $has_file ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Component presence selects one fixed pathless failure.
					throw $this->incomplete_store( $has_file );
				}
				if ( $has_file ) {
					$this->deletable_file_stat( (string) $this->path, 'encrypted Booster secrets file' );
					$this->read_encrypted_document( (string) $key );
				}

				self::assert_handle_matches_path( $lock, $this->lock_path(), 'secrets lock' );
			}
		);
	}

	/**
	 * Remove this site's Booster-managed secrets files, key and temporary files; optionally cleans up its empty automatic .ran-booster/ leaf and root.
	 */
	public function delete_managed_storage( bool $remove_automatic_storage = false ): void {
		$this->assert_managed_storage_deletable();
		$has_lock = $this->deletion_lock_state( false );
		if ( ! is_string( $this->path ) || '' === $this->path ) {
			return;
		}
		if ( false === $has_lock ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'The encrypted Booster secrets store is incomplete because its lock is missing.', SecretsStorageUnavailable::REASON_LOCK_MISSING );
		}

		$directory = dirname( $this->path );
		clearstatcache( true, $directory );
		if ( null === $has_lock && ! self::path_present( $directory ) ) {
			if ( $remove_automatic_storage ) {
				$this->remove_empty_automatic_storage_tree( $this->path );
			}

			return;
		}

		$expected_dir_stat = self::verified_private_directory_stat( $directory, $this->effective_user_id, false );
		if ( null === $expected_dir_stat ) {
			throw $this->unavailable( 'The encrypted Booster secrets directory is not secure and writable.' );
		}

		$this->with_lock(
			LOCK_EX,
			null === $has_lock,
			function ( mixed $lock ) use ( $remove_automatic_storage, $expected_dir_stat ): void {
				$directory = dirname( (string) $this->path );
				$dir_stat  = self::verified_private_directory_stat( $directory, $this->effective_user_id, false );
				if ( null === $dir_stat ) {
					throw $this->unavailable( 'The encrypted Booster secrets directory is not secure and writable.' );
				}
				if ( ! PosixLockedFile::same_inode( $expected_dir_stat, $dir_stat ) ) {
					throw $this->unavailable( 'The encrypted Booster secrets directory changed before removal.' );
				}

				$key      = $this->load_key( false );
				$has_file = $this->has_file();
				if ( ( null !== $key ) !== $has_file ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Component presence selects one fixed pathless failure.
					throw $this->incomplete_store( $has_file );
				}
				$authenticated = null;
				if ( $has_file ) {
					$this->assert_available();
					$authenticated = $this->deletable_file_stat( (string) $this->path, 'encrypted Booster secrets file' );
					$this->read_encrypted_document( (string) $key );
				}
				if ( ! $this->sweep_configured_temporaries( 0 ) ) {
					throw $this->unavailable( 'Could not remove temporary encrypted Booster secrets files safely.' );
				}
				if ( null !== $authenticated ) {
					$this->delete_exact_file( (string) $this->path, $authenticated, 'Could not remove the encrypted Booster secrets file safely.' );
				}
				if ( null !== $key ) {
					$this->delete_managed_key( $key );
				}

				$lock_path = $this->lock_path();
				if ( ! self::unlink_verified_lock( $lock, $lock_path, $this->remove_file ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
					throw $this->unavailable( 'Could not remove the encrypted Booster secrets lock safely.', SecretsStorageUnavailable::REASON_LOCK_UNUSABLE );
				}

				if ( $remove_automatic_storage ) {
					$this->remove_empty_automatic_storage_tree( (string) $this->path, $dir_stat );
				}
			}
		);
	}

	/** @return SecretsDocument */
	public function file_document(): array {
		$this->assert_available();
		if ( ! $this->has_managed_material() ) {
			return $this->documents->empty_document();
		}

		return $this->with_lock(
			LOCK_SH,
			false,
			fn (): array => $this->document_for_locked_state( $this->load_key(), $this->has_file() )
		);
	}

	/**
	 * @template TResult
	 * @param callable(SecretsDocument): array{0: SecretsDocument, 1: TResult, 2?: bool} $mutation
	 * @return TResult
	 */
	public function mutate( #[\SensitiveParameter] callable $mutation, bool $record_site_origin_if_missing = false ): mixed {
		$this->assert_configured_location();

		return $this->with_lock(
			LOCK_EX,
			true,
			function () use ( $mutation, $record_site_origin_if_missing ): mixed {
				$key                     = $this->load_key();
				$has_file                = $this->has_file();
				$document                = $this->document_for_locked_state( $key, $has_file );
				$mutation_result         = $mutation( $document );
				list($document, $result) = $mutation_result;
				$write                   = array_key_exists( 2, $mutation_result ) ? $mutation_result[2] : true;

				if ( $write ) {
					if ( $record_site_origin_if_missing && ! isset( $document[ SecretsFile::SITE_ORIGIN ] ) ) {
						$origin = GeneralPreferenceStore::site_address();
						if ( SecretsDocumentCodec::is_valid_site_origin( $origin ) ) {
							$document[ SecretsFile::SITE_ORIGIN ] = $origin;
						}
					}
					$document    = $this->documents->validate_canonical_document( $document );
					$key_created = false;
					if ( null === $key ) {
						$key_result  = $this->load_or_create_key();
						$key         = $key_result['key'];
						$key_created = $key_result['created'];
					}

					try {
						$this->write_canonical_file( $document, $key );
					} catch ( \Throwable $failure ) {
						if ( $key_created && ! $has_file && ! $this->has_file() ) {
							$this->delete_exact_key( $key );
						}
						throw $failure;
					}
					$this->sweep_configured_temporaries();
				}

				return $result;
			}
		);
	}

	public function assert_available(): void {
		if ( ! $this->availability->is_available() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Availability exposes one fixed, pathless operator message.
			throw $this->unavailable( $this->availability->message() );
		}
	}

	/** @phpstan-impure */
	public static function has_file_at( ?string $path ): bool {
		if ( ! is_string( $path ) || '' === $path || ! self::path_present( $path ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed targets fail closed without emitting path-bearing lstat warnings.
		$stat = @lstat( $path );
		if ( false === $stat || 0100000 !== ( $stat['mode'] & 0170000 ) || 1 !== $stat['nlink'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw new SecretsStorageUnavailable( 'Refusing to use an invalid encrypted Booster secrets file.', SecretsStorageUnavailable::REASON_FILE_UNUSABLE );
		}

		return true;
	}

	/** @param resource $handle */
	public static function assert_handle_matches_path( mixed $handle, string $path, string $label ): void {
		if ( ! PosixLockedFile::handle_matches_path( $handle, $path ) ) {
			$reason = 'secrets lock' === $label
				? SecretsStorageUnavailable::REASON_LOCK_UNUSABLE
				: SecretsStorageUnavailable::REASON_FILE_UNUSABLE;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal filesystem labels are fixed at each call site.
			throw new SecretsStorageUnavailable( sprintf( 'Refusing to use an invalid encrypted Booster %s.', $label ), $reason );
		}
	}

	public static function managed_files_are_absent( string $path ): bool {
		clearstatcache( true );
		$directory = dirname( $path );
		$names     = array( basename( $path ), basename( $path ) . '.lock' );
		while ( ! self::path_present( $directory ) ) {
			$parent = dirname( $directory );
			if ( $parent === $directory ) {
				return false;
			}
			$names     = array( basename( $directory ) );
			$directory = $parent;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted directories fail closed without emitting path-bearing warnings.
		if ( @is_link( $directory ) || ! @is_dir( $directory ) || @realpath( $directory ) !== $directory || ! @is_executable( $directory ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed enumeration is an indeterminate read, handled below without leaking a path.
		$entries = @scandir( $directory );

		return false !== $entries
			&& array() === array_intersect( array_map( 'strtolower', $names ), array_map( 'strtolower', $entries ) );
	}

	/**
	 * @param \Closure(string, int): bool             $change_permissions
	 * @param \Closure(resource, string): (int|false) $write_handle
	 * @param \Closure(string, string): bool          $replace_file
	 * @param \Closure(): ?int                        $effective_user_id
	 */
	public static function replace_ciphertext_at(
		string $path,
		#[\SensitiveParameter] string $contents,
		\Closure $change_permissions,
		\Closure $write_handle,
		\Closure $replace_file,
		\Closure $effective_user_id
	): void {
		error_clear_last();
		$created = PosixLockedFile::create_exclusive_temporary( dirname( $path ), '.ran-booster-' );
		if ( null === $created ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless message and closed POSIX cause token.
			throw new SecretsStorageUnavailable( 'Could not create a temporary encrypted Booster secrets file.', SecretsStorageUnavailable::REASON_GENERIC, self::last_native_cause() );
		}
		list( $temporary, $handle ) = $created;

		try {
			try {
				error_clear_last();
				if ( ! $change_permissions( $temporary, 0600 ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless message and closed POSIX cause token.
					throw new SecretsStorageUnavailable( 'Could not secure the temporary encrypted Booster secrets file.', SecretsStorageUnavailable::REASON_GENERIC, self::last_native_cause() );
				}
				self::assert_handle_matches_path( $handle, $temporary, 'temporary secrets file' );
				$stat = fstat( $handle );
				if ( false === $stat || 0600 !== ( $stat['mode'] & 0777 ) || ! PosixLockedFile::owned_by_process( $stat, false, $effective_user_id() ) ) {
					throw new SecretsStorageUnavailable( 'Could not verify the temporary encrypted Booster secrets file.' );
				}
				error_clear_last();
				if ( ! PosixLockedFile::write_all( $handle, $contents, $write_handle )
					|| ! fflush( $handle )
					|| ( function_exists( 'fsync' ) && ! fsync( $handle ) )
				) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless message and closed POSIX cause token.
					throw new SecretsStorageUnavailable( 'Could not write the temporary encrypted Booster secrets file.', SecretsStorageUnavailable::REASON_GENERIC, self::last_native_cause() );
				}
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native handle acquired for atomic local replacement.
				fclose( $handle );
			}

			error_clear_last();
			if ( ! $replace_file( $temporary, $path ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless message and closed POSIX cause token.
				throw new SecretsStorageUnavailable( 'Could not replace the encrypted Booster secrets file.', SecretsStorageUnavailable::REASON_GENERIC, self::last_native_cause() );
			}
			$temporary = '';
		} finally {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Temporary cleanup probe fails closed without emitting path-bearing warnings.
			if ( '' !== $temporary && ( @is_file( $temporary ) || @is_link( $temporary ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Clean up only the same-directory temporary entry owned by this failed native replacement transaction without leaking paths if raced.
				@unlink( $temporary );
			}
		}
	}

	/**
	 * Sweep stale Booster crash-temporary files (.ran-booster-<24-hex>) inside a verified 0700 private directory.
	 *
	 * Skips fresh files (when $min_age_seconds > 0), symlinks, hard links, directories, foreign-owned files,
	 * unexpected permission bits (special, execute, read-only or group/world-writable modes — accepting 0600
	 * plus pre-chmod crash modes 0640/0644 under umask 0022/0027/0077) and unrelated names.
	 *
	 * @param (\Closure(string): bool)|null $remove_file
	 * @param (\Closure(): ?int)|null       $effective_user_id
	 */
	private static function sweep_temporary_files_in(
		string $directory,
		int $min_age_seconds = self::STALE_TEMP_TTL_SECONDS,
		?\Closure $remove_file = null,
		?\Closure $effective_user_id = null
	): bool {
		if ( ! PosixLockedFile::is_absolute_canonical_path( $directory )
			|| null === self::verified_private_directory_stat( $directory, $effective_user_id, false )
		) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failed directory enumeration skips best-effort temp cleanup without leaking paths.
		$entries = @scandir( $directory );
		if ( false === $entries ) {
			return false;
		}

		$uid         = null !== $effective_user_id ? $effective_user_id() : null;
		$cutoff      = $min_age_seconds > 0 ? time() - $min_age_seconds : null;
		$all_removed = true;
		foreach ( $entries as $entry ) {
			if ( 1 !== preg_match( '/\A\.ran-booster-[0-9a-f]{24}\z/', $entry ) ) {
				continue;
			}
			$candidate = $directory . '/' . $entry;
			clearstatcache( true, $candidate );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing, restricted, or concurrently removed temporary candidates skip cleanly without emitting path-bearing warnings.
			if ( @is_link( $candidate ) || ! @file_exists( $candidate ) ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrent removal during sweep skips the entry without leaking paths.
			$stat = @lstat( $candidate );
			if ( false === $stat
				|| ! PosixLockedFile::is_regular_single_link( $stat )
				|| ! in_array( $stat['mode'] & 07777, array( 0600, 0640, 0644 ), true )
				|| ! PosixLockedFile::owned_by_process( $stat, false, $uid )
			) {
				continue;
			}
			if ( null !== $cutoff && $stat['mtime'] > $cutoff ) {
				continue;
			}
			if ( ! PosixLockedFile::unlink_exact( $candidate, $stat, $remove_file ) ) {
				$all_removed = false;
			}
		}

		return $all_removed;
	}

	/**
	 * Remove a vacated automatic .ran-booster/ leaf after recovery retargeting under that leaf's own LOCK_EX.
	 *
	 * Re-verifies directory identity and ciphertext absence under the vacated leaf's lock before sweeping
	 * verified crash temporary files, unlinking the lock and removing the empty leaf directory.
	 *
	 * @internal Shared leaf-custody cleanup called by SecretsStorageProvisioner after recovery retargeting.
	 * @param (\Closure(string): bool)|null $remove_file
	 * @param (\Closure(): ?int)|null       $effective_user_id
	 */
	public static function cleanup_vacated_automatic_leaf(
		string $superseded_path,
		string $adopted_path,
		string $expected_base,
		?\Closure $remove_file = null,
		?\Closure $effective_user_id = null
	): void {
		$base         = self::automatic_storage_base_for( $superseded_path );
		$adopted_base = self::automatic_storage_base_for( $adopted_path );
		if ( null === $base
			|| null === $adopted_base
			|| ! hash_equals( $expected_base, $base )
			|| ! hash_equals( $base, $adopted_base )
		) {
			return;
		}

		$leaf = dirname( $superseded_path );
		if ( dirname( $adopted_path ) === $leaf || dirname( $leaf ) !== $base ) {
			return;
		}

		$leaf_stat = self::verified_private_directory_stat( $leaf, $effective_user_id, true );
		if ( null === $leaf_stat || self::path_present( $superseded_path ) ) {
			return;
		}

		$lock_path = $superseded_path . '.lock';
		self::with_locked_path(
			$lock_path,
			$superseded_path,
			LOCK_EX,
			true,
			static function ( mixed $lock ) use ( $superseded_path, $leaf, $leaf_stat, $lock_path, $remove_file, $effective_user_id ): void {
				$current_leaf_stat = self::verified_private_directory_stat( $leaf, $effective_user_id, true );
				if ( null === $current_leaf_stat || ! PosixLockedFile::same_inode( $leaf_stat, $current_leaf_stat ) ) {
					return;
				}
				clearstatcache( true, $superseded_path );
				if ( self::path_present( $superseded_path ) ) {
					return;
				}

				if ( ! self::sweep_temporary_files_in( $leaf, 0, $remove_file, $effective_user_id ) ) {
					return;
				}

				if ( ! self::unlink_verified_lock( $lock, $lock_path, $remove_file ) ) {
					return;
				}

				self::remove_directory_if_empty( $leaf, $current_leaf_stat );
			},
			null,
			$effective_user_id,
			$remove_file
		);
	}

	/**
	 * @param LOCK_EX|LOCK_SH $operation
	 * @param bool|null       $site_origin_mismatch
	 * @param-out bool        $site_origin_mismatch
	 */
	private function inspect_locked_storage( int $operation, bool $repair_autoload, bool $repair_permissions, ?bool &$site_origin_mismatch = null ): bool {
		$site_origin_mismatch = false;

		return $this->with_lock(
			$operation,
			false,
			function () use ( $operation, $repair_autoload, $repair_permissions, &$site_origin_mismatch ): bool {
				$key      = $this->load_key( $repair_autoload );
				$has_file = $this->has_file();
				if ( null === $key && ! $has_file ) {
					if ( LOCK_EX === $operation ) {
						$this->sweep_configured_temporaries();
					}

					return false;
				}
				if ( null === $key || ! $has_file ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Component presence selects one fixed pathless failure.
					throw $this->incomplete_store( $has_file );
				}

				$changed              = $repair_permissions ? $this->secure_existing_file() : true;
				$document             = $this->read_encrypted_document( $key );
				$site_origin_mismatch = self::document_has_site_origin_mismatch( $document );
				if ( LOCK_EX === $operation ) {
					$this->sweep_configured_temporaries();
				}

				return $changed;
			}
		);
	}

	/**
	 * Compare any recorded site_origin against this site's normalized address without exposing the stored value.
	 *
	 * @param SecretsDocument $document
	 */
	private static function document_has_site_origin_mismatch( #[\SensitiveParameter] array $document ): bool {
		$recorded = $document[ SecretsFile::SITE_ORIGIN ] ?? null;
		$current  = is_string( $recorded ) && '' !== $recorded ? GeneralPreferenceStore::site_address() : '';

		return '' !== $current && is_string( $recorded ) && ! hash_equals( $recorded, $current );
	}

	private function sweep_configured_temporaries( int $min_age_seconds = self::STALE_TEMP_TTL_SECONDS ): bool {
		if ( ! is_string( $this->path ) || '' === $this->path ) {
			return true;
		}

		return self::sweep_temporary_files_in( dirname( $this->path ), $min_age_seconds, $this->remove_file, $this->effective_user_id );
	}

	private function matches_expected_path( string $expected_path, bool $throw_on_mismatch = false ): bool {
		$this->assert_available();
		if ( is_string( $this->path ) && hash_equals( $this->path, $expected_path ) ) {
			return true;
		}
		if ( $throw_on_mismatch ) {
			throw $this->unavailable( 'The encrypted Booster secrets path changed before reset.' );
		}

		return false;
	}

	private function deletion_lock_state( bool $always_assert_available ): ?bool {
		$key  = $this->load_key( false );
		$path = $this->path;
		if ( ! is_string( $path ) || '' === $path ) {
			if ( null === $key ) {
				return null;
			}
			throw $this->path_not_configured();
		}

		$has_file  = $this->has_file();
		$lock_path = $this->lock_path();
		$has_lock  = self::path_present( $lock_path );
		if ( ! $has_file && null === $key && ! $has_lock ) {
			$this->assert_managed_files_absent( $path );

			return null;
		}
		if ( $always_assert_available || $has_file ) {
			$this->assert_available();
		}
		$this->assert_configured_location();

		return $has_lock;
	}

	/** @param array{dev:int,ino:int,mode:int,uid:int,nlink:int} $expected */
	private function delete_exact_file( string $path, array $expected, string $message ): void {
		if ( ! PosixLockedFile::unlink_exact( $path, $expected, $this->remove_file ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal filesystem failure messages are fixed at each call site.
			throw $this->unavailable( $message );
		}
	}

	/** @phpstan-impure */
	private function has_file(): bool {
		return self::has_file_at( $this->path );
	}

	private function has_managed_material( bool $repair_autoload = true ): bool {
		if ( ! is_string( $this->path ) || '' === $this->path ) {
			if ( null !== $this->load_key( $repair_autoload ) ) {
				throw $this->path_not_configured();
			}

			return false;
		}

		$has_file  = $this->has_file();
		$lock      = $this->lock_path();
		$lock_stat = self::lstat_if_present( $lock );
		if ( false !== $lock_stat && ( 0100000 !== ( $lock_stat['mode'] & 0170000 ) || 1 !== $lock_stat['nlink'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'Refusing to use an invalid encrypted Booster secrets lock.', SecretsStorageUnavailable::REASON_LOCK_UNUSABLE );
		}
		if ( false !== $lock_stat ) {
			return true;
		}

		if ( $has_file || null !== $this->load_key( $repair_autoload ) ) {
			$lock_stat = self::lstat_if_present( $lock );
			if ( false !== $lock_stat && 0100000 === ( $lock_stat['mode'] & 0170000 ) && 1 === $lock_stat['nlink'] ) {
				return true;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'The encrypted Booster secrets store is missing its lock.', SecretsStorageUnavailable::REASON_LOCK_MISSING );
		}

		return false;
	}

	/** @return SecretsDocument */
	private function document_for_locked_state( #[\SensitiveParameter] ?string $key, bool $has_file ): array {
		if ( null === $key && ! $has_file ) {
			return $this->documents->empty_document();
		}
		if ( null === $key || ! $has_file ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Component presence selects one fixed pathless failure.
			throw $this->incomplete_store( $has_file );
		}

		return $this->read_encrypted_document( $key );
	}

	/** @return SecretsDocument */
	private function read_encrypted_document( #[\SensitiveParameter] string $key ): array {
		$envelope = $this->read_bounded_file();
		try {
			$plaintext = $this->codec->decrypt( $envelope, $key );
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'The encrypted Booster secrets document could not be authenticated.', SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED );
		}

		return $this->documents->decode_canonical_plaintext( $plaintext );
	}

	private function read_bounded_file(): string {
		if ( ! is_string( $this->path ) || '' === $this->path ) {
			throw $this->path_not_configured();
		}

		error_clear_last();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Native read handles permit bounded reads and handle/path inode validation without leaking paths if raced or unreadable.
		$handle = @fopen( $this->path, 'rb' );
		if ( false === $handle ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message, closed reason constant, and closed cause token; escaped at the admin boundary.
			throw $this->unavailable( 'The encrypted Booster secrets file is not readable.', SecretsStorageUnavailable::REASON_FILE_UNUSABLE, self::last_native_cause() );
		}

		try {
			self::assert_handle_matches_path( $handle, $this->path, 'secrets file' );
			$stat = fstat( $handle );
			if ( false === $stat
				|| 0600 !== ( $stat['mode'] & 0777 )
				|| $stat['size'] < 1
				|| $stat['size'] > EncryptedSecretsEnvelopeCodec::MAX_BYTES
				|| ! $this->owned_by_process( $stat )
			) {
				throw $this->unavailable( 'The encrypted Booster secrets file is not a secure bounded file.', SecretsStorageUnavailable::REASON_FILE_UNUSABLE );
			}

			error_clear_last();
			$contents = PosixLockedFile::read_bounded_handle( $handle, EncryptedSecretsEnvelopeCodec::MAX_BYTES, $stat['size'] );
			if ( null === $contents ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message, closed reason constant, and closed cause token; escaped at the admin boundary.
				throw $this->unavailable( 'The encrypted Booster secrets file could not be read safely.', SecretsStorageUnavailable::REASON_FILE_UNUSABLE, self::last_native_cause() );
			}

			return $contents;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native handle acquired for bounded reads.
			fclose( $handle );
		}
	}

	/**
	 * @template TResult
	 * @param LOCK_EX|LOCK_SH             $operation
	 * @param callable(resource): TResult $callback
	 * @return TResult
	 */
	private function with_lock( int $operation, bool $create, #[\SensitiveParameter] callable $callback ): mixed {
		$this->assert_configured_location();

		return self::with_locked_path(
			$this->lock_path(),
			$this->path,
			$operation,
			$create,
			$callback,
			$this->change_permissions,
			$this->effective_user_id,
			$this->remove_file
		);
	}

	/**
	 * Run $callback while holding a verified, non-symlink POSIX flock on $lock_path.
	 *
	 * When $create is true, exclusive creation ('x+b') runs under umask 0077 so the lock
	 * starts 0600 atomically and skips chmod(0600); chmod(0600) and LOCK_EX-guarded
	 * cleanup run only when a lock created by this call does not start 0600, while any
	 * pre-existing lock must already be 0600.
	 *
	 * @template TResult
	 * @param LOCK_EX|LOCK_SH                    $operation
	 * @param callable(resource): TResult        $callback
	 * @param (\Closure(string, int): bool)|null $change_permissions
	 * @param (\Closure(): ?int)|null            $effective_user_id
	 * @param (\Closure(string): bool)|null      $remove_file
	 * @return TResult
	 */
	private static function with_locked_path(
		string $lock_path,
		string $store_path,
		int $operation,
		bool $create,
		#[\SensitiveParameter] callable $callback,
		?\Closure $change_permissions = null,
		?\Closure $effective_user_id = null,
		?\Closure $remove_file = null
	): mixed {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink check fails closed without emitting path-bearing warnings under open_basedir.
		if ( @is_link( $lock_path ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw new SecretsStorageUnavailable( 'Refusing to use an invalid encrypted Booster secrets lock.', SecretsStorageUnavailable::REASON_LOCK_UNUSABLE );
		}

		$created = false;
		$lock    = false;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Existence probe stays silent under open_basedir before exclusive creation.
		if ( $create && ! @file_exists( $lock_path ) ) {
			$previous_umask = umask( 0077 );
			try {
				error_clear_last();
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Exclusive creation never follows symlinks and distinguishes newly created locks from concurrent existing locks.
				$lock = @fopen( $lock_path, 'x+b' );
			} finally {
				umask( $previous_umask );
			}
			$created = false !== $lock;
		}
		if ( false === $lock ) {
			error_clear_last();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- The lock requires a native handle for flock and fstat without truncating existing bytes or leaking paths on absence.
			$lock = @fopen( $lock_path, 'r+b' );
		}
		if ( false === $lock ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message, closed reason constant, and closed cause token; escaped at the admin boundary.
			throw new SecretsStorageUnavailable( 'Could not open the encrypted Booster secrets lock.', SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, self::last_native_cause() );
		}

		$uid = null !== $effective_user_id ? $effective_user_id() : null;
		try {
			self::assert_handle_matches_path( $lock, $lock_path, 'secrets lock' );
			$lock_stat = fstat( $lock );
			if ( false === $lock_stat ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
				throw new SecretsStorageUnavailable( 'Could not inspect the encrypted Booster secrets lock.', SecretsStorageUnavailable::REASON_LOCK_UNUSABLE );
			}
			$needs_chmod = $created
				&& PosixLockedFile::is_regular_single_link( $lock_stat )
				&& PosixLockedFile::owned_by_process( $lock_stat, false, $uid )
				&& 0600 !== ( $lock_stat['mode'] & 07777 );
			$chmod_cause = null;
			if ( $needs_chmod ) {
				error_clear_last();
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged -- Repair a newly created lock only when umask 0077 did not yield 0600 without leaking paths if raced.
				$secured     = null !== $change_permissions ? $change_permissions( $lock_path, 0600 ) : @chmod( $lock_path, 0600 );
				$chmod_cause = $secured ? null : self::last_native_cause();
				$lock_stat   = $secured ? fstat( $lock ) : false;
			}
			if ( false === $lock_stat
				|| ! PosixLockedFile::is_regular_single_link( $lock_stat )
				|| 0600 !== ( $lock_stat['mode'] & 07777 )
				|| ! PosixLockedFile::owned_by_process( $lock_stat, false, $uid )
			) {
				if ( $needs_chmod ) {
					self::cleanup_unsecured_created_lock( $lock, $lock_path, $store_path, $uid, $remove_file );
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message, closed reason constant, and closed cause token; escaped at the admin boundary.
				throw new SecretsStorageUnavailable( 'Could not secure the encrypted Booster secrets lock.', SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, $chmod_cause );
			}
			error_clear_last();
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Capture flock() failure without emitting path-bearing warnings.
			if ( ! @flock( $lock, $operation ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message, closed reason constant, and closed flock cause token; escaped at the admin boundary.
				throw new SecretsStorageUnavailable( 'Could not lock the encrypted Booster secrets store.', SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, SecretsStorageUnavailable::CAUSE_FLOCK_FAILED );
			}
			self::assert_handle_matches_path( $lock, $lock_path, 'secrets lock' );

			return $callback( $lock );
		} finally {
			flock( $lock, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native handle acquired for exclusive or shared locking.
			fclose( $lock );
		}
	}

	/**
	 * Unlink a newly created non-0600 lock only while holding LOCK_EX on its exact inode with no ciphertext present.
	 *
	 * @param resource                      $lock
	 * @param (\Closure(string): bool)|null $remove_file
	 */
	private static function cleanup_unsecured_created_lock(
		mixed $lock,
		string $lock_path,
		string $store_path,
		?int $uid,
		?\Closure $remove_file
	): void {
		if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			return;
		}
		clearstatcache( true, $store_path );
		if ( self::path_present( $store_path ) ) {
			return;
		}
		if ( ! PosixLockedFile::handle_matches_path( $lock, $lock_path, true, false, $uid ) ) {
			return;
		}
		$current_stat = fstat( $lock );
		if ( false === $current_stat || 0600 === ( $current_stat['mode'] & 07777 ) ) {
			return;
		}
		PosixLockedFile::unlink_exact( $lock_path, $current_stat, $remove_file );
	}

	/** @phpstan-assert non-empty-string $this->path */
	private function assert_configured_location(): void {
		if ( ! is_string( $this->path ) || '' === $this->path ) {
			throw $this->path_not_configured();
		}
		if ( ! PosixLockedFile::is_absolute_canonical_path( $this->path ) ) {
			throw $this->unavailable( 'The encrypted Booster secrets path is invalid.' );
		}
		if ( $this->validate_configured_path && ! $this->configured_location_is_private() ) {
			throw $this->unavailable( 'The configured encrypted Booster secrets path is not a verified private location.' );
		}

		$directory = dirname( $this->path );
		error_clear_last();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed directories fail closed without emitting path-bearing lstat warnings.
		$stat = @lstat( $directory );
		if ( false === $stat
			|| 0040000 !== ( $stat['mode'] & 0170000 )
			|| 0700 !== ( $stat['mode'] & 0777 )
			|| ! $this->owned_by_process( $stat )
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable or open_basedir-restricted directories fail closed without emitting path-bearing warnings.
			|| ! @is_readable( $directory )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- The private local storage boundary checks actual PHP-process writability alongside canonical path and inode checks without emitting path-bearing warnings.
			|| ! @is_writable( $directory )
		) {
			$cause = false === $stat ? self::last_native_cause() : null;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless message and closed POSIX cause token.
			throw $this->unavailable( 'The encrypted Booster secrets directory is not secure and writable.', SecretsStorageUnavailable::REASON_GENERIC, $cause );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink check fails closed without emitting path-bearing warnings under open_basedir.
		if ( @is_link( $this->path ) ) {
			throw $this->unavailable( 'Refusing to write an encrypted Booster secrets file through a symbolic link.' );
		}
	}

	/**
	 * Check whether the configured secrets path passes private-location policy for its provenance.
	 */
	private function configured_location_is_private(): bool {
		$wordpress_root = defined( 'ABSPATH' ) && is_string( constant( 'ABSPATH' ) ) ? ABSPATH : '';
		$content_dir    = defined( 'WP_CONTENT_DIR' ) && is_string( constant( 'WP_CONTENT_DIR' ) ) ? WP_CONTENT_DIR : '';
		$plugins_dir    = defined( 'WP_PLUGIN_DIR' ) && is_string( constant( 'WP_PLUGIN_DIR' ) ) ? constant( 'WP_PLUGIN_DIR' ) : null;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted WP_PLUGIN_DIR values fall back cleanly without emitting path-bearing warnings.
		$plugins_real = is_string( $plugins_dir ) && '' !== trim( $plugins_dir ) ? @realpath( $plugins_dir ) : false;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted WP_PLUGIN_DIR directories fall back cleanly without emitting path-bearing warnings.
		$extra_boundaries = false !== $plugins_real && @is_dir( $plugins_real ) ? array( $plugins_real ) : array();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unresolvable or open_basedir-restricted plugin paths fail closed without emitting path-bearing warnings.
		$plugin_dir         = @realpath( dirname( __DIR__, 2 ) );
		$document_root      = $_SERVER['DOCUMENT_ROOT'] ?? null;
		$provisioner        = new SecretsStorageProvisioner();
		$facts              = $provisioner->configuration_facts();
		$source             = null !== $facts && $facts['path'] === $this->path ? $facts['source'] : null;
		$verified_automatic = SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC === $source
			&& $provisioner->has_verified_automatic_definition( (string) $this->path );

		return false !== $plugin_dir
			&& $this->location_resolver->validate_configured(
				(string) $this->path,
				$wordpress_root,
				$content_dir,
				$plugin_dir,
				is_string( $document_root ) && '' !== trim( $document_root ) ? $document_root : null,
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL === $source,
				$verified_automatic,
				$extra_boundaries
			);
	}

	private function secure_existing_file(): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted targets fail closed without emitting path-bearing warnings.
		if ( ! is_string( $this->path ) || ! @file_exists( $this->path ) ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink and file checks fail closed without emitting path-bearing warnings.
		if ( @is_link( $this->path ) || ! @is_file( $this->path ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'Refusing to secure an invalid encrypted Booster secrets file.', SecretsStorageUnavailable::REASON_FILE_UNUSABLE );
		}

		clearstatcache( true, $this->path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed targets fail closed without emitting path-bearing fileperms warnings.
		$perms = @fileperms( $this->path );
		if ( false !== $perms && 0600 === ( $perms & 0777 ) ) {
			return false;
		}
		if ( ! ( $this->change_permissions )( $this->path, 0600 ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'Could not secure the encrypted Booster secrets file.', SecretsStorageUnavailable::REASON_FILE_UNUSABLE );
		}
		clearstatcache( true, $this->path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed targets fail closed without emitting path-bearing fileperms warnings.
		$perms = @fileperms( $this->path );
		if ( false === $perms || 0600 !== ( $perms & 0777 ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'Could not secure the encrypted Booster secrets file.', SecretsStorageUnavailable::REASON_FILE_UNUSABLE );
		}

		return true;
	}

	/** @param array<string, mixed> $document */
	private function write_canonical_file( #[\SensitiveParameter] array $document, #[\SensitiveParameter] string $key ): void {
		$this->assert_configured_location();
		$path              = $this->path;
		$previous_contents = $this->has_file() ? $this->read_bounded_file() : null;

		try {
			$contents = $this->codec->encrypt( $this->documents->encode_canonical( $document ), $key );
		} catch ( \Throwable ) {
			throw $this->unavailable( 'The Booster secrets document could not be encrypted.' );
		}

		$replacement_completed = false;
		try {
			self::replace_ciphertext_at( $path, $contents, $this->change_permissions, $this->write_handle, $this->replace_file, $this->effective_user_id );
			$replacement_completed = true;
			clearstatcache( true, $path );
			$this->read_encrypted_document( $key );
		} catch ( \Throwable $exception ) {
			if ( $replacement_completed ) {
				try {
					$this->restore_previous_ciphertext( $path, $previous_contents, $key );
				} catch ( \Throwable ) {
					throw $this->unavailable( 'The failed Booster secrets update could not restore the previous encrypted file.' );
				}
			}
			throw $exception;
		}
	}

	private function restore_previous_ciphertext( string $path, #[\SensitiveParameter] ?string $previous_contents, #[\SensitiveParameter] string $key ): void {
		if ( null !== $previous_contents ) {
			self::replace_ciphertext_at( $path, $previous_contents, $this->change_permissions, $this->write_handle, $this->replace_file, $this->effective_user_id );
			clearstatcache( true, $path );
			$this->read_encrypted_document( $key );
			return;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed targets fail closed without emitting path-bearing lstat warnings.
		$stat = @lstat( $path );
		if ( false === $stat
			|| 0100000 !== ( $stat['mode'] & 0170000 )
			|| 1 !== $stat['nlink']
			|| ! $this->owned_by_process( $stat )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Delete only the exact local storage entry after ownership, type and link checks without leaking paths if raced.
			|| ! @unlink( $path )
		) {
			throw $this->unavailable( 'Could not remove the failed encrypted Booster secrets file.' );
		}
		clearstatcache( true, $path );
	}

	private function assert_managed_files_absent( string $path ): void {
		$directory = dirname( $path );
		if ( self::path_present( $directory ) ) {
			$this->assert_configured_location();
		}
		if ( ! self::managed_files_are_absent( $path ) ) {
			throw $this->unavailable( 'The encrypted Booster secrets files could not be verified.' );
		}
	}

	/** @return array{dev:int,ino:int,mode:int,uid:int,nlink:int} */
	private function deletable_file_stat( string $path, string $label ): array {
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed targets fail closed without emitting path-bearing lstat warnings.
		$stat = @lstat( $path );
		if ( false === $stat || 0100000 !== ( $stat['mode'] & 0170000 ) || 1 !== $stat['nlink'] || 0600 !== ( $stat['mode'] & 0777 ) || ! $this->owned_by_process( $stat ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal filesystem labels are fixed at each call site.
			throw $this->unavailable( sprintf( 'Refusing to remove an invalid %s.', $label ), SecretsStorageUnavailable::REASON_FILE_UNUSABLE );
		}

		return $stat;
	}

	/** @param array<int|string, int> $stat */
	private function owned_by_process( array $stat ): bool {
		return PosixLockedFile::owned_by_process( $stat, false, ( $this->effective_user_id )() );
	}

	private function lock_path(): string {
		return (string) $this->path . '.lock';
	}

	private function incomplete_store( bool $has_file ): SecretsStorageUnavailable {
		if ( $has_file ) {
			return $this->unavailable( 'The encrypted Booster secrets store is incomplete: ran-booster-store.json exists but its database key is missing.', SecretsStorageUnavailable::REASON_KEY_MISSING );
		}

		return $this->unavailable( 'The encrypted Booster secrets store is incomplete: its database key exists but ran-booster-store.json is missing.', SecretsStorageUnavailable::REASON_FILE_MISSING );
	}

	/**
	 * Remove the verified empty active automatic leaf and, when only unmodified Booster deny stubs remain, the empty .ran-booster root.
	 *
	 * @param array{dev:int,ino:int}|null $expected_leaf_stat
	 */
	private function remove_empty_automatic_storage_tree( string $active_path, ?array $expected_leaf_stat = null ): void {
		$base = self::automatic_storage_base_for( $active_path );
		if ( null === $base ) {
			return;
		}
		$base_stat = self::verified_private_directory_stat( $base, $this->effective_user_id, true );
		if ( null === $base_stat ) {
			return;
		}

		$leaf = dirname( $active_path );
		if ( null !== $expected_leaf_stat && dirname( $leaf ) === $base ) {
			$leaf_stat = self::verified_private_directory_stat( $leaf, $this->effective_user_id, true );
			if ( null !== $leaf_stat && PosixLockedFile::same_inode( $expected_leaf_stat, $leaf_stat ) ) {
				self::remove_directory_if_empty( $leaf, $leaf_stat );
			}
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failed directory enumeration fails closed without removing the automatic root.
		$entries = @scandir( $base );
		if ( false === $entries ) {
			return;
		}

		$stub_stats = array();
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			if ( ! array_key_exists( $entry, self::AUTOMATIC_DENY_STUBS ) ) {
				return;
			}
			$stub_path = $base . '/' . $entry;
			$stub_stat = $this->verified_deny_stub_stat( $stub_path, self::AUTOMATIC_DENY_STUBS[ $entry ] );
			if ( null === $stub_stat ) {
				return;
			}
			$stub_stats[ $stub_path ] = $stub_stat;
		}

		foreach ( $stub_stats as $stub_path => $stub_stat ) {
			if ( ! PosixLockedFile::unlink_exact( $stub_path, $stub_stat, $this->remove_file ) ) {
				return;
			}
		}
		self::remove_directory_if_empty( $base, $base_stat );
	}

	/**
	 * Return the parent .ran-booster base directory for a canonical automatic storage path.
	 *
	 * @internal Shared by automatic storage cleanup and recovery provisioning.
	 */
	public static function automatic_storage_base_for( string $path ): ?string {
		if ( ! PosixLockedFile::is_absolute_canonical_path( $path ) || 'ran-booster-store.json' !== basename( $path ) ) {
			return null;
		}
		$leaf = dirname( $path );
		$base = dirname( $leaf );

		return PosixFilesystemProbe::is_managed_leaf_name( basename( $leaf ) ) && '.ran-booster' === basename( $base )
			? $base
			: null;
	}

	/**
	 * Verify $lock still matches $lock_path and unlink that exact inode.
	 *
	 * @param resource                      $lock
	 * @param (\Closure(string): bool)|null $remove_file
	 */
	private static function unlink_verified_lock( mixed $lock, string $lock_path, ?\Closure $remove_file ): bool {
		self::assert_handle_matches_path( $lock, $lock_path, 'secrets lock' );
		$lock_stat = fstat( $lock );

		return false !== $lock_stat && PosixLockedFile::unlink_exact( $lock_path, $lock_stat, $remove_file );
	}

	/**
	 * Verify a real, owner-only 0700 directory owned by PHP and return its lstat identity.
	 *
	 * @param (\Closure(): ?int)|null $effective_user_id
	 * @return array{dev:int,ino:int,mode:int,uid:int,nlink:int}|null
	 */
	private static function verified_private_directory_stat(
		string $directory,
		?\Closure $effective_user_id = null,
		bool $require_canonical = true
	): ?array {
		clearstatcache( true, $directory );
		if ( ! self::path_present( $directory ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted directories fail closed without emitting path-bearing warnings.
		if ( @is_link( $directory )
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Directory check fails closed without emitting path-bearing warnings.
			|| ! @is_dir( $directory )
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Canonical check fails closed without emitting path-bearing warnings.
			|| ( $require_canonical && ( PosixLockedFile::has_symlink_component( $directory ) || @realpath( $directory ) !== $directory ) )
		) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrent removal fails closed without emitting path-bearing lstat warnings.
		$stat = @lstat( $directory );
		$uid  = null !== $effective_user_id ? $effective_user_id() : null;
		if ( false === $stat
			|| 0040000 !== ( $stat['mode'] & 0170000 )
			|| 0 === $stat['ino']
			|| 0700 !== ( $stat['mode'] & 0777 )
			|| ! PosixLockedFile::owned_by_process( $stat, false, $uid )
		) {
			return null;
		}

		return $stat;
	}

	/** @return array{dev:int,ino:int,mode:int,uid:int,nlink:int}|null */
	private function verified_deny_stub_stat( string $path, string $expected_contents ): ?array {
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted deny stubs fail closed without emitting path-bearing warnings.
		if ( @is_link( $path ) || ! @is_file( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Verify exact deny-stub handle identity and bytes before removal.
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			return null;
		}

		try {
			if ( ! PosixLockedFile::handle_matches_path( $handle, $path, true, false, ( $this->effective_user_id )() ) ) {
				return null;
			}
			$stat = fstat( $handle );
			if ( false === $stat || strlen( $expected_contents ) !== $stat['size'] ) {
				return null;
			}
			$contents = PosixLockedFile::read_bounded_handle( $handle, strlen( $expected_contents ), $stat['size'] );
			if ( null === $contents || ! hash_equals( $expected_contents, $contents ) ) {
				return null;
			}

			return $stat;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native handle acquired to verify a Booster deny stub.
			fclose( $handle );
		}
	}

	/**
	 * Remove a verified local directory only when it is empty and still matches its observed inode.
	 *
	 * @param array{dev:int,ino:int} $expected_stat
	 */
	private static function remove_directory_if_empty( string $directory, array $expected_stat ): void {
		clearstatcache( true, $directory );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Only remove a verified empty directory; raced or non-empty directories remain intact without emitting path-bearing warnings.
		$entries = @scandir( $directory );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink check fails closed without emitting path-bearing warnings.
		if ( array( '.', '..' ) !== $entries || @is_link( $directory ) ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrent removal fails closed without emitting path-bearing lstat warnings.
		$current = @lstat( $directory );
		if ( false === $current || ! PosixLockedFile::same_inode( $expected_stat, $current ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Remove only the verified empty Booster-owned directory.
		@rmdir( $directory );
	}

	private static function path_present( string $path ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted paths fail closed without emitting path-bearing warnings.
		return @file_exists( $path ) || @is_link( $path );
	}

	/** @return array<int|string, int>|false */
	private static function lstat_if_present( string $path ): array|false {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed targets fail closed without emitting path-bearing lstat warnings.
		return self::path_present( $path ) ? @lstat( $path ) : false;
	}

	private function path_not_configured(): SecretsStorageUnavailable {
		return $this->unavailable( 'The encrypted Booster secrets path is not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED );
	}

	private function unavailable(
		string $message,
		string $reason = SecretsStorageUnavailable::REASON_GENERIC,
		?string $cause_code = null
	): SecretsStorageUnavailable {
		return new SecretsStorageUnavailable( $message, $reason, $cause_code );
	}

	/** Convert the immediately preceding PHP filesystem error to a closed POSIX/flock cause token. */
	private static function last_native_cause(): ?string {
		$last = error_get_last();

		return SecretsStorageUnavailable::classify_native_error( is_array( $last ) ? $last['message'] : null );
	}

	private function load_key( bool $repair_autoload = true ): ?string {
		try {
			return $this->key_store->load( $repair_autoload );
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'The Booster site key is unavailable.', SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE );
		}
	}

	/** @return array{key:string,created:bool} */
	private function load_or_create_key(): array {
		try {
			return $this->key_store->load_or_create();
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed pathless operator message and closed reason constant; escaped at the admin boundary.
			throw $this->unavailable( 'The Booster site key could not be initialized.', SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE );
		}
	}

	private function delete_exact_key( #[\SensitiveParameter] string $key ): void {
		try {
			if ( ! $this->key_store->delete_exact( $key ) ) {
				throw $this->unavailable( 'The failed Booster site key could not be removed safely.' );
			}
		} catch ( SecretsStorageUnavailable $failure ) {
			throw $failure;
		} catch ( \Throwable ) {
			throw $this->unavailable( 'The failed Booster site key could not be removed safely.' );
		}
	}

	private function delete_managed_key( #[\SensitiveParameter] string $key ): void {
		try {
			if ( $this->key_store->delete_exact( $key ) || null === $this->key_store->load( false ) ) {
				return;
			}
		} catch ( \Throwable ) {
			throw $this->unavailable( 'The Booster site key could not be removed safely.' );
		}

		throw $this->unavailable( 'The Booster site key could not be removed safely.' );
	}
}
