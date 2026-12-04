<?php

declare(strict_types=1);

namespace RAN\Deployment;

use InvalidArgumentException;
use RAN\Logging\BoosterLogger;

/** A configured ref cannot enter the secret-free execution record. */
final class CredentialShapedRef extends InvalidArgumentException {

	/** Credentials embedded in a URL, or a credential word followed by a value. */
	public const SECRET_SHAPE = '/(?:https?:\/\/|[A-Za-z][A-Za-z0-9+.-]*:\/\/)[^\s]*@|\b(?:authorization|bearer|token|secret|password|signature)\b\s*[:=]/i';

	/** A vendor prefix followed by 16 letters and digits (Slack's by digits), a bearer value, or Bitbucket's token user. */
	private const TOKEN_SHAPE = '/(?<![A-Za-z0-9])(?:' . BoosterLogger::TOKEN_PREFIXES . '|AT(?:BB|CTT3|ATT3)|eyJ)[A-Za-z0-9]{16}|(?<![A-Za-z0-9])xox[abprs]-[0-9]{6}|(?i:bearer)\s+[A-Za-z0-9._~+\/=-]{8}|(?i:x-token-auth)/';

	public function __construct() {
		parent::__construct( 'The configured ref resembles a credential.' );
	}

	/** The one Core screen for stored deployment and Activity text: true when the text resembles a credential. */
	public static function matches( string $text ): bool {
		// An engine failure (false) counts as a match: it is never evidence of safety.
		if ( 0 !== preg_match( self::SECRET_SHAPE, $text ) || 0 !== preg_match( self::TOKEN_SHAPE, $text ) || false === preg_match_all( '/[A-Za-z0-9_-]{32,}/', (string) preg_replace( '/%[0-9A-Fa-f]{2}/', '%', $text ), $runs ) ) {
			return true;
		}
		// A bare or base64url token: 32+ letters and digits mixing both cases whose case and digit chunks average under three
		// characters. CamelCase words, dates, percent escapes and lowercase hex (commit ids, UUIDs, credential ids) do not.
		foreach ( $runs[0] as $run ) {
			$length = strlen( $run ) - substr_count( $run, '_' ) - substr_count( $run, '-' );
			$chunks = preg_match_all( '/[A-Z]?[a-z]+|[A-Z]+(?![a-z])|[0-9]+/', $run );
			if ( $length >= 32 && 1 === preg_match( '/[A-Z]/', $run ) && 1 === preg_match( '/[a-z]/', $run ) && ( false === $chunks || $length < 3 * $chunks ) ) {
				return true;
			}
		}
		return false;
	}

	/** Reject a Git reference that resembles a credential. */
	public static function assert_safe( string $ref ): void {
		if ( self::matches( $ref ) ) {
			throw new self();
		}
	}
}
