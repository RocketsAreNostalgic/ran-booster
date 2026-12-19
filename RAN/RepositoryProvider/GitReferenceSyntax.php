<?php

declare(strict_types=1);

namespace RAN\RepositoryProvider;

/**
 * Shared Provider API validation for repository-owned named Git references.
 */
final class GitReferenceSyntax {

	/**
	 * Validates a named Git reference against ref-format syntax, a 255-byte cap,
	 * valid UTF-8, and forbidden ASCII or Unicode control, format, and separator characters.
	 */
	public static function is_valid_named_reference( string $reference ): bool {
		if ( '' === $reference
			|| trim( $reference ) !== $reference
			|| strlen( $reference ) > 255
			|| '@' === $reference
			|| str_starts_with( $reference, '-' )
			|| str_starts_with( $reference, '/' )
			|| str_ends_with( $reference, '/' )
			|| str_ends_with( $reference, '.' )
			|| str_contains( $reference, '..' )
			|| str_contains( $reference, '@{' )
			|| str_contains( $reference, '//' )
			|| 1 !== preg_match( '//u', $reference )
			|| 0 !== preg_match( '/[\x00-\x20\x7F~^:?*\[\\\\%]/', $reference )
			|| 0 !== preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $reference )
		) {
			return false;
		}

		foreach ( explode( '/', $reference ) as $segment ) {
			if ( '' === $segment
				|| str_starts_with( $segment, '.' )
				|| str_ends_with( strtolower( $segment ), '.lock' )
			) {
				return false;
			}
		}

		return true;
	}
}
