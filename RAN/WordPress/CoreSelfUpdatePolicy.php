<?php
/**
 * Resolves Booster Core self-update admission from constants, saved preferences, and installation provenance.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\WordPress;

use JsonException;
use RAN\UpdaterSupport\V1\TargetWorkingCopy;

/**
 * Resolves whether Booster may participate in WordPress-native update discovery.
 */
final class CoreSelfUpdatePolicy {

	public const CONFIGURATION = 'RAN_BOOSTER_SELF_UPDATE_MODE';
	public const MODE_AUTO     = 'auto';
	public const MODE_ENABLED  = 'enabled';
	public const MODE_DISABLED = 'disabled';

	private const MARKER_FILE     = 'ran-booster-release.json';
	private const MARKER_SCHEMA   = 'ran-booster-core-release';
	private const MARKER_VERSION  = 1;
	private const MAX_MARKER_SIZE = 4096;

	private function __construct(
		private readonly string $requested_mode,
		private readonly string $effective_mode,
		private readonly string $reason,
		private readonly ?string $marker_version = null,
		private readonly ?string $marker_commit = null
	) {
	}

	/** Resolve effective Core self-update admission; installation provenance takes precedence over dormant saved preferences. */
	public static function detect( string $plugin_file, string $plugin_version, bool $fresh_preferences = false ): self {
		$configured     = defined( self::CONFIGURATION );
		$requested_mode = self::requested_mode( $fresh_preferences );
		if ( self::MODE_ENABLED === $requested_mode ) {
			return new self( $requested_mode, self::MODE_ENABLED, 'configuration_enabled' );
		}
		if ( $configured && self::MODE_DISABLED === $requested_mode ) {
			return new self( $requested_mode, self::MODE_DISABLED, 'configuration_disabled' );
		}
		if ( ! in_array( $requested_mode, array( self::MODE_AUTO, self::MODE_DISABLED ), true ) ) {
			return new self( 'invalid', self::MODE_DISABLED, 'configuration_invalid' );
		}

		$plugin_root = dirname( $plugin_file );
		if ( self::has_source_tree_indicator( $plugin_root ) ) {
			return new self( $requested_mode, self::MODE_DISABLED, 'source_checkout' );
		}

		$marker = self::release_marker( $plugin_root, $plugin_version );
		if ( null === $marker ) {
			return new self( $requested_mode, self::MODE_DISABLED, 'release_marker_missing_or_invalid' );
		}

		if ( self::MODE_DISABLED === $requested_mode ) {
			return new self(
				$requested_mode,
				self::MODE_DISABLED,
				'preference_disabled',
				$marker['version'],
				$marker['commit']
			);
		}

		return new self(
			$requested_mode,
			self::MODE_ENABLED,
			'verified_release',
			$marker['version'],
			$marker['commit']
		);
	}

	/**
	 * Return the provenance reason locking Booster core updates off, or null when the directory is a verified release or governed by a non-auto constant.
	 *
	 * @return 'source_checkout'|'release_marker_missing_or_invalid'|null
	 */
	public static function provenance_lock_reason( string $plugin_file, string $plugin_version ): ?string {
		$configured_mode = self::configured_mode();
		if ( null !== $configured_mode && self::MODE_AUTO !== $configured_mode ) {
			return null;
		}

		$plugin_root = dirname( $plugin_file );
		if ( self::has_source_tree_indicator( $plugin_root ) ) {
			return 'source_checkout';
		}

		return null === self::release_marker( $plugin_root, $plugin_version )
			? 'release_marker_missing_or_invalid'
			: null;
	}

	public function allows_native_discovery(): bool {
		return self::MODE_ENABLED === $this->effective_mode;
	}

	/**
	 * Return bounded, non-secret state for Core-owned troubleshooting UI.
	 *
	 * @return array{
	 *   requested_mode:string,
	 *   effective_mode:string,
	 *   reason:string,
	 *   marker_version:?string,
	 *   marker_commit:?string
	 * }
	 */
	public function diagnostics(): array {
		return array(
			'requested_mode' => $this->requested_mode,
			'effective_mode' => $this->effective_mode,
			'reason'         => $this->reason,
			'marker_version' => $this->marker_version,
			'marker_commit'  => $this->marker_commit,
		);
	}

	private static function requested_mode( bool $fresh_preferences = false ): string {
		$configured_mode = self::configured_mode();
		if ( null !== $configured_mode ) {
			return $configured_mode;
		}

		return false === ( new \RAN\Settings\GeneralPreferenceStore() )->self_update_discovery( $fresh_preferences ) ? self::MODE_DISABLED : self::MODE_AUTO;
	}

	private static function configured_mode(): ?string {
		if ( ! defined( self::CONFIGURATION ) ) {
			return null;
		}

		$value = constant( self::CONFIGURATION );
		return is_string( $value ) ? strtolower( trim( $value ) ) : 'invalid';
	}

	public static function has_source_tree_indicator( string $plugin_root ): bool {
		return TargetWorkingCopy::is_working_copy( $plugin_root )
			|| is_file( $plugin_root . '/composer.json' );
	}

	/**
	 * @return array{version:string,commit:string}|null
	 */
	private static function release_marker( string $plugin_root, string $plugin_version ): ?array {
		$path = $plugin_root . '/' . self::MARKER_FILE;
		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$size = filesize( $path );
		if ( false === $size || 0 === $size || self::MAX_MARKER_SIZE < $size ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read-only plugin-owned release provenance.
		$contents = file_get_contents( $path );
		if ( ! is_string( $contents ) ) {
			return null;
		}

		try {
			$marker = json_decode( $contents, true, 16, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return null;
		}
		if ( ! is_array( $marker ) ) {
			return null;
		}

		$keys = array_keys( $marker );
		sort( $keys );
		if ( array( 'commit', 'schema', 'schema_version', 'version' ) !== $keys
			|| self::MARKER_SCHEMA !== ( $marker['schema'] ?? null )
			|| self::MARKER_VERSION !== ( $marker['schema_version'] ?? null )
			|| ! is_string( $marker['version'] ?? null )
			|| 1 !== preg_match( '/\A[0-9A-Za-z][0-9A-Za-z.+-]{0,79}\z/D', $marker['version'] )
			|| ( $marker['version'] ?? null ) !== $plugin_version
			|| ! is_string( $marker['commit'] ?? null )
			|| 1 !== preg_match( '/\A[0-9a-f]{40}\z/D', $marker['commit'] )
		) {
			return null;
		}

		return array(
			'version' => $marker['version'],
			'commit'  => $marker['commit'],
		);
	}
}
