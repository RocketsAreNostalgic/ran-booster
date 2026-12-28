<?php
/**
 * Shared PHPUnit assertion helper for proving a callable emits zero PHP runtime warnings.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use PHPUnit\Framework\Assert;

/** Asserts a callable executes without emitting PHP runtime warnings and returns its result. */
trait AssertsNoPhpWarnings {

	/**
	 * Run a callable under a scoped error handler, assert zero PHP warnings fired, and return its result.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	protected static function assert_no_php_warnings( callable $callback, string $failure_message = '' ): mixed {
		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped warning capture proves the callback emits zero PHP runtime warnings even without --fail-on-warning.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = $severity . ':' . $message;
				return true;
			}
		);
		try {
			$result = $callback();
		} finally {
			restore_error_handler();
		}

		Assert::assertSame( array(), $warnings, $failure_message );

		return $result;
	}
}
