<?php
/**
 * Unit and contract tests for the shared, WordPress-free ExtensionMetadata value object.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Extension;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Extension\ExtensionMetadata;

final class ExtensionMetadataTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_defaults_and_wordpress_free_construction(): void {
		self::assertFalse( function_exists( 'wp_parse_url' ) );

		$metadata = new ExtensionMetadata();

		self::assertNull( $metadata->version );
		self::assertNull( $metadata->homepage_url );
		self::assertNull( $metadata->support_url );
		self::assertNull( $metadata->short_label );
		self::assertNull( $metadata->icon_paths );
		self::assertSame( '0 0 24 24', $metadata->icon_view_box );
		self::assertNull( $metadata->primary_color );
		self::assertNull( $metadata->secondary_color );
	}

	public function test_extension_metadata_has_no_wordpress_or_core_layer_imports(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local owned contract source for dependency-boundary verification.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/RAN/Extension/ExtensionMetadata.php' );
		self::assertIsString( $source );
		self::assertDoesNotMatchRegularExpression( '/\bRAN\\\\(?:Admin|RepositoryProvider)\b/', $source );
		self::assertDoesNotMatchRegularExpression( '/\bwp_[a-z0-9_]+\s*\(/', $source );
	}

	public function test_accepts_and_normalizes_valid_fields(): void {
		$paths    = array(
			' M12 2L2 22h20Z ',
			array( 'd' => 'M4 4h16v16H4z' ),
			array(
				'd'         => ' M6 6h12v12H6z ',
				'fill_rule' => 'evenodd',
			),
			array(
				'd'         => 'M8 8h8v8H8z',
				'fill_rule' => 'nonzero',
			),
		);
		$metadata = new ExtensionMetadata(
			version: 'dev-main',
			homepage_url: 'HTTPS://Example.Test/Extension?Ref=Docs#Top',
			support_url: 'https://support.example.test:8443/help',
			short_label: '  Bitbucket Cloud  ',
			icon_paths: $paths,
			icon_view_box: '0 0 512 512',
			primary_color: '#24292F',
			secondary_color: '#0052CC'
		);

		self::assertSame( 'dev-main', $metadata->version );
		self::assertSame( 'https://Example.Test/Extension?Ref=Docs#Top', $metadata->homepage_url );
		self::assertSame( 'https://support.example.test:8443/help', $metadata->support_url );
		self::assertSame( 'Bitbucket Cloud', $metadata->short_label );
		self::assertSame(
			array(
				'M12 2L2 22h20Z',
				array( 'd' => 'M4 4h16v16H4z' ),
				array(
					'd'         => 'M6 6h12v12H6z',
					'fill_rule' => 'evenodd',
				),
				array(
					'd'         => 'M8 8h8v8H8z',
					'fill_rule' => 'nonzero',
				),
			),
			$metadata->icon_paths
		);
		self::assertSame( '0 0 512 512', $metadata->icon_view_box );
		self::assertSame( '#24292f', $metadata->primary_color );
		self::assertSame( '#0052cc', $metadata->secondary_color );
	}

	/** @return array<string, array{string}> */
	public static function valid_versions(): array {
		return array(
			'semver'                => array( '1.2.3' ),
			'v-prefixed prerelease' => array( 'v1.0.0-beta.34' ),
			'composer branch'       => array( 'dev-main' ),
			'build metadata'        => array( '1.2.3+build.42_rc1' ),
			'exact max 80 chars'    => array( 'v' . str_repeat( '1', 79 ) ),
		);
	}

	#[DataProvider( 'valid_versions' )]
	public function test_accepts_valid_versions( string $version ): void {
		$metadata = new ExtensionMetadata( version: $version );
		self::assertSame( $version, $metadata->version );
	}

	/** @return array<string, array{string}> */
	public static function invalid_versions(): array {
		return array(
			'empty'            => array( '' ),
			'whitespace only'  => array( '   ' ),
			'leading space'    => array( ' 1.0.0' ),
			'trailing space'   => array( '1.0.0 ' ),
			'padded spaces'    => array( ' dev-main ' ),
			'leading dash'     => array( '-1.0.0' ),
			'leading dot'      => array( '.1.0.0' ),
			'internal space'   => array( '1.0.0 beta' ),
			'newline'          => array( "1.0.0\n" ),
			'tab'              => array( "1.0.0\t" ),
			'null byte'        => array( "1.0.0\0" ),
			'over 80 chars'    => array( 'v' . str_repeat( '1', 80 ) ),
			'disallowed slash' => array( '1.0.0/main' ),
		);
	}

	#[DataProvider( 'invalid_versions' )]
	public function test_rejects_invalid_versions( string $version ): void {
		$this->expectException( InvalidArgumentException::class );
		new ExtensionMetadata( version: $version );
	}

	public function test_accepts_valid_public_dns_and_exact_max_length_https_urls(): void {
		$base = 'https://example.test/';
		$url  = $base . str_repeat( 'a', 2048 - strlen( $base ) );
		self::assertSame( 2048, strlen( $url ) );

		$metadata = new ExtensionMetadata( homepage_url: $url, support_url: $url );
		self::assertSame( $url, $metadata->homepage_url );
		self::assertSame( $url, $metadata->support_url );

		$dns_urls = new ExtensionMetadata(
			homepage_url: 'https://docs.github.com/en/repositories/releasing-projects-on-github',
			support_url: 'https://example.test:8443/support?topic=extensions#top'
		);
		self::assertSame( 'https://docs.github.com/en/repositories/releasing-projects-on-github', $dns_urls->homepage_url );
		self::assertSame( 'https://example.test:8443/support?topic=extensions#top', $dns_urls->support_url );

		$has_idna = function_exists( 'idn_to_utf8' )
			&& function_exists( 'idn_to_ascii' )
			&& defined( 'IDNA_CHECK_BIDI' )
			&& defined( 'IDNA_CHECK_CONTEXTJ' )
			&& defined( 'IDNA_USE_STD3_RULES' )
			&& defined( 'IDNA_NONTRANSITIONAL_TO_UNICODE' )
			&& defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' )
			&& defined( 'INTL_IDNA_VARIANT_UTS46' );

		if ( $has_idna ) {
			$punycode_dns = new ExtensionMetadata(
				homepage_url: 'https://example.xn--p1ai/docs',
				support_url: 'https://xn--bcher-kva.example.test/docs'
			);
			self::assertSame( 'https://example.xn--p1ai/docs', $punycode_dns->homepage_url );
			self::assertSame( 'https://xn--bcher-kva.example.test/docs', $punycode_dns->support_url );

			$nested_punycode_tld = new ExtensionMetadata(
				homepage_url: 'https://docs.example.xn--p1ai/guide',
				support_url: 'https://support.example.com/help'
			);
			self::assertSame( 'https://docs.example.xn--p1ai/guide', $nested_punycode_tld->homepage_url );
			self::assertSame( 'https://support.example.com/help', $nested_punycode_tld->support_url );
		} else {
			foreach ( array( 'https://example.xn--p1ai/docs', 'https://xn--bcher-kva.example.test/docs' ) as $punycode_url ) {
				try {
					new ExtensionMetadata( homepage_url: $punycode_url );
					self::fail( 'Expected Punycode URL to fail closed when ext-intl IDNA validation is unavailable.' );
				} catch ( InvalidArgumentException ) {
					self::addToAssertionCount( 1 );
				}
			}
		}
	}

	/** @return array<string, array{string}> */
	public static function invalid_urls(): array {
		$base = 'https://example.test/';

		return array(
			'empty'                          => array( '' ),
			'whitespace only'                => array( '   ' ),
			'leading space'                  => array( ' https://example.test/docs' ),
			'trailing space'                 => array( 'https://example.test/docs ' ),
			'leading and trailing'           => array( ' https://example.test/docs ' ),
			'space-padded 2049 bytes'        => array( ' ' . $base . str_repeat( 'a', 2048 - strlen( $base ) ) ),
			'http scheme'                    => array( 'http://example.test/docs' ),
			'javascript scheme'              => array( 'javascript:alert(1)' ),
			'ftp scheme'                     => array( 'ftp://example.test/file' ),
			'relative path'                  => array( '/docs' ),
			'missing host'                   => array( 'https:///docs' ),
			'localhost host'                 => array( 'https://localhost/docs' ),
			'localhost trailing dot'         => array( 'https://localhost./docs' ),
			'subdomain localhost'            => array( 'https://app.localhost/docs' ),
			'dot local host'                 => array( 'https://site.local/docs' ),
			'dot internal host'              => array( 'https://service.internal/docs' ),
			'dot invalid host'               => array( 'https://site.invalid/docs' ),
			'single-label host'              => array( 'https://intranet/docs' ),
			'trailing dot host'              => array( 'https://example.test./docs' ),
			'leading dot host'               => array( 'https://.example.test/docs' ),
			'empty dns label'                => array( 'https://a..b.test/docs' ),
			'leading hyphen dns label'       => array( 'https://-bad.example.test/docs' ),
			'trailing hyphen dns label'      => array( 'https://bad-.example.test/docs' ),
			'overlength dns label'           => array( 'https://' . str_repeat( 'a', 64 ) . '.example.test/docs' ),
			'overlength dns hostname'        => array( 'https://' . str_repeat( 'a', 63 ) . '.' . str_repeat( 'b', 63 ) . '.' . str_repeat( 'c', 63 ) . '.' . str_repeat( 'd', 58 ) . '.com/docs' ),
			'numeric tld host'               => array( 'https://example.123/docs' ),
			'malformed punycode tld'         => array( 'https://example.xn--9999/docs' ),
			'malformed punycode subdomain'   => array( 'https://xn--9999.example.test/docs' ),
			'empty punycode tld'             => array( 'https://example.xn--/docs' ),
			'trailing hyphen punycode tld'   => array( 'https://example.xn--a-/docs' ),
			'empty punycode subdomain'       => array( 'https://xn--.example.test/docs' ),
			'trailing hyphen punycode label' => array( 'https://xn--a-.example.test/docs' ),
			'bidi violating punycode label'  => array( 'https://xn--a-0hc.example.test/docs' ),
			'contextj violating punycode'    => array( 'https://xn--ab-j1t.example.test/docs' ),
			'hex ipv4 literal'               => array( 'https://0x7f.0x0.0x0.0x1/docs' ),
			'public ipv4 literal'            => array( 'https://93.184.216.34/docs' ),
			'public cloudflare ipv4 literal' => array( 'https://1.1.1.1/docs' ),
			'loopback ipv4'                  => array( 'https://127.0.0.1/docs' ),
			'shorthand loopback ipv4'        => array( 'https://127.1/docs' ),
			'private 10 ipv4'                => array( 'https://10.0.0.1/docs' ),
			'private 172 ipv4'               => array( 'https://172.16.0.1/docs' ),
			'private 192 ipv4'               => array( 'https://192.168.1.1/docs' ),
			'shared-address cgnat ipv4'      => array( 'https://100.64.0.1/docs' ),
			'link-local ipv4'                => array( 'https://169.254.169.254/docs' ),
			'ietf protocol ipv4'             => array( 'https://192.0.0.1/docs' ),
			'documentation test-net-1 ipv4'  => array( 'https://192.0.2.1/docs' ),
			'deprecated 6to4 relay ipv4'     => array( 'https://192.88.99.1/docs' ),
			'benchmarking ipv4'              => array( 'https://198.18.0.1/docs' ),
			'documentation test-net-2 ipv4'  => array( 'https://198.51.100.1/docs' ),
			'documentation test-net-3 ipv4'  => array( 'https://203.0.113.1/docs' ),
			'multicast ipv4'                 => array( 'https://224.0.0.1/docs' ),
			'reserved ipv4'                  => array( 'https://240.0.0.1/docs' ),
			'broadcast ipv4'                 => array( 'https://255.255.255.255/docs' ),
			'unspecified ipv4'               => array( 'https://0.0.0.0/docs' ),
			'public ipv6 literal'            => array( 'https://[2606:2800:220:1:248:1893:25c8:1946]/docs' ),
			'public cloudflare ipv6 literal' => array( 'https://[2606:4700:4700::1111]/docs' ),
			'loopback ipv6'                  => array( 'https://[::1]/docs' ),
			'unspecified ipv6'               => array( 'https://[::]/docs' ),
			'discard-only ipv6'              => array( 'https://[100::1]/docs' ),
			'nat64 well-known ipv6'          => array( 'https://[64:ff9b::1]/docs' ),
			'nat64 local-use ipv6'           => array( 'https://[64:ff9b:1::1]/docs' ),
			'teredo ipv6'                    => array( 'https://[2001::1]/docs' ),
			'benchmarking ipv6'              => array( 'https://[2001:2::1]/docs' ),
			'documentation rfc3849 ipv6'     => array( 'https://[2001:db8::1]/docs' ),
			'unallocated rir 2d00 ipv6'      => array( 'https://[2d00::1]/docs' ),
			'unallocated rir 3000 ipv6'      => array( 'https://[3000::1]/docs' ),
			'retired 6bone 3ffe ipv6'        => array( 'https://[3ffe::1]/docs' ),
			'documentation rfc9637 ipv6'     => array( 'https://[3fff::1]/docs' ),
			'6to4 ipv6'                      => array( 'https://[2002:c000:0201::1]/docs' ),
			'srv6 non-global ipv6'           => array( 'https://[5f00::1]/docs' ),
			'link-local ipv6'                => array( 'https://[fe80::1]/docs' ),
			'site-local ipv6'                => array( 'https://[fec0::1]/docs' ),
			'unique-local ipv6'              => array( 'https://[fc00::1]/docs' ),
			'multicast ipv6'                 => array( 'https://[ff02::1]/docs' ),
			'ipv4-mapped loopback ipv6'      => array( 'https://[::ffff:127.0.0.1]/docs' ),
			'ipv4-mapped documentation ipv6' => array( 'https://[::ffff:192.0.2.1]/docs' ),
			'ipv4-mapped cgnat ipv6'         => array( 'https://[::ffff:100.64.0.1]/docs' ),
			'ipv4-mapped multicast ipv6'     => array( 'https://[::ffff:224.0.0.1]/docs' ),
			'ipv4-mapped hex doc ipv6'       => array( 'https://[0:0:0:0:0:ffff:c000:0201]/docs' ),
			'ipv4-mapped public ipv6'        => array( 'https://[::ffff:93.184.216.34]/docs' ),
			'user and pass'                  => array( 'https://user:pass@example.test/docs' ),
			'user only'                      => array( 'https://user@example.test/docs' ),
			'empty userinfo'                 => array( 'https://@example.test/docs' ),
			'empty user pass'                => array( 'https://:@example.test/docs' ),
			'internal space'                 => array( 'https://example.test/foo bar' ),
			'newline'                        => array( "https://example.test/docs\n" ),
			'carriage return'                => array( "https://example.test/docs\r" ),
			'tab'                            => array( "https://example.test/\tdocs" ),
			'null byte'                      => array( "https://example.test/\0docs" ),
			'backslash'                      => array( 'https://example.test/foo\\bar' ),
			'port zero'                      => array( 'https://example.test:0/docs' ),
			'port overflow'                  => array( 'https://example.test:99999/docs' ),
			'over 2048 bytes'                => array( $base . str_repeat( 'a', 2049 - strlen( $base ) ) ),
		);
	}

	#[DataProvider( 'invalid_urls' )]
	public function test_rejects_invalid_homepage_and_support_urls( string $url ): void {
		try {
			new ExtensionMetadata( homepage_url: $url );
			self::fail( 'Expected invalid homepage_url to throw InvalidArgumentException.' );
		} catch ( InvalidArgumentException ) {
			self::addToAssertionCount( 1 );
		}

		$this->expectException( InvalidArgumentException::class );
		new ExtensionMetadata( support_url: $url );
	}

	public function test_accepts_exact_24_character_ascii_and_utf8_short_labels(): void {
		$ascii = str_repeat( 'a', 24 );
		$utf8  = str_repeat( 'é', 24 );

		self::assertSame( $ascii, ( new ExtensionMetadata( short_label: $ascii ) )->short_label );
		self::assertSame( $utf8, ( new ExtensionMetadata( short_label: $utf8 ) )->short_label );
	}

	/** @return array<string, array{string}> */
	public static function invalid_short_labels(): array {
		return array(
			'empty'                  => array( '' ),
			'whitespace only'        => array( '   ' ),
			'nonbreaking space only' => array( "\u{00A0}" ),
			'unicode spaces only'    => array( "\u{00A0}\u{2003}\u{3000}" ),
			'25 ascii chars'         => array( str_repeat( 'a', 25 ) ),
			'25 utf8 chars'          => array( str_repeat( 'é', 25 ) ),
			'newline'                => array( "Git\nHub" ),
			'trailing newline'       => array( "GitHub\n" ),
			'carriage return'        => array( "Git\rHub" ),
			'tab'                    => array( "Git\tHub" ),
			'null byte'              => array( "Git\0Hub" ),
			'unicode line sep'       => array( "Git\u{2028}Hub" ),
			'unicode para sep'       => array( "Git\u{2029}Hub" ),
			'unicode c1 control'     => array( "Git\u{0085}Hub" ),
			'invalid utf8 bytes'     => array( "Git\xFFHub" ),
		);
	}

	#[DataProvider( 'invalid_short_labels' )]
	public function test_rejects_invalid_short_labels( string $short_label ): void {
		$this->expectException( InvalidArgumentException::class );
		new ExtensionMetadata( short_label: $short_label );
	}

	public function test_accepts_icon_paths_at_count_and_byte_limits(): void {
		$eight_paths = array_fill( 0, 8, 'M0 0L24 24' );
		self::assertSame( $eight_paths, ( new ExtensionMetadata( icon_paths: $eight_paths ) )->icon_paths );

		$single_max = array( 'M' . str_repeat( '0', 4095 ) );
		self::assertSame( $single_max, ( new ExtensionMetadata( icon_paths: $single_max ) )->icon_paths );

		$four_max = array_fill( 0, 4, 'M' . str_repeat( '0', 1023 ) );
		self::assertSame( $four_max, ( new ExtensionMetadata( icon_paths: $four_max ) )->icon_paths );
	}

	/** @return array<string, array{array<mixed>}> */
	public static function invalid_icon_paths(): array {
		return array(
			'empty array'                       => array( array() ),
			'associative array'                 => array( array( 'a' => 'M0 0L1 1' ) ),
			'non-zero indexed list'             => array( array( 1 => 'M0 0L1 1' ) ),
			'nine paths'                        => array( array_fill( 0, 9, 'M0 0L1 1' ) ),
			'single path over 4096'             => array( array( 'M' . str_repeat( '0', 4096 ) ) ),
			'single padded path over 4096 raw'  => array( array( ' M' . str_repeat( '0', 4095 ) . ' ' ) ),
			'multi path over 4096'              => array( array( 'M' . str_repeat( '0', 2047 ), 'M' . str_repeat( '0', 2048 ) ) ),
			'padded string paths over 4096 raw' => array(
				array(
					str_repeat( ' ', 1024 ) . 'M0 0' . str_repeat( ' ', 1024 ),
					str_repeat( ' ', 1024 ) . 'M0 0' . str_repeat( ' ', 1024 ),
				),
			),
			'padded array d over 4096 raw'      => array(
				array(
					array( 'd' => str_repeat( ' ', 1024 ) . 'M0 0' . str_repeat( ' ', 1024 ) ),
					array( 'd' => str_repeat( ' ', 1024 ) . 'M0 0' . str_repeat( ' ', 1024 ) ),
				),
			),
			'empty path string'                 => array( array( '' ) ),
			'whitespace path string'            => array( array( '   ' ) ),
			'raw svg xml markup'                => array( array( '<svg viewBox="0 0 24 24"><path d="M0 0"/></svg>' ) ),
			'script injection chars'            => array( array( 'M0 0" onclick="alert(1)' ) ),
			'semicolon in path'                 => array( array( 'M0 0;L1 1' ) ),
			'newline in path'                   => array( array( "M0 0\nL1 1" ) ),
			'carriage return in path'           => array( array( "M0 0\rL1 1" ) ),
			'tab in path'                       => array( array( "M0 0\tL1 1" ) ),
			'null byte in path'                 => array( array( "M0 0\0L1 1" ) ),
			'array missing d key'               => array( array( array( 'fill_rule' => 'evenodd' ) ) ),
			'array non-string d'                => array( array( array( 'd' => 123 ) ) ),
			'array extra unknown key'           => array(
				array(
					array(
						'd'      => 'M0 0L1 1',
						'stroke' => '#000000',
					),
				),
			),
			'array numeric extra key'           => array(
				array(
					array(
						'd' => 'M0 0L1 1',
						0   => 'extra',
					),
				),
			),
			'invalid fill_rule value'           => array(
				array(
					array(
						'd'         => 'M0 0L1 1',
						'fill_rule' => 'inherit',
					),
				),
			),
			'null fill_rule value'              => array(
				array(
					array(
						'd'         => 'M0 0L1 1',
						'fill_rule' => null,
					),
				),
			),
			'non-string non-array row'          => array( array( 42 ) ),
		);
	}

	/**
	 * @param array<mixed> $icon_paths
	 */
	#[DataProvider( 'invalid_icon_paths' )]
	public function test_rejects_invalid_icon_paths( array $icon_paths ): void {
		$this->expectException( InvalidArgumentException::class );
		// @phpstan-ignore argument.type (Negative contract test verifies runtime validation of malformed icon_paths shapes.)
		new ExtensionMetadata( icon_paths: $icon_paths );
	}

	/** @return array<string, array{string}> */
	public static function valid_icon_view_boxes(): array {
		return array(
			'minimum 12'  => array( '0 0 12 12' ),
			'default 24'  => array( '0 0 24 24' ),
			'common 128'  => array( '0 0 128 128' ),
			'maximum 512' => array( '0 0 512 512' ),
		);
	}

	#[DataProvider( 'valid_icon_view_boxes' )]
	public function test_accepts_valid_square_icon_view_boxes( string $view_box ): void {
		self::assertSame( $view_box, ( new ExtensionMetadata( icon_view_box: $view_box ) )->icon_view_box );
	}

	/** @return array<string, array{string}> */
	public static function invalid_icon_view_boxes(): array {
		return array(
			'below min 11'     => array( '0 0 11 11' ),
			'above max 513'    => array( '0 0 513 513' ),
			'zero box'         => array( '0 0 0 0' ),
			'non-square'       => array( '0 0 24 32' ),
			'non-zero origin'  => array( '1 0 24 24' ),
			'leading zero'     => array( '0 0 024 024' ),
			'decimal'          => array( '0 0 24.5 24.5' ),
			'padded spaces'    => array( ' 0 0 24 24 ' ),
			'trailing newline' => array( "0 0 24 24\n" ),
			'empty'            => array( '' ),
		);
	}

	#[DataProvider( 'invalid_icon_view_boxes' )]
	public function test_rejects_invalid_icon_view_boxes( string $view_box ): void {
		$this->expectException( InvalidArgumentException::class );
		new ExtensionMetadata( icon_view_box: $view_box );
	}

	/** @return array<string, array{string}> */
	public static function invalid_colors(): array {
		return array(
			'empty'             => array( '' ),
			'three-digit hex'   => array( '#fff' ),
			'eight-digit alpha' => array( '#24292fff' ),
			'missing hash'      => array( '24292f' ),
			'named color'       => array( 'rebeccapurple' ),
			'css var'           => array( 'var(--wp-admin-theme-color)' ),
			'css url'           => array( 'url(https://example.test/x)' ),
			'css injection'     => array( '#24292f; color: red' ),
			'non-hex chars'     => array( '#24292g' ),
			'trailing newline'  => array( "#24292f\n" ),
			'padded spaces'     => array( ' #24292f ' ),
		);
	}

	#[DataProvider( 'invalid_colors' )]
	public function test_rejects_invalid_primary_and_secondary_colors( string $color ): void {
		try {
			new ExtensionMetadata( primary_color: $color );
			self::fail( 'Expected invalid primary_color to throw InvalidArgumentException.' );
		} catch ( InvalidArgumentException ) {
			self::addToAssertionCount( 1 );
		}

		$this->expectException( InvalidArgumentException::class );
		new ExtensionMetadata( secondary_color: $color );
	}
}
