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

	/** Translated operator-facing summary for persistent notices. */
	public static function translated_summary(): string {
		return function_exists( '__' )
			? __( 'Booster database storage needs attention.', 'ran-booster' )
			: self::SUMMARY;
	}

	/** Translated operator-facing requirement message with Troubleshooting pointer. */
	public static function translated_requirement(): string {
		return function_exists( '__' )
			? __( 'Booster database storage needs attention. Review Troubleshooting before trying again.', 'ran-booster' )
			: self::REQUIREMENT;
	}

	public function reason(): string {
		return $this->failure_reason;
	}
}
