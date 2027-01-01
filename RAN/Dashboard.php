<?php
/**
 * Core WordPress admin screen rendering, routing, and request-scoped notice coordination.
 *
 * @package RAN\Booster
 */

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use InvalidArgumentException;
use LogicException;
use RAN\Activity\ActivityStore;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminRoutes;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\BulkPackageResult;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Secrets\CredentialAuthority;
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\DevelopmentEnvironmentDetector;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\GitHubVisibility;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\PackageAdminController;
use RAN\PackageConnectionEligibility;
use RAN\Admin\PackageEditCheckCoordinator;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\ProviderTabLinks;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Admin\RepositoryPickerController;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Runtime\RuntimeSupport;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageModel;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\WordPressUpdaterLock;
use Throwable;
use WP_Error;

/**
 * Renders Core WordPress admin screens and coordinates request-scoped admin feedback state.
 *
 * @phpstan-import-type BranchCheckOutcome from RepositoryBranchCheckEvidenceStore
 */
class Dashboard {
	/** @var list<mixed> */
	public $messages = array();

	/** @var array<string, true> Install-form load hooks already registered during this request. */
	private static array $registered_install_update_hooks = array();

	/** Whether the Activity older-rows HTMX fragment load hook was registered during this request. */
	private static bool $registered_activity_fragment_hook = false;

	/** @var array{token: string, operation: string, started_at: int}|null The recorded owner of a lock that refused this request's action. */
	private ?array $updater_lock_owner = null;

	private bool $repository_branch_check_replayed       = false;
	private ?string $repository_branch_check_replayed_at = null;
	/** @var array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null */
	private ?array $repository_branch_check_confirm = null;
	/** @var array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null */
	private ?array $release_save_check_confirm = null;

	/** @var Booster */
	private $booster;

	/** @var Database */
	private $db;

	/** @var PluginRepository */
	private $plugins;

	/** @var ThemeRepository */
	private $themes;

	/** @var array{provider:string,id:string,message:?string,error:?string}|null */
	private ?array $credential_validation_feedback = null;

	/** @var array{providers: array<string, string>, provider_locator_hints: array<string, string>, credentials: array<string, list<array{id: string, label: string}>>, selected_provider: string, credential_id: string, repository: string, ran: bool, results: list<array{status: string, code: string, message: string, remediation: string}>, partial: bool, partial_reason: string|null, report: string, core_self_update: array<string, mixed>}|null */
	private ?array $troubleshooting_payload = null;

	/** @var array{text:string,filename:string}|null */
	private ?array $support_report_payload = null;

	private ?ProviderTabLinks $tab_links           = null;
	private ?PackageAdminController $package_admin = null;
	private DeploymentAdminPresenter $deployment_admin;
	private ?ActivityStore $overview_activity = null;
	private PackagePagePresenter $plugin_pages;
	private PackagePagePresenter $theme_pages;
	/** @var array{feedback: ?string, feedback_warning: bool, errors: array<string, string>, attempted: array<string, string>, failed_scope: ?string, save_level_error: bool, core_update_check_error: ?string} */
	private array $general_state                                      = array(
		'feedback'                => null,
		'feedback_warning'        => false,
		'errors'                  => array(),
		'attempted'               => array(),
		'failed_scope'            => null,
		'save_level_error'        => false,
		'core_update_check_error' => null,
	);
	private bool $package_edit_saved                                  = false;
	private ?SecretsStorageProvisioningResult $secrets_storage_result = null;
	/** @var array{key: string, message: string}|null */
	private ?array $secrets_storage_error = null;
	/** @var array<string,mixed>|null */
	private ?array $storage_payload = null;
	/** @var array<string,mixed>|null */
	private ?array $plugin_headers = null;

	/**
	 * @param Database                             $db                                  Database manager.
	 * @param PluginRepository                     $plugins                             Plugin packages.
	 * @param Booster                              $booster                             Core runtime.
	 * @param ThemeRepository                      $themes                              Theme packages.
	 * @param ProviderSettingsPresenter            $provider_settings                   Provider settings presenter.
	 * @param TroubleshootingService               $troubleshooting                     Bounded same-request diagnostics.
	 * @param AdminTabRegistry|null                $admin_tabs                          Allowlisted admin navigation.
	 * @param ProviderDocumentationPresenter|null  $provider_documentation              Display-safe provider documentation.
	 * @param PackageOperationService|null         $package_operations                  Explicit package-operation boundary.
	 * @param DeploymentAttemptRepository|null     $deployment_attempts                 Bounded operator history reads.
	 * @param TemporaryDebugCapture|null           $debug_capture                       Bounded Booster-only event capture.
	 * @param AdminAddOnRegistry|null              $admin_add_ons                       Registered public add-on tabs.
	 * @param CoreSelfUpdateDevelopmentNotice|null $core_self_update_development_notice Core-owned source-checkout notice.
	 */
	public function __construct(
		Database $db,
		PluginRepository $plugins,
		Booster $booster,
		ThemeRepository $themes,
		private ProviderSettingsPresenter $provider_settings,
		private TroubleshootingService $troubleshooting,
		private ?AdminTabRegistry $admin_tabs = null,
		private ?ProviderDocumentationPresenter $provider_documentation = null,
		?PackageOperationService $package_operations = null,
		private ?DeploymentAttemptRepository $deployment_attempts = null,
		private ?TemporaryDebugCapture $debug_capture = null,
		private ?SecretsStorageProvisioner $secrets_storage = null,
		private ?AdminAddOnRegistry $admin_add_ons = null,
		private ?RepositoryWebhookManagementControls $webhook_management = null,
		private ?CoreSelfUpdateDevelopmentNotice $core_self_update_development_notice = null,
		private ?PackageRemovalService $removals = null,
		?ActivityStore $activity = null,
		private ?GeneralPreferenceStore $general_preferences = null,
		private ?GitHubVisibility $github_visibility = null,
		private ?CoreSelfUpdateStatus $core_updates = null,
		private ?CredentialExpiryNotice $credential_expiry_notice = null,
		private ?ProviderRegistry $providers = null,
		private ?WebhookReadiness $webhook_readiness = null,
		private ?ReleaseManagementControls $release_management = null,
		?RepositoryPickerController $repository_picker = null,
		?DeploymentAdminPresenter $deployment_admin = null,
		?PackageAdminController $package_admin = null,
		private ?PortabilityController $portability = null,
		private ?\RAN\Advisories\AdvisoryService $advisories = null
	) {
		$this->db                = $db;
		$this->plugins           = $plugins;
		$this->booster           = $booster;
		$this->themes            = $themes;
		$this->overview_activity = $activity;
		$this->deployment_admin  = $deployment_admin ?? new DeploymentAdminPresenter(
			attempts: $deployment_attempts,
			plugins: $plugins,
			themes: $themes,
			activity_store: $activity,
			links: $this->tab_links()
		);

		// The registry names the provider in result notices this controller shows; repositories capture verified re-adopt targets before unlink.
		$this->package_admin = $package_admin ?? new PackageAdminController( $package_operations, plugins: $plugins, themes: $themes, providers: $providers, deployments: $this->deployment_admin, removals: $this->removals, repository_picker: $repository_picker, links: $this->tab_links() );
		$this->plugin_pages  = PackagePagePresenter::plugin();
		$this->theme_pages   = PackagePagePresenter::theme();

		// The install forms refresh WordPress's update record on their own load action, before rendering (#1424).
		if ( function_exists( 'doing_action' ) && function_exists( 'get_plugin_page_hookname' ) && ( doing_action( 'admin_menu' ) || doing_action( 'network_admin_menu' ) ) ) {
			foreach ( array(
				'plugin' => 'ran-booster-plugins-create',
				'theme'  => 'ran-booster-themes-create',
			) as $type => $page ) {
				$hook = 'load-' . get_plugin_page_hookname( $page, 'ran-booster' );
				if ( isset( self::$registered_install_update_hooks[ $hook ] ) ) {
					continue;
				}
				self::$registered_install_update_hooks[ $hook ] = true;
				add_action(
					$hook,
					function () use ( $type ): void {
						$this->refresh_install_update_record( $type );
					}
				);
			}
		}

		// Register the declarative HTMX Activity "Load older" fragment before WordPress outputs admin chrome.
		if ( ! self::$registered_activity_fragment_hook
			&& function_exists( 'doing_action' )
			&& function_exists( 'get_plugin_page_hookname' )
			&& ( doing_action( 'admin_init' ) || doing_action( 'admin_menu' ) || doing_action( 'network_admin_menu' ) )
		) {
			$activity_hook = get_plugin_page_hookname( 'ran-booster', 'ran-booster' );
			if ( '' !== $activity_hook ) {
				self::$registered_activity_fragment_hook = true;
				add_action( 'load-' . $activity_hook, array( $this, 'maybe_send_activity_older_fragment' ) );
			}
		}
	}

	/**
	 * Run WordPress's own update check for the install form's package type when an installed,
	 * unmanaged package with no `Update URI` is missing from the record (#1424).
	 * Skips multisite subsites outside network admin so a subsite never overwrites the network-wide record.
	 */
	public function refresh_install_update_record( string $type ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request-method gate; the check changes no Booster state.
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || wp_doing_ajax()
			|| ! current_user_can( 'manage_options' )
			|| ( is_multisite() && ! is_main_site() && ! is_network_admin() ) ) {
			return;
		}
		$check = 'plugin' === $type ? 'wp_update_plugins' : 'wp_update_themes';
		if ( ! function_exists( $check ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-includes/update.php' ) ) {
			include_once ABSPATH . 'wp-includes/update.php';
		}
		if ( ! function_exists( $check ) ) {
			return;
		}
		$record  = get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' );
		$checked = is_object( $record ) && is_array( $record->checked ?? null ) ? $record->checked : array();
		try {
			$managed = $this->managed_packages_for_type( $type );
		} catch ( Throwable ) {
			return;
		}
		foreach ( $this->installed_headers( $type ) as $identifier => $headers ) {
			if ( '' === trim( $headers['update_uri'] ) && ! isset( $managed[ $identifier ] ) && ( $checked[ $identifier ] ?? null ) !== $headers['version'] ) {
				$check();
				return;
			}
		}
	}

	/**
	 * @internal Core bootstrap composition only.
	 * @param array<string, mixed> $headers
	 */
	public function set_plugin_headers( array $headers ): void {
		$this->plugin_headers = $headers;
	}

	private function plugin_version(): string {
		if ( is_string( $this->plugin_headers['version'] ?? null ) && '' !== $this->plugin_headers['version'] ) {
			return $this->plugin_headers['version'];
		}

		return (string) ( get_file_data( dirname( __DIR__ ) . '/ran-booster.php', array( 'version' => 'Version' ), 'plugin' )['version'] ?? '' );
	}

	/**
	 * @return mixed The included template result, or an overridden renderer result.
	 */
	public function get_index( ?string $forced_tab = null ) {
		if ( null === $this->admin_tabs ) {
			throw new LogicException( 'Booster admin tabs are not configured.' );
		}

		$requested_tab = null;
		$tab_present   = false;

		if ( null !== $forced_tab && '' !== $forced_tab ) {
			$requested_tab = $forced_tab;
			$tab_present   = true;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		} elseif ( isset( $_GET['tab'] ) ) {
			$tab_present = true;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			if ( is_string( $_GET['tab'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
				$requested_tab = wp_unslash( $_GET['tab'] );
			}
		}

		$requested_tab_key = self::normalize_tab_key( $requested_tab );
		// Core and provider tabs own their keys; add-on tabs never shadow a Core route.
		$selected_tab    = $tab_present ? $this->admin_tabs->find( $requested_tab_key ) : $this->admin_tabs->resolve( null );
		$selected_add_on = null !== $selected_tab || '' === $requested_tab_key || null === $this->admin_add_ons
			? null
			: $this->admin_add_ons->get( $requested_tab_key );
		$selected_key    = $selected_tab?->get_key() ?? $selected_add_on?->key() ?? '';
		$tabs            = $this->tab_navigation( $selected_key );
		$admin_url       = AdminRoutes::admin_url();
		$data            = array(
			'tab'  => $selected_key,
			'tabs' => $tabs,
		);
		if ( null !== $selected_add_on && null !== $this->admin_add_ons ) {
			$data['add_on_tab']     = $selected_add_on;
			$data['add_on_context'] = $this->admin_add_ons->context_for(
				$selected_add_on,
				$admin_url . '?page=ran-booster&tab=' . rawurlencode( $selected_add_on->key() ),
				is_multisite() ? 'network' : 'site'
			);
		} elseif ( null !== $selected_tab ) {
			$data['tab_view'] = $selected_tab->get_view();
		}

		if ( null !== $selected_tab && 'overview' === $selected_tab->get_key() ) {
			$data['security_advisories'] = $this->advisories?->active_advisories( 'overview' ) ?? array();
			$data['onboarding']          = ( new OnboardingPresenter( $this->webhook_readiness ) )->build_overview(
				$tabs,
				$admin_url . '?page=ran-booster-plugins-create',
				$admin_url . '?page=ran-booster-themes-create',
				$this->plugins,
				$this->themes,
				$this->overview_activity,
				$this->storage_summary(),
				$this->provider_settings->overview_provider_facts(),
				$this->credential_expiry_notice?->overview_summary(),
				$this->general_settings_service()->paused_counts()
			);
		}

		$provider_view = null;
		$provider_task = null;
		$panel         = null;
		if ( null !== $selected_tab && $selected_tab->is_provider() ) {
			$provider_route = self::requested_provider_route();
			$provider_view  = $provider_route['view'] ?? null;
			$provider_task  = $provider_route['task'] ?? null;
		} elseif ( null !== $selected_tab && 'troubleshooting' === $selected_tab->get_key() ) {
			$panel = null !== $this->support_report_payload
				? 'support-report'
				: ( null !== $this->troubleshooting_payload ? 'diagnostics' : self::requested_route_slug( 'panel', AdminRoutes::TROUBLESHOOTING_PANELS, 'installation' ) );
		}
		if ( ( null === $selected_add_on && null === $selected_tab ) || ( null !== $selected_tab && ( ( $selected_tab->is_provider() && ( null === $provider_view || null === $provider_task ) ) || ( 'troubleshooting' === $selected_tab->get_key() && null === $panel ) ) ) ) {
			// Closed result: an unknown tab, panel or view never renders another page.
			unset( $data['tab_view'] );
			$data['route_not_found']     = true;
			$data['route_not_found_url'] = $admin_url . '?page=ran-booster&tab=overview';
			return $this->render( 'index', $data );
		}

		if ( null !== $selected_tab && $selected_tab->is_provider() ) {
			$provider                                   = $selected_tab->get_provider();
			$checks                                     = $this->package_edit_checks();
			$data                                       = array_merge(
				$data,
				$this->provider_settings->build( null === $provider ? null : $provider->value )
			);
			$data['credential_validation_feedback']     = $this->credential_validation_feedback;
			$data['provider_view']                      = $provider_view;
			$data['provider_task']                      = $provider_task;
			$data['provider_list_state']                = self::requested_provider_list_state();
			$data['replace_credential']                 = self::requested_provider_repository_id( 'replace_credential' );
			$data['credential_form_request']            = $this->requested_credential_form( $data['provider'] );
			$data['requested_repository_id']            = self::requested_provider_repository_id();
			$data['verified_repository_pushes']         = null === $provider || 'overview' !== $provider_view
				? null
				: $checks->verified_repository_pushes(
					$provider,
					$checks->repository_ids_from_inventory( $data['provider_repositories'] ?? null )
				);
			$data                                       = array_merge( $data, ( new ProviderRepositoryRowsNormalizer() )->project_page( $data, $this->webhook_management ) );
			$data                                       = array_merge( $data, $this->provider_settings->profile_list()->project( $data ) );
			$data['webhook_management']                 = $this->webhook_management;
			$data['status_summary_renderer']            = new AdminStatusSummaryRenderer();
			$data['provider_management_table_renderer'] = new ProviderManagementTableRenderer();
			$data['repository_detail_renderer']         = new RepositoryDetailRenderer();
			$data['repository_table_renderer']          = new RepositoryTableRenderer();
		} elseif ( null !== $selected_tab && 'portability' === $selected_tab->get_key() ) {
			try {
				$export                                 = $this->portability_export_data();
				$data['portability_export_rows']        = $export['rows'];
				$data['portability_export_unavailable'] = false;
				try {
					$data['portability_export_credential_groups']       = $this->provider_settings->build_portability_credentials( $export['credentials'] );
					$data['portability_export_credentials_unavailable'] = false;
				} catch ( Throwable $failure ) {
					$this->log_admin_step_failure( 'portability export credentials unavailable', $failure, 'portability_export_credentials' );
					$data['portability_export_credential_groups']       = array();
					$data['portability_export_credentials_unavailable'] = true;
				}
			} catch ( Throwable $failure ) {
				$this->log_admin_step_failure( 'portability export rows unavailable', $failure, 'portability_export_rows' );
				$data['portability_export_rows']                    = array();
				$data['portability_export_unavailable']             = true;
				$data['portability_export_credential_groups']       = array();
				$data['portability_export_credentials_unavailable'] = false;
			}
			if ( null !== $this->portability ) {
				$data = array_merge( $data, $this->portability->handle_native_request() );
			}
		} elseif ( null !== $selected_tab && 'documentation' === $selected_tab->get_key() ) {
			$data['provider_documentation'] = null === $this->provider_documentation
				? array()
				: $this->provider_documentation->build();
			$data['documentation_url']      = $admin_url . '?page=ran-booster&tab=documentation';
			$data['documentation_scope']    = is_multisite() ? 'network' : 'site';
		} elseif ( null !== $selected_tab && 'troubleshooting' === $selected_tab->get_key() ) {
			$data['troubleshooting_panel'] = $panel;
			if ( 'installation' === $panel ) {
				if ( 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && CredentialAuthority::held() ) {
					$this->storage_status( false );
				}
				$data['troubleshooting'] = $this->troubleshooting->installation_payload( $this->provider_settings->github_supplier_diagnostics(), $this->storage_installation_projection() );
			} elseif ( 'support-report' === $panel ) {
				$data['troubleshooting'] = array(
					'report'           => $this->support_report_payload['text'] ?? '',
					'report_filename'  => $this->support_report_payload['filename'] ?? '',
					'report_generated' => null !== $this->support_report_payload,
				);
			} elseif ( 'logging' === $panel ) {
				$data['troubleshooting'] = array();
				$data['debug_capture']   = $this->debug_capture_payload();
			} elseif ( 'activity' === $panel ) {
				$data['troubleshooting'] = array();
				$provider_labels         = array();
				foreach ( $this->admin_tabs->all() as $tab ) {
					if ( $tab->is_provider() ) {
						$provider_labels[ $tab->get_key() ] = $tab->get_label();
					}
				}
				$data['deployment_activity'] = $this->deployment_admin->activity( $provider_labels );
			} else {
				$data = array_merge( $data, $this->troubleshooting_view_data() );
			}
		}

		return $this->render( 'index', $data );
	}

	/**
	 * Render the native sidebar route through the canonical Transporter tab.
	 *
	 * @return mixed The included template result, or an overridden renderer result.
	 */
	public function get_transporter() {
		return $this->get_index( 'portability' );
	}

	/**
	 * Render the one Core-owned region affected by a public repository lookup preference mutation.
	 * Dispatcher returns this fragment only after capability and nonce checks.
	 */
	public function render_public_lookup_profile_region( string $provider_code, ?string $error = null ): string {
		$settings                                = $this->provider_settings->build( $provider_code );
		$settings['public_lookup_profile_error'] = $error;

		ob_start();
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed keys from the internal provider-settings builder bind this Core-owned included view; request keys are not extracted.
		extract( $settings );
		require __DIR__ . '/../views/provider-public-lookup-profile.php';

		return (string) ob_get_clean();
	}

	/**
	 * Render a single on-demand provider modal HTML fragment with fresh target-bound nonces.
	 * ProviderProfileAdminController invokes this only after capability, credential-authority, and nonce checks.
	 */
	public function render_provider_modal_fragment(
		string $provider_code,
		string $modal,
		string $profile_id = '',
		string $return_url = '',
		string $context = ''
	): ?string {
		if ( ! CredentialAuthority::held() ) {
			return null;
		}
		$data = $this->provider_settings->build( $provider_code );
		if ( ! is_array( $data['provider'] ?? null ) || ( $data['provider']['code'] ?? '' ) !== $provider_code ) {
			return null;
		}
		$data['provider_view']           = 'webhook' === $modal ? 'signing-secrets' : 'credentials';
		$data['provider_task']           = 'repositories';
		$credential_profile_count        = is_array( $data['credential_profiles'] ?? null ) ? count( $data['credential_profiles'] ) : 0;
		$webhook_profile_count           = is_array( $data['webhook_profiles'] ?? null ) ? count( $data['webhook_profiles'] ) : 0;
		$data['provider_list_state']     = array(
			'search'   => '',
			'kind'     => '',
			'scope'    => '',
			'status'   => '',
			'orderby'  => 'name',
			'order'    => 'asc',
			'paged'    => 1,
			'per_page' => max( 20, $credential_profile_count, $webhook_profile_count ),
		);
		$data['replace_credential']      = 'access' === $modal ? $profile_id : '';
		$data['credential_form_request'] = 'access' === $modal
			? array(
				'open' => true,
				'id'   => $profile_id,
			)
			: array();
		$data                            = array_merge( $data, ( new ProviderRepositoryRowsNormalizer() )->project_page( $data, $this->webhook_management ) );
		$data                            = array_merge( $data, $this->provider_settings->profile_list()->project( $data, array() ) );
		if ( ! empty( $data['file_mods_disabled'] ) || ! empty( $data['storage_unavailable'] ) ) {
			return null;
		}

		if ( 'access' === $modal ) {
			if ( empty( $data['has_credential_settings'] ) ) {
				return null;
			}
			$form = is_array( $data['credential_form'] ?? null ) ? $data['credential_form'] : array();
			if ( empty( $form['open'] ) || ( '' !== $profile_id && ( $form['id'] ?? '' ) !== $profile_id ) ) {
				return null;
			}
		} elseif ( 'webhook' === $modal ) {
			$scopes = is_array( $data['provider']['webhook_scopes'] ?? null ) ? $data['provider']['webhook_scopes'] : array();
			if ( empty( $data['has_webhook_settings'] ) || array() === $scopes ) {
				return null;
			}
			if ( '' === $profile_id && ( ! empty( $data['webhook_at_capacity'] ) || 'repository' === $context ) ) {
				return null;
			}
			$data['webhook_modal_only']        = 'repository' === $context;
			$data['provider_modal_webhook_id'] = $profile_id;
			$data['pending_webhook_failure']   = null;
		} elseif ( in_array( $modal, array( 'delete-access', 'swap-access' ), true ) ) {
			if ( empty( $data['has_credential_settings'] ) ) {
				return null;
			}
			$credential_list = is_array( $data['credential_list'] ?? null ) ? $data['credential_list'] : array();
			$raw_rows        = is_array( $credential_list['rows'] ?? null ) ? $credential_list['rows'] : array();
			$rows            = array_values( array_filter( $raw_rows, 'is_array' ) );
			$target          = $this->provider_settings->profile_list()->credential_action_modal( $rows, $modal, $profile_id );
			if ( null === $target ) {
				return null;
			}
			$data['provider_modal_target'] = $target;
		} else {
			return null;
		}

		$data['provider_modal_fragment']   = $modal;
		$data['provider_modal_return_url'] = $return_url;
		if ( '' !== $return_url ) {
			$data['provider_return_url'] = $return_url;
		}

		ob_start();
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed keys from the internal provider-settings presenter bind this Core-owned modal view; request keys are not extracted.
		extract( $data );
		require __DIR__ . '/../views/provider/modals.php';
		$html = trim( (string) ob_get_clean() );

		return '' !== $html ? $html : null;
	}

	/**
	 * Render the one Core-owned logging region affected by an explicit capture start or stop.
	 */
	public function render_debug_capture_region( ?string $error = null ): string {
		$debug_capture       = $this->debug_capture_payload();
		$debug_capture_error = $error;

		ob_start();
		require __DIR__ . '/../views/debug-capture.php';

		return (string) ob_get_clean();
	}

	/** Record a failed storage-provisioning result for this protected POST response without exposing private paths. */
	public function set_secrets_storage_provisioning_result( SecretsStorageProvisioningResult $result, ?string $failure_key = null ): void {
		$this->secrets_storage_result = $result;
		$this->storage_payload        = null;
		$this->secrets_storage_error  = is_string( $failure_key ) && '' !== $failure_key && (
			'site_origin_confirm_failed' === $result->code()
			|| in_array(
				$result->status(),
				array(
					SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION,
					SecretsStorageProvisioningResult::MANUAL_REQUIRED,
					SecretsStorageProvisioningResult::UNSUPPORTED,
				),
				true
			)
		)
			? array(
				'key'     => $failure_key,
				'message' => $result->message(),
			)
			: null;
	}

	/** @return array{rows:list<array{name:string,identifier:string,type:string}>,credentials:array<string,array<string,list<array{index:int,name:string,type:string}>>>} */
	private function portability_export_data(): array {
		$rows        = array();
		$credentials = array();
		foreach ( array(
			'plugin' => $this->plugins->all_deployment_plugins(),
			'theme'  => $this->themes->all_deployment_themes(),
		) as $type => $packages ) {
			foreach ( $packages as $package ) {
				if ( ! $package instanceof Package ) {
					throw new \UnexpectedValueException();
				}
				$provider      = (string) $package->get_provider_code();
				$index         = count( $rows );
				$rows[]        = array(
					'name'       => $package->get_display_name(),
					'identifier' => (string) $package->get_identifier(),
					'type'       => $type,
				);
				$credential_id = $package->get_credential_id();
				if ( '' !== $provider && '' !== $credential_id ) {
					$credentials[ $provider ][ $credential_id ][] = array(
						'index' => $index,
						'name'  => $package->get_display_name(),
						'type'  => $type,
					);
				}
			}
		}

		return compact( 'rows', 'credentials' );
	}

	/** @param array{provider?: string|null, credential_id?: string|null, repository?: string|null} $request */
	public function post_run_troubleshooting( array $request ): void {
		$this->troubleshooting_payload = $this->troubleshooting->diagnose(
			$request['provider'] ?? null,
			$request['credential_id'] ?? null,
			$request['repository'] ?? null
		);
	}

	/** Capture once; subsequent rendering and browser tools consume this frozen text. */
	public function post_generate_support_report(): void {
		$this->support_report_payload = $this->troubleshooting->generate_support_report( $this->storage_installation_projection() );
	}

	/** Render the Core-owned Diagnostics panel after an explicit HTMX request. */
	public function render_troubleshooting_diagnostics_region(): string {
		$troubleshooting_panel = 'diagnostics';
		$troubleshooting       = $this->troubleshooting_view_data()['troubleshooting'];

		ob_start();
		require __DIR__ . '/../views/troubleshooting.php';

		return (string) ob_get_clean();
	}

	/** Serve the declarative HTMX Activity "Load older" fragment before WordPress outputs admin chrome. */
	public function maybe_send_activity_older_fragment(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Activity pagination; capability and cursor fingerprint checks gate access below.
		$query = $_GET;
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )
			|| ! AdminHttpTransport::is_htmx_request()
			|| 'ran-booster-activity-load-older-wrap' !== ( $_SERVER['HTTP_HX_TARGET'] ?? '' )
			|| 'ran-booster' !== ( $query['page'] ?? null )
			|| 'troubleshooting' !== ( $query['tab'] ?? null )
			|| 'activity' !== ( $query['panel'] ?? null )
			|| ! isset( $query['before'] )
		) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ( is_multisite() && ! is_network_admin() ) ) {
			AdminHttpTransport::send_htmx_fragment( 403, '' );
		}
		$fragment = $this->render_activity_older_fragment();
		AdminHttpTransport::send_htmx_fragment( $fragment['status'], $fragment['html'] );
	}

	/**
	 * Render the Core-owned declarative HTMX Activity pagination fragment (`<table hx-swap-oob>` + next-page wrapper).
	 *
	 * @return array{status: int, html: string}
	 */
	public function render_activity_older_fragment(): array {
		$provider_labels = array();
		if ( null !== $this->admin_tabs ) {
			foreach ( $this->admin_tabs->all() as $tab ) {
				if ( $tab->is_provider() ) {
					$provider_labels[ $tab->get_key() ] = $tab->get_label();
				}
			}
		}
		$deployment_activity = $this->deployment_admin->activity( $provider_labels );
		if ( true === ( $deployment_activity['unavailable'] ?? false ) ) {
			return array(
				'status' => 503,
				'html'   => '',
			);
		}
		if ( 'list' !== ( $deployment_activity['mode'] ?? 'list' ) || true !== ( $deployment_activity['has_cursor'] ?? false ) ) {
			return array(
				'status' => 422,
				'html'   => '',
			);
		}
		$admin_base           = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$troubleshooting_base = $admin_base . '?page=ran-booster&tab=troubleshooting';
		$activity_fragment    = true;
		ob_start();
		require __DIR__ . '/../views/attempts/index.php';

		return array(
			'status' => 200,
			'html'   => trim( (string) ob_get_clean() ),
		);
	}

	/** @return array{troubleshooting:array<string,mixed>} */
	private function troubleshooting_view_data(): array {
		return array( 'troubleshooting' => $this->troubleshooting->with_installation_context( $this->troubleshooting_payload ?? $this->troubleshooting->form_payload(), $this->provider_settings->github_supplier_diagnostics() ) );
	}

	/** Whether the most recent diagnostics result completed without a warning or failure. */
	public function troubleshooting_succeeded(): bool {
		$results = $this->troubleshooting_payload['results'] ?? null;
		if ( ! is_array( $results ) || array() === $results ) {
			return false;
		}

		foreach ( $results as $result ) {
			if ( 'pass' !== $result['status'] ) {
				return false;
			}
		}

		return empty( $this->troubleshooting_payload['partial'] );
	}

	/** @return mixed The included template result, or an overridden renderer result. */
	public function get_plugins() {
		return $this->render_package_page( $this->plugin_pages );
	}

	/** @return mixed The package renderer result. */
	public function get_plugins_create() {
		return $this->render_package_create( $this->plugin_pages );
	}

	/** @return mixed The included template result, or an overridden renderer result. */
	public function get_themes() {
		return $this->render_package_page( $this->theme_pages );
	}

	/** @return mixed The package renderer result. */
	public function get_themes_create() {
		return $this->render_package_create( $this->theme_pages );
	}

	/**
	 * Render the fixed Settings destination without selecting a horizontal item.
	 *
	 * @return mixed The included template result.
	 */
	public function get_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot access Booster Settings.', 'ran-booster' ) );
		}
		$result  = $this->storage_status();
		$storage = $this->storage_payload;
		if ( null === $storage && null !== $result ) {
			$storage = $this->general_settings_service()->storage_setup_payload(
				$result,
				AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' ),
				defined( 'ABSPATH' ) ? ABSPATH : '',
				current_user_can( 'activate_plugins' )
			);
		}
		$this->storage_payload = $storage;
		return $this->render(
			'settings',
			array_merge(
				$this->general_settings_data(),
				array(
					'general_saved'                        => self::has_canonical_query_flag( 'general_saved', '1' ),
					'secrets_storage'                      => $storage,
					'secrets_storage_error'                => $this->secrets_storage_error,
					'credential_storage_documentation_url' => AdminRoutes::admin_url( 'admin.php?page=ran-booster&tab=documentation#ran-booster-credential-storage' ),
				)
			)
		);
	}

	/** Render only General Settings after an enhanced save; storage is untouched. */
	public function render_general_settings_region( bool $general_save_succeeded, string $scope = 'all' ): string {
		$data                           = $this->general_settings_data();
		$data['general_save_succeeded'] = $general_save_succeeded;
		$data['general_scope']          = $scope;
		$data['general_navigation']     = in_array( $scope, array( 'all', 'hide_github' ), true ) ? $this->tab_navigation( '' ) : array();
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed internal General Settings projection binds this view.
		extract( $data );
		ob_start();
		require __DIR__ . '/../views/settings-general.php';
		$html = (string) ob_get_clean();
		if ( ! in_array( $scope, array( 'all', 'self_update_discovery' ), true ) ) {
			return $html;
		}
		$notice_html = $this->general_settings_service()->self_update_development_notice_html( dirname( __DIR__ ) . '/ran-booster.php', $this->plugin_version() );

		return null === $notice_html ? $html : $html . $notice_html;
	}

	/** Record a save-level refusal for a scoped General Settings HTMX response without mutating stored preferences. */
	public function record_general_settings_failure( string $scope, string $message ): void {
		$this->general_state['failed_scope']     = $scope;
		$this->general_state['save_level_error'] = true;
		$this->general_state['feedback_warning'] = false;
		$this->general_state['feedback']         = $message;
	}

	/** @return array<string,mixed> */
	private function general_settings_data(): array {
		$data                            = $this->general_settings_service()->view_data( $this->general_state, dirname( __DIR__ ) . '/ran-booster.php', $this->plugin_version() );
		$this->general_state['feedback'] = is_string( $data['general_feedback'] ?? null ) ? $data['general_feedback'] : null;

		return $data;
	}

	/** @param array<string,mixed> $request */
	public function post_save_general_settings( array $request ): bool {
		$outcome             = $this->general_settings_service()->save( $request, dirname( __DIR__ ) . '/ran-booster.php', $this->plugin_version() );
		$this->general_state = array(
			'feedback'                => $outcome['feedback'] ?? $this->general_state['feedback'],
			'feedback_warning'        => $outcome['warning'],
			'errors'                  => $outcome['errors'],
			'attempted'               => $outcome['attempted'],
			'failed_scope'            => $outcome['failed_scope'],
			'save_level_error'        => $outcome['save_level_error'],
			'core_update_check_error' => null,
		);

		return $outcome['saved'];
	}

	/** Run a Core self-update check and record an inline failure message when it does not succeed. */
	public function post_check_core_updates(): bool {
		$succeeded                                      = $this->general_settings_service()->check_core_updates();
		$this->general_state['core_update_check_error'] = $succeeded
			? null
			: __( 'The Core updates check did not complete successfully. Review the check status below.', 'ran-booster' );
		try {
			$this->advisories?->refresh_if_due();
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Advisory refresh degrades silently alongside explicit Core update checks.
		} catch ( Throwable ) {
			// Advisory refresh degrades silently and never alters Core update check results.
		}

		return $succeeded;
	}

	private function storage_status( bool $log_diagnostics = true ): ?SecretsStorageProvisioningResult {
		$this->secrets_storage_result = $this->general_settings_service()->storage_status( $this->secrets_storage_result, $log_diagnostics );

		return $this->secrets_storage_result;
	}

	/** @return array{status:string,reason_code:string,message:string,url:string,file_mods_disabled:bool,site_origin_mismatch:bool}|null */
	public function storage_summary(): ?array {
		return $this->general_settings_service()->storage_summary(
			$this->storage_status(),
			AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' )
		);
	}

	/**
	 * Read-only configuration projection; never starts authentication or recovery.
	 *
	 * @return array{state:string,reason_code?:string,message:string,url?:string,details?:array<string,string>}
	 */
	public function storage_installation_projection(): array {
		return $this->general_settings_service()->storage_installation_projection(
			$this->secrets_storage_result,
			AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' )
		);
	}

	/**
	 * @param list<array<string, mixed>> $extensions
	 * @return mixed The included template result, or an overridden renderer result.
	 */
	public function get_extensions( array $extensions, string $plugins_url ) {
		return $this->render(
			'extensions',
			array(
				'extensions'  => $extensions,
				'plugins_url' => $plugins_url,
			)
		);
	}

	/** @return mixed The included template result, or an overridden renderer result. */
	private function render_package_page( PackagePagePresenter $package_view ) {
		$type = $package_view->get_type();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only recovery navigation; mutations verify exact confirmation nonces.
		if ( '1' === ( $_GET['recovery'] ?? null ) ) {
			return $this->render_recovery( $package_view );
		}
		$saved = $this->package_admin()->add_success_notice( $this, $type );
		$this->add_bulk_package_notice( $type );

		// Read-only package selection; malformed navigation never diagnoses damaged settings.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only package navigation; mutations verify their own action nonce.
		if ( isset( $_GET['package'] ) && is_string( $_GET['package'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only package navigation; PackageModel validates the exact identifier below without mangling percent octets.
			$identifier = wp_unslash( $_GET['package'] );
			try {
				new PackageModel( array( 'package' => $identifier ) );
			} catch ( InvalidArgumentException ) {
				$identifier = '';
			}
			$package = null;
			if ( '' !== $identifier ) {
				try {
					$package = 'plugin' === $type
						? $this->plugins->booster_plugin_from_file( $identifier )
						: $this->themes->booster_theme_from_stylesheet( $identifier );
				} catch ( PluginNotFound | ThemeNotFound ) {
					try {
						if ( ( 'plugin' === $type ? $this->plugins : $this->themes )->has_management_record( $identifier ) ) {
							return $this->render_recovery( $package_view, $identifier, null, true );
						}
					} catch ( PackageStorageFailure $storage_failure ) {
						return $this->render_recovery( $package_view, $identifier, $storage_failure );
					}
					// An absent package with no management record returns to the matching list.
				} catch ( PackageStorageFailure | InvalidArgumentException $failure ) {
					return $this->render_recovery( $package_view, $identifier, $failure );
				}
			}
			if ( null !== $package ) {
				try {
					$checks = $this->package_edit_checks();
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; each check handler verifies its own capability and action nonce before use.
					$identity_check_requested = isset( $_GET['ran_booster_repository_branch_check'] )
						// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; each check handler verifies its own capability and action nonce before use.
						|| isset( $_GET['ran_booster_release_save_check'] )
						// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; each check handler verifies its own capability and action nonce before use.
						|| isset( $_GET['ran_booster_release_identity_check'] );
					$has_repository_identity_conflict = $identity_check_requested
						&& $this->provider_settings->inventory()->has_repository_identity_conflict( $package );
					$repository_branch_check_outcome  = $this->requested_package_repository_branch_check( $package, $type, $has_repository_identity_conflict );
					$repository_branch_check_evidence = $this->provider_settings->branch_checks()->evidence( $type, $package );
					$package_provider_settings        = ProviderSettingsPresenter::package_choices(
						$this->provider_settings->build_existing_package_form( (string) ( $package->get_provider_code() ?? '' ) ),
						(string) ( $package->get_provider_code() ?? '' ),
						$package->get_credential_id()
					);
					$branch_check_context             = $checks->branch_check_credential_context( $package, $package_provider_settings );
					$branch_check_evidence_projection = PackageSource::BRANCH === $package->get_source()
						? PackageStatusProjection::branch_check_evidence(
							$repository_branch_check_evidence,
							$branch_check_context['provider_unavailable'],
							$branch_check_context['branch_check_label'],
							$branch_check_context['branch_check_uses_credential'],
							$branch_check_context['update_label'],
							$branch_check_context['update_uses_credential'],
							$repository_branch_check_outcome,
							$this->repository_branch_check_replayed,
							$this->repository_branch_check_replayed_at
						)
						: null;
					$return_context                   = $this->package_return_context( $type );
					$branch_replay_superseded         = null !== $branch_check_evidence_projection
						? $branch_check_evidence_projection['replay_superseded']
						: ( $this->repository_branch_check_replayed
							&& RepositoryBranchCheckEvidenceStore::is_replayed_check_superseded(
								$repository_branch_check_outcome,
								$this->repository_branch_check_replayed_at,
								$repository_branch_check_evidence,
								$branch_check_context['provider_unavailable']
							) );
					$is_save_landing                  = 'edit' === ( $saved['operation'] ?? null ) && ( $saved['identifier'] ?? null ) === $identifier;
					$branch_save_notice               = null;
					if ( $is_save_landing ) {
						$branch_save_notice = $checks->branch_check_save_notice( $package_view, $package, $identifier, $repository_branch_check_outcome, $package_provider_settings, $branch_check_context, $branch_replay_superseded, $return_context );
						if ( null !== $branch_save_notice ) {
							$this->replace_save_success_with_qualified_notice( $branch_save_notice );
						}
					}
					$release_save_check               = $checks->release_save_check( $package, $type, $has_repository_identity_conflict );
					$this->release_save_check_confirm = $release_save_check['confirm'];
					$release_save_check_code          = $release_save_check['code'];
					$release_save_check_warning       = false;
					if ( $is_save_landing && is_string( $release_save_check_code ) ) {
						$release_message = $checks->release_save_check_notice( $package_view, $package, $identifier, $release_save_check_code, $return_context );
						if ( null !== $release_message ) {
							$release_save_check_warning = true;
							$this->replace_save_success_with_qualified_notice( $release_message );
						}
					}
					$package_branch_readiness = $this->provider_settings->inventory()->build_package_branch_readiness( $package );
					if ( is_array( $package_branch_readiness ) && PackageSource::BRANCH === $package->get_source() ) {
						$verified_push = $checks->package_verified_push_delivery( $package, $package_branch_readiness );
						if ( $verified_push['available'] ) {
							$package_branch_readiness['verified_push_available'] = true;
							$package_branch_readiness['verified_push_at']        = $verified_push['received_at'];
						}
					}
					$repository_confirm_result       = PackageSource::RELEASE_ASSET === $package->get_source()
						? ( $this->release_save_check_confirm ?? $this->requested_package_release_identity_check( $package, $type, $has_repository_identity_conflict ) )
						: ( null !== $branch_check_evidence_projection && $branch_check_evidence_projection['replay_superseded'] ? null : $this->repository_branch_check_confirm );
					$branch_repository_changed_state = null !== $branch_check_evidence_projection
						? PackageStatusProjection::repository_changed_state(
							$repository_confirm_result,
							$branch_check_evidence_projection['result_outcome'],
							$branch_check_evidence_projection['notice_outcome']
						)
						: null;
					$this->release_management?->set_request_repository_confirm(
						$type,
						(string) $package->get_identifier(),
						$package->get_source_revision(),
						PackageSource::RELEASE_ASSET === $package->get_source() ? $repository_confirm_result : null,
						AdminRoutes::repository_id( $package->get_provider_repository_id() ),
						$package->get_deployment_policy()->value,
						$branch_repository_changed_state
					);
					$edit_return_args                                 = PackageEditCheckCoordinator::prefix_return_args( $type, $return_context );
					$edit_repository_identity_conflict                = $has_repository_identity_conflict
						|| ( null === $package_branch_readiness
							&& current_user_can( 'manage_options' )
							&& $this->provider_settings->inventory()->has_repository_identity_conflict( $package ) );
					$submitted_package                                = $this->requested_package_submission();
					$edit_data                                        = $package_view->edit(
						$package,
						$package_provider_settings,
						$package_branch_readiness,
						self::requested_package_source_view(),
						self::requested_advanced_settings_open() || null !== $branch_save_notice || $release_save_check_warning || null !== $this->release_save_check_confirm,
						attempts: $this->deployment_attempts,
						submitted_package: $submitted_package,
						repository_branch_check_outcome: $repository_branch_check_outcome,
						package_return_args: $edit_return_args,
						release_management: $this->release_management,
						repository_identity_conflict: $edit_repository_identity_conflict,
						providers: $this->providers
					);
					$edit_data['repository_branch_check_outcome']     = $repository_branch_check_outcome;
					$edit_data['repository_branch_check_replayed']    = $this->repository_branch_check_replayed;
					$edit_data['repository_branch_check_replayed_at'] = $this->repository_branch_check_replayed_at;
					$edit_data['repository_branch_check_evidence']    = $repository_branch_check_evidence;
					$edit_data['package_branch_check_evidence_projection'] = $branch_check_evidence_projection;
					$edit_data['repository_branch_check_args']             = PackageSource::BRANCH === $package->get_source() && current_user_can( 'manage_options' )
						? PackageAdminController::repository_branch_check_args( $package, $type )
						: null;
					$edit_data['repository_confirm_result']                = $repository_confirm_result;
					$edit_data['is_save_landing']                          = $is_save_landing;
					$edit_data['package_readopt']                          = self::requested_package_readopt( $type, $submitted_package );
					return $this->render( 'packages/edit', $edit_data );
				} catch ( PackageStorageFailure $failure ) {
					return $this->package_storage_failure_index( $package_view, $type, $failure );
				}
			}
		}

		try {
			$packages    = 'plugin' === $type
				? $this->plugins->all_booster_plugins()
				: $this->themes->all_booster_themes();
			$unavailable = ( 'plugin' === $type ? $this->plugins : $this->themes )->unavailable_managed_records();
		} catch ( PackageStorageFailure | InvalidArgumentException $failure ) {
			return $this->package_storage_failure_index( $package_view, $type, $failure );
		}

		$data                         = $this->package_index_data( $packages, $package_view );
		$data['unavailable_packages'] = $unavailable;
		return $this->render( 'packages/index', $data );
	}

	private function render_recovery( PackagePagePresenter $package_view, ?string $identifier = null, ?Throwable $failure = null, bool $unregistered = false ): mixed {
		$type = $package_view->get_type();
		if ( ! current_user_can( 'update_' . $type . 's' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to manage these packages.', 'ran-booster' ) );
		}
		if ( null === $failure && ! $unregistered ) {
			$this->package_admin?->add_success_notice( $this, $type );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only target selection; POST verifies the full confirmation nonce.
		$identifier ??= isset( $_GET['recovery_target'] ) && is_string( $_GET['recovery_target'] ) ? wp_unslash( $_GET['recovery_target'] ) : '';

		return $this->render(
			'packages/recovery',
			$this->package_edit_checks()->recovery_view_data( $package_view, $identifier, $failure, $unregistered )
		);
	}

	/**
	 * Read-only package form repopulation payload at the controller boundary (#1203).
	 *
	 * @return array<string, mixed>|null
	 */
	private function requested_package_submission(): ?array {
		if ( $this->package_edit_saved ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; action handlers own nonce verification before mutations.
		return isset( $_POST['ran_booster'] ) && is_array( $_POST['ran_booster'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only form repopulation; action handlers own nonce verification before mutations.
			? $_POST['ran_booster']
			: null;
	}

	/** @return BranchCheckOutcome|null */
	private function requested_package_repository_branch_check( Package $package, string $type, bool $has_identity_conflict = false ): ?string {
		$result                                    = $this->package_edit_checks()->branch_check( $package, $type, $has_identity_conflict );
		$this->repository_branch_check_replayed    = $result['replayed'];
		$this->repository_branch_check_replayed_at = $result['replayed_at'];
		$this->repository_branch_check_confirm     = $result['confirm'];
		if ( null !== $result['lock_owner_holder'] ) {
			$this->name_refusing_lock_owner( $result['lock_owner_holder'] );
		}

		return $result['outcome'];
	}

	/** @return array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null */
	private function requested_package_release_identity_check( Package $package, string $type, bool $has_identity_conflict ): ?array {
		return $this->package_edit_checks()->release_identity_check( $package, $type, $has_identity_conflict );
	}

	/**
	 * @param array<string, Package>|list<Package> $packages
	 * @return array<string, mixed>
	 */
	private function package_index_data( array $packages, PackagePagePresenter $package_view ): array {
		$providers             = $this->provider_settings->build_package_list();
		$registered            = array_column( $providers, 'code' );
		$provider_restore_args = array();
		$type                  = $package_view->get_type();
		foreach ( $packages as $package ) {
			if ( ! $package instanceof Package ) {
				continue;
			}
			$code = (string) $package->get_provider_code();
			if ( ! in_array( $code, $registered, true ) && ! isset( $provider_restore_args[ $code ] ) ) {
				$provider_restore_args[ $code ] = $this->provider_settings->provider_restore_args( $code );
			}
		}
		$conflicted_providers = array();
		if ( array() !== $provider_restore_args ) {
			foreach ( $this->provider_settings->overview_provider_facts() as $fact_code => $fact ) {
				if ( isset( $provider_restore_args[ $fact_code ] ) && array() === $provider_restore_args[ $fact_code ] && ! $fact['admitted'] ) {
					$conflicted_providers[] = $fact_code;
				}
			}
		}
		$data = $package_view->index(
			$packages,
			$providers,
			self::requested_package_list_state(),
			$this->deployment_admin,
			$this->package_edit_checks()->package_push_delivery_evidence( $packages, $providers ),
			fn ( Package $package ): ?array => $this->provider_settings->branch_checks()->evidence( $type, $package ),
			$provider_restore_args,
			PackageEditCheckCoordinator::prefix_return_args( $type, self::package_list_query_arguments() ),
			$conflicted_providers
		);
		if ( array() !== $provider_restore_args ) {
			$data['provider_restore_args'] = $provider_restore_args;
		}
		if ( array() !== $conflicted_providers ) {
			$data['conflicted_providers'] = $conflicted_providers;
		}

		return $data;
	}

	/** @return array<string, string> */
	private function package_return_context( string $type ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation return context.
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ( $_GET['return_type'] ?? null ) !== $type ) {
			return array();
		}
		$input = array();
		foreach ( array( 's', 'provider', 'source', 'policy', 'attention' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation return context.
			$input[ $key ] = $_GET[ 'return_' . $key ] ?? '';
		}

		return self::package_list_query_arguments( $input );
	}

	private function render_package_create( PackagePagePresenter $package_view ): mixed {
		try {
			$this->db->require_ready();
		} catch ( DatabaseCompatibilityFailure | DatabaseLifecycleFailure ) {
			return $this->database_unavailable_create( $package_view, $package_view->get_type() );
		}
		$success           = $this->package_admin()->add_success_notice( $this, $package_view->get_type() );
		$connect_choices   = $this->connect_choices( $package_view );
		$connection        = $this->requested_connection( $package_view->get_type(), $connect_choices['choices'] ?? array() );
		$failed_release    = ReleaseManagementControls::verified_failed_prospective_install_result( $package_view->get_type() );
		$requested         = self::requested_provider();
		$provider          = $connection['connect_provider'] ?? $requested;
		$provider_choices  = ProviderSettingsPresenter::package_choices( $this->provider_settings->build_package_form( $provider ) );
		$return_credential = $this->requested_credential_saved();
		if ( '' === $return_credential && null !== $failed_release && '' !== ( $failed_release['return_form']['credential_id'] ?? '' ) ) {
			$active            = array_values( array_filter( $provider_choices['providers'], static fn ( array $option ): bool => $option['code'] === $provider_choices['default_provider'] ) );
			$candidate         = $failed_release['return_form']['credential_id'];
			$return_credential = in_array( $candidate, array_column( $active[0]['credential_profiles'] ?? array(), 'id' ), true ) ? $candidate : '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only return prefill validated by PackageConnectionEligibility.
		$return_repository = self::normalize_install_return_fields( $_GET )['return_repository'];
		$create_extras     = array( 'connect_choices' => $connect_choices ) + $connection;
		if ( '' !== $return_credential ) {
			$create_extras['return_credential_id'] = $return_credential;
		}
		if ( '' !== $return_repository && ! isset( $create_extras['connect_repository'] ) ) {
			$create_extras['return_repository'] = $return_repository;
		}
		if ( null !== $failed_release ) {
			$create_extras['release_install_failed'] = true;
			if ( '' !== ( $failed_release['return_form']['deployment_policy'] ?? '' ) ) {
				$create_extras['return_deployment_policy'] = $failed_release['return_form']['deployment_policy'];
			}
			if ( 'prerelease' === $failed_release['channel'] ) {
				$create_extras['return_release_channel'] = 'prerelease';
			}
		}
		return $this->render(
			'packages/create',
			array_merge(
				$create_extras,
				$package_view->create(
					$provider_choices,
					( null !== $requested && '' !== $requested ) || isset( $connection['connect_provider'] ),
					$this->requested_open_picker(),
					self::requested_package_source_view(),
					in_array( $success['operation'] ?? null, array( 'install', 'already-managed' ), true ) ? $success['identifier'] : null,
					self::requested_advanced_settings_open() || isset( $connection['connect_subdirectory'] )
				)
			)
		);
	}

	/**
	 * Keep only presentation-safe fields from a failed, authorized native save.
	 *
	 * @param array<string, mixed> $provider Current provider metadata.
	 * @return array<string, mixed>
	 */
	private function requested_credential_form( array $provider ): array {
		$replace_id = self::requested_provider_repository_id( 'replace_credential' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form state; mutations verify their own nonces.
		$form = array(
			'id'   => $replace_id,
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form disclosure flag.
			'open' => '1' === ( $_GET['add_credential'] ?? null ),
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only return context validated by PackageConnectionEligibility.
		) + self::normalize_install_return_fields( $_GET );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only presentation draft after a rejected POST save.
		$request = $_POST['ran_booster'] ?? null;
		if ( ! AdminHttpTransport::is_post_request() || AdminHttpTransport::is_htmx_request() || ! is_array( $request )
			|| 'save-access-profile' !== ( $request['action'] ?? null ) || ( $provider['code'] ?? '' ) !== ( $request['provider'] ?? null )
			|| ! in_array( 'ran_booster_credentials_error', array_column( $this->messages, 'code' ), true ) ) {
			return $form;
		}
		if ( ! is_string( $request['id'] ?? null ) || ( '' !== $request['id'] && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $request['id'] ) ) ) {
			return $form;
		}
		$form = array(
			'open'          => true,
			'draft'         => true,
			'configuration' => array(),
			'self_destruct' => '1' === ( $request['self_destruct'] ?? null ),
		) + self::normalize_install_return_fields( $request );
		foreach ( array( 'id', 'label', 'kind', 'expires_on' ) as $key ) {
			$form[ $key ] = is_string( $request[ $key ] ?? null ) ? sanitize_text_field( wp_unslash( $request[ $key ] ) ) : '';
		}
		$configuration = is_array( $request['configuration'] ?? null ) ? $request['configuration'] : array();
		foreach ( $provider['credential_kinds'] ?? array() as $kind ) {
			if ( $kind['code'] !== $form['kind'] ) {
				continue;
			}
			foreach ( $kind['fields'] as $field ) {
				$value                                  = $configuration[ $field['key'] ] ?? '';
				$form['configuration'][ $field['key'] ] = is_string( $value )
					? ( 'url' === ( $field['type'] ?? '' )
						? ProviderProfileAdminController::sanitize_draft_url_field( wp_unslash( $value ) )
						: sanitize_text_field( wp_unslash( $value ) ) )
					: '';
			}
		}

		return $form;
	}

	/**
	 * @param array<string, mixed> $source
	 * @return array{return_page: string, return_repository: string, return_connect: string, return_relink: string}
	 */
	private static function normalize_install_return_fields( array $source ): array {
		$raw_page    = is_string( $source['return_page'] ?? null ) ? sanitize_key( wp_unslash( $source['return_page'] ) ) : '';
		$return_page = in_array( $raw_page, array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true ) ? $raw_page : '';
		$return_type = 'ran-booster-themes-create' === $return_page ? 'theme' : 'plugin';
		$raw_repo    = is_string( $source['return_repository'] ?? null ) ? trim( wp_unslash( $source['return_repository'] ) ) : '';
		$raw_relink  = is_string( $source['return_relink'] ?? null ) ? wp_unslash( $source['return_relink'] ) : '';
		$raw_connect = is_string( $source['return_connect'] ?? null ) ? wp_unslash( $source['return_connect'] ) : '';
		$relink      = '' !== $return_page && PackageConnectionEligibility::is_supported_identifier( $return_type, $raw_relink ) ? $raw_relink : '';

		return array(
			'return_page'       => $return_page,
			'return_repository' => '' !== $raw_repo && PackageConnectionEligibility::is_supported_repository( $raw_repo ) ? $raw_repo : '',
			'return_connect'    => '' !== $return_page && '' === $relink && PackageConnectionEligibility::is_supported_identifier( $return_type, $raw_connect ) ? $raw_connect : '',
			'return_relink'     => $relink,
		);
	}

	/** Keep validation feedback only for this response, never in site storage. */
	public function set_credential_validation_feedback( string $provider, string $id, ?string $message, ?string $error ): void {
		$this->credential_validation_feedback = array(
			'provider' => $provider,
			'id'       => $id,
			'message'  => $message,
			'error'    => $error,
		);
	}

	/**
	 * @param mixed $message Notice input is classified defensively before storage.
	 * @return void
	 */
	public function add_message( $message ) {
		$this->record_message( $message );
	}

	/**
	 * Collapse a plain package-edit success and a post-save warning/error into one result (#1379).
	 *
	 * @param array<string, mixed> $qualified_notice
	 */
	private function replace_save_success_with_qualified_notice( array $qualified_notice ): void {
		$this->messages = array_values(
			array_filter(
				$this->messages,
				static fn ( mixed $existing ): bool => ! (
					is_array( $existing )
					&& (
						( 'success' === ( $existing['type'] ?? null )
							&& ( isset( $existing['saved_package'] ) || 'package_edit' === ( $existing['feedback'] ?? null ) ) )
						|| 'package_edit_unverified' === ( $existing['feedback'] ?? null )
					)
				)
			)
		);
		$this->add_message( $qualified_notice );
	}

	/**
	 * @param mixed                $message Notice input is classified defensively before storage.
	 * @param array<string, mixed> $context
	 */
	public function add_failure_message( $message, Throwable $failure, array $context = array() ): void {
		$this->record_message( $message, $failure, $context );
	}

	/** Name the Booster owner of a lock that refused this operator, only while that exact holder still holds it (#1180). */
	public function name_refusing_lock_owner( ?string $holder ): void {
		if ( null === $holder || 1 !== preg_match( WordPressUpdaterLock::OWNER_TOKEN, $holder ) ) {
			return;
		}
		try {
			$owner = ( new WordPressUpdaterLock() )->recorded_owner();
		} catch ( Throwable ) {
			$owner = null;
		}
		$this->updater_lock_owner = null !== $owner && hash_equals( $holder, $owner['token'] ) ? $owner : null;
	}

	/**
	 * @param mixed                $message Notice input is classified defensively before storage.
	 * @param array<string, mixed> $context
	 */
	private function record_message( $message, ?Throwable $failure = null, array $context = array() ): void {
		if ( is_wp_error( $message ) ) {
			$data    = $message->get_error_data();
			$message = array(
				'type'    => 'error',
				'code'    => $message->get_error_code(),
				'data'    => $data,
				'message' => $message->get_error_message(),
			);
			// A producer names its failure with a closed feedback key in the error data, so the notice gets a pointer (#755 R4).
			if ( is_array( $data ) && is_string( $data['feedback'] ?? null ) && 1 === preg_match( '/\A[a-z0-9_]{1,64}\z/', $data['feedback'] ) ) {
				$message['feedback'] = $data['feedback'];
			}
		} elseif ( is_string( $message ) ) {
			$message = array(
				'type'    => 'success',
				'message' => $message,
			);
		}
		$severity = $this->message_severity( $message );
		// Any error after an action the updater lock refused names that lock's Booster owner (#1180).
		if ( 'error' === $severity ) {
			$this->name_refusing_lock_owner( WordPressUpdaterLock::take_refusal() );
		}
		if ( null !== $severity ) {
			$context = array(
				'diagnostic_id' => $this->message_diagnostic_id( $message, $severity ),
				'event'         => 'admin_notice',
				'source'        => 'admin',
			) + $context;

			if ( null === $failure ) {
				BoosterLogger::log( 'admin ' . $severity . ' notice emitted', $context );
			} else {
				BoosterLogger::log_exception( 'admin ' . $severity . ' notice emitted', $failure, $context );
			}
		}

		$this->messages[] = $message;
	}

	/** Mark that this request's package edit saved, so a later reinstall failure renders cleanly from saved state. */
	public function mark_package_edit_saved(): void {
		$this->package_edit_saved = true;
	}

	/** @param array<string, mixed> $request */
	public function post_package_operation( string $action, array $request ): bool|string {
		$this->package_edit_saved = false;
		$package_admin            = $this->package_admin ?? new PackageAdminController();
		$result                   = $package_admin->perform(
			$this,
			$action,
			$request,
			( isset( $_GET['package'] ) || ( isset( $_GET['page'] ) && is_string( $_GET['page'] ) && str_contains( $_GET['page'], '-create' ) ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route selection.
				? $this->package_return_context( str_ends_with( $action, '-theme' ) ? 'theme' : 'plugin' )
				: self::package_list_query_arguments(),
			function ( WP_Error|array $message, array $context ): void {
				$this->record_message( $message, null, $context );
			}
		);
		if ( is_string( $result ) && in_array( $action, array( 'edit-plugin', 'edit-theme' ), true ) ) {
			$source_view = self::requested_package_source_view();
			if ( '' !== $source_view ) {
				return add_query_arg( 'source_view', $source_view, $result );
			}
		}
		return $result;
	}

	private function package_storage_failure_index( PackagePagePresenter $package_view, string $type, PackageStorageFailure|InvalidArgumentException $failure ): mixed {
		$this->add_failure_message(
			$failure instanceof PackageStorageFailure
				? $this->package_storage_error( $failure )
				: new WP_Error( 'ran_booster_package_settings_unreadable', __( 'Booster could not open a package’s saved management settings. No package changes were made.', 'ran-booster' ) ),
			$failure,
			array(
				'operation' => 'read-' . $type . '-packages',
				'step'      => 'package_storage',
			)
		);
		$data                             = $this->package_index_data( array(), $package_view );
		$data['package_list_unavailable'] = true;
		return $this->render( 'packages/index', $data );
	}

	private function database_unavailable_create( PackagePagePresenter $package_view, string $type ): mixed {
		$failure = PackageStorageFailure::unsupported_database();
		$this->add_failure_message(
			$this->package_storage_error( $failure ),
			$failure,
			array(
				'operation' => 'create-' . $type . '-package',
				'step'      => 'database_compatibility',
			)
		);
		$requested = self::requested_provider();

		return $this->render(
			'packages/create',
			$package_view->unavailable_create(
				ProviderSettingsPresenter::package_choices( $this->provider_settings->build_package_form( $requested ) ),
				null !== $requested && '' !== $requested
			)
		);
	}

	private function package_storage_error( PackageStorageFailure $failure ): WP_Error {
		return new WP_Error(
			$failure->get_diagnostic_id(),
			$failure->getMessage(),
			array( 'recovery_required' => $failure->is_recovery_required() )
		);
	}

	public function bulk_package_redirect( string $type, BulkPackageResult $result ): string {
		return $this->package_admin()->bulk_redirect( $type, $result, self::package_list_query_arguments() );
	}

	private function add_bulk_package_notice( string $type ): void {
		$this->package_admin()->add_bulk_notice(
			$this,
			$type,
			function ( array $message, array $context ): void {
				$this->record_message( $message, null, $context );
			}
		);
	}

	private function package_admin(): PackageAdminController {
		return $this->package_admin ?? throw new \Error( 'The package administration controller is unavailable.' );
	}

	private function message_severity( mixed $message ): ?string {
		if ( $message instanceof WP_Error ) {
			return 'error';
		}
		if ( is_array( $message ) && in_array( $message['type'] ?? null, array( 'info', 'warning', 'error' ), true ) ) {
			return $message['type'];
		}

		return null;
	}

	private function message_diagnostic_id( mixed $message, string $severity ): string {
		$diagnostic_id = $message instanceof WP_Error
			? $message->get_error_code()
			: ( is_array( $message ) ? ( $message['code'] ?? '' ) : '' );

		return is_string( $diagnostic_id ) && preg_match( '/^[a-z0-9][a-z0-9._-]{0,190}$/D', $diagnostic_id ) === 1
			? $diagnostic_id
			: 'ran_booster_admin_' . $severity;
	}

	/**
	 * The install form's "Connect an installed plugin/theme" choices (#1424) and the managed
	 * repositories its lookup recognises (#1473), or null where Connect is unavailable.
	 *
	 * @return array{choices: list<array{identifier: string, name: string, eligible: bool, reason: string, provider: string, repository: string, suggest_provider: string, suggest_repository: string, working_copy: string, wordpress_org: bool}>, managed: list<array{provider: string, repository_id: string, repository: string, subdirectory: string, name: string, url: string}>}|null
	 */
	private function connect_choices( PackagePagePresenter $package_view ): ?array {
		$type = $package_view->get_type();
		if ( ! RuntimeSupport::current()->allows_managed_operations()
			|| ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'theme' === $type ? 'install_themes' : 'install_plugins' )
			|| ! current_user_can( 'theme' === $type ? 'update_themes' : 'update_plugins' ) ) {
			return null;
		}
		try {
			$managed   = $this->managed_packages_for_type( $type );
			$providers = null === $this->providers ? array() : array_values( $this->providers->metadata() );
		} catch ( Throwable ) {
			return null;
		}
		$branch_sources_allowed = ! PackageSourceGate::pauses( PackageSource::BRANCH );
		$eligibility            = new PackageConnectionEligibility( $providers, function_exists( 'get_site_transient' ) ? get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) : false );
		// A Plugin URI or Theme URI is only a suggestion; with no update record it is read like an Update URI.
		$suggestions = new PackageConnectionEligibility( $providers, null );
		$choices     = array();
		foreach ( $this->installed_headers( $type ) as $identifier => $headers ) {
			$reason = match ( true ) {
				'plugin' === $type && str_contains( $identifier, '/' ) && PackageMutationGuard::is_booster_folder( 'plugin', PackageDirectory::installed_slug( 'plugin', $identifier ) ) => 'booster',
				isset( $managed[ $identifier ] ) => 'managed',
				'plugin' === $type && ! str_contains( $identifier, '/' ) => 'single_file',
				default => '',
			};
			$supported  = '' === $reason && PackageConnectionEligibility::is_supported_identifier( $type, $identifier );
			$connection = $supported
				? $eligibility->branch_connection( $identifier, $headers['update_uri'], $headers['version'], $branch_sources_allowed )
				: null;
			if ( $supported && null === $connection ) {
				$reason = $eligibility->branch_ineligible_reason( $identifier, $headers['update_uri'] );
			}
			$suggestion = null !== $connection && '' === $connection['repository'] && '' !== trim( $headers['uri'] )
				? $suggestions->connection( $identifier, $headers['uri'] )
				: null;
			$folder     = 'plugin' === $type
				? ( defined( 'WP_PLUGIN_DIR' ) ? rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . PackageDirectory::installed_slug( 'plugin', $identifier ) : '' )
				: rtrim( (string) get_theme_root( $identifier ), '/\\' ) . '/' . $identifier;
			$marker     = '';
			if ( null !== $connection && '' !== $folder ) {
				foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $candidate ) {
					if ( file_exists( $folder . '/' . $candidate ) || is_link( $folder . '/' . $candidate ) ) {
						$marker = $candidate;
						break;
					}
				}
			}
			$choices[] = array(
				'identifier'         => $identifier,
				'name'               => $headers['name'],
				'eligible'           => null !== $connection,
				'reason'             => $reason,
				'provider'           => $connection['provider'] ?? '',
				'repository'         => $connection['repository'] ?? '',
				'suggest_provider'   => $suggestion['provider'] ?? '',
				'suggest_repository' => $suggestion['repository'] ?? '',
				'working_copy'       => $marker,
				'wordpress_org'      => null !== $connection && $connection['wordpress_org'],
			);
		}
		usort( $choices, static fn ( array $a, array $b ): int => strnatcasecmp( $a['name'], $b['name'] ) );
		$managed_repositories = array();
		foreach ( $managed as $package ) {
			$identifier = (string) $package->get_identifier();
			if ( '' === $identifier ) {
				continue;
			}
			$managed_repositories[] = array(
				'provider'      => (string) $package->get_provider_code(),
				'repository_id' => (string) $package->get_provider_repository_id(),
				'repository'    => (string) $package->get_repository(),
				'subdirectory'  => (string) $package->get_subdirectory(),
				'name'          => $package->get_display_name(),
				'url'           => add_query_arg(
					array(
						'page'    => $package_view->get_page_slug(),
						'package' => rawurlencode( $identifier ),
					),
					$package_view->get_admin_url()
				),
			);
		}

		return array(
			'choices' => $choices,
			'managed' => $managed_repositories,
		);
	}

	/**
	 * Every installed plugin or theme with the headers Connect reads.
	 *
	 * @return array<string, array{name: string, version: ?string, update_uri: string, uri: string}>
	 */
	private function installed_headers( string $type ): array {
		$installed = array();
		if ( 'plugin' === $type ) {
			if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$items = function_exists( 'get_plugins' ) ? get_plugins() : array();
		} else {
			$items = function_exists( 'wp_get_themes' ) ? wp_get_themes() : array();
		}
		foreach ( $items as $key => $item ) {
			$read                       = is_object( $item )
				? static fn ( string $field ): mixed => $item->get( $field )
				: static fn ( string $field ): mixed => $item[ $field ] ?? null;
			$name                       = $read( 'Name' );
			$version                    = $read( 'Version' );
			$update_uri                 = $read( 'UpdateURI' );
			$uri                        = $read( 'plugin' === $type ? 'PluginURI' : 'ThemeURI' );
			$installed[ (string) $key ] = array(
				'name'       => is_string( $name ) && '' !== $name ? $name : (string) $key,
				'version'    => is_string( $version ) ? $version : null,
				'update_uri' => is_string( $update_uri ) ? $update_uri : '',
				'uri'        => is_string( $uri ) ? $uri : '',
			);
		}

		return $installed;
	}

	/** @return array<string, Package> */
	private function managed_packages_for_type( string $type ): array {
		return 'plugin' === $type
			? $this->plugins->all_booster_plugins()
			: $this->themes->all_booster_themes();
	}

	/**
	 * Read the Plugins or Themes screen's "Connect to Booster" preselection (#959, #892), re-adoption
	 * prefill (#1515) and the recovery link (#1424).
	 *
	 * @param list<array{identifier: string, eligible: bool, provider: string, repository: string}> $choices
	 * @return array{connect_identifier?: string, connect_repository?: string, connect_provider?: string, connect_subdirectory?: string}
	 */
	private function requested_connection( string $type = 'plugin', array $choices = array() ): array {
		$install_capability = 'theme' === $type ? 'install_themes' : 'install_plugins';
		$update_capability  = 'theme' === $type ? 'update_themes' : 'update_plugins';
		if ( ! RuntimeSupport::from_multisite( is_multisite() )->allows_managed_operations()
			|| ! RuntimeSupport::current()->allows_managed_operations()
			|| ! current_user_can( 'manage_options' )
			|| ! current_user_can( $install_capability )
			|| ! current_user_can( $update_capability ) ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill; connecting validates the target and nonce.
		$requested = isset( $_GET['connect'] ) ? 'connect' : 'relink';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill.
		$identifier = isset( $_GET[ $requested ] ) && is_string( $_GET[ $requested ] ) ? wp_unslash( $_GET[ $requested ] ) : '';
		if ( ! PackageConnectionEligibility::is_supported_identifier( $type, $identifier ) ) {
			return array();
		}
		$choice = null;
		foreach ( $choices as $candidate ) {
			if ( $candidate['eligible'] && $candidate['identifier'] === $identifier ) {
				$choice = $candidate;
				break;
			}
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill.
		$repository = isset( $_GET['repository'] ) && is_string( $_GET['repository'] ) ? wp_unslash( $_GET['repository'] ) : '';
		$connection = array( 'connect_identifier' => $identifier );
		if ( PackageConnectionEligibility::is_supported_repository( $repository ) ) {
			$connection['connect_repository'] = $repository;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill.
		$raw_provider = isset( $_GET['provider'] ) && is_string( $_GET['provider'] ) ? wp_unslash( $_GET['provider'] ) : '';
		if ( '' !== $raw_provider ) {
			try {
				$connection['connect_provider'] = ProviderCode::parse( $raw_provider )->value;
			} catch ( InvalidProviderCode ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Ignore unknown provider prefill hints.
			}
		}
		if ( null !== $choice && '' !== $choice['repository'] ) {
			$connection['connect_provider']   = $choice['provider'];
			$connection['connect_repository'] = $choice['repository'];
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill.
		$raw_subdirectory = isset( $_GET['subdirectory'] ) && is_string( $_GET['subdirectory'] ) ? wp_unslash( $_GET['subdirectory'] ) : '';
		if ( '' !== trim( $raw_subdirectory ) ) {
			try {
				$subdirectory = PackageDirectory::normalize( $raw_subdirectory );
				if ( null !== $subdirectory && 1 === preg_match( '//u', $subdirectory ) && 0 === preg_match( '/[<>"\'`]/', $subdirectory ) ) {
					$connection['connect_subdirectory'] = $subdirectory;
				}
			} catch ( InvalidArgumentException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Ignore malformed subdirectory prefill hints.
			}
		}

		return $connection;
	}

	private function requested_credential_saved(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only credential preselect identifier.
		if ( 'replace' === ( $_GET['return_mode'] ?? null ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only credential preselect identifier.
		$id = isset( $_GET['credential_saved'] ) && is_string( $_GET['credential_saved'] ) ? trim( wp_unslash( $_GET['credential_saved'] ) ) : '';

		return 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $id ) ? $id : '';
	}

	private function requested_open_picker(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Read-only picker disclosure flag.
		return ! isset( $_POST['ran_booster'] ) && isset( $_GET['open_picker'] ) && is_scalar( $_GET['open_picker'] ) && '1' === (string) wp_unslash( (string) $_GET['open_picker'] );
	}

	public static function normalize_tab_key( mixed $requested_tab ): string {
		return is_string( $requested_tab ) ? strtolower( trim( $requested_tab ) ) : '';
	}

	/** @return array{view: string, task: string}|null */
	public static function requested_provider_route(): ?array {
		$provider_view = self::requested_route_slug( 'view', AdminRoutes::PROVIDER_VIEWS, 'overview' );
		$provider_task = self::requested_route_slug( 'panel', AdminRoutes::PROVIDER_TASKS, 'repositories' );

		return null === $provider_view || null === $provider_task
			? null
			: array(
				'view' => $provider_view,
				'task' => $provider_task,
			);
	}

	/** @param list<string> $allowed */
	private static function requested_route_slug( string $key, array $allowed, string $fallback ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only allowlisted route selection.
		if ( ! isset( $_GET[ $key ] ) ) {
			return $fallback;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only allowlisted route selection.
		$value = is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';

		return in_array( $value, $allowed, true ) ? $value : null;
	}

	private static function requested_provider_repository_id( string $key = 'repository' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only repository selection.
		$value = $_GET[ $key ] ?? null;
		if ( ! is_string( $value ) ) {
			return '';
		}
		$candidate = wp_unslash( $value );

		return AdminRoutes::repository_id( 'repository' === $key ? $candidate : trim( $candidate ) );
	}

	/**
	 * @return array{search: string, kind: string, scope: string, status: string, orderby: string, order: string, paged: int, per_page: int}
	 */
	private static function requested_provider_list_state(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter and pagination state.
		$query    = $_GET;
		$orderby  = self::query_key( $query, 'orderby', 'name' );
		$paged    = isset( $query['paged'] ) && is_scalar( $query['paged'] ) ? abs( (int) $query['paged'] ) : 1;
		$per_page = isset( $query['per_page'] ) && is_scalar( $query['per_page'] ) ? abs( (int) $query['per_page'] ) : 20;

		return array(
			'search'   => substr( trim( isset( $query['s'] ) && is_string( $query['s'] ) ? sanitize_text_field( wp_unslash( $query['s'] ) ) : '' ), 0, 100 ),
			'kind'     => self::query_key( $query, 'kind' ),
			'scope'    => self::query_key( $query, 'scope' ),
			'status'   => self::query_key( $query, 'status' ),
			'orderby'  => in_array( $orderby, array( 'name', 'kind', 'scope', 'usage', 'health' ), true ) ? $orderby : 'name',
			'order'    => 'desc' === self::query_key( $query, 'order', 'asc' ) ? 'desc' : 'asc',
			'paged'    => max( 1, $paged ),
			'per_page' => in_array( $per_page, array( 20, 50 ), true ) ? $per_page : 20,
		);
	}

	/**
	 * @param array<string, mixed>|null $input
	 * @return array{search: string, provider: string, source: string, policy: string, attention: string}
	 */
	private static function requested_package_list_state( ?array $input = null ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only package list filter state.
		$input   ??= $_GET;
		$source    = self::query_key( $input, 'source' );
		$policy    = self::query_key( $input, 'policy' );
		$attention = self::query_key( $input, 'attention' );

		return array(
			'search'    => substr( trim( isset( $input['s'] ) && is_string( $input['s'] ) ? sanitize_text_field( wp_unslash( $input['s'] ) ) : '' ), 0, 100 ),
			'provider'  => substr( self::query_key( $input, 'provider' ), 0, 64 ),
			'source'    => in_array( $source, array( PackageSource::BRANCH->value, PackageSource::RELEASE_ASSET->value ), true ) ? $source : '',
			'policy'    => in_array( $policy, array( DeploymentPolicy::AUTOMATIC->value, DeploymentPolicy::MANUAL->value, DeploymentPolicy::DISABLED->value ), true ) ? $policy : '',
			// Failed or needs review (#948), or paused by a source setting (#888); derived at render, never a package list.
			'attention' => in_array( $attention, array( 'failed', 'paused' ), true ) ? $attention : '',
		);
	}

	/**
	 * @param array<string, mixed>|null $input
	 * @return array<string, string>
	 */
	private static function package_list_query_arguments( ?array $input = null ): array {
		$state = self::requested_package_list_state( $input );

		return array_filter(
			array(
				's'         => $state['search'],
				'provider'  => $state['provider'],
				'source'    => $state['source'],
				'policy'    => $state['policy'],
				'attention' => $state['attention'],
			),
			static fn ( string $value ): bool => '' !== $value
		);
	}

	private static function requested_package_source_view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only disclosure view selection.
		$value = self::query_key( $_GET, 'source_view' );

		return in_array( $value, array( 'branch', 'release_asset' ), true ) ? $value : '';
	}

	private static function requested_advanced_settings_open(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only disclosure state.
		return '1' === self::query_key( $_GET, 'ran_booster_open_advanced' ) || '' !== self::requested_package_source_view();
	}

	/** @param array<string, mixed>|null $submitted */
	private static function requested_package_readopt( string $type, ?array $submitted ): bool {
		if ( ! PackageStatusProjection::can_readopt( $type ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only confirmation form mode.
		if ( isset( $_GET['readopt'] ) && is_string( $_GET['readopt'] ) && '1' === wp_unslash( $_GET['readopt'] ) ) {
			return true;
		}

		return is_array( $submitted )
			&& is_scalar( $submitted['action'] ?? null )
			&& sanitize_key( wp_unslash( (string) $submitted['action'] ) ) === 'unlink-' . $type
			&& is_scalar( $submitted['readopt'] ?? null )
			&& '1' === (string) $submitted['readopt'];
	}

	private static function requested_provider(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only provider selection.
		return isset( $_GET['provider'] ) && is_string( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : null;
	}

	private static function has_canonical_query_flag( string $name, string $expected ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only post-redirect status indicator.
		$value = $_GET[ $name ] ?? null;
		if ( $expected !== $value ) {
			return false;
		}
		$query_string = $_SERVER['QUERY_STRING'] ?? null;
		if ( ! is_string( $query_string ) || '' === $query_string ) {
			$request_uri  = is_string( $_SERVER['REQUEST_URI'] ?? null ) ? strtok( $_SERVER['REQUEST_URI'], '#' ) : '';
			$query_start  = is_string( $request_uri ) ? strpos( $request_uri, '?' ) : false;
			$query_string = false === $query_start ? '' : substr( $request_uri, $query_start + 1 );
		}
		if ( '' === $query_string ) {
			return false;
		}
		$canonical_value = null;
		foreach ( explode( '&', $query_string ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$parts = explode( '=', $pair, 2 );
			$key   = rawurldecode( str_replace( '+', ' ', $parts[0] ) );
			if ( $name === $key ) {
				$canonical_value = rawurldecode( str_replace( '+', ' ', $parts[1] ?? '' ) );
			}
		}

		return $expected === $canonical_value;
	}

	/** @param array<string, mixed> $query */
	private static function query_key( array $query, string $key, string $fallback = '' ): string {
		return isset( $query[ $key ] ) && is_string( $query[ $key ] ) ? sanitize_key( wp_unslash( $query[ $key ] ) ) : $fallback;
	}

	/** @return array<string, mixed> */
	private function debug_capture_payload(): array {
		$fallback = array(
			'state'           => 'unavailable',
			'filename'        => 'ran-booster-debug.php',
			'configured_path' => null,
			'capture_until'   => '',
			'delete_after'    => '',
			'content'         => '',
		);
		if ( null === $this->debug_capture ) {
			return $fallback;
		}

		if ( current_user_can( 'manage_options' ) && current_user_can( 'activate_plugins' ) ) {
			$fallback['configured_path'] = $this->debug_capture->configured_path();
		}
		try {
			$snapshot = $this->debug_capture->snapshot();
		} catch ( Throwable $failure ) {
			$this->log_admin_step_failure( 'debug capture snapshot unavailable', $failure, 'debug_capture_snapshot' );
			return $fallback;
		}

		$lines = array();
		foreach ( $snapshot['entries'] as $entry ) {
			$lines[] = $entry['at'] . ' ' . $entry['line'];
		}

		return array(
			'state'           => $snapshot['state'],
			'filename'        => $snapshot['filename'],
			'configured_path' => $fallback['configured_path'],
			'capture_until'   => $snapshot['active_until'] ?? '',
			'delete_after'    => $snapshot['expires_at'] ?? '',
			'content'         => implode( "\n", $lines ),
		);
	}

	private function tab_links(): ProviderTabLinks {
		return $this->tab_links ??= new ProviderTabLinks(
			fn (): AdminTabRegistry => $this->admin_tabs ?? throw new LogicException( 'Booster admin tabs are not configured.' )
		);
	}

	private function hidden_provider_tab_key(): ?string {
		try {
			return $this->github_visibility?->hidden_navigation_key();
		} catch ( Throwable ) {
			return null;
		}
	}

	/** @return list<array{key: string, label: string, url: string, active: bool, provider: bool}> */
	private function tab_navigation( string $selected_key ): array {
		if ( null === $this->admin_tabs ) {
			return array();
		}

		$admin_url           = AdminRoutes::admin_url();
		$tabs                = array();
		$hidden_provider_key = $this->hidden_provider_tab_key();
		$entry               = static fn ( string $key, string $label, string $url, bool $provider ): array => array(
			'key'      => $key,
			'label'    => $label,
			'url'      => $url,
			'active'   => $selected_key === $key,
			'provider' => $provider,
		);
		foreach ( $this->admin_tabs->all() as $tab ) {
			$tab_key = $tab->get_key();
			if ( null !== $hidden_provider_key && $hidden_provider_key === $tab_key ) {
				continue;
			}
			$tabs[] = $entry(
				$tab_key,
				$tab->get_label(),
				'portability' === $tab_key ? $admin_url . '?page=ran-booster-transporter' : $admin_url . '?page=ran-booster&tab=' . rawurlencode( $tab_key ),
				$tab->is_provider()
			);
		}
		foreach ( $this->admin_add_ons?->all() ?? array() as $tab ) {
			if ( null !== $this->admin_tabs->find( $tab->key() ) ) {
				continue;
			}
			$tabs[] = $entry( $tab->key(), $tab->label(), $admin_url . '?page=ran-booster&tab=' . rawurlencode( $tab->key() ), false );
		}
		return $tabs;
	}

	/**
	 * Render a Booster admin screen inside the shared base template after verifying manage_options.
	 *
	 * @param array<string, mixed> $data Controller-supplied view locals for the target template.
	 * @return mixed The included base template result, or an overridden test renderer payload.
	 */
	protected function render( string $view, array $data = array() ): mixed {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to access Booster administration pages.', 'ran-booster' ) );
		}

		$defaults = array();
		if ( ! isset( $data['provider_extensions'] ) ) {
			$extensions = array();
			foreach ( $this->providers?->metadata() ?? array() as $provider_metadata ) {
				if ( null !== $provider_metadata->extension ) {
					$extensions[ (string) $provider_metadata->code ] = $provider_metadata->extension;
				}
			}
			$defaults['provider_extensions'] = $extensions;
		}
		if ( ! isset( $data['add_on_extensions'] ) ) {
			$defaults['add_on_extensions'] = $this->admin_add_ons?->extensions() ?? array();
		}
		if ( ! isset( $data['tabs'] ) ) {
			$defaults['tabs'] = $this->tab_navigation( '' );
		}

		$overrides = array(
			'view'                                => $view,
			'development_environment_detected'    => DevelopmentEnvironmentDetector::is_likely(),
			'onboarding_local_development_notice' => $this->should_show_local_development_notice(
				$this->is_local_development_onboarding( $view, $data ),
				DevelopmentSafetyNoticeController::SURFACE_ONBOARDING
			),
			'install_local_development_notice'    => $this->should_show_local_development_notice(
				$this->is_local_development_install( $view ),
				DevelopmentSafetyNoticeController::SURFACE_INSTALL
			),
			'messages'                            => $this->messages,
			'name'                                => $this->booster->get_name(),
			'core_self_update_development_notice' => $this->core_self_update_development_notice,
			'updater_lock_owner'                  => $this->updater_lock_owner,
		);
		if ( isset( $data['package_view'] ) && $data['package_view'] instanceof PackagePagePresenter ) {
			$package_type                     = $data['package_view']->get_type();
			$return_list                      = 'packages/index' === $view ? self::package_list_query_arguments() : $this->package_return_context( $package_type );
			$overrides['package_return_list'] = $return_list;
			$overrides['package_return_args'] = PackageEditCheckCoordinator::prefix_return_args( $package_type, $return_list );
		}
		if ( null !== $this->plugin_headers ) {
			$overrides['plugin_headers'] = $this->plugin_headers;
		}

		return self::include_base_view( array_merge( $data, $defaults, $overrides ) );
	}

	/**
	 * Isolate base template execution from Dashboard instance state and bind controller-owned locals.
	 *
	 * @param array<string, mixed> $context Fixed controller-assembled view locals including 'view'.
	 * @return mixed Included template return value.
	 */
	private static function include_base_view( array $context ): mixed {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Dashboard::render() passes fixed controller locals after manage_options verification; request keys never enter $context.
		extract( $context, EXTR_SKIP );

		return include __DIR__ . '/../views/base.php';
	}

	/** @param array<string, mixed> $data Canonical view projection. */
	private function is_local_development_onboarding( string $view, array $data ): bool {
		return 'index' === $view
			&& 'overview' === ( $data['tab'] ?? null )
			&& isset( $data['onboarding'] )
			&& is_array( $data['onboarding'] )
			&& 'dashboard' !== ( $data['onboarding']['view'] ?? 'onboarding' )
			&& PackageSourceGate::is_development_site();
	}

	private function is_local_development_install( string $view ): bool {
		return 'packages/create' === $view && PackageSourceGate::is_development_site();
	}

	private function should_show_local_development_notice( bool $eligible, string $surface ): bool {
		return $eligible && ! DevelopmentSafetyNoticeController::is_surface_dismissed( get_current_user_id(), $surface );
	}

	private function log_admin_step_failure( string $message, Throwable $failure, string $step ): void {
		BoosterLogger::log_exception(
			$message,
			$failure,
			array(
				'source' => 'admin',
				'step'   => $step,
			)
		);
	}

	private function general_settings_service(): GeneralSettingsAdminService {
		return new GeneralSettingsAdminService(
			$this->plugins,
			$this->themes,
			$this->general_preferences,
			$this->github_visibility,
			$this->core_updates,
			$this->secrets_storage
		);
	}

	private function package_edit_checks(): PackageEditCheckCoordinator {
		return new PackageEditCheckCoordinator(
			$this->provider_settings->branch_checks(),
			$this->provider_settings->inventory(),
			$this->plugins,
			$this->themes,
			$this->deployment_attempts,
			$this->removals,
			null !== $this->admin_tabs ? $this->tab_links() : null,
			$this->release_management
		);
	}
}
