<?php
/**
 * Core WordPress admin POST router owning top-level action dispatch and request boundaries across Core controllers.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\Activity\ActivityStore;
use RAN\Admin\Component\NonceField;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\DeploymentAdminController;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\PublicRepositoryLookupProfileStore;
use RAN\Admin\SettingsAdminController;
use RAN\Admin\TroubleshootingAdminController;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Storage\CredentialUsageReader;
use RAN\WordPress\WordPressUpdaterLock;

/**
 * Dispatches authenticated WordPress admin POST actions across Core settings,
 * troubleshooting, provider profile, deployment, and package controllers.
 */
class Dispatcher {
	/** @var list<string> */
	private const array CREDENTIAL_ACTIONS = array(
		'save-access-profile',
		'swap-access-profile',
		'delete-access-profile',
		'save-webhook-profile',
		'delete-webhook-profile',
	);

	/** @var list<string> */
	private const array DEPLOYMENT_ACTIONS = array(
		'reconcile-deployment-worker',
		'release-updater-lock',
		'request-deployment-runner',
		'resolve-needs-attention',
	);

	/** @var list<string> */
	private const array PACKAGE_ACTIONS = array(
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

	private string $general_scope = 'all';
	private int $general_status   = 200;

	private Dashboard $dashboard;
	private PackageAdminController $package_admin;
	private ProviderProfileAdminController $provider_profiles;
	private DeploymentAdminController $deployment_admin;
	private SettingsAdminController $settings_admin;
	private TroubleshootingAdminController $troubleshooting_admin;

	/**
	 * @param Dashboard                              $dashboard              Dashboard message target.
	 * @param ProviderRegistry                       $providers              Provider catalog.
	 * @param SecretsFile                            $secrets                Provider credential store.
	 * @param ManagedPackageWebhookAuthorityResolver $webhook_authorities    Stable webhook authority resolver.
	 * @param PackageAdminController                 $package_admin          Single-package browser owner.
	 * @param WordPressUpdaterLock                   $updater_lock           Shared package-authority mutation lock.
	 * @param DeploymentCoordinator|null             $deployment_coordinator Protected operator boundary.
	 * @param CredentialUsageReader|null             $credential_usage       Fail-closed managed-package usage reader.
	 * @param TemporaryDebugCapture|null             $debug_capture          Bounded Booster-only event capture.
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
		?ActivityStore $activity = null,
		?DeploymentAdminController $deployment_admin = null
	) {
		$this->dashboard             = $dashboard;
		$this->package_admin         = $package_admin;
		$this->provider_profiles     = $provider_profile_interaction ?? new ProviderProfileAdminController(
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
		$this->deployment_admin      = $deployment_admin ?? new DeploymentAdminController(
			$dashboard,
			$deployment_coordinator,
			$deployment_attempts,
			updater_lock: $updater_lock
		);
		$this->settings_admin        = new SettingsAdminController(
			$dashboard,
			$secrets_storage,
			$this->redirect_to( ... ),
			$this->assert_htmx_nonce( ... ),
			function ( bool $saved, string $scope, int $status ): never {
				$this->general_scope  = $scope;
				$this->general_status = $status;
				$this->respond_to_htmx_general_settings( $saved );
			}
		);
		$this->troubleshooting_admin = new TroubleshootingAdminController(
			$dashboard,
			$debug_capture,
			$this->redirect_to( ... ),
			$this->assert_htmx_nonce( ... ),
			$this->respond_to_htmx_debug_capture( ... ),
			$this->respond_to_htmx_diagnostics( ... )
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
		if ( ! isset( $_POST['ran_booster'] ) || ! is_array( $_POST['ran_booster'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in the selected action branch below.
		$request = $_POST['ran_booster'];
		$action  = isset( $request['action'] ) && is_string( $request['action'] ) ? $request['action'] : '';
		$is_post = $this->is_post_request();
		$is_htmx = $this->is_htmx_request();

		if ( in_array( $action, SettingsAdminController::ACTIONS, true ) ) {
			$this->settings_admin->handle( $action, $request, $is_post, $is_htmx );
			return;
		}

		if ( in_array( $action, TroubleshootingAdminController::ACTIONS, true ) ) {
			$this->troubleshooting_admin->handle( $action, $request, $is_post, $is_htmx );
			return;
		}

		if ( 'save-public-lookup-profile' === $action ) {
			if ( $is_post ) {
				$this->provider_profiles->manage_public_lookup_profile( $request, $is_htmx );
			}
			return;
		}

		if ( 'validate-access-profile' === $action ) {
			if ( $is_post ) {
				$this->provider_profiles->manage_credential_validation( $request, $is_htmx );
			}
			return;
		}

		if ( in_array( $action, self::CREDENTIAL_ACTIONS, true ) ) {
			if ( $is_post ) {
				$this->provider_profiles->manage_credential_profiles( $request );
			}
			return;
		}

		if ( in_array( $action, self::DEPLOYMENT_ACTIONS, true ) ) {
			$this->deployment_admin->manage_deployment_attempt( $action, $request, $is_post );
			return;
		}

		if ( in_array( $action, array( 'bulk-plugin', 'bulk-theme' ), true ) ) {
			$redirect = $this->package_admin->manage_bulk( $this->dashboard, $action, $request, $is_post );
			if ( is_string( $redirect ) ) {
				$this->redirect_to( $redirect );
			}
			return;
		}

		if ( ! in_array( $action, self::PACKAGE_ACTIONS, true ) ) {
			return;
		}

		$redirect = $this->package_admin->manage( $this->dashboard, $action, $request, $is_post );
		if ( is_string( $redirect ) ) {
			$this->redirect_to( $redirect );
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
		NonceField::assert_htmx_nonce(
			$action,
			'_wpnonce',
			$error_region_id,
			fn ( string $message ): never => $this->respond_to_htmx_expired_nonce( $message, $error_region_id )
		);
	}

	protected function respond_to_htmx_expired_nonce( string $message, ?string $error_region_id = null ): never {
		NonceField::respond_htmx_expired( $message, $error_region_id );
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
