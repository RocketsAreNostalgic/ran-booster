<?php
/**
 * Bounded, short-lived capture storage for already-sanitized Booster log lines.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Logging;

use Closure;
use RuntimeException;
use Throwable;

/**
 * A short-lived, bounded capture of Booster's already-sanitized log lines.
 *
 * This is intentionally not a general logging subsystem. It owns one bounded
 * temporary log file beside the credential file and never intercepts PHP or
 * WordPress logs.
 */
final class TemporaryDebugCapture {

	private const FILE_NAME         = 'ran-booster-debug.php';
	private const HEADER            = "<?php exit; ?>\n";
	private const OWNER             = 'ran-booster';
	private const FORMAT_VERSION    = 1;
	private const ACTIVE_SECONDS    = 3600;
	private const RETENTION_SECONDS = 86400;
	private const MAX_ENTRIES       = 400;
	private const MAX_ENTRY_BYTES   = 4096;
	private const MAX_FILE_BYTES    = 262144;
	private const MAX_LOCK_RETRIES  = 16;
	private const EMPTY_RETRIES     = 5;

	private readonly ?string $path;
	private readonly Closure $clock;

	public function __construct( ?string $secrets_path, ?callable $clock = null ) {
		$this->path  = is_string( $secrets_path ) && '' !== trim( $secrets_path )
			? dirname( $secrets_path ) . DIRECTORY_SEPARATOR . self::FILE_NAME
			: null;
		$this->clock = null === $clock
			? static fn(): int => time()
			: Closure::fromCallable( $clock );
	}

	/** The configured capture location, without inspecting or creating a file. */
	public function configured_path(): ?string {
		return $this->path;
	}

	/**
	 * Reset any owned capture and begin a fresh sixty-minute window.
	 *
	 * @return array<string, mixed>
	 */
	public function start(): array {
		$path          = $this->assert_writable_location();
		$now           = $this->now();
		$document      = array(
			'owner'        => self::OWNER,
			'format'       => self::FORMAT_VERSION,
			'active_until' => $this->timestamp( $now + self::ACTIVE_SECONDS ),
			'expires_at'   => $this->timestamp( $now + self::ACTIVE_SECONDS + self::RETENTION_SECONDS ),
			'entries'      => array(),
		);
		$write_started = function ( $handle ) use ( $document, $path ): array {
			$this->assert_owned_or_recoverable( $this->read_handle_bytes( $handle ) );
			$this->write_handle( $handle, $document );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort tighten permissions without rejecting ACL/setgid/Windows hosts.
			@chmod( $path, 0600 );

			return $this->snapshot_from_document( $document, 'active' );
		};

		for ( $attempt = 0; $attempt <= self::MAX_LOCK_RETRIES; ++$attempt ) {
			if ( $this->capture_exists() ) {
				$updated = $this->with_locked_file( 'r+b', LOCK_EX, $write_started, static fn(): ?array => null );
				if ( null !== $updated ) {
					return $updated;
				}
			}

			if ( ! $this->capture_exists() ) {
				$created = $this->create_capture_atomically( $path, $document );
				if ( true === $created ) {
					return $this->snapshot_from_document( $document, 'active' );
				}
				if ( null === $created ) {
					return $this->with_locked_file( 'c+b', LOCK_EX, $write_started, null, self::MAX_LOCK_RETRIES );
				}
			}
		}

		throw new RuntimeException( 'Refusing to access an invalid Booster debug capture.' );
	}

	/**
	 * Stop an active capture while retaining its current excerpt.
	 *
	 * @return array<string, mixed>
	 */
	public function stop(): array {
		if ( ! $this->capture_exists() ) {
			return $this->empty_snapshot( 'inactive' );
		}

		$this->assert_writable_location();

		for ( $attempt = 0; ; ++$attempt ) {
			$result = $this->with_locked_file(
				'r+b',
				LOCK_EX,
				function ( $handle ) use ( $attempt ): ?array {
					$bytes = $this->read_handle_bytes( $handle );
					if ( '' === $bytes && $attempt < self::EMPTY_RETRIES ) {
						return null;
					}

					$document = $this->parse_document( $bytes );
					if ( $this->expired( $document ) ) {
						$this->delete_owned_file();

						return $this->empty_snapshot( 'inactive' );
					}

					if ( 'active' === $this->state( $document ) ) {
						$now                      = $this->now();
						$document['active_until'] = $this->timestamp( $now );
						$document['expires_at']   = $this->timestamp( $now + self::RETENTION_SECONDS );
						$this->write_handle( $handle, $document );
					}

					return $this->snapshot_from_document( $document, 'retained' );
				},
				fn(): array => $this->empty_snapshot( 'inactive' )
			);
			if ( null !== $result ) {
				return $result;
			}
			usleep( 4000 * ( $attempt + 1 ) );
		}
	}

	/**
	 * Delete only a valid or crash-truncated capture owned by Booster.
	 */
	public function delete(): bool {
		if ( ! $this->capture_exists() ) {
			return false;
		}

		$this->assert_writable_location();

		return $this->delete_verified_capture();
	}

	/**
	 * Verify exact managed capture ownership without changing the filesystem.
	 */
	public function assert_managed_storage_deletable(): void {
		$path = $this->path;
		if ( null === $path ) {
			return;
		}

		$legacy_lock = $path . '.lock';
		$has_file    = $this->capture_exists();
		$has_lock    = file_exists( $legacy_lock ) || is_link( $legacy_lock );
		if ( ! $has_file && ! $has_lock ) {
			$directory = dirname( $path );
			if ( file_exists( $directory ) || is_link( $directory ) ) {
				$this->assert_writable_location();
			}

			return;
		}

		$this->assert_writable_location();
		if ( is_link( $legacy_lock ) ) {
			throw new RuntimeException( 'Refusing to delete an invalid Booster debug capture lock.' );
		}
		if ( $has_file ) {
			$this->with_locked_file(
				'rb',
				LOCK_SH,
				function ( $handle ): void {
					$this->assert_owned_or_recoverable( $this->read_handle_bytes( $handle ) );
				}
			);
		}
	}

	/**
	 * Permanently remove the verified Booster capture and any legacy lock file.
	 *
	 * This uninstall-only seam is idempotent, but it never deletes foreign or
	 * symlinked material.
	 */
	public function delete_managed_storage(): void {
		$path = $this->path;
		if ( null === $path ) {
			return;
		}

		$legacy_lock = $path . '.lock';
		$has_file    = $this->capture_exists();
		$has_lock    = file_exists( $legacy_lock ) || is_link( $legacy_lock );
		if ( ! $has_file && ! $has_lock ) {
			$directory = dirname( $path );
			if ( file_exists( $directory ) || is_link( $directory ) ) {
				$this->assert_writable_location();
			}

			return;
		}

		$this->assert_writable_location();
		if ( is_link( $legacy_lock ) ) {
			throw new RuntimeException( 'Refusing to delete an invalid Booster debug capture lock.' );
		}
		if ( $has_file ) {
			$this->delete_verified_capture();
		}
		if ( $has_lock ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up any leftover legacy lock file after checking it is not a symbolic link without emitting a path-bearing warning.
			if ( ! @unlink( $legacy_lock ) ) {
				throw new RuntimeException( 'Could not delete the Booster debug capture lock safely.' );
			}
			clearstatcache( true, $legacy_lock );
		}
	}

	/**
	 * Return a display-safe view and lazily remove an expired owned capture.
	 *
	 * @return array<string, mixed>
	 */
	public function snapshot(): array {
		if ( ! $this->location_available() ) {
			return $this->empty_snapshot( 'unavailable' );
		}
		if ( ! $this->capture_exists() ) {
			return $this->empty_snapshot( 'inactive' );
		}

		try {
			$bytes = null;
			for ( $attempt = 0; $attempt <= self::EMPTY_RETRIES; ++$attempt ) {
				$bytes = $this->with_locked_file(
					'rb',
					LOCK_SH,
					fn ( $handle ): string => $this->read_handle_bytes( $handle ),
					static fn(): ?string => null,
					self::MAX_LOCK_RETRIES
				);
				if ( null === $bytes ) {
					if ( ! $this->capture_exists() ) {
						return $this->empty_snapshot( 'inactive' );
					}
				} elseif ( '' !== $bytes ) {
					break;
				}
				if ( $attempt < self::EMPTY_RETRIES ) {
					usleep( 4000 * ( $attempt + 1 ) );
				}
			}
			if ( null === $bytes ) {
				return $this->empty_snapshot( 'inactive' );
			}
			$document = $this->parse_document( $bytes );
		} catch ( RuntimeException ) {
			return $this->capture_exists()
				? $this->empty_snapshot( 'malformed' )
				: $this->empty_snapshot( 'inactive' );
		}

		if ( $this->expired( $document ) ) {
			try {
				$deleted = $this->with_locked_file(
					'r+b',
					LOCK_EX,
					function ( $handle ): bool {
						$current = $this->parse_document( $this->read_handle_bytes( $handle ) );
						if ( ! $this->expired( $current ) ) {
							return false;
						}
						$this->delete_owned_file();

						return true;
					},
					static fn(): bool => true,
					0,
					true
				);
				if ( $deleted ) {
					return $this->empty_snapshot( 'inactive' );
				}
			} catch ( RuntimeException ) {
				return $this->capture_exists()
					? $this->empty_snapshot( 'unavailable' )
					: $this->empty_snapshot( 'inactive' );
			}
		}

		return $this->snapshot_from_document( $document, $this->state( $document ) );
	}

	/**
	 * Append an already-sanitized line without ever disrupting runtime work.
	 */
	public function append( string $line, int $minimum_interval = 0 ): bool {
		try {
			if ( ! $this->location_available() || ! $this->capture_exists() ) {
				return false;
			}

			return $this->with_locked_file(
				'r+b',
				LOCK_EX,
				function ( $handle ) use ( $line, $minimum_interval ): bool {
					$document = $this->parse_document( $this->read_handle_bytes( $handle ) );
					if ( $this->expired( $document ) ) {
						$this->delete_owned_file();

						return false;
					}
					if ( 'active' !== $this->state( $document ) ) {
						return false;
					}

					$now    = $this->now();
					$latest = null;
					foreach ( $document['entries'] as $entry ) {
						$at     = strtotime( $entry['at'] );
						$latest = null === $latest ? $at : max( $latest, $at );
					}
					if ( $minimum_interval > 0 && null !== $latest
						&& ( $latest > $now || $now - $latest < $minimum_interval ) ) {
						return false;
					}

					$document['entries'][] = array(
						'at'   => $this->timestamp( $now ),
						'line' => $this->one_line( $line ),
					);
					$document['entries']   = array_slice( $document['entries'], -self::MAX_ENTRIES );
					$this->write_handle( $handle, $document );

					return true;
				},
				static fn(): bool => false
			);
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Delete an existing owned or recoverable capture under an exclusive lock,
	 * returning false cleanly if a concurrent deletion already removed it.
	 */
	private function delete_verified_capture(): bool {
		return $this->with_locked_file(
			'r+b',
			LOCK_EX,
			function ( $handle ): bool {
				$this->assert_owned_or_recoverable( $this->read_handle_bytes( $handle ) );
				$this->delete_owned_file();

				return true;
			},
			static fn(): bool => false,
			0,
			true
		);
	}

	/**
	 * @template TResult
	 * @param int<0, 7>                   $lock_type
	 * @param callable(resource): TResult $operation
	 * @param ?callable(): TResult        $on_vanished
	 * @return TResult
	 */
	private function with_locked_file(
		string $mode,
		int $lock_type,
		callable $operation,
		?callable $on_vanished = null,
		int $vanished_retries = 0,
		bool $fallback_read_only = false
	): mixed {
		$path = $this->path;
		if ( null === $path ) {
			throw new RuntimeException( 'Refusing to access an invalid Booster debug capture.' );
		}

		for ( $attempt = 0; $attempt <= $vanished_retries; ++$attempt ) {
			clearstatcache( true, $path );
			if ( is_link( $path ) ) {
				throw new RuntimeException( 'Refusing to access an invalid Booster debug capture.' );
			}

			$enoent = false;
			$handle = $this->open_capture_handle( $path, $mode, $fallback_read_only, $enoent );
			if ( false === $handle ) {
				if ( $enoent && null !== $on_vanished ) {
					if ( $attempt < $vanished_retries && $this->capture_exists() ) {
						continue;
					}

					return $on_vanished();
				}

				throw new RuntimeException( 'Could not open the Booster debug capture.' );
			}

			$locked = false;
			try {
				if ( ! flock( $handle, $lock_type ) ) {
					throw new RuntimeException( 'Could not lock the Booster debug capture.' );
				}
				$locked = true;
				if ( $this->verify_locked_handle( $path, $handle ) ) {
					return $operation( $handle );
				}
			} finally {
				if ( $locked ) {
					flock( $handle, LOCK_UN );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the locked capture handle.
				fclose( $handle );
			}

			if ( $attempt === $vanished_retries && null !== $on_vanished ) {
				return $on_vanished();
			}
		}

		throw new RuntimeException( 'Refusing to access an invalid Booster debug capture.' );
	}

	/**
	 * Open the capture file directly while detecting ENOENT races and suppressing
	 * path-bearing fopen warnings before callers convert failures to path-free outcomes.
	 *
	 * @return resource|false
	 */
	private function open_capture_handle(
		string $path,
		string $mode,
		bool $fallback_read_only,
		bool &$enoent
	) {
		$handle = $this->fopen_detecting_enoent( $path, $mode, $enoent );
		if ( false !== $handle || $enoent || ! $fallback_read_only ) {
			return $handle;
		}

		return $this->fopen_detecting_enoent( $path, 'rb', $enoent );
	}

	/**
	 * Publish a fully written capture via hard link so $path is never visible at 0 bytes.
	 *
	 * @param array<string, mixed> $document
	 */
	private function create_capture_atomically( string $path, array $document ): ?bool {
		if ( ! function_exists( 'link' ) ) {
			return null;
		}

		$temporary = dirname( $path ) . DIRECTORY_SEPARATOR . '.ran-booster-debug-' . bin2hex( random_bytes( 12 ) );
		$warning   = null;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Create a same-directory staging file exclusively before atomic hard-link publication.
		$handle = $this->capture_warning( static fn() => fopen( $temporary, 'x+b' ), $warning );
		if ( false === $handle ) {
			throw new RuntimeException( 'Could not open the Booster debug capture.' );
		}

		$locked = false;
		try {
			if ( ! flock( $handle, LOCK_EX ) ) {
				throw new RuntimeException( 'Could not lock the Booster debug capture.' );
			}
			$locked = true;
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort tighten permissions before linking without rejecting ACL/setgid/Windows hosts.
			@chmod( $temporary, 0600 );
			$this->write_handle( $handle, $document, $temporary );

			$warning = null;
			if ( $this->capture_warning( static fn(): bool => link( $temporary, $path ), $warning ) ) {
				clearstatcache( true, $path );

				return true;
			}

			return $this->capture_exists()
				|| ( is_string( $warning ) && ( str_contains( $warning, 'File exists' ) || str_contains( $warning, 'already exists' ) ) )
				? false
				: null;
		} finally {
			// Unlink while holding LOCK_EX on POSIX so no concurrent opener observes nlink > 1; retry after close on Windows.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove staging hard link without leaking paths in warnings.
			$unlinked = @unlink( $temporary );
			if ( $locked ) {
				flock( $handle, LOCK_UN );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the staging handle.
			fclose( $handle );
			if ( ! $unlinked ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove staging name after close on hosts that lock open files.
				@unlink( $temporary );
			}
			clearstatcache( true, $temporary );
		}
	}

	/** @return resource|false */
	private function fopen_detecting_enoent( string $path, string $mode, bool &$enoent ) {
		$warning = null;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open the capture file directly for flock serialization.
		$handle = $this->capture_warning( static fn() => fopen( $path, $mode ), $warning );
		$enoent = is_string( $warning )
			&& ( str_contains( $warning, 'No such file or directory' ) || str_contains( $warning, 'cannot find the file' ) );

		return $handle;
	}

	/**
	 * @template TResult
	 * @param callable(): TResult $operation
	 * @return TResult
	 */
	private function capture_warning( callable $operation, ?string &$warning ): mixed {
		$warning  = null;
		$previous = null;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capture filesystem race warnings without leaking filesystem paths.
		$previous = set_error_handler(
			static function ( int $severity, string $message, string $file = '', int $line = 0 ) use ( &$warning, &$previous ): bool {
				if ( E_WARNING === $severity ) {
					$warning = $message;

					return true;
				}
				if ( is_callable( $previous ) ) {
					return (bool) $previous( $severity, $message, $file, $line );
				}

				return false;
			}
		);
		try {
			return $operation();
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Verify the locked handle still matches the regular file at $path.
	 *
	 * Returns false only when the opened regular-file inode was unlinked
	 * concurrently and $path is absent or replaced by another regular file.
	 * Symlinks and non-regular files always fail closed.
	 *
	 * @param resource $handle
	 */
	private function verify_locked_handle( string $path, $handle ): bool {
		$handle_stat = fstat( $handle );
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing path is distinguished from symlink/non-regular replacement below.
		$path_stat = @lstat( $path );

		if ( false === $handle_stat || 0100000 !== ( $handle_stat['mode'] & 0170000 ) ) {
			throw new RuntimeException( 'Refusing to access an invalid Booster debug capture.' );
		}
		if ( false !== $path_stat && 0100000 !== ( $path_stat['mode'] & 0170000 ) ) {
			throw new RuntimeException( 'Refusing to access an invalid Booster debug capture.' );
		}
		if ( 0 === $handle_stat['nlink'] ) {
			return false;
		}
		if ( false === $path_stat
			|| $handle_stat['dev'] !== $path_stat['dev']
			|| $handle_stat['ino'] !== $path_stat['ino']
		) {
			throw new RuntimeException( 'Refusing to access an invalid Booster debug capture.' );
		}

		return true;
	}

	private function assert_writable_location(): string {
		if ( null === $this->path || ! $this->location_available() ) {
			throw new RuntimeException( 'The Booster debug capture location is not available.' );
		}

		return $this->path;
	}

	private function location_available(): bool {
		if ( null === $this->path ) {
			return false;
		}

		$directory = dirname( $this->path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Verify local directory readability and writability without following symlinks.
		return ! is_link( $directory ) && is_dir( $directory ) && is_readable( $directory ) && is_writable( $directory );
	}

	/** @phpstan-impure */
	private function capture_exists(): bool {
		if ( null === $this->path ) {
			return false;
		}

		clearstatcache( true, $this->path );

		return is_link( $this->path ) || file_exists( $this->path );
	}

	/** @param resource $handle */
	private function read_handle_bytes( $handle ): string {
		if ( ! rewind( $handle ) ) {
			throw new RuntimeException( 'The Booster debug capture is not readable.' );
		}
		$contents = stream_get_contents( $handle, self::MAX_FILE_BYTES + 1 );
		if ( false === $contents ) {
			throw new RuntimeException( 'The Booster debug capture is not readable.' );
		}

		return $contents;
	}

	/** @return array<string, mixed> */
	private function parse_document( string $contents ): array {
		if ( strlen( $contents ) > self::MAX_FILE_BYTES ) {
			throw new RuntimeException( 'The Booster debug capture exceeds its size limit.' );
		}
		if ( ! str_starts_with( $contents, self::HEADER ) ) {
			throw new RuntimeException( 'The Booster debug capture guard is invalid.' );
		}

		$lines = explode( "\n", substr( $contents, strlen( self::HEADER ) ) );
		if ( '' === end( $lines ) ) {
			array_pop( $lines );
		}
		if ( array() === $lines || count( $lines ) > self::MAX_ENTRIES + 1 ) {
			throw new RuntimeException( 'The Booster debug capture structure is invalid.' );
		}

		$metadata = $this->decode_line( array_shift( $lines ) );
		if ( self::OWNER !== ( $metadata['owner'] ?? null )
			|| self::FORMAT_VERSION !== ( $metadata['format'] ?? null )
			|| array( 'owner', 'format', 'active_until', 'expires_at' ) !== array_keys( $metadata )
		) {
			throw new RuntimeException( 'The Booster debug capture metadata is invalid.' );
		}
		foreach ( array( 'active_until', 'expires_at' ) as $field ) {
			if ( ! is_string( $metadata[ $field ] ?? null ) || false === strtotime( $metadata[ $field ] ) ) {
				throw new RuntimeException( 'The Booster debug capture timestamps are invalid.' );
			}
		}

		$entries = array();
		foreach ( $lines as $line ) {
			if ( strlen( $line ) > self::MAX_ENTRY_BYTES ) {
				throw new RuntimeException( 'A Booster debug capture entry exceeds its size limit.' );
			}
			$entry = $this->decode_line( $line );
			if ( array( 'at', 'line' ) !== array_keys( $entry )
				|| ! is_string( $entry['at'] )
				|| false === strtotime( $entry['at'] )
				|| ! is_string( $entry['line'] )
				|| str_contains( $entry['line'], "\n" )
				|| str_contains( $entry['line'], "\r" )
			) {
				throw new RuntimeException( 'A Booster debug capture entry is invalid.' );
			}
			$entries[] = $entry;
		}

		$metadata['entries'] = $entries;

		return $metadata;
	}

	private function assert_owned_or_recoverable( string $contents ): void {
		try {
			$this->parse_document( $contents );

			return;
		} catch ( RuntimeException $failure ) {
			if ( ! $this->is_recoverable_capture( $contents ) ) {
				throw $failure;
			}
		}
	}

	/** Allow replacing or deleting a crash-truncated/corrupted capture or partial/empty PHP exit guard. */
	private function is_recoverable_capture( string $contents ): bool {
		if ( str_starts_with( self::HEADER, $contents ) ) {
			return true;
		}
		if ( strlen( $contents ) > self::MAX_FILE_BYTES || ! str_starts_with( $contents, self::HEADER ) ) {
			return false;
		}

		$lines = explode( "\n", substr( $contents, strlen( self::HEADER ) ) );
		if ( '' === end( $lines ) ) {
			array_pop( $lines );
		}
		if ( array() === $lines ) {
			return true;
		}

		$first = json_decode( $lines[0], true );
		if ( is_array( $first ) && JSON_ERROR_NONE === json_last_error()
			&& array_key_exists( 'owner', $first )
			&& self::OWNER !== $first['owner']
		) {
			return false;
		}

		foreach ( $lines as $line ) {
			$decoded = json_decode( $line, true );
			if ( ! is_array( $decoded ) || JSON_ERROR_NONE !== json_last_error() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decode_line( string $line ): array {
		$decoded = json_decode( $line, true );
		if ( ! is_array( $decoded ) || JSON_ERROR_NONE !== json_last_error() ) {
			throw new RuntimeException( 'The Booster debug capture contains invalid JSON.' );
		}

		return $decoded;
	}

	/**
	 * @param resource             $handle
	 * @param array<string, mixed> $document
	 */
	private function write_handle( $handle, array $document, ?string $target_path = null ): void {
		$path = $target_path ?? $this->path;
		if ( null === $path || ! $this->location_available() ) {
			throw new RuntimeException( 'The Booster debug capture location is not available.' );
		}
		if ( ! $this->verify_locked_handle( $path, $handle ) ) {
			throw new RuntimeException( 'Refusing to access an invalid Booster debug capture.' );
		}

		$contents = $this->encode_document( $document );
		$size     = strlen( $contents );
		while ( $size > self::MAX_FILE_BYTES && array() !== $document['entries'] ) {
			array_shift( $document['entries'] );
			$contents = $this->encode_document( $document );
			$size     = strlen( $contents );
		}
		if ( $size > self::MAX_FILE_BYTES ) {
			throw new RuntimeException( 'The Booster debug capture metadata exceeds its size limit.' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Convert low-level stream write failures into a path-free RuntimeException without emitting warnings.
		if ( ! @rewind( $handle ) || ! @ftruncate( $handle, 0 ) ) {
			throw new RuntimeException( 'Could not write the Booster debug capture.' );
		}
		for ( $offset = 0; $offset < $size; ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write through the exclusively locked capture handle without emitting warnings on stream write failure.
			$written = @fwrite( $handle, substr( $contents, $offset ) );
			if ( false === $written || 0 === $written ) {
				throw new RuntimeException( 'Could not write the Booster debug capture.' );
			}
			$offset += $written;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Convert flush failures into a path-free RuntimeException without emitting warnings.
		if ( ! @fflush( $handle ) ) {
			throw new RuntimeException( 'Could not write the Booster debug capture.' );
		}
	}

	/**
	 * @param array<string, mixed> $document
	 */
	private function encode_document( array $document ): string {
		$metadata = $document;
		$entries  = $metadata['entries'];
		unset( $metadata['entries'] );

		$contents = self::HEADER . $this->encode_line( $metadata ) . "\n";
		foreach ( $entries as $entry ) {
			$contents .= $this->encode_entry( $entry ) . "\n";
		}

		return $contents;
	}

	/**
	 * @param array<string, mixed> $entry
	 */
	private function encode_entry( array $entry ): string {
		$entry['line'] = $this->one_line( (string) $entry['line'] );
		$encoded       = $this->encode_line( $entry );
		$encoded_size  = strlen( $encoded );

		while ( $encoded_size > self::MAX_ENTRY_BYTES && '' !== $entry['line'] ) {
			$overflow      = $encoded_size - self::MAX_ENTRY_BYTES;
			$entry['line'] = $this->truncate_utf8( $entry['line'], max( 0, strlen( $entry['line'] ) - $overflow - 3 ) ) . '...';
			$encoded       = $this->encode_line( $entry );
			$encoded_size  = strlen( $encoded );
		}
		if ( $encoded_size > self::MAX_ENTRY_BYTES ) {
			throw new RuntimeException( 'A Booster debug capture entry could not be bounded.' );
		}

		return $encoded;
	}

	/**
	 * @param array<string, mixed> $value
	 */
	private function encode_line( array $value ): string {
		$encoded = wp_json_encode(
			$value,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		);
		if ( ! is_string( $encoded ) || str_contains( $encoded, "\n" ) || str_contains( $encoded, "\r" ) ) {
			throw new RuntimeException( 'The Booster debug capture could not be encoded.' );
		}

		return $encoded;
	}

	/**
	 * Delete the capture after its caller validates the ownership marker.
	 */
	private function delete_owned_file(): void {
		$path = $this->path;
		if ( null === $path ) {
			throw new RuntimeException( 'The Booster debug capture location is not available.' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only the verified non-symlink local capture file without leaking its path in a PHP warning.
		if ( is_link( $path ) || ! @unlink( $path ) ) {
			throw new RuntimeException( 'Could not delete the Booster debug capture.' );
		}
		clearstatcache( true, $path );
	}

	/**
	 * @param array<string, mixed> $document
	 */
	private function state( array $document ): string {
		$active_until = strtotime( $document['active_until'] );

		return false === $active_until || $this->now() >= $active_until ? 'retained' : 'active';
	}

	/** @param array<string, mixed> $document */
	private function expired( array $document ): bool {
		$expires_at = strtotime( $document['expires_at'] );

		return false === $expires_at || $this->now() >= $expires_at;
	}

	/**
	 * @param array<string, mixed> $document
	 * @return array<string, mixed>
	 */
	private function snapshot_from_document( array $document, string $state ): array {
		return array(
			'state'        => $state,
			'filename'     => self::FILE_NAME,
			'active_until' => $document['active_until'],
			'expires_at'   => $document['expires_at'],
			'entries'      => $document['entries'],
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function empty_snapshot( string $state ): array {
		return array(
			'state'        => $state,
			'filename'     => self::FILE_NAME,
			'active_until' => null,
			'expires_at'   => null,
			'entries'      => array(),
		);
	}

	private function one_line( string $value ): string {
		$value      = trim( $value );
		$normalized = preg_replace( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value );
		if ( ! is_string( $normalized ) ) {
			$normalized = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );
		}

		return is_string( $normalized ) ? trim( $normalized ) : '';
	}

	private function truncate_utf8( string $value, int $bytes ): string {
		$value = substr( $value, 0, $bytes );
		while ( '' !== $value && 1 !== preg_match( '//u', $value ) ) {
			$value = substr( $value, 0, -1 );
		}

		return $value;
	}

	private function now(): int {
		return (int) ( $this->clock )();
	}

	private function timestamp( int $time ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}
}
