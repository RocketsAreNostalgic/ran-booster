<?php

declare(strict_types=1);

namespace RAN\Deployment;

use InvalidArgumentException;

/** A configured ref cannot enter the secret-free execution record. */
final class CredentialShapedRef extends InvalidArgumentException {

	public function __construct() {
		parent::__construct( 'The configured ref resembles a credential.' );
	}

	/** Reject a Git reference that resembles a URL credential or auth header/parameter. */
	public static function assert_safe( string $ref ): void {
		if ( 1 === preg_match( '/(?:https?:\/\/|[A-Za-z][A-Za-z0-9+.-]*:\/\/)[^\s]*@/i', $ref )
			|| 1 === preg_match( '/\b(?:authorization|bearer|token|secret|password|signature)\b\s*[:=]/i', $ref ) ) {
			throw new self();
		}
	}
}
