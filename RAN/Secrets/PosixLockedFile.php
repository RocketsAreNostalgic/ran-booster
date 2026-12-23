<?php
/**
 * Shared local POSIX path, inode-identity, locking, and atomic temp-file custody primitives.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Secrets;

// Native local filesystem operations are required to verify inode, lock and atomic-replacement semantics.

/**
 * Shared local POSIX path, inode-identity, locking and atomic temp-file custody primitives.
 *
 * @internal Core filesystem custody helper shared by Secrets, Troubleshooting and Uninstall.
 */
final class PosixLockedFile {

	public const DIRECTORY_CONSTANT_NAME = 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR';

	public static function is_absolute_canonical_path( string $path ): bool {
		return '' !== $path
			&& '/' === $path[0]
			&& ! str_ends_with( $path, '/' )
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $path )
			&& ! str_contains( $path, '//' )
			&& 1 !== preg_match( '#(?:^|/)\.{1,2}(?:/|$)#', $path );
	}

	/**
	 * Resolve the configured encrypted secrets file path from RAN_BOOSTER_ENCRYPTED_SECRETS_DIR.
	 *
	 * @return string|false|null False means the constant is defined with an invalid value.
	 */
	public static function configured_secrets_file_path(): string|false|null {
		if ( ! defined( self::DIRECTORY_CONSTANT_NAME ) ) {
			return null;
		}

		$value = constant( self::DIRECTORY_CONSTANT_NAME );
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return false;
		}

		$directory = '/' === $value ? '/' : rtrim( $value, '/' );
		$path      = $directory . ( '/' === $directory ? '' : '/' ) . 'ran-booster-store.json';

		return self::is_absolute_canonical_path( $path ) ? $path : false;
	}

	public static function normalize_path( string $path ): string {
		$path = str_replace( '\\', '/', $path );

		return '/' === $path ? $path : rtrim( $path, '/' );
	}

	public static function canonical_directory( string $path ): ?string {
		if ( '' === trim( $path ) || ! stream_is_local( $path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted directories fail closed without path-bearing warnings.
		$real = @realpath( $path );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted directories fail closed without path-bearing warnings.
		return false !== $real && @is_dir( $real ) ? rtrim( $real, '/' ) : null;
	}

	public static function canonical_regular_file( string $path ): ?string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted files fail closed without path-bearing warnings.
		if ( @is_link( $path ) || ! @is_file( $path ) || ! stream_is_local( $path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted files fail closed without path-bearing warnings.
		$real = @realpath( $path );
		if ( false === $real || self::normalize_path( $path ) !== self::normalize_path( $real ) ) {
			return null;
		}

		return $real;
	}

	/**
	 * Identify the canonical wp-config.php loaded by WordPress.
	 *
	 * @param list<string> $included_files
	 */
	public static function resolve_loaded_wp_config_path(
		string $wordpress_root,
		array $included_files,
		bool $allow_wp_cli_locator = false,
		bool $allow_wp_cli_single_supported = false
	): ?string {
		$root = self::canonical_directory( $wordpress_root );
		if ( null === $root ) {
			return null;
		}

		if ( $allow_wp_cli_locator && defined( 'WP_CLI' ) && true === WP_CLI ) {
			// WP-CLI evaluates the config from its cached locator, so it need not appear in the include list.
			$path = function_exists( 'WP_CLI\\Utils\\locate_wp_config' )
				? \WP_CLI\Utils\locate_wp_config()
				: null;

			return is_string( $path ) && self::is_absolute_canonical_path( $path )
				? self::canonical_regular_file( $path )
				: null;
		}

		$supported = array();
		$in_root   = self::canonical_regular_file( $root . '/wp-config.php' );
		if ( null !== $in_root ) {
			$supported[] = $in_root;
		}

		$parent = dirname( $root );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Parent directories above open_basedir stay silent without skipping symlink-aliased roots.
		if ( ! @is_file( $parent . '/wp-settings.php' ) ) {
			$above_root = self::canonical_regular_file( $parent . '/wp-config.php' );
			if ( null !== $above_root ) {
				$supported[] = $above_root;
			}
		}
		$supported = array_values( array_unique( $supported ) );

		$loaded = array();
		foreach ( $included_files as $included ) {
			if ( 'wp-config.php' !== basename( $included ) ) {
				continue;
			}
			$canonical = self::canonical_regular_file( $included );
			if ( null === $canonical ) {
				return null;
			}
			$loaded[] = $canonical;
		}
		$loaded = array_values( array_unique( $loaded ) );

		if ( $allow_wp_cli_single_supported
			&& array() === $loaded
			&& 1 === count( $supported )
			&& defined( 'WP_CLI' )
			&& true === WP_CLI
		) {
			return $supported[0];
		}

		return 1 === count( $loaded ) && in_array( $loaded[0], $supported, true )
			? $loaded[0]
			: null;
	}

	/**
	 * @param (callable(string): (array<int|string, int>|false))|null $stat_fn
	 */
	public static function has_symlink_component( string $path, ?callable $stat_fn = null ): bool {
		$path = self::normalize_path( $path );
		if ( 1 === preg_match( '/\A[A-Za-z]:\//', $path ) ) {
			$current = substr( $path, 0, 3 );
			$parts   = explode( '/', substr( $path, 3 ) );
		} else {
			$current = str_starts_with( $path, '/' ) ? '/' : '';
			$parts   = explode( '/', ltrim( $path, '/' ) );
		}

		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}

			$current = rtrim( $current, '/' ) . '/' . $part;
			if ( null !== $stat_fn ) {
				$stat = $stat_fn( $current );
			} else {
				clearstatcache( true, $current );
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing, open_basedir-restricted, or concurrently removed components fail closed without emitting path-bearing warnings.
				$stat = ( @file_exists( $current ) || @is_link( $current ) ) ? @lstat( $current ) : false;
			}
			if ( ! is_array( $stat ) || 0120000 === ( $stat['mode'] & 0170000 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int|string, int> $left
	 * @param array<int|string, int> $right
	 */
	public static function same_inode( array $left, array $right ): bool {
		return 0 !== $left['ino']
			&& 0 !== $right['ino']
			&& $left['dev'] === $right['dev']
			&& $left['ino'] === $right['ino'];
	}

	/** @param array<int|string, int> $stat */
	public static function is_regular_single_link( array $stat ): bool {
		return 0100000 === ( $stat['mode'] & 0170000 )
			&& 1 === $stat['nlink']
			&& 0 !== $stat['ino'];
	}

	/**
	 * @param array<int|string, int> $first
	 * @param array<int|string, int> $second
	 */
	public static function same_metadata( array $first, array $second ): bool {
		foreach ( array( 'dev', 'ino', 'mode', 'uid', 'gid', 'nlink', 'size', 'mtime', 'ctime' ) as $key ) {
			if ( $first[ $key ] !== $second[ $key ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array{dev:int,ino:int,mode:int,uid:int,nlink:int} $expected
	 * @param array<int|string, int>                            $current
	 */
	public static function is_exact_file_stat( array $expected, array $current ): bool {
		return self::same_inode( $expected, $current )
			&& $expected['mode'] === $current['mode']
			&& $expected['uid'] === $current['uid']
			&& $expected['nlink'] === $current['nlink'];
	}

	/** @param array<int|string, int> $stat */
	public static function owned_by_process(
		array $stat,
		bool $allow_without_posix = false,
		?int $effective_uid = null
	): bool {
		$uid = $effective_uid ?? ( function_exists( 'posix_geteuid' ) ? posix_geteuid() : null );
		if ( null === $uid ) {
			return $allow_without_posix;
		}

		return isset( $stat['uid'] ) && $stat['uid'] === $uid;
	}

	/**
	 * Verify that an open file handle (or pre-read fstat array) still points to the
	 * single-link regular file at $path.
	 *
	 * @param resource|array<int|string, int>                        $handle
	 * @param (callable(string): (array<int|string, int>|false))|null $stat_fn
	 */
	public static function handle_matches_path(
		mixed $handle,
		string $path,
		bool $require_owner = false,
		bool $allow_without_posix = false,
		?int $effective_uid = null,
		?int $required_mode = null,
		?callable $stat_fn = null
	): bool {
		if ( null !== $stat_fn ) {
			$path_stat = $stat_fn( $path );
		} else {
			clearstatcache( true, $path );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted targets fail closed without emitting path-bearing warnings.
			if ( ! @file_exists( $path ) && ! @is_link( $path ) ) {
				return false;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed targets fail closed without emitting path-bearing lstat warnings.
			$path_stat = @lstat( $path );
		}

		$handle_stat = is_array( $handle ) ? $handle : fstat( $handle );
		if ( false === $path_stat
			|| false === $handle_stat
			|| ! self::is_regular_single_link( $path_stat )
			|| ! self::is_regular_single_link( $handle_stat )
			|| ! self::same_inode( $path_stat, $handle_stat )
		) {
			return false;
		}
		$mode = $path_stat['mode'] & 0777;
		if ( null !== $required_mode && $required_mode !== $mode ) {
			return false;
		}

		return ! $require_owner || self::owned_by_process( $path_stat, $allow_without_posix, $effective_uid );
	}

	/**
	 * Create a private temporary file (<prefix><24-lowercase-hex><suffix>) exclusively inside $directory without /tmp fallback.
	 *
	 * Callers must apply and verify private 0600 permissions before writing sensitive bytes.
	 *
	 * @return array{0: string, 1: resource}|null
	 */
	public static function create_exclusive_temporary( string $directory, string $prefix, string $suffix = '' ): ?array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- Verify the local directory before exclusive creation so missing, restricted, or unwritable paths fail closed without fallback or path-bearing warnings.
		if ( ! @is_dir( $directory ) || @is_link( $directory ) || ! @is_writable( $directory ) ) {
			return null;
		}

		for ( $attempt = 0; $attempt < 8; ++$attempt ) {
			$candidate = $directory . DIRECTORY_SEPARATOR . $prefix . bin2hex( random_bytes( 12 ) ) . $suffix;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Exclusive native creation keeps the temporary file in the verified directory without tempnam() /tmp fallback or leaking paths on collision or race.
			$handle = @fopen( $candidate, 'x+b' );
			if ( false !== $handle ) {
				return array( $candidate, $handle );
			}
		}

		return null;
	}

	/**
	 * Write every byte to an open handle, rejecting short zero-byte or over-length writes.
	 *
	 * @param resource                                    $handle
	 * @param (callable(resource, string): (int|false))|null $writer
	 */
	public static function write_all(
		mixed $handle,
		#[\SensitiveParameter] string $contents,
		?callable $writer = null
	): bool {
		$offset = 0;
		$length = strlen( $contents );
		while ( $offset < $length ) {
			$remaining = substr( $contents, $offset );
			if ( null !== $writer ) {
				$written = $writer( $handle, $remaining );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write through the verified native handle so short writes fail before atomic replacement.
				$written = fwrite( $handle, $remaining );
			}
			if ( false === $written || 0 === $written || $written > strlen( $remaining ) ) {
				return false;
			}
			$offset += $written;
		}

		return true;
	}

	/**
	 * Read an exact bounded byte count from an open handle.
	 *
	 * @param resource $handle
	 */
	public static function read_bounded_handle( mixed $handle, int $max_bytes, int $expected_size ): ?string {
		if ( $expected_size < 0 || $expected_size > $max_bytes ) {
			return null;
		}
		$contents = stream_get_contents( $handle, $max_bytes + 1 );

		return false !== $contents && strlen( $contents ) === $expected_size
			? $contents
			: null;
	}

	/**
	 * Remove $path only when its live lstat still matches $expected verbatim.
	 *
	 * @param array{dev:int,ino:int,mode:int,uid:int,nlink:int} $expected
	 * @param (callable(string): bool)|null                     $remover
	 */
	public static function unlink_exact( string $path, array $expected, ?callable $remover = null ): bool {
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing, open_basedir-restricted, or concurrently removed targets fail closed without emitting path-bearing warnings.
		$current = ( @file_exists( $path ) || @is_link( $path ) ) ? @lstat( $path ) : false;
		if ( false === $current || ! self::is_exact_file_stat( $expected, $current ) ) {
			return false;
		}
		if ( null !== $remover ) {
			$removed = $remover( $path );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Delete only the exact verified local inode after lstat identity checks without leaking paths if raced.
			$removed = @unlink( $path );
		}
		if ( ! $removed ) {
			return false;
		}
		clearstatcache( true, $path );

		return true;
	}
}
