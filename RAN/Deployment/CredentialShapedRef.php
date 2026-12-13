<?php
/**
 * Secret-shape screen preventing credential-like strings from entering stored deployment or Activity records.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use InvalidArgumentException;

/** A configured ref cannot enter the secret-free execution record. */
final class CredentialShapedRef extends InvalidArgumentException {

	/** Credentials embedded in a URL, schemeless userinfo, or a credential word followed by a value. */
	public const SECRET_SHAPE = '/(?:https?:\/\/|[A-Za-z][A-Za-z0-9+.-]*:\/\/)[^\s]*@|[^\s:@\/]+:[^\s@\/]+@[^\s@\/]+|\b(?:authorization|bearer|token|secret|password|signature)\b\s*[:=]/i';

	/**
	 * A structured vendor prefix followed by 16 letters or digits; an ambiguous one (`npm_`, `sk-`, `gh?-`) only when what
	 * follows mixes both cases, so `npm_publishbuild20261204` is a word; a Google API key; an AWS key id; Slack's prefixes with their digit
	 * groups; a bearer value; or Bitbucket's token user.
	 */
	private const TOKEN_SHAPE = '/(?<![A-Za-z0-9])(?:(?:gh[pousr]_|github_pat_|gl(?:pat|dt|rt|cbt|ptt|soat)-|(?:sk|pk|rk)_(?:live|test)_|shp(?:at|ca|pa|ss)_|dop_v1_|ya29\.|AT(?:BB|CTT3|ATT3)|eyJ)[A-Za-z0-9]{16}|(?:npm_|sk-|gh[pousr]-)(?=[A-Za-z0-9]*[A-Z])(?=[A-Za-z0-9]*[a-z])[A-Za-z0-9]{16}|AIza[A-Za-z0-9_-]{35}|A(?:KI|SI|RO|ID|BI|CC|GP|NP|NV|PK)A[0-9A-Z]{16}|xox[abprs]-[0-9]{6}|xapp-[0-9]+-[A-Za-z0-9]{8})|(?i:bearer)\s+[A-Za-z0-9._~+\/=-]{8}|(?i:x-token-auth)/';

	public function __construct() {
		parent::__construct( 'The configured ref resembles a credential.' );
	}

	/** The one Core screen for stored deployment and Activity text: true when the text resembles a credential. */
	public static function matches( string $text ): bool {
		// Every engine failure (null or false) counts as a match: it is never evidence of safety.
		$plain = preg_replace( '/%[0-9A-Fa-f]{2}/', '%', $text );
		if ( null === $plain || 0 !== preg_match( self::SECRET_SHAPE, $text ) || 0 !== preg_match( self::TOKEN_SHAPE, $text ) || false === preg_match_all( '/[A-Za-z0-9_-]{32,}/', $plain, $runs ) ) {
			return true;
		}
		// A bare or base64url token: 32+ letters and digits mixing both cases whose case and digit chunks average under three
		// characters. CamelCase words, dates, percent escapes and lowercase hex (commit ids, UUIDs, credential ids) do not.
		foreach ( $runs[0] as $run ) {
			$length = strlen( $run ) - substr_count( $run, '_' ) - substr_count( $run, '-' );
			$chunks = preg_match_all( '/[A-Z]?[a-z]+|[A-Z]+(?![a-z])|[0-9]+/', $run );
			$mixed  = preg_match( '/[A-Z].*[a-z]|[a-z].*[A-Z]/', $run );
			if ( false === $chunks || false === $mixed || ( $length >= 32 && 1 === $mixed && $length < 3 * $chunks ) ) {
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
