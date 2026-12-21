<?php
/**
 * Display-safe exception for WordPress databases outside Booster's supported envelope.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Storage;

use RuntimeException;

/**
 * A display-safe failure for the supported database envelope.
 */
final class DatabaseCompatibilityFailure extends RuntimeException {

	public const REQUIREMENT = 'Booster requires MySQL 8.0 or newer or MariaDB 10.11 or newer with InnoDB. SQLite, PostgreSQL, and unverified database translation drop-ins are not supported.';

	public function __construct( private readonly string $reason ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		parent::__construct( self::translated_requirement() );
	}

	/** Translated operator-facing database requirement message (defers translation until `init` has run). */
	public static function translated_requirement(): string {
		if ( ! self::can_translate() ) {
			return self::REQUIREMENT;
		}

		return __( 'Booster requires MySQL 8.0 or newer or MariaDB 10.11 or newer with InnoDB. SQLite, PostgreSQL, and unverified database translation drop-ins are not supported.', 'ran-booster' );
	}

	private static function can_translate(): bool {
		return function_exists( '__' ) && ( ! function_exists( 'did_action' ) || did_action( 'init' ) > 0 );
	}

	public function reason(): string {
		return $this->reason;
	}
}
