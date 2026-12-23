<?php
/**
 * Namespace-scoped HTTP response shims for NonceField HTMX error tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

use RAN\Tests\Support\HtmxResponseCapture;

if ( ! function_exists( __NAMESPACE__ . '\\status_header' ) ) {
	function status_header( int $code ): void {
		$capture = HtmxResponseCapture::active();
		if ( null !== $capture ) {
			$capture->record_status( $code );
			return;
		}
		if ( function_exists( '\\status_header' ) ) {
			\status_header( $code );
		}
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\header' ) ) {
	function header( string $header, bool $replace = true, int $response_code = 0 ): void {
		$capture = HtmxResponseCapture::active();
		if ( null !== $capture ) {
			$capture->record_header( $header );
			return;
		}
		\header( $header, $replace, $response_code );
	}
}
