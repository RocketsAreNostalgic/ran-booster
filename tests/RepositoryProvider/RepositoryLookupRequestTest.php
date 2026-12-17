<?php
/**
 * Unit tests for RepositoryLookupRequest optional timeout bounds and compatibility.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\RepositoryLookupRequest;

#[CoversClass( RepositoryLookupRequest::class )]
final class RepositoryLookupRequestTest extends TestCase {

	public function test_omitted_timeout_preserves_provider_api_16_defaults(): void {
		$request = new RepositoryLookupRequest( 'owner/repo' );

		self::assertSame( 'owner/repo', $request->locator );
		self::assertNull( $request->credential_id );
		self::assertFalse( $request->public_only );
		self::assertNull( $request->timeout );
	}

	public function test_three_argument_construction_leaves_timeout_null(): void {
		$request = new RepositoryLookupRequest( 'owner/repo', ' cred-1 ', true );

		self::assertSame( 'cred-1', $request->credential_id );
		self::assertTrue( $request->public_only );
		self::assertNull( $request->timeout );
	}

	#[DataProvider( 'valid_timeouts' )]
	public function test_accepts_bounded_positive_timeouts( float $timeout ): void {
		$request = new RepositoryLookupRequest( 'owner/repo', null, false, $timeout );

		self::assertSame( $timeout, $request->timeout );
	}

	/** @return array<string, array{float}> */
	public static function valid_timeouts(): array {
		return array(
			'small positive' => array( 0.001 ),
			'diagnostic'     => array( 3.5 ),
			'default lookup' => array( 15.0 ),
			'at ceiling'     => array( RepositoryLookupRequest::MAX_TIMEOUT_SECONDS ),
		);
	}

	#[DataProvider( 'invalid_timeouts' )]
	public function test_rejects_invalid_timeouts( float $timeout ): void {
		$this->expectException( InvalidArgumentException::class );

		new RepositoryLookupRequest( 'owner/repo', null, false, $timeout );
	}

	/** @return array<string, array{float}> */
	public static function invalid_timeouts(): array {
		return array(
			'zero'          => array( 0.0 ),
			'negative'      => array( -0.5 ),
			'above ceiling' => array( RepositoryLookupRequest::MAX_TIMEOUT_SECONDS + 0.001 ),
			'positive inf'  => array( INF ),
			'negative inf'  => array( -INF ),
			'not a number'  => array( NAN ),
		);
	}

	public function test_rejects_blank_credential_id(): void {
		$this->expectException( InvalidArgumentException::class );

		new RepositoryLookupRequest( 'owner/repo', '   ', false, 5.0 );
	}
}
