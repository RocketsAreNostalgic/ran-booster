<?php
/**
 * Admin POST controller for General Settings, Core update checks, Secure credential storage, and Overview presentation.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use Closure;
use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Admin\Component\NonceField;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Dashboard;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\UpdaterSupport\V1\FailureText;
use Throwable;
use WP_Error;

/**
 * Handles authenticated admin POST actions for Settings, Secure credential storage, and Overview presentation.
 *
 * @internal Owned by RAN\Dispatcher; verifies capabilities, nonces, and route shapes before delegating mutations.
 */
final readonly class SettingsAdminController {
	/** @var list<string> */
	public const array ACTIONS = array(
		'save-general-settings',
		'check-core-updates',
		'overview-presentation',
		'create-secure-storage',
		'adopt-secure-storage',
		'reset-empty-storage',
		'reset-database-key',
		'confirm-storage-site-origin',
	);

	/**
	 * @param Closure(string): never                 $redirect
	 * @param Closure(string, ?string): void         $assert_htmx_nonce
	 * @param Closure(bool, string, int): never      $respond_general_settings
	 */
	public function __construct(
		private Dashboard $dashboard,
		private ?SecretsStorageProvisioner $secrets_storage,
		private Closure $redirect,
		private Closure $assert_htmx_nonce,
		private Closure $respond_general_settings,
		private ?ActivityStore $activity = null
	) {}

	/**
	 * Dispatch one Settings, Secure Storage, or Overview presentation POST action.
	 *
	 * @param array<string, mixed> $request
	 */
	public function handle( string $action, array $request, bool $is_post, bool $is_htmx ): void {
		if ( ! $is_post ) {
			return;
		}
		match ( $action ) {
			'save-general-settings', 'check-core-updates' => $this->general_settings_action( $action, $request, $is_htmx ),
			'overview-presentation' => $this->overview_presentation( $request ),
			'create-secure-storage', 'adopt-secure-storage', 'reset-empty-storage', 'reset-database-key', 'confirm-storage-site-origin' => $this->secure_storage_action( $action, $request ),
			default => null,
		};
	}

	/** @param array<string, mixed> $request */
	private function overview_presentation( array $request ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change the Overview preference.', 'ran-booster' ) );
		}
		( $this->assert_htmx_nonce )( 'ran-booster-overview-presentation', 'ran-booster-package-mutation-error' );
		check_admin_referer( 'ran-booster-overview-presentation' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The purpose nonce above protects this fixed destination.
		if ( 'ran-booster' !== ( $_GET['page'] ?? null ) || ! in_array( $request['presentation'] ?? null, array( 'dashboard', 'onboarding' ), true )
			|| array() !== array_diff( array_keys( $request ), array( 'action', 'presentation' ) ) ) {
			wp_die( esc_html__( 'Invalid Overview preference. Reload Overview and try again.', 'ran-booster' ) );
		}
		$value = $request['presentation'];
		update_option( OnboardingPresenter::PRESENTATION_OPTION, $value, false );
		if ( get_option( OnboardingPresenter::PRESENTATION_OPTION, null ) !== $value ) {
			wp_die( esc_html__( 'The Overview preference could not be saved. Try again.', 'ran-booster' ) );
		}
		( $this->redirect )( AdminRoutes::admin_url() . '?page=ran-booster&tab=overview' );
	}

	/** @param array<string, mixed> $request */
	private function secure_storage_action( string $action, array $request ): void {
		$config = match ( $action ) {
			'create-secure-storage' => array(
				'denied'           => __( 'You do not have sufficient permissions to configure Booster storage.', 'ran-booster' ),
				'nonce'            => 'ran-booster-create-secure-storage',
				'unavailable_text' => __( 'Automatic secure storage setup is unavailable.', 'ran-booster' ),
				'log_message'      => 'secrets storage setup failed',
				'diagnostic_id'    => 'provisioning_failed',
				'activity_failure' => 'provisioning_failed',
				'event'            => 'secrets_storage_setup_failed',
				'operation'        => 'create_secure_storage',
				'step'             => 'provision',
				'failure_text'     => __( 'Automatic secure storage setup could not be completed.', 'ran-booster' ),
				'failure_key'      => 'storage_setup_failed',
				'flash_code'       => 'storage_configured',
				'fields'           => array( 'action' ),
			),
			'adopt-secure-storage' => array(
				'denied'           => __( 'You do not have sufficient permissions to recover Booster storage.', 'ran-booster' ),
				'nonce'            => 'ran-booster-adopt-secure-storage',
				'unavailable_text' => __( 'Automatic storage recovery is unavailable.', 'ran-booster' ),
				'log_message'      => 'secrets storage recovery failed',
				'diagnostic_id'    => 'recovery_failed',
				'activity_failure' => 'storage_recovery_failed',
				'event'            => 'secrets_storage_recovery_failed',
				'operation'        => 'adopt_secure_storage',
				'step'             => 'adopt',
				'failure_text'     => __( 'Automatic storage recovery could not be completed.', 'ran-booster' ),
				'failure_key'      => 'storage_adopt_failed',
				'flash_code'       => 'storage_adopted',
				'fields'           => array( 'action', 'recovery_token' ),
			),
			'reset-empty-storage' => array(
				'denied'           => __( 'You do not have sufficient permissions to reset Booster storage.', 'ran-booster' ),
				'nonce'            => 'ran-booster-reset-empty-storage',
				'unavailable_text' => __( 'Empty credential storage reset is unavailable.', 'ran-booster' ),
				'log_message'      => 'secrets storage reset failed',
				'diagnostic_id'    => 'storage_reset_failed',
				'activity_failure' => 'storage_reset_failed',
				'event'            => 'secrets_storage_reset_failed',
				'operation'        => 'reset_empty_storage',
				'step'             => 'reset',
				'failure_text'     => __( 'Empty credential storage could not be reset safely.', 'ran-booster' ),
				'failure_key'      => 'storage_reset_failed',
				'flash_code'       => 'storage_reset',
				'fields'           => array( 'action', 'reset_confirmation' ),
			),
			'reset-database-key' => array(
				'denied'           => __( 'You do not have sufficient permissions to reset the Booster database encryption key.', 'ran-booster' ),
				'nonce'            => 'ran-booster-reset-database-key',
				'unavailable_text' => __( 'Database encryption key reset is unavailable.', 'ran-booster' ),
				'log_message'      => 'secrets database key reset failed',
				'diagnostic_id'    => 'storage_reset_failed',
				'activity_failure' => 'storage_reset_failed',
				'event'            => 'secrets_storage_reset_failed',
				'operation'        => 'reset_database_key',
				'step'             => 'reset',
				'failure_text'     => __( 'The database encryption key could not be reset safely.', 'ran-booster' ),
				'failure_key'      => 'storage_reset_failed',
				'flash_code'       => 'storage_reset',
				'fields'           => array( 'action', 'reset_confirmation' ),
			),
			'confirm-storage-site-origin' => array(
				'denied'           => __( 'You do not have sufficient permissions to confirm Booster storage.', 'ran-booster' ),
				'nonce'            => 'ran-booster-confirm-storage-site-origin',
				'unavailable_text' => __( 'Confirming the credential storage site address is unavailable.', 'ran-booster' ),
				'log_message'      => 'secrets storage site origin confirmation failed',
				'diagnostic_id'    => 'site_origin_confirm_failed',
				'activity_failure' => 'site_origin_confirm_failed',
				'event'            => 'secrets_storage_site_origin_confirm_failed',
				'operation'        => 'confirm_storage_site_origin',
				'step'             => 'confirm_origin',
				'failure_text'     => __( 'The credential storage site address could not be confirmed.', 'ran-booster' ),
				'failure_key'      => 'storage_site_origin_confirm_failed',
				'flash_code'       => 'storage_site_origin_confirmed',
				'fields'           => array( 'action' ),
			),
			default => null,
		};
		if ( null === $config ) {
			return;
		}

		foreach ( array( 'manage_options', 'activate_plugins' ) as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				wp_die( esc_html( $config['denied'] ) );
			}
		}
		if ( PackageMutationGuard::file_mods_disabled() ) {
			wp_die( esc_html__( 'This site does not allow file changes, so Booster cannot change its secure storage.', 'ran-booster' ) );
		}

		( $this->assert_htmx_nonce )( $config['nonce'], 'ran-booster-package-mutation-error' );
		check_admin_referer( $config['nonce'] );
		if ( ! $this->storage_route_is_current( $request, $config['fields'] ) ) {
			$this->log_storage_outcome( $config, false, 'storage_route_changed' );
			return;
		}
		$unslashed = wp_unslash( $request );

		$threw = false;
		try {
			if ( null === $this->secrets_storage ) {
				$result = SecretsStorageProvisioningResult::manual_required( 'provisioner_unavailable', $config['unavailable_text'] );
			} elseif ( 'create-secure-storage' === $action ) {
				$result = $this->secrets_storage->provision();
			} elseif ( 'adopt-secure-storage' === $action ) {
				$token  = is_string( $unslashed['recovery_token'] ?? null ) ? sanitize_text_field( $unslashed['recovery_token'] ) : '';
				$result = $this->secrets_storage->adopt_recovery( $token );
			} elseif ( 'confirm-storage-site-origin' === $action ) {
				$result = $this->secrets_storage->confirm_site_origin();
			} else {
				$confirmation = is_string( $unslashed['reset_confirmation'] ?? null ) ? $unslashed['reset_confirmation'] : '';
				$result       = 'reset-empty-storage' === $action
					? $this->secrets_storage->reset_orphaned_storage( $confirmation )
					: $this->secrets_storage->reset_unconfigured_database_key( $confirmation );
			}
		} catch ( Throwable $failure ) {
			$threw = true;
			BoosterLogger::log_exception(
				$config['log_message'],
				$failure,
				array(
					'diagnostic_id' => $config['diagnostic_id'],
					'event'         => $config['event'],
					'operation'     => $config['operation'],
					'outcome_code'  => $config['diagnostic_id'],
					'source'        => 'admin',
					'state'         => 'failed',
					'step'          => $config['step'],
				)
			);
			$result = SecretsStorageProvisioningResult::manual_required( $config['diagnostic_id'], $config['failure_text'], site_origin_mismatch: 'confirm-storage-site-origin' === $action );
		}

		$should_redirect = match ( $action ) {
			'reset-empty-storage', 'reset-database-key' => 'storage_reset' === $result->code(),
			'confirm-storage-site-origin'               => 'site_origin_confirmed' === $result->code(),
			default                                     => $result->requires_next_request_verification(),
		};
		$outcome_code = $should_redirect
			? $config['flash_code']
			: ( FailureText::identifier( $result->code() ) ?? $config['diagnostic_id'] );
		if ( ! $threw ) {
			$this->log_storage_outcome( $config, $should_redirect, $outcome_code );
		}
		$activity_reason = $should_redirect
			? $config['flash_code']
			: match ( $outcome_code ) {
				'storage_reset_refused', 'recovery_write_failed', 'provisioner_unavailable' => $outcome_code,
				default => $config['activity_failure'],
			};
		$this->record_storage_activity( $action, $should_redirect, $activity_reason );
		if ( $should_redirect ) {
			FeedbackFlash::enqueue( $config['flash_code'] );
			( $this->redirect )( AdminRoutes::admin_url() . '?page=ran-booster-settings#ran-booster-storage' );
		}

		// Keep a failed attempt local to this protected POST response. Paths and
		// failure details never enter redirects, logs, transients or global notices.
		$this->dashboard->set_secrets_storage_provisioning_result( $result, $config['failure_key'] );
	}

	/** @param array<string, mixed> $request */
	private function general_settings_action( string $action, array $request, bool $is_htmx ): void {
		$is_save          = 'save-general-settings' === $action;
		$is_source_policy = $is_save && in_array( $request['scope'] ?? null, array( 'branch_sources', 'mutable_release_auto_updates' ), true );
		if ( ! current_user_can( 'manage_options' )
			|| ( 'check-core-updates' === $action && ! current_user_can( 'update_plugins' ) )
			|| ( $is_source_policy && ( ! current_user_can( 'update_plugins' ) || ! current_user_can( 'update_themes' ) ) ) ) {
			wp_die( esc_html__( 'You cannot perform this Settings action.', 'ran-booster' ) );
		}
		if ( $is_source_policy && PackageMutationGuard::file_mods_disabled() ) {
			wp_die(
				'mutable_release_auto_updates' === ( $request['scope'] ?? null )
					? esc_html__( 'This site does not allow file changes, so Booster cannot change automatic updates for mutable releases.', 'ran-booster' )
					: esc_html__( 'This site does not allow file changes, so Booster cannot change branch sources.', 'ran-booster' )
			);
		}
		$nonce_action = $is_save ? 'ran-booster-save-general-settings' : 'ran-booster-check-core-updates';
		if ( $is_save ) {
			$requested_scope = is_string( $request['scope'] ?? null ) && in_array( $request['scope'], GeneralSettingsAdminService::SCOPED_SAVE_TARGETS, true )
				? $request['scope']
				: 'all';
			NonceField::assert_htmx_nonce(
				$nonce_action,
				'_wpnonce',
				'all' === $requested_scope ? 'ran-booster-general-error' : 'ran-booster-general-' . $requested_scope . '-error',
				function ( string $message ) use ( $requested_scope ): never {
					$this->dashboard->record_general_settings_failure( $requested_scope, $message );
					( $this->respond_general_settings )( false, $requested_scope, 422 );
				}
			);
		} else {
			( $this->assert_htmx_nonce )( $nonce_action, 'ran-booster-package-mutation-error' );
		}
		check_admin_referer( $nonce_action );
		$keys = $is_save ? array( 'action', 'token', 'preferences' ) : array( 'action' );
		if ( $is_save && array_key_exists( 'scope', $request ) ) {
			if ( ! is_string( $request['scope'] ) || ! in_array( $request['scope'], GeneralSettingsAdminService::SCOPED_SAVE_TARGETS, true ) ) {
				wp_die( esc_html__( 'Invalid Settings request. Reload Settings and try again.', 'ran-booster' ) );
			}
			$keys[] = 'scope';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The purpose nonce protects the fixed Settings route.
		if ( 'ran-booster-settings' !== ( $_GET['page'] ?? null ) || array() !== array_diff( array_keys( $request ), $keys ) || count( $request ) !== count( $keys ) ) {
			wp_die( esc_html__( 'Invalid Settings request. Reload Settings and try again.', 'ran-booster' ) );
		}
		if ( ! $is_save ) {
			if ( $this->dashboard->post_check_core_updates() ) {
				FeedbackFlash::enqueue( 'core_updates_checked' );
				( $this->redirect )( AdminRoutes::admin_url() . '?page=ran-booster-settings#ran-booster-general-self_update_discovery' );
			}
			return;
		}
		$scope = $request['scope'] ?? 'all';
		$saved = $this->dashboard->post_save_general_settings( wp_unslash( $request ) );
		if ( $is_htmx ) {
			( $this->respond_general_settings )( $saved, is_string( $scope ) ? $scope : 'all', 200 );
		}
		if ( $saved ) {
			( $this->redirect )( AdminRoutes::admin_url() . '?page=ran-booster-settings&general_saved=1#ran-booster-general-heading' );
		}
	}

	/**
	 * @param array<string, mixed> $request
	 * @param list<string>         $fields
	 */
	private function storage_route_is_current( array $request, array $fields ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Each storage action verified its purpose nonce before this route/payload check.
		if ( 'ran-booster-settings' === ( $_GET['page'] ?? null )
			&& array() === array_diff( array_keys( $request ), $fields )
			&& count( $request ) === count( array_filter( $request, 'is_string' ) ) ) {
			return true;
		}
		$this->dashboard->add_message(
			new WP_Error(
				'ran_booster_storage_route_changed',
				__( 'Storage controls have moved. Open Settings → Secure credential storage and submit a fresh form.', 'ran-booster' ) . ' <a href="' . esc_url( AdminRoutes::admin_url() . '?page=ran-booster-settings#ran-booster-storage' ) . '">' . esc_html__( 'Open secure credential storage', 'ran-booster' ) . '</a>',
				array( 'feedback' => 'storage_route_changed' )
			)
		);
		return false;
	}

	private function record_storage_activity( string $action, bool $succeeded, string $reason ): void {
		$operation = match ( $action ) {
			'create-secure-storage' => 'storage.provision',
			'adopt-secure-storage'  => 'storage.adopt',
			'reset-empty-storage', 'reset-database-key' => 'storage.reset',
			'confirm-storage-site-origin' => 'storage.confirm_origin',
			default                 => null,
		};
		if ( null === $operation ) {
			return;
		}
		try {
			$store = $this->activity ?? new ActivityStore();
			if ( ! $store->available() ) {
				return;
			}
			$actor   = function_exists( 'get_current_user_id' ) ? max( 0, (int) get_current_user_id() ) : 0;
			$message = match ( $action ) {
				'create-secure-storage' => $succeeded
					? __( 'Encrypted credential storage created.', 'ran-booster' )
					: __( 'Encrypted credential storage setup did not complete.', 'ran-booster' ),
				'adopt-secure-storage'  => $succeeded
					? __( 'Encrypted credential storage recovered.', 'ran-booster' )
					: __( 'Encrypted credential storage recovery did not complete.', 'ran-booster' ),
				'reset-database-key'    => $succeeded
					? __( 'Orphaned database encryption key reset.', 'ran-booster' )
					: __( 'Database encryption key reset did not complete.', 'ran-booster' ),
				'confirm-storage-site-origin' => $succeeded
					? __( 'Credential storage confirmed for this site address.', 'ran-booster' )
					: __( 'Credential storage site address confirmation did not complete.', 'ran-booster' ),
				default                 => $succeeded
					? __( 'Empty credential storage reset.', 'ran-booster' )
					: __( 'Empty credential storage reset did not complete.', 'ran-booster' ),
			};
			$id = $store->begin(
				'',
				new ActivityRequest( $operation ),
				array(
					'subject_type'     => 'site',
					'subject_identity' => 'site',
					'adoption_token'   => null,
					'context'          => '',
					'purpose'          => null,
					'provenance'       => 'core',
					'actor'            => $actor,
				)
			);
			$store->complete( $id, $succeeded ? 'succeeded' : 'failed', $reason, $message );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Secure storage Activity not recorded.',
				$failure,
				array(
					'operation' => $operation,
					'step'      => 'activity',
				)
			);
		}
	}

	/** @param array{event: string, operation: string, step: string} $config */
	private function log_storage_outcome( array $config, bool $completed, string $outcome_code ): void {
		BoosterLogger::log(
			$completed
				? 'secrets storage ' . $config['step'] . ' completed'
				: 'secrets storage ' . $config['step'] . ' refused',
			array(
				'diagnostic_id' => $outcome_code,
				'event'         => $completed ? 'secrets_storage_' . $config['step'] . '_completed' : $config['event'],
				'operation'     => $config['operation'],
				'outcome_code'  => $outcome_code,
				'source'        => 'admin',
				'state'         => $completed ? 'succeeded' : 'failed',
				'step'          => $config['step'],
			)
		);
	}
}
