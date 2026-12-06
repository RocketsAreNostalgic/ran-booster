<?php

declare(strict_types=1);

namespace RAN\Secrets;

use RuntimeException;

/**
 * Safe, typed boundary for local encrypted-store availability failures.
 */
final class SecretsStorageUnavailable extends RuntimeException {

	public const DIAGNOSTIC_ID                = 'local_secret_store_unavailable';
	public const REASON_GENERIC               = 'storage_unavailable';
	public const REASON_KEY_MISSING           = 'storage_key_missing';
	public const REASON_FILE_MISSING          = 'storage_file_missing';
	public const REASON_ORPHAN_LOCK           = 'storage_orphan_lock';
	public const REASON_LOCK_MISSING          = 'storage_lock_missing';
	public const REASON_AUTHENTICATION_FAILED = 'storage_authentication_failed';
	public const REASON_DOCUMENT_INVALID      = 'storage_document_invalid';
	public const REASON_KEY_UNAVAILABLE       = 'storage_key_unavailable';
	public const REASON_FILE_UNUSABLE         = 'storage_file_unusable';
	public const REASON_LOCK_UNUSABLE         = 'storage_lock_unusable';
	public const REASON_PATH_NOT_CONFIGURED   = 'storage_path_not_configured';

	public function __construct(
		string $message,
		private readonly string $reason = self::REASON_GENERIC
	) {
		parent::__construct( $message );
	}

	public function get_diagnostic_id(): string {
		return self::DIAGNOSTIC_ID;
	}

	public function reason(): string {
		return $this->reason;
	}
}
