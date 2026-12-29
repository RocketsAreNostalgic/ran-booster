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
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentCoordinator;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PushEvent;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Webhook\SignedWebhookVerifier;
use RAN\Webhook\WebhookController;
use RAN\Webhook\WebhookProcessor;
use WP_REST_Request;

require_once __DIR__ . '/WebhookControllerTestEnvironment.php';

final class WebhookControllerTest extends TestCase {

	public const WEBHOOK_SECRET = 'controller-test-webhook-secret-001';
	private const NO_STORE      = 'no-store, no-cache, must-revalidate, max-age=0';

	#[Before]
	protected function set_up(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
	}

	#[After]
	protected function tear_down(): void {
		unset( $_SERVER['REQUEST_METHOD'] );
	}

	public function test_url_provider_cannot_be_overridden_by_merged_request_parameters(): void {
		$request  = new WP_REST_Request( array( 'provider' => 'gh' ), array( 'provider' => 'bb' ), '{}', array( 'x-fixture-signature' => $this->signature() ) );
		$response = $this->controller()->receive( $request );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'Webhook verified.', $response->get_data()['message'] );
		self::assertSame( self::NO_STORE, $response->get_headers()['Cache-Control'] );
	}

	public function test_original_method_and_overrides_stop_before_provider_or_body_work(): void {
		$controller = $this->controller();
		$requests   = array(
			new WP_REST_Request( array( 'provider' => 'gh' ), array(), '{}', array(), 'GET' ),
			new WP_REST_Request( array( 'provider' => 'gh' ), array(), '{}', array( 'x_http_method_override' => 'DELETE' ) ),
			new WP_REST_Request( array( 'provider' => 'gh' ), array(), '{}', array(), 'POST', array( '_method' => 'POST' ) ),
		);

		foreach ( $requests as $request ) {
			$response = $controller->receive( $request );

			self::assertSame( 400, $response->get_status() );
			self::assertSame( 0, $request->body_calls );
			self::assertSame( 0, $request->header_calls );
			self::assertSame( self::NO_STORE, $response->get_headers()['Cache-Control'] );
		}

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$request                   = new WP_REST_Request( array( 'provider' => 'gh' ), array(), '{}', array(), 'POST' );
		$response                  = $controller->receive( $request );

		self::assertSame( 400, $response->get_status() );
		self::assertSame( 0, $request->body_calls );
	}

	public function test_null_and_empty_method_override_headers_are_absent(): void {
		$controller = $this->controller();
		$signature  = $this->signature();
		$requests   = array(
			new WP_REST_Request( array( 'provider' => 'gh' ), array(), '{}', array( 'x-fixture-signature' => $signature ) ),
			new WP_REST_Request(
				array( 'provider' => 'gh' ),
				array(),
				'{}',
				array(
					'x-http-method-override' => '',
					'x-fixture-signature'    => $signature,
				)
			),
		);

		self::assertNull( $requests[0]->get_header( 'x-http-method-override' ) );
		foreach ( $requests as $request ) {
			self::assertSame( 200, $controller->receive( $request )->get_status() );
		}
	}

	public function test_only_the_exact_query_style_route_metadata_is_accepted(): void {
		$controller = $this->controller();
		$route      = '/ran-booster/v1/webhooks/gh';
		$accepted   = new WP_REST_Request(
			array( 'provider' => 'gh' ),
			array(),
			'{}',
			array( 'x-fixture-signature' => $this->signature() ),
			'POST',
			array( 'rest_route' => $route ),
			$route
		);
		$rejected   = new WP_REST_Request(
			array( 'provider' => 'gh' ),
			array(),
			'{}',
			array(),
			'POST',
			array(
				'rest_route' => $route,
				'_envelope'  => '1',
			),
			$route
		);

		self::assertSame( 200, $controller->receive( $accepted )->get_status() );
		self::assertSame( 400, $controller->receive( $rejected )->get_status() );
		self::assertSame( 0, $rejected->body_calls );
	}

	public function test_unknown_provider_stops_before_body_and_headers_are_read(): void {
		$request  = new WP_REST_Request( array( 'provider' => 'bb' ), array(), 'body-canary', array( 'secret-canary' => 'value' ) );
		$response = $this->controller()->receive( $request );

		self::assertSame( 404, $response->get_status() );
		self::assertSame( 0, $request->body_calls );
		self::assertSame( 0, $request->header_calls );
		self::assertSame( self::NO_STORE, $response->get_headers()['Cache-Control'] );
	}

	public function test_controller_returns_the_async_admission_receipt(): void {
		$event      = new PushEvent( ProviderCode::parse( 'gh' ), 'owner/example', '4001', 'main', str_repeat( 'a', 40 ), 'delivery-one' );
		$controller = $this->controller(
			WebhookEnvelope::events( $event ),
			array(
				'status'           => 'accepted',
				'correlation_id'   => str_repeat( 'b', 32 ),
				'accepted_targets' => 1,
				'runner_status'    => 'unavailable',
			)
		);
		$request    = new WP_REST_Request( array( 'provider' => 'gh' ), array(), '{}', array( 'x-fixture-signature' => $this->signature() ) );
		$response   = $controller->receive( $request );

		self::assertSame( 202, $response->get_status() );
		self::assertSame( array( 'message' => 'Webhook accepted.' ), $response->get_data() );
		self::assertSame( self::NO_STORE, $response->get_headers()['Cache-Control'] );
	}

	private function signature(): string {
		return 'sha256=' . hash_hmac( 'sha256', '{}', self::WEBHOOK_SECRET );
	}

	/** @param array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}|null $admission_result */
	private function controller( ?WebhookEnvelope $envelope = null, ?array $admission_result = null ): WebhookController {
		$provider = new readonly class( $envelope ?? WebhookEnvelope::probe() ) implements RepositoryProvider, WebhookNormalizer {
			use SuppliesProviderDiagnostics;

			public function __construct( private WebhookEnvelope $envelope ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				return $this->envelope;
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return new InertWebhookPolicy( ProviderCode::parse( 'gh' ), array( 'x-fixture-signature' ) );
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return new ProviderDiagnosticResult(
					ProviderDiagnosticResult::WARNING,
					'test.webhook.delivery_unverified',
					'Test webhook delivery is not verified.',
					'Use a provider test delivery.'
				);
			}
		};

		$coordinator = new class( $admission_result ) extends DeploymentCoordinator {
			/** @param array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}|null $result */
			public function __construct( private ?array $result ) {
			}

			public function accept_webhook( array $events, string $authenticated_body_digest ): array {
				unset( $events, $authenticated_body_digest );
				return $this->result ?? array(
					'status'           => 'accepted',
					'correlation_id'   => str_repeat( 'a', 32 ),
					'accepted_targets' => 1,
					'runner_status'    => 'scheduled',
				);
			}
		};

		$secrets = new class() extends SecretsFile {
			public function __construct() {
				parent::__construct( '/unused/controller-secrets.php', array() );
			}

			public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
				unset( $provider, $intake );
				return array(
					'test-profile' => array(
						'scope'        => 'owner',
						'target'       => 'owner',
						'authority_id' => '',
						'secret'       => WebhookControllerTest::WEBHOOK_SECRET,
					),
				);
			}
		};

		return new WebhookController(
			new WebhookProcessor(
				new ProviderRegistry( array( $provider ) ),
				$coordinator,
				new SignedWebhookVerifier( $secrets )
			)
		);
	}
}
