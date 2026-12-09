<?php

declare(strict_types=1);

namespace RAN\Storage;

if ( ! function_exists( __NAMESPACE__ . '\\__' ) ) {
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Mirrors the WordPress translation signature.
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}
