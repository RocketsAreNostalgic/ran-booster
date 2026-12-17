<?php
/**
 * Composable bounded repository-browse pagination loop with deduplication and partial-reason mapping.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Support;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RuntimeException;
use Throwable;

/**
 * Runs bounded browse pagination around one host page-fetch closure while enforcing capacity, filtering, dedup, and sort invariants.
 */
final readonly class PaginatedBrowser {

	/** @var (Closure(): bool)|null */
	private ?Closure $operation_allowed;

	/** @param (callable(): bool)|null $operation_allowed Optional fresh host authorization check run before and after each page fetch. */
	public function __construct( ?callable $operation_allowed = null ) {
		$this->operation_allowed = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
	}

	/**
	 * Fetch, filter, deduplicate, and sort repository descriptors within the browse request budget.
	 *
	 * @param callable(int, ?string, RepositoryBrowseRequest): array{
	 *     items: list<RepositoryDescriptor|null>,
	 *     has_more?: bool,
	 *     next_cursor?: ?string,
	 *     had_invalid_items?: bool
	 * } $fetch_page Fetches one page given 1-based page number, previous cursor (null on page 1), and the browse request.
	 * @param bool $public_only When true, private descriptors are excluded and credentialed public-browse auth/rate-limit errors rethrow.
	 * @throws RuntimeException When the first page fails, the operation guard refuses, or credentialed public browsing encounters an auth/rate-limit failure.
	 */
	public function browse( RepositoryBrowseRequest $request, callable $fetch_page, bool $public_only = false ): RepositoryBrowseResult {
		$repositories      = array();
		$seen              = array();
		$had_invalid_items = false;
		$cursor            = null;

		for ( $page = 1; ; ++$page ) {
			$this->assert_operation_allowed();
			if ( ! $request->has_capacity() ) {
				if ( array() === $repositories ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed closed ProviderFailure carrier; never rendered directly.
					throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) );
				}
				return $this->sorted_result( $repositories, RepositoryBrowseResult::LIMIT );
			}

			try {
				$page_data = $fetch_page( $page, $cursor, $request );
			} catch ( OperationRefused $refused ) {
				throw $refused;
			} catch ( RuntimeException | InvalidArgumentException $exception ) {
				$this->assert_operation_allowed();
				$reason = self::partial_reason( $exception );
				if ( array() === $repositories || ( $public_only && null !== $request->get_credential_id() && in_array( $reason, array( RepositoryBrowseResult::AUTHORIZATION, RepositoryBrowseResult::RATE_LIMIT ), true ) ) ) {
					throw $exception;
				}
				return $this->sorted_result( $repositories, $reason );
			}

			$this->assert_operation_allowed();
			$had_invalid_items = $had_invalid_items || true === ( $page_data['had_invalid_items'] ?? false );
			$next_cursor       = is_string( $page_data['next_cursor'] ?? null ) && '' !== $page_data['next_cursor'] ? $page_data['next_cursor'] : null;
			$has_more          = array_key_exists( 'has_more', $page_data ) ? (bool) $page_data['has_more'] : null !== $next_cursor;

			foreach ( $page_data['items'] as $descriptor ) {
				if ( ! $descriptor instanceof RepositoryDescriptor ) {
					$had_invalid_items = true;
					continue;
				}
				if ( $public_only && $descriptor->private ) {
					continue;
				}
				if ( $public_only && null !== $descriptor->credential_id ) {
					$descriptor = new RepositoryDescriptor(
						$descriptor->provider,
						$descriptor->locator,
						$descriptor->package_slug,
						$descriptor->provider_repository_id,
						false,
						$descriptor->default_branch,
						null
					);
				}
				$key = strtolower( $descriptor->locator );
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				if ( RepositoryBrowseRequest::MAX_RESULTS <= count( $repositories ) ) {
					return $this->sorted_result( $repositories, RepositoryBrowseResult::LIMIT );
				}
				$seen[ $key ]   = true;
				$repositories[] = $descriptor;
			}

			if ( ! $has_more ) {
				return $this->sorted_result( $repositories, $had_invalid_items ? RepositoryBrowseResult::PROVIDER : null );
			}
			if ( RepositoryBrowseRequest::MAX_RESULTS <= count( $repositories ) ) {
				return $this->sorted_result( $repositories, RepositoryBrowseResult::LIMIT );
			}

			$cursor = $next_cursor;
		}
	}

	/** Map a carried ProviderFailure or legacy HTTP status exception code to a closed RepositoryBrowseResult partial reason. */
	public static function partial_reason( Throwable $exception ): string {
		$failure = ProviderFailure::carried( $exception );
		if ( null !== $failure ) {
			return match ( $failure->reason ) {
				'rate_limited', 'rate_limited_secondary' => RepositoryBrowseResult::RATE_LIMIT,
				'credential_rejected', 'credential_expired', 'permission_denied' => RepositoryBrowseResult::AUTHORIZATION,
				'response_too_large' => RepositoryBrowseResult::LIMIT,
				default => RepositoryBrowseResult::PROVIDER,
			};
		}

		return match ( (int) $exception->getCode() ) {
			401, 403 => RepositoryBrowseResult::AUTHORIZATION,
			429 => RepositoryBrowseResult::RATE_LIMIT,
			206, 413, 503 => RepositoryBrowseResult::LIMIT,
			default => RepositoryBrowseResult::PROVIDER,
		};
	}

	/** @param list<RepositoryDescriptor> $repositories */
	private function sorted_result( array $repositories, ?string $partial_reason ): RepositoryBrowseResult {
		usort(
			$repositories,
			static function ( RepositoryDescriptor $left, RepositoryDescriptor $right ): int {
				$case_insensitive = strcasecmp( $left->locator, $right->locator );

				return 0 !== $case_insensitive ? $case_insensitive : strcmp( $left->locator, $right->locator );
			}
		);

		return new RepositoryBrowseResult( $repositories, $partial_reason );
	}

	private function assert_operation_allowed(): void {
		if ( null === $this->operation_allowed ) {
			return;
		}
		try {
			$allowed = true === ( $this->operation_allowed )();
		} catch ( Throwable ) {
			$allowed = false;
		}
		if ( ! $allowed ) {
			throw new OperationRefused( 'The provider browse operation is unavailable.' );
		}
	}
}
