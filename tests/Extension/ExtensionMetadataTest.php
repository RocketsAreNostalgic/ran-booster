<?php
/**
 * Unit and contract tests for the shared, WordPress-free ExtensionMetadata value object.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Extension;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\Extension\ExtensionMetadata;
use RAN\Tests\Support\AssertsExceptions;

final class ExtensionMetadataTest extends TestCase {
	use AssertsExceptions;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_defaults_and_wordpress_free_construction(): void {
		self::assertFalse( function_exists( 'wp_parse_url' ) );

		$metadata = new ExtensionMetadata();

		self::assertNull( $metadata->version );
		self::assertNull( $metadata->homepage_url );
		self::assertNull( $metadata->support_url );
		self::assertFalse( property_exists( ExtensionMetadata::class, 'short_label' ) );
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
				'tone'      => 'secondary',
			),
			array(
				'd'         => 'M8 8h8v8H8z',
				'fill_rule' => 'nonzero',
				'tone'      => 'primary',
			),
		);
		$metadata = new ExtensionMetadata(
			version: 'dev-main',
			homepage_url: 'HTTPS://Example.Test/Extension?Ref=Docs#Top',
			support_url: 'https://support.example.test:8443/help',
			icon_paths: $paths,
			icon_view_box: '0 0 512 512',
			primary_color: '#24292F',
			secondary_color: '#0052CC'
		);

		$expected_paths         = $paths;
		$expected_paths[0]      = 'M12 2L2 22h20Z';
		$expected_paths[2]['d'] = 'M6 6h12v12H6z';

		self::assertSame( 'dev-main', $metadata->version );
		self::assertSame( 'https://Example.Test/Extension?Ref=Docs#Top', $metadata->homepage_url );
		self::assertSame( 'https://support.example.test:8443/help', $metadata->support_url );
		self::assertSame( $expected_paths, $metadata->icon_paths );
		self::assertSame( '0 0 512 512', $metadata->icon_view_box );
		self::assertSame( '#24292f', $metadata->primary_color );
		self::assertSame( '#0052cc', $metadata->secondary_color );
	}

	/** @return iterable<string, array{string}> */
	public static function valid_versions(): iterable {
		yield from self::single_arg_cases( array( '1.2.3', 'v1.0.0-beta.34', 'dev-main', '1.2.3+build.42_rc1', 'v' . str_repeat( '1', 79 ) ) );
	}

	#[DataProvider( 'valid_versions' )]
	public function test_accepts_valid_versions( string $version ): void {
		self::assertSame( $version, ( new ExtensionMetadata( version: $version ) )->version );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_versions(): iterable {
		yield from self::single_arg_cases(
			array( '', '   ', ' 1.0.0', '1.0.0 ', ' dev-main ', '-1.0.0', '.1.0.0', '1.0.0 beta', "1.0.0\n", "1.0.0\t", "1.0.0\0", 'v' . str_repeat( '1', 80 ), '1.0.0/main' )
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

		$valid_pairs = array(
			array( $url, $url ),
			array( 'https://docs.github.com/en/repositories/releasing-projects-on-github', 'https://example.test:8443/support?topic=extensions#top' ),
		);
		$idna_consts = array( 'IDNA_CHECK_BIDI', 'IDNA_CHECK_CONTEXTJ', 'IDNA_USE_STD3_RULES', 'IDNA_NONTRANSITIONAL_TO_UNICODE', 'IDNA_NONTRANSITIONAL_TO_ASCII', 'INTL_IDNA_VARIANT_UTS46' );
		$has_idna    = function_exists( 'idn_to_utf8' ) && function_exists( 'idn_to_ascii' ) && ! in_array( false, array_map( 'defined', $idna_consts ), true );

		if ( $has_idna ) {
			$valid_pairs[] = array( 'https://example.xn--p1ai/docs', 'https://xn--bcher-kva.example.test/docs' );
			$valid_pairs[] = array( 'https://docs.example.xn--p1ai/guide', 'https://support.example.com/help' );
		} else {
			foreach ( array( 'https://example.xn--p1ai/docs', 'https://xn--bcher-kva.example.test/docs' ) as $punycode_url ) {
				self::assert_throws( InvalidArgumentException::class, static fn (): ExtensionMetadata => new ExtensionMetadata( homepage_url: $punycode_url ), 'Expected Punycode URL to fail closed when ext-intl IDNA validation is unavailable.' );
			}
		}

		foreach ( $valid_pairs as [$homepage, $support] ) {
			$metadata = new ExtensionMetadata( homepage_url: $homepage, support_url: $support );
			self::assertSame( $homepage, $metadata->homepage_url );
			self::assertSame( $support, $metadata->support_url );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_urls(): iterable {
		$base = 'https://example.test/';
		yield from self::single_arg_cases(
			array( '', '   ', ' https://example.test/docs', 'https://example.test/docs ', ' https://example.test/docs ', ' ' . $base . str_repeat( 'a', 2048 - strlen( $base ) ), 'http://example.test/docs', 'javascript:alert(1)', 'ftp://example.test/file', '/docs', 'https:///docs', 'https://example.test/foo bar', "https://example.test/docs\n", "https://example.test/docs\r", "https://example.test/\tdocs", "https://example.test/\0docs", 'https://example.test/foo\\bar', $base . str_repeat( 'a', 2049 - strlen( $base ) ) )
		);

		$rejected_authorities = array(
			'reserved hosts' => array( 'localhost', 'localhost.', 'app.localhost', 'site.local', 'service.internal', 'site.invalid', 'intranet' ),
			'invalid dns'    => array( 'example.test.', '.example.test', 'a..b.test', '-bad.example.test', 'bad-.example.test', str_repeat( 'a', 64 ) . '.example.test', str_repeat( 'a', 63 ) . '.' . str_repeat( 'b', 63 ) . '.' . str_repeat( 'c', 63 ) . '.' . str_repeat( 'd', 58 ) . '.com', 'example.123' ),
			'bad punycode'   => array( 'example.xn--9999', 'xn--9999.example.test', 'example.xn--', 'example.xn--a-', 'xn--.example.test', 'xn--a-.example.test', 'xn--a-0hc.example.test', 'xn--ab-j1t.example.test' ),
			'ipv4 literals'  => array( '0x7f.0x0.0x0.0x1', '93.184.216.34', '1.1.1.1', '127.0.0.1', '127.1', '10.0.0.1', '172.16.0.1', '192.168.1.1', '100.64.0.1', '169.254.169.254', '192.0.0.1', '192.0.2.1', '192.88.99.1', '198.18.0.1', '198.51.100.1', '203.0.113.1', '224.0.0.1', '240.0.0.1', '255.255.255.255', '0.0.0.0' ),
			'ipv6 literals'  => array( '[2606:2800:220:1:248:1893:25c8:1946]', '[2606:4700:4700::1111]', '[::1]', '[::]', '[100::1]', '[64:ff9b::1]', '[64:ff9b:1::1]', '[2001::1]', '[2001:2::1]', '[2001:db8::1]', '[2d00::1]', '[3000::1]', '[3ffe::1]', '[3fff::1]', '[2002:c000:0201::1]', '[5f00::1]', '[fe80::1]', '[fec0::1]', '[fc00::1]', '[ff02::1]' ),
			'ipv4-mapped v6' => array( '[::ffff:127.0.0.1]', '[::ffff:192.0.2.1]', '[::ffff:100.64.0.1]', '[::ffff:224.0.0.1]', '[0:0:0:0:0:ffff:c000:0201]', '[::ffff:93.184.216.34]' ),
			'userinfo/ports' => array( 'user:pass@example.test', 'user@example.test', '@example.test', ':@example.test', 'example.test:0', 'example.test:99999' ),
		);
		foreach ( $rejected_authorities as $group => $authorities ) {
			foreach ( $authorities as $index => $authority ) {
				yield "{$group} #{$index}" => array( "https://{$authority}/docs" );
			}
		}
	}

	#[DataProvider( 'invalid_urls' )]
	public function test_rejects_invalid_homepage_and_support_urls( string $url ): void {
		self::assert_throws( InvalidArgumentException::class, static fn (): ExtensionMetadata => new ExtensionMetadata( homepage_url: $url ), 'Expected invalid homepage_url to throw.' );
		self::assert_throws( InvalidArgumentException::class, static fn (): ExtensionMetadata => new ExtensionMetadata( support_url: $url ), 'Expected invalid support_url to throw.' );
	}

	public function test_accepts_icon_paths_at_count_and_byte_limits(): void {
		foreach ( array( array_fill( 0, 8, 'M0 0L24 24' ), array( 'M' . str_repeat( '0', 4095 ) ), array_fill( 0, 4, 'M' . str_repeat( '0', 1023 ) ) ) as $paths ) {
			self::assertSame( $paths, ( new ExtensionMetadata( icon_paths: $paths ) )->icon_paths );
		}
	}

	/** @return iterable<string, array{array<mixed>}> */
	public static function invalid_icon_paths(): iterable {
		$padded = str_repeat( ' ', 1024 ) . 'M0 0' . str_repeat( ' ', 1024 );
		$entry  = static fn ( array $extra ): array => array( array( array( 'd' => 'M0 0L1 1' ) + $extra ) );

		foreach ( array( '', '   ', '<svg viewBox="0 0 24 24"><path d="M0 0"/></svg>', 'M0 0" onclick="alert(1)', 'M0 0;L1 1', "M0 0\nL1 1", "M0 0\rL1 1", "M0 0\tL1 1", "M0 0\0L1 1" ) as $index => $bad_path ) {
			yield "invalid path string #{$index}" => array( array( $bad_path ) );
		}

		yield from array(
			'empty array'                       => array( array() ),
			'associative array'                 => array( array( 'a' => 'M0 0L1 1' ) ),
			'non-zero indexed list'             => array( array( 1 => 'M0 0L1 1' ) ),
			'nine paths'                        => array( array_fill( 0, 9, 'M0 0L1 1' ) ),
			'single path over 4096'             => array( array( 'M' . str_repeat( '0', 4096 ) ) ),
			'single padded path over 4096 raw'  => array( array( ' M' . str_repeat( '0', 4095 ) . ' ' ) ),
			'multi path over 4096'              => array( array( 'M' . str_repeat( '0', 2047 ), 'M' . str_repeat( '0', 2048 ) ) ),
			'padded string paths over 4096 raw' => array( array( $padded, $padded ) ),
			'padded array d over 4096 raw'      => array( array( array( 'd' => $padded ), array( 'd' => $padded ) ) ),
			'array missing d key'               => array( array( array( 'fill_rule' => 'evenodd' ) ) ),
			'array non-string d'                => array( array( array( 'd' => 123 ) ) ),
			'array extra unknown key'           => $entry( array( 'stroke' => '#000000' ) ),
			'array numeric extra key'           => $entry( array( 0 => 'extra' ) ),
			'invalid fill_rule value'           => $entry( array( 'fill_rule' => 'inherit' ) ),
			'null fill_rule value'              => $entry( array( 'fill_rule' => null ) ),
			'invalid tone value'                => $entry( array( 'tone' => 'accent' ) ),
			'uppercase tone value'              => $entry( array( 'tone' => 'PRIMARY' ) ),
			'empty tone value'                  => $entry( array( 'tone' => '' ) ),
			'null tone value'                   => $entry( array( 'tone' => null ) ),
			'non-string tone value'             => $entry( array( 'tone' => 1 ) ),
			'non-string non-array row'          => array( array( 42 ) ),
		);
	}

	/** @param array<mixed> $icon_paths */
	#[DataProvider( 'invalid_icon_paths' )]
	public function test_rejects_invalid_icon_paths( array $icon_paths ): void {
		$this->expectException( InvalidArgumentException::class );
		// @phpstan-ignore argument.type (Negative contract test verifies runtime validation of malformed icon_paths shapes.)
		new ExtensionMetadata( icon_paths: $icon_paths );
	}

	/** @return iterable<string, array{string}> */
	public static function valid_icon_view_boxes(): iterable {
		yield from self::single_arg_cases( array( '0 0 12 12', '0 0 24 24', '0 0 128 128', '0 0 512 512' ) );
	}

	#[DataProvider( 'valid_icon_view_boxes' )]
	public function test_accepts_valid_square_icon_view_boxes( string $view_box ): void {
		self::assertSame( $view_box, ( new ExtensionMetadata( icon_view_box: $view_box ) )->icon_view_box );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_icon_view_boxes(): iterable {
		yield from self::single_arg_cases(
			array( '0 0 11 11', '0 0 513 513', '0 0 0 0', '0 0 24 32', '1 0 24 24', '0 0 024 024', '0 0 24.5 24.5', ' 0 0 24 24 ', "0 0 24 24\n", '' )
		);
	}

	#[DataProvider( 'invalid_icon_view_boxes' )]
	public function test_rejects_invalid_icon_view_boxes( string $view_box ): void {
		$this->expectException( InvalidArgumentException::class );
		new ExtensionMetadata( icon_view_box: $view_box );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_colors(): iterable {
		yield from self::single_arg_cases(
			array( '', '#fff', '#24292fff', '24292f', 'rebeccapurple', 'var(--wp-admin-theme-color)', 'url(https://example.test/x)', '#24292f; color: red', '#24292g', "#24292f\n", ' #24292f ' )
		);
	}

	#[DataProvider( 'invalid_colors' )]
	public function test_rejects_invalid_primary_and_secondary_colors( string $color ): void {
		self::assert_throws( InvalidArgumentException::class, static fn (): ExtensionMetadata => new ExtensionMetadata( primary_color: $color ), 'Expected invalid primary_color to throw.' );
		self::assert_throws( InvalidArgumentException::class, static fn (): ExtensionMetadata => new ExtensionMetadata( secondary_color: $color ), 'Expected invalid secondary_color to throw.' );
	}

	/**
	 * @param list<string> $values
	 * @return iterable<string, array{string}>
	 */
	private static function single_arg_cases( array $values ): iterable {
		foreach ( $values as $index => $value ) {
			yield "case #{$index}" => array( $value );
		}
	}
}
