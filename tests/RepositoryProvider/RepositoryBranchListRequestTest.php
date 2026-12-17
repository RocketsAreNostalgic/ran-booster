<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Provider\ProviderCapability;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBranchListResult;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryReference;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

final class RepositoryBranchListRequestTest extends TestCase {

	public function test_branch_lister_is_one_exact_optional_capability(): void {
		self::assertTrue( ( new ReflectionClass( RepositoryBranchLister::class ) )->isSubclassOf( ProviderCapability::class ) );
		self::assertSame( array( 'list_branches' ), get_class_methods( RepositoryBranchLister::class ) );

		$method     = new ReflectionMethod( RepositoryBranchLister::class, 'list_branches' );
		$parameters = $method->getParameters();
		self::assertCount( 1, $parameters );
		self::assertSame( 'request', $parameters[0]->name );
		self::assertSame( RepositoryBranchListRequest::class, (string) $parameters[0]->getType() );
		self::assertSame( RepositoryBranchListResult::class, (string) $method->getReturnType() );
	}

	public function test_request_mirrors_browse_budget_constants_and_response_limit(): void {
		self::assertSame( RepositoryBrowseRequest::MAX_REMOTE_CALLS, RepositoryBranchListRequest::MAX_REMOTE_CALLS );
		self::assertSame( RepositoryBrowseRequest::DEADLINE_SECONDS, RepositoryBranchListRequest::DEADLINE_SECONDS );
		self::assertSame( RepositoryBrowseRequest::PER_RESPONSE_BYTES, RepositoryBranchListRequest::PER_RESPONSE_BYTES );
		self::assertSame( RepositoryBrowseRequest::AGGREGATE_BYTES, RepositoryBranchListRequest::AGGREGATE_BYTES );
		self::assertSame( RepositoryBrowseRequest::MAX_RESULTS, RepositoryBranchListRequest::MAX_RESULTS );

		$repository = new RepositoryReference( 'owner/repository', '42', false, null );
		$request    = new RepositoryBranchListRequest( $repository );

		self::assertSame( $repository, $request->repository );
		self::assertTrue( $request->has_capacity() );
		self::assertSame( RepositoryBranchListRequest::PER_RESPONSE_BYTES + 1, $request->get_response_size_limit() );
		self::assertSame( RepositoryBranchListRequest::PER_RESPONSE_BYTES, $request->get_maximum_response_bytes() );
	}

	/** @return iterable<string, array{?string}> */
	public static function missing_repository_identities(): iterable {
		yield 'null identity' => array( null );
		yield 'whitespace identity' => array( '   ' );
	}

	#[DataProvider( 'missing_repository_identities' )]
	public function test_request_requires_a_stable_provider_repository_identity( ?string $repository_id ): void {
		$this->expectException( InvalidArgumentException::class );
		new RepositoryBranchListRequest(
			new RepositoryReference( 'owner/repository', $repository_id, false, null )
		);
	}

	public function test_one_request_cannot_claim_more_than_five_remote_calls(): void {
		$request = new RepositoryBranchListRequest(
			new RepositoryReference( 'owner/repository', '42', true, 'profile' )
		);

		for ( $call = 0; $call < RepositoryBranchListRequest::MAX_REMOTE_CALLS; ++$call ) {
			$timeout = $request->claim_remote_call();
			self::assertGreaterThan( 0.0, $timeout );
			self::assertLessThanOrEqual( 3.0, $timeout );
		}

		self::assertFalse( $request->has_capacity() );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 503 );
		$request->claim_remote_call();
	}

	public function test_per_response_byte_limit_is_enforced(): void {
		$request = new RepositoryBranchListRequest(
			new RepositoryReference( 'owner/repository', '42', false, null )
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 413 );
		$request->accept_response_body( str_repeat( 'x', RepositoryBranchListRequest::PER_RESPONSE_BYTES + 1 ) );
	}

	public function test_aggregate_response_limit_allows_four_maximum_responses_and_rejects_more(): void {
		$request = new RepositoryBranchListRequest(
			new RepositoryReference( 'owner/repository', '42', false, null )
		);
		for ( $response = 0; $response < 4; ++$response ) {
			$request->accept_response_body( str_repeat( 'x', RepositoryBranchListRequest::PER_RESPONSE_BYTES ) );
		}

		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 413 );
		$request->accept_response_body( 'x' );
	}

	public function test_expired_deadline_rejects_a_request_before_network_work(): void {
		$request = new RepositoryBranchListRequest(
			new RepositoryReference( 'owner/repository', '42', false, null )
		);
		$started = new ReflectionProperty( $request, 'started_at' );
		$started->setValue( $request, hrtime( true ) - 9_000_000_000 );

		self::assertFalse( $request->has_capacity() );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 503 );
		$request->claim_remote_call();
	}

	public function test_result_accepts_bounded_unique_valid_branches_default_and_partial_reasons(): void {
		$empty = new RepositoryBranchListResult( array() );
		self::assertSame( array(), $empty->branches );
		self::assertNull( $empty->default_branch );
		self::assertNull( $empty->partial_reason );
		self::assertFalse( $empty->is_partial() );
		self::assertFalse( $empty->is_default( 'main' ) );

		$branches = array( 'main', 'Main', 'release/1.0', '123', '0123' );
		$result   = new RepositoryBranchListResult( $branches, 'main', RepositoryBranchListResult::LIMIT );
		self::assertSame( $branches, $result->branches );
		self::assertSame( 'main', $result->default_branch );
		self::assertSame( RepositoryBranchListResult::LIMIT, $result->partial_reason );
		self::assertTrue( $result->is_partial() );
		self::assertTrue( $result->is_default( 'main' ) );
		self::assertFalse( $result->is_default( 'Main' ) );
		self::assertFalse( $result->is_default( 'release/1.0' ) );

		foreach ( array(
			RepositoryBranchListResult::LIMIT,
			RepositoryBranchListResult::RATE_LIMIT,
			RepositoryBranchListResult::AUTHORIZATION,
			RepositoryBranchListResult::PROVIDER,
		) as $reason ) {
			$partial = new RepositoryBranchListResult( array( 'main' ), 'main', $reason );
			self::assertTrue( $partial->is_partial() );
			self::assertSame( $reason, $partial->partial_reason );
		}

		$max_branches = array();
		for ( $index = 0; $index < RepositoryBranchListRequest::MAX_RESULTS; ++$index ) {
			$max_branches[] = 'branch-' . $index;
		}
		$full = new RepositoryBranchListResult( $max_branches, 'branch-0' );
		self::assertCount( RepositoryBranchListRequest::MAX_RESULTS, $full->branches );
		self::assertFalse( $full->is_partial() );
	}

	public function test_result_rejects_non_list_arrays(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 502 );
		( new ReflectionClass( RepositoryBranchListResult::class ) )->newInstance( array( 1 => 'main' ) );
	}

	public function test_result_rejects_more_than_max_results(): void {
		$branches = array();
		for ( $index = 0; $index <= RepositoryBranchListRequest::MAX_RESULTS; ++$index ) {
			$branches[] = 'branch-' . $index;
		}

		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 502 );
		new RepositoryBranchListResult( $branches );
	}

	public function test_result_rejects_non_string_branch_entries(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 502 );
		( new ReflectionClass( RepositoryBranchListResult::class ) )->newInstance( array( 123 ) );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_branch_names(): iterable {
		yield 'empty' => array( '' );
		yield 'leading space' => array( ' main' );
		yield 'double dot' => array( 'feature..bad' );
		yield 'lock suffix' => array( 'feature.lock' );
		yield 'control character' => array( "main\n" );
		yield 'leading slash' => array( '/main' );
		yield 'overlong' => array( str_repeat( 'a', 256 ) );
	}

	#[DataProvider( 'invalid_branch_names' )]
	public function test_result_rejects_invalid_branch_syntax( string $branch ): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 502 );
		new RepositoryBranchListResult( array( $branch ) );
	}

	public function test_result_rejects_duplicate_branch_names(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 502 );
		new RepositoryBranchListResult( array( 'main', 'develop', 'main' ) );
	}

	#[DataProvider( 'invalid_branch_names' )]
	public function test_result_rejects_invalid_default_branch( string $default_branch ): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 502 );
		new RepositoryBranchListResult( array( 'main' ), $default_branch );
	}

	public function test_result_rejects_unknown_partial_reason(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionCode( 502 );
		new RepositoryBranchListResult( array( 'main' ), 'main', 'unknown_reason' );
	}
}
