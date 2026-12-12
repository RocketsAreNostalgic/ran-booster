<?php
/**
 * Shared, WordPress-free extension metadata and branding value object.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Extension;

use InvalidArgumentException;

/**
 * Immutable, display-safe metadata and branding declared by a Booster extension.
 *
 * Enforces bounded version, HTTPS URL, single-line short-label, SVG path, square
 * viewBox, and 6-digit hex color invariants without WordPress or Core layer dependencies.
 */
final readonly class ExtensionMetadata {

	private const int MAX_URL_LENGTH         = 2048;
	private const int MAX_SHORT_LABEL_LENGTH = 24;
	private const int MAX_ICON_PATHS         = 8;
	private const int MAX_ICON_PATH_BYTES    = 4096;
	private const int MIN_ICON_VIEW_BOX      = 12;
	private const int MAX_ICON_VIEW_BOX      = 512;

	public ?string $version;
	public ?string $homepage_url;
	public ?string $support_url;
	public ?string $short_label;

	/**
	 * @var list<string|array{d: string, fill_rule?: 'nonzero'|'evenodd'}>|null
	 */
	public ?array $icon_paths;

	public string $icon_view_box;
	public ?string $primary_color;
	public ?string $secondary_color;

	/**
	 * Constructs a validated extension metadata value object with optional display and branding fields.
	 *
	 * @param list<string|array{d: string, fill_rule?: 'nonzero'|'evenodd'}>|null $icon_paths Optional bounded SVG path definitions; null keeps Core's category fallback glyph.
	 * @throws InvalidArgumentException When any supplied field violates its format, charset, or length bound.
	 */
	public function __construct(
		?string $version = null,
		?string $homepage_url = null,
		?string $support_url = null,
		?string $short_label = null,
		?array $icon_paths = null,
		string $icon_view_box = '0 0 24 24',
		?string $primary_color = null,
		?string $secondary_color = null
	) {
		$this->version         = null === $version ? null : self::validate_version( $version );
		$this->homepage_url    = null === $homepage_url ? null : self::validate_https_url( $homepage_url );
		$this->support_url     = null === $support_url ? null : self::validate_https_url( $support_url );
		$this->short_label     = null === $short_label ? null : self::validate_short_label( $short_label );
		$this->icon_paths      = null === $icon_paths ? null : self::validate_icon_paths( $icon_paths );
		$this->icon_view_box   = self::validate_icon_view_box( $icon_view_box );
		$this->primary_color   = null === $primary_color ? null : self::validate_hex_color( $primary_color );
		$this->secondary_color = null === $secondary_color ? null : self::validate_hex_color( $secondary_color );
	}

	private static function validate_version( string $version ): string {
		if ( 1 !== preg_match( '/\A[0-9A-Za-z][0-9A-Za-z.+_-]{0,79}\z/D', $version ) ) {
			throw new InvalidArgumentException( 'Extension version must be a bounded display version string.' );
		}

		return $version;
	}

	private static function validate_https_url( string $url ): string {
		if (
			'' === $url
			|| strlen( $url ) > self::MAX_URL_LENGTH
			|| self::contains_control_characters( $url )
			|| 1 === preg_match( '/\s/', $url )
			|| 0 !== strncasecmp( $url, 'https://', 8 )
			|| str_contains( $url, '\\' )
			|| false === filter_var( $url, FILTER_VALIDATE_URL )
		) {
			throw new InvalidArgumentException( 'Extension URLs must be bounded public HTTPS URLs without credentials.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Extension metadata remains usable without WordPress runtime.
		$parts = parse_url( $url );
		if (
			false === $parts
			|| 'https' !== strtolower( $parts['scheme'] ?? '' )
			|| '' === ( $parts['host'] ?? '' )
			|| ! self::is_public_host( $parts['host'] )
			|| ( isset( $parts['port'] ) && ( $parts['port'] < 1 || $parts['port'] > 65535 ) )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
		) {
			throw new InvalidArgumentException( 'Extension URLs must be bounded public HTTPS URLs without credentials.' );
		}

		return 'https://' . substr( $url, 8 );
	}

	private static function is_public_host( string $raw_host ): bool {
		$host = rtrim( strtolower( $raw_host ), '.' );
		if ( '' === $host ) {
			return false;
		}

		if ( str_starts_with( $host, '[' ) || str_ends_with( $host, ']' ) ) {
			if ( ! str_starts_with( $host, '[' ) || ! str_ends_with( $host, ']' ) ) {
				return false;
			}

			return self::is_globally_reachable_unicast_ip( substr( $host, 1, -1 ), true );
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::is_globally_reachable_unicast_ip( $host, false );
		}

		return 'localhost' !== $host
			&& ! str_ends_with( $host, '.localhost' )
			&& ! str_ends_with( $host, '.local' )
			&& ! str_ends_with( $host, '.internal' )
			&& ! str_ends_with( $host, '.invalid' )
			&& str_contains( $host, '.' )
			&& 1 !== preg_match( '/\.[0-9]+\z/', $host );
	}

	private static function is_globally_reachable_unicast_ip( string $ip, bool $ipv6_only ): bool {
		$flags = FILTER_FLAG_GLOBAL_RANGE | ( $ipv6_only ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4 );
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, $flags ) ) {
			return false;
		}

		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}

		if ( 4 === strlen( $packed ) ) {
			// Reject IPv4 multicast/reserved (>= 224.0.0.0) and deprecated 6to4 relay anycast (192.88.99.0/24).
			return ord( $packed[0] ) < 224 && ! str_starts_with( $packed, "\xC0\x58\x63" );
		}

		if ( 16 !== strlen( $packed ) ) {
			return false;
		}

		// Require IANA IPv6 Global Unicast (2000::/3) and reject RFC 9637 documentation (3fff::/20).
		return 0x20 === ( ord( $packed[0] ) & 0xE0 )
			&& ! ( "\x3F\xFF" === substr( $packed, 0, 2 ) && 0x00 === ( ord( $packed[2] ) & 0xF0 ) );
	}

	private static function validate_short_label( string $short_label ): string {
		if (
			self::contains_control_characters( $short_label )
			|| 1 !== preg_match( '//u', $short_label )
			|| 1 === preg_match( '/\p{Cc}|\x{2028}|\x{2029}/u', $short_label )
		) {
			throw new InvalidArgumentException( 'Extension short labels must be non-empty single-line text of at most 24 characters.' );
		}

		$short_label = preg_replace( '/\A[\p{Z}\s]+|[\p{Z}\s]+\z/u', '', $short_label );
		if ( ! is_string( $short_label ) || '' === $short_label ) {
			throw new InvalidArgumentException( 'Extension short labels must be non-empty single-line text of at most 24 characters.' );
		}

		$length = preg_match_all( '/./u', $short_label );
		if ( false === $length || $length > self::MAX_SHORT_LABEL_LENGTH ) {
			throw new InvalidArgumentException( 'Extension short labels must be non-empty single-line text of at most 24 characters.' );
		}

		return $short_label;
	}

	/**
	 * @param array<mixed> $icon_paths
	 * @return list<string|array{d: string, fill_rule?: 'nonzero'|'evenodd'}>
	 */
	private static function validate_icon_paths( array $icon_paths ): array {
		if ( array() === $icon_paths || ! array_is_list( $icon_paths ) || count( $icon_paths ) > self::MAX_ICON_PATHS ) {
			throw new InvalidArgumentException( 'Extension icon paths must be a non-empty list of 1 to 8 SVG path definitions.' );
		}

		$normalized  = array();
		$total_bytes = 0;

		foreach ( $icon_paths as $entry ) {
			if ( is_string( $entry ) ) {
				$total_bytes += strlen( $entry );
				if ( $total_bytes > self::MAX_ICON_PATH_BYTES ) {
					throw new InvalidArgumentException( 'Extension icon paths must not exceed 4,096 bytes in total.' );
				}

				$normalized[] = self::validate_svg_path_data( $entry );
				continue;
			}

			if ( ! is_array( $entry ) || ! array_key_exists( 'd', $entry ) || ! is_string( $entry['d'] ) ) {
				throw new InvalidArgumentException( 'Each extension icon path must be a path string or an array with a string d key.' );
			}

			$total_bytes += strlen( $entry['d'] );
			if ( $total_bytes > self::MAX_ICON_PATH_BYTES ) {
				throw new InvalidArgumentException( 'Extension icon paths must not exceed 4,096 bytes in total.' );
			}

			$normalized[] = self::validate_icon_path_entry( $entry, $entry['d'] );
		}

		return $normalized;
	}

	/**
	 * @param array<mixed> $entry
	 * @return array{d: string, fill_rule?: 'nonzero'|'evenodd'}
	 */
	private static function validate_icon_path_entry( array $entry, string $raw_path ): array {
		foreach ( array_keys( $entry ) as $key ) {
			if ( 'd' !== $key && 'fill_rule' !== $key ) {
				throw new InvalidArgumentException( 'Extension icon path entries allow only d and optional fill_rule keys.' );
			}
		}

		$path_entry = array( 'd' => self::validate_svg_path_data( $raw_path ) );
		if ( array_key_exists( 'fill_rule', $entry ) ) {
			if ( 'nonzero' !== $entry['fill_rule'] && 'evenodd' !== $entry['fill_rule'] ) {
				throw new InvalidArgumentException( 'Extension icon path fill_rule must be nonzero or evenodd.' );
			}
			$path_entry['fill_rule'] = $entry['fill_rule'];
		}

		return $path_entry;
	}

	private static function validate_svg_path_data( string $path ): string {
		if ( self::contains_control_characters( $path ) ) {
			throw new InvalidArgumentException( 'Extension icon path data must contain only valid SVG path commands without control characters.' );
		}

		$path = trim( $path );
		if ( '' === $path || 1 !== preg_match( '/\A[0-9A-Za-z., +-]+\z/D', $path ) ) {
			throw new InvalidArgumentException( 'Extension icon path data must contain only valid SVG path commands without control characters.' );
		}

		return $path;
	}

	private static function validate_icon_view_box( string $view_box ): string {
		if ( 1 !== preg_match( '/\A0 0 ([1-9][0-9]{1,2}) \1\z/D', $view_box, $matches ) ) {
			throw new InvalidArgumentException( 'Extension icon viewBox must be a square 0 0 N N integer coordinate box between 12 and 512.' );
		}

		$size = (int) $matches[1];
		if ( $size < self::MIN_ICON_VIEW_BOX || $size > self::MAX_ICON_VIEW_BOX ) {
			throw new InvalidArgumentException( 'Extension icon viewBox must be a square 0 0 N N integer coordinate box between 12 and 512.' );
		}

		return $view_box;
	}

	private static function validate_hex_color( string $color ): string {
		if ( 1 !== preg_match( '/\A#[0-9a-fA-F]{6}\z/D', $color ) ) {
			throw new InvalidArgumentException( 'Extension colors must be strict 6-digit hexadecimal values (#rrggbb).' );
		}

		return strtolower( $color );
	}

	private static function contains_control_characters( string $value ): bool {
		return 1 === preg_match( '/[\x00-\x1F\x7F]/', $value );
	}
}
