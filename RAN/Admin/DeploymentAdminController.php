<?php
/**
 * Admin request handlers for deployment recovery actions and background failure notices.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Dashboard;
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentCoordinator};

/** @internal Core deployment-recovery request and response owner. */
final class DeploymentAdminController {

	public const AJAX_ACTION  = 'ran_booster_dismiss_background_failure_notice';
	public const NONCE_ACTION = 'ran-booster-background-failure-notice';

	public function __construct(
		private Dashboard $dashboard,
		private ?DeploymentCoordinator $coordinator = null,
		private ?DeploymentAttemptRepository $attempts = null,
		private ?BackgroundDeploymentFailureMonitor $monitor = null,
		private NoticePreference $preferences = new NoticePreference(),
		private ?\RAN\WordPress\WordPressUpdaterLock $updater_lock = null
	) {
	}

	public function handle(): mixed {
		if ( ! current_user_can( 'manage_options' ) ) {
			return wp_send_json_error( array( 'message' => __( 'You are not allowed to dismiss this notice.', 'ran-booster' ) ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			return wp_send_json_error( array( 'message' => __( 'The notice dismissal request expired. Reload the page and try again.', 'ran-booster' ) ), 403 );
		}
		$user_id     = $this->current_user_id();
		$fingerprint = $this->monitor?->fingerprint();
		if ( $user_id < 1 || null === $fingerprint ) {
			return wp_send_json_error( array( 'message' => __( 'Booster could not identify an active deployment failure.', 'ran-booster' ) ), 409 );
		}
		$state = isset( $_POST['state'] ) && is_string( $_POST['state'] ) ? wp_unslash( $_POST['state'] ) : '';
		if ( ! wp_verify_nonce( $state, self::NONCE_ACTION . ':' . $fingerprint ) ) {
			return wp_send_json_error( array( 'message' => __( 'The deployment failure changed. Reload the page and try again.', 'ran-booster' ) ), 409 );
		}
		$mode = isset( $_POST['mode'] ) && is_string( $_POST['mode'] )
			? wp_unslash( $_POST['mode'] )
			: NoticePreference::MODE_ACKNOWLEDGE;
		if ( NoticePreference::MODE_ACKNOWLEDGE !== $mode
			|| ! $this->preferences->save( $user_id, DeploymentAdminPresenter::USER_META_KEY, $fingerprint, $mode ) ) {
			return wp_send_json_error( array( 'message' => __( 'Booster could not remember the notice dismissal.', 'ran-booster' ) ), 500 );
		}

		return wp_send_json_success( array( 'dismissed' => true ) );
	}

	/** @param array<string, mixed> $request */

	public function manage_deployment_attempt( string $action, array $request, bool $post_request ): void {

		if ( ! $post_request ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to manage Booster deployments.', 'ran-booster' ) );
		}
		// A lock release nonce is bound to the one well-formed token it was offered for.
		$lock_token   = is_string( $request['lock_token'] ?? null ) && 1 === preg_match( \RAN\WordPress\WordPressUpdaterLock::OWNER_TOKEN, $request['lock_token'] ) ? $request['lock_token'] : '';
		$nonce_action = 'ran-booster-' . $action . ( 'release-updater-lock' === $action ? '|' . $lock_token : '' );
		\RAN\Admin\Component\NonceField::assert_htmx_nonce(
			$nonce_action,
			'_wpnonce',
			'ran-booster-package-mutation-error'
		);
		check_admin_referer( $nonce_action );
		try {
			if ( 'resolve-needs-attention' === $action ) {
				$this->resolve_needs_attention( $request );
				return;
			}
			if ( 'release-updater-lock' === $action ) {
				// Only the operator's confirmation stands for the recorded operation having stopped (#1180).
				if ( null === $this->updater_lock || '1' !== ( $request['confirm_stopped'] ?? null ) || '' === $lock_token
					|| ! current_user_can( 'update_plugins' ) || ! current_user_can( 'update_themes' )
					|| ! $this->updater_lock->release_recorded_owner( $lock_token ) ) {
					throw new \RuntimeException( 'The recorded updater lock was not released.' );
				}
				$this->dashboard->add_message( __( 'The package lock was released.', 'ran-booster' ) );
				return;
			}
			if ( null === $this->coordinator ) {
				throw new \RuntimeException( 'The deployment coordinator is unavailable.' );
			}
			if ( ! current_user_can( 'update_plugins' ) || ! current_user_can( 'update_themes' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to manage this package.', 'ran-booster' ) );
			}
			if ( 'request-deployment-runner' === $action ) {
				$this->coordinator->request_runner();
				$this->dashboard->add_message( __( 'The deployment runner was requested.', 'ran-booster' ) );
				return;
			}
			$attempt_id     = $this->canonical_attempt_id( $request['attempt_id'] ?? null );
			$correlation_id = $this->canonical_correlation_id( $request['correlation_id'] ?? null );
			if ( '1' !== ( $request['confirm_stopped'] ?? null ) ) {
				throw new \RuntimeException( 'Explicit stopped-worker confirmation is required.' );
			}
			$this->coordinator->reconcile_confirmed_stopped( $attempt_id, $correlation_id );
			$this->dashboard->add_message( __( 'The protected deployment action was accepted.', 'ran-booster' ) );
		} catch ( \Throwable $exception ) {
			$operation = $action;
			$step      = 'deployment_action_dispatch';
			$error     = new \WP_Error( 'ran_booster_deployment_action_unavailable', __( 'Booster could not safely accept this deployment action. Refresh the activity record and try again.', 'ran-booster' ) );
			$this->dashboard->add_failure_message( $error, $exception, compact( 'operation', 'step' ) );
		}
	}

	/** @param array<string, mixed> $request */
	private function resolve_needs_attention( array $request ): void {
		if ( null === $this->attempts ) {
			throw new \RuntimeException( 'The deployment attempt repository is unavailable.' );
		}
		$attempt_id     = $this->canonical_attempt_id( $request['attempt_id'] ?? null );
		$correlation_id = $this->canonical_correlation_id( $request['correlation_id'] ?? null );
		if ( '1' !== ( $request['confirm_reviewed'] ?? null ) ) {
			throw new \RuntimeException( 'Explicit uncertainty-review confirmation is required.' );
		}
		$attempt = $this->attempts->find_exact( $attempt_id );
		if ( null === $attempt || ! hash_equals( $attempt->get_correlation_id(), $correlation_id ) ) {
			throw new \RuntimeException( 'The deployment activity identity no longer matches.' );
		}
		$capability = 'plugin' === $attempt->safe_data()['package_type'] ? 'update_plugins' : 'update_themes';
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to manage this package.', 'ran-booster' ) );
		}
		$this->attempts->resolve_needs_attention( $attempt_id, $correlation_id, $this->current_user_id() );
		$this->dashboard->add_message(
			__( 'Retry is allowed. No package files or settings were changed. Pushes received while this package needed attention were skipped and will not replay automatically; use Reinstall or push again to catch up.', 'ran-booster' )
		);
	}

	private function canonical_attempt_id( mixed $value ): int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $value ) || strlen( $value ) > strlen( (string) PHP_INT_MAX ) ) {
			throw new \RuntimeException( 'The deployment attempt identity is invalid.' );
		}
		$attempt_id = (int) $value;
		if ( $attempt_id <= 0 || (string) $attempt_id !== $value ) {
			throw new \RuntimeException( 'The deployment attempt identity is invalid.' );
		}

		return $attempt_id;
	}

	private function canonical_correlation_id( mixed $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $value ) ) {
			throw new \RuntimeException( 'The deployment activity reference is invalid.' );
		}

		return $value;
	}

	protected function current_user_id(): int {
		return (int) get_current_user_id();
	}
}
