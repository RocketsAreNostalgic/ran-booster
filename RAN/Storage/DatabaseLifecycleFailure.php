<?php
/**
 * Display-safe exception raised when Booster's owned database schema cannot be prepared.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Storage;

use RuntimeException;

/**
 * A display-safe failure to prepare Booster's owned database schema.
 */
final class DatabaseLifecycleFailure extends RuntimeException {

	public const SUMMARY     = 'Booster database storage needs attention.';
	public const REQUIREMENT = self::SUMMARY . ' Review Troubleshooting before trying again.';

	public function __construct( private string $failure_reason ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		parent::__construct( self::translated_requirement() );
	}

	/** Translated operator-facing summary for persistent notices (defers translation until `init` has run). */
	public static function translated_summary(): string {
		if ( ! self::can_translate() ) {
			return self::SUMMARY;
		}

		return __( 'Booster database storage needs attention.', 'ran-booster' );
	}

	/** Translated operator-facing requirement message with Troubleshooting pointer (defers translation until `init` has run). */
	public static function translated_requirement(): string {
		if ( ! self::can_translate() ) {
			return self::REQUIREMENT;
		}

		return __( 'Booster database storage needs attention. Review Troubleshooting before trying again.', 'ran-booster' );
	}

	private static function can_translate(): bool {
		return function_exists( '__' ) && ( ! function_exists( 'did_action' ) || did_action( 'init' ) > 0 );
	}

	public function reason(): string {
		return $this->failure_reason;
	}
}
