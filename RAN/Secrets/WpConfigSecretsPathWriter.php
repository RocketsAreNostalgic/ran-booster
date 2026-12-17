<?php
/**
 * Atomic, inode-verified wp-config.php editor for Booster's encrypted secrets directory constant.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Secrets;

// Native local filesystem operations are required to verify inode, lock and atomic-replacement semantics.

use ParseError;
use Throwable;

/**
 * Adds Booster's fixed encrypted-sidecar directory to a known wp-config.php.
 *
 * This class deliberately does not discover the config path or the sidecar
 * location. Callers must supply both after completing the separate location
 * discovery and filesystem probes.
 */
class WpConfigSecretsPathWriter {

	private const DIRECTORY_CONSTANT_NAME        = 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR';
	private const UNSUPPORTED_FILE_CONSTANT_NAME = 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE';
	private const OWNED_MARKER                   = '/* RAN Booster encrypted secrets storage. */';
	private const MARKER                         = "/* That's all, stop editing! Happy publishing. */";
	private const MAX_BYTES                      = 1048576;
	private const LOCK_SUFFIX                    = '.ran-booster.lock';
	private const TEMP_PREFIX                    = '.ran-booster-wp-config-';

	/**
	 * Reports whether replacement was attempted, including an unverified outcome.
	 *
	 * @param-out bool $replacement_attempted
	 */
	public function write( string $config_path, string $sidecar_path, ?bool &$replacement_attempted = null ): void {
		$replacement_attempted = false;
		$this->edit( $config_path, $sidecar_path, false, null, $replacement_attempted );
	}

	/**
	 * Atomically retarget the exact definition previously inserted by this writer.
	 */
	public function retarget_owned_definition(
		string $config_path,
		string $current_sidecar_path,
		string $replacement_sidecar_path
	): bool {
		if ( $current_sidecar_path === $replacement_sidecar_path ) {
			$this->fail( 'sidecar_path_unchanged', 'The encrypted secrets path is already configured.' );
		}

		if ( ! $this->edit( $config_path, $current_sidecar_path, false, $replacement_sidecar_path ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Removes only the exact definition block previously inserted by this writer.
	 *
	 * @return bool Whether the owned definition block was removed.
	 */
	public function remove_owned_definition( string $config_path, string $sidecar_path ): bool {
		return $this->edit( $config_path, $sidecar_path, true, null );
	}

	/**
	 * Verify that the exact owned definition can be removed without changing it.
	 *
	 * @return bool Whether the exact owned definition is present.
	 */
	public function assert_owned_definition_removable( string $config_path, string $sidecar_path ): bool {
		if ( ! $this->has_owned_definition( $config_path, $sidecar_path ) ) {
			return false;
		}

		$directory = dirname( $config_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- The configuration replacement boundary checks actual PHP-process writability without path-bearing warnings.
		if ( ! @is_dir( $directory ) || @is_link( $directory ) || ! @is_writable( $directory ) ) {
			$this->fail( 'config_directory_invalid', 'The WordPress configuration directory is not safe and writable.' );
		}
		$this->inspect_config_path( $config_path );

		return true;
	}

	/**
	 * Report whether the exact directory definition was inserted by this writer.
	 */
	public function has_owned_definition( string $config_path, string $sidecar_path ): bool {
		$this->assert_absolute_safe_path( $config_path, 'config_path_invalid' );
		$this->assert_absolute_safe_path( $sidecar_path, 'sidecar_path_invalid' );
		if ( $config_path === $sidecar_path ) {
			$this->fail( 'sidecar_path_invalid', 'The encrypted secrets path is not safe for automatic configuration.' );
		}

		$preflight = $this->inspect_config_path( $config_path, false );
		$candidate = $this->build_removal_candidate( $preflight['contents'], $sidecar_path );
		if ( null === $candidate ) {
			return false;
		}

		$this->validate_removal_candidate( $candidate, $sidecar_path );

		return true;
	}

	/**
	 * Report whether wp-config.php contains solely the exact unmodified Booster definition for this path.
	 */
	public function has_exclusive_owned_definition( string $config_path, string $sidecar_path ): bool {
		$this->assert_absolute_safe_path( $config_path, 'config_path_invalid' );
		$this->assert_absolute_safe_path( $sidecar_path, 'sidecar_path_invalid' );
		if ( $config_path === $sidecar_path ) {
			return false;
		}

		$config    = $this->inspect_config_path( $config_path, require_writable: false, require_owner: false );
		$candidate = $this->build_removal_candidate( $config['contents'], $sidecar_path );
		if ( null === $candidate ) {
			return false;
		}

		$this->validate_candidate( $config['contents'] );
		$this->validate_removal_candidate( $candidate, $sidecar_path );

		return true;
	}

	/**
	 * Inspect the selected config without granting edit or removal authority.
	 *
	 * @internal
	 * @return 'automatic'|'manual'|'unknown'
	 */
	public function storage_path_provenance( string $config_path, string $directory ): string {
		$this->assert_absolute_safe_path( $config_path, 'config_path_invalid' );
		$config = $this->inspect_config_path( $config_path, require_writable: false, require_owner: false );
		$tokens = $this->tokens( $config['contents'] );
		if ( $this->has_storage_marker( $tokens ) ) {
			return 'automatic';
		}

		return $this->has_direct_storage_definition( $tokens, $directory ) ? 'manual' : 'unknown';
	}

	/** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
	private function has_storage_marker( #[\SensitiveParameter] array $tokens ): bool {
		$marker = trim( self::OWNED_MARKER, ' /*.' );
		$found  = false;
		foreach ( $tokens as $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$comment = preg_replace( '/[\s*]+/', ' ', $token[1] );
			if ( null === $comment || 0 !== strcasecmp( trim( $comment, " /#.\t\n\r" ), $marker ) ) {
				continue;
			}
			if ( $found ) {
				$this->fail( 'owned_definition_ambiguous', 'The automatic encrypted secrets definition is ambiguous.' );
			}
			$found = true;
		}

		return $found;
	}

	/**
	 * Only an unconditional literal before imports or opaque code establishes provenance.
	 * Simple scalar definitions and the usual table prefix can precede it.
	 *
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function has_direct_storage_definition( #[\SensitiveParameter] array $tokens, string $directory ): bool {
		$tokens = array_values( array_filter( $tokens, static fn ( #[\SensitiveParameter] array|string $token ): bool => ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) );
		if ( T_OPEN_TAG !== ( $tokens[0][0] ?? null ) ) {
			return false;
		}

		$index = 1;
		if ( T_DECLARE === ( $tokens[1][0] ?? null ) ) {
			// A standalone strict_types directive must precede the operator's definition.
			if ( '(' !== ( $tokens[2] ?? null ) || T_STRING !== ( $tokens[3][0] ?? null )
				|| 0 !== strcasecmp( $tokens[3][1], 'strict_types' ) || '=' !== ( $tokens[4] ?? null )
				|| T_LNUMBER !== ( $tokens[5][0] ?? null ) || ! in_array( $tokens[5][1], array( '0', '1' ), true )
				|| ')' !== ( $tokens[6] ?? null ) || ';' !== ( $tokens[7] ?? null ) ) {
				return false;
			}
			$index = 8;
		}

		while ( isset( $tokens[ $index ] ) ) {
			$token = $tokens[ $index ];
			if ( ! is_array( $token ) ) {
				return false;
			}

			if ( T_IF === $token[0] ) {
				// WordPress's stock wp-config.php places this guard before operator constants.
				$guard       = array_map( static fn ( #[\SensitiveParameter] array|string $part ): string => is_array( $part ) ? $part[1] : $part, array_slice( $tokens, $index, 17 ) );
				$guard[5]    = $this->provenance_string( $tokens[ $index + 5 ] ?? null );
				$guard[11]   = $this->provenance_string( $tokens[ $index + 11 ] ?? null );
				$debug_value = $guard[13] ?? '';
				if ( ! in_array( $debug_value, array( 'false', 'true' ), true )
					|| array( 'if', '(', '!', 'defined', '(', 'WP_DEBUG', ')', ')', '{', 'define', '(', 'WP_DEBUG', ',', $debug_value, ')', ';', '}' ) !== $guard ) {
					return false;
				}
				$index += count( $guard );
				continue;
			}

			if ( in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true )
				&& in_array( strtolower( $token[1] ), array( 'define', '\define' ), true )
				&& '(' === ( $tokens[ $index + 1 ] ?? null ) && ',' === ( $tokens[ $index + 3 ] ?? null )
				&& ')' === ( $tokens[ $index + 5 ] ?? null ) && ';' === ( $tokens[ $index + 6 ] ?? null ) ) {
				$name   = $this->provenance_string( $tokens[ $index + 2 ] ?? null );
				$value  = $tokens[ $index + 4 ] ?? null;
				$index += 7;
			} elseif ( T_CONST === $token[0] && T_STRING === ( $tokens[ $index + 1 ][0] ?? null )
				&& '=' === ( $tokens[ $index + 2 ] ?? null ) && ';' === ( $tokens[ $index + 4 ] ?? null ) ) {
				$name   = $tokens[ $index + 1 ][1];
				$value  = $tokens[ $index + 3 ] ?? null;
				$index += 5;
			} elseif ( T_VARIABLE === $token[0] && '$table_prefix' === $token[1]
				&& '=' === ( $tokens[ $index + 1 ] ?? null ) && ';' === ( $tokens[ $index + 3 ] ?? null ) ) {
				$name   = '$table_prefix';
				$value  = $tokens[ $index + 2 ] ?? null;
				$index += 4;
			} else {
				return false;
			}

			if ( self::DIRECTORY_CONSTANT_NAME === $name ) {
				$literal = $this->provenance_string( $value );

				return null !== $literal && rtrim( $literal, '/' ) === $directory;
			}
			if ( null === $name || ! is_array( $value ) || ( ! in_array( $value[0], array( T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER ), true )
				&& ( T_STRING !== $value[0] || ! in_array( strtolower( $value[1] ), array( 'true', 'false', 'null' ), true ) ) ) ) {
				return false;
			}
		}

		return false;
	}

	/** @param array{0: int, 1: string, 2: int}|string|null $token */
	private function provenance_string( #[\SensitiveParameter] array|string|null $token ): ?string {
		// Escaped double-quoted strings need PHP's full escape semantics.
		return is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0]
			&& ( ! str_starts_with( $token[1], '"' ) || ! str_contains( $token[1], '\\' ) )
			? $this->decode_php_string_literal( $token[1] )
			: null;
	}

	private function edit(
		string $config_path,
		string $sidecar_path,
		bool $remove,
		?string $replacement_sidecar_path,
		bool &$replacement_attempted = false
	): bool {
		$this->assert_absolute_safe_path( $config_path, 'config_path_invalid' );
		$this->assert_absolute_safe_path( $sidecar_path, 'sidecar_path_invalid' );
		if ( null !== $replacement_sidecar_path ) {
			$this->assert_absolute_safe_path( $replacement_sidecar_path, 'sidecar_path_invalid' );
		}
		if ( $config_path === $sidecar_path ) {
			$this->fail( 'sidecar_path_invalid', 'The encrypted secrets path is not safe for automatic configuration.' );
		}
		if ( null !== $replacement_sidecar_path
			&& ( $config_path === $replacement_sidecar_path || $sidecar_path === $replacement_sidecar_path )
		) {
			$this->fail( 'sidecar_path_invalid', 'The replacement encrypted secrets path is not safe for automatic configuration.' );
		}

		$preflight = null;
		if ( $remove || null !== $replacement_sidecar_path ) {
			$preflight = $this->inspect_config_path( $config_path, false );
			$candidate = $remove
				? $this->build_removal_candidate( $preflight['contents'], $sidecar_path )
				: $this->build_retarget_candidate( $preflight['contents'], $sidecar_path, (string) $replacement_sidecar_path );
			if ( null === $candidate ) {
				return false;
			}
		}

		$directory = dirname( $config_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- The configuration replacement boundary checks actual PHP-process writability without path-bearing warnings.
		if ( ! @is_dir( $directory ) || @is_link( $directory ) || ! @is_writable( $directory ) ) {
			$this->fail( 'config_directory_invalid', 'The WordPress configuration directory is not safe and writable.' );
		}

		$writable_preflight = $this->inspect_config_path( $config_path );
		if ( null !== $preflight && ! $this->same_snapshot( $preflight, $writable_preflight ) ) {
			$this->fail( 'config_changed', 'The WordPress configuration changed before it could be edited.' );
		}
		$preflight   = $writable_preflight;
		$lock_path   = $config_path . self::LOCK_SUFFIX;
		$lock        = null;
		$lock_locked = false;

		try {
			$lock        = $this->acquire_verified_lock( $lock_path );
			$lock_locked = true;

			$locked = $this->inspect_config_path( $config_path );
			if ( ! $this->same_snapshot( $preflight, $locked ) ) {
				$this->fail( 'config_changed', 'The WordPress configuration changed before it could be edited.' );
			}

			$original  = $locked['contents'];
			$candidate = $remove
				? $this->build_removal_candidate( $original, $sidecar_path )
				: ( null === $replacement_sidecar_path
					? $this->build_candidate( $original, $sidecar_path )
					: $this->build_retarget_candidate( $original, $sidecar_path, $replacement_sidecar_path ) );
			if ( null === $candidate ) {
				return false;
			}
			if ( $remove ) {
				$this->validate_removal_candidate( $candidate, $sidecar_path );
			} elseif ( null !== $replacement_sidecar_path ) {
				$this->validate_retarget_candidate( $candidate, $sidecar_path, $replacement_sidecar_path );
			} else {
				$this->validate_candidate( $candidate );
			}

			$this->replace_config( $config_path, $candidate, $locked, $replacement_attempted );
		} finally {
			if ( is_resource( $lock ) ) {
				try {
					if ( $lock_locked ) {
						$this->cleanup_lock( $lock, $lock_path );
					}
				} finally {
					$this->release_lock( $lock );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native handle acquired for bounded reads, exclusive locking or atomic local replacement.
					fclose( $lock );
				}
			}
		}

		return true;
	}

	/**
	 * @return array{contents: string, dev: int, ino: int, mode: int, uid: int, gid: int, nlink: int, size: int, mtime: int, ctime: int}
	 */
	private function inspect_config_path( string $path, bool $require_writable = true, bool $require_owner = true ): array {
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- The configuration replacement boundary checks actual PHP-process writability without path-bearing warnings.
		if ( @is_link( $path ) || ! @is_file( $path ) || ( $require_writable && ! @is_writable( $path ) ) ) {
			$this->fail( 'config_file_invalid', 'The WordPress configuration is not a writable regular file.' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed config files fail closed without path-bearing lstat warnings.
		$path_stat = @lstat( $path );
		if ( false === $path_stat
			|| 0100000 !== ( $path_stat['mode'] & 0170000 )
			|| 1 !== $path_stat['nlink']
		) {
			$this->fail( 'config_file_invalid', 'The WordPress configuration is not a private single-link file.' );
		}
		if ( 0 !== ( $path_stat['mode'] & 0022 ) ) {
			$this->fail( 'config_permissions_unsafe', 'The WordPress configuration is group- or world-writable.' );
		}
		if ( $path_stat['size'] < 1 || $path_stat['size'] > self::MAX_BYTES ) {
			$this->fail( 'config_size_unsupported', 'The WordPress configuration has an unsupported size.' );
		}
		if ( $require_owner && function_exists( 'posix_geteuid' ) && posix_geteuid() !== $path_stat['uid'] ) {
			$this->fail( 'config_owner_invalid', 'The WordPress configuration is not owned by the current process owner.' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable or open_basedir-restricted config files fail closed without path-bearing warnings.
		if ( ! @is_readable( $path ) ) {
			$this->fail( 'config_read_failed', 'Could not open the WordPress configuration.' );
		}

		$handle = $this->open_config_for_read( $path );
		try {
			$handle_stat = fstat( $handle );
			if ( false === $handle_stat || ! $this->same_identity( $path_stat, $handle_stat ) ) {
				$this->fail( 'config_file_invalid', 'The WordPress configuration changed while it was opened.' );
			}

			$contents = PosixLockedFile::read_bounded_handle( $handle, self::MAX_BYTES, $handle_stat['size'] );
			if ( null === $contents ) {
				$this->fail( 'config_read_failed', 'Could not read the complete WordPress configuration.' );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native handle acquired for bounded reads, exclusive locking or atomic local replacement.
			fclose( $handle );
		}

		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrently removed config files fail closed without path-bearing lstat warnings.
		$after = @lstat( $path );
		if ( false === $after || ! $this->same_metadata( $path_stat, $after ) ) {
			$this->fail( 'config_changed', 'The WordPress configuration changed while it was read.' );
		}

		return array(
			'contents' => $contents,
			'dev'      => $after['dev'],
			'ino'      => $after['ino'],
			'mode'     => $after['mode'],
			'uid'      => $after['uid'],
			'gid'      => $after['gid'],
			'nlink'    => $after['nlink'],
			'size'     => $after['size'],
			'mtime'    => $after['mtime'],
			'ctime'    => $after['ctime'],
		);
	}

	private function build_candidate( #[\SensitiveParameter] string $original, string $sidecar_path ): string {
		$line_ending = $this->line_ending( $original );
		$tokens      = $this->tokens( $original );
		$offset      = 0;
		$marker_at   = array();

		foreach ( $tokens as $token ) {
			$text = is_array( $token ) ? $token[1] : $token;
			if ( is_array( $token )
				&& T_COMMENT === $token[0]
				&& self::MARKER === trim( $text )
			) {
				$line_start = strrpos( substr( $original, 0, $offset ), "\n" );
				$line_start = false === $line_start ? 0 : $line_start + 1;
				$prefix     = substr( $original, $line_start, $offset - $line_start );
				if ( '' !== trim( $prefix, " \t\r" ) ) {
					$this->fail( 'marker_invalid', 'The WordPress stop-editing marker is not on a supported line.' );
				}
				$marker_at[] = $line_start;
			}
			$offset += strlen( $text );
		}

		if ( 1 !== count( $marker_at ) ) {
			$this->fail( 'marker_invalid', 'The WordPress configuration must contain one standard stop-editing marker.' );
		}
		if ( $this->contains_literal_constant_definition( $tokens ) ) {
			$this->fail( 'constant_exists', 'The encrypted secrets path constant is already defined.' );
		}

		$definition  = self::OWNED_MARKER . $line_ending;
		$definition .= "define( '" . self::DIRECTORY_CONSTANT_NAME . "', " . $this->export_php_string( dirname( $sidecar_path ) ) . ' );' . $line_ending;
		$definition .= $line_ending;

		return substr( $original, 0, $marker_at[0] ) . $definition . substr( $original, $marker_at[0] );
	}

	private function build_removal_candidate( #[\SensitiveParameter] string $original, string $sidecar_path ): ?string {
		$span = $this->find_owned_definition_span( $original, $sidecar_path );
		if ( null === $span ) {
			return null;
		}

		return substr( $original, 0, $span['offset'] )
			. substr( $original, $span['offset'] + $span['length'] );
	}

	/**
	 * Locate the exact byte span of the writer-owned marker and definition block using PHP tokens.
	 *
	 * @return array{offset: int, length: int}|null
	 */
	private function find_owned_definition_span( #[\SensitiveParameter] string $original, string $sidecar_path ): ?array {
		$tokens  = $this->tokens( $original );
		$offset  = 0;
		$matches = array();

		foreach ( $tokens as $token ) {
			$text = is_array( $token ) ? $token[1] : $token;
			if ( is_array( $token )
				&& T_COMMENT === $token[0]
				&& self::OWNED_MARKER === $text
			) {
				foreach ( array( "\n", "\r\n" ) as $line_ending ) {
					$block = $this->owned_definition_block( $sidecar_path, $line_ending );
					if ( substr( $original, $offset, strlen( $block ) ) === $block ) {
						$matches[] = array(
							'offset' => $offset,
							'length' => strlen( $block ),
						);
					}
				}
			}
			$offset += strlen( $text );
		}

		if ( array() === $matches ) {
			return null;
		}
		if ( 1 !== count( $matches ) ) {
			$this->fail( 'owned_definition_ambiguous', 'The automatic encrypted secrets definition is ambiguous.' );
		}

		return $matches[0];
	}

	private function owned_definition_block( string $sidecar_path, string $line_ending ): string {
		return self::OWNED_MARKER . $line_ending
			. "define( '" . self::DIRECTORY_CONSTANT_NAME . "', " . $this->export_php_string( dirname( $sidecar_path ) ) . ' );' . $line_ending
			. $line_ending;
	}

	private function build_retarget_candidate(
		#[\SensitiveParameter] string $original,
		string $current_sidecar_path,
		string $replacement_sidecar_path
	): ?string {
		$span = $this->find_owned_definition_span( $original, $current_sidecar_path );
		if ( null === $span ) {
			return null;
		}

		$line_ending = $this->line_ending( $original );
		$replacement = $this->owned_definition_block( $replacement_sidecar_path, $line_ending );

		return substr( $original, 0, $span['offset'] )
			. $replacement
			. substr( $original, $span['offset'] + $span['length'] );
	}

	private function validate_removal_candidate( #[\SensitiveParameter] string $candidate, string $sidecar_path ): void {
		if ( strlen( $candidate ) > self::MAX_BYTES ) {
			$this->fail( 'config_size_unsupported', 'The edited WordPress configuration would exceed the size limit.' );
		}
		if ( null !== $this->build_removal_candidate( $candidate, $sidecar_path ) ) {
			$this->fail( 'candidate_parse_failed', 'The edited WordPress configuration retained the automatic definition.' );
		}
	}

	private function validate_retarget_candidate(
		#[\SensitiveParameter] string $candidate,
		string $current_sidecar_path,
		string $replacement_sidecar_path
	): void {
		$this->validate_candidate( $candidate );
		if ( null !== $this->build_removal_candidate( $candidate, $current_sidecar_path )
			|| null === $this->build_removal_candidate( $candidate, $replacement_sidecar_path )
		) {
			$this->fail( 'candidate_parse_failed', 'The edited WordPress configuration did not contain the expected replacement definition.' );
		}
	}

	private function validate_candidate( #[\SensitiveParameter] string $candidate ): void {
		if ( strlen( $candidate ) > self::MAX_BYTES ) {
			$this->fail( 'config_size_unsupported', 'The edited WordPress configuration would exceed the size limit.' );
		}

		$tokens = $this->tokens( $candidate );
		if ( ! $this->contains_literal_constant_definition( $tokens ) ) {
			$this->fail( 'candidate_parse_failed', 'The edited WordPress configuration did not contain the expected definition.' );
		}

		$definitions = 0;
		foreach ( $this->literal_constant_definitions( $tokens ) as $name ) {
			if ( self::DIRECTORY_CONSTANT_NAME === $name ) {
				++$definitions;
			}
			if ( self::UNSUPPORTED_FILE_CONSTANT_NAME === $name ) {
				$this->fail( 'candidate_parse_failed', 'The edited WordPress configuration retained a legacy encrypted secrets definition.' );
			}
		}
		if ( 1 !== $definitions ) {
			$this->fail( 'candidate_parse_failed', 'The edited WordPress configuration is ambiguous.' );
		}
	}

	/**
	 * @param array{contents: string, dev: int, ino: int, mode: int, uid: int, gid: int, nlink: int, size: int, mtime: int, ctime: int} $original
	 */
	private function replace_config( string $path, #[\SensitiveParameter] string $candidate, #[\SensitiveParameter] array $original, bool &$replacement_attempted ): void {
		$temporary = '';
		$replaced  = null;

		try {
			list( $temporary, $temporary_stat ) = $this->stage_temporary_config( dirname( $path ), $candidate, $original );

			$this->before_final_config_check( $path );
			$current = $this->inspect_config_path( $path );
			if ( ! $this->same_snapshot( $original, $current ) ) {
				$this->fail( 'config_changed', 'The WordPress configuration changed while it was being edited.' );
			}

			$replacement_attempted = true;
			if ( ! $this->replace_path( $temporary, $path ) ) {
				$replacement_attempted = false;
				$this->fail( 'replace_failed', 'Could not atomically replace the WordPress configuration.' );
			}
			$temporary = '';
			$replaced  = $temporary_stat;

			$installed          = $this->read_installed( $path );
			$installed_identity = array(
				'dev'   => $installed['dev'],
				'ino'   => $installed['ino'],
				'mode'  => $installed['mode'],
				'nlink' => $installed['nlink'],
			);
			if ( $candidate !== $installed['contents']
				|| ( $original['mode'] & 0777 ) !== ( $installed['mode'] & 0777 )
				|| $original['uid'] !== $installed['uid']
				|| $original['gid'] !== $installed['gid']
				|| ! $this->same_identity( $replaced, $installed_identity )
			) {
				$this->fail( 'replacement_readback_failed', 'The installed WordPress configuration failed verification.' );
			}
			$this->invalidate_opcode_cache( $path );
		} catch ( WpConfigPathWriteException $exception ) {
			if ( null !== $replaced ) {
				$this->attempt_rollback( $path, $original, $replaced );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception is propagated, not rendered.
			throw $exception;
		} catch ( Throwable $exception ) {
			if ( null !== $replaced ) {
				$this->attempt_rollback( $path, $original, $replaced );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous exception is retained, not rendered.
			throw new WpConfigPathWriteException(
				'filesystem_failure',
				'The WordPress configuration could not be updated safely.',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The chained filesystem exception is retained for rollback diagnostics, not rendered.
				$exception
			);
		} finally {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Temporary cleanup probe fails closed without path-bearing warnings.
			if ( '' !== $temporary && ( @is_file( $temporary ) || @is_link( $temporary ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Clean up only the same-directory temporary entry owned by this failed native replacement transaction without leaking paths if raced.
				@unlink( $temporary );
			}
		}
	}

	/**
	 * Write, verify, preserve permissions/ownership and close a staged temporary wp-config file.
	 *
	 * @param array{contents: string, dev: int, ino: int, mode: int, uid: int, gid: int, nlink: int, size: int, mtime: int, ctime: int} $original
	 * @return array{0: string, 1: array{dev: int, ino: int, mode: int, uid: int, gid: int, nlink: int}}
	 */
	private function stage_temporary_config( string $directory, #[\SensitiveParameter] string $contents, #[\SensitiveParameter] array $original ): array {
		list( $temporary, $handle ) = $this->create_temporary( $directory );
		try {
			$this->assert_temporary_handle( $handle, $temporary );
			if ( ! $this->change_permissions( $temporary, 0600 ) ) {
				$this->fail( 'temporary_permissions_failed', 'Could not secure the temporary WordPress configuration.' );
			}
			if ( ! $this->preserve_ownership( $temporary, $original['uid'], $original['gid'] ) ) {
				$this->fail( 'temporary_ownership_failed', 'Could not preserve WordPress configuration ownership.' );
			}
			$this->assert_temporary_handle( $handle, $temporary );

			if ( ! PosixLockedFile::write_all( $handle, $contents, $this->write_handle( ... ) ) ) {
				$this->fail( 'temporary_write_failed', 'Could not write the complete edited WordPress configuration.' );
			}
			if ( ! $this->flush_handle( $handle ) ) {
				$this->fail( 'temporary_flush_failed', 'Could not flush the edited WordPress configuration.' );
			}
			if ( ! $this->sync_handle( $handle ) ) {
				$this->fail( 'temporary_sync_failed', 'Could not synchronize the edited WordPress configuration.' );
			}
			if ( $contents !== $this->read_back( $temporary ) ) {
				$this->fail( 'temporary_readback_failed', 'The edited WordPress configuration failed its read-back check.' );
			}
			if ( ! $this->change_permissions( $temporary, $original['mode'] & 0777 ) || ! $this->sync_handle( $handle ) ) {
				$this->fail( 'temporary_permissions_failed', 'Could not preserve WordPress configuration permissions.' );
			}

			$temporary_stat = fstat( $handle );
			if ( false === $temporary_stat
				|| ! PosixLockedFile::is_regular_single_link( $temporary_stat )
				|| ( $original['mode'] & 0777 ) !== ( $temporary_stat['mode'] & 0777 )
				|| $original['uid'] !== $temporary_stat['uid']
				|| $original['gid'] !== $temporary_stat['gid']
			) {
				$this->fail( 'temporary_metadata_invalid', 'The edited WordPress configuration metadata could not be verified.' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the staged native handle before atomic rename.
			fclose( $handle );
			$handle = null;

			return array( $temporary, $temporary_stat );
		} catch ( Throwable $failure ) {
			if ( is_resource( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the staged handle on failure before cleaning up its temporary file.
				fclose( $handle );
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Temporary cleanup probe fails closed without path-bearing warnings.
			if ( @is_file( $temporary ) || @is_link( $temporary ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Clean up only the same-directory temporary entry owned by this failed staging step without leaking paths if raced.
				@unlink( $temporary );
			}
			throw $failure;
		}
	}

	/**
	 * @param array{contents: string, dev: int, ino: int, mode: int, uid: int, gid: int, nlink: int, size: int, mtime: int, ctime: int} $original
	 * @param array{dev: int, ino: int} $replaced
	 */
	private function attempt_rollback( string $path, #[\SensitiveParameter] array $original, array $replaced ): void {
		$temporary = '';
		try {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrently removed config files abort rollback without path-bearing lstat warnings.
			$current = @lstat( $path );
			if ( false === $current || ! $this->same_identity( $replaced, $current ) || 1 !== $current['nlink'] ) {
				return;
			}

			list( $temporary ) = $this->stage_temporary_config( dirname( $path ), $original['contents'], $original );
			if ( $this->replace_path( $temporary, $path ) ) {
				$temporary = '';
			}
		} catch ( Throwable ) {
			// The original bytes remain in memory only; rollback is deliberately best-effort.
			return;
		} finally {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Temporary cleanup probe fails closed without path-bearing warnings.
			if ( '' !== $temporary && ( @is_file( $temporary ) || @is_link( $temporary ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Clean up only the same-directory temporary entry owned by this failed rollback transaction without leaking paths if raced.
				@unlink( $temporary );
			}
		}
	}

	/**
	 * @return list<array{0: int, 1: string, 2: int}|string>
	 */
	private function tokens( #[\SensitiveParameter] string $contents ): array {
		try {
			/** @var list<array{0: int, 1: string, 2: int}|string> $tokens */
			$tokens = token_get_all( $contents, TOKEN_PARSE );
		} catch ( ParseError ) {
			// Do not chain ParseError: its internal token_get_all() frame can retain raw wp-config.php contents.
			throw new WpConfigPathWriteException(
				'config_parse_failed',
				'The WordPress configuration does not parse as supported PHP.'
			);
		}

		return $tokens;
	}

	/**
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function contains_literal_constant_definition( #[\SensitiveParameter] array $tokens ): bool {
		foreach ( $this->literal_constant_definitions( $tokens ) as $name ) {
			if ( in_array( $name, array( self::DIRECTORY_CONSTANT_NAME, self::UNSUPPORTED_FILE_CONSTANT_NAME ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 * @return list<string>
	 */
	private function literal_constant_definitions( #[\SensitiveParameter] array $tokens ): array {
		$names = array();
		foreach ( $tokens as $index => $token ) {
			if ( is_array( $token ) && T_CONST === $token[0] && ! $this->has_member_or_function_prefix( $tokens, $index ) ) {
				foreach ( $this->literal_const_names( $tokens, $index ) as $name ) {
					$names[] = $name;
				}
				continue;
			}
			if ( $this->is_define_token( $tokens, $index ) ) {
				$name = $this->literal_define_name( $tokens, $index );
				if ( null !== $name ) {
					$names[] = $name;
				}
			}
		}

		return $names;
	}

	/**
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function is_define_token( #[\SensitiveParameter] array $tokens, int $index ): bool {
		$token = $tokens[ $index ] ?? null;
		if ( ! is_array( $token ) ) {
			return false;
		}
		$matches_name = ( T_STRING === $token[0] && 0 === strcasecmp( $token[1], 'define' ) )
			|| ( T_NAME_FULLY_QUALIFIED === $token[0] && 0 === strcasecmp( $token[1], '\define' ) )
			|| ( T_NAME_RELATIVE === $token[0] && 0 === strcasecmp( $token[1], 'namespace\define' ) );

		return $matches_name && ! $this->has_member_or_function_prefix( $tokens, $index );
	}

	/**
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function has_member_or_function_prefix( #[\SensitiveParameter] array $tokens, int $index ): bool {
		for ( $previous = $index - 1; $previous >= 0; --$previous ) {
			$candidate = $tokens[ $previous ];
			if ( is_array( $candidate )
				&& in_array( $candidate[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			) {
				continue;
			}

			return is_array( $candidate )
				&& in_array( $candidate[0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true );
		}

		return false;
	}

	/**
	 * Collect every constant identifier declared by a `const` statement, including comma-separated lists.
	 *
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 * @return list<string>
	 */
	private function literal_const_names( #[\SensitiveParameter] array $tokens, int $const_at ): array {
		$names          = array();
		$depth          = 0;
		$expecting_name = true;
		$last_name      = null;

		for ( $index = $const_at + 1; isset( $tokens[ $index ] ); ++$index ) {
			$token = $tokens[ $index ];
			if ( is_array( $token )
				&& in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			) {
				continue;
			}
			if ( 0 === $depth && ';' === $token ) {
				break;
			}
			if ( in_array( $token, array( '(', '[', '{' ), true )
				|| ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) )
			) {
				++$depth;
				continue;
			}
			if ( in_array( $token, array( ')', ']', '}' ), true ) ) {
				$depth = max( 0, $depth - 1 );
				continue;
			}
			if ( 0 !== $depth ) {
				continue;
			}
			if ( ',' === $token ) {
				$expecting_name = true;
				$last_name      = null;
				continue;
			}
			if ( ! $expecting_name ) {
				continue;
			}
			if ( is_array( $token ) && T_STRING === $token[0] ) {
				$last_name = $token[1];
			} elseif ( '=' === $token ) {
				if ( null !== $last_name ) {
					$names[] = $last_name;
				}
				$expecting_name = false;
				$last_name      = null;
			}
		}

		return $names;
	}

	/**
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function literal_define_name( #[\SensitiveParameter] array $tokens, int $define_at ): ?string {
		$index = $define_at + 1;
		$this->skip_trivia( $tokens, $index );
		if ( '(' !== ( $tokens[ $index ] ?? null ) ) {
			return null;
		}
		++$index;
		$this->skip_trivia( $tokens, $index );
		$literal = $tokens[ $index ] ?? null;
		if ( ! is_array( $literal ) || T_CONSTANT_ENCAPSED_STRING !== $literal[0] ) {
			return null;
		}

		$value = $this->decode_php_string_literal( $literal[1] );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function skip_trivia( #[\SensitiveParameter] array $tokens, int &$index ): void {
		while ( isset( $tokens[ $index ] )
			&& is_array( $tokens[ $index ] )
			&& in_array( $tokens[ $index ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
		) {
			++$index;
		}
	}

	private function decode_php_string_literal( #[\SensitiveParameter] string $literal ): ?string {
		if ( strlen( $literal ) < 2 ) {
			return null;
		}
		$quote = $literal[0];
		if ( "'" === $quote ) {
			return str_replace(
				array( "\\'", '\\\\' ),
				array( "'", '\\' ),
				substr( $literal, 1, -1 )
			);
		}
		if ( '"' === $quote ) {
			return stripcslashes( substr( $literal, 1, -1 ) );
		}

		return null;
	}

	private function export_php_string( string $value ): string {
		return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $value ) . "'";
	}

	private function line_ending( #[\SensitiveParameter] string $contents ): string {
		$without_cr_lf = str_replace( "\r\n", '', $contents );
		if ( str_contains( $without_cr_lf, "\r" ) ) {
			$this->fail( 'line_endings_unsupported', 'The WordPress configuration uses unsupported line endings.' );
		}
		if ( str_contains( $contents, "\r\n" ) && str_contains( $without_cr_lf, "\n" ) ) {
			$this->fail( 'line_endings_unsupported', 'The WordPress configuration uses mixed line endings.' );
		}

		return str_contains( $contents, "\r\n" ) ? "\r\n" : "\n";
	}

	private function assert_absolute_safe_path( string $path, string $reason ): void {
		if ( ! PosixLockedFile::is_absolute_canonical_path( $path ) ) {
			$this->fail( $reason, 'The supplied path is not an absolute safe POSIX file path.' );
		}
	}

	/**
	 * @param array<string, int|string> $first
	 * @param array<string, int|string> $second
	 */
	private function same_snapshot( #[\SensitiveParameter] array $first, #[\SensitiveParameter] array $second ): bool {
		return $first === $second;
	}

	/**
	 * @param array{dev:int,ino:int}                     $first
	 * @param array{dev:int,ino:int,mode:int,nlink:int} $second
	 */
	private function same_identity( array $first, array $second ): bool {
		return PosixLockedFile::same_inode( $first, $second )
			&& PosixLockedFile::is_regular_single_link( $second );
	}

	/**
	 * @param array<int|string, int> $first
	 * @param array<int|string, int> $second
	 */
	private function same_metadata( array $first, array $second ): bool {
		return PosixLockedFile::same_metadata( $first, $second );
	}

	/**
	 * Acquire an exclusive lock whose inode still matches the live lock path
	 * after flock() returns, so unlinking on release cannot race a waiter.
	 *
	 * @return resource
	 */
	private function acquire_verified_lock( string $lock_path ): mixed {
		for ( $attempt = 0; $attempt < 4; ++$attempt ) {
			$lock = $this->open_lock( $lock_path );
			try {
				$initial_stat = fstat( $lock );
				if ( false === $initial_stat
					|| 0100000 !== ( $initial_stat['mode'] & 0170000 )
					|| ( function_exists( 'posix_geteuid' ) && posix_geteuid() !== $initial_stat['uid'] ) ) {
					$this->fail( 'lock_invalid', 'The WordPress configuration edit lock is not safe.' );
				}
				if ( ! $this->acquire_lock( $lock ) ) {
					$this->fail( 'lock_failed', 'Could not lock the WordPress configuration for editing.' );
				}
				if ( ! $this->lock_handle_matches_path( $lock, $lock_path ) ) {
					$this->release_lock( $lock );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the stale lock descriptor before retrying after a concurrent unlink.
					fclose( $lock );
					continue;
				}
				if ( ! $this->change_permissions( $lock_path, 0600 ) ) {
					$this->fail( 'lock_permissions_failed', 'Could not secure the WordPress configuration edit lock.' );
				}
				$this->assert_lock_handle( $lock, $lock_path );
				$lock_stat = fstat( $lock );
				if ( false === $lock_stat || 0600 !== ( $lock_stat['mode'] & 0777 ) ) {
					$this->fail( 'lock_permissions_failed', 'Could not secure the WordPress configuration edit lock.' );
				}

				return $lock;
			} catch ( Throwable $failure ) {
				$this->release_lock( $lock );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the lock handle on failure before propagating the exception.
				fclose( $lock );
				throw $failure;
			}
		}

		$this->fail( 'lock_invalid', 'The WordPress configuration edit lock is not safe.' );
	}

	/**
	 * @param resource $lock
	 */
	private function cleanup_lock( mixed $lock, string $lock_path ): void {
		if ( ! $this->lock_handle_matches_path( $lock, $lock_path ) ) {
			return;
		}
		$lock_stat = fstat( $lock );
		if ( false === $lock_stat || 0 !== $lock_stat['size'] || 0600 !== ( $lock_stat['mode'] & 0777 ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Remove our verified 0-byte 0600 edit lock while still holding LOCK_EX without leaking paths if raced.
		@unlink( $lock_path );
	}

	/**
	 * @param resource $lock
	 */
	private function lock_handle_matches_path( mixed $lock, string $path ): bool {
		return PosixLockedFile::handle_matches_path( $lock, $path, true, true );
	}

	/**
	 * @param resource $lock
	 */
	private function assert_lock_handle( mixed $lock, string $path ): void {
		if ( ! $this->lock_handle_matches_path( $lock, $path ) ) {
			$this->fail( 'lock_invalid', 'The WordPress configuration edit lock is not safe.' );
		}
	}

	/**
	 * @param resource $handle
	 */
	private function assert_temporary_handle( mixed $handle, string $path ): void {
		if ( ! PosixLockedFile::handle_matches_path( $handle, $path ) ) {
			$this->fail( 'temporary_file_invalid', 'The temporary WordPress configuration is not safe.' );
		}
	}

	private function preserve_ownership( string $path, int $uid, int $gid ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrently removed temporary files fail closed without path-bearing lstat warnings.
		$stat = @lstat( $path );
		if ( false === $stat ) {
			return false;
		}
		if ( $stat['uid'] !== $uid && ! $this->change_owner( $path, $uid ) ) {
			return false;
		}
		if ( $stat['gid'] !== $gid && ! $this->change_group( $path, $gid ) ) {
			return false;
		}

		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrently removed temporary files fail closed without path-bearing lstat warnings.
		$stat = @lstat( $path );

		return false !== $stat && $stat['uid'] === $uid && $stat['gid'] === $gid;
	}

	protected function before_final_config_check( string $config_path ): void {
	}

	protected function invalidate_opcode_cache( string $config_path ): void {
		if ( function_exists( 'opcache_invalidate' ) ) {
			opcache_invalidate( $config_path, true );
		}
	}

	/**
	 * @return resource
	 */
	protected function open_config_for_read( string $path ): mixed {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Native read handles permit bounded reads and handle/path inode validation without emitting path-bearing warnings on failure.
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			$this->fail( 'config_read_failed', 'Could not open the WordPress configuration.' );
		}

		return $handle;
	}

	/**
	 * @return resource
	 */
	protected function open_lock( string $path ): mixed {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink check fails closed without path-bearing warnings under open_basedir.
		if ( @is_link( $path ) ) {
			$this->fail( 'lock_invalid', 'The WordPress configuration edit lock is not safe.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- The lock requires a native handle for flock and fstat without truncating existing bytes or emitting path-bearing warnings on failure.
		$handle = @fopen( $path, 'c+b' );
		if ( false === $handle ) {
			$this->fail( 'lock_open_failed', 'Could not open the WordPress configuration edit lock.' );
		}

		return $handle;
	}

	/**
	 * @param resource $lock
	 */
	protected function acquire_lock( mixed $lock ): bool {
		return flock( $lock, LOCK_EX );
	}

	/**
	 * @param resource $lock
	 */
	protected function release_lock( mixed $lock ): void {
		flock( $lock, LOCK_UN );
	}

	/**
	 * @return array{0: string, 1: resource}
	 */
	protected function create_temporary( string $directory ): array {
		$created = PosixLockedFile::create_exclusive_temporary( $directory, self::TEMP_PREFIX, '.php' );
		if ( null === $created ) {
			$this->fail( 'temporary_create_failed', 'Could not create a private temporary WordPress configuration.' );
		}

		return $created;
	}

	protected function change_permissions( string $path, int $mode ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.PHP.NoSilencedErrors.Discouraged -- Set and verify native POSIX permission bits on the private file without emitting path-bearing warnings on failure.
		return @chmod( $path, $mode );
	}

	protected function change_owner( string $path, int $uid ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chown, WordPress.PHP.NoSilencedErrors.Discouraged -- Atomic wp-config replacement must preserve the verified original native owner without emitting path-bearing warnings on failure.
		return @chown( $path, $uid );
	}

	protected function change_group( string $path, int $gid ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chgrp, WordPress.PHP.NoSilencedErrors.Discouraged -- Atomic wp-config replacement must preserve the verified original native group without emitting path-bearing warnings on failure.
		return @chgrp( $path, $gid );
	}

	/**
	 * @param resource $handle
	 */
	protected function write_handle( mixed $handle, #[\SensitiveParameter] string $contents ): int|false {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write through the verified native handle so short writes and flush failures preserve the atomic replacement boundary.
		return fwrite( $handle, $contents );
	}

	/**
	 * @param resource $handle
	 */
	protected function flush_handle( mixed $handle ): bool {
		return fflush( $handle );
	}

	/**
	 * Each synchronization can fail independently, including after permissions change.
	 *
	 * @param resource $handle
	 * @phpstan-impure
	 */
	protected function sync_handle( mixed $handle ): bool {
		return ! function_exists( 'fsync' ) || fsync( $handle );
	}

	protected function read_back( string $path ): string|false {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Read back exact local wp-config bytes to verify the same-directory replacement transaction without emitting path-bearing warnings on failure.
		return @file_get_contents( $path );
	}

	protected function replace_path( string $source, string $destination ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Same-directory native rename supplies the atomic replacement required by the verified local-file transaction without emitting path-bearing warnings on failure.
		return @rename( $source, $destination );
	}

	/**
	 * @return array{contents: string, dev: int, ino: int, mode: int, uid: int, gid: int, nlink: int, size: int, mtime: int, ctime: int}
	 */
	protected function read_installed( string $path ): array {
		$snapshot = $this->inspect_config_path( $path );
		$this->tokens( $snapshot['contents'] );

		return $snapshot;
	}

	private function fail( string $reason, string $message ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These values form an exception, not output.
		throw new WpConfigPathWriteException( $reason, $message );
	}
}
