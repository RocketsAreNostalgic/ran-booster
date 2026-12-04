<?php

declare(strict_types=1);

namespace RAN\Deployment;

use InvalidArgumentException;
use RAN\Logging\BoosterLogger;

/** A configured ref cannot enter the secret-free execution record. */
final class CredentialShapedRef extends InvalidArgumentException {

	/** Credentials embedded in a URL, or a credential word followed by a value. */
	public const SECRET_SHAPE = '/(?:https?:\/\/|[A-Za-z][A-Za-z0-9+.-]*:\/\/)[^\s]*@|\b(?:authorization|bearer|token|secret|password|signature)\b\s*[:=]/i';

	/**
	 * A bare token: a vendor prefix followed by 16 token characters including a digit, a bearer value, Bitbucket's token user, or a 32+ character
	 * run mixing upper case, lower case and digits. Lowercase hex (commit ids, credential ids, digests) is left to each field's own rule.
	 */
	private const TOKEN_SHAPE = '/(?<![A-Za-z0-9])(?:(?:' . BoosterLogger::TOKEN_PREFIXES . '|AT(?:BB|CTT3|ATT3)|eyJ)(?=[A-Za-z0-9_-]*[0-9])[A-Za-z0-9_-]{16}|(?=[A-Za-z0-9]*[A-Z])(?=[A-Za-z0-9]*[a-z])(?=[A-Za-z0-9]*[0-9])[A-Za-z0-9]{32}|(?i:bearer)\s+[A-Za-z0-9._~+\/=-]{8}|(?i:x-token-auth))/';

	public function __construct() {
		parent::__construct( 'The configured ref resembles a credential.' );
	}

	/** The one Core screen for stored deployment and Activity text: true when the text resembles a credential. */
	public static function matches( string $text ): bool {
		// An engine failure (false) counts as a match: it is never evidence of safety.
		return 0 !== preg_match( self::SECRET_SHAPE, $text ) || 0 !== preg_match( self::TOKEN_SHAPE, $text );
	}

	/** Reject a Git reference that resembles a credential. */
	public static function assert_safe( string $ref ): void {
		if ( self::matches( $ref ) ) {
			throw new self();
		}
	}
}
