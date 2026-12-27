<?php
/**
 * Shared PHPUnit assertion helpers for checking multiple substrings in rendered markup.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use PHPUnit\Framework\Assert;

/** Asserts rendered markup contains or omits every expected substring. */
trait AssertsMarkupStrings {

	/**
	 * Assert that rendered markup contains every expected substring.
	 *
	 * @param list<string> $needles
	 */
	protected static function assert_contains_all( string $markup, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			Assert::assertStringContainsString( $needle, $markup, $message );
		}
	}

	/**
	 * Assert that rendered markup omits every forbidden substring.
	 *
	 * @param list<string> $needles
	 */
	protected static function assert_omits_all( string $markup, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			Assert::assertStringNotContainsString( $needle, $markup, $message );
		}
	}
}
