<?php
/**
 * Shared display-safety validation helpers for provider-owned admin metadata.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Admin;

use InvalidArgumentException;
use RAN\Extension\ExtensionMetadata;

/**
 * Shared safety floor for provider-owned admin metadata.
 *
 * @internal
 */
final class MetadataRules {

	public const LABEL_LENGTH      = 160;
	public const DETAIL_LENGTH     = 500;
	public const SUMMARY_LENGTH    = 2000;
	public const URL_LENGTH        = 2048;
	public const IDENTIFIER_LENGTH = 64;

	public static function identifier( string $value ): string {
		if ( strlen( $value ) > self::IDENTIFIER_LENGTH || self::contains_control_characters( $value ) ) {
			throw new InvalidArgumentException( 'Provider admin identifiers must be bounded lowercase identifiers.' );
		}

		$value = trim( $value );
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $value ) ) {
			throw new InvalidArgumentException( 'Provider admin identifiers must be bounded lowercase identifiers.' );
		}

		return $value;
	}

	public static function required_text( string $value, int $maximum_length ): string {
		if ( strlen( $value ) > $maximum_length || self::contains_control_characters( $value ) ) {
			throw new InvalidArgumentException( 'Provider admin text must be bounded, non-empty single-line text.' );
		}

		$value = trim( $value );
		if ( '' === $value ) {
			throw new InvalidArgumentException( 'Provider admin text must be bounded, non-empty single-line text.' );
		}

		return $value;
	}

	public static function optional_text( string $value, int $maximum_length ): string {
		if ( strlen( $value ) > $maximum_length || self::contains_control_characters( $value ) ) {
			throw new InvalidArgumentException( 'Provider admin text must be bounded single-line text.' );
		}

		return trim( $value );
	}

	/**
	 * Validates and canonicalizes a bounded public HTTPS documentation URL without credentials.
	 *
	 * @throws InvalidArgumentException When the raw URL fails ExtensionMetadata's public HTTPS URL contract.
	 */
	public static function https_url( string $url ): string {
		try {
			$normalized = ( new ExtensionMetadata( homepage_url: $url ) )->homepage_url;
		} catch ( InvalidArgumentException ) {
			throw new InvalidArgumentException( 'Provider documentation URLs must be bounded public HTTPS URLs without credentials.' );
		}

		return $normalized ?? throw new InvalidArgumentException( 'Provider documentation URLs must be bounded public HTTPS URLs without credentials.' );
	}

	public static function contains_control_characters( string $value ): bool {
		return 1 === preg_match( '/[\x00-\x1F\x7F]/', $value );
	}
}
