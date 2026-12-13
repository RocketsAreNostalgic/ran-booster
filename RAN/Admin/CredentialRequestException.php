<?php
/**
 * Safe validation exception carrying administrator-facing copy for credential and webhook forms.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Secrets\SecretsStorageProvisioner;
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

	public static function storage_setup_failed( string $code, ?\Throwable $cause = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
		throw new self( SecretsStorageProvisioner::auto_provision_failure_message( $code ), 0, $cause );
	}
}
