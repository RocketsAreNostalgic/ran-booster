<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\NoticeIcon;

final class NoticeIconTest extends TestCase {

	public function test_each_intent_draws_one_decorative_notice_icon(): void {
		foreach ( array(
			'info'    => 1,
			'warning' => 1,
			'success' => 2,
			'error'   => 1,
		) as $intent => $paths ) {
			$svg = NoticeIcon::markup( $intent );
			self::assertStringStartsWith( '<svg class="ran-wp-ui-notice__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false">', $svg, $intent );
			self::assertStringEndsWith( '</svg>', $svg );
			self::assertSame( $paths, substr_count( $svg, '<path d="' ), $intent );
			self::assertStringNotContainsString( 'role=', $svg );
			self::assertStringNotContainsString( '<title', $svg );
		}
		self::assertStringContainsString( '<path d="M9 12L11 14L15 10"></path>', NoticeIcon::markup( 'success' ) );
		self::assertStringNotContainsString( 'stroke-linejoin', NoticeIcon::markup( 'error' ) );
		self::assertNotSame( NoticeIcon::markup( 'warning' ), NoticeIcon::markup( 'error' ) );
	}

	public function test_neutral_and_unknown_intents_have_no_icon(): void {
		foreach ( array( 'neutral', 'not_applicable', 'not_checked', '', 'high', 'Error', '"><script>' ) as $intent ) {
			self::assertSame( '', NoticeIcon::markup( $intent ) );
		}
	}

	public function test_status_markup_draws_all_six_unified_status_icons(): void {
		foreach ( array(
			'info'           => array( 'is-info', 1 ),
			'warning'        => array( 'is-warning', 1 ),
			'success'        => array( 'is-success', 2 ),
			'error'          => array( 'is-error', 1 ),
			'not_applicable' => array( 'is-not-applicable', 2 ),
			'not_checked'    => array( 'is-not-checked', 1 ),
		) as $status => $expected ) {
			$svg = NoticeIcon::status_markup( $status );
			self::assertStringStartsWith(
				'<svg class="ran-booster-status-icon ' . $expected[0] . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false">',
				$svg,
				$status
			);
			self::assertStringEndsWith( '</svg>', $svg, $status );
			self::assertSame( $expected[1], substr_count( $svg, '<path d="' ), $status );
			self::assertStringNotContainsString( 'role=', $svg, $status );
			self::assertStringNotContainsString( '<title', $svg, $status );
		}
		self::assertStringContainsString( '<path d="M8.5 12H15.5"></path>', NoticeIcon::status_markup( 'not_applicable' ) );
		self::assertStringContainsString( 'A7.25 7.25 0 0 1', NoticeIcon::status_markup( 'not_checked' ) );
		self::assertSame( '', NoticeIcon::status_markup( 'neutral' ) );
		self::assertSame( '', NoticeIcon::status_markup( '"><script>' ) );
	}

	public function test_state_mapping_and_printers_emit_matching_status_icons(): void {
		foreach ( array(
			'is-ok'      => 'success',
			'is-warning' => 'warning',
			'is-error'   => 'error',
			'is-info'    => 'info',
			'is-pending' => 'not_checked',
			'is-neutral' => 'not_applicable',
		) as $state => $status ) {
			self::assertSame( $status, NoticeIcon::status_for_state( $state ), $state );
			ob_start();
			NoticeIcon::print_state( $state );
			self::assertSame( NoticeIcon::status_markup( $status ), ob_get_clean(), $state );
		}
		self::assertSame( '', NoticeIcon::status_for_state( 'is-unknown' ) );
		ob_start();
		NoticeIcon::print_state( 'is-unknown' );
		self::assertSame( '', ob_get_clean() );
	}

	public function test_print_intent_prints_the_same_markup(): void {
		ob_start();
		NoticeIcon::print_intent( 'error' );
		self::assertSame( NoticeIcon::markup( 'error' ), ob_get_clean() );
	}

	public function test_print_template_prints_one_keyed_icon_per_intent(): void {
		ob_start();
		NoticeIcon::print_template();
		$template = (string) ob_get_clean();
		if ( 1 !== preg_match( '#^<template id="ran-booster-notice-icons">(.*)</template>$#s', $template, $m ) ) {
			self::fail( 'icon template' );
		}
		$icons = $m[1];
		self::assertSame( 4, substr_count( $icons, '<svg ' ) );
		foreach ( array( 'info', 'warning', 'success', 'error' ) as $intent ) {
			// Dropping the key yields exactly the static icon.
			self::assertStringContainsString( str_replace( '<svg ', '<svg data-ran-booster-notice-icon="' . $intent . '" ', NoticeIcon::markup( $intent ) ), $icons, $intent );
		}
		self::assertStringNotContainsString( 'neutral', $icons );
		self::assertSame( 'ran-booster-notice-icons', NoticeIcon::TEMPLATE_ID );
	}

	public function test_validity_error_markup_draws_16px_decorative_error_icon(): void {
		$svg = NoticeIcon::validity_error_markup();

		self::assertStringStartsWith( '<svg class="ran-wp-ui-validity-indicator__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false">', $svg );
		self::assertStringContainsString( NoticeIcon::PATHS['error'][0][0], $svg );
		self::assertStringEndsWith( '</svg>', $svg );
	}

	public function test_validity_indicator_markup_escapes_plain_text_and_supports_optional_attributes(): void {
		$plain = NoticeIcon::validity_indicator_markup( 'field-err', 'Bad <value> "x"', field: 'branch', hidden: true );
		self::assertSame(
			'<p id="field-err" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="branch" hidden>' . NoticeIcon::validity_error_markup() . '<span>Bad &lt;value&gt; &quot;x&quot;</span></p>',
			$plain
		);

		ob_start();
		NoticeIcon::print_validity_error(
			'linked-err',
			field: 'credential',
			message_html: '<a href="https://example.test">Fix</a>',
			classes: array( 'extra-class' ),
			attributes: array(
				'data-extra' => 'yes',
				'id'         => 'ignored-override',
				'onclick!'   => 'ignored',
			),
			span_attributes: array( 'data-text' => true )
		);
		$printed = (string) ob_get_clean();
		self::assertSame(
			'<p id="linked-err" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid extra-class" data-ran-booster-field-error="credential" data-extra="yes">' . NoticeIcon::validity_error_markup() . '<span data-text><a href="https://example.test">Fix</a></span></p>',
			$printed
		);
	}
}
