<?php
/**
 * Admin POST controller for Troubleshooting diagnostics, support report generation, and temporary debug capture.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use Closure;
use InvalidArgumentException;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Dashboard;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\RepositoryLocator;
use RuntimeException;
use Throwable;
use WP_Error;

/**
 * Handles authenticated admin POST actions for Troubleshooting diagnostics, diagnostic reports, and logging capture.
 *
 * @internal Owned by RAN\Dispatcher; verifies capabilities, nonces, and bounded inputs before invoking Core services.
 */
final readonly class TroubleshootingAdminController {
	/** @var list<string> */
	public const array ACTIONS = array(
		'run-troubleshooting',
		'generate-support-report',
		'manage-debug-capture',
	);

	/**
	 * @param Closure(string): never                   $redirect
	 * @param Closure(string, ?string): void           $assert_htmx_nonce
	 * @param Closure(?string, ?string, int): never    $respond_debug_capture
	 * @param Closure(bool): never                     $respond_diagnostics
	 */
	public function __construct(
		private Dashboard $dashboard,
		private ?TemporaryDebugCapture $debug_capture,
		private Closure $redirect,
		private Closure $assert_htmx_nonce,
		private Closure $respond_debug_capture,
		private Closure $respond_diagnostics
	) {}

	/**
	 * Dispatch one Troubleshooting or temporary logging capture POST action.
	 *
	 * @param array<string, mixed> $request
	 */
	public function handle( string $action, array $request, bool $is_post, bool $is_htmx ): void {
		if ( ! $is_post ) {
			return;
		}
		match ( $action ) {
			'run-troubleshooting' => $this->run_troubleshooting( $request, $is_htmx ),
			'generate-support-report' => $this->generate_support_report( $request ),
			'manage-debug-capture' => $this->manage_debug_capture( $request, $is_htmx ),
			default => null,
		};
	}

	/** @param array<string, mixed> $request */
	private function manage_debug_capture( array $request, bool $is_htmx ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to manage logging capture.', 'ran-booster' ) );
		}

		( $this->assert_htmx_nonce )( 'ran-booster-manage-debug-capture', 'ran-booster-debug-capture-error' );
		check_admin_referer( 'ran-booster-manage-debug-capture' );
		$request   = wp_unslash( $request );
		$operation = is_string( $request['operation'] ?? null )
			? sanitize_key( $request['operation'] )
			: '';
		if ( ! in_array( $operation, array( 'start', 'stop', 'delete' ), true ) ) {
			return;
		}
		$htmx_request = $is_htmx && in_array( $operation, array( 'start', 'stop' ), true );

		try {
			if ( null === $this->debug_capture ) {
				throw new RuntimeException();
			}

			match ( $operation ) {
				'start' => $this->debug_capture->start(),
				'stop' => $this->debug_capture->stop(),
				'delete' => $this->debug_capture->delete(),
			};
		} catch ( Throwable $failure ) {
			$error_message = __( 'Booster could not update the temporary logging capture. No deployment was interrupted.', 'ran-booster' );
			if ( $htmx_request ) {
				BoosterLogger::log_exception(
					'debug capture update failed',
					$failure,
					array(
						'diagnostic_id' => 'ran_booster_debug_capture_unavailable',
						'event'         => 'debug_capture_failed',
						'operation'     => $operation,
						'source'        => 'admin',
						'step'          => 'debug_capture',
					)
				);
				( $this->respond_debug_capture )( null, $error_message, 500 );
			}

			$this->dashboard->add_failure_message(
				new WP_Error(
					'ran_booster_debug_capture_unavailable',
					$error_message,
					array( 'feedback' => 'debug_capture_failed' )
				),
				$failure,
				array(
					'operation' => $operation,
					'step'      => 'debug_capture',
				)
			);

			return;
		}

		if ( $htmx_request ) {
			$message = 'start' === $operation
				? __( 'Temporary logging capture started.', 'ran-booster' )
				: __( 'Temporary logging capture stopped.', 'ran-booster' );
			( $this->respond_debug_capture )( $message, null, 200 );
		}

		FeedbackFlash::enqueue(
			match ( $operation ) {
				'start' => 'debug_capture_started',
				'stop'  => 'debug_capture_stopped',
				default => 'debug_capture_deleted',
			}
		);
		$base = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		( $this->redirect )( $base . '?page=ran-booster&tab=troubleshooting&panel=logging' );
	}

	/** @param array<string, mixed> $request */
	private function generate_support_report( array $request ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to generate a diagnostic report.', 'ran-booster' ) );
		}
		( $this->assert_htmx_nonce )( 'ran-booster-generate-support-report', 'ran-booster-package-mutation-error' );
		check_admin_referer( 'ran-booster-generate-support-report' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Purpose nonce above protects this fixed POST route.
		if ( ( $_GET['page'] ?? null ) !== 'ran-booster' || ( $_GET['tab'] ?? null ) !== 'troubleshooting' || ( $_GET['panel'] ?? null ) !== 'support-report'
			|| array_keys( $request ) !== array( 'action' ) ) {
			wp_die( esc_html__( 'Invalid diagnostic report request. Open Diagnostic report and try again.', 'ran-booster' ) );
		}
		$this->dashboard->post_generate_support_report();
	}

	/** @param array<string, mixed> $request */
	private function run_troubleshooting( array $request, bool $is_htmx ): void {
		foreach ( array( 'manage_options', 'activate_plugins', 'install_plugins', 'update_plugins', 'install_themes', 'update_themes' ) as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to run troubleshooting.', 'ran-booster' ) );
			}
		}

		( $this->assert_htmx_nonce )( 'ran-booster-run-troubleshooting', 'ran-booster-troubleshooting-diagnostics-error' );
		check_admin_referer( 'ran-booster-run-troubleshooting' );

		if ( isset( $request['provider'] ) && ! is_string( $request['provider'] ) ) {
			return;
		}

		foreach ( array( 'credential_id', 'repository' ) as $optional_field ) {
			if ( isset( $request[ $optional_field ] ) && ! is_string( $request[ $optional_field ] ) ) {
				return;
			}
		}

		$provider      = isset( $request['provider'] ) ? trim( wp_unslash( $request['provider'] ) ) : '';
		$credential_id = isset( $request['credential_id'] ) ? trim( wp_unslash( $request['credential_id'] ) ) : null;
		$repository    = isset( $request['repository'] ) ? wp_unslash( $request['repository'] ) : null;
		$provider      = '' === $provider ? null : $provider;
		$credential_id = '' === $credential_id ? null : $credential_id;
		$repository    = '' === $repository ? null : $repository;

		if ( ( null !== $provider && ( strlen( $provider ) > 32 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $provider ) ) )
			|| ( null !== $credential_id && ( strlen( $credential_id ) > ProviderDiagnosticRequest::MAX_CREDENTIAL_ID_BYTES || 1 === preg_match( '/[\x00-\x1F\x7F]/', $credential_id ) ) )
		) {
			return;
		}

		if ( null !== $repository ) {
			try {
				$repository = RepositoryLocator::require_valid( $repository );
			} catch ( InvalidArgumentException ) {
				return;
			}
		}

		$this->dashboard->post_run_troubleshooting(
			array(
				'provider'      => $provider,
				'credential_id' => $credential_id,
				'repository'    => $repository,
			)
		);

		if ( $is_htmx ) {
			( $this->respond_diagnostics )( $this->dashboard->troubleshooting_succeeded() );
		}
	}
}
