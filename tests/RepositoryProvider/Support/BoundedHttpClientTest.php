<?php
/**
 * Unit tests for BoundedHttpClient origin allowlisting, bounded transport, and ProviderFailure classification.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider\Support;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\Support\BoundedHttpClient;
use RAN\RepositoryProvider\Support\OperationRefused;
use WP_Error;

#[CoversClass( BoundedHttpClient::class )]
final class BoundedHttpClientTest extends TestCase {

	public function test_enforces_origin_allowlist_and_normalizes_https_default_port(): void {
		$client = new BoundedHttpClient( array( 'https://API.Example.Test:443', 'https://git.example.test:8443/' ) );

		self::assertTrue( $client->is_allowed_url( 'https://api.example.test/v1/repos' ) );
		self::assertTrue( $client->is_allowed_url( 'https://API.EXAMPLE.TEST:443/v1/repos?page=1' ) );
		self::assertTrue( $client->is_allowed_url( 'https://git.example.test:8443/api/v1/repos' ) );

		self::assertFalse( $client->is_allowed_url( 'http://api.example.test/v1/repos' ) );
		self::assertFalse( $client->is_allowed_url( 'https://evil.example.test/v1/repos' ) );
		self::assertFalse( $client->is_allowed_url( 'https://api.example.test:8443/v1/repos' ) );
		self::assertFalse( $client->is_allowed_url( 'https://user:pass@api.example.test/v1/repos' ) );
		self::assertFalse( $client->is_allowed_url( 'https://api.example.test/v1/repos#frag' ) );
		self::assertFalse( $client->is_allowed_url( "https://api.example.test/v1/repos\r\n" ) );
		self::assertFalse( $client->is_allowed_url( 'https://git.example.test:8443:443/api/v1/repos' ) );
		self::assertNull( BoundedHttpClient::extract_https_origin( 'https://git.example.test:8443:443/api/v1/repos' ) );
		self::assertNull( BoundedHttpClient::extract_https_origin( 'https://exa"mple.test/v1' ) );
		self::assertNull( BoundedHttpClient::extract_https_origin( 'https://[not-ipv6]/v1' ) );
		self::assertNull( BoundedHttpClient::extract_https_origin( 'https://example..test/v1' ) );
		self::assertNull( BoundedHttpClient::extract_https_origin( 'https://-example.test/v1' ) );
	}

	public function test_rejects_invalid_constructor_origins(): void {
		$this->expectException( InvalidArgumentException::class );

		new BoundedHttpClient( array( 'https://api.example.test/v1' ) );
	}

	public function test_request_enforces_zero_redirects_reject_unsafe_urls_and_size_bound(): void {
		$captured_method = '';
		$captured_args   = array();
		$client          = new BoundedHttpClient(
			array( 'https://api.example.test' ),
			max_response_bytes: 1024,
			default_timeout: 12.0,
			default_headers: array( 'Accept' => 'application/json' ),
			transport: static function ( string $method, string $url, array $arguments ) use ( &$captured_method, &$captured_args ): array {
				unset( $url );
				$captured_method = $method;
				$captured_args   = $arguments;
				return array(
					'response' => array( 'code' => 200 ),
					'headers'  => array( 'Content-Type' => 'application/json' ),
					'body'     => '{"id":90071992547409931234,"name":"demo"}',
				);
			}
		);

		$result = $client->request_json(
			'get',
			'https://api.example.test/repos/owner/demo',
			array( 'Authorization' => 'Bearer secret-canary' ),
			timeout: 4.5,
			max_response_bytes: 512
		);

		self::assertSame( 'GET', $captured_method );
		self::assertSame( 0, $captured_args['redirection'] );
		self::assertTrue( $captured_args['reject_unsafe_urls'] );
		self::assertSame( 513, $captured_args['limit_response_size'] );
		self::assertSame( 4.5, $captured_args['timeout'] );
		self::assertIsArray( $captured_args['headers'] );
		self::assertSame( 'application/json', $captured_args['headers']['Accept'] );
		self::assertSame( 'Bearer secret-canary', $captured_args['headers']['Authorization'] );
		self::assertSame( 200, $result['status'] );
		self::assertSame( '90071992547409931234', $result['data']['id'] );
	}

	public function test_request_rejects_disallowed_origin_without_calling_transport(): void {
		$called = false;
		$client = new BoundedHttpClient(
			array( 'https://api.example.test' ),
			transport: static function () use ( &$called ): array {
				$called = true;
				return array();
			}
		);

		try {
			$client->request( 'GET', 'https://attacker.example/secret-path' );
			self::fail( 'Disallowed origin must throw InvalidArgumentException.' );
		} catch ( InvalidArgumentException $exception ) {
			self::assertFalse( $called );
			self::assertStringNotContainsString( 'attacker.example', $exception->getMessage() );
		}
	}

	public function test_oversized_response_fails_with_response_too_large_and_never_echoes_body(): void {
		$client = new BoundedHttpClient(
			array( 'https://api.example.test' ),
			max_response_bytes: 10,
			transport: static fn (): array => array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => 'secret-body-canary-exceeds-ten-bytes',
			)
		);

		try {
			$client->request( 'GET', 'https://api.example.test/repos' );
			self::fail( 'Oversized body must fail closed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'response_too_large', $exception->failure->reason );
			self::assertStringNotContainsString( 'secret-body-canary', $exception->getMessage() );
		}
	}

	public function test_request_json_enforces_expect_list_and_never_echoes_invalid_body(): void {
		$client = new BoundedHttpClient(
			array( 'https://api.example.test' ),
			transport: static fn (): array => array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '{"secret":"remote-canary"}',
			)
		);

		try {
			$client->request_json( 'GET', 'https://api.example.test/repos', expect_list: true );
			self::fail( 'JSON object must be rejected when expect_list is true.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'response_invalid', $exception->failure->reason );
			self::assertStringNotContainsString( 'remote-canary', $exception->getMessage() );
		}
	}

	public function test_wp_error_transport_is_classified_without_echoing_raw_error_message(): void {
		$client = new BoundedHttpClient(
			array( 'https://api.example.test' ),
			transport: static fn (): WP_Error => new WP_Error(
				'http_request_failed',
				'cURL error 28: Operation timed out talking to secret-host-canary'
			)
		);

		try {
			$client->request( 'GET', 'https://api.example.test/repos' );
			self::fail( 'WP_Error must throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'http_timeout', $exception->failure->reason );
			self::assertSame( 'wp_http.http_request_failed', $exception->failure->source_code );
			self::assertStringNotContainsString( 'secret-host-canary', $exception->getMessage() );
		}
	}

	#[DataProvider( 'wp_error_cases' )]
	public function test_classify_wp_error_maps_transport_reasons( string $code, string $message, string $expected_reason ): void {
		$failure = BoundedHttpClient::classify_wp_error( new WP_Error( $code, $message ) );

		self::assertSame( $expected_reason, $failure->reason );
	}

	/** @return array<string, array{string, string, string}> */
	public static function wp_error_cases(): array {
		return array(
			'blocked by site' => array( 'http_request_not_executed', 'Blocked by WP_HTTP_BLOCK_EXTERNAL', 'blocked_by_site' ),
			'timeout code'    => array( 'http_request_timed_out', 'timeout', 'http_timeout' ),
			'dns curl 6'      => array( 'http_request_failed', 'cURL error 6: Could not resolve host', 'dns_failed' ),
			'tls curl 60'     => array( 'http_request_failed', 'cURL error 60: SSL certificate problem', 'tls_failed' ),
			'other transport' => array( 'http_request_failed', 'Connection reset by peer', 'transport_other' ),
		);
	}

	public function test_classify_http_failure_maps_statuses_and_rate_limit_headers(): void {
		self::assertNull( BoundedHttpClient::classify_http_failure( 200 ) );
		self::assertNull( BoundedHttpClient::classify_http_failure( 204 ) );

		$redirect = BoundedHttpClient::classify_http_failure( 302 );
		self::assertInstanceOf( ProviderFailure::class, $redirect );
		self::assertSame( 'redirect_blocked', $redirect->reason );
		self::assertSame( 302, $redirect->http_status );

		$auth = BoundedHttpClient::classify_http_failure( 401 );
		self::assertSame( 'credential_rejected', $auth?->reason );

		$denied = BoundedHttpClient::classify_http_failure( 403, array( 'headers' => array() ) );
		self::assertSame( 'permission_denied', $denied?->reason );

		$secondary = BoundedHttpClient::classify_http_failure(
			403,
			array( 'headers' => array( 'Retry-After' => '120' ) )
		);
		self::assertSame( 'rate_limited_secondary', $secondary?->reason );
		self::assertSame( 120, $secondary->retry_after );

		$primary_429 = BoundedHttpClient::classify_http_failure(
			429,
			array(
				'headers' => array(
					'Retry-After'       => 'Mon, 03 Aug 2026 00:05:00 GMT',
					'X-RateLimit-Reset' => '1785715500',
				),
			),
			now: 1785715200
		);
		self::assertSame( 'rate_limited', $primary_429?->reason );
		self::assertSame( 300, $primary_429->retry_after );
		self::assertSame( 1785715500, $primary_429->reset_at );

		$owner_not_found = BoundedHttpClient::classify_http_failure( 404, null, 'owner_not_found' );
		self::assertSame( 'owner_not_found', $owner_not_found?->reason );

		self::assertSame( 'plan_feature_unavailable', BoundedHttpClient::classify_http_failure( 402 )?->reason );
		self::assertSame( 'http_timeout', BoundedHttpClient::classify_http_failure( 408 )?->reason );
		self::assertSame( 'ref_not_found', BoundedHttpClient::classify_http_failure( 410 )?->reason );
		self::assertSame( 'repository_not_found', BoundedHttpClient::classify_http_failure( 410, gone_reason: 'repository_not_found' )?->reason );
		self::assertSame( 'response_too_large', BoundedHttpClient::classify_http_failure( 413 )?->reason );
		self::assertSame( 'http_4xx_other', BoundedHttpClient::classify_http_failure( 422 )?->reason );
		self::assertSame( 'http_5xx', BoundedHttpClient::classify_http_failure( 503 )?->reason );
		self::assertSame( 'response_invalid', BoundedHttpClient::classify_http_failure( 0 )?->reason );

		// Unprefixed RateLimit-* headers (e.g. GitLab Rack Attack 429s).
		$unprefixed = BoundedHttpClient::classify_http_failure(
			429,
			array(
				'headers' => array(
					'RateLimit-Remaining' => '0',
					'RateLimit-Reset'     => '1785715900',
				),
			)
		);
		self::assertSame( 'rate_limited', $unprefixed?->reason );
		self::assertSame( 1785715900, $unprefixed->reset_at );
	}

	public function test_request_json_classifies_rate_limit_headers_from_header_dictionary_and_clamps_retry_after(): void {
		$header_bag = new class() {
			/** @return list<string>|null */
			// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Matches WpOrg\Requests\Utility\CaseInsensitiveDictionary::getValues().
			public function getValues( string $key ): ?array {
				return match ( strtolower( $key ) ) {
					'retry-after'           => array( '999999' ),
					'x-ratelimit-remaining' => array( '0' ),
					'x-ratelimit-reset'     => array( '1785715500' ),
					default                 => null,
				};
			}
		};

		$client = new BoundedHttpClient(
			array( 'https://api.example.test' ),
			transport: static fn (): array => array(
				'response' => array( 'code' => 429 ),
				'headers'  => $header_bag,
				'body'     => '{"message":"rate-limit-secret-canary"}',
			)
		);

		try {
			$client->request_json( 'GET', 'https://api.example.test/repos' );
			self::fail( '429 response must throw ProviderRequestFailed.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 'rate_limited', $exception->failure->reason );
			self::assertSame( 429, $exception->failure->http_status );
			self::assertSame( 86400, $exception->failure->retry_after );
			self::assertSame( 1785715500, $exception->failure->reset_at );
			self::assertStringNotContainsString( 'rate-limit-secret-canary', $exception->getMessage() );
		}
	}

	public function test_operation_allowed_guard_aborts_before_and_after_transport(): void {
		$allowed = false;
		$called  = false;
		$client  = new BoundedHttpClient(
			array( 'https://api.example.test' ),
			transport: static function () use ( &$called ): array {
				$called = true;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '{}',
				);
			},
			operation_allowed: static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);

		try {
			$client->request( 'GET', 'https://api.example.test/repos' );
			self::fail( 'Disallowed operation must abort before transport.' );
		} catch ( OperationRefused ) {
			self::assertFalse( $called );
		}

		$allowed = true;
		$client2 = new BoundedHttpClient(
			array( 'https://api.example.test' ),
			transport: static function () use ( &$allowed ): array {
				$allowed = false;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '{}',
				);
			},
			operation_allowed: static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);

		$this->expectException( OperationRefused::class );
		$client2->request( 'GET', 'https://api.example.test/repos' );
	}

	public function test_with_allowed_origins_header_merge_conditional_json_no_content_and_pagination_headers(): void {
		$captured_headers = array();
		$status_to_return = 304;
		$body_to_return   = '';
		$base             = new BoundedHttpClient(
			array( 'https://api.example.test' ),
			default_headers: array(
				'Accept'     => 'application/json',
				'User-Agent' => 'booster-test',
			),
			transport: static function ( string $method, string $url, array $args ) use ( &$captured_headers, &$status_to_return, &$body_to_return ): array {
				unset( $method, $url );
				$captured_headers = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
				return array(
					'response' => array( 'code' => $status_to_return ),
					'headers'  => array(
						'Link'        => '<https://git.other.test/api/v4/projects?page=1>; rel="prev", <https://git.other.test/api/v4/projects?page=2>; rel="next"',
						'X-Next-Page' => '2',
					),
					'body'     => $body_to_return,
				);
			}
		);

		$rebound = $base->with_allowed_origins( array( 'https://git.other.test:443' ) );
		self::assertTrue( $base->is_allowed_url( 'https://api.example.test/x' ) );
		self::assertFalse( $rebound->is_allowed_url( 'https://api.example.test/x' ) );
		self::assertTrue( $rebound->is_allowed_url( 'https://git.other.test/api/v4/projects' ) );
		self::assertSame( 'https://git.other.test', BoundedHttpClient::extract_https_origin( 'https://GIT.OTHER.TEST:443/gitlab/api/v4' ) );

		// Conditional 304 returns non-throwing cache hit and merges headers case-insensitively.
		$cached = $rebound->request_conditional_json( 'GET', 'https://git.other.test/api/v4/projects', array( 'accept' => 'application/vnd.test+json' ) );
		self::assertTrue( $cached['not_modified'] );
		self::assertSame( 304, $cached['status'] );
		self::assertNull( $cached['data'] );
		self::assertSame(
			array(
				'User-Agent' => 'booster-test',
				'accept'     => 'application/vnd.test+json',
			),
			$captured_headers
		);
		self::assertSame( 'https://git.other.test/api/v4/projects?page=2', BoundedHttpClient::next_link_url( $cached['response'] ) );
		self::assertSame( 2, BoundedHttpClient::next_page_number( $cached['response'] ) );

		// RFC 8288 Link parsing handles commas inside <URL> or quoted parameters and ignores quoted rel=next lookalikes.
		self::assertSame(
			'https://git.other.test/api/v4/projects?topic=wp,plugin&page=2',
			BoundedHttpClient::next_link_url(
				array(
					'headers' => array(
						'LINK' => '<https://git.other.test/api/v4/projects?topic=wp,plugin&page=2>; rel="next"',
					),
				)
			)
		);
		self::assertSame(
			'https://git.other.test/p2',
			BoundedHttpClient::next_link_url(
				array(
					'headers' => array(
						'Link' => '<https://git.other.test/p1>; title="Prev, page 1"; rel="prev", <https://git.other.test/p2>; title="Next, page 2"; rel="next collection"',
					),
				)
			)
		);
		self::assertNull(
			BoundedHttpClient::next_link_url(
				array(
					'headers' => array(
						'Link' => '<https://git.other.test/p1>; title="x; rel=next"; rel="prev", <https://git.other.test/p2>; title="say \"hi\"; rel=next"; rel="last", <https://git.other.test/p3>; rel="prev"; rel="next"',
					),
				)
			)
		);

		// request_no_content accepts 200, 202, 204 and rejects 201.
		foreach ( array( 200, 202, 204 ) as $ok_status ) {
			$status_to_return = $ok_status;
			self::assertSame( $ok_status, $rebound->request_no_content( 'DELETE', 'https://git.other.test/hooks/1' )['status'] );
		}
		$status_to_return = 201;
		try {
			$rebound->request_no_content( 'DELETE', 'https://git.other.test/hooks/1' );
			self::fail( 'HTTP 201 must fail request_no_content().' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 'response_invalid', $failure->failure->reason );
		}

		// Per-request CRLF / duplicate-case header rejection.
		foreach ( array(
			array( 'X-Bad' => "val\r\nInjected: 1" ),
			array(
				'Accept' => 'a',
				'accept' => 'b',
			),
		) as $bad_headers ) {
			try {
				$rebound->request( 'GET', 'https://git.other.test/x', $bad_headers );
				self::fail( 'Unsafe or duplicate-case per-request headers must be rejected.' );
			} catch ( InvalidArgumentException $exception ) {
				self::assertStringContainsString( 'headers', $exception->getMessage() );
			}
		}
	}
}
