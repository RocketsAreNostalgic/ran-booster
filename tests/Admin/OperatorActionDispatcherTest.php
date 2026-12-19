<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\PackageRepositoryRequestResolver;
use RAN\Dashboard;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentArchivePreflight;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Dispatcher;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\Database;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OperatorActionDispatcherTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	private OperatorDispatcherCoordinator $coordinator;
	/** @var list<string> */
	private array $capture_directories = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$_GET                      = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_test_capability_checks']    = array();
		$GLOBALS['ran_booster_test_nonce_checks']         = array();
		$GLOBALS['ran_booster_test_capabilities']         = array();
		$GLOBALS['ran_booster_test_nonce_valid']          = true;
		$GLOBALS['ran_booster_package_operation_user_id'] = 7;
		$GLOBALS['ran_booster_feedback_test']             = array(
			'user' => 7,
			'blog' => 1,
			'caps' => array( 'manage_options' ),
			'meta' => array(),
		);
		$this->coordinator                                = new OperatorDispatcherCoordinator();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		$_POST = array();
		foreach ( $this->capture_directories as $directory ) {
			foreach ( array( $directory . '/ran-booster-debug.php', $directory . '/ran-booster-debug.php.lock' ) as $path ) {
				if ( is_file( $path ) || is_link( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable focused fixture cleanup.
					unlink( $path );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable focused fixture cleanup.
				rmdir( $directory );
			}
		}
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'], $GLOBALS['ran_booster_test_capability_checks'], $GLOBALS['ran_booster_test_nonce_checks'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_nonce_valid'], $GLOBALS['ran_booster_feedback_test'] );
	}

	/** @return list<array{array<string,mixed>,array<string,mixed>}> */
	public static function invalid_report_requests(): array {
		$route = array(
			'page'  => 'ran-booster',
			'tab'   => 'troubleshooting',
			'panel' => 'support-report',
		);
		return array(
			array(
				array(
					'action'  => 'generate-support-report',
					'results' => 'forged',
				),
				$route,
			),
			array(
				array(
					'action' => 'generate-support-report',
					'extra'  => array(),
				),
				$route,
			),
			array( array( 'action' => 'generate-support-report' ), array_merge( $route, array( 'panel' => 'diagnostics' ) ) ),
			array( array( 'action' => 'generate-support-report' ), array_merge( $route, array( 'page' => array( 'ran-booster' ) ) ) ),
			array( array( 'action' => 'generate-support-report' ), array_merge( $route, array( 'tab' => 'gh' ) ) ),
		);
	}

	/** @param array<string,mixed> $payload Request payload.
	 * @param array<string,mixed> $route Route query.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_report_requests' )]
	public function test_report_rejects_forged_payload_and_wrong_route( array $payload, array $route ): void {
		$_GET                 = $route;
		$_POST['ran_booster'] = $payload;
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_generate_support_report' );
		try {
			$this->dispatcher( $dashboard )->dispatch_post_requests();
			self::fail( 'Invalid request must be rejected.' );
		} catch ( \RuntimeException $exception ) {
			self::assertStringContainsString( 'Invalid diagnostic report request', $exception->getMessage() );
		}
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( 'ran-booster-generate-support-report' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_report_action_requires_fixed_capability_and_nonce(): void {
		$_GET                 = array(
			'page'  => 'ran-booster',
			'tab'   => 'troubleshooting',
			'panel' => 'support-report',
		);
		$_POST['ran_booster'] = array( 'action' => 'generate-support-report' );
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'post_generate_support_report' );
		$this->dispatcher( $dashboard )->dispatch_post_requests();
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( 'ran-booster-generate-support-report' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_administrator_can_start_stop_and_delete_debug_capture_with_one_protected_action(): void {
		$capture = $this->capture();

		$start_redirect = $this->dispatch_capture_operation( $capture, 'start' );
		self::assertSame( 'active', $capture->snapshot()['state'] );
		self::assertStringContainsString( 'panel=logging', $start_redirect );
		self::assertSame( array( 'debug_capture_started' ), $GLOBALS['ran_booster_feedback_test']['meta'][7][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null );

		$stop_redirect = $this->dispatch_capture_operation( $capture, 'stop' );
		self::assertSame( 'retained', $capture->snapshot()['state'] );
		self::assertSame( $start_redirect, $stop_redirect );
		self::assertSame( array( 'debug_capture_stopped' ), $GLOBALS['ran_booster_feedback_test']['meta'][7][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null );

		$delete_redirect = $this->dispatch_capture_operation( $capture, 'delete' );
		self::assertSame( 'inactive', $capture->snapshot()['state'] );
		self::assertSame( $start_redirect, $delete_redirect );
		self::assertSame( array( 'debug_capture_deleted' ), $GLOBALS['ran_booster_feedback_test']['meta'][7][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null );
		self::assertSame(
			array_fill( 0, 3, 'manage_options' ),
			$GLOBALS['ran_booster_test_capability_checks']
		);
		self::assertSame(
			array_fill( 0, 3, 'ran-booster-manage-debug-capture' ),
			$GLOBALS['ran_booster_test_nonce_checks']
		);
	}

	public function test_debug_capture_rejects_invalid_operations_after_capability_and_nonce_checks(): void {
		$capture = $this->capture();

		$_POST['ran_booster'] = array(
			'action'    => 'manage-debug-capture',
			'operation' => 'export',
		);

		$this->dispatcher( $this->createStub( Dashboard::class ), $capture )->dispatch_post_requests();

		self::assertSame( 'inactive', $capture->snapshot()['state'] );
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( 'ran-booster-manage-debug-capture' ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_debug_capture_requires_post_capability_and_nonce(): void {
		$capture = $this->capture();

		$_POST['ran_booster'] = array(
			'action'    => 'manage-debug-capture',
			'operation' => 'start',
		);

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->dispatcher( $this->createStub( Dashboard::class ), $capture )->dispatch_post_requests();
		self::assertSame( 'inactive', $capture->snapshot()['state'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		$_SERVER['REQUEST_METHOD']                                  = 'POST';
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $capture )->dispatch_post_requests();
			self::fail( 'A missing capability must terminate the request.' );
		} catch ( \RuntimeException ) {
			self::assertSame( 'inactive', $capture->snapshot()['state'] );
		}

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_nonce_valid']                    = false;
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $capture )->dispatch_post_requests();
			self::fail( 'An invalid nonce must terminate the request.' );
		} catch ( \RuntimeException ) {
			self::assertThat( $capture->snapshot()['state'], self::identicalTo( 'inactive' ) );
		}
	}

	public function test_debug_capture_filesystem_failure_uses_ageneric_admin_error(): void {
		$capture   = new TemporaryDebugCapture( '/missing/private-canary/secrets.json' );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static function ( mixed $message ): bool {
						return $message instanceof \WP_Error
							&& 'ran_booster_debug_capture_unavailable' === $message->get_error_code()
							&& array( 'feedback' => 'debug_capture_failed' ) === $message->get_error_data()
							&& ! str_contains( $message->get_error_message(), 'private-canary' );
					}
				)
			);
		$_POST['ran_booster'] = array(
			'action'    => 'manage-debug-capture',
			'operation' => 'start',
		);

		$this->dispatcher( $dashboard, $capture )->dispatch_post_requests();
	}

	public function test_htmx_debug_capture_start_returns_aregion_and_success_event_without_aredirect(): void {
		$capture   = $this->capture();
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-manage-debug-capture' );
		$_POST['ran_booster']       = array(
			'action'    => 'manage-debug-capture',
			'operation' => 'start',
		);

		try {
			$this->htmx_dispatcher( $dashboard, $capture )->dispatch_post_requests();
			self::fail( 'An HTMX capture response must end after rendering its bounded region.' );
		} catch ( HtmxDebugCaptureResponse $response ) {
			self::assertSame( 'active', $capture->snapshot()['state'] );
			self::assertSame( 'Temporary logging capture started.', $response->toast_message );
			self::assertNull( $response->error );
			self::assertSame( 200, $response->status );
		}
	}

	public function test_htmx_debug_capture_stop_returns_aregion_and_success_event_without_aredirect(): void {
		$capture = $this->capture();
		$capture->start();

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-manage-debug-capture' );
		$_POST['ran_booster']       = array(
			'action'    => 'manage-debug-capture',
			'operation' => 'stop',
		);

		try {
			$this->htmx_dispatcher( $dashboard, $capture )->dispatch_post_requests();
			self::fail( 'An HTMX capture response must end after rendering its bounded region.' );
		} catch ( HtmxDebugCaptureResponse $response ) {
			self::assertSame( 'retained', $capture->snapshot()['state'] );
			self::assertSame( 'Temporary logging capture stopped.', $response->toast_message );
			self::assertNull( $response->error );
			self::assertSame( 200, $response->status );
		}
	}

	public function test_htmx_debug_capture_failure_keeps_aredacted_local_error_without_asuccess_event(): void {
		$capture   = new TemporaryDebugCapture( '/missing/private-canary/secrets.json' );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-manage-debug-capture' );
		$_POST['ran_booster']       = array(
			'action'    => 'manage-debug-capture',
			'operation' => 'start',
		);

		try {
			$this->htmx_dispatcher( $dashboard, $capture )->dispatch_post_requests();
			self::fail( 'An HTMX capture failure must end after rendering its bounded region.' );
		} catch ( HtmxDebugCaptureResponse $response ) {
			self::assertNull( $response->toast_message );
			self::assertSame( 'Booster could not update the temporary logging capture. No deployment was interrupted.', $response->error );
			self::assertStringNotContainsString( 'private-canary', $response->error );
			self::assertSame( 500, $response->status );
		}
	}

	public function test_htmx_debug_capture_failure_logs_exception_once_and_non_htmx_does_not_double_log(): void {
		$capture = new TemporaryDebugCapture( '/missing/private-canary/secrets.json' );

		$this->start_log_capture();
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-manage-debug-capture' );
		$_POST['ran_booster']       = array(
			'action'    => 'manage-debug-capture',
			'operation' => 'start',
		);

		try {
			$this->htmx_dispatcher( $dashboard, $capture )->dispatch_post_requests();
			self::fail( 'An HTMX capture failure must end after rendering its bounded region.' );
		} catch ( HtmxDebugCaptureResponse $response ) {
			self::assertSame( 500, $response->status );
		}

		$htmx_lines = $this->captured_log_lines();
		$this->stop_log_capture();

		self::assertCount( 1, $htmx_lines );
		self::assertStringContainsString( '[ran-booster] debug capture update failed', $htmx_lines[0] );
		self::assertStringContainsString( '"diagnostic_id":"ran_booster_debug_capture_unavailable"', $htmx_lines[0] );
		self::assertStringContainsString( '"event":"debug_capture_failed"', $htmx_lines[0] );
		self::assertStringContainsString( '"operation":"start"', $htmx_lines[0] );
		self::assertStringContainsString( '"source":"admin"', $htmx_lines[0] );
		self::assertStringContainsString( '"step":"debug_capture"', $htmx_lines[0] );
		self::assertStringContainsString( '"exception_class":"RuntimeException"', $htmx_lines[0] );
		self::assertStringContainsString( '"exception_code":"0"', $htmx_lines[0] );
		self::assertStringNotContainsString( 'private-canary', $htmx_lines[0] );

		unset( $_SERVER['HTTP_HX_REQUEST'] );
		$this->start_log_capture();
		$providers      = new ProviderRegistry();
		$real_dashboard = new Dashboard(
			$this->createStub( Database::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( \RAN\Booster::class ),
			$this->createStub( ThemeRepository::class ),
			new \RAN\Admin\ProviderSettingsPresenter(
				$providers,
				new SecretsFile( null, array() ),
				new \RAN\Storage\CredentialUsageReader()
			),
			new \RAN\Troubleshooting\TroubleshootingService(
				$this->createStub( \RAN\Troubleshooting\LocalTroubleshootingService::class ),
				$providers
			)
		);

		$this->dispatcher( $real_dashboard, $capture )->dispatch_post_requests();

		$non_htmx_lines = $this->captured_log_lines();
		$this->stop_log_capture();

		self::assertCount( 1, $non_htmx_lines, 'Non-HTMX failure must log once through Dashboard::add_failure_message() without double-logging.' );
		self::assertStringContainsString( '[ran-booster] admin error notice emitted', $non_htmx_lines[0] );
		self::assertStringContainsString( '"diagnostic_id":"ran_booster_debug_capture_unavailable"', $non_htmx_lines[0] );
		self::assertStringContainsString( '"operation":"start"', $non_htmx_lines[0] );
		self::assertStringContainsString( '"step":"debug_capture"', $non_htmx_lines[0] );
		self::assertStringContainsString( '"exception_class":"RuntimeException"', $non_htmx_lines[0] );
		self::assertStringNotContainsString( 'private-canary', $non_htmx_lines[0] );
	}

	public function test_htmx_diagnostics_refreshes_its_panel_and_only_toasts_an_all_pass_result(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'post_run_troubleshooting' )
			->with(
				array(
					'provider'      => 'gh',
					'credential_id' => null,
					'repository'    => null,
				)
			);
		$dashboard->expects( self::once() )->method( 'troubleshooting_succeeded' )->willReturn( true );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-run-troubleshooting' );
		$_POST['ran_booster']       = array(
			'action'   => 'run-troubleshooting',
			'provider' => 'gh',
		);

		try {
			$this->htmx_dispatcher( $dashboard, $this->capture() )->dispatch_post_requests();
			self::fail( 'An HTMX diagnostics response must end after rendering its bounded region.' );
		} catch ( HtmxDiagnosticsResponse $response ) {
			self::assertTrue( $response->succeeded );
		}
	}

	public function test_htmx_diagnostics_keeps_apartial_result_persistent_without_asuccess_event(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'post_run_troubleshooting' )
			->with(
				array(
					'provider'      => 'gh',
					'credential_id' => null,
					'repository'    => null,
				)
			);
		$dashboard->expects( self::once() )->method( 'troubleshooting_succeeded' )->willReturn( false );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( 'ran-booster-run-troubleshooting' );
		$_POST['ran_booster']       = array(
			'action'   => 'run-troubleshooting',
			'provider' => 'gh',
		);

		try {
			$this->htmx_dispatcher( $dashboard, $this->capture() )->dispatch_post_requests();
			self::fail( 'An HTMX diagnostics response must end after rendering its bounded region.' );
		} catch ( HtmxDiagnosticsResponse $response ) {
			self::assertFalse( $response->succeeded );
		}
	}

	public function test_htmx_expired_nonce_and_capability_refusal_for_dispatcher_and_deployment_actions(): void {
		// Direct check of the shared HTMX expired-nonce responder format read by ran-booster-enhanced-mutations.js.
		$status  = null;
		$headers = array();
		$markup  = '';
		ob_start();
		try {
			\RAN\Admin\Component\NonceField::respond_htmx_expired(
				'Your session expired. Reload the page and try again.',
				'ran-booster-debug-capture-error',
				static function ( int $code ) use ( &$status ): void {
					$status = $code;
				},
				static function ( string $name, string $value ) use ( &$headers ): void {
					$headers[ $name ] = $value;
				},
				static function (): never {
					throw new \RuntimeException( 'EXPIRED_SENT' );
				}
			);
		} catch ( \RuntimeException $sent ) {
			self::assertSame( 'EXPIRED_SENT', $sent->getMessage() );
		} finally {
			$markup = (string) ob_get_clean();
		}
		self::assertSame( 422, $status );
		self::assertSame(
			array(
				'HX-Retarget' => '#ran-booster-debug-capture-error',
				'HX-Reselect' => 'unset',
				'HX-Reswap'   => 'outerHTML',
			),
			$headers
		);
		self::assertStringContainsString( 'id="ran-booster-debug-capture-error"', $markup );
		self::assertStringContainsString( 'data-ran-booster-admin-mutation-error', $markup );
		self::assertStringContainsString( '<p data-ran-booster-ui-notice-primary>Your session expired. Reload the page and try again.</p>', $markup );

		// Expired nonce over HTMX across Dispatcher (debug capture, troubleshooting) and DeploymentAdminController.
		foreach ( array(
			array(
				'request' => array(
					'action'    => 'manage-debug-capture',
					'operation' => 'start',
				),
				'region'  => 'ran-booster-debug-capture-error',
			),
			array(
				'request' => array(
					'action'   => 'run-troubleshooting',
					'provider' => 'gh',
				),
				'region'  => 'ran-booster-troubleshooting-diagnostics-error',
			),
			array(
				'request' => array(
					'action' => 'request-deployment-runner',
				),
				'region'  => 'ran-booster-package-mutation-error',
			),
		) as $case ) {
			$_SERVER['HTTP_HX_REQUEST']               = 'true';
			$_POST['_wpnonce']                        = 'expired-nonce';
			$_POST['ran_booster']                     = $case['request'];
			$GLOBALS['ran_booster_test_capabilities'] = array();
			$GLOBALS['ran_booster_test_nonce_checks'] = array();
			$captured                                 = null;
			try {
				\RAN\Admin\Component\NonceField::with_htmx_expired_responder(
					static function ( string $message, ?string $region ) use ( &$captured ): never {
						$captured = array( $message, $region );
						throw new \RuntimeException( 'EXPIRED_INTERCEPTED' );
					},
					function (): void {
						$this->dispatcher( $this->createStub( Dashboard::class ), $this->capture() )->dispatch_post_requests();
					}
				);
				self::fail( 'An expired HTMX nonce must terminate via the shared expired-session responder.' );
			} catch ( \RuntimeException $intercepted ) {
				self::assertSame( 'EXPIRED_INTERCEPTED', $intercepted->getMessage() );
			}
			self::assertSame(
				array( 'Your session expired. Reload the page and try again.', $case['region'] ),
				$captured
			);
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

			// Capability failure over HTMX keeps its permission denial and never shows the expired-session message.
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			try {
				$this->dispatcher( $this->createStub( Dashboard::class ), $this->capture() )->dispatch_post_requests();
				self::fail( 'A capability failure must terminate before nonce verification.' );
			} catch ( \RuntimeException $denied ) {
				self::assertStringNotContainsString( 'Your session expired', $denied->getMessage() );
				self::assertStringContainsString( 'do not have sufficient permissions', $denied->getMessage() );
			}
		}
	}

	/** @return iterable<string, array{string, string}> */
	public static function runner_status_flash_cases(): iterable {
		yield 'scheduled' => array( 'scheduled', 'deployment_runner_requested' );
		yield 'already scheduled' => array( 'already_scheduled', 'deployment_runner_already_scheduled' );
		yield 'not required' => array( 'not_required', 'deployment_runner_not_required' );
		yield 'spawn failed' => array( 'spawn_failed', 'deployment_runner_spawn_failed' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'runner_status_flash_cases' )]
	public function test_administrator_can_request_the_one_shot_runner_with_action_nonce( string $status, string $flash ): void {
		$this->coordinator->runner_status = $status;
		$_POST['ran_booster']             = array( 'action' => 'request-deployment-runner' );
		$dashboard                        = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );

		try {
			$this->dispatcher( $dashboard )->dispatch_post_requests();
			self::fail( 'Successful runner request must redirect.' );
		} catch ( DebugCaptureRedirect $redirect ) {
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity', $redirect->url );
		}

		self::assertSame( 1, $this->coordinator->requests );
		self::assertSame( array( 'manage_options', 'update_plugins', 'update_themes' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( 'ran-booster-request-deployment-runner' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame( array( $flash ), $GLOBALS['ran_booster_feedback_test']['meta'][7][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null );
	}

	public function test_unavailable_runner_wakeup_routes_inline_failure_without_flash_or_redirect(): void {
		$this->coordinator->runner_status = 'unavailable';
		$_POST['ran_booster']             = array( 'action' => 'request-deployment-runner' );
		$dashboard                        = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $error ): bool => $error instanceof \WP_Error
						&& array(
							'feedback'   => 'deployment_runner_failed',
							'action'     => 'request-deployment-runner',
							'attempt_id' => null,
						) === $error->get_error_data()
				)
			);

		$this->dispatcher( $dashboard )->dispatch_post_requests();

		self::assertSame( 1, $this->coordinator->requests );
		self::assertSame( array(), $GLOBALS['ran_booster_feedback_test']['meta'] );
	}

	public function test_activity_list_redirects_preserve_validated_filters_and_drop_untrusted_query_params(): void {
		$cursor               = 'v1|' . str_repeat( 'f', 64 ) . '|2026-07-26 09:00:00|activity|7';
		$_GET                 = array(
			'activity_provider' => 'gh',
			'activity_package'  => '["gh","plugin","example/example.php"]',
			'before'            => $cursor,
			'evil'              => '<script>',
		);
		$_POST['ran_booster'] = array( 'action' => 'request-deployment-runner' );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ) )->dispatch_post_requests();
			self::fail( 'Successful runner request must redirect.' );
		} catch ( DebugCaptureRedirect $redirect ) {
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity'
				. '&activity_provider=gh'
				. '&activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'example/example.php' ) ) )
				. '&before=' . rawurlencode( $cursor ),
				$redirect->url
			);
		}

		// Invalid filter values are dropped rather than echoed into the redirect URL.
		$_GET = array(
			'activity_provider' => 'bad provider!',
			'activity_package'  => 'not-json',
			'before'            => 'v1|invalid',
		);
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ) )->dispatch_post_requests();
			self::fail( 'Successful runner request must redirect.' );
		} catch ( DebugCaptureRedirect $redirect ) {
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity',
				$redirect->url
			);
		}

		// Reconcile from the Activity list preserves validated filters too.
		$database             = new AttemptRepositoryDatabase();
		$database->rows       = array( $this->running_attempt_row( 15, str_repeat( 'd', 32 ) ) );
		$attempts             = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-07-26 09:05:00 UTC' ),
			database_lifecycle: $this->createStub( Database::class )
		);
		$coordinator          = new DeploymentCoordinator(
			$attempts,
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			new ProviderRegistry(),
			new WordPressWorkerWakeup( $attempts ),
			'/tmp/ran-booster-operator-test-maintenance',
			$this->createStub( WordPressUpdaterLock::class )
		);
		$_GET                 = array(
			'activity_provider' => 'system:core',
			'activity_package'  => 'non-package',
		);
		$_POST['ran_booster'] = array(
			'action'          => 'reconcile-deployment-worker',
			'attempt_id'      => '15',
			'correlation_id'  => str_repeat( 'd', 32 ),
			'confirm_stopped' => '1',
		);
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), attempts: $attempts, coordinator: $coordinator )->dispatch_post_requests();
			self::fail( 'Successful reconcile must redirect.' );
		} catch ( DebugCaptureRedirect $redirect ) {
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity&activity_provider=system%3Acore&activity_package=non-package',
				$redirect->url
			);
		}
	}

	public function test_invalid_nonce_blocks_runner_request(): void {
		$_POST['ran_booster']                    = array( 'action' => 'request-deployment-runner' );
		$GLOBALS['ran_booster_test_nonce_valid'] = false;

		$this->expectException( \RuntimeException::class );
		try {
			$this->dispatcher( $this->createStub( Dashboard::class ) )->dispatch_post_requests();
		} finally {
			self::assertSame( 0, $this->coordinator->requests );
		}
	}

	public function test_get_cannot_request_runner(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST['ran_booster']      = array( 'action' => 'request-deployment-runner' );

		$this->dispatcher( $this->createStub( Dashboard::class ) )->dispatch_post_requests();

		self::assertSame( 0, $this->coordinator->requests );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_missing_package_update_capability_blocks_runner_request(): void {
		$_POST['ran_booster']                                      = array( 'action' => 'request-deployment-runner' );
		$GLOBALS['ran_booster_test_capabilities']['update_themes'] = false;
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'add_failure_message' )->with( self::isInstanceOf( \WP_Error::class ) );

		$this->dispatcher( $dashboard )->dispatch_post_requests();

		self::assertSame( 0, $this->coordinator->requests );
	}

	public function test_administrator_can_resolve_the_exact_needs_attention_attempt_with_the_stored_package_capability(): void {
		$database         = new AttemptRepositoryDatabase();
		$request          = new DeploymentRequest(
			'owner/example',
			'profile_123',
			true,
			'main',
			'example',
			null,
			DeploymentPolicy::MANUAL,
			null
		);
		$database->rows[] = array(
			'id'                      => 9,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'needs_attention',
			'mutation_started_at'     => '2026-07-26 09:00:00',
			'outcome_code'            => DeploymentOutcome::CODE_INTERRUPTED,
			'request_json'            => $request->to_json(),
			'created_at'              => '2026-07-26 09:00:00',
			'finished_at'             => '2026-07-26 09:01:00',
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
		$attempts         = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-07-26 09:02:00 UTC' ),
			database_lifecycle: $this->createStub( Database::class )
		);
		self::assertTrue( DeploymentAttempt::from_database( $database->rows[0] )->requires_operator_resolution() );
		$_GET                 = array(
			'page'    => 'ran-booster-plugins',
			'package' => 'example/example.php',
		);
		$_POST['ran_booster'] = array(
			'action'           => 'resolve-needs-attention',
			'attempt_id'       => '9',
			'correlation_id'   => str_repeat( 'a', 32 ),
			'confirm_reviewed' => '1',
			'package_type'     => 'theme',
		);
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );

		try {
			$this->dispatcher( $dashboard, attempts: $attempts )->dispatch_post_requests();
			self::fail( 'Successful Allow retry must redirect.' );
		} catch ( DebugCaptureRedirect $redirect ) {
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php', $redirect->url );
		}

		self::assertSame( array( 'manage_options', 'update_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( 'ran-booster-resolve-needs-attention' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertSame(
			array( 'deployment_retry_allowed' ),
			$GLOBALS['ran_booster_feedback_test']['meta'][7][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null
		);
		self::assertStringContainsString( "resolved_by = '7'", implode( "\n", $database->queries ) );
		self::assertSame( '7', $database->rows[0]['resolved_by'] );
		self::assertNotNull( $database->rows[0]['resolved_at'] );
	}

	public function test_allow_retry_without_matching_package_route_redirects_to_resolvable_activity_detail(): void {
		$database             = new AttemptRepositoryDatabase();
		$reference            = str_repeat( 'e', 32 );
		$request              = new DeploymentRequest( 'owner/example', 'profile_123', true, 'main', 'example', null, DeploymentPolicy::MANUAL, null );
		$database->rows[]     = array(
			'id'                      => 9,
			'correlation_id'          => $reference,
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'needs_attention',
			'mutation_started_at'     => '2026-07-26 09:00:00',
			'outcome_code'            => DeploymentOutcome::CODE_INTERRUPTED,
			'request_json'            => $request->to_json(),
			'created_at'              => '2026-07-26 09:00:00',
			'finished_at'             => '2026-07-26 09:01:00',
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
		$attempts             = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-07-26 09:02:00 UTC' ),
			database_lifecycle: $this->createStub( Database::class )
		);
		$_GET                 = array(
			'page'      => 'ran-booster',
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => '9',
			'reference' => $reference,
		);
		$_POST['ran_booster'] = array(
			'action'           => 'resolve-needs-attention',
			'attempt_id'       => '9',
			'correlation_id'   => $reference,
			'confirm_reviewed' => '1',
		);

		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), attempts: $attempts )->dispatch_post_requests();
			self::fail( 'Successful Allow retry fallback must redirect.' );
		} catch ( DebugCaptureRedirect $redirect ) {
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity&attempt=9&reference=' . $reference,
				$redirect->url
			);
			parse_str( explode( '?', $redirect->url, 2 )[1] ?? '', $redirect_query );
			$_GET   = $redirect_query;
			$detail = ( new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts ) )->activity();
			self::assertSame( 'detail', $detail['mode'] );
			self::assertInstanceOf( DeploymentAttempt::class, $detail['detail'] ?? null );
			self::assertSame( 9, $detail['detail']->get_id() );
			self::assertSame( $reference, $detail['detail']->get_correlation_id() );
		}
	}

	public function test_dispatcher_reconciles_only_the_confirmed_exact_running_attempt_through_the_coordinator(): void {
		$database       = new AttemptRepositoryDatabase();
		$database->rows = array( $this->running_attempt_row( 12, str_repeat( 'b', 32 ) ) );
		$attempts       = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-07-26 09:05:00 UTC' ),
			database_lifecycle: $this->createStub( Database::class )
		);
		$coordinator    = new DeploymentCoordinator(
			$attempts,
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			new ProviderRegistry(),
			new WordPressWorkerWakeup( $attempts ),
			'/tmp/ran-booster-operator-test-maintenance',
			$this->createStub( WordPressUpdaterLock::class )
		);
		$dashboard      = $this->createMock( Dashboard::class );
		$dashboard->expects( self::exactly( 2 ) )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $error ): bool => $error instanceof \WP_Error
						&& array(
							'feedback'   => 'deployment_reconcile_failed',
							'action'     => 'reconcile-deployment-worker',
							'attempt_id' => 12,
						) === $error->get_error_data()
				)
			);
		$dashboard->expects( self::never() )->method( 'add_message' );
		$request = array(
			'action'         => 'reconcile-deployment-worker',
			'attempt_id'     => '12',
			'correlation_id' => str_repeat( 'b', 32 ),
		);

		$_POST['ran_booster'] = $request;
		$this->dispatcher( $dashboard, attempts: $attempts, coordinator: $coordinator )->dispatch_post_requests();
		self::assertSame( 'running', $attempts->find_exact( 12 )?->get_state()->value );

		$_POST['ran_booster']                   = $request + array( 'confirm_stopped' => '1' );
		$_POST['ran_booster']['correlation_id'] = str_repeat( 'c', 32 );
		$this->dispatcher( $dashboard, attempts: $attempts, coordinator: $coordinator )->dispatch_post_requests();
		self::assertThat( $attempts->find_exact( 12 )->get_state()->value, self::identicalTo( 'running' ) );

		$_GET['attempt']      = '12';
		$_POST['ran_booster'] = $request + array( 'confirm_stopped' => '1' );
		$redirect_url         = '';
		try {
			$this->dispatcher( $dashboard, attempts: $attempts, coordinator: $coordinator )->dispatch_post_requests();
			self::fail( 'Successful reconcile must redirect.' );
		} catch ( DebugCaptureRedirect $redirect ) {
			$redirect_url = $redirect->url;
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity&attempt=12&reference=' . str_repeat( 'b', 32 ),
				$redirect_url
			);
		}
		self::assertSame(
			array( 'deployment_worker_reconciled' ),
			$GLOBALS['ran_booster_feedback_test']['meta'][7][ \RAN\Admin\Feedback\FeedbackFlash::USER_META_KEY ]['codes'] ?? null
		);

		$fresh = $attempts->find_exact( 12 );
		self::assertSame( str_repeat( 'b', 32 ), $fresh->get_correlation_id() );
		self::assertSame( 'failed', $fresh->get_state()->value );
		$outcome = $fresh->get_outcome();
		self::assertNotNull( $outcome );
		self::assertSame( DeploymentOutcome::CODE_WORKER_STOPPED, $outcome->get_code() );
		self::assertSame( array_fill( 0, 3, array( 'manage_options', 'update_plugins', 'update_themes' ) ), array_chunk( $GLOBALS['ran_booster_test_capability_checks'], 3 ) );
		self::assertSame( array_fill( 0, 3, 'ran-booster-reconcile-deployment-worker' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertStringContainsString( "WHERE id = 12 AND state = 'running'", implode( "\n", $database->queries ) );

		parse_str( explode( '?', $redirect_url, 2 )[1] ?? '', $redirect_query );
		$_GET   = $redirect_query;
		$detail = ( new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts ) )->activity();
		self::assertSame( 'detail', $detail['mode'] );
		self::assertInstanceOf( DeploymentAttempt::class, $detail['detail'] ?? null );
		self::assertSame( 12, $detail['detail']->get_id() );
		self::assertSame( str_repeat( 'b', 32 ), $detail['detail']->get_correlation_id() );
	}

	public function test_dispatcher_releases_only_the_confirmed_recorded_updater_lock(): void {
		$database          = new AttemptRepositoryDatabase();
		$previous_database = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The updater lock reads its row through this isolated fake.
		$GLOBALS['wpdb'] = $database;
		try {
			$lock      = new WordPressUpdaterLock();
			$token     = $lock->acquire();
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::exactly( 3 ) )->method( 'add_failure_message' );
			$dashboard->expects( self::once() )->method( 'add_message' )->with( 'The package lock was released.' );
			$other  = '1700000000.' . str_repeat( '9', 27 );
			$action = static fn ( string $lock_token ): string => 'ran-booster-release-updater-lock|' . $lock_token;
			// The nonce action the rendered Release form actually mints for a recorded owner's token.
			$minted = static function ( string $lock_token ): string {
				$updater_lock_owner = array(
					'token'      => $lock_token,
					'operation'  => 'package_operation',
					'started_at' => 1700000000,
				);
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/updater-lock-owner.php';
				if ( 1 !== preg_match( '/name="_wpnonce" value="(?:nonce-for-)?([^"]+)"/', (string) ob_get_clean(), $field ) ) {
					self::fail( 'The Release form minted no nonce.' );
				}
				return html_entity_decode( $field[1], ENT_QUOTES );
			};
			self::assertSame( $action( $token ), $minted( $token ) );
			$held = array();
			// Unconfirmed; another token posted with this token's nonce; another token with its own nonce; no package capability; then confirmed.
			foreach ( array(
				array( $token, $token, false ),
				array( $other, $token, true ),
				array( $other, $other, true ),
				array( $token, $token, true ),
				array( $token, $token, true ),
			) as $case => list( $posted, $form, $confirmed ) ) {
				$GLOBALS['ran_booster_test_capabilities']['update_themes'] = 3 !== $case;
				$_POST['_wpnonce']    = $minted( $form );
				$_POST['ran_booster'] = array(
					'action'     => 'release-updater-lock',
					'lock_token' => $posted,
				) + ( $confirmed ? array( 'confirm_stopped' => '1' ) : array() );
				// WordPress verifies a nonce only against the action it was minted for.
				$GLOBALS['ran_booster_test_nonce_valid'] = $minted( $form ) === $action( $posted );
				try {
					$this->dispatcher( $dashboard, lock: $lock )->dispatch_post_requests();
					self::assertNotSame( 1, $case, 'A nonce minted for another token was accepted.' );
				} catch ( \RuntimeException $failure ) {
					self::assertSame( array( 1, 'Invalid nonce.' ), array( $case, $failure->getMessage() ) );
				}
				self::assertSame( $action( $posted ), end( $GLOBALS['ran_booster_test_nonce_checks'] ) );
				$held[] = $database->option_rows['auto_updater.lock'] ?? null;
			}
			self::assertSame( array( $token, $token, $token, $token, null ), $held );
			self::assertArrayNotHasKey( WordPressUpdaterLock::OWNER_OPTION, $database->option_rows );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary replaced above.
			$GLOBALS['wpdb'] = $previous_database;
		}
	}

	private function dispatcher(
		Dashboard $dashboard,
		?TemporaryDebugCapture $capture = null,
		?DeploymentAttemptRepository $attempts = null,
		?DeploymentCoordinator $coordinator = null,
		?WordPressUpdaterLock $lock = null
	): Dispatcher {
		$providers = new ProviderRegistry();
		$plugins   = new class() extends PluginRepository { public function __construct() {} };
		$themes    = new class() extends ThemeRepository { public function __construct() {} };

		$coordinator ??= $this->coordinator;

		return new DebugCaptureTestDispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$lock ?? $this->createStub( WordPressUpdaterLock::class ),
			$coordinator,
			null,
			null,
			$capture,
			deployment_attempts: $attempts
		);
	}

	/** @return array<string, mixed> */
	private function running_attempt_row( int $id, string $correlation_id ): array {
		$request = new DeploymentRequest( 'owner/example', 'profile_123', true, 'main', 'example', null, DeploymentPolicy::MANUAL, null );

		return array(
			'id'                      => $id,
			'correlation_id'          => $correlation_id,
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'running',
			'mutation_started_at'     => null,
			'outcome_code'            => null,
			'request_json'            => $request->to_json(),
			'created_at'              => '2026-07-26 09:00:00',
			'finished_at'             => null,
		);
	}

	private function htmx_dispatcher( Dashboard $dashboard, TemporaryDebugCapture $capture ): HtmxDebugCaptureTestDispatcher {
		$providers = new ProviderRegistry();
		$plugins   = new class() extends PluginRepository { public function __construct() {} };
		$themes    = new class() extends ThemeRepository { public function __construct() {} };

		return new HtmxDebugCaptureTestDispatcher(
			$dashboard,
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$this->createStub( WordPressUpdaterLock::class ),
			$this->coordinator,
			null,
			null,
			$capture
		);
	}

	private function capture(): TemporaryDebugCapture {
		$directory = sys_get_temp_dir() . '/ran-booster-dispatcher-capture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable focused fixture setup.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$this->capture_directories[] = $directory;

		return new TemporaryDebugCapture( $directory . '/secrets.json' );
	}

	private function dispatch_capture_operation( TemporaryDebugCapture $capture, string $operation ): string {
		$_POST['ran_booster'] = array(
			'action'    => 'manage-debug-capture',
			'operation' => $operation,
		);

		try {
			$this->dispatcher( $this->createStub( Dashboard::class ), $capture )->dispatch_post_requests();
			self::fail( 'A successful capture operation must redirect.' );
		} catch ( DebugCaptureRedirect $redirect ) {
			return $redirect->url;
		}
	}
}


// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused redirect and coordinator spies.
final class DebugCaptureRedirect extends \RuntimeException {
	public function __construct( public readonly string $url ) {
		parent::__construct( 'Redirected.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused redirect and coordinator spies.
class DebugCaptureTestDispatcher extends Dispatcher {
	protected function redirect_to( string $url ): never {
		// The test spy preserves the fixed redirect URL for assertions.
		throw new DebugCaptureRedirect( $url );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused redirect and coordinator spies.
final class HtmxDebugCaptureResponse extends \RuntimeException {
	public function __construct(
		public readonly ?string $toast_message,
		public readonly ?string $error,
		public readonly int $status
	) {
		parent::__construct( 'HTMX response sent.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused redirect and coordinator spies.
final class HtmxDiagnosticsResponse extends \RuntimeException {
	public function __construct( public readonly bool $succeeded ) {
		parent::__construct( 'HTMX diagnostics response sent.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused redirect and coordinator spies.
final class HtmxDebugCaptureTestDispatcher extends DebugCaptureTestDispatcher {
	protected function respond_to_htmx_debug_capture( ?string $message, ?string $error, int $status ): never {
		// The test spy captures fixed method arguments without output.
		throw new HtmxDebugCaptureResponse( $message, $error, $status );
	}

	protected function respond_to_htmx_diagnostics( bool $succeeded ): never {
		// The test spy captures a fixed method argument without output.
		throw new HtmxDiagnosticsResponse( $succeeded );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused redirect and coordinator spies.
final class OperatorDispatcherCoordinator extends DeploymentCoordinator {
	public int $requests         = 0;
	public string $runner_status = 'scheduled';
	public function __construct() {}
	public function request_runner(): string {
		++$this->requests;

		return $this->runner_status;
	}
}
