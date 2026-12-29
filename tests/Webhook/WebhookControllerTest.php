<?php
/**
 * Unit tests for WebhookController request validation, provider routing, and response headers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Webhook;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Webhook\SignedWebhookVerifier;
use RAN\Webhook\WebhookController;
use RAN\Webhook\WebhookProcessor;
use WP_REST_Request;

require_once __DIR__ . '/WebhookControllerTestEnvironment.php';

final class WebhookControllerTest extends TestCase {
	use WebhookTestFixtures;

	public const WEBHOOK_SECRET = 'controller-test-webhook-secret-001';
	private const NO_STORE      = 'no-store, no-cache, must-revalidate, max-age=0';
	private const ROUTE         = '/ran-booster/v1/webhooks/gh';

	#[Before]
	protected function set_up(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
	}

	#[After]
	protected function tear_down(): void {
		unset( $_SERVER['REQUEST_METHOD'] );
	}

	/**
	 * @param array<string, mixed>  $url_params
	 * @param array<string, mixed>  $merged_params
	 * @param array<string, string> $headers
	 * @param array<string, mixed>  $query_params
	 */
	#[DataProvider( 'accepted_probe_request_provider' )]
	public function test_valid_probe_requests_verify_with_no_store_headers( array $url_params, array $merged_params, array $headers, array $query_params, bool $assert_absent_override = false ): void {
		$request = new WP_REST_Request( $url_params, $merged_params, '{}', $headers, 'POST', $query_params, self::ROUTE );
		if ( $assert_absent_override ) {
			self::assertNull( $request->get_header( 'x-http-method-override' ) );
		}

		$response = $this->controller()->receive( $request );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'Webhook verified.', $response->get_data()['message'] );
		self::assertSame( self::NO_STORE, $response->get_headers()['Cache-Control'] );
	}

	/** @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, string>, array<string, mixed>, 4?: bool}> */
	public static function accepted_probe_request_provider(): iterable {
		$sig = self::signed_hub_headers( '{}', self::WEBHOOK_SECRET, 'x-fixture-signature' );

		yield 'url provider beats merged param' => array( array( 'provider' => 'gh' ), array( 'provider' => 'bb' ), $sig, array() );
		yield 'null method override absent' => array( array( 'provider' => 'gh' ), array(), $sig, array(), true );
		yield 'empty method override absent' => array( array( 'provider' => 'gh' ), array(), array( 'x-http-method-override' => '' ) + $sig, array() );
		yield 'exact query rest_route accepted' => array( array( 'provider' => 'gh' ), array(), $sig, array( 'rest_route' => self::ROUTE ) );
	}

	/**
	 * @param array<string, mixed>  $url_params
	 * @param array<string, string> $headers
	 * @param array<string, mixed>  $query_params
	 */
	#[DataProvider( 'rejected_request_provider' )]
	public function test_invalid_method_query_and_unknown_provider_stop_before_body_and_header_reads(
		array $url_params,
		string $body,
		array $headers,
		string $method,
		array $query_params,
		int $expected_status,
		?string $server_method = null
	): void {
		if ( null !== $server_method ) {
			$_SERVER['REQUEST_METHOD'] = $server_method;
		}
		$request  = new WP_REST_Request( $url_params, array(), $body, $headers, $method, $query_params, self::ROUTE );
		$response = $this->controller()->receive( $request );

		self::assertSame( $expected_status, $response->get_status() );
		self::assertSame( 0, $request->body_calls );
		self::assertSame( 0, $request->header_calls );
		self::assertSame( self::NO_STORE, $response->get_headers()['Cache-Control'] );
	}

	/** @return iterable<string, array{array<string, mixed>, string, array<string, string>, string, array<string, mixed>, int, 6?: ?string}> */
	public static function rejected_request_provider(): iterable {
		$gh = array( 'provider' => 'gh' );

		yield 'GET request method' => array( $gh, '{}', array(), 'GET', array(), 400 );
		yield 'x-http-method-override header' => array( $gh, '{}', array( 'x_http_method_override' => 'DELETE' ), 'POST', array(), 400 );
		yield '_method query parameter' => array( $gh, '{}', array(), 'POST', array( '_method' => 'POST' ), 400 );
		yield 'server REQUEST_METHOD GET' => array( $gh, '{}', array(), 'POST', array(), 400, 'GET' );
		yield 'extra _envelope query metadata' => array(
			$gh,
			'{}',
			array(),
			'POST',
			array(
				'rest_route' => self::ROUTE,
				'_envelope'  => '1',
			),
			400,
		);
		yield 'unknown provider' => array( array( 'provider' => 'bb' ), 'body-canary', array( 'secret-canary' => 'value' ), 'POST', array(), 404 );
	}

	public function test_controller_returns_the_async_admission_receipt(): void {
		$controller = $this->controller(
			WebhookEnvelope::events( self::webhook_push_event() ),
			array(
				'status'           => 'accepted',
				'correlation_id'   => str_repeat( 'b', 32 ),
				'accepted_targets' => 1,
				'runner_status'    => 'unavailable',
			)
		);
		$request    = new WP_REST_Request( array( 'provider' => 'gh' ), array(), '{}', self::signed_hub_headers( '{}', self::WEBHOOK_SECRET, 'x-fixture-signature' ) );
		$response   = $controller->receive( $request );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook accepted.' ), $response->get_data() );
		self::assertSame( self::NO_STORE, $response->get_headers()['Cache-Control'] );
	}

	/** @param array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}|null $admission_result */
	private function controller( ?WebhookEnvelope $envelope = null, ?array $admission_result = null ): WebhookController {
		$registry = self::webhook_provider_registry( $envelope ?? WebhookEnvelope::probe(), new InertWebhookPolicy( ProviderCode::parse( 'gh' ), array( 'x-fixture-signature' ) ) );
		$secrets  = self::stub_secrets_file( array( 'test-profile' => self::webhook_profile( self::WEBHOOK_SECRET ) ) );

		return new WebhookController( new WebhookProcessor( $registry, self::stub_deployment_coordinator( $admission_result ), new SignedWebhookVerifier( $secrets ) ) );
	}
}
