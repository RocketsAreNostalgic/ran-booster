<?php

declare(strict_types=1);

namespace RAN\Admin;

use RuntimeException;

/**
 * A validation message that is safe to return to a WordPress administrator.
 */
final class CredentialRequestException extends RuntimeException {
	public function __construct(
		string $message = '',
		int $code = 0,
		?\Throwable $previous = null,
		public readonly ?string $field = null
	) {
		parent::__construct( $message, $code, $previous );
	}
}
