<?php
/**
 * Headless application service for General Settings, paused-source counts, and Secure credential storage projections.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use InvalidArgumentException;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\WordPress\CoreSelfUpdatePolicy;
use Throwable;

/**
 * Executes General Settings saves, Core update checks, paused-package counts, and storage status projections independent of HTTP transport.
 *
 * @internal Shared by RAN\Dashboard and future headless adapters.
 */
final readonly class GeneralSettingsAdminService {
	/** @var list<string> */
	private const array ALLOWED_SCOPES = array(
		'all',
		'hide_github',
		'self_update_discovery',
		'numeric',
		'branch_sources',
		'deployment_failure_emails',
	);

	public function __construct(
		private ?PluginRepository $plugins = null,
		private ?ThemeRepository $themes = null,
		private ?GeneralPreferenceStore $general_preferences = null,
		private ?GitHubVisibility $github_visibility = null,
		private ?CoreSelfUpdateStatus $core_updates = null,
		private ?SecretsStorageProvisioner $secrets_storage = null
	) {}

	/**
	 * Build the General Settings view model from saved preferences, GitHub visibility, Core self-update status, and request feedback.
	 *
	 * @param array{
	 *   feedback: ?string,
	 *   errors: array<string, string>,
	 *   attempted: array<string, string>,
	 *   failed_scope: ?string,
	 *   save_level_error: bool
	 * } $state
	 * @return array<string, mixed>
	 */
	public function view_data( array $state, string $plugin_file, string $plugin_version ): array {
		$preferences = $this->general_preferences ?? new GeneralPreferenceStore();
		$feedback    = $state['feedback'];
		try {
			$snapshot   = $preferences->view_snapshot();
			$projection = $snapshot['fields'];
			$token      = $snapshot['token'];
			$tokens     = $snapshot['tokens'];
			if ( $snapshot['malformed'] ) {
				$feedback = __( 'The saved Settings document is malformed. Runtime safety defaults remain in effect; no values were repaired.', 'ran-booster' );
			}
		} catch ( Throwable $failure ) {
			$this->log_admin_exception( 'General Settings snapshot unavailable.', $failure, 'general_settings', 'view_snapshot' );
			$projection = array();
			$token      = '';
			$tokens     = array();
		}
		$visibility = array(
			'hidden'   => false,
			'eligible' => false,
			'reason'   => 'provider_registry_unknown',
		);
		try {
			$visibility = $this->github_visibility?->projection() ?? $visibility;
		} catch ( Throwable $failure ) {
			$this->log_admin_exception( 'GitHub visibility projection unavailable.', $failure, 'general_settings', 'github_visibility' );
			$visibility['hidden'] = false;
			// Unavailable local evidence keeps ordinary GitHub access visible.
		}
		$status                      = $this->core_updates?->diagnostics() ?? array();
		$status['installed_version'] = $plugin_version;
		$url                         = null;
		if ( 'enabled' === ( $status['effective_mode'] ?? null ) && 'active' === ( $status['updater_state'] ?? null )
			&& is_string( $status['offered_version'] ?? null ) && current_user_can( 'update_plugins' ) ) {
			$basename = plugin_basename( $plugin_file );
			$path     = 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $basename );
			$url      = wp_nonce_url( is_multisite() ? network_admin_url( $path ) : admin_url( $path ), 'upgrade-plugin_' . $basename );
		}

		return array(
			'general_settings'         => $projection,
			'general_token'            => $token,
			'general_tokens'           => $tokens,
			'general_feedback'         => $feedback,
			'general_errors'           => $state['errors'],
			'general_attempted'        => $state['attempted'],
			'general_failed_scope'     => $state['failed_scope'],
			'general_save_level_error' => $state['save_level_error'],
			'github_visibility'        => $visibility,
			'core_update_status'       => $status,
			'check_available'          => null !== $this->core_updates && $this->core_updates->can_check() && current_user_can( 'update_plugins' ),
			'native_update_url'        => $url,
			'development_site'         => PackageSourceGate::is_development_site(),
			'site_address'             => GeneralPreferenceStore::site_address(),
			'paused_counts'            => $this->paused_counts(),
		);
	}

	/**
	 * Count managed plugins and themes paused by each source gate setting on this site.
	 *
	 * @return array<string, array{plugin: int, theme: int}>
	 */
	public function paused_counts(): array {
		$empty  = array( 'branch_sources' => array_fill_keys( array( 'plugin', 'theme' ), 0 ) );
		$counts = $empty;
		if ( PackageSourceGate::allows( 'branch_sources' ) ) {
			return $empty; // Nothing can be paused, so no package read.
		}
		try {
			$managed = array(
				'plugin' => $this->plugins?->all_booster_plugins() ?? array(),
				'theme'  => $this->themes?->all_booster_themes() ?? array(),
			);
			foreach ( $managed as $type => $packages ) {
				foreach ( $packages as $package ) {
					if ( PackageSourceGate::pauses_package( $package ) ) {
						++$counts['branch_sources'][ $type ];
					}
				}
			}
		} catch ( PackageStorageFailure | InvalidArgumentException $failure ) {
			BoosterLogger::log_exception(
				'Paused package count unavailable.',
				$failure,
				array(
					'operation'    => 'paused_counts',
					'outcome_code' => 'packages_unavailable',
				)
			);
			return $empty; // No partial count.
		}

		return $counts;
	}

	/**
	 * Validate and persist a General Settings submission, clearing cached update offers when discovery or branch sources pause.
	 *
	 * @param array<string, mixed> $request
	 * @return array{
	 *   saved: bool,
	 *   attempted: array<string, string>,
	 *   errors: array<string, string>,
	 *   failed_scope: ?string,
	 *   save_level_error: bool,
	 *   feedback: ?string
	 * }
	 */
	public function save( array $request, string $plugin_file, string $plugin_version ): array {
		$preferences  = $this->general_preferences ?? new GeneralPreferenceStore();
		$values       = $request['preferences'] ?? null;
		$token        = $request['token'] ?? null;
		$scope        = $request['scope'] ?? 'all';
		$failed_scope = is_string( $scope ) ? $scope : 'all';
		$attempted    = array();
		$errors       = array();

		if ( ! is_array( $values ) || ! is_string( $token ) || ! is_string( $scope ) || ! in_array( $scope, self::ALLOWED_SCOPES, true ) || null === $this->github_visibility ) {
			$this->log_general_save( 'save_settings', 'invalid_request' );

			return array(
				'saved'            => false,
				'attempted'        => $attempted,
				'errors'           => $errors,
				'failed_scope'     => $failed_scope,
				'save_level_error' => true,
				'feedback'         => __( 'Settings could not be saved. Reload the page and try again.', 'ran-booster' ),
			);
		}

		$fields = $preferences->projection();
		foreach ( $fields as $key => $field ) {
			$request_key = 'max_download_bytes' === $key ? 'max_download_mib' : $key;
			if ( ! $field['locked'] && is_string( $values[ $request_key ] ?? null ) ) {
				$attempted[ $key ] = substr( $values[ $request_key ], 0, 32 );
				if ( null === $preferences->parse_submission( array( $request_key => $values[ $request_key ] ), array( $key ) ) ) {
					$errors[ $key ] = __( 'Enter a valid value within the displayed limits.', 'ran-booster' );
				}
			}
		}

		$result    = $preferences->save( $token, $values, $this->github_visibility->with_management_admission_lock( ... ), $this->github_visibility->github_hide_eligible( ... ), $scope );
		$saved     = in_array( $result, array( 'saved', 'unchanged' ), true );
		$sources   = 'branch_sources' === $scope;
		$discovery = $saved && in_array( $scope, array( 'all', 'self_update_discovery' ), true )
			? CoreSelfUpdatePolicy::detect( $plugin_file, $plugin_version, true )->allows_native_discovery()
			: null;
		$paused    = $sources && ! PackageSourceGate::allows( $scope );
		$state     = $sources ? ( $paused ? 'paused' : 'allowed' ) : ( null === $discovery ? null : ( $discovery ? 'discovery_allowed' : 'discovery_disabled' ) );

		if ( $saved ) {
			// The live descriptor admission fence remains authoritative even if local offer removal fails.
			if ( false === $discovery ) {
				try {
					delete_site_transient( 'update_plugins' );
				} catch ( Throwable $exception ) {
					$this->log_general_save( 'save_' . $scope, $result, $state, $exception );

					return array(
						'saved'            => false,
						'attempted'        => $attempted,
						'errors'           => $errors,
						'failed_scope'     => $failed_scope,
						'save_level_error' => true,
						'feedback'         => __( 'Settings saved; cached update offers could not be cleared. Discovery remains disabled.', 'ran-booster' ),
					);
				}
			}
			if ( $paused ) {
				// Paused downloads stay blocked regardless; this only removes offers made before the pause.
				try {
					delete_site_transient( 'update_plugins' );
					delete_site_transient( 'update_themes' );
				} catch ( Throwable $exception ) {
					$this->log_general_save( 'save_' . $scope, $result, $state, $exception );

					return array(
						'saved'            => false,
						'attempted'        => $attempted,
						'errors'           => $errors,
						'failed_scope'     => $failed_scope,
						'save_level_error' => true,
						'feedback'         => __( 'Settings saved; cached update offers could not be cleared. Updates remain paused.', 'ran-booster' ),
					);
				}
			}
			$this->log_general_save( 'save_' . $scope, $result, $state );

			return array(
				'saved'            => true,
				'attempted'        => array(),
				'errors'           => $errors,
				'failed_scope'     => null,
				'save_level_error' => false,
				'feedback'         => null,
			);
		}

		$this->log_general_save( 'save_' . $scope, $result, $state );

		return array(
			'saved'            => false,
			'attempted'        => $attempted,
			'errors'           => $errors,
			'failed_scope'     => $failed_scope,
			'save_level_error' => 'invalid' !== $result || array() === $errors,
			'feedback'         => 'stale' === $result
				? __( 'Settings changed or GitHub eligibility changed. Review the current values and save again.', 'ran-booster' )
				: __( 'Settings were not saved. Check the fields or reload the page and try again.', 'ran-booster' ),
		);
	}

	/** Run a Core self-update check and return the operator-facing status sentence. */
	public function check_core_updates(): string {
		$result = $this->core_updates?->check() ?? array(
			'outcome' => 'failed',
			'code'    => 'unavailable',
		);

		return 'success' === $result['outcome']
			? __( 'The Core updates check completed.', 'ran-booster' )
			: __( 'The Core updates check did not complete successfully. Review the check status below.', 'ran-booster' );
	}

	/** Render the OOB Core self-update development notice slot HTML, or null when fresh policy detection fails. */
	public function self_update_development_notice_html( string $plugin_file, string $plugin_version ): ?string {
		try {
			$policy = CoreSelfUpdatePolicy::detect( $plugin_file, $plugin_version, true );
		} catch ( Throwable $failure ) {
			$this->log_admin_exception( 'Core self-update policy detection failed.', $failure, 'general_settings', 'self_update_policy' );
			return null;
		}
		$notice = new CoreSelfUpdateDevelopmentNotice( $policy, AdminRoutes::submenu_hook( 'ran-booster-settings' ) );
		ob_start();
		$notice->render_shell_inline();

		return '<div id="ran-booster-core-development-notice-slot" hx-swap-oob="true">' . (string) ob_get_clean() . '</div>';
	}

	/** Resolve current secrets storage status, reusing a cached result when already checked in this request. */
	public function storage_status( ?SecretsStorageProvisioningResult $current, bool $log_diagnostics = true ): ?SecretsStorageProvisioningResult {
		if ( null !== $current || null === $this->secrets_storage ) {
			return $current;
		}
		try {
			$result = $this->secrets_storage->status();
			if ( $log_diagnostics ) {
				$this->log_secrets_storage_diagnostic( $result );
			}
			return $result;
		} catch ( Throwable $failure ) {
			$this->log_admin_exception( 'Secrets storage status unavailable.', $failure, 'secrets_storage', 'storage_status', 'storage_status_unavailable' );

			return SecretsStorageProvisioningResult::unsupported(
				'storage_status_unavailable',
				__( 'Storage status is unavailable. No setup or recovery action has been performed.', 'ran-booster' )
			);
		}
	}

	/**
	 * Build the Settings Secure credential storage setup card projection.
	 *
	 * @return array<string, mixed>
	 */
	public function storage_setup_payload(
		SecretsStorageProvisioningResult $result,
		string $settings_url,
		string $abspath,
		bool $can_activate_plugins
	): array {
		try {
			$recovery = $can_activate_plugins && null !== $this->secrets_storage ? $this->secrets_storage->recovery_state( $result ) : null;
		} catch ( Throwable $failure ) {
			$this->log_admin_exception( 'Secrets storage recovery state unavailable.', $failure, 'secrets_storage', 'recovery_state' );
			$recovery = null;
		}

		return ( new SecretsStorageSetupPresenter() )->build(
			$result,
			$settings_url,
			$abspath,
			$can_activate_plugins,
			$recovery
		);
	}

	/**
	 * @return array{status: string, reason_code: string, message: string, url: string, file_mods_disabled: bool}|null
	 */
	public function storage_summary( ?SecretsStorageProvisioningResult $result, string $settings_url ): ?array {
		return null === $result ? null : array(
			'status'             => $result->status(),
			'reason_code'        => $result->code(),
			'message'            => $result->message(),
			'url'                => $settings_url,
			'file_mods_disabled' => PackageMutationGuard::file_mods_disabled(),
		);
	}

	/**
	 * Read-only configuration projection for Troubleshooting Installation & Support Report; never starts authentication or recovery.
	 *
	 * @return array{state: string, message: string, url?: string, details?: array<string, string>}
	 */
	public function storage_installation_projection( ?SecretsStorageProvisioningResult $result, string $settings_url ): array {
		$projection = array(
			'state'   => 'unknown',
			'message' => __( 'Storage health has not been checked in this request.', 'ran-booster' ),
		);
		if ( null !== $result ) {
			$projection['state'] = match ( $result->status() ) {
				'path_configured' => 'configured',
				'storage_healthy' => 'healthy',
				'setup_available', 'storage_needs_attention', 'manual_required' => 'actionable',
				'unsupported' => 'unavailable',
				default => 'unknown',
			};
			$projection['message'] = $result->message();
			if ( 'actionable' === $projection['state'] ) {
				$projection['url'] = $settings_url;
			}
		}
		if ( CredentialAuthority::held() ) {
			foreach ( array( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) as $constant ) {
				if ( defined( $constant ) ) {
					$projection['details'] = array( 'configuration' => $constant );
					$facts                 = ( $this->secrets_storage ?? new SecretsStorageProvisioner() )->configuration_facts();
					if ( null !== $facts ) {
						$projection['details']['configured_location'] = dirname( $facts['path'] );
						$projection['details']['storage_file']        = $facts['path'];
						$projection['details']['path_source']         = $facts['source'];
					}
					break;
				}
			}
		}

		return $projection;
	}

	/** Log stable, pathless diagnostic codes when secure storage needs attention or manual setup. */
	public function log_secrets_storage_diagnostic( SecretsStorageProvisioningResult $result ): void {
		if ( ! in_array(
			$result->status(),
			array(
				SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION,
				SecretsStorageProvisioningResult::MANUAL_REQUIRED,
				SecretsStorageProvisioningResult::UNSUPPORTED,
			),
			true
		) ) {
			return;
		}

		BoosterLogger::log(
			'secrets storage diagnostic reported',
			array(
				'diagnostic_id' => $result->code(),
				'event'         => 'secrets_storage_diagnostic',
				'outcome_code'  => $result->code(),
				'source'        => 'admin',
				'state'         => $result->status(),
				'step'          => 'storage_status',
			)
		);
	}

	/** One codes-only line per General Settings save; a failure to clear cached offers adds its step, class and code. */
	private function log_general_save( string $operation, string $outcome, ?string $state = null, ?Throwable $clear_failure = null ): void {
		$context = array_filter(
			array(
				'operation'    => $operation,
				'outcome_code' => $outcome,
				'state'        => $state,
			)
		);
		if ( null === $clear_failure ) {
			BoosterLogger::log( 'General Settings save finished.', $context );
			return;
		}
		BoosterLogger::log_exception( 'General Settings save finished.', $clear_failure, $context + array( 'step' => 'clear_update_offers' ) );
	}

	private function log_admin_exception( string $message, Throwable $failure, string $operation, string $step, ?string $outcome_code = null ): void {
		BoosterLogger::log_exception(
			$message,
			$failure,
			array_filter(
				array(
					'operation'    => $operation,
					'outcome_code' => $outcome_code,
					'step'         => $step,
				)
			)
		);
	}
}
