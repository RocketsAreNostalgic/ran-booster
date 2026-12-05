<?php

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

	private ?string $path;
	private Closure $clock;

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
		$this->assert_writable_location();
		if ( $this->capture_exists() ) {
			$this->read_document();
		}

		$now      = $this->now();
		$document = array(
			'owner'        => self::OWNER,
			'format'       => self::FORMAT_VERSION,
			'active_until' => $this->timestamp( $now + self::ACTIVE_SECONDS ),
			'expires_at'   => $this->timestamp( $now + self::ACTIVE_SECONDS + self::RETENTION_SECONDS ),
			'entries'      => array(),
		);

		$this->write_document( $document );

		return $this->snapshot_from_document( $document, 'active' );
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
		$document = $this->read_document();
		if ( $this->expired( $document ) ) {
			$this->delete_owned_file();

			return $this->empty_snapshot( 'inactive' );
		}

		if ( 'active' === $this->state( $document ) ) {
			$now                      = $this->now();
			$document['active_until'] = $this->timestamp( $now );
			$document['expires_at']   = $this->timestamp( $now + self::RETENTION_SECONDS );
			$this->write_document( $document );
		}

		return $this->snapshot_from_document( $document, 'retained' );
	}

	/**
	 * Delete only a valid capture owned by Booster.
	 */
	public function delete(): bool {
		if ( ! $this->capture_exists() ) {
			return false;
		}

		$this->assert_writable_location();
		$this->read_document();
		$this->delete_owned_file();

		return true;
	}

	/**
	 * Verify exact managed capture ownership without changing the filesystem.
	 */
	public function assert_managed_storage_deletable(): void {
		if ( ! is_string( $this->path ) || '' === $this->path ) {
			return;
		}

		$legacy_lock = $this->path . '.lock';
		$has_file    = $this->capture_exists();
		$has_lock    = file_exists( $legacy_lock ) || is_link( $legacy_lock );
		if ( ! $has_file && ! $has_lock ) {
			$directory = dirname( $this->path );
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
			$this->read_document();
		}
	}

	/**
	 * Permanently remove the verified Booster capture and any legacy lock file.
	 *
	 * This uninstall-only seam is idempotent, but it never deletes malformed,
	 * symlinked or foreign capture material.
	 */
	public function delete_managed_storage(): void {
		if ( ! is_string( $this->path ) || '' === $this->path ) {
			return;
		}

		$legacy_lock = $this->path . '.lock';
		$has_file    = $this->capture_exists();
		$has_lock    = file_exists( $legacy_lock ) || is_link( $legacy_lock );
		if ( ! $has_file && ! $has_lock ) {
			$directory = dirname( $this->path );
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
			$this->read_document();
			$this->delete_owned_file();
		}
		if ( $has_lock ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up any leftover legacy lock file after checking it is not a symbolic link.
			if ( ! unlink( $legacy_lock ) ) {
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
			$document = $this->read_document();
		} catch ( RuntimeException ) {
			return $this->empty_snapshot( 'malformed' );
		}

		if ( $this->expired( $document ) ) {
			try {
				$this->delete_owned_file();
			} catch ( RuntimeException ) {
				return $this->empty_snapshot( 'unavailable' );
			}

			return $this->empty_snapshot( 'inactive' );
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

			$document = $this->read_document();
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
			$this->write_document( $document );

			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	private function assert_writable_location(): void {
		if ( ! $this->location_available() ) {
			throw new RuntimeException( 'The Booster debug capture location is not available.' );
		}
	}

	private function location_available(): bool {
		if ( ! is_string( $this->path ) || '' === $this->path ) {
			return false;
		}

		$directory = dirname( $this->path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Verify local directory readability and writability without following symlinks.
		return ! is_link( $directory ) && is_dir( $directory ) && is_readable( $directory ) && is_writable( $directory );
	}

	private function capture_exists(): bool {
		return is_string( $this->path ) && '' !== $this->path && ( is_link( $this->path ) || file_exists( $this->path ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function read_document(): array {
		if ( ! is_string( $this->path ) || '' === $this->path || is_link( $this->path ) || ! is_file( $this->path ) || ! is_readable( $this->path ) ) {
			throw new RuntimeException( 'Refusing to read an invalid Booster debug capture.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded local read enforces MAX_FILE_BYTES before parsing.
		$contents = file_get_contents( $this->path, false, null, 0, self::MAX_FILE_BYTES + 1 );
		if ( false === $contents || strlen( $contents ) > self::MAX_FILE_BYTES ) {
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
	 * @param array<string, mixed> $document
	 */
	private function write_document( array $document ): void {
		$path = $this->path;
		if ( null === $path || ! $this->location_available() || is_link( $path ) ) {
			throw new RuntimeException( 'The Booster debug capture location is not available.' );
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

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Direct bounded local write for the temporary debug capture file.
		$written = file_put_contents( $path, $contents );
		if ( false === $written || strlen( $contents ) !== $written ) {
			throw new RuntimeException( 'Could not write the Booster debug capture.' );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort tighten permissions without rejecting ACL/setgid/Windows hosts.
		@chmod( $path, 0600 );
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

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only the verified non-symlink local capture file.
		if ( is_link( $path ) || ! unlink( $path ) ) {
			throw new RuntimeException( 'Could not delete the Booster debug capture.' );
		}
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
