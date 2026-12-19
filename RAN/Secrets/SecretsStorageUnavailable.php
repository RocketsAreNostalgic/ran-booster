<?php
/**
 * Typed availability exception for local encrypted secrets storage failures.
 *
 * @package RAN\Booster
 */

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
	public const REASON_LOCK_MISSING          = 'storage_lock_missing';
	public const REASON_AUTHENTICATION_FAILED = 'storage_authentication_failed';
	public const REASON_DOCUMENT_INVALID      = 'storage_document_invalid';
	public const REASON_KEY_UNAVAILABLE       = 'storage_key_unavailable';
	public const REASON_FILE_UNUSABLE         = 'storage_file_unusable';
	public const REASON_LOCK_UNUSABLE         = 'storage_lock_unusable';
	public const REASON_PATH_NOT_CONFIGURED   = 'storage_path_not_configured';

	public const string CAUSE_FLOCK_FAILED            = 'flock_failed';
	public const string CAUSE_POSIX_OPEN_BASEDIR      = 'posix_open_basedir';
	public const string CAUSE_POSIX_READ_ONLY         = 'posix_read_only';
	public const string CAUSE_POSIX_DISK_FULL         = 'posix_disk_full';
	public const string CAUSE_POSIX_PERMISSION_DENIED = 'posix_permission_denied';
	public const string CAUSE_POSIX_IO_ERROR          = 'posix_io_error';

	/** @var list<string> */
	private const array ALLOWED_CAUSE_CODES = array(
		self::CAUSE_FLOCK_FAILED,
		self::CAUSE_POSIX_OPEN_BASEDIR,
		self::CAUSE_POSIX_READ_ONLY,
		self::CAUSE_POSIX_DISK_FULL,
		self::CAUSE_POSIX_PERMISSION_DENIED,
		self::CAUSE_POSIX_IO_ERROR,
	);

	private readonly ?string $cause_code;

	public function __construct(
		string $message,
		private readonly string $reason = self::REASON_GENERIC,
		?string $cause_code = null
	) {
		$this->cause_code = is_string( $cause_code ) && in_array( $cause_code, self::ALLOWED_CAUSE_CODES, true )
			? $cause_code
			: null;
		parent::__construct( $message );
	}

	public function get_diagnostic_id(): string {
		return self::DIAGNOSTIC_ID;
	}

	public function reason(): string {
		return $this->reason;
	}

	/** Return a closed POSIX/flock cause token captured at the filesystem boundary, or null. */
	public function cause_code(): ?string {
		return $this->cause_code;
	}

	/**
	 * Map a native PHP filesystem warning message (e.g. error_get_last()) to a closed cause code.
	 *
	 * Never retains paths or raw OS text; returns null when no POSIX/flock cause is recognized.
	 */
	public static function classify_native_error( ?string $error_message ): ?string {
		$signal = is_string( $error_message ) ? trim( $error_message ) : '';
		if ( '' === $signal ) {
			return null;
		}

		return match ( true ) {
			1 === preg_match( '/\bflock\b|no locks available|\benolck\b/i', $signal ) => self::CAUSE_FLOCK_FAILED,
			1 === preg_match( '/open_basedir/i', $signal ) => self::CAUSE_POSIX_OPEN_BASEDIR,
			1 === preg_match( '/\berofs\b|read-only file\s?system/i', $signal ) => self::CAUSE_POSIX_READ_ONLY,
			1 === preg_match( '/\benospc\b|\bedquot\b|no space left on device|disk quota exceeded/i', $signal ) => self::CAUSE_POSIX_DISK_FULL,
			1 === preg_match( '/\beacces\b|\beperm\b|permission denied|operation not permitted/i', $signal ) => self::CAUSE_POSIX_PERMISSION_DENIED,
			1 === preg_match( '/\b(?:eio|estale|ebusy|emfile|enfile|eopnotsupp|enotsup)\b|input\/output error|stale file handle|too many open files|operation not supported/i', $signal ) => self::CAUSE_POSIX_IO_ERROR,
			default => null,
		};
	}
}
