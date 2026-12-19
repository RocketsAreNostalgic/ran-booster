<?php
/**
 * Private secrets-storage location discovery and configured-path boundary validation.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Secrets;

use RAN\UpdaterSupport\V1\TargetWorkingCopy;

// Candidate discovery must inspect native paths rather than a WordPress transport.

/**
 * Suggests and validates site-specific secrets paths outside known public and VCS boundaries.
 */
final class PrivateLocationCandidateResolver {

	private const array PUBLIC_WEB_ROOT_BASENAMES = array(
		'public_html',
		'htdocs',
		'www',
		'httpdocs',
		'public',
		'web',
		'html',
	);

	private string $temporary_root;

	public function __construct( ?string $temporary_root = null ) {
		$raw_temp = $temporary_root ?? sys_get_temp_dir();
		if ( self::is_excluded_by_open_basedir( $raw_temp ) ) {
			$this->temporary_root = $raw_temp;
			return;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unresolvable or open_basedir-restricted temp paths fall back cleanly without path-bearing warnings.
		$resolved_temporary   = @realpath( $raw_temp );
		$this->temporary_root = false === $resolved_temporary ? $raw_temp : $resolved_temporary;
	}

	/**
	 * Report whether an active open_basedir restriction excludes $path without emitting warnings.
	 *
	 * @internal Shared by candidate boundary checks, wp-config lookup, and storage reachability diagnostics.
	 */
	public static function is_excluded_by_open_basedir( string $path, ?string $open_basedir = null ): bool {
		if ( null === $open_basedir ) {
			$raw          = ini_get( 'open_basedir' );
			$open_basedir = is_string( $raw ) ? trim( $raw ) : '';
		} else {
			$open_basedir = trim( $open_basedir );
		}
		if ( '' === $open_basedir ) {
			return false;
		}

		$entries = array_filter(
			array_map( 'trim', explode( PATH_SEPARATOR, $open_basedir ) ),
			static fn ( string $entry ): bool => '' !== $entry
		);
		if ( array() === $entries ) {
			return false;
		}

		$normalized_path = PosixLockedFile::normalize_path( $path );
		foreach ( $entries as $entry ) {
			if ( self::path_within_basedir_entry( $normalized_path, PosixLockedFile::normalize_path( $entry ) ) ) {
				return false;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Allowed open_basedir roots may be symlinks or missing; resolve best-effort without warnings.
			$real_entry = @realpath( $entry );
			if ( is_string( $real_entry ) && self::path_within_basedir_entry( $normalized_path, PosixLockedFile::normalize_path( $real_entry ) ) ) {
				return false;
			}
		}

		return true;
	}

	private static function path_within_basedir_entry( string $path, string $entry ): bool {
		if ( '/' === $entry ) {
			return str_starts_with( $path, '/' );
		}

		return $path === $entry || str_starts_with( $path, $entry . '/' );
	}

	/**
	 * Suggest one randomized automatic secrets path after verifying HTTP DOCUMENT_ROOT context.
	 *
	 * @param array<array-key, mixed>|null $discarded        Previous contents are discarded before candidate discovery.
	 * @param-out list<array{directory:string,code:string,reason:string,component:string|null}> $discarded
	 * @param list<string>                 $extra_boundaries Additional canonical unsafe directories (for example relocated WP_PLUGIN_DIR).
	 */
	public function resolve(
		string $wordpress_root,
		string $content_dir,
		string $plugin_dir,
		?string $document_root = null,
		?array &$discarded = null,
		array $extra_boundaries = array()
	): ?string {
		$discarded     = array();
		$document_root = $this->normalize_document_root( $document_root );
		if ( null === $document_root ) {
			return null;
		}

		$primary = $this->boundary_roots( array( $wordpress_root, $content_dir, $plugin_dir, $document_root ) );
		$extra   = $this->boundary_roots( $extra_boundaries );
		if ( null === $primary || null === $extra ) {
			return null;
		}

		$private_base = $this->automatic_private_base( $primary );
		if ( null === $private_base ) {
			return null;
		}

		$token     = bin2hex( random_bytes( 16 ) );
		$candidate = $private_base . '/.ran-booster/' . $token . '/ran-booster-store.json';
		if ( ! $this->automatic_context_allows( $candidate, $wordpress_root, $document_root ) ) {
			return null;
		}

		$boundaries = array_values( array_unique( array_merge( $primary, $extra ) ) );
		$failure    = $this->configured_path_failure( $candidate, $boundaries, $private_base );
		if ( null !== $failure ) {
			$discarded[] = array(
				'directory' => dirname( $candidate ),
				'code'      => $failure['code'],
				'reason'    => $failure['message'],
				'component' => $failure['component'],
			);

			return null;
		}

		return $candidate;
	}

	/**
	 * Compute the deterministic automatic .ran-booster parent directory for this site.
	 *
	 * @param list<string> $extra_boundaries Additional canonical unsafe directories (for example relocated WP_PLUGIN_DIR).
	 */
	public function automatic_storage_base(
		string $wordpress_root,
		string $content_dir,
		string $plugin_dir,
		?string $document_root = null,
		array $extra_boundaries = array()
	): ?string {
		$primary = $this->boundary_roots(
			array(
				$wordpress_root,
				$content_dir,
				$plugin_dir,
				$this->normalize_document_root( $document_root ),
			)
		);
		$extra   = $this->boundary_roots( $extra_boundaries );
		if ( null === $primary || null === $extra ) {
			return null;
		}
		$private_base = $this->automatic_private_base( $primary );
		if ( null === $private_base ) {
			return null;
		}

		$base = $private_base . '/.ran-booster';
		foreach ( $extra as $boundary ) {
			if ( $this->contains( $boundary, $base ) ) {
				return null;
			}
		}

		return $base;
	}

	/**
	 * Validate a configured automatic or operator secrets path without creating or modifying it.
	 *
	 * @param list<string>                                                      $extra_boundaries Additional canonical unsafe directories (for example relocated WP_PLUGIN_DIR).
	 * @param array{code:string,message:string,component:string|null}|null      $failure          Optional out-parameter receiving the failing rule and component on rejection.
	 * @param-out array{code:string,message:string,component:string|null}|null  $failure
	 */
	public function validate_configured(
		string $candidate,
		string $wordpress_root,
		string $content_dir,
		string $plugin_dir,
		?string $document_root = null,
		bool $operator_configured = false,
		bool $verified_automatic = false,
		array $extra_boundaries = array(),
		?array &$failure = null
	): bool {
		$failure       = null;
		$document_root = $this->normalize_document_root( $document_root );
		$boundaries    = $this->boundary_roots(
			array_merge( array( $wordpress_root, $content_dir, $plugin_dir, $document_root ), $extra_boundaries )
		);
		if ( null === $boundaries ) {
			$failure = $this->failure(
				'site_boundaries_unresolvable',
				'One or more WordPress or webroot directories could not be resolved to a real non-symlinked path.'
			);

			return false;
		}
		if ( ! $operator_configured && ! $this->automatic_context_allows( $candidate, $wordpress_root, $document_root, $verified_automatic ) ) {
			$failure = $this->failure(
				'automatic_context_unavailable',
				'Automatic storage validation requires a canonical DOCUMENT_ROOT outside named public webroot directories.',
				$document_root
			);

			return false;
		}

		$anchor  = $this->configured_private_anchor( $candidate );
		$failure = $this->configured_path_failure( $candidate, $boundaries, $anchor );

		return null === $failure;
	}

	/**
	 * @param list<string> $boundaries
	 * @return array{code:string,message:string,component:string|null}|null
	 */
	private function configured_path_failure( string $candidate, array $boundaries, ?string $private_base ): ?array {
		if ( ! PosixLockedFile::is_absolute_canonical_path( $candidate ) || 'ran-booster-store.json' !== basename( $candidate ) ) {
			return $this->failure( 'invalid_candidate_path', 'The candidate is not a valid absolute ran-booster-store.json path.' );
		}
		if ( $this->is_temporary_directory( $candidate ) ) {
			return $this->failure( 'temporary_storage', 'The candidate is inside the operating system temporary directory.' );
		}
		foreach ( $boundaries as $boundary ) {
			if ( $this->contains( $boundary, $candidate ) ) {
				return $this->failure( 'inside_unsafe_boundary', 'The candidate is inside a public web or version-control directory.', $boundary );
			}
		}
		for ( $ancestor = dirname( $candidate ); '/' !== $ancestor; $ancestor = dirname( $ancestor ) ) {
			if ( self::is_excluded_by_open_basedir( $ancestor ) ) {
				continue;
			}
			if ( TargetWorkingCopy::is_working_copy( $ancestor ) ) {
				return $this->failure( 'inside_unsafe_boundary', 'The candidate is inside a public web or version-control directory.', $ancestor );
			}
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted private anchors fail closed without path-bearing warnings.
		if ( null !== $private_base && ( self::is_excluded_by_open_basedir( $private_base ) || ! @is_dir( $private_base ) || @is_link( $private_base ) ) ) {
			return $this->failure( 'private_anchor_unavailable', 'The private account directory is missing, is not a directory or is a symbolic link.', $private_base );
		}

		$parts   = explode( '/', ltrim( $candidate, '/' ) );
		$current = '';
		foreach ( $parts as $index => $part ) {
			$current .= '/' . $part;
			if ( self::is_excluded_by_open_basedir( $current ) ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Non-existent or open_basedir-restricted path components are skipped during prefix walk without path-bearing warnings.
			if ( ! @file_exists( $current ) && ! @is_link( $current ) ) {
				continue;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed path components fail closed without path-bearing lstat warnings.
			$stat = @lstat( $current );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrently restricted components fail closed without path-bearing warnings.
			if ( false === $stat || @is_link( $current ) ) {
				return $this->failure( 'symlink_or_unreadable_component', 'A path component is a symbolic link or could not be inspected.', $current );
			}
			$is_target = array_key_last( $parts ) === $index;
			$file_type = $stat['mode'] & 0170000;
			if ( $is_target ) {
				if ( 0100000 !== $file_type ) {
					return $this->failure( 'storage_file_not_regular', 'The existing storage target is not a regular file.', $current );
				}
				if ( 1 !== $stat['nlink'] ) {
					return $this->failure( 'storage_file_hard_linked', 'The existing storage target has more than one hard link.', $current );
				}
				continue;
			}
			if ( 0040000 !== $file_type ) {
				return $this->failure( 'path_component_not_directory', 'A path component is not a directory.', $current );
			}

			$above_private_base = null !== $private_base && ! $this->contains( $private_base, $current );
			if ( $above_private_base ) {
				if ( 0 !== ( $stat['mode'] & 0002 ) ) {
					return $this->failure( 'world_writable_host_ancestor', 'A host directory is writable by every local user, so the private account path could be replaced.', $current );
				}
				if ( 0 !== ( $stat['mode'] & 0020 ) && ! $this->trusted_host_group_boundary( $current, $stat ) ) {
					return $this->failure( 'php_accessible_group_writable_ancestor', 'A group-writable host directory is owned by, writable by or grouped with the PHP process, so the private account path could be replaced.', $current );
				}
				continue;
			}

			if ( 0 !== ( $stat['mode'] & 0022 ) ) {
				return $this->failure( 'broad_private_path_permissions', 'A private path component is writable by its group or by other users.', $current );
			}
			if ( $current === $private_base
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- The trust boundary depends on writability by the actual PHP process, including host-group ancestor checks, without path-bearing warnings.
				&& ( ! @is_writable( $current ) || ( function_exists( 'posix_geteuid' ) && posix_geteuid() !== $stat['uid'] ) )
			) {
				return $this->failure( 'private_anchor_not_owned', 'The private account directory is not writable and owned by the PHP process user.', $current );
			}
		}

		return null;
	}

	/** @param array<string|int,int> $stat */
	private function trusted_host_group_boundary( string $path, array $stat ): bool {
		// A group outside PHP's identity is treated as the host control plane.
		if ( ! function_exists( 'posix_geteuid' )
			|| ! function_exists( 'posix_getegid' )
			|| ! function_exists( 'posix_getgroups' )
		) {
			return false;
		}

		$effective_user  = posix_geteuid();
		$effective_group = posix_getegid();
		$process_groups  = posix_getgroups();
		clearstatcache( true, $path );

		return $effective_user !== $stat['uid']
			&& is_array( $process_groups )
			&& $effective_group !== $stat['gid']
			&& ! in_array( $stat['gid'], $process_groups, true )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- The trust boundary depends on writability by the actual PHP process, including host-group ancestor checks, without path-bearing warnings.
			&& ! @is_writable( $path );
	}

	/** @return array{code:string,message:string,component:string|null} */
	private function failure( string $code, string $message, ?string $component = null ): array {
		return array(
			'code'      => $code,
			'message'   => $message,
			'component' => $component,
		);
	}

	/** @param list<string> $boundaries */
	private function automatic_private_base( array $boundaries ): ?string {
		usort( $boundaries, static fn ( string $left, string $right ): int => strlen( $left ) <=> strlen( $right ) );
		$outermost = $boundaries[0] ?? null;
		if ( null === $outermost ) {
			return null;
		}
		foreach ( $boundaries as $boundary ) {
			if ( ! $this->contains( $outermost, $boundary ) ) {
				return null;
			}
		}

		$private_base = dirname( $outermost );

		return '/' === $private_base
			|| $this->is_temporary_directory( $private_base )
			? null
			: $private_base;
	}

	private function configured_private_anchor( string $candidate ): ?string {
		if ( ! PosixLockedFile::is_absolute_canonical_path( $candidate ) || ! function_exists( 'posix_geteuid' ) ) {
			return null;
		}

		$effective_user = posix_geteuid();
		$anchor         = null;
		$current        = dirname( $candidate );
		while ( '/' !== $current && '' !== $current ) {
			if ( self::is_excluded_by_open_basedir( $current ) ) {
				if ( null !== $anchor ) {
					break;
				}
				$current = dirname( $current );
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Non-existent or open_basedir-restricted ancestors are skipped while locating the private anchor without path-bearing warnings.
			if ( ! @file_exists( $current ) && ! @is_link( $current ) ) {
				if ( null !== $anchor ) {
					break;
				}
				$current = dirname( $current );
				continue;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or concurrently removed ancestors fail closed without path-bearing lstat warnings.
			$stat = @lstat( $current );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Concurrently restricted ancestors fail closed without path-bearing warnings.
			if ( false === $stat || @is_link( $current ) || 0040000 !== ( $stat['mode'] & 0170000 ) ) {
				return null;
			}
			if ( $effective_user !== $stat['uid']
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- The trust boundary depends on writability by the actual PHP process, including host-group ancestor checks, without path-bearing warnings.
				|| ! @is_writable( $current )
			) {
				break;
			}

			$anchor  = $current;
			$current = dirname( $current );
		}

		return $anchor;
	}

	/**
	 * Server context describes this mapping. A possible wider named root is a
	 * reason to decline automatic placement, never evidence against an operator path.
	 *
	 * HTTP requests strictly require an observed canonical DOCUMENT_ROOT containing
	 * WordPress. Initial provisioning and unverified or unknown provenance always
	 * require DOCUMENT_ROOT; verified automatic paths under CLI/cron (where PHP has
	 * no DOCUMENT_ROOT) anchor named public web-root checks to the canonical
	 * WordPress root while continuing to enforce ABSPATH, WP_CONTENT_DIR, plugin
	 * directory, VCS roots (WordPress and candidate ancestors), temporary storage,
	 * symlinks, permissions, and ownership without adding persistent state.
	 */
	private function automatic_context_allows(
		string $candidate,
		string $wordpress_root,
		?string $document_root,
		bool $allow_missing_document_root = false
	): bool {
		$canonical_wordpress = $this->canonical_directory( $wordpress_root );
		if ( null === $canonical_wordpress ) {
			return false;
		}

		if ( null === $document_root ) {
			if ( ! $allow_missing_document_root ) {
				return false;
			}
			$anchor = $canonical_wordpress;
		} else {
			$anchor = $this->canonical_directory( $document_root );
			if ( null === $anchor || ! $this->contains( $anchor, $canonical_wordpress ) ) {
				return false;
			}
		}

		for ( $ancestor = dirname( $anchor ); '/' !== $ancestor; $ancestor = dirname( $ancestor ) ) {
			if ( in_array( strtolower( basename( $ancestor ) ), self::PUBLIC_WEB_ROOT_BASENAMES, true )
				&& $this->contains( $ancestor, $candidate )
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalize an absent or whitespace-only DOCUMENT_ROOT value to null.
	 */
	private function normalize_document_root( ?string $document_root ): ?string {
		return is_string( $document_root ) && '' !== trim( $document_root ) ? $document_root : null;
	}

	/**
	 * Resolve canonical unsafe boundaries and their VCS working-copy ancestors.
	 *
	 * @param list<?string> $paths
	 * @return list<string>|null
	 */
	private function boundary_roots( array $paths ): ?array {
		$boundaries = array();
		foreach ( $paths as $path ) {
			if ( null === $path ) {
				continue;
			}
			$canonical = $this->canonical_directory( $path );
			if ( null === $canonical ) {
				return null;
			}
			$boundaries[] = $canonical;

			for ( $ancestor = $canonical; '/' !== $ancestor; $ancestor = dirname( $ancestor ) ) {
				if ( self::is_excluded_by_open_basedir( $ancestor ) ) {
					continue;
				}
				if ( TargetWorkingCopy::is_working_copy( $ancestor ) ) {
					$boundaries[] = $ancestor;
				}
			}
		}

		return array_values( array_unique( $boundaries ) );
	}

	private function canonical_directory( string $path ): ?string {
		if ( '' === $path || str_contains( $path, "\0" ) ) {
			return null;
		}

		$normalized = '/' === $path ? '/' : rtrim( $path, '/' );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted directories fail closed without path-bearing warnings.
		$canonical = @realpath( $normalized );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing or open_basedir-restricted directories fail closed without path-bearing warnings.
		if ( false === $canonical || $canonical !== $normalized || ! @is_dir( $canonical ) || @is_link( $canonical ) ) {
			return null;
		}

		return $canonical;
	}

	private function contains( string $directory, string $path ): bool {
		return $directory === $path || str_starts_with( $path, rtrim( $directory, '/' ) . '/' );
	}

	private function is_temporary_directory( string $path ): bool {
		return $this->contains( $this->temporary_root, $path );
	}
}
