<?php
/**
 * Boundary tests ensuring webhook v1 route registration and unrelated REST dispatches stay side-effect-free.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Internal\CoreContainer;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Webhook\SignedWebhookVerifier;
use RAN\Webhook\WebhookController;
use RAN\Webhook\WebhookStateStore;

/**
 * Verifies Booster::register_webhook_routes() and unrelated REST route dispatches
 * do not cross database, option, sidecar, provider, remote, or logging boundaries.
 */
final class WebhookV1ExecutionBoundaryTest extends TestCase {

	private string $directory;
	private TemporaryDebugCapture $capture;
	/** @var list<string> */
	private array $operations = array();

	#[Before]
	protected function prepare_fixture(): void {
		require_once __DIR__ . '/WebhookV1BoundaryWordPressFunctions.php';

		$GLOBALS['ran_booster_webhook_v1_routes']     = array();
		$GLOBALS['ran_booster_webhook_v1_operations'] = array();
		$this->operations                             = &$GLOBALS['ran_booster_webhook_v1_operations'];
		$this->directory                              = sys_get_temp_dir() . '/ran-booster-webhook-v1-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without loading WordPressTestStubs.php.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
		$this->capture = new TemporaryDebugCapture(
			$this->directory . '/secrets.php',
			static fn (): int => strtotime( '2026-08-03T12:00:00Z' )
		);
		$this->capture->start();
		BoosterLogger::configure_capture( $this->capture );
	}

	#[After]
	protected function clean_fixture(): void {
		BoosterLogger::configure_capture( null );
		unset( $GLOBALS['ran_booster_webhook_v1_operations'], $GLOBALS['ran_booster_webhook_v1_routes'] );

		foreach (
			array(
				$this->directory . '/ran-booster-debug.php',
				$this->directory . '/ran-booster-debug.php.lock',
			) as $path
		) {
			if ( is_file( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O removes only this isolated fixture's capture files.
				unlink( $path );
			}
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O removes only this isolated fixture's directory.
			rmdir( $this->directory );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_route_registration_and_unrelated_rest_dispatch_never_cross_webhook_boundaries(): void {
		// 1. Route registration resolves the real graph without crossing operation boundaries.
		$runtime          = $this->runtime();
		$this->operations = array();

		$runtime->register_webhook_routes();

		self::assertCount( 1, $GLOBALS['ran_booster_webhook_v1_routes'] );
		$route = $GLOBALS['ran_booster_webhook_v1_routes'][0];
		self::assertSame( 'ran-booster/v1', $route['namespace'] );
		self::assertSame( '/webhooks/(?P<provider>[a-z0-9-]+)', $route['route'] );
		self::assertSame( 'POST', $route['arguments']['methods'] );
		self::assertInstanceOf( WebhookController::class, $route['arguments']['callback'][0] );
		$this->assert_no_operations();

		// 2. Unrelated REST dispatch never enters the webhook processor.
		$GLOBALS['ran_booster_webhook_v1_routes'] = array();
		$this->runtime()->register_webhook_routes();
		$unrelated_calls = 0;
		register_rest_route(
			'fixture/v1',
			'/health',
			array(
				'callback' => static function () use ( &$unrelated_calls ): void {
					++$unrelated_calls;
				},
			)
		);
		$this->operations = array();

		$dispatched = ran_booster_test_dispatch_rest_route( '/fixture/v1/health', new \stdClass() );

		self::assertTrue( $dispatched );
		self::assertSame( 1, $unrelated_calls );
		$this->assert_no_operations();
	}

	private function runtime(): Booster {
		$record = function ( string $operation ): void {
			$this->operations[] = $operation;
		};

		$provider = new class( $record ) implements RepositoryProvider, WebhookNormalizer {
			use SuppliesProviderDiagnostics;

			/** @param Closure(string): void $record */
			public function __construct( private Closure $record ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				( $this->record )( 'provider' );

				return new InertWebhookPolicy( ProviderCode::parse( 'gh' ), array( 'x-fixture-signature' ) );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				( $this->record )( 'provider' );

				return WebhookEnvelope::ignored();
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				( $this->record )( 'remote' );

				return new ProviderDiagnosticResult(
					ProviderDiagnosticResult::WARNING,
					'test.webhook.delivery_unverified',
					'Test webhook delivery is not verified.',
					'Use a provider test delivery.'
				);
			}
		};

		$database = new class( $record ) extends Database {
			/** @param Closure(string): void $record */
			public function __construct( private Closure $record ) {
			}

			public function maybe_upgrade(): void {
				( $this->record )( 'database' );
			}

			public function require_ready(): void {
				( $this->record )( 'database' );
			}
		};

		$secrets = new class( $record ) extends SecretsFile {
			/** @param Closure(string): void $record */
			public function __construct( private Closure $record ) {
				parent::__construct( '/unused/webhook-v1-boundary-secrets.php', array() );
			}

			public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
				unset( $provider, $intake );
				( $this->record )( 'sidecar' );

				return array();
			}
		};

		$coordinator = new class( $record ) extends DeploymentCoordinator {
			/** @param Closure(string): void $record */
			public function __construct( private Closure $record ) {
			}

			public function accept_webhook( array $events, string $authenticated_body_digest ): array {
				unset( $events, $authenticated_body_digest );
				( $this->record )( 'storage' );

				return array(
					'status'           => 'accepted',
					'correlation_id'   => str_repeat( 'a', 32 ),
					'accepted_targets' => 1,
					'runner_status'    => 'scheduled',
				);
			}
		};

		$container = new CoreContainer();
		$container->bind( Database::class, $database );
		$container->bind( ProviderRegistry::class, new ProviderRegistry( array( $provider ) ) );
		$container->bind( DeploymentCoordinator::class, $coordinator );
		$container->bind( SignedWebhookVerifier::class, new SignedWebhookVerifier( $secrets ) );
		// Constructing the store reads nothing; the receiver writes only after a verified delivery.
		$container->bind( WebhookStateStore::class, new WebhookStateStore() );

		return new Booster( $container );
	}

	private function assert_no_operations(): void {
		self::assertSame( array(), $this->operations );
		self::assertSame( array(), $this->capture->snapshot()['entries'] );
	}
}
