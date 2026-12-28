<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Support/NonceFieldHttpFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\NonceField;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Dispatcher;
use RAN\Logging\TemporaryDebugCapture;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\HtmxResponseCapture;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;

/**
 * Verifies Dispatcher capability, nonce, redirect, flash, logging, and HTMX boundaries for operator actions.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OperatorActionDispatcherTest extends TestCase {
	use AssertsMarkupStrings;
	use CapturesBoosterLog;

	private const SUPPORT_REPORT_ROUTE    = array(
		'page'  => 'ran-booster',
		'tab'   => 'troubleshooting',
		'panel' => 'support-report',
	);
	private const ACTIVITY_URL            = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity';
	private const MISSING_CAPTURE_SIDECAR = '/missing/private-canary/secrets.json';
	private const EXPIRED_SESSION_MESSAGE = 'Your session expired. Reload the page and try again.';

	private OperatorDispatcherCoordinator $coordinator;

	/** @var list<string> */
	private array $capture_directories = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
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

	/** @return list<array{array<string, mixed>, array<string, mixed>}> */
	public static function invalid_report_requests(): array {
		$valid_payload = array( 'action' => 'generate-support-report' );

		return array(
			array( $valid_payload + array( 'results' => 'forged' ), self::SUPPORT_REPORT_ROUTE ),
			array( $valid_payload + array( 'extra' => array() ), self::SUPPORT_REPORT_ROUTE ),
			array( $valid_payload, array_merge( self::SUPPORT_REPORT_ROUTE, array( 'panel' => 'diagnostics' ) ) ),
			array( $valid_payload, array_merge( self::SUPPORT_REPORT_ROUTE, array( 'page' => array( 'ran-booster' ) ) ) ),
			array( $valid_payload, array_merge( self::SUPPORT_REPORT_ROUTE, array( 'tab' => 'gh' ) ) ),
		);
	}

	/**
	 * @param array<string, mixed> $payload Request payload.
	 * @param array<string, mixed> $route   Route query.
	 */
	#[DataProvider( 'invalid_report_requests' )]
	public function test_report_rejects_forged_payload_and_wrong_route( array $payload, array $route ): void {
		$_GET                 = $route;
		$_POST['ran_booster'] = $payload;
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_generate_support_report' );

		$exception = self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( $dashboard ), 'Invalid request must be rejected.' );

		self::assertStringContainsString( 'Invalid diagnostic report request', $exception->getMessage() );
		self::assert_guard_checks( array( 'manage_options' ), array( 'ran-booster-generate-support-report' ) );
	}

	public function test_report_action_requires_fixed_capability_and_nonce(): void {
		$_GET                 = self::SUPPORT_REPORT_ROUTE;
		$_POST['ran_booster'] = array( 'action' => 'generate-support-report' );
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'post_generate_support_report' );

		$this->dispatcher( $dashboard )->dispatch_post_requests();

		self::assert_guard_checks( array( 'manage_options' ), array( 'ran-booster-generate-support-report' ) );
	}

	public function test_administrator_can_start_stop_and_delete_debug_capture_with_one_protected_action(): void {
		$capture           = $this->capture();
		$expected_redirect = null;

		foreach ( array(
			array( 'start', 'active', 'debug_capture_started' ),
			array( 'stop', 'retained', 'debug_capture_stopped' ),
			array( 'delete', 'inactive', 'debug_capture_deleted' ),
		) as list( $operation, $expected_state, $expected_flash ) ) {
			$_POST['ran_booster'] = self::debug_capture_payload( $operation );
			$redirect             = $this->dispatch_redirect( $this->dispatcher( capture: $capture ), 'A successful capture operation must redirect.' );
			self::assertSame( $expected_state, $capture->snapshot()['state'] );
			if ( null === $expected_redirect ) {
				$expected_redirect = $redirect;
				self::assertStringContainsString( 'panel=logging', $expected_redirect );
			} else {
				self::assertSame( $expected_redirect, $redirect );
			}
			self::assertSame( array( $expected_flash ), self::flash_codes() );
		}

		self::assert_guard_checks( array_fill( 0, 3, 'manage_options' ), array_fill( 0, 3, 'ran-booster-manage-debug-capture' ) );
	}

	public function test_debug_capture_rejects_invalid_operations_after_capability_and_nonce_checks(): void {
		$capture              = $this->capture();
		$_POST['ran_booster'] = self::debug_capture_payload( 'export' );

		$this->dispatcher( capture: $capture )->dispatch_post_requests();

		self::assertSame( 'inactive', $capture->snapshot()['state'] );
		self::assert_guard_checks( array( 'manage_options' ), array( 'ran-booster-manage-debug-capture' ) );
	}

	public function test_debug_capture_requires_post_capability_and_nonce(): void {
		$capture              = $this->capture();
		$_POST['ran_booster'] = self::debug_capture_payload( 'start' );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->dispatcher( capture: $capture )->dispatch_post_requests();
		self::assertSame( 'inactive', $capture->snapshot()['state'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		$_SERVER['REQUEST_METHOD']                                  = 'POST';
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( capture: $capture ), 'A missing capability must terminate the request.' );
		self::assertSame( 'inactive', $capture->snapshot()['state'] );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_nonce_valid']                    = false;
		self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( capture: $capture ), 'An invalid nonce must terminate the request.' );
		self::assertThat( $capture->snapshot()['state'], self::identicalTo( 'inactive' ) );
	}

	public function test_debug_capture_filesystem_failure_uses_ageneric_admin_error(): void {
		$capture   = new TemporaryDebugCapture( self::MISSING_CAPTURE_SIDECAR );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'add_failure_message' )
			->with(
				self::callback(
					static fn ( mixed $message ): bool => $message instanceof \WP_Error
						&& 'ran_booster_debug_capture_unavailable' === $message->get_error_code()
						&& array( 'feedback' => 'debug_capture_failed' ) === $message->get_error_data()
						&& ! str_contains( $message->get_error_message(), 'private-canary' )
				)
			);
		$_POST['ran_booster'] = self::debug_capture_payload( 'start' );

		$this->dispatcher( $dashboard, $capture )->dispatch_post_requests();
	}

	/** @return iterable<string, array{bool, string, string, string}> */
	public static function htmx_debug_capture_success_cases(): iterable {
		yield 'start' => array( false, 'start', 'active', 'Temporary logging capture started.' );
		yield 'stop' => array( true, 'stop', 'retained', 'Temporary logging capture stopped.' );
	}

	#[DataProvider( 'htmx_debug_capture_success_cases' )]
	public function test_htmx_debug_capture_start_and_stop_return_region_and_success_event_without_redirect(
		bool $prestart,
		string $operation,
		string $expected_state,
		string $expected_toast
	): void {
		$capture = $this->capture();
		if ( $prestart ) {
			$capture->start();
		}

		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$this->set_htmx_request( 'ran-booster-manage-debug-capture', self::debug_capture_payload( $operation ) );

		$response = self::assert_dispatch_throws( HtmxDebugCaptureResponse::class, $this->dispatcher( $dashboard, $capture ), 'An HTMX capture response must end after rendering its bounded region.' );

		self::assertSame( $expected_state, $capture->snapshot()['state'] );
		self::assertSame( $expected_toast, $response->toast_message );
		self::assertNull( $response->error );
		self::assertSame( 200, $response->status );
	}

	public function test_htmx_debug_capture_failure_keeps_aredacted_local_error_without_asuccess_event(): void {
		$capture   = new TemporaryDebugCapture( self::MISSING_CAPTURE_SIDECAR );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$this->set_htmx_request( 'ran-booster-manage-debug-capture', self::debug_capture_payload( 'start' ) );

		$response = self::assert_dispatch_throws( HtmxDebugCaptureResponse::class, $this->dispatcher( $dashboard, $capture ), 'An HTMX capture failure must end after rendering its bounded region.' );

		self::assertNull( $response->toast_message );
		self::assertSame( 'Booster could not update the temporary logging capture. No deployment was interrupted.', $response->error );
		self::assertStringNotContainsString( 'private-canary', $response->error );
		self::assertSame( 500, $response->status );
	}

	public function test_htmx_debug_capture_failure_logs_exception_once_and_non_htmx_does_not_double_log(): void {
		$capture = new TemporaryDebugCapture( self::MISSING_CAPTURE_SIDECAR );

		$this->start_log_capture();
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$this->set_htmx_request( 'ran-booster-manage-debug-capture', self::debug_capture_payload( 'start' ) );

		$response = self::assert_dispatch_throws( HtmxDebugCaptureResponse::class, $this->dispatcher( $dashboard, $capture ), 'An HTMX capture failure must end after rendering its bounded region.' );
		self::assertSame( 500, $response->status );

		$htmx_lines = $this->captured_log_lines();
		$this->stop_log_capture();

		self::assertCount( 1, $htmx_lines );
		self::assert_contains_all(
			$htmx_lines[0],
			array(
				'[ran-booster] debug capture update failed',
				'"diagnostic_id":"ran_booster_debug_capture_unavailable"',
				'"event":"debug_capture_failed"',
				'"operation":"start"',
				'"source":"admin"',
				'"step":"debug_capture"',
				'"exception_class":"RuntimeException"',
				'"exception_code":"0"',
			)
		);
		self::assertStringNotContainsString( 'private-canary', $htmx_lines[0] );

		unset( $_SERVER['HTTP_HX_REQUEST'] );
		$this->start_log_capture();
		$providers      = new ProviderRegistry();
		$real_dashboard = new Dashboard(
			$this->createStub( Database::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( Booster::class ),
			$this->createStub( ThemeRepository::class ),
			new ProviderSettingsPresenter( $providers, new SecretsFile( null, array() ), new CredentialUsageReader() ),
			new TroubleshootingService( $this->createStub( LocalTroubleshootingService::class ), $providers )
		);

		$this->dispatcher( $real_dashboard, $capture )->dispatch_post_requests();

		$non_htmx_lines = $this->captured_log_lines();
		$this->stop_log_capture();

		self::assertCount( 1, $non_htmx_lines, 'Non-HTMX failure must log once through Dashboard::add_failure_message() without double-logging.' );
		self::assert_contains_all(
			$non_htmx_lines[0],
			array(
				'[ran-booster] admin error notice emitted',
				'"diagnostic_id":"ran_booster_debug_capture_unavailable"',
				'"operation":"start"',
				'"step":"debug_capture"',
				'"exception_class":"RuntimeException"',
			)
		);
		self::assertStringNotContainsString( 'private-canary', $non_htmx_lines[0] );
	}

	/** @return iterable<string, array{bool}> */
	public static function htmx_diagnostics_cases(): iterable {
		yield 'all checks pass' => array( true );
		yield 'partial result stays persistent' => array( false );
	}

	#[DataProvider( 'htmx_diagnostics_cases' )]
	public function test_htmx_diagnostics_refreshes_panel_and_only_toasts_an_all_pass_result( bool $succeeded ): void {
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
		$dashboard->expects( self::once() )->method( 'troubleshooting_succeeded' )->willReturn( $succeeded );
		$this->set_htmx_request(
			'ran-booster-run-troubleshooting',
			array(
				'action'   => 'run-troubleshooting',
				'provider' => 'gh',
			)
		);

		$response = self::assert_dispatch_throws( HtmxDiagnosticsResponse::class, $this->dispatcher( $dashboard, $this->capture() ), 'An HTMX diagnostics response must end after rendering its bounded region.' );

		self::assertSame( $succeeded, $response->succeeded );
	}

	public function test_htmx_expired_nonce_and_capability_refusal_for_dispatcher_and_deployment_actions(): void {
		// Direct check of the shared HTMX expired-nonce responder format read by ran-booster-enhanced-mutations.js.
		$direct = HtmxResponseCapture::capture(
			static function (): void {
				NonceField::respond_htmx_expired( self::EXPIRED_SESSION_MESSAGE, 'ran-booster-debug-capture-error' );
			}
		);
		self::assertTrue( $direct->terminated );
		self::assertSame( 422, $direct->status );
		self::assertSame(
			array(
				'HX-Retarget' => '#ran-booster-debug-capture-error',
				'HX-Reselect' => 'unset',
				'HX-Reswap'   => 'outerHTML',
			),
			$direct->header_map
		);
		self::assert_contains_all(
			$direct->body,
			array(
				'id="ran-booster-debug-capture-error"',
				'data-ran-booster-admin-mutation-error',
				'<p data-ran-booster-ui-notice-primary>' . self::EXPIRED_SESSION_MESSAGE . '</p>',
			)
		);

		// Expired nonce over HTMX across Dispatcher (debug capture, troubleshooting) and DeploymentAdminController.
		foreach ( array(
			array( self::debug_capture_payload( 'start' ), 'ran-booster-debug-capture-error' ),
			array(
				array(
					'action'   => 'run-troubleshooting',
					'provider' => 'gh',
				),
				'ran-booster-troubleshooting-diagnostics-error',
			),
			array( array( 'action' => 'request-deployment-runner' ), 'ran-booster-package-mutation-error' ),
		) as list( $request, $region ) ) {
			$_SERVER['HTTP_HX_REQUEST']               = 'true';
			$_POST['_wpnonce']                        = 'expired-nonce';
			$_POST['ran_booster']                     = $request;
			$GLOBALS['ran_booster_test_capabilities'] = array();
			$GLOBALS['ran_booster_test_nonce_checks'] = array();

			$captured = HtmxResponseCapture::capture(
				function (): void {
					$this->dispatcher( capture: $this->capture() )->dispatch_post_requests();
				}
			);
			self::assertTrue( $captured->terminated, 'An expired HTMX nonce must terminate via the shared expired-session responder.' );
			self::assertSame( 422, $captured->status );
			self::assertSame( '#' . $region, $captured->header( 'HX-Retarget' ) );
			self::assertStringContainsString( self::EXPIRED_SESSION_MESSAGE, $captured->body );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

			// Capability failure over HTMX keeps its permission denial and never shows the expired-session message.
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			$denied                                   = self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( capture: $this->capture() ), 'A capability failure must terminate before nonce verification.' );
			self::assertStringNotContainsString( 'Your session expired', $denied->getMessage() );
			self::assertStringContainsString( 'do not have sufficient permissions', $denied->getMessage() );
		}
	}

	/** @return iterable<string, array{string, string}> */
	public static function runner_status_flash_cases(): iterable {
		yield 'scheduled' => array( 'scheduled', 'deployment_runner_requested' );
		yield 'already scheduled' => array( 'already_scheduled', 'deployment_runner_already_scheduled' );
		yield 'not required' => array( 'not_required', 'deployment_runner_not_required' );
		yield 'spawn failed' => array( 'spawn_failed', 'deployment_runner_spawn_failed' );
	}

	#[DataProvider( 'runner_status_flash_cases' )]
	public function test_administrator_can_request_the_one_shot_runner_with_action_nonce( string $status, string $flash ): void {
		$this->coordinator->runner_status = $status;
		$_POST['ran_booster']             = array( 'action' => 'request-deployment-runner' );
		$dashboard                        = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );

		self::assertSame( self::ACTIVITY_URL, $this->dispatch_redirect( $this->dispatcher( $dashboard ), 'Successful runner request must redirect.' ) );
		self::assertSame( 1, $this->coordinator->requests );
		self::assert_guard_checks( array( 'manage_options', 'update_plugins', 'update_themes' ), array( 'ran-booster-request-deployment-runner' ) );
		self::assertSame( array( $flash ), self::flash_codes() );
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

		self::assertSame(
			self::ACTIVITY_URL
			. '&activity_provider=gh'
			. '&activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'example/example.php' ) ) )
			. '&before=' . rawurlencode( $cursor ),
			$this->dispatch_redirect( $this->dispatcher(), 'Successful runner request must redirect.' )
		);

		// Invalid filter values are dropped rather than echoed into the redirect URL.
		$_GET = array(
			'activity_provider' => 'bad provider!',
			'activity_package'  => 'not-json',
			'before'            => 'v1|invalid',
		);
		self::assertSame( self::ACTIVITY_URL, $this->dispatch_redirect( $this->dispatcher(), 'Successful runner request must redirect.' ) );

		// Reconcile from the Activity list preserves validated filters too.
		list( , $attempts )   = $this->attempt_store( array( $this->attempt_row( 15, str_repeat( 'd', 32 ) ) ), '2026-07-26 09:05:00 UTC' );
		$coordinator          = $this->deployment_coordinator( $attempts );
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

		self::assertSame(
			self::ACTIVITY_URL . '&activity_provider=system%3Acore&activity_package=non-package',
			$this->dispatch_redirect( $this->dispatcher( attempts: $attempts, coordinator: $coordinator ), 'Successful reconcile must redirect.' )
		);
	}

	public function test_invalid_nonce_blocks_runner_request(): void {
		$_POST['ran_booster']                    = array( 'action' => 'request-deployment-runner' );
		$GLOBALS['ran_booster_test_nonce_valid'] = false;

		self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher() );
		self::assertSame( 0, $this->coordinator->requests );
	}

	public function test_get_cannot_request_runner(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST['ran_booster']      = array( 'action' => 'request-deployment-runner' );

		$this->dispatcher()->dispatch_post_requests();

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
		$reference                   = str_repeat( 'a', 32 );
		list( $database, $attempts ) = $this->attempt_store( array( $this->needs_attention_attempt_row( 9, $reference ) ), '2026-07-26 09:02:00 UTC' );
		self::assertTrue( DeploymentAttempt::from_database( $database->rows[0] )->requires_operator_resolution() );

		$_GET                 = array(
			'page'    => 'ran-booster-plugins',
			'package' => 'example/example.php',
		);
		$_POST['ran_booster'] = array(
			'action'           => 'resolve-needs-attention',
			'attempt_id'       => '9',
			'correlation_id'   => $reference,
			'confirm_reviewed' => '1',
			'package_type'     => 'theme',
		);
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );

		$redirect_url = $this->dispatch_redirect( $this->dispatcher( $dashboard, attempts: $attempts ), 'Successful Allow retry must redirect.' );

		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php', $redirect_url );
		self::assert_guard_checks( array( 'manage_options', 'update_plugins' ), array( 'ran-booster-resolve-needs-attention' ) );
		self::assertSame( array( 'deployment_retry_allowed' ), self::flash_codes() );
		self::assertStringContainsString( "resolved_by = '7'", implode( "\n", $database->queries ) );
		self::assertSame( '7', $database->rows[0]['resolved_by'] );
		self::assertNotNull( $database->rows[0]['resolved_at'] );
	}

	public function test_allow_retry_without_matching_package_route_redirects_to_resolvable_activity_detail(): void {
		$reference            = str_repeat( 'e', 32 );
		list( , $attempts )   = $this->attempt_store( array( $this->needs_attention_attempt_row( 9, $reference ) ), '2026-07-26 09:02:00 UTC' );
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

		$redirect_url = $this->dispatch_redirect( $this->dispatcher( attempts: $attempts ), 'Successful Allow retry fallback must redirect.' );

		self::assertSame( self::ACTIVITY_URL . '&attempt=9&reference=' . $reference, $redirect_url );
		self::assert_activity_detail_redirect( $redirect_url, $attempts, 9, $reference );
	}

	public function test_dispatcher_reconciles_only_the_confirmed_exact_running_attempt_through_the_coordinator(): void {
		$reference                   = str_repeat( 'b', 32 );
		list( $database, $attempts ) = $this->attempt_store( array( $this->attempt_row( 12, $reference ) ), '2026-07-26 09:05:00 UTC' );
		$coordinator                 = $this->deployment_coordinator( $attempts );
		$dashboard                   = $this->createMock( Dashboard::class );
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
			'correlation_id' => $reference,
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
		$redirect_url         = $this->dispatch_redirect( $this->dispatcher( $dashboard, attempts: $attempts, coordinator: $coordinator ), 'Successful reconcile must redirect.' );
		self::assertSame( self::ACTIVITY_URL . '&attempt=12&reference=' . $reference, $redirect_url );
		self::assertSame( array( 'deployment_worker_reconciled' ), self::flash_codes() );

		$fresh = $attempts->find_exact( 12 );
		self::assertSame( $reference, $fresh->get_correlation_id() );
		self::assertSame( 'failed', $fresh->get_state()->value );
		$outcome = $fresh->get_outcome();
		self::assertNotNull( $outcome );
		self::assertSame( DeploymentOutcome::CODE_WORKER_STOPPED, $outcome->get_code() );
		self::assertSame( array_fill( 0, 3, array( 'manage_options', 'update_plugins', 'update_themes' ) ), array_chunk( $GLOBALS['ran_booster_test_capability_checks'], 3 ) );
		self::assertSame( array_fill( 0, 3, 'ran-booster-reconcile-deployment-worker' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertStringContainsString( "WHERE id = 12 AND state = 'running'", implode( "\n", $database->queries ) );
		self::assert_activity_detail_redirect( $redirect_url, $attempts, 12, $reference );
	}

	public function test_deployment_actions_reject_non_canonical_and_overflowing_attempt_ids_without_warnings(): void {
		$reference          = str_repeat( 'b', 32 );
		list( , $attempts ) = $this->attempt_store( array(), '2026-07-26 09:05:00 UTC' );
		$coordinator        = $this->deployment_coordinator( $attempts );
		$warnings           = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Assert overflowing attempt IDs emit zero PHP runtime warnings even without --fail-on-warning.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = $severity . ':' . $message;
				return true;
			}
		);
		try {
			foreach ( array(
				'overflow PHP_INT_MAX + 1' => array( '9223372036854775808', null ),
				'overflow 19 nines'        => array( '9999999999999999999', null ),
				'zero'                     => array( '0', null ),
				'leading zero'             => array( '01', null ),
				'double zero'              => array( '00', null ),
				'whitespace padded'        => array( ' 5 ', null ),
				'plus signed'              => array( '+5', null ),
				'negative zero'            => array( '-0', null ),
				'boolean true'             => array( true, null ),
				'PHP_INT_MAX boundary'     => array( (string) PHP_INT_MAX, PHP_INT_MAX ),
			) as $label => list( $raw_attempt_id, $expected_error_id ) ) {
				foreach ( array(
					array( 'reconcile-deployment-worker', 'deployment_reconcile_failed', 'confirm_stopped' ),
					array( 'resolve-needs-attention', 'deployment_retry_failed', 'confirm_reviewed' ),
				) as list( $action, $feedback, $confirm_key ) ) {
					$dashboard = $this->createMock( Dashboard::class );
					$dashboard->expects( self::never() )->method( 'add_message' );
					$dashboard->expects( self::once() )
						->method( 'add_failure_message' )
						->with(
							self::callback(
								static fn ( mixed $error ): bool => $error instanceof \WP_Error
									&& array(
										'feedback'   => $feedback,
										'action'     => $action,
										'attempt_id' => $expected_error_id,
									) === $error->get_error_data()
							)
						);
					$_POST['ran_booster'] = array(
						'action'         => $action,
						'attempt_id'     => $raw_attempt_id,
						'correlation_id' => $reference,
						$confirm_key     => '1',
					);

					$this->dispatcher( $dashboard, attempts: $attempts, coordinator: $coordinator )->dispatch_post_requests();
				}
			}
		} finally {
			restore_error_handler();
		}
		self::assertSame( array(), $warnings );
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
				$field   = array();
				$matched = preg_match( '/name="_wpnonce" value="(?:nonce-for-)?([^"]+)"/', (string) ob_get_clean(), $field );
				self::assertSame( 1, $matched, 'The Release form minted no nonce.' );
				$nonce = $field[1] ?? null;
				self::assertIsString( $nonce, 'The Release form minted no nonce.' );

				return html_entity_decode( $nonce, ENT_QUOTES );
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

				if ( 1 === $case ) {
					$failure = self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( $dashboard, lock: $lock ), 'A nonce minted for another token was accepted.' );
					self::assertSame( 'Invalid nonce.', $failure->getMessage() );
				} else {
					$this->dispatcher( $dashboard, lock: $lock )->dispatch_post_requests();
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

	/**
	 * Dispatches POST requests and asserts an exact $expected_class throwable without swallowing PHPUnit failures.
	 *
	 * @template T of \Throwable
	 * @param class-string<T> $expected_class
	 * @return T
	 */
	private static function assert_dispatch_throws( string $expected_class, Dispatcher $dispatcher, string $failure_message = '' ): \Throwable {
		$caught = null;
		try {
			$dispatcher->dispatch_post_requests();
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught, $failure_message );
		self::assertSame( $expected_class, $caught::class, $failure_message );

		return $caught;
	}

	/**
	 * @param list<string> $capabilities
	 * @param list<string> $nonces
	 */
	private static function assert_guard_checks( array $capabilities, array $nonces ): void {
		self::assertSame( $capabilities, $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( $nonces, $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	private static function flash_codes(): mixed {
		return $GLOBALS['ran_booster_feedback_test']['meta'][7][ FeedbackFlash::USER_META_KEY ]['codes'] ?? null;
	}

	/** @return array{action: string, operation: string} */
	private static function debug_capture_payload( string $operation ): array {
		return array(
			'action'    => 'manage-debug-capture',
			'operation' => $operation,
		);
	}

	private static function assert_activity_detail_redirect(
		string $redirect_url,
		DeploymentAttemptRepository $attempts,
		int $attempt_id,
		string $correlation_id
	): void {
		parse_str( explode( '?', $redirect_url, 2 )[1] ?? '', $redirect_query );
		$_GET   = $redirect_query;
		$detail = ( new DeploymentAdminPresenter( attempts: $attempts ) )->activity();

		self::assertSame( 'detail', $detail['mode'] );
		self::assertInstanceOf( DeploymentAttempt::class, $detail['detail'] ?? null );
		self::assertSame( $attempt_id, $detail['detail']->get_id() );
		self::assertSame( $correlation_id, $detail['detail']->get_correlation_id() );
	}

	/** @param array<string, mixed> $payload */
	private function set_htmx_request( string $nonce_action, array $payload ): void {
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( $nonce_action );
		$_POST['ran_booster']       = $payload;
	}

	private function dispatch_redirect( Dispatcher $dispatcher, string $failure_message ): string {
		return self::assert_dispatch_throws( DebugCaptureRedirect::class, $dispatcher, $failure_message )->url;
	}

	private function dispatcher(
		?Dashboard $dashboard = null,
		?TemporaryDebugCapture $capture = null,
		?DeploymentAttemptRepository $attempts = null,
		?DeploymentCoordinator $coordinator = null,
		?WordPressUpdaterLock $lock = null
	): OperatorActionTestDispatcher {
		$providers = new ProviderRegistry();
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );

		return new OperatorActionTestDispatcher(
			$dashboard ?? $this->createStub( Dashboard::class ),
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$lock ?? $this->createStub( WordPressUpdaterLock::class ),
			$coordinator ?? $this->coordinator,
			null,
			null,
			$capture,
			deployment_attempts: $attempts
		);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return array{0: AttemptRepositoryDatabase, 1: DeploymentAttemptRepository}
	 */
	private function attempt_store( array $rows, string $now ): array {
		$database       = new AttemptRepositoryDatabase();
		$database->rows = $rows;
		$attempts       = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( $now ),
			database_lifecycle: $this->createStub( Database::class )
		);

		return array( $database, $attempts );
	}

	private function deployment_coordinator( DeploymentAttemptRepository $attempts ): DeploymentCoordinator {
		return new DeploymentCoordinator(
			$attempts,
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			new ProviderRegistry(),
			new WordPressWorkerWakeup( $attempts ),
			'/tmp/ran-booster-operator-test-maintenance',
			$this->createStub( WordPressUpdaterLock::class )
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function attempt_row( int $id, string $correlation_id, array $overrides = array() ): array {
		$request = new DeploymentRequest( 'owner/example', 'profile_123', true, 'main', 'example', null, DeploymentPolicy::MANUAL, null );

		return array_merge(
			array(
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
			),
			$overrides
		);
	}

	/** @return array<string, mixed> */
	private function needs_attention_attempt_row( int $id, string $correlation_id ): array {
		return $this->attempt_row(
			$id,
			$correlation_id,
			array(
				'state'               => 'needs_attention',
				'mutation_started_at' => '2026-07-26 09:00:00',
				'outcome_code'        => DeploymentOutcome::CODE_INTERRUPTED,
				'finished_at'         => '2026-07-26 09:01:00',
				'resolved_at'         => null,
				'resolved_by'         => null,
			)
		);
	}

	private function capture(): TemporaryDebugCapture {
		$directory = sys_get_temp_dir() . '/ran-booster-dispatcher-capture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable focused fixture setup.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$this->capture_directories[] = $directory;

		return new TemporaryDebugCapture( $directory . '/secrets.json' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused redirect and coordinator spies.
final class DebugCaptureRedirect extends \RuntimeException {
	public function __construct( public readonly string $url ) {
		parent::__construct( 'Redirected.' );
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
final class OperatorActionTestDispatcher extends Dispatcher {
	protected function redirect_to( string $url ): never {
		// The test spy preserves the fixed redirect URL for assertions.
		throw new DebugCaptureRedirect( $url );
	}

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
