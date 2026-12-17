<?php
/**
 * Unit tests for PaginatedBrowser bounded pagination, filtering, dedup/sort, and partial-reason mapping.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\Support\OperationRefused;
use RAN\RepositoryProvider\Support\PaginatedBrowser;
use RuntimeException;

#[CoversClass( PaginatedBrowser::class )]
final class PaginatedBrowserTest extends TestCase {

	public function test_paginates_filters_public_only_deduplicates_and_sorts_case_insensitively(): void {
		$browser = new PaginatedBrowser();
		$request = RepositoryBrowseRequest::public_owner( 'acme' );
		$cursors = array();

		$result = $browser->browse(
			$request,
			function ( int $page, ?string $cursor, RepositoryBrowseRequest $req ) use ( &$cursors ): array {
				$req->claim_remote_call();
				$cursors[] = array( $page, $cursor );
				if ( 1 === $page ) {
					return array(
						'items'       => array(
							$this->descriptor( 'acme/Zebra', false ),
							$this->descriptor( 'acme/Secret', true ),
							$this->descriptor( 'acme/alpha', false ),
						),
						'next_cursor' => 'cursor-2',
					);
				}

				return array(
					'items'       => array(
						$this->descriptor( 'ACME/ALPHA', false ),
						$this->descriptor( 'acme/Beta', false ),
					),
					'next_cursor' => null,
				);
			},
			public_only: true
		);

		self::assertSame(
			array(
				array( 1, null ),
				array( 2, 'cursor-2' ),
			),
			$cursors
		);
		self::assertFalse( $result->is_partial() );
		self::assertSame(
			array( 'acme/alpha', 'acme/Beta', 'acme/Zebra' ),
			array_map( static fn ( RepositoryDescriptor $d ): string => $d->locator, $result->repositories )
		);
	}

	public function test_enforces_max_results_limit_and_allows_exact_200_when_complete(): void {
		$browser = new PaginatedBrowser();

		$exact = $browser->browse(
			RepositoryBrowseRequest::accessible( 'cred-1' ),
			function ( int $page, ?string $cursor, RepositoryBrowseRequest $req ): array {
				unset( $page, $cursor );
				$req->claim_remote_call();
				$items = array();
				for ( $i = 1; $i <= 200; ++$i ) {
					$items[] = $this->descriptor( sprintf( 'acme/repo-%03d', $i ), false );
				}
				return array(
					'items'    => $items,
					'has_more' => false,
				);
			}
		);
		self::assertCount( 200, $exact->repositories );
		self::assertFalse( $exact->is_partial() );

		$truncated = $browser->browse(
			RepositoryBrowseRequest::accessible( 'cred-1' ),
			function ( int $page, ?string $cursor, RepositoryBrowseRequest $req ): array {
				unset( $page, $cursor );
				$req->claim_remote_call();
				$items = array();
				for ( $i = 1; $i <= 201; ++$i ) {
					$items[] = $this->descriptor( sprintf( 'acme/repo-%03d', $i ), false );
				}
				return array(
					'items'    => $items,
					'has_more' => false,
				);
			}
		);
		self::assertCount( 200, $truncated->repositories );
		self::assertSame( RepositoryBrowseResult::LIMIT, $truncated->partial_reason );
	}

	public function test_stops_with_limit_partial_reason_when_request_capacity_is_exhausted(): void {
		$browser = new PaginatedBrowser();
		$request = RepositoryBrowseRequest::accessible( 'cred-1' );

		$result = $browser->browse(
			$request,
			function ( int $page, ?string $cursor, RepositoryBrowseRequest $req ): array {
				unset( $cursor );
				$req->claim_remote_call();
				return array(
					'items'    => array( $this->descriptor( 'acme/repo-' . $page, false ) ),
					'has_more' => true,
				);
			}
		);

		self::assertCount( RepositoryBrowseRequest::MAX_REMOTE_CALLS, $result->repositories );
		self::assertSame( RepositoryBrowseResult::LIMIT, $result->partial_reason );
	}

	public function test_maps_later_page_failure_to_partial_reason_and_rethrows_on_first_page(): void {
		$browser = new PaginatedBrowser();

		$partial = $browser->browse(
			RepositoryBrowseRequest::accessible( 'cred-1' ),
			function ( int $page, ?string $cursor, RepositoryBrowseRequest $req ): array {
				unset( $cursor );
				$req->claim_remote_call();
				if ( 1 === $page ) {
					return array(
						'items'    => array( $this->descriptor( 'acme/one', false ) ),
						'has_more' => true,
					);
				}

				throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited_secondary', 403, 60 ) );
			}
		);
		self::assertCount( 1, $partial->repositories );
		self::assertSame( RepositoryBrowseResult::RATE_LIMIT, $partial->partial_reason );

		$this->expectException( ProviderRequestFailed::class );
		$browser->browse(
			RepositoryBrowseRequest::accessible( 'cred-1' ),
			static function (): array {
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			}
		);
	}

	public function test_rethrows_auth_or_rate_limit_errors_during_credentialed_public_browse(): void {
		$browser = new PaginatedBrowser();

		$this->expectException( ProviderRequestFailed::class );
		$browser->browse(
			RepositoryBrowseRequest::public_owner( 'acme', 'lookup-cred' ),
			function ( int $page, ?string $cursor, RepositoryBrowseRequest $req ): array {
				unset( $cursor );
				$req->claim_remote_call();
				if ( 1 === $page ) {
					return array(
						'items'    => array( $this->descriptor( 'acme/one', false ) ),
						'has_more' => true,
					);
				}

				throw new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
			},
			public_only: true
		);
	}

	public function test_marks_provider_partial_reason_when_invalid_items_are_skipped(): void {
		$browser = new PaginatedBrowser();

		$result = $browser->browse(
			RepositoryBrowseRequest::accessible( 'cred-1' ),
			function ( int $page, ?string $cursor, RepositoryBrowseRequest $req ): array {
				unset( $page, $cursor );
				$req->claim_remote_call();
				return array(
					'items'    => array( null, $this->descriptor( 'acme/good', false ) ),
					'has_more' => false,
				);
			}
		);

		self::assertCount( 1, $result->repositories );
		self::assertSame( RepositoryBrowseResult::PROVIDER, $result->partial_reason );
	}

	public function test_partial_reason_maps_carried_failures_and_legacy_codes(): void {
		self::assertSame(
			RepositoryBrowseResult::RATE_LIMIT,
			PaginatedBrowser::partial_reason( new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429 ) ) )
		);
		self::assertSame(
			RepositoryBrowseResult::AUTHORIZATION,
			PaginatedBrowser::partial_reason( new ProviderRequestFailed( new ProviderFailure( 'credential_expired', 401 ) ) )
		);
		self::assertSame(
			RepositoryBrowseResult::LIMIT,
			PaginatedBrowser::partial_reason( new ProviderRequestFailed( new ProviderFailure( 'response_too_large', 413 ) ) )
		);
		self::assertSame(
			RepositoryBrowseResult::AUTHORIZATION,
			PaginatedBrowser::partial_reason( new RuntimeException( 'Denied', 403 ) )
		);
		self::assertSame(
			RepositoryBrowseResult::LIMIT,
			PaginatedBrowser::partial_reason( new RuntimeException( 'Budget', 503 ) )
		);
		self::assertSame(
			RepositoryBrowseResult::PROVIDER,
			PaginatedBrowser::partial_reason( new RuntimeException( 'Upstream', 502 ) )
		);
	}

	public function test_public_only_clears_credential_id_and_rethrows_operation_refused(): void {
		$browser = new PaginatedBrowser();
		$result  = $browser->browse(
			RepositoryBrowseRequest::public_owner( 'acme', 'lookup-cred' ),
			static fn (): array => array(
				'items'    => array(
					new RepositoryDescriptor(
						ProviderCode::parse( 'example' ),
						'acme/public-plugin',
						'public-plugin',
						'id-1',
						false,
						'main',
						'lookup-cred'
					),
				),
				'has_more' => false,
			),
			public_only: true
		);

		self::assertCount( 1, $result->repositories );
		self::assertNull( $result->repositories[0]->credential_id );

		$this->expectException( OperationRefused::class );
		$browser->browse(
			RepositoryBrowseRequest::accessible( 'cred-1' ),
			function ( int $page, ?string $cursor, RepositoryBrowseRequest $req ): array {
				unset( $cursor );
				$req->claim_remote_call();
				if ( 1 === $page ) {
					return array(
						'items'    => array( $this->descriptor( 'acme/one', false ) ),
						'has_more' => true,
					);
				}

				throw new OperationRefused( 'Operation revoked mid-browse.' );
			}
		);
	}

	private function descriptor( string $locator, bool $is_private ): RepositoryDescriptor {
		$slug = explode( '/', $locator )[1];

		return new RepositoryDescriptor(
			ProviderCode::parse( 'example' ),
			$locator,
			$slug,
			'id-' . strtolower( $slug ),
			$is_private,
			'main',
			null
		);
	}
}
