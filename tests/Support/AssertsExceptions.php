<?php

declare(strict_types=1);

namespace RAN\Tests\Support;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use Throwable;

/** Asserts a callable throws an expected exception and returns it for follow-up assertions. */
trait AssertsExceptions {

	/**
	 * Assert that a callable throws the expected exception and return it for follow-up assertions.
	 *
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 * @return T
	 */
	private static function assert_throws( string $expected_class, callable $callback, string $failure_message = '', ?string $expected_message = null ): Throwable {
		$caught = null;
		try {
			$callback();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		Assert::assertInstanceOf( $expected_class, $caught, $failure_message );
		if ( null !== $expected_message ) {
			Assert::assertSame( $expected_message, $caught->getMessage(), $failure_message );
		}

		return $caught;
	}

	/**
	 * Assert that a callable throws the exact expected exception class (not a subclass) and return it.
	 *
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 * @return T
	 */
	private static function assert_throws_exact( string $expected_class, callable $callback, string $failure_message = '', ?string $expected_message = null ): Throwable {
		$caught = self::assert_throws( $expected_class, $callback, $failure_message );
		Assert::assertSame( $expected_class, $caught::class, $failure_message );
		if ( null !== $expected_message ) {
			Assert::assertSame( $expected_message, $caught->getMessage(), $failure_message );
		}

		return $caught;
	}
}
