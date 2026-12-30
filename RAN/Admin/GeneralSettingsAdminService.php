<?php
/**
 * Headless application service for General Settings, paused-source counts, and Secure credential storage projections.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Secrets\CredentialAuthority;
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
 * @internal Owned by RAN\Dashboard.
 */
final readonly class GeneralSettingsAdminService {
	/** @var list<string> */
	public const array SCOPED_SAVE_TARGETS = array(
		'hide_github',
		'self_update_discovery',
		'numeric',
		'branch_sources',
		'mutable_release_auto_updates',
		'deployment_failure_emails',
		'security_advisories',
	);

	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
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
	 *   feedback_warning?: bool,
	 *   errors: array<string, string>,
	 *   attempted: array<string, string>,
	 *   failed_scope: ?string,
	 *   save_level_error: bool,
	 *   core_update_check_error?: ?string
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
		$status = $this->core_updates?->diagnostics() ?? array();
		if ( ! is_string( $status['reason'] ?? null ) ) {
			$provenance_lock = CoreSelfUpdatePolicy::provenance_lock_reason( $plugin_file, $plugin_version );
			if ( null !== $provenance_lock ) {
				$status['effective_mode'] = CoreSelfUpdatePolicy::MODE_DISABLED;
				$status['reason']         = $provenance_lock;
			}
		}
		$status['installed_version'] = $plugin_version;
		$url                         = null;
		if ( 'enabled' === ( $status['effective_mode'] ?? null ) && 'active' === ( $status['updater_state'] ?? null )
			&& is_string( $status['offered_version'] ?? null ) && current_user_can( 'update_plugins' ) ) {
			$basename = plugin_basename( $plugin_file );
			$path     = 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $basename );
			$url      = wp_nonce_url( is_multisite() ? network_admin_url( $path ) : admin_url( $path ), 'upgrade-plugin_' . $basename );
		}

		$branch_sources_lock_reason = $this->branch_sources_lock_reason();

		return array(
			'general_settings'           => $projection,
			'general_token'              => $token,
			'general_tokens'             => $tokens,
			'general_feedback'           => $feedback,
			'general_feedback_warning'   => (bool) ( $state['feedback_warning'] ?? false ),
			'general_errors'             => $state['errors'],
			'general_attempted'          => $state['attempted'],
			'general_failed_scope'       => $state['failed_scope'],
			'general_save_level_error'   => $state['save_level_error'],
			'github_visibility'          => $visibility,
			'core_update_status'         => $status,
			'core_update_check_error'    => $state['core_update_check_error'] ?? null,
			'check_available'            => null !== $this->core_updates && $this->core_updates->can_check() && current_user_can( 'update_plugins' ),
			'native_update_url'          => $url,
			'development_site'           => PackageSourceGate::is_development_site(),
			'site_address'               => GeneralPreferenceStore::site_address(),
			'paused_counts'              => $this->paused_counts(),
			'branch_sources_editable'    => '' === $branch_sources_lock_reason,
			'branch_sources_lock_reason' => $branch_sources_lock_reason,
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
				'plugin' => $this->plugins->all_booster_plugins(),
				'theme'  => $this->themes->all_booster_themes(),
			);
			foreach ( $managed as $type => $packages ) {
				foreach ( $packages as $package ) {
					if ( PackageSourceGate::pauses_package( $package ) ) {
						++$counts['branch_sources'][ $type ];
					}
				}
			}
		} catch ( PackageStorageFailure | InvalidArgumentException $failure ) {
			$this->log_admin_exception( 'Paused package count unavailable.', $failure, 'paused_counts', null, 'packages_unavailable' );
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
	 *   feedback: ?string,
	 *   warning: bool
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

		if ( ! is_array( $values ) || ! is_string( $token ) || ! is_string( $scope ) || ( 'all' !== $scope && ! in_array( $scope, self::SCOPED_SAVE_TARGETS, true ) ) || null === $this->github_visibility ) {
			$this->log_general_save( 'save_settings', 'invalid_request' );

			return $this->save_outcome( false, $attempted, $errors, $failed_scope, true, __( 'Settings could not be saved. Reload the page and try again.', 'ran-booster' ) );
		}

		if ( in_array( $scope, array( 'branch_sources', 'mutable_release_auto_updates' ), true ) ) {
			$lock_reason = $this->branch_sources_lock_reason();
			if ( '' !== $lock_reason ) {
				$this->log_general_save( 'save_' . $scope, 'capabilities' === $lock_reason ? 'forbidden' : $lock_reason );
				if ( 'mutable_release_auto_updates' === $scope ) {
					$message = 'file_mods_disabled' === $lock_reason
						? __( 'This site does not allow file changes, so automatic updates for mutable releases cannot be changed.', 'ran-booster' )
						: __( 'You do not have sufficient permissions to change automatic updates for mutable releases.', 'ran-booster' );
				} else {
					$message = 'file_mods_disabled' === $lock_reason
						? __( 'This site does not allow file changes, so branch sources cannot be changed.', 'ran-booster' )
						: __( 'You do not have sufficient permissions to change branch sources.', 'ran-booster' );
				}
				return $this->save_outcome( false, array(), array(), $failed_scope, true, $message );
			}
		}

		$self_update_lock_reason = in_array( $scope, array( 'all', 'self_update_discovery' ), true )
			? CoreSelfUpdatePolicy::provenance_lock_reason( $plugin_file, $plugin_version )
			: null;
		if ( 'self_update_discovery' === $scope && null !== $self_update_lock_reason ) {
			$this->log_general_save( 'save_self_update_discovery', $self_update_lock_reason );
			$message = 'source_checkout' === $self_update_lock_reason
				? __( 'This development copy cannot receive Booster core updates, so this setting cannot be changed here.', 'ran-booster' )
				: __( 'This installation cannot verify its release information, so this setting cannot be changed here.', 'ran-booster' );

			return $this->save_outcome( false, array(), array(), $failed_scope, true, $message );
		}

		$fields = $preferences->projection( false, true );
		foreach ( $fields as $key => $field ) {
			$request_key = 'max_download_bytes' === $key ? 'max_download_mib' : $key;
			if ( ! $field['locked'] && ( 'self_update_discovery' !== $key || null === $self_update_lock_reason ) && is_string( $values[ $request_key ] ?? null ) ) {
				$attempted[ $key ] = substr( $values[ $request_key ], 0, 32 );
				if ( null === $preferences->parse_submission( array( $request_key => $values[ $request_key ] ), array( $key ) ) ) {
					$errors[ $key ] = __( 'Enter a valid value within the displayed limits.', 'ran-booster' );
				}
			}
		}

		$result    = $preferences->save( $token, $values, $this->github_visibility->with_management_admission_lock( ... ), $this->github_visibility->github_hide_eligible( ... ), $scope, null === $self_update_lock_reason );
		$saved     = in_array( $result, array( 'saved', 'unchanged' ), true );
		$sources   = 'branch_sources' === $scope;
		$discovery = $saved && in_array( $scope, array( 'all', 'self_update_discovery' ), true )
			? CoreSelfUpdatePolicy::detect( $plugin_file, $plugin_version, true )->allows_native_discovery()
			: null;
		$paused    = $sources && ! PackageSourceGate::allows( $scope );
		$state     = $sources ? ( $paused ? 'paused' : 'allowed' ) : ( null === $discovery ? null : ( $discovery ? 'discovery_allowed' : 'discovery_disabled' ) );

		$mutable_changed = 'saved' === $result && 'mutable_release_auto_updates' === $scope;

		if ( $saved ) {
			// The live descriptor admission fence remains authoritative even if local offer removal fails.
			if ( false === $discovery || $paused || $mutable_changed ) {
				try {
					delete_site_transient( 'update_plugins' );
					if ( $paused || $mutable_changed ) {
						// Clear stale cached update offers so WordPress reflects paused or mutable auto-update changes immediately.
						delete_site_transient( 'update_themes' );
					}
				} catch ( Throwable $exception ) {
					$this->log_general_save( 'save_' . $scope, $result, $state, $exception );

					return $this->save_outcome(
						false,
						$attempted,
						$errors,
						$failed_scope,
						true,
						$paused
							? __( 'Settings saved; cached update offers could not be cleared. Updates remain paused.', 'ran-booster' )
							: ( $mutable_changed
								? __( 'Settings saved; cached update offers could not be cleared.', 'ran-booster' )
								: __( 'Settings saved; cached update offers could not be cleared. Discovery remains disabled.', 'ran-booster' ) ),
						true
					);
				}
			}
			$this->log_general_save( 'save_' . $scope, $result, $state );

			return $this->save_outcome( true, array(), $errors, null, false, null );
		}

		$this->log_general_save( 'save_' . $scope, $result, $state );

		return $this->save_outcome(
			false,
			$attempted,
			$errors,
			$failed_scope,
			'invalid' !== $result || array() === $errors,
			'stale' === $result
				? __( 'Settings changed or GitHub eligibility changed. Review the current values and save again.', 'ran-booster' )
				: __( 'Settings were not saved. Check the fields or reload the page and try again.', 'ran-booster' )
		);
	}

	/**
	 * @param array<string, string> $attempted
	 * @param array<string, string> $errors
	 * @return array{saved: bool, attempted: array<string, string>, errors: array<string, string>, failed_scope: ?string, save_level_error: bool, feedback: ?string, warning: bool}
	 */
	private function save_outcome( bool $saved, array $attempted, array $errors, ?string $failed_scope, bool $save_level_error, ?string $feedback, bool $warning = false ): array {
		return array(
			'saved'            => $saved,
			'attempted'        => $attempted,
			'errors'           => $errors,
			'failed_scope'     => $failed_scope,
			'save_level_error' => $save_level_error,
			'feedback'         => $feedback,
			'warning'          => $warning,
		);
	}

	/** Run a Core self-update check and report whether it succeeded. */
	public function check_core_updates(): bool {
		$result = $this->core_updates?->check() ?? array(
			'outcome' => 'failed',
			'code'    => 'unavailable',
		);

		return 'success' === $result['outcome'];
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

		$payload = ( new SecretsStorageSetupPresenter() )->build(
			$result,
			$settings_url,
			$abspath,
			$can_activate_plugins,
			$recovery
		);
		if ( $can_activate_plugins
			&& null !== $recovery
			&& null !== $payload['recovery']
			&& 'reset_available' === $recovery['state']
			&& SecretsStorageProvisioningResult::MANUAL_REQUIRED === $result->status()
			&& null === $result->candidate_path()
			&& null === $result->path_source()
			&& null !== $recovery['confirmation']
		) {
			$payload['recovery']['state']              = 'reset_available';
			$payload['recovery']['can_reset']          = ! $payload['file_mods_disabled'];
			$payload['recovery']['reset_confirmation'] = $recovery['confirmation'];
			$payload['recovery']['reset_scope']        = 'database_key';
		}

		return $payload;
	}

	/**
	 * @return array{status: string, reason_code: string, message: string, url: string, file_mods_disabled: bool, site_origin_mismatch: bool}|null
	 */
	public function storage_summary( ?SecretsStorageProvisioningResult $result, string $settings_url ): ?array {
		return null === $result ? null : array(
			'status'               => $result->status(),
			'reason_code'          => $result->code(),
			'message'              => $result->message(),
			'url'                  => $settings_url,
			'file_mods_disabled'   => PackageMutationGuard::file_mods_disabled(),
			'site_origin_mismatch' => $result->site_origin_mismatch(),
		);
	}

	/**
	 * Read-only configuration projection for Troubleshooting Installation & Support Report; never starts authentication or recovery.
	 *
	 * @return array{state: string, reason_code?: string, message: string, url?: string, details?: array<string, string>}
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

			$projection['reason_code'] = $result->code();
			$projection['message']     = $result->message();
			if ( 'actionable' === $projection['state'] ) {
				$projection['url'] = $settings_url;
			}
		}
		if ( CredentialAuthority::held() && defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) ) {
			$projection['details'] = array( 'configuration' => 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' );
			$facts                 = ( $this->secrets_storage ?? new SecretsStorageProvisioner() )->configuration_facts();
			if ( null !== $facts ) {
				$projection['details']['configured_location'] = dirname( $facts['path'] );
				$projection['details']['storage_file']        = $facts['path'];
				$projection['details']['path_source']         = $facts['source'];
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

	/** @return ''|'capabilities'|'file_mods_disabled' */
	private function branch_sources_lock_reason(): string {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'update_plugins' ) || ! current_user_can( 'update_themes' ) ) {
			return 'capabilities';
		}
		return PackageMutationGuard::file_mods_disabled() ? 'file_mods_disabled' : '';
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

	private function log_admin_exception( string $message, Throwable $failure, string $operation, ?string $step, ?string $outcome_code = null ): void {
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
