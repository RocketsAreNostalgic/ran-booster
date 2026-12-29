<?php
/**
 * Unit tests for Dispatcher capability, nonce, redirect, flash, logging, and HTMX boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Support/NonceFieldHttpFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\AssertionFailedError;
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
use RAN\Tests\Support\AssertsNoPhpWarnings;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\HtmxResponseCapture;
use RAN\Tests\Support\TempDirectoryTrait;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;

/** Verifies Dispatcher capability, nonce, redirect, flash, logging, and HTMX boundaries for operator actions. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OperatorActionDispatcherTest extends TestCase {
	use AssertsMarkupStrings;
	use AssertsNoPhpWarnings;
	use CapturesBoosterLog;
	use TempDirectoryTrait;

	private const SUPPORT_REPORT_ROUTE    = array(
		'page'  => 'ran-booster',
		'tab'   => 'troubleshooting',
		'panel' => 'support-report',
	);
	private const ACTIVITY_URL            = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity';
	private const MISSING_CAPTURE_SIDECAR = '/missing/private-canary/secrets.json';
	private const EXPIRED_SESSION_MESSAGE = 'Your session expired. Reload the page and try again.';

	private OperatorDispatcherCoordinator $coordinator;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->reset_dispatch_state();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'], $GLOBALS['ran_booster_test_capability_checks'], $GLOBALS['ran_booster_test_nonce_checks'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_nonce_valid'], $GLOBALS['ran_booster_feedback_test'] );
	}

	public function test_support_report_validates_payload_route_capability_and_nonce(): void {
		$valid = array( 'action' => 'generate-support-report' );
		foreach ( array(
			'forged results' => array( $valid + array( 'results' => 'forged' ), self::SUPPORT_REPORT_ROUTE ),
			'extra field'    => array( $valid + array( 'extra' => array() ), self::SUPPORT_REPORT_ROUTE ),
			'wrong panel'    => array( $valid, array( 'panel' => 'diagnostics' ) + self::SUPPORT_REPORT_ROUTE ),
			'array page'     => array( $valid, array( 'page' => array( 'ran-booster' ) ) + self::SUPPORT_REPORT_ROUTE ),
			'wrong tab'      => array( $valid, array( 'tab' => 'gh' ) + self::SUPPORT_REPORT_ROUTE ),
		) as $case => [ $payload, $route ] ) {
			$this->reset_dispatch_state();
			$_GET                 = $route;
			$_POST['ran_booster'] = $payload;
			$dashboard            = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'post_generate_support_report' );

			$exception = self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( $dashboard ), $case );
			self::assertStringContainsString( 'Invalid diagnostic report request', $exception->getMessage(), $case );
			self::assert_guard_checks( array( 'manage_options' ), array( 'ran-booster-generate-support-report' ) );
		}

		$this->reset_dispatch_state();
		$_GET                 = self::SUPPORT_REPORT_ROUTE;
		$_POST['ran_booster'] = $valid;
		$dashboard            = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )->method( 'post_generate_support_report' );
		$this->dispatcher( $dashboard )->dispatch_post_requests();
		self::assert_guard_checks( array( 'manage_options' ), array( 'ran-booster-generate-support-report' ) );
	}

	public function test_debug_capture_lifecycle_guards_invalid_ops_and_redacted_filesystem_failure(): void {
		// Start -> stop -> delete lifecycle with flash codes and fixed redirect.
		$capture           = $this->capture();
		$expected_redirect = null;
		foreach ( array(
			array( 'start', 'active', 'debug_capture_started' ),
			array( 'stop', 'retained', 'debug_capture_stopped' ),
			array( 'delete', 'inactive', 'debug_capture_deleted' ),
		) as list( $operation, $expected_state, $expected_flash ) ) {
			$_POST['ran_booster'] = self::debug_capture_payload( $operation );
			$redirect             = $this->dispatch_redirect( $this->dispatcher( capture: $capture ), 'Capture op must redirect.' );
			self::assertSame( $expected_state, $capture->snapshot()['state'] );
			$expected_redirect ??= $redirect;
			self::assertSame( $expected_redirect, $redirect );
			self::assertStringContainsString( 'panel=logging', $redirect );
			self::assertSame( array( $expected_flash ), self::flash_codes() );
		}
		self::assert_guard_checks( array_fill( 0, 3, 'manage_options' ), array_fill( 0, 3, 'ran-booster-manage-debug-capture' ) );

		// Unknown operation is rejected after capability and nonce checks.
		$this->reset_dispatch_state();
		$_POST['ran_booster'] = self::debug_capture_payload( 'export' );
		$this->dispatcher( capture: $capture )->dispatch_post_requests();
		self::assertSame( 'inactive', $capture->snapshot()['state'] );
		self::assert_guard_checks( array( 'manage_options' ), array( 'ran-booster-manage-debug-capture' ) );

		// GET, missing capability, and invalid nonce all block mutation.
		$this->reset_dispatch_state();
		$_POST['ran_booster']      = self::debug_capture_payload( 'start' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->dispatcher( capture: $capture )->dispatch_post_requests();
		self::assertSame( 'inactive', $capture->snapshot()['state'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		$_SERVER['REQUEST_METHOD']                                  = 'POST';
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( capture: $capture ), 'missing cap' );
		self::assertSame( 'inactive', $capture->snapshot()['state'] );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_nonce_valid']                    = false;
		self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( capture: $capture ), 'invalid nonce' );
		self::assertThat( $capture->snapshot()['state'], self::identicalTo( 'inactive' ) );

		// Filesystem failure emits a redacted generic WP_Error without leaking the sidecar path.
		$this->reset_dispatch_state();
		$missing   = new TemporaryDebugCapture( self::MISSING_CAPTURE_SIDECAR );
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
		$this->dispatcher( $dashboard, $missing )->dispatch_post_requests();
	}

	public function test_htmx_debug_capture_success_redacted_failure_and_single_logging(): void {
		foreach ( array(
			'start' => array( false, 'start', 'active', 'Temporary logging capture started.' ),
			'stop'  => array( true, 'stop', 'retained', 'Temporary logging capture stopped.' ),
		) as $case => list( $prestart, $operation, $expected_state, $expected_toast ) ) {
			$this->reset_dispatch_state();
			$capture = $this->capture();
			if ( $prestart ) {
				$capture->start();
			}
			$dashboard = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_failure_message' );
			$this->set_htmx_request( 'ran-booster-manage-debug-capture', self::debug_capture_payload( $operation ) );

			$response = self::assert_dispatch_throws( HtmxDebugCaptureResponse::class, $this->dispatcher( $dashboard, $capture ), $case );
			self::assertSame( $expected_state, $capture->snapshot()['state'], $case );
			self::assertSame( $expected_toast, $response->toast_message, $case );
			self::assertNull( $response->error, $case );
			self::assertSame( 200, $response->status, $case );
		}

		// HTMX failure returns redacted 500 error and logs once; non-HTMX logs once without double-logging.
		$this->reset_dispatch_state();
		$capture   = new TemporaryDebugCapture( self::MISSING_CAPTURE_SIDECAR );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_failure_message' );
		$this->start_log_capture();
		$this->set_htmx_request( 'ran-booster-manage-debug-capture', self::debug_capture_payload( 'start' ) );

		$response = self::assert_dispatch_throws( HtmxDebugCaptureResponse::class, $this->dispatcher( $dashboard, $capture ), 'htmx failure' );
		self::assertNull( $response->toast_message );
		self::assertSame( 'Booster could not update the temporary logging capture. No deployment was interrupted.', $response->error );
		self::assertStringNotContainsString( 'private-canary', $response->error );
		self::assertSame( 500, $response->status );

		$htmx_lines = $this->captured_log_lines();
		$this->stop_log_capture();
		self::assertCount( 1, $htmx_lines );
		self::assert_contains_all( $htmx_lines[0], array( '[ran-booster] debug capture update failed', '"diagnostic_id":"ran_booster_debug_capture_unavailable"', '"event":"debug_capture_failed"', '"operation":"start"', '"exception_class":"RuntimeException"' ) );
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
		self::assertCount( 1, $non_htmx_lines, 'Non-HTMX failure must not double-log.' );
		self::assert_contains_all( $non_htmx_lines[0], array( '[ran-booster] admin error notice emitted', '"diagnostic_id":"ran_booster_debug_capture_unavailable"', '"operation":"start"' ) );
		self::assertStringNotContainsString( 'private-canary', $non_htmx_lines[0] );
	}

	public function test_htmx_diagnostics_refreshes_panel_and_only_toasts_an_all_pass_result(): void {
		foreach ( array(
			'all pass' => true,
			'partial'  => false,
		) as $case => $succeeded ) {
			$this->reset_dispatch_state();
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

			$response = self::assert_dispatch_throws( HtmxDiagnosticsResponse::class, $this->dispatcher( $dashboard, $this->capture() ), $case );
			self::assertSame( $succeeded, $response->succeeded, $case );
		}
	}

	public function test_htmx_expired_nonce_and_capability_refusal_for_dispatcher_and_deployment_actions(): void {
		$direct = HtmxResponseCapture::capture( static fn () => NonceField::respond_htmx_expired( self::EXPIRED_SESSION_MESSAGE, 'ran-booster-debug-capture-error' ) );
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
		self::assert_contains_all( $direct->body, array( 'id="ran-booster-debug-capture-error"', 'data-ran-booster-admin-mutation-error', self::EXPIRED_SESSION_MESSAGE ) );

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

			$captured = HtmxResponseCapture::capture( fn () => $this->dispatcher( capture: $this->capture() )->dispatch_post_requests() );
			self::assertTrue( $captured->terminated );
			self::assertSame( 422, $captured->status );
			self::assertSame( '#' . $region, $captured->header( 'HX-Retarget' ) );
			self::assertStringContainsString( self::EXPIRED_SESSION_MESSAGE, $captured->body );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			$denied                                   = self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( capture: $this->capture() ), 'cap failure' );
			self::assertStringNotContainsString( 'Your session expired', $denied->getMessage() );
			self::assertStringContainsString( 'do not have sufficient permissions', $denied->getMessage() );
		}
	}

	public function test_runner_request_statuses_unavailable_fallback_and_security_guards(): void {
		foreach ( array(
			'scheduled'         => 'deployment_runner_requested',
			'already_scheduled' => 'deployment_runner_already_scheduled',
			'not_required'      => 'deployment_runner_not_required',
			'spawn_failed'      => 'deployment_runner_spawn_failed',
		) as $status => $flash ) {
			$this->reset_dispatch_state();
			$this->coordinator->runner_status = $status;
			$_POST['ran_booster']             = array( 'action' => 'request-deployment-runner' );
			$dashboard                        = $this->createMock( Dashboard::class );
			$dashboard->expects( self::never() )->method( 'add_message' );

			self::assertSame( self::ACTIVITY_URL, $this->dispatch_redirect( $this->dispatcher( $dashboard ), $status ), $status );
			self::assertSame( 1, $this->coordinator->requests, $status );
			self::assert_guard_checks( array( 'manage_options', 'update_plugins', 'update_themes' ), array( 'ran-booster-request-deployment-runner' ) );
			self::assertSame( array( $flash ), self::flash_codes(), $status );
		}

		// Unavailable wakeup routes inline failure without flash or redirect.
		$this->reset_dispatch_state();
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

		// GET, invalid nonce, and missing update_themes capability all block runner request.
		$this->reset_dispatch_state();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST['ran_booster']      = array( 'action' => 'request-deployment-runner' );
		$this->dispatcher()->dispatch_post_requests();
		self::assertSame( 0, $this->coordinator->requests );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		$this->reset_dispatch_state();
		$_POST['ran_booster']                    = array( 'action' => 'request-deployment-runner' );
		$GLOBALS['ran_booster_test_nonce_valid'] = false;
		self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher() );
		self::assertSame( 0, $this->coordinator->requests );

		$this->reset_dispatch_state();
		$_POST['ran_booster']                                      = array( 'action' => 'request-deployment-runner' );
		$GLOBALS['ran_booster_test_capabilities']['update_themes'] = false;
		$denied_dashboard = $this->createMock( Dashboard::class );
		$denied_dashboard->expects( self::once() )->method( 'add_failure_message' )->with( self::isInstanceOf( \WP_Error::class ) );
		$this->dispatcher( $denied_dashboard )->dispatch_post_requests();
		self::assertSame( 0, $this->coordinator->requests );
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
			$this->dispatch_redirect( $this->dispatcher(), 'validated filters' )
		);

		$_GET = array(
			'activity_provider' => 'bad provider!',
			'activity_package'  => 'not-json',
			'before'            => 'v1|invalid',
		);
		self::assertSame( self::ACTIVITY_URL, $this->dispatch_redirect( $this->dispatcher(), 'invalid filters dropped' ) );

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
			$this->dispatch_redirect( $this->dispatcher( attempts: $attempts, coordinator: $coordinator ), 'reconcile filters' )
		);
	}

	public function test_resolve_needs_attention_uses_stored_package_capability_and_falls_back_to_activity_detail(): void {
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

		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
			$this->dispatch_redirect( $this->dispatcher( $dashboard, attempts: $attempts ), 'package redirect' )
		);
		self::assert_guard_checks( array( 'manage_options', 'update_plugins' ), array( 'ran-booster-resolve-needs-attention' ) );
		self::assertSame( array( 'deployment_retry_allowed' ), self::flash_codes() );
		self::assertSame( '7', $database->rows[0]['resolved_by'] );
		self::assertNotNull( $database->rows[0]['resolved_at'] );

		// Without matching package route, redirects to resolvable Activity detail.
		$this->reset_dispatch_state();
		$fallback_ref             = str_repeat( 'e', 32 );
		list( , $fallback_store ) = $this->attempt_store( array( $this->needs_attention_attempt_row( 9, $fallback_ref ) ), '2026-07-26 09:02:00 UTC' );
		$_GET                     = array(
			'page'      => 'ran-booster',
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => '9',
			'reference' => $fallback_ref,
		);
		$_POST['ran_booster']     = array(
			'action'           => 'resolve-needs-attention',
			'attempt_id'       => '9',
			'correlation_id'   => $fallback_ref,
			'confirm_reviewed' => '1',
		);
		$redirect_url             = $this->dispatch_redirect( $this->dispatcher( attempts: $fallback_store ), 'activity detail fallback' );
		self::assertSame( self::ACTIVITY_URL . '&attempt=9&reference=' . $fallback_ref, $redirect_url );
		self::assert_activity_detail_redirect( $redirect_url, $fallback_store, 9, $fallback_ref );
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
		$redirect_url         = $this->dispatch_redirect( $this->dispatcher( $dashboard, attempts: $attempts, coordinator: $coordinator ), 'reconcile redirect' );
		self::assertSame( self::ACTIVITY_URL . '&attempt=12&reference=' . $reference, $redirect_url );
		self::assertSame( array( 'deployment_worker_reconciled' ), self::flash_codes() );

		$fresh = $attempts->find_exact( 12 );
		self::assertSame( $reference, $fresh->get_correlation_id() );
		self::assertSame( 'failed', $fresh->get_state()->value );
		self::assertSame( DeploymentOutcome::CODE_WORKER_STOPPED, $fresh->get_outcome()?->get_code() );
		self::assertSame( array_fill( 0, 3, array( 'manage_options', 'update_plugins', 'update_themes' ) ), array_chunk( $GLOBALS['ran_booster_test_capability_checks'], 3 ) );
		self::assertSame( array_fill( 0, 3, 'ran-booster-reconcile-deployment-worker' ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertStringContainsString( "WHERE id = 12 AND state = 'running'", implode( "\n", $database->queries ) );
		self::assert_activity_detail_redirect( $redirect_url, $attempts, 12, $reference );
	}

	public function test_deployment_actions_reject_non_canonical_and_overflowing_attempt_ids_without_warnings(): void {
		$reference          = str_repeat( 'b', 32 );
		list( , $attempts ) = $this->attempt_store( array(), '2026-07-26 09:05:00 UTC' );
		$coordinator        = $this->deployment_coordinator( $attempts );

		self::assert_no_php_warnings(
			function () use ( $reference, $attempts, $coordinator ): void {
				foreach ( array(
					array( '9223372036854775808', null ),
					array( '9999999999999999999', null ),
					array( '0', null ),
					array( '01', null ),
					array( '00', null ),
					array( ' 5 ', null ),
					array( '+5', null ),
					array( '-0', null ),
					array( true, null ),
					array( (string) PHP_INT_MAX, PHP_INT_MAX ),
				) as list( $raw_attempt_id, $expected_error_id ) ) {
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
			}
		);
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
			$minted = static function ( string $lock_token ): string {
				$updater_lock_owner = array(
					'token'      => $lock_token,
					'operation'  => 'package_operation',
					'started_at' => 1700000000,
				);
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/updater-lock-owner.php';
				$field = array();
				self::assertSame( 1, preg_match( '/name="_wpnonce" value="(?:nonce-for-)?([^"]+)"/', (string) ob_get_clean(), $field ) );
				return html_entity_decode( (string) ( $field[1] ?? '' ), ENT_QUOTES );
			};
			self::assertSame( $action( $token ), $minted( $token ) );

			$held = array();
			foreach ( array(
				array( $token, $token, false ),
				array( $other, $token, true ),
				array( $other, $other, true ),
				array( $token, $token, true ),
				array( $token, $token, true ),
			) as $case => list( $posted, $form, $confirmed ) ) {
				$GLOBALS['ran_booster_test_capabilities']['update_themes'] = 3 !== $case;
				$_POST['_wpnonce']                       = $minted( $form );
				$_POST['ran_booster']                    = array(
					'action'     => 'release-updater-lock',
					'lock_token' => $posted,
				) + ( $confirmed ? array( 'confirm_stopped' => '1' ) : array() );
				$GLOBALS['ran_booster_test_nonce_valid'] = $minted( $form ) === $action( $posted );

				if ( 1 === $case ) {
					$failure = self::assert_dispatch_throws( \RuntimeException::class, $this->dispatcher( $dashboard, lock: $lock ), 'wrong token nonce' );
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

	private function reset_dispatch_state(): void {
		$_GET                      = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		unset( $_SERVER['HTTP_HX_REQUEST'] );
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

	/**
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

	private static function assert_activity_detail_redirect( string $redirect_url, DeploymentAttemptRepository $attempts, int $attempt_id, string $correlation_id ): void {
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
		$attempts       = new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', static fn (): \DateTimeImmutable => new \DateTimeImmutable( $now ), database_lifecycle: $this->createStub( Database::class ) );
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
		return new TemporaryDebugCapture( $this->make_temp_dir( 'ran-booster-dispatcher-capture-' ) . '/secrets.json' );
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
	public function __construct( public readonly ?string $toast_message, public readonly ?string $error, public readonly int $status ) {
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
		throw new DebugCaptureRedirect( $url );
	}
	protected function respond_to_htmx_debug_capture( ?string $message, ?string $error, int $status ): never {
		throw new HtmxDebugCaptureResponse( $message, $error, $status );
	}
	protected function respond_to_htmx_diagnostics( bool $succeeded ): never {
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
