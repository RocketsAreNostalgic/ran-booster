<?php
/**
 * Admin request handlers for deployment recovery actions and background failure notices.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Dashboard;
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentCoordinator};
use RAN\PackageConnectionEligibility;
use RAN\UpdaterSupport\V1\PackageDirectory;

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

	/**
	 * Handle a protected deployment-recovery POST action and return its PRG redirect URL on success.
	 *
	 * @param array<string, mixed> $request
	 */
	public function manage_deployment_attempt( string $action, array $request, bool $post_request ): ?string {

		if ( ! $post_request ) {
			return null;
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
				return $this->resolve_needs_attention( $request );
			}
			if ( 'release-updater-lock' === $action ) {
				// Only the operator's confirmation stands for the recorded operation having stopped (#1180).
				if ( null === $this->updater_lock || '1' !== ( $request['confirm_stopped'] ?? null ) || '' === $lock_token
					|| ! current_user_can( 'update_plugins' ) || ! current_user_can( 'update_themes' )
					|| ! $this->updater_lock->release_recorded_owner( $lock_token ) ) {
					throw new \RuntimeException( 'The recorded updater lock was not released.' );
				}
				$this->dashboard->add_message( __( 'The package lock was released.', 'ran-booster' ) );
				return null;
			}
			if ( null === $this->coordinator ) {
				throw new \RuntimeException( 'The deployment coordinator is unavailable.' );
			}
			if ( ! current_user_can( 'update_plugins' ) || ! current_user_can( 'update_themes' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to manage this package.', 'ran-booster' ) );
			}
			if ( 'request-deployment-runner' === $action ) {
				$flash_code = match ( $this->coordinator->request_runner() ) {
					'scheduled'         => 'deployment_runner_requested',
					'already_scheduled' => 'deployment_runner_already_scheduled',
					'not_required'      => 'deployment_runner_not_required',
					'spawn_failed'      => 'deployment_runner_spawn_failed',
					default             => throw new \RuntimeException( 'The deployment runner is unavailable.' ),
				};
				FeedbackFlash::enqueue( $flash_code );
				return $this->activity_list_redirect_url();
			}
			$attempt_id     = $this->canonical_attempt_id( $request['attempt_id'] ?? null );
			$correlation_id = $this->canonical_correlation_id( $request['correlation_id'] ?? null );
			if ( '1' !== ( $request['confirm_stopped'] ?? null ) ) {
				throw new \RuntimeException( 'Explicit stopped-worker confirmation is required.' );
			}
			$this->coordinator->reconcile_confirmed_stopped( $attempt_id, $correlation_id );
			FeedbackFlash::enqueue( 'deployment_worker_reconciled' );
			return $this->reconcile_redirect_url( $attempt_id, $correlation_id );
		} catch ( \Throwable $exception ) {
			$operation    = $action;
			$step         = 'deployment_action_dispatch';
			$feedback_key = match ( $action ) {
				'request-deployment-runner'   => 'deployment_runner_failed',
				'reconcile-deployment-worker' => 'deployment_reconcile_failed',
				'resolve-needs-attention'     => 'deployment_retry_failed',
				default                       => 'deployment_action_failed',
			};
			$raw_attempt = is_string( $request['attempt_id'] ?? null ) && 1 === preg_match( '/^[1-9][0-9]*$/D', $request['attempt_id'] ) ? filter_var( $request['attempt_id'], FILTER_VALIDATE_INT ) : false;
			$attempt_id  = false !== $raw_attempt && $raw_attempt > 0 ? $raw_attempt : null;
			$error       = new \WP_Error(
				'ran_booster_deployment_action_unavailable',
				__( 'Booster could not safely accept this deployment action. Refresh the activity record and try again.', 'ran-booster' ),
				array(
					'feedback'   => $feedback_key,
					'action'     => $action,
					'attempt_id' => $attempt_id,
				)
			);
			$this->dashboard->add_failure_message( $error, $exception, compact( 'operation', 'step' ) );
			return null;
		}
	}

	/** @param array<string, mixed> $request */
	private function resolve_needs_attention( array $request ): string {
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
		$attempt_data = $attempt->safe_data();
		$package_type = (string) $attempt_data['package_type'];
		$capability   = 'plugin' === $package_type ? 'update_plugins' : 'update_themes';
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to manage this package.', 'ran-booster' ) );
		}
		$this->attempts->resolve_needs_attention( $attempt_id, $correlation_id, $this->current_user_id() );
		FeedbackFlash::enqueue( 'deployment_retry_allowed' );

		return $this->resolve_redirect_url( $attempt_id, $correlation_id, $package_type, (string) $attempt_data['package_slug'] );
	}

	/** Preserve the Activity detail route after reconciling there; otherwise return to the Activity list. */
	private function reconcile_redirect_url( int $attempt_id, string $correlation_id ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Purpose nonce verified above; only compares the verified positive integer ID.
		$requested_attempt = isset( $_GET['attempt'] ) && is_string( $_GET['attempt'] ) ? wp_unslash( $_GET['attempt'] ) : '';

		return (string) $attempt_id === $requested_attempt
			? FeedbackFlash::activity_url() . '&attempt=' . $attempt_id . '&reference=' . $correlation_id
			: $this->activity_list_redirect_url();
	}

	/** Build the Activity list redirect URL while preserving validated browse filters and cursor. */
	private function activity_list_redirect_url(): string {
		$url = FeedbackFlash::activity_url();
		foreach ( DeploymentAdminPresenter::validated_activity_list_query() as $key => $value ) {
			$url .= '&' . $key . '=' . rawurlencode( $value );
		}

		return $url;
	}

	/** Return to the verified matching package settings screen when posted there, otherwise the Activity detail route. */
	private function resolve_redirect_url( int $attempt_id, string $correlation_id, string $package_type, string $package_slug ): string {
		$expected_page = 'theme' === $package_type ? 'ran-booster-themes' : 'ran-booster-plugins';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Purpose nonce verified above; route and package slug are checked against the resolved attempt.
		$requested_page = $_GET['page'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Purpose nonce verified above; package identifier is validated against the attempt's type and slug.
		$identifier = isset( $_GET['package'] ) && is_string( $_GET['package'] ) ? wp_unslash( $_GET['package'] ) : '';
		if ( $expected_page === $requested_page
			&& '' !== $identifier
			&& PackageConnectionEligibility::is_supported_identifier( $package_type, $identifier )
			&& PackageDirectory::installed_slug( $package_type, $identifier ) === $package_slug ) {
			$base = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );

			return $base . '?page=' . $expected_page . '&package=' . rawurlencode( $identifier );
		}

		return FeedbackFlash::activity_url() . '&attempt=' . $attempt_id . '&reference=' . $correlation_id;
	}

	private function canonical_attempt_id( mixed $value ): int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $value ) || strlen( $value ) > strlen( (string) PHP_INT_MAX ) ) {
			throw new \RuntimeException( 'The deployment attempt identity is invalid.' );
		}
		$attempt_id = filter_var( $value, FILTER_VALIDATE_INT );
		if ( false === $attempt_id || $attempt_id <= 0 ) {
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
