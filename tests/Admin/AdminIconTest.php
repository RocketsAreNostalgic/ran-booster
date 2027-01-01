<?php
/**
 * Unit tests for AdminIcon catalog, contrast guards, optical bounds, and brand marks.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminIcon;
use RAN\Extension\ExtensionMetadata;

final class AdminIconTest extends TestCase {

	private const array EXPECTED_CUSTOM_24 = array(
		'blocks',
		'site-frame',
		'transporter',
		'blueprint-export',
		'blueprint-import',
		'extensions',
		'layers',
		'compass',
	);

	private const array EXPECTED_ROLE_FALLBACK_24 = array(
		'git-host',
		'migrator',
	);

	private const array EXPECTED_FILLED_16 = array(
		'repo',
		'broadcast',
		'git-branch',
		'tag',
		'issue-opened',
		'beaker',
		'key',
		'lock',
		'history',
		'pulse',
		'checklist',
		'download',
		'sync',
		'sliders',
		'paintbrush',
		'server',
		'terminal',
		'file-code',
		'book',
		'bookmark',
		'home',
		'gear',
		'tools',
		'rocket',
		'eye',
		'eye-off',
		'close',
		'copy',
		'check',
		'chevron-left',
		'chevron-right',
		'arrow-switch',
		'alert',
	);

	public function test_locked_core_glyph_catalog_renders_decorative_svgs_with_expected_view_boxes(): void {
		foreach ( self::EXPECTED_CUSTOM_24 as $key ) {
			$svg = AdminIcon::markup( $key, 'ran-booster-icon', 24 );
			self::assertStringStartsWith( '<svg class="ran-booster-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" aria-hidden="true" focusable="false">', $svg, $key );
			self::assertStringEndsWith( '</svg>', $svg, $key );
			self::assertStringNotContainsString( 'role=', $svg, $key );
			self::assertStringNotContainsString( '<title', $svg, $key );
		}

		foreach ( self::EXPECTED_ROLE_FALLBACK_24 as $key ) {
			$svg = AdminIcon::markup( $key, 'ran-booster-icon', 24 );
			self::assertStringStartsWith( '<svg class="ran-booster-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="currentColor" aria-hidden="true" focusable="false">', $svg, $key );
			self::assertStringEndsWith( '</svg>', $svg, $key );
			self::assertSame( 2, substr_count( $svg, '<path d="' ), $key );
			self::assertStringNotContainsString( 'role=', $svg, $key );
			self::assertStringNotContainsString( '<title', $svg, $key );
		}

		foreach ( self::EXPECTED_FILLED_16 as $key ) {
			$svg = AdminIcon::markup( $key );
			self::assertStringStartsWith( '<svg class="ran-booster-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="16" height="16" fill="currentColor" aria-hidden="true" focusable="false">', $svg, $key );
			self::assertStringEndsWith( '</svg>', $svg, $key );
			self::assertStringContainsString( '<path d="', $svg, $key );
			self::assertStringNotContainsString( 'role=', $svg, $key );
			self::assertStringNotContainsString( '<title', $svg, $key );
		}

		self::assertSame( 2, substr_count( AdminIcon::markup( 'copy' ), '<path d="' ) );
		self::assertSame( 2, substr_count( AdminIcon::markup( 'download' ), '<path d="' ) );
		self::assertSame( 2, substr_count( AdminIcon::markup( 'issue-opened' ), '<path d="' ) );
	}

	public function test_unknown_and_retired_glyph_keys_return_empty_and_class_normalization_avoids_duplicates(): void {
		foreach ( array( 'folder-git', '', 'unknown', '"><script>', 'Repo' ) as $invalid ) {
			self::assertSame( '', AdminIcon::markup( $invalid ), $invalid );
		}

		self::assertStringContainsString( 'class="ran-booster-icon custom-glyph"', AdminIcon::markup( 'copy', 'custom-glyph' ) );
		self::assertStringContainsString( 'class="ran-booster-icon custom-glyph"', AdminIcon::markup( 'copy', 'ran-booster-icon custom-glyph' ) );
		self::assertStringContainsString( 'width="1" height="1"', AdminIcon::markup( 'copy', '', 0 ) );

		ob_start();
		AdminIcon::print( 'repo', 'repo-test', 18 );
		self::assertSame( AdminIcon::markup( 'repo', 'repo-test', 18 ), ob_get_clean() );
	}

	public function test_extension_markup_renders_validated_paths_and_falls_back_by_category(): void {
		$extension = new ExtensionMetadata(
			icon_paths: array(
				'M0 0h16v16H0z',
				array(
					'd'         => 'M4 4h8v8H4z',
					'fill_rule' => 'evenodd',
				),
			),
			icon_view_box: '0 0 16 16',
			primary_color: '#24292f',
		);

		$neutral = AdminIcon::extension_markup( $extension, AdminIcon::FALLBACK_PROVIDER, 'provider-glyph', 20 );
		self::assertSame(
			'<svg class="ran-booster-icon provider-glyph" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="20" height="20" fill="currentColor" aria-hidden="true" focusable="false"><path d="M0 0h16v16H0z"></path><path d="M4 4h8v8H4z" fill-rule="evenodd"></path></svg>',
			$neutral
		);
		self::assertStringNotContainsString( 'style=', $neutral );
		self::assertStringNotContainsString( 'ran-booster-icon--branded', $neutral );

		$empty_extension = new ExtensionMetadata( version: '1.2.0', icon_paths: null );
		self::assertSame( AdminIcon::markup( 'git-host', 'ran-booster-icon', 22 ), AdminIcon::provider_markup( null, 'ran-booster-icon', 22 ) );
		self::assertSame( AdminIcon::markup( 'git-host', 'ran-booster-icon', 22 ), AdminIcon::provider_markup( $empty_extension, 'ran-booster-icon', 22 ) );
		self::assertSame( AdminIcon::markup( 'migrator', 'ran-booster-icon', 22 ), AdminIcon::extension_markup( null, AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22 ) );
		self::assertSame( AdminIcon::markup( 'migrator', 'ran-booster-icon', 22 ), AdminIcon::extension_markup( $empty_extension, AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22 ) );
		self::assertSame( AdminIcon::markup( 'extensions', 'ran-booster-icon', 22 ), AdminIcon::extension_markup( null, AdminIcon::FALLBACK_ADDON, 'ran-booster-icon', 22 ) );
		self::assertSame( AdminIcon::markup( 'extensions', 'ran-booster-icon', 16 ), AdminIcon::extension_markup( null, 'not-a-glyph' ) );

		ob_start();
		AdminIcon::print_provider( $extension, 'provider-glyph', 20 );
		self::assertSame( $neutral, ob_get_clean() );

		ob_start();
		AdminIcon::print_extension( $extension, AdminIcon::FALLBACK_ADDON, 'addon-glyph', 14, true );
		self::assertSame( AdminIcon::extension_markup( $extension, AdminIcon::FALLBACK_ADDON, 'addon-glyph', 14, true ), ob_get_clean() );
	}

	public function test_brand_color_requires_explicit_opt_in_and_wcag_non_text_contrast(): void {
		self::assertEqualsWithDelta( 21.0, AdminIcon::contrast_ratio( '#000000', '#ffffff' ), 0.01 );
		self::assertEqualsWithDelta( 21.0, AdminIcon::contrast_ratio( '#ffffff', '#000000' ), 0.01 );
		self::assertEqualsWithDelta( 1.0, AdminIcon::contrast_ratio( '#10364e', '#10364e' ), 0.001 );
		self::assertGreaterThan( 3.0, AdminIcon::contrast_ratio( '#1f2328', '#f0f0f1' ) );
		self::assertGreaterThan( 3.0, AdminIcon::contrast_ratio( '#526576', '#f0f0f1' ) );
		self::assertSame( 0.0, AdminIcon::contrast_ratio( 'invalid', '#ffffff' ) );
		self::assertSame( 0.0, AdminIcon::contrast_ratio( '#ffffff', '#fff' ) );

		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#24292f' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#1f2328' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#526576' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#1868db' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#428bca' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#0052cc' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#2684ff' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#8a8a8a' ) );
		self::assertFalse( AdminIcon::meets_light_surface_contrast( '#8b8b8b' ) );
		self::assertFalse( AdminIcon::meets_light_surface_contrast( '#949494' ) );
		self::assertFalse( AdminIcon::meets_light_surface_contrast( '#facc15' ) );
		self::assertFalse( AdminIcon::meets_light_surface_contrast( '#f2efe5' ) );
		self::assertFalse( AdminIcon::meets_light_surface_contrast( '#ffffff' ) );
		self::assertFalse( AdminIcon::meets_light_surface_contrast( 'not-a-hex' ) );

		$accessible = new ExtensionMetadata(
			icon_paths: array( 'M2 2h20v20H2z' ),
			primary_color: '#0052cc',
		);
		$branded    = AdminIcon::provider_markup( $accessible, 'ran-booster-icon', 22, true );
		self::assertStringContainsString( 'class="ran-booster-icon ran-booster-icon--branded"', $branded );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #0052cc;"', $branded );

		$low_contrast = new ExtensionMetadata(
			icon_paths: array( 'M2 2h20v20H2z' ),
			primary_color: '#facc15',
		);
		$suppressed   = AdminIcon::provider_markup( $low_contrast, 'ran-booster-icon', 22, true );
		self::assertStringNotContainsString( 'ran-booster-icon--branded', $suppressed );
		self::assertStringNotContainsString( '--ran-booster-icon-brand-color', $suppressed );
		self::assertStringNotContainsString( 'style=', $suppressed );
	}

	public function test_three_case_color_model_across_inline_and_framed_identity_marks(): void {
		// Case 1: Two-tone custom icon_paths (primary + secondary tone).
		$two_tone_paths = array(
			array(
				'd'    => 'M0 0h12v12H0z',
				'tone' => 'secondary',
			),
			array(
				'd'         => 'M12 12h12v12H12z',
				'fill_rule' => 'evenodd',
				'tone'      => 'primary',
			),
		);
		$case1_full     = new ExtensionMetadata( icon_paths: $two_tone_paths, primary_color: '#1868db', secondary_color: '#10364e' );
		$case1_svg      = AdminIcon::extension_markup( $case1_full, AdminIcon::FALLBACK_ADDON, '', 16, true );
		self::assertStringContainsString( 'class="ran-booster-icon ran-booster-icon--branded"', $case1_svg );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #1868db; --ran-booster-icon-secondary-color: #10364e;"', $case1_svg );
		self::assertStringContainsString( '<path class="ran-booster-icon__secondary" d="M0 0h12v12H0z"></path><path d="M12 12h12v12H12z" fill-rule="evenodd"></path>', $case1_svg );
		// Framed 40x40 stays neutral #ffffff stock for two-tone custom artwork.
		$case1_framed = AdminIcon::identity_mark( $case1_full, '', true, AdminIcon::FALLBACK_ADDON );
		self::assertStringStartsWith( '<span class="ran-booster-identity-mark" aria-hidden="true">', $case1_framed );
		self::assertStringNotContainsString( 'ran-booster-identity-mark--tinted', $case1_framed );

		// Case 1 unbranded renders all paths in currentColor without secondary styling.
		$case1_unbranded = AdminIcon::extension_markup( $case1_full, AdminIcon::FALLBACK_ADDON, '', 16, false );
		self::assertStringNotContainsString( 'ran-booster-icon--branded', $case1_unbranded );
		self::assertStringNotContainsString( 'ran-booster-icon__secondary', $case1_unbranded );

		// Case 1 with failing primary (#facc15) and passing secondary (#526576): primary uses currentColor, secondary uses #526576.
		$case1_secondary_only = AdminIcon::extension_markup(
			new ExtensionMetadata( icon_paths: $two_tone_paths, primary_color: '#facc15', secondary_color: '#526576' ),
			AdminIcon::FALLBACK_ADDON,
			'',
			16,
			true
		);
		self::assertStringContainsString( 'style="--ran-booster-icon-secondary-color: #526576;"', $case1_secondary_only );
		self::assertStringNotContainsString( '--ran-booster-icon-brand-color', $case1_secondary_only );
		self::assertStringContainsString( '<path class="ran-booster-icon__secondary" d="M0 0h12v12H0z"></path>', $case1_secondary_only );

		// Case 1 with passing primary (#1f2328) and failing secondary (#facc15): secondary inherits resolved primary color.
		$case1_primary_only = AdminIcon::extension_markup(
			new ExtensionMetadata( icon_paths: $two_tone_paths, primary_color: '#1f2328', secondary_color: '#facc15' ),
			AdminIcon::FALLBACK_ADDON,
			'',
			16,
			true
		);
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #1f2328;"', $case1_primary_only );
		self::assertStringNotContainsString( '--ran-booster-icon-secondary-color', $case1_primary_only );
		self::assertStringNotContainsString( 'ran-booster-icon__secondary', $case1_primary_only );

		// Case 2: Monochrome custom icon_paths with light ink (#ffffff) on dark secondary stock (#1868db).
		$case2_inverted = new ExtensionMetadata( icon_paths: array( 'M2 2h20v20H2z' ), primary_color: '#ffffff', secondary_color: '#1868db' );
		$case2_inline   = AdminIcon::extension_markup( $case2_inverted, AdminIcon::FALLBACK_ADDON, '', 16, true );
		self::assertStringNotContainsString( 'ran-booster-icon--branded', $case2_inline );
		$case2_framed = AdminIcon::identity_mark( $case2_inverted, '', true, AdminIcon::FALLBACK_ADDON );
		self::assertStringStartsWith( '<span class="ran-booster-identity-mark ran-booster-identity-mark--tinted" style="--ran-booster-identity-mark-bg: #1868db; --ran-booster-identity-mark-color: #ffffff;" aria-hidden="true">', $case2_framed );
		self::assertStringNotContainsString( 'ran-booster-icon--branded', $case2_framed );

		// Case 2 with low primary/secondary pair contrast stays on neutral #ffffff stock with contrast-guarded primary.
		$case2_low_pair = new ExtensionMetadata( icon_paths: array( 'M2 2h20v20H2z' ), primary_color: '#1868db', secondary_color: '#10364e' );
		$case2_neutral  = AdminIcon::identity_mark( $case2_low_pair, '', true, AdminIcon::FALLBACK_ADDON );
		self::assertStringStartsWith( '<span class="ran-booster-identity-mark" aria-hidden="true">', $case2_neutral );
		self::assertStringContainsString( '--ran-booster-icon-brand-color: #1868db;', $case2_neutral );

		// Case 3a: Role fallback (git-host / migrator) with secondary >= 3:1 vs #f0f0f1 renders two-tone on neutral stock.
		$github_meta   = new ExtensionMetadata( icon_paths: null, primary_color: '#1f2328', secondary_color: '#526576' );
		$github_inline = AdminIcon::provider_markup( $github_meta, '', 16, true );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #1f2328; --ran-booster-icon-secondary-color: #526576;"', $github_inline );
		self::assertStringContainsString( '<path class="ran-booster-icon__secondary" d="M4.85 8.55', $github_inline );
		self::assertStringContainsString( '></path><path d="M3.95 13.60', $github_inline );
		$github_framed = AdminIcon::identity_mark( $github_meta, '', true );
		self::assertStringStartsWith( '<span class="ran-booster-identity-mark" aria-hidden="true">', $github_framed );
		self::assertStringNotContainsString( 'ran-booster-identity-mark--tinted', $github_framed );

		$migrator_meta   = new ExtensionMetadata( icon_paths: null, primary_color: '#428bca', secondary_color: '#10364e' );
		$migrator_inline = AdminIcon::extension_markup( $migrator_meta, AdminIcon::FALLBACK_MIGRATOR, '', 16, true );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #428bca; --ran-booster-icon-secondary-color: #10364e;"', $migrator_inline );
		self::assertStringContainsString( '<path class="ran-booster-icon__secondary" d="M4.95 10.20', $migrator_inline );
		self::assertStringContainsString( '></path><path d="M3.90 13.00', $migrator_inline );

		// Case 3b: Role fallback with light secondary (< 3:1 vs #f0f0f1) that pairs >= 3:1 with primary -> single-tone inline, tinted 40x40 stock.
		$light_stock_meta   = new ExtensionMetadata( icon_paths: null, primary_color: '#10364e', secondary_color: '#f2efe5' );
		$light_stock_inline = AdminIcon::provider_markup( $light_stock_meta, '', 16, true );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #10364e;"', $light_stock_inline );
		self::assertStringNotContainsString( 'ran-booster-icon__secondary', $light_stock_inline );
		$light_stock_framed = AdminIcon::identity_mark( $light_stock_meta, '', true );
		self::assertStringStartsWith( '<span class="ran-booster-identity-mark ran-booster-identity-mark--tinted" style="--ran-booster-identity-mark-bg: #f2efe5; --ran-booster-identity-mark-color: #10364e;" aria-hidden="true">', $light_stock_framed );
		self::assertStringNotContainsString( 'ran-booster-icon--branded', $light_stock_framed );

		// Case 3c: Role fallback with neither contrast passing renders unbranded currentColor on neutral stock.
		$failing_meta   = new ExtensionMetadata( icon_paths: null, primary_color: '#facc15', secondary_color: '#f2efe5' );
		$failing_framed = AdminIcon::identity_mark( $failing_meta, '', true );
		self::assertStringStartsWith( '<span class="ran-booster-identity-mark" aria-hidden="true">', $failing_framed );
		self::assertStringNotContainsString( 'style=', $failing_framed );

		// Case 3d: Non-split fallback (extensions) honors primary inline and tinted 40x40 stock when primary/secondary pair passes.
		$addon_meta   = new ExtensionMetadata( icon_paths: null, primary_color: '#10364e', secondary_color: '#f2efe5' );
		$addon_inline = AdminIcon::extension_markup( $addon_meta, AdminIcon::FALLBACK_ADDON, '', 16, true );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #10364e;"', $addon_inline );
		self::assertStringContainsString( 'fill="none" stroke="currentColor"', $addon_inline );
		$addon_framed = AdminIcon::identity_mark( $addon_meta, '', true, AdminIcon::FALLBACK_ADDON );
		self::assertStringStartsWith( '<span class="ran-booster-identity-mark ran-booster-identity-mark--tinted" style="--ran-booster-identity-mark-bg: #f2efe5; --ran-booster-identity-mark-color: #10364e;" aria-hidden="true">', $addon_framed );
		self::assertStringContainsString( AdminIcon::markup( 'extensions', 'ran-booster-identity-mark__glyph', 22 ), $addon_framed );
	}

	public function test_migrator_fallback_supports_custom_paths_two_tone_brand_low_contrast_rejection_and_neutral_mark(): void {
		self::assertSame( 'migrator', AdminIcon::FALLBACK_MIGRATOR );

		// Custom validated icon_paths with contrast-guarded brand colors.
		$custom_meta = new ExtensionMetadata(
			icon_paths: array(
				array(
					'd'    => 'M2 2h10v10H2z',
					'tone' => 'secondary',
				),
				array(
					'd'         => 'M12 12h10v10H12z',
					'fill_rule' => 'evenodd',
				),
			),
			primary_color: '#1868db',
			secondary_color: '#10364e',
		);
		$custom_svg  = AdminIcon::extension_markup( $custom_meta, AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22, true );
		self::assertStringContainsString( 'class="ran-booster-icon ran-booster-icon--branded"', $custom_svg );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #1868db; --ran-booster-icon-secondary-color: #10364e;"', $custom_svg );
		self::assertStringContainsString( 'width="22" height="22" fill="currentColor" aria-hidden="true" focusable="false"', $custom_svg );
		self::assertStringContainsString( '<path class="ran-booster-icon__secondary" d="M2 2h10v10H2z"></path><path d="M12 12h10v10H12z" fill-rule="evenodd"></path>', $custom_svg );

		// Series 0100 two-tone migrator role glyph when icon_paths is null and both brand colors pass >= 3.0:1.
		$branded_fallback = AdminIcon::extension_markup(
			new ExtensionMetadata( icon_paths: null, primary_color: '#428bca', secondary_color: '#10364e' ),
			AdminIcon::FALLBACK_MIGRATOR,
			'ran-booster-icon',
			22,
			true
		);
		self::assertStringContainsString( 'class="ran-booster-icon ran-booster-icon--branded"', $branded_fallback );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #428bca; --ran-booster-icon-secondary-color: #10364e;"', $branded_fallback );
		self::assertStringContainsString( 'viewBox="0 0 24 24" width="22" height="22" fill="currentColor" aria-hidden="true" focusable="false"', $branded_fallback );
		self::assertStringContainsString( '<path class="ran-booster-icon__secondary" d="M4.95 10.20', $branded_fallback );
		self::assertStringContainsString( '></path><path d="M3.90 13.00', $branded_fallback );

		// Low-contrast brand colors are rejected and fall back safely to neutral currentColor without --branded.
		$low_contrast = AdminIcon::extension_markup(
			new ExtensionMetadata( icon_paths: null, primary_color: '#facc15', secondary_color: '#f2efe5' ),
			AdminIcon::FALLBACK_MIGRATOR,
			'ran-booster-icon',
			22,
			true
		);
		self::assertSame( AdminIcon::markup( 'migrator', 'ran-booster-icon', 22 ), $low_contrast );
		self::assertStringNotContainsString( 'ran-booster-icon--branded', $low_contrast );
		self::assertStringNotContainsString( 'ran-booster-icon__secondary', $low_contrast );
		self::assertStringNotContainsString( 'style=', $low_contrast );

		// Failing secondary with passing primary drops secondary tinting rather than emitting low-contrast color.
		$partial_contrast = AdminIcon::extension_markup(
			new ExtensionMetadata( icon_paths: null, primary_color: '#10364e', secondary_color: '#f2efe5' ),
			AdminIcon::FALLBACK_MIGRATOR,
			'ran-booster-icon',
			22,
			true
		);
		self::assertStringContainsString( 'class="ran-booster-icon ran-booster-icon--branded"', $partial_contrast );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #10364e;"', $partial_contrast );
		self::assertStringNotContainsString( '--ran-booster-icon-secondary-color', $partial_contrast );
		self::assertStringNotContainsString( 'ran-booster-icon__secondary', $partial_contrast );

		// Omitted metadata or colors render a neutral decorative migrator glyph.
		$neutral_null    = AdminIcon::extension_markup( null, AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22, true );
		$neutral_nocolor = AdminIcon::extension_markup( new ExtensionMetadata( version: '1.0.0' ), AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22, true );
		self::assertSame( AdminIcon::markup( 'migrator', 'ran-booster-icon', 22 ), $neutral_null );
		self::assertSame( $neutral_null, $neutral_nocolor );
		self::assertStringContainsString( 'aria-hidden="true" focusable="false"', $neutral_null );
		self::assertStringNotContainsString( 'ran-booster-icon--branded', $neutral_null );
	}

	public function test_extension_tile_markup_renders_series_0100_layout_and_never_embeds_custom_paths(): void {
		$default_tile = AdminIcon::extension_tile_markup( null );
		self::assertStringContainsString( '<rect class="ran-booster-extension-tile__field" width="128" height="128" fill="#f2efe5"/>', $default_tile );
		self::assertStringContainsString( '<g class="ran-booster-extension-tile__mark ran-booster-extension-tile__mark--stroke" transform="translate(32 16) scale(2.6667)" fill="none" stroke="#10364e">', $default_tile );
		self::assertStringContainsString( '<rect class="ran-booster-extension-tile__band" x="0" y="98" width="128" height="30" fill="#10364e"/>', $default_tile );
		self::assertStringContainsString( '<g class="ran-booster-extension-tile__hatch" transform="translate(29 108)" fill="none" stroke="#f2efe5" stroke-width="1.4" stroke-opacity="0.72"><path d="M0 10L10 0M7.5 10L17.5 0M15 10L25 0M22.5 10L32.5 0M30 10L40 0M37.5 10L47.5 0M45 10L55 0M52.5 10L62.5 0M60 10L70 0"/></g>', $default_tile );
		self::assertStringContainsString( '<rect class="ran-booster-extension-tile__edge" x="0.5" y="0.5" width="127" height="127" fill="none" stroke="#10364e" stroke-opacity="0.16"/>', $default_tile );

		// #2164 invariant: custom ExtensionMetadata::$icon_paths must never be rendered at 128x128.
		$branded_provider = new ExtensionMetadata(
			icon_paths: array( 'M1 2h14v12H1z' ),
			primary_color: '#1868db',
			secondary_color: '#10364e'
		);
		$provider_tile    = AdminIcon::extension_tile_markup( $branded_provider, 'plugin-icon', AdminIcon::FALLBACK_PROVIDER );
		self::assertStringContainsString( 'class="plugin-icon ran-booster-extension-tile"', $provider_tile );
		self::assertStringContainsString( '<path fill="#10364e" d="M4.85 8.55', $provider_tile );
		self::assertStringContainsString( '<path fill="#1868db" d="M3.95 13.60', $provider_tile );
		self::assertStringContainsString( '<rect class="ran-booster-extension-tile__band" x="0" y="98" width="128" height="30" fill="#1868db"/>', $provider_tile );
		self::assertStringNotContainsString( 'M1 2h14v12H1z', $provider_tile );

		// Low-contrast primary_color falls back to Booster Navy (#10364e).
		$low_contrast_tile = AdminIcon::extension_tile_markup(
			new ExtensionMetadata( primary_color: '#facc15', secondary_color: '#f2efe5' )
		);
		self::assertStringContainsString( 'stroke="#10364e"', $low_contrast_tile );
		self::assertStringContainsString( 'fill="#10364e"', $low_contrast_tile );
		self::assertStringNotContainsString( '#facc15', $low_contrast_tile );

		ob_start();
		AdminIcon::print_extension_tile( $branded_provider, 'plugin-icon', AdminIcon::FALLBACK_PROVIDER );
		self::assertSame( $provider_tile, ob_get_clean() );
	}

	public function test_identity_mark_renders_single_icon_entity_and_provider_marks(): void {
		$plugin_mark = AdminIcon::identity_mark( 'blocks' );
		self::assertStringStartsWith( '<span class="ran-booster-identity-mark" aria-hidden="true">', $plugin_mark );
		self::assertStringContainsString( AdminIcon::markup( 'blocks', 'ran-booster-identity-mark__glyph', 22 ), $plugin_mark );
		self::assertStringNotContainsString( 'ran-booster-identity-mark--composite', $plugin_mark );
		self::assertStringNotContainsString( 'ran-booster-identity-mark__badge', $plugin_mark );
		self::assertSame( '', AdminIcon::identity_mark( 'folder-git' ) );

		$repo_mark = AdminIcon::identity_mark( 'repo' );
		self::assertStringContainsString( AdminIcon::markup( 'repo', 'ran-booster-identity-mark__glyph', 22 ), $repo_mark );
		self::assertStringNotContainsString( 'ran-booster-identity-mark__badge', $repo_mark );

		$provider      = new ExtensionMetadata(
			icon_paths: array( 'M1 1h14v14H1z' ),
			icon_view_box: '0 0 16 16',
			primary_color: '#24292f',
		);
		$provider_mark = AdminIcon::identity_mark( $provider, 'header-mark', true );
		self::assertStringStartsWith( '<span class="ran-booster-identity-mark header-mark" aria-hidden="true">', $provider_mark );
		self::assertStringContainsString( AdminIcon::provider_markup( $provider, 'ran-booster-identity-mark__glyph', 22, true ), $provider_mark );
		self::assertStringNotContainsString( 'ran-booster-identity-mark__badge', $provider_mark );

		$fallback_provider_mark = AdminIcon::identity_mark( null );
		self::assertStringContainsString( AdminIcon::markup( 'git-host', 'ran-booster-identity-mark__glyph', 22 ), $fallback_provider_mark );

		$fallback_addon_mark = AdminIcon::identity_mark( null, '', true, AdminIcon::FALLBACK_ADDON );
		self::assertStringContainsString( AdminIcon::markup( 'extensions', 'ran-booster-identity-mark__glyph', 22 ), $fallback_addon_mark );
	}

	public function test_for_operation_maps_known_operations_and_optional_deployment_fallback(): void {
		self::assertSame( 'broadcast', AdminIcon::for_operation( 'webhook.push' ) );
		self::assertSame( 'git-branch', AdminIcon::for_operation( 'branch.deploy' ) );
		self::assertSame( 'tag', AdminIcon::for_operation( 'package.switch' ) );
		self::assertSame( 'sync', AdminIcon::for_operation( 'package.update' ) );
		self::assertSame( 'blueprint-export', AdminIcon::for_operation( 'blueprint.export' ) );
		self::assertSame( 'blueprint-import', AdminIcon::for_operation( 'blueprint.apply' ) );
		self::assertSame( 'lock', AdminIcon::for_operation( 'storage.provision' ) );
		self::assertSame( '', AdminIcon::for_operation( 'unknown.op' ) );
		self::assertSame( 'broadcast', AdminIcon::for_operation( '', 'webhook' ) );
		self::assertSame( 'sync', AdminIcon::for_operation( '', 'manual' ) );
	}

	public function test_print_toggle_template_prints_one_keyed_icon_per_toggle_glyph(): void {
		ob_start();
		AdminIcon::print_toggle_template();
		$template = (string) ob_get_clean();

		if ( 1 !== preg_match( '#^<template id="ran-booster-admin-icons">(.*)</template>$#s', $template, $matches ) ) {
			self::fail( 'Expected toggle icon template wrapper.' );
		}

		$icons = $matches[1];
		self::assertSame( 3, substr_count( $icons, '<svg ' ) );
		self::assertSame( 'ran-booster-admin-icons', AdminIcon::TEMPLATE_ID );

		foreach ( array( 'eye', 'eye-off', 'close' ) as $icon ) {
			self::assertStringContainsString(
				str_replace( '<svg ', '<svg data-ran-booster-admin-icon="' . $icon . '" ', AdminIcon::markup( $icon, 'ran-booster-icon', 16 ) ),
				$icons,
				$icon
			);
		}
	}

	public function test_24x24_custom_and_role_fallback_glyphs_stay_optically_balanced_within_view_box(): void {
		$families = array(
			array(
				'keys'           => self::EXPECTED_CUSTOM_24,
				'paint_attr'     => 'stroke="currentColor"',
				'expect_strokes' => true,
				'min_axis_ratio' => 0.80,
			),
			array(
				'keys'           => self::EXPECTED_ROLE_FALLBACK_24,
				'paint_attr'     => 'fill="currentColor"',
				'expect_strokes' => false,
				'min_axis_ratio' => 0.82,
			),
		);

		foreach ( $families as $family ) {
			foreach ( $family['keys'] as $key ) {
				foreach ( array( 16, 20 ) as $size ) {
					$svg = AdminIcon::markup( $key, 'ran-booster-icon', $size );
					self::assertStringContainsString( 'width="' . $size . '" height="' . $size . '"', $svg, $key );
					self::assertStringContainsString( $family['paint_attr'] . ' aria-hidden="true" focusable="false"', $svg, $key );
				}

				$bounds = self::measure_svg_bounds( AdminIcon::markup( $key, 'ran-booster-icon', 16 ), $family['expect_strokes'] );
				self::assertGreaterThanOrEqual( 1.0, $bounds['min_x'], $key . ' clips left viewBox edge' );
				self::assertLessThanOrEqual( 23.0, $bounds['max_x'], $key . ' clips right viewBox edge' );
				self::assertGreaterThanOrEqual( 1.0, $bounds['min_y'], $key . ' clips top viewBox edge' );
				self::assertLessThanOrEqual( 23.0, $bounds['max_y'], $key . ' clips bottom viewBox edge' );
				self::assertGreaterThanOrEqual( $family['min_axis_ratio'], ( $bounds['max_x'] - $bounds['min_x'] ) / 24.0, $key . ' optical width' );
				self::assertGreaterThanOrEqual( $family['min_axis_ratio'], ( $bounds['max_y'] - $bounds['min_y'] ) / 24.0, $key . ' optical height' );
				self::assertGreaterThanOrEqual( 0.87, max( $bounds['max_x'] - $bounds['min_x'], $bounds['max_y'] - $bounds['min_y'] ) / 24.0, $key . ' major-axis footprint' );
				self::assertEqualsWithDelta( 12.0, ( $bounds['min_x'] + $bounds['max_x'] ) / 2.0, 0.1, $key . ' horizontal center' );
				self::assertEqualsWithDelta( 12.0, ( $bounds['min_y'] + $bounds['max_y'] ) / 2.0, 0.1, $key . ' vertical center' );
			}
		}
	}

	/** @return array{min_x: float, max_x: float, min_y: float, max_y: float} */
	private static function measure_svg_bounds( string $svg, bool $expect_strokes ): array {
		$root = simplexml_load_string( $svg );
		self::assertInstanceOf( \SimpleXMLElement::class, $root, 'Expected valid SVG XML.' );

		$min_x = 99.0;
		$max_x = -99.0;
		$min_y = 99.0;
		$max_y = -99.0;

		foreach ( $root->children() as $child ) {
			$attr = static fn ( string $name ): string => (string) ( $child->attributes()[ $name ] ?? '' );

			$pad = 0.0;
			if ( $expect_strokes ) {
				$stroke_width = (float) $attr( 'stroke-width' );
				self::assertGreaterThanOrEqual( 1.7, $stroke_width );
				self::assertLessThanOrEqual( 2.0, $stroke_width );
				$pad = $stroke_width / 2.0;
			}

			$points = match ( $child->getName() ) {
				'rect'    => array(
					array( (float) $attr( 'x' ), (float) $attr( 'y' ) ),
					array(
						(float) $attr( 'x' ) + (float) $attr( 'width' ),
						(float) $attr( 'y' ) + (float) $attr( 'height' ),
					),
				),
				'line'    => array(
					array( (float) $attr( 'x1' ), (float) $attr( 'y1' ) ),
					array( (float) $attr( 'x2' ), (float) $attr( 'y2' ) ),
				),
				'circle'  => array(
					array( (float) $attr( 'cx' ) - (float) $attr( 'r' ), (float) $attr( 'cy' ) - (float) $attr( 'r' ) ),
					array( (float) $attr( 'cx' ) + (float) $attr( 'r' ), (float) $attr( 'cy' ) + (float) $attr( 'r' ) ),
				),
				'polygon' => self::parse_polygon_points( $attr( 'points' ) ),
				'path'    => self::parse_path_points( $attr( 'd' ) ),
				default   => array(),
			};

			foreach ( $points as $point ) {
				$min_x = min( $min_x, $point[0] - $pad );
				$max_x = max( $max_x, $point[0] + $pad );
				$min_y = min( $min_y, $point[1] - $pad );
				$max_y = max( $max_y, $point[1] + $pad );
			}
		}

		return array(
			'min_x' => $min_x,
			'max_x' => $max_x,
			'min_y' => $min_y,
			'max_y' => $max_y,
		);
	}

	/** @return list<array{0: float, 1: float}> */
	private static function parse_polygon_points( string $points_attr ): array {
		$pairs  = preg_split( '/\s+/', trim( $points_attr ) );
		$result = array();
		if ( ! is_array( $pairs ) ) {
			return $result;
		}
		foreach ( $pairs as $pair ) {
			$coords = explode( ',', $pair );
			if ( 2 === count( $coords ) ) {
				$result[] = array( (float) $coords[0], (float) $coords[1] );
			}
		}

		return $result;
	}

	/** @return list<array{0: float, 1: float}> */
	private static function parse_path_points( string $path_data ): array {
		preg_match_all( '/[a-zA-Z]|-?\d*\.?\d+/', $path_data, $matches );
		$tokens = $matches[0];
		$count  = count( $tokens );
		$i      = 0;
		$cmd    = '';
		$x      = 0.0;
		$y      = 0.0;
		$sx     = 0.0;
		$sy     = 0.0;
		$points = array();

		while ( $i < $count ) {
			if ( 1 === preg_match( '/^[a-zA-Z]$/', $tokens[ $i ] ) ) {
				$cmd = $tokens[ $i ];
				++$i;
			}
			switch ( $cmd ) {
				case 'Z':
				case 'z':
					$x = $sx;
					$y = $sy;
					continue 2;
				case 'M':
				case 'L':
					$x  = (float) $tokens[ $i ];
					$y  = (float) $tokens[ $i + 1 ];
					$i += 2;
					if ( 'M' === $cmd ) {
						$sx  = $x;
						$sy  = $y;
						$cmd = 'L';
					}
					break;
				case 'm':
				case 'l':
					$x += (float) $tokens[ $i ];
					$y += (float) $tokens[ $i + 1 ];
					$i += 2;
					if ( 'm' === $cmd ) {
						$sx  = $x;
						$sy  = $y;
						$cmd = 'l';
					}
					break;
				case 'H':
					$x = (float) $tokens[ $i ];
					++$i;
					break;
				case 'h':
					$x += (float) $tokens[ $i ];
					++$i;
					break;
				case 'V':
					$y = (float) $tokens[ $i ];
					++$i;
					break;
				case 'v':
					$y += (float) $tokens[ $i ];
					++$i;
					break;
				case 'A':
					$rx = (float) $tokens[ $i ];
					$ry = (float) $tokens[ $i + 1 ];
					$nx = (float) $tokens[ $i + 5 ];
					$ny = (float) $tokens[ $i + 6 ];
					$i += 7;
					if ( abs( $ny - $y ) < 0.001 && abs( abs( $nx - $x ) - ( 2.0 * $rx ) ) < 0.05 ) {
						$cx       = ( $x + $nx ) / 2.0;
						$points[] = array( $cx, $y - $ry );
						$points[] = array( $cx, $y + $ry );
					}
					$x = $nx;
					$y = $ny;
					break;
				default:
					++$i;
					continue 2;
			}
			$points[] = array( $x, $y );
		}

		return $points;
	}
}
