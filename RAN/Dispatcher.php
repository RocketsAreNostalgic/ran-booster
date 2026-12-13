<?php
/**
 * Core WordPress admin POST router owning top-level action dispatch and request boundaries across Core controllers.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use InvalidArgumentException;
use RAN\Activity\ActivityStore;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\DeploymentAdminController;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\PublicRepositoryLookupProfileStore;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryLocator;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\CredentialUsageReader;
use RAN\WordPress\WordPressUpdaterLock;

/**
 * Dispatches authenticated WordPress admin POST actions across Core settings,
 * packages, provider profiles, and deployment operations.
 */
class Dispatcher {
	private string $general_scope = 'all';
	private int $general_status   = 200;

	/**
	 * @var Dashboard
	 */

	private $dashboard;
	private PackageAdminController $package_admin;
	private ?TemporaryDebugCapture $debug_capture;
	private ?SecretsStorageProvisioner $secrets_storage;
	private ProviderProfileAdminController $provider_profiles;
	private DeploymentAdminController $deployment_admin;

	/**
	 * @param Dashboard             $dashboard Dashboard message target.
	 * @param ProviderRegistry $providers Provider catalog.
	 * @param SecretsFile      $secrets   Provider credential store.
	 * @param ManagedPackageWebhookAuthorityResolver $webhook_authorities  Stable webhook authority resolver.
	 * @param PackageAdminController                  $package_admin        Single-package browser owner.
	 * @param WordPressUpdaterLock                    $updater_lock         Shared package-authority mutation lock.
	 * @param DeploymentCoordinator|null              $deployment_coordinator Protected operator boundary.
	 * @param CredentialUsageReader|null              $credential_usage     Fail-closed managed-package usage reader.
	 * @param TemporaryDebugCapture|null               $debug_capture        Bounded Booster-only event capture.
	 */
	public function __construct(
		Dashboard $dashboard,
		ProviderRegistry $providers,
		SecretsFile $secrets,
		ManagedPackageWebhookAuthorityResolver $webhook_authorities,
		PackageAdminController $package_admin,
		WordPressUpdaterLock $updater_lock,
		?DeploymentCoordinator $deployment_coordinator = null,
		?CredentialUsageReader $credential_usage = null,
		?PublicRepositoryLookupProfileStore $public_lookup_profiles = null,
		?TemporaryDebugCapture $debug_capture = null,
		?CredentialExpiryObservationStore $expiry_observations = null,
		?SecretsStorageProvisioner $secrets_storage = null,
		?DeploymentAttemptRepository $deployment_attempts = null,
		?ProviderProfileAdminController $provider_profile_interaction = null,
		?\RAN\Activity\ActivityStore $activity = null,
		?DeploymentAdminController $deployment_admin = null
	) {
		$this->dashboard = $dashboard;

		$this->package_admin = $package_admin;

		$this->debug_capture = $debug_capture;

		$this->secrets_storage = $secrets_storage;

		$this->provider_profiles = $provider_profile_interaction ?? new ProviderProfileAdminController(
			$dashboard,
			$providers,
			$secrets,
			$webhook_authorities,
			$updater_lock,
			$credential_usage ?? new CredentialUsageReader(),
			$public_lookup_profiles ?? new PublicRepositoryLookupProfileStore(),
			$expiry_observations ?? new CredentialExpiryObservationStore(),
			activity: $activity
		);
		$this->deployment_admin  = $deployment_admin ?? new DeploymentAdminController(
			$dashboard,
			$deployment_coordinator,
			$deployment_attempts,
			updater_lock: $updater_lock
		);
	}

	/** @return void */
	public function dispatch_post_requests() {
		// The action's own results and messages come before any ran_booster_activity_recorded listener.
		ActivityStore::announce_after( fn () => $this->dispatch_post_request() );
	}

	private function dispatch_post_request(): void {
		// The selected action determines which nonce is verified before any mutation occurs.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only select the action here; each dispatched mutation verifies its own capability and action-specific nonce.
		if ( isset( $_POST['ran_booster'] ) && is_array( $_POST['ran_booster'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the selected action branch below.
			$request = $_POST['ran_booster'];
			$action  = isset( $request['action'] ) && is_string( $request['action'] )
				? $request['action']
				: '';

			if ( in_array( $action, array( 'save-general-settings', 'check-core-updates' ), true ) ) {
				$this->general_settings_action( $action, $request );
				return;
			}

			if ( 'generate-support-report' === $action ) {
				$this->generate_support_report( $request );
				return;
			}

			if ( 'overview-presentation' === $action ) {
				$this->overview_presentation( $request );
				return;
			}

			if ( 'run-troubleshooting' === $action ) {
				$this->run_troubleshooting( $request );

				return;
			}

			if ( 'manage-debug-capture' === $action ) {
				$this->manage_debug_capture( $request );

				return;
			}

			if ( 'create-secure-storage' === $action ) {
				$this->create_secure_storage( $request );

				return;
			}

			if ( 'adopt-secure-storage' === $action ) {
				$this->adopt_secure_storage( $request );

				return;
			}

			if ( 'reset-empty-storage' === $action ) {
				$this->reset_empty_storage( $request );

				return;
			}

			if ( 'save-public-lookup-profile' === $action ) {
				if ( $this->is_post_request() ) {
					$this->provider_profiles->manage_public_lookup_profile( $request, $this->is_htmx_request() );
				}

				return;
			}

			if ( 'validate-access-profile' === $action ) {
				if ( $this->is_post_request() ) {
					$this->provider_profiles->manage_credential_validation( $request, $this->is_htmx_request() );
				}

				return;
			}

			$credential_actions = array(
				'save-access-profile',
				'swap-access-profile',
				'delete-access-profile',
				'save-webhook-profile',
				'delete-webhook-profile',
			);

			if ( in_array( $action, $credential_actions, true ) ) {
				if ( $this->is_post_request() ) {
					$this->provider_profiles->manage_credential_profiles( $request );
				}

				return;
			}

			$deployment_actions = array(
				'reconcile-deployment-worker',
				'release-updater-lock',
				'request-deployment-runner',
				'resolve-needs-attention',
			);
			if ( in_array( $action, $deployment_actions, true ) ) {
				$request_method = $_SERVER['REQUEST_METHOD'] ?? null;
				$this->deployment_admin->manage_deployment_attempt(
					$action,
					$request,
					is_string( $request_method ) && 'POST' === strtoupper( $request_method )
				);

				return;
			}

			if ( in_array( $action, array( 'bulk-plugin', 'bulk-theme' ), true ) ) {
				$request_method = $_SERVER['REQUEST_METHOD'] ?? null;
				$redirect       = $this->package_admin->manage_bulk(
					$this->dashboard,
					$action,
					$request,
					is_string( $request_method ) && 'POST' === strtoupper( $request_method )
				);
				if ( is_string( $redirect ) ) {
					$this->redirect_to( $redirect );
				}

				return;
			}

			$package_actions = array(
				'install-plugin',
				'install-theme',
				'edit-plugin',
				'edit-theme',
				'update-plugin',
				'update-theme',
				'unlink-plugin',
				'unlink-theme',
				'unlink-delete-plugin',
				'unlink-delete-theme',
				'recover-plugin',
				'recover-theme',
			);
			if ( ! in_array( $action, $package_actions, true ) ) {
				return;
			}
			$request_method = $_SERVER['REQUEST_METHOD'] ?? null;
			$redirect       = $this->package_admin->manage(
				$this->dashboard,
				$action,
				$request,
				is_string( $request_method ) && 'POST' === strtoupper( $request_method )
			);
			if ( is_string( $redirect ) ) {
				$this->redirect_to( $redirect );
			}
		}
	}

	private function is_post_request(): bool {
		$request_method = $_SERVER['REQUEST_METHOD'] ?? null;

		return is_string( $request_method ) && 'POST' === strtoupper( $request_method );
	}

	protected function redirect_to( string $url ): never {
		ActivityStore::announce_held();
		$location = $this->htmx_location_header( $url );
		if ( is_string( $location ) ) {
			header( 'HX-Location: ' . $location );
			exit;
		}
		wp_safe_redirect( $url );
		exit;
	}

	protected function htmx_location_header( string $url ): ?string {
		if ( ! $this->is_htmx_request() ) {
			return null;
		}
		$scoped_edit = 'ran-booster-package-edit-region' === ( $_SERVER['HTTP_HX_TARGET'] ?? null );
		$target      = $scoped_edit ? '#ran-booster-package-edit-region' : '#wpbody-content';
		$payload     = array(
			'path'   => wp_make_link_relative( $url ),
			'target' => $target,
			'select' => $target,
			'swap'   => 'outerHTML show:none',
		);
		if ( $scoped_edit ) {
			$payload['push'] = 'false';
		}
		$location = wp_json_encode( $payload );

		return is_string( $location ) ? $location : null;
	}

	/** @param array<string,mixed> $request */
	private function overview_presentation( array $request ): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? null ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change the Overview preference.', 'ran-booster' ) );
		}
		$this->assert_htmx_nonce( 'ran-booster-overview-presentation', 'ran-booster-package-mutation-error' );
		check_admin_referer( 'ran-booster-overview-presentation' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The purpose nonce above protects this fixed destination.
		if ( 'ran-booster' !== ( $_GET['page'] ?? null ) || ! in_array( $request['presentation'] ?? null, array( 'dashboard', 'onboarding' ), true )
			|| array() !== array_diff( array_keys( $request ), array( 'action', 'presentation' ) ) ) {
			wp_die( esc_html__( 'Invalid Overview preference. Reload Overview and try again.', 'ran-booster' ) );
		}
		$value = $request['presentation'];
		update_option( \RAN\Admin\OnboardingPresenter::PRESENTATION_OPTION, $value, false );
		if ( get_option( \RAN\Admin\OnboardingPresenter::PRESENTATION_OPTION, null ) !== $value ) {
			wp_die( esc_html__( 'The Overview preference could not be saved. Try again.', 'ran-booster' ) );
		}
		$this->redirect_to( $this->admin_base_url() . '?page=ran-booster&tab=overview' );
	}

	/** @param array<string, mixed> $request */
	private function create_secure_storage( array $request ): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] )
			|| ! is_string( $_SERVER['REQUEST_METHOD'] )
			|| 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ) ) {
			return;
		}
		foreach ( array( 'manage_options', 'activate_plugins' ) as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to configure Booster storage.', 'ran-booster' ) );
			}
		}
		if ( PackageMutationGuard::file_mods_disabled() ) {
			wp_die( esc_html__( 'This site does not allow file changes, so Booster cannot change its secure storage.', 'ran-booster' ) );
		}

		$this->assert_htmx_nonce( 'ran-booster-create-secure-storage', 'ran-booster-package-mutation-error' );
		check_admin_referer( 'ran-booster-create-secure-storage' );
		if ( ! $this->storage_route_is_current( $request ) ) {
			return;
		}

		try {
			$result = null === $this->secrets_storage
				? SecretsStorageProvisioningResult::manual_required(
					'provisioner_unavailable',
					__( 'Automatic secure storage setup is unavailable.', 'ran-booster' )
				)
				: $this->secrets_storage->provision();
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'secrets storage setup failed',
				$failure,
				array(
					'diagnostic_id' => 'provisioning_failed',
					'event'         => 'secrets_storage_setup_failed',
					'operation'     => 'create_secure_storage',
					'outcome_code'  => 'provisioning_failed',
					'source'        => 'admin',
					'state'         => 'failed',
					'step'          => 'provision',
				)
			);
			$result = SecretsStorageProvisioningResult::manual_required(
				'provisioning_failed',
				__( 'Automatic secure storage setup could not be completed.', 'ran-booster' )
			);
		}

		if ( $result->requires_next_request_verification() ) {
			$this->redirect_to( $this->admin_base_url() . '?page=ran-booster-settings#ran-booster-storage' );
		}

		// Keep a failed attempt local to this protected POST response. Paths and
		// failure details never enter redirects, logs, transients or global notices.
		$this->dashboard->set_secrets_storage_provisioning_result( $result );
	}

	/** @param array<string, mixed> $request */
	private function adopt_secure_storage( array $request ): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] )
			|| ! is_string( $_SERVER['REQUEST_METHOD'] )
			|| 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ) ) {
			return;
		}
		foreach ( array( 'manage_options', 'activate_plugins' ) as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to recover Booster storage.', 'ran-booster' ) );
			}
		}
		if ( PackageMutationGuard::file_mods_disabled() ) {
			wp_die( esc_html__( 'This site does not allow file changes, so Booster cannot change its secure storage.', 'ran-booster' ) );
		}

		$this->assert_htmx_nonce( 'ran-booster-adopt-secure-storage', 'ran-booster-package-mutation-error' );
		check_admin_referer( 'ran-booster-adopt-secure-storage' );
		if ( ! $this->storage_route_is_current( $request ) ) {
			return;
		}
		$request = wp_unslash( $request );
		$token   = is_string( $request['recovery_token'] ?? null )
			? sanitize_text_field( $request['recovery_token'] )
			: '';

		try {
			$result = null === $this->secrets_storage
				? SecretsStorageProvisioningResult::manual_required(
					'provisioner_unavailable',
					__( 'Automatic storage recovery is unavailable.', 'ran-booster' )
				)
				: $this->secrets_storage->adopt_recovery( $token );
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'secrets storage recovery failed',
				$failure,
				array(
					'diagnostic_id' => 'recovery_failed',
					'event'         => 'secrets_storage_recovery_failed',
					'operation'     => 'adopt_secure_storage',
					'outcome_code'  => 'recovery_failed',
					'source'        => 'admin',
					'state'         => 'failed',
					'step'          => 'adopt',
				)
			);
			$result = SecretsStorageProvisioningResult::manual_required(
				'recovery_failed',
				__( 'Automatic storage recovery could not be completed.', 'ran-booster' )
			);
		}

		if ( $result->requires_next_request_verification() ) {
			$this->redirect_to( $this->admin_base_url() . '?page=ran-booster-settings#ran-booster-storage' );
		}

		$this->dashboard->set_secrets_storage_provisioning_result( $result );
	}

	/** @param array<string, mixed> $request */
	private function reset_empty_storage( array $request ): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] )
			|| ! is_string( $_SERVER['REQUEST_METHOD'] )
			|| 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ) ) {
			return;
		}
		foreach ( array( 'manage_options', 'activate_plugins' ) as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to reset Booster storage.', 'ran-booster' ) );
			}
		}
		if ( PackageMutationGuard::file_mods_disabled() ) {
			wp_die( esc_html__( 'This site does not allow file changes, so Booster cannot change its secure storage.', 'ran-booster' ) );
		}

		$this->assert_htmx_nonce( 'ran-booster-reset-empty-storage', 'ran-booster-package-mutation-error' );
		check_admin_referer( 'ran-booster-reset-empty-storage' );
		if ( ! $this->storage_route_is_current( $request ) ) {
			return;
		}
		$request      = wp_unslash( $request );
		$confirmation = is_string( $request['reset_confirmation'] ?? null )
			? $request['reset_confirmation']
			: '';

		try {
			$result = null === $this->secrets_storage
				? SecretsStorageProvisioningResult::manual_required(
					'provisioner_unavailable',
					__( 'Empty credential storage reset is unavailable.', 'ran-booster' )
				)
				: $this->secrets_storage->reset_orphaned_storage( $confirmation );
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'secrets storage reset failed',
				$failure,
				array(
					'diagnostic_id' => 'storage_reset_failed',
					'event'         => 'secrets_storage_reset_failed',
					'operation'     => 'reset_empty_storage',
					'outcome_code'  => 'storage_reset_failed',
					'source'        => 'admin',
					'state'         => 'failed',
					'step'          => 'reset',
				)
			);
			$result = SecretsStorageProvisioningResult::manual_required(
				'storage_reset_failed',
				__( 'Empty credential storage could not be reset safely.', 'ran-booster' )
			);
		}

		if ( 'storage_reset' === $result->code() ) {
			$this->redirect_to( $this->admin_base_url() . '?page=ran-booster-settings#ran-booster-storage' );
		}

		$this->dashboard->set_secrets_storage_provisioning_result( $result );
	}

	/** @param array<string,mixed> $request */
	private function general_settings_action( string $action, array $request ): void {
		$this->general_status = 200;
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? null ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ( 'check-core-updates' === $action && ! current_user_can( 'update_plugins' ) ) ) {
			wp_die( esc_html__( 'You cannot perform this Settings action.', 'ran-booster' ) );
		}
		$nonce_action   = 'save-general-settings' === $action ? 'ran-booster-save-general-settings' : 'ran-booster-check-core-updates';
		$allowed_scopes = array( 'hide_github', 'self_update_discovery', 'numeric', 'branch_sources', 'deployment_failure_emails' );
		if ( 'save-general-settings' === $action ) {
			$requested_scope = is_string( $request['scope'] ?? null ) && in_array( $request['scope'], $allowed_scopes, true )
				? $request['scope']
				: 'all';
			\RAN\Admin\Component\NonceField::assert_htmx_nonce(
				$nonce_action,
				'_wpnonce',
				'all' === $requested_scope ? 'ran-booster-general-error' : 'ran-booster-general-' . $requested_scope . '-error',
				function ( string $message ) use ( $requested_scope ): never {
					$this->general_scope  = $requested_scope;
					$this->general_status = 422;
					$this->dashboard->record_general_settings_failure( $requested_scope, $message );
					$this->respond_to_htmx_general_settings( false );
				}
			);
		} else {
			$this->assert_htmx_nonce( $nonce_action, 'ran-booster-package-mutation-error' );
		}
		check_admin_referer( $nonce_action );
		$keys = 'save-general-settings' === $action ? array( 'action', 'token', 'preferences' ) : array( 'action' );
		if ( 'save-general-settings' === $action && array_key_exists( 'scope', $request ) ) {
			if ( ! is_string( $request['scope'] ) || ! in_array( $request['scope'], $allowed_scopes, true ) ) {
				wp_die( esc_html__( 'Invalid Settings request. Reload Settings and try again.', 'ran-booster' ) );
			}
			$keys[] = 'scope';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The purpose nonce protects the fixed Settings route.
		if ( 'ran-booster-settings' !== ( $_GET['page'] ?? null ) || array() !== array_diff( array_keys( $request ), $keys ) || count( $request ) !== count( $keys ) ) {
			wp_die( esc_html__( 'Invalid Settings request. Reload Settings and try again.', 'ran-booster' ) );
		}
		if ( 'check-core-updates' === $action ) {
			$this->dashboard->post_check_core_updates();
		} else {
			$this->general_scope = $request['scope'] ?? 'all';
			$saved               = $this->dashboard->post_save_general_settings( wp_unslash( $request ) );
			if ( $this->is_htmx_request() ) {
				$this->respond_to_htmx_general_settings( $saved );
			}
			if ( $saved ) {
				$this->redirect_to( $this->admin_base_url() . '?page=ran-booster-settings&general_saved=1#ran-booster-general-heading' );
			}
		}
	}

	/** @param array<string, mixed> $request */
	private function storage_route_is_current( array $request ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Each storage action verified its purpose nonce before this route/payload check.
		$page   = $_GET['page'] ?? null;
		$action = $request['action'] ?? null;
		$fields = match ( $action ) {
			'create-secure-storage' => array( 'action' ),
			'adopt-secure-storage' => array( 'action', 'recovery_token' ),
			'reset-empty-storage' => array( 'action', 'reset_confirmation' ),
			default => array(),
		};
		if ( 'ran-booster-settings' === $page && array() !== $fields
			&& array() === array_diff( array_keys( $request ), $fields )
			&& count( $request ) === count( array_filter( $request, 'is_string' ) ) ) {
			return true;
		}
		$this->dashboard->add_message(
			new \WP_Error(
				'ran_booster_storage_route_changed',
				__( 'Storage controls have moved. Open Settings → Secure credential storage and submit a fresh form.', 'ran-booster' ) . ' <a href="' . esc_url( $this->admin_base_url() . '?page=ran-booster-settings#ran-booster-storage' ) . '">' . esc_html__( 'Open secure credential storage', 'ran-booster' ) . '</a>'
			)
		);
		return false;
	}

	/** @param array<string, mixed> $request */
	private function manage_debug_capture( array $request ): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] )
			|| ! is_string( $_SERVER['REQUEST_METHOD'] )
			|| 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to manage logging capture.', 'ran-booster' ) );
		}

		$this->assert_htmx_nonce( 'ran-booster-manage-debug-capture', 'ran-booster-debug-capture-error' );
		check_admin_referer( 'ran-booster-manage-debug-capture' );
		$request   = wp_unslash( $request );
		$operation = is_string( $request['operation'] ?? null )
			? sanitize_key( $request['operation'] )
			: '';
		if ( ! in_array( $operation, array( 'start', 'stop', 'delete' ), true ) ) {
			return;
		}
		$htmx_request = $this->is_htmx_request() && in_array( $operation, array( 'start', 'stop' ), true );

		try {
			if ( null === $this->debug_capture ) {
				throw new \RuntimeException();
			}

			match ( $operation ) {
				'start' => $this->debug_capture->start(),
				'stop' => $this->debug_capture->stop(),
				'delete' => $this->debug_capture->delete(),
			};
		} catch ( \Throwable $failure ) {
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
				$this->respond_to_htmx_debug_capture(
					null,
					__( 'Booster could not update the temporary logging capture. No deployment was interrupted.', 'ran-booster' ),
					500
				);
			}

			$this->dashboard->add_failure_message(
				new \WP_Error(
					'ran_booster_debug_capture_unavailable',
					__( 'Booster could not update the temporary logging capture. No deployment was interrupted.', 'ran-booster' )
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
			$this->respond_to_htmx_debug_capture( $message, null, 200 );
		}

		$this->redirect_to( $this->admin_base_url() . '?page=ran-booster&tab=troubleshooting&panel=logging' );
	}

	/** @param array<string,mixed> $request */
	private function generate_support_report( array $request ): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? null ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to generate a diagnostic report.', 'ran-booster' ) );
		}
		$this->assert_htmx_nonce( 'ran-booster-generate-support-report', 'ran-booster-package-mutation-error' );
		check_admin_referer( 'ran-booster-generate-support-report' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Purpose nonce above protects this fixed POST route.
		if ( ( $_GET['page'] ?? null ) !== 'ran-booster' || ( $_GET['tab'] ?? null ) !== 'troubleshooting' || ( $_GET['panel'] ?? null ) !== 'support-report'
			|| array_keys( $request ) !== array( 'action' ) ) {
			wp_die( esc_html__( 'Invalid diagnostic report request. Open Diagnostic report and try again.', 'ran-booster' ) );
		}
		$this->dashboard->post_generate_support_report();
	}

	/**
	 * Run provider troubleshooting diagnostics on an authenticated admin POST request.
	 *
	 * @param array<string, mixed> $request
	 */
	private function run_troubleshooting( array $request ): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] )
			|| ! is_string( $_SERVER['REQUEST_METHOD'] )
			|| 'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ) ) {
			return;
		}
		foreach ( array( 'manage_options', 'activate_plugins', 'install_plugins', 'update_plugins', 'install_themes', 'update_themes' ) as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to run troubleshooting.', 'ran-booster' ) );
			}
		}

		$this->assert_htmx_nonce( 'ran-booster-run-troubleshooting', 'ran-booster-troubleshooting-diagnostics-error' );
		check_admin_referer( 'ran-booster-run-troubleshooting' );

		if ( ! isset( $request['provider'] ) || ! is_string( $request['provider'] ) ) {
			return;
		}

		foreach ( array( 'credential_id', 'repository' ) as $optional_field ) {
			if ( isset( $request[ $optional_field ] ) && ! is_string( $request[ $optional_field ] ) ) {
				return;
			}
		}

		$provider      = wp_unslash( $request['provider'] );
		$credential_id = isset( $request['credential_id'] ) ? trim( wp_unslash( $request['credential_id'] ) ) : null;
		$repository    = isset( $request['repository'] ) ? wp_unslash( $request['repository'] ) : null;
		$credential_id = '' === $credential_id ? null : $credential_id;
		$repository    = '' === $repository ? null : $repository;

		if ( strlen( $provider ) > 32
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $provider )
			|| ( null !== $credential_id && ( strlen( $credential_id ) > ProviderDiagnosticRequest::MAX_CREDENTIAL_ID_BYTES || 1 === preg_match( '/[\x00-\x1F\x7F]/', $credential_id ) ) )
		) {
			return;
		}

		if ( null !== $repository ) {
			try {
				$repository = RepositoryLocator::require_valid( $repository );
			} catch ( \InvalidArgumentException ) {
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

		if ( $this->is_htmx_request() ) {
			$this->respond_to_htmx_diagnostics( $this->dashboard->troubleshooting_succeeded() );
		}
	}

	protected function respond_to_htmx_general_settings( bool $saved ): never {
		if ( 200 !== $this->general_status ) {
			status_header( $this->general_status );
		}
		$scope = $this->general_scope;
		if ( $saved ) {
			header( 'HX-Trigger-After-Swap: ' . wp_json_encode( array( 'ran-booster:admin-mutation-success' => array( 'message' => 'numeric' === $scope ? __( 'Numeric settings saved.', 'ran-booster' ) : ( 'all' === $scope ? __( 'Settings saved.', 'ran-booster' ) : __( 'Setting saved.', 'ran-booster' ) ) ) ) ) );
		}
		echo $this->dashboard->render_general_settings_region( $saved, $scope ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core-owned escaped view fragment.
		exit;
	}

	private function assert_htmx_nonce( string $action, ?string $error_region_id = null ): void {
		\RAN\Admin\Component\NonceField::assert_htmx_nonce(
			$action,
			'_wpnonce',
			$error_region_id,
			fn ( string $message ): never => $this->respond_to_htmx_expired_nonce( $message, $error_region_id )
		);
	}

	protected function respond_to_htmx_expired_nonce( string $message, ?string $error_region_id = null ): never {
		\RAN\Admin\Component\NonceField::respond_htmx_expired( $message, $error_region_id );
	}

	private function admin_base_url(): string {
		return is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
	}

	private function is_htmx_request(): bool {
		$header = $_SERVER['HTTP_HX_REQUEST'] ?? null;

		return is_string( $header ) && 'true' === strtolower( trim( $header ) );
	}

	/**
	 * Respond to the explicit logging capture enhancement. The named event is
	 * success-only; failures keep their explanation beside the capture controls.
	 */
	protected function respond_to_htmx_debug_capture( ?string $message, ?string $error, int $status ): never {
		status_header( $status );
		if ( null !== $message ) {
			header(
				'HX-Trigger-After-Swap: ' . wp_json_encode(
					array(
						'ran-booster:admin-mutation-success' => array(
							'message' => $message,
						),
					)
				)
			);
		}

		echo $this->dashboard->render_debug_capture_region( $error ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core-owned, escaped view fragment.
		exit;
	}

	/**
	 * Return the Core-owned diagnostics panel. A warning, partial, or failed
	 * result remains visible in that panel and deliberately emits no toast.
	 */
	protected function respond_to_htmx_diagnostics( bool $succeeded ): never {
		ActivityStore::announce_held();
		if ( $succeeded ) {
			header(
				'HX-Trigger-After-Swap: ' . wp_json_encode(
					array(
						'ran-booster:admin-mutation-success' => array(
							'message' => __( 'Diagnostics completed successfully.', 'ran-booster' ),
						),
					)
				)
			);
		}

		echo $this->dashboard->render_troubleshooting_diagnostics_region(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core-owned, escaped view fragment.
		exit;
	}
}
