<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminIcon;
use RAN\Extension\ExtensionMetadata;

final class AdminIconTest extends TestCase {

	private const array EXPECTED_CUSTOM_24 = array(
		'blocks',
		'site-frame',
		'git-host',
		'migrator',
		'transporter',
		'blueprint-export',
		'blueprint-import',
		'extensions',
		'layers',
		'compass',
	);

	private const array EXPECTED_FILLED_16 = array(
		'repo',
		'broadcast',
		'git-branch',
		'tag',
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
	);

	public function test_locked_core_glyph_catalog_renders_decorative_svgs_with_expected_view_boxes(): void {
		$expected_keys = array_merge( self::EXPECTED_CUSTOM_24, self::EXPECTED_FILLED_16 );
		self::assertSame( $expected_keys, AdminIcon::glyph_keys() );
		self::assertCount( 40, AdminIcon::glyph_keys() );

		foreach ( self::EXPECTED_CUSTOM_24 as $key ) {
			$svg = AdminIcon::markup( $key, 'ran-booster-icon', 24 );
			self::assertStringStartsWith( '<svg class="ran-booster-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" aria-hidden="true" focusable="false">', $svg, $key );
			self::assertStringEndsWith( '</svg>', $svg, $key );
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
		self::assertSame( AdminIcon::markup( 'migrator', 'ran-booster-icon', 22 ), AdminIcon::extension_markup( $empty_extension, AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22 ) );
		self::assertSame( AdminIcon::markup( 'extensions', 'ran-booster-icon', 22 ), AdminIcon::extension_markup( null, AdminIcon::FALLBACK_ADDON, 'ran-booster-icon', 22 ) );
		self::assertSame( AdminIcon::markup( 'extensions', 'ran-booster-icon', 16 ), AdminIcon::extension_markup( null, 'not-a-glyph' ) );

		ob_start();
		AdminIcon::print_provider( $extension, 'provider-glyph', 20 );
		self::assertSame( $neutral, ob_get_clean() );

		ob_start();
		AdminIcon::print_extension( $empty_extension, AdminIcon::FALLBACK_MIGRATOR, 'migrator-glyph', 18 );
		self::assertSame( AdminIcon::markup( 'migrator', 'migrator-glyph', 18 ), ob_get_clean() );
	}

	public function test_brand_color_requires_explicit_opt_in_and_wcag_non_text_contrast(): void {
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#24292f' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#0052cc' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#2684ff' ) );
		self::assertTrue( AdminIcon::meets_light_surface_contrast( '#8a8a8a' ) );
		self::assertFalse( AdminIcon::meets_light_surface_contrast( '#8b8b8b' ) );
		self::assertFalse( AdminIcon::meets_light_surface_contrast( '#949494' ) );
		self::assertFalse( AdminIcon::meets_light_surface_contrast( '#facc15' ) );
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

		ob_start();
		AdminIcon::print_identity_mark( $provider, 'header-mark', true );
		self::assertSame( $provider_mark, ob_get_clean() );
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
}
