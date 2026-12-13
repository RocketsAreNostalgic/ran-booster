<?php
/**
 * Core WordPress admin screen rendering, routing, and request-scoped notice coordination.
 *
 * @package RAN\Booster
 */

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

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
use RAN\Admin\CredentialAuthority;
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\DashboardRequestNormalizer;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\DevelopmentEnvironmentDetector;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\GitHubVisibility;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackageEditCheckCoordinator;
use RAN\Admin\PackageInstallContextService;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\ProviderTabLinks;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\Admin\RepositoryPickerController;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\RepositoryProvider\ProviderRegistry;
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

	private ProviderSettingsPresenter $provider_settings;
	private TroubleshootingService $troubleshooting;
	/** @var array{providers: array<string, string>, provider_locator_hints: array<string, string>, credentials: array<string, list<array{id: string, label: string}>>, selected_provider: string, credential_id: string, repository: string, ran: bool, results: list<array{status: string, code: string, message: string, remediation: string}>, partial: bool, partial_reason: string|null, report: string, core_self_update: array<string, mixed>}|null */
	private ?array $troubleshooting_payload = null;

	/** @var array{text:string,filename:string}|null */
	private ?array $support_report_payload = null;

	private ?AdminTabRegistry $admin_tabs;

	private ?ProviderTabLinks $tab_links = null;
	private ?AdminAddOnRegistry $admin_add_ons;
	private ?RepositoryWebhookManagementControls $webhook_management;
	private ?CoreSelfUpdateDevelopmentNotice $core_self_update_development_notice;

	private ?ProviderDocumentationPresenter $provider_documentation;
	private ?PackageAdminController $package_admin            = null;
	private ?DeploymentAttemptRepository $deployment_attempts = null;
	private DeploymentAdminPresenter $deployment_admin;
	private ?ActivityStore $overview_activity = null;
	private PackagePagePresenter $plugin_pages;
	private PackagePagePresenter $theme_pages;
	private ?TemporaryDebugCapture $debug_capture        = null;
	private ?GeneralPreferenceStore $general_preferences = null;
	private ?GitHubVisibility $github_visibility         = null;
	private ?CoreSelfUpdateStatus $core_updates          = null;
	/** @var array<string,string> */
	private array $general_attempted       = array();
	private ?string $general_failed_scope  = null;
	private bool $general_save_level_error = false;
	private bool $package_edit_saved       = false;
	/** @var array<string,string> */
	private array $general_errors                                     = array();
	private ?string $general_feedback                                 = null;
	private ?SecretsStorageProvisioner $secrets_storage               = null;
	private ?SecretsStorageProvisioningResult $secrets_storage_result = null;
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
		ProviderSettingsPresenter $provider_settings,
		TroubleshootingService $troubleshooting,
		?AdminTabRegistry $admin_tabs = null,
		?ProviderDocumentationPresenter $provider_documentation = null,
		?PackageOperationService $package_operations = null,
		?DeploymentAttemptRepository $deployment_attempts = null,
		?TemporaryDebugCapture $debug_capture = null,
		?SecretsStorageProvisioner $secrets_storage = null,
		?AdminAddOnRegistry $admin_add_ons = null,
		?RepositoryWebhookManagementControls $webhook_management = null,
		?CoreSelfUpdateDevelopmentNotice $core_self_update_development_notice = null,
		private ?PackageRemovalService $removals = null,
		?ActivityStore $activity = null,
		?GeneralPreferenceStore $general_preferences = null,
		?GitHubVisibility $github_visibility = null,
		?CoreSelfUpdateStatus $core_updates = null,
		private ?CredentialExpiryNotice $credential_expiry_notice = null,
		private ?ProviderRegistry $providers = null,
		private ?WebhookReadiness $webhook_readiness = null,
		private ?ReleaseManagementControls $release_management = null,
		?RepositoryPickerController $repository_picker = null,
		?DeploymentAdminPresenter $deployment_admin = null,
		?PackageAdminController $package_admin = null,
		private ?PortabilityController $portability = null
	) {
		$this->overview_activity   = $activity;
		$this->general_preferences = $general_preferences;
		$this->github_visibility   = $github_visibility;
		$this->core_updates        = $core_updates;
		$this->db                  = $db;
		$this->plugins             = $plugins;
		$this->booster             = $booster;
		$this->themes              = $themes;

		$this->provider_settings = $provider_settings;
		$this->troubleshooting   = $troubleshooting;

		$this->admin_tabs             = $admin_tabs;
		$this->provider_documentation = $provider_documentation;
		$this->deployment_attempts    = $deployment_attempts;
		$this->deployment_admin       = $deployment_admin ?? new DeploymentAdminPresenter(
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

		$this->debug_capture                       = $debug_capture;
		$this->secrets_storage                     = $secrets_storage;
		$this->admin_add_ons                       = $admin_add_ons;
		$this->webhook_management                  = $webhook_management;
		$this->core_self_update_development_notice = $core_self_update_development_notice;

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
	}

	/**
	 * Run WordPress's own update check for the install form's package type when an installed,
	 * unmanaged package with no `Update URI` is missing from the record (#1424).
	 */
	public function refresh_install_update_record( string $type ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request-method gate; the check changes no Booster state.
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || wp_doing_ajax()
			|| ! current_user_can( 'manage_options' )
			|| ( is_multisite() && ! is_main_site() && ! is_network_admin() ) ) {
			return;
		}
		$this->package_install_context()->refresh_install_update_record( $type );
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
		$admin_url       = $this->admin_page_url( 'admin.php' );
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
			$data['onboarding'] = ( new OnboardingPresenter( $this->webhook_readiness ) )->build_overview(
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
				: ( null !== $this->troubleshooting_payload ? 'diagnostics' : DashboardRequestNormalizer::requested_route_slug( 'panel', AdminRoutes::TROUBLESHOOTING_PANELS, 'installation' ) );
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
			$data['provider_list_state']                = DashboardRequestNormalizer::requested_provider_list_state();
			$data['replace_credential']                 = DashboardRequestNormalizer::requested_provider_repository_id( 'replace_credential' );
			$data['credential_form_request']            = $this->requested_credential_form( $data['provider'] );
			$data['requested_repository_id']            = DashboardRequestNormalizer::requested_provider_repository_id();
			$data['verified_repository_pushes']         = null === $provider || 'overview' !== $provider_view
				? null
				: $checks->verified_repository_pushes(
					$provider,
					$checks->repository_ids_from_inventory( $data['provider_repositories'] ?? null )
				);
			$data                                       = array_merge( $data, ( new ProviderRepositoryRowsNormalizer() )->project_page( $data, $this->webhook_management ) );
			$data                                       = array_merge( $data, $this->provider_settings->build_profile_list_projection( $data ) );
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
					BoosterLogger::log_exception(
						'portability export credentials unavailable',
						$failure,
						array(
							'source' => 'admin',
							'step'   => 'portability_export_credentials',
						)
					);
					$data['portability_export_credential_groups']       = array();
					$data['portability_export_credentials_unavailable'] = true;
				}
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception(
					'portability export rows unavailable',
					$failure,
					array(
						'source' => 'admin',
						'step'   => 'portability_export_rows',
					)
				);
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
	 * Render the one Core-owned logging region affected by an explicit capture start or stop.
	 */
	public function render_debug_capture_region( ?string $error = null ): string {
		$debug_capture       = $this->debug_capture_payload();
		$debug_capture_error = $error;

		ob_start();
		require __DIR__ . '/../views/debug-capture.php';

		return (string) ob_get_clean();
	}

	public function set_secrets_storage_provisioning_result( SecretsStorageProvisioningResult $result ): void {
		$this->secrets_storage_result = $result;
		$this->storage_payload        = null;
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

	/** @param array{provider: string, credential_id?: string|null, repository?: string|null} $request */
	public function post_run_troubleshooting( array $request ): void {
		$this->troubleshooting_payload = $this->troubleshooting->diagnose(
			$request['provider'],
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
				$this->admin_page_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' ),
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
					'general_saved'                        => DashboardRequestNormalizer::has_canonical_query_flag( 'general_saved', '1' ),
					'secrets_storage'                      => $storage,
					'credential_storage_documentation_url' => $this->admin_page_url( 'admin.php?page=ran-booster&tab=documentation#ran-booster-credential-storage' ),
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
		$this->general_failed_scope     = $scope;
		$this->general_save_level_error = true;
		$this->general_feedback         = $message;
	}

	/** @return array<string,mixed> */
	private function general_settings_data(): array {
		$data                   = $this->general_settings_service()->view_data(
			array(
				'feedback'         => $this->general_feedback,
				'errors'           => $this->general_errors,
				'attempted'        => $this->general_attempted,
				'failed_scope'     => $this->general_failed_scope,
				'save_level_error' => $this->general_save_level_error,
			),
			dirname( __DIR__ ) . '/ran-booster.php',
			$this->plugin_version()
		);
		$this->general_feedback = is_string( $data['general_feedback'] ?? null ) ? $data['general_feedback'] : null;

		return $data;
	}

	/** @param array<string,mixed> $request */
	public function post_save_general_settings( array $request ): bool {
		$outcome                        = $this->general_settings_service()->save( $request, dirname( __DIR__ ) . '/ran-booster.php', $this->plugin_version() );
		$this->general_attempted        = $outcome['attempted'];
		$this->general_errors           = $outcome['errors'];
		$this->general_failed_scope     = $outcome['failed_scope'];
		$this->general_save_level_error = $outcome['save_level_error'];
		if ( null !== $outcome['feedback'] ) {
			$this->general_feedback = $outcome['feedback'];
		}

		return $outcome['saved'];
	}

	public function post_check_core_updates(): void {
		$this->general_feedback = $this->general_settings_service()->check_core_updates();
	}

	private function storage_status( bool $log_diagnostics = true ): ?SecretsStorageProvisioningResult {
		$this->secrets_storage_result = $this->general_settings_service()->storage_status( $this->secrets_storage_result, $log_diagnostics );

		return $this->secrets_storage_result;
	}

	/** @return array{status:string,reason_code:string,message:string,url:string,file_mods_disabled:bool}|null */
	public function storage_summary(): ?array {
		return $this->general_settings_service()->storage_summary(
			$this->storage_status(),
			$this->admin_page_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' )
		);
	}

	/**
	 * Read-only configuration projection; never starts authentication or recovery.
	 *
	 * @return array{state:string,message:string,url?:string,details?:array<string,string>}
	 */
	public function storage_installation_projection(): array {
		return $this->general_settings_service()->storage_installation_projection(
			$this->secrets_storage_result,
			$this->admin_page_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' )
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
		$saved = ( $this->package_admin ?? throw new \Error( 'The package administration controller is unavailable.' ) )->add_success_notice( $this, $type );
		$this->add_bulk_package_notice( $type );

		// Read-only package selection; malformed navigation never diagnoses damaged settings.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only package navigation; mutations verify their own action nonce.
		if ( isset( $_GET['package'] ) && is_string( $_GET['package'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only package navigation; PackageModel validates the exact identifier below without mangling percent octets.
			$identifier = wp_unslash( $_GET['package'] );
			try {
				new PackageModel( array( 'package' => $identifier ) );
			} catch ( \InvalidArgumentException ) {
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
				} catch ( PackageStorageFailure | \InvalidArgumentException $failure ) {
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
						&& $this->provider_settings->has_repository_identity_conflict( $package );
					$repository_branch_check_outcome  = $this->requested_package_repository_branch_check( $package, $type, $has_repository_identity_conflict );
					$repository_branch_check_evidence = $this->provider_settings->package_repository_branch_evidence( $type, $package );
					$package_provider_settings        = CredentialAuthority::package_choices(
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
					$branch_save_notice               = null;
					if ( 'edit' === ( $saved['operation'] ?? null ) && ( $saved['identifier'] ?? null ) === $identifier ) {
						$branch_save_notice = $checks->branch_check_save_notice(
							$package_view,
							$package,
							$identifier,
							$type,
							$repository_branch_check_outcome,
							$package_provider_settings,
							$branch_check_context,
							$branch_check_evidence_projection,
							$repository_branch_check_evidence,
							$this->repository_branch_check_replayed,
							$this->repository_branch_check_replayed_at,
							$return_context
						);
						if ( null !== $branch_save_notice ) {
							$this->add_message( $branch_save_notice );
						}
					}
					$release_save_check_code    = $this->requested_package_release_save_check( $package, $type, $has_repository_identity_conflict );
					$release_save_check_warning = false;
					if ( 'edit' === ( $saved['operation'] ?? null ) && ( $saved['identifier'] ?? null ) === $identifier && is_string( $release_save_check_code ) ) {
						$release_message = $checks->release_save_check_notice( $package_view, $package, $identifier, $type, $release_save_check_code, $return_context );
						if ( null !== $release_message ) {
							$release_save_check_warning = true;
							$this->add_message( $release_message );
						}
					}
					$package_branch_readiness = $this->provider_settings->build_package_branch_readiness( $package );
					if ( is_array( $package_branch_readiness ) && PackageSource::BRANCH === $package->get_source() ) {
						$verified_push = $checks->package_verified_push_delivery( $package, $package_branch_readiness );
						if ( $verified_push['available'] ) {
							$package_branch_readiness['verified_push_available'] = true;
							$package_branch_readiness['verified_push_at']        = $verified_push['received_at'];
						}
					}
					$branch_replay_superseded        = null !== $branch_check_evidence_projection && $branch_check_evidence_projection['replay_superseded'];
					$repository_confirm_result       = PackageSource::RELEASE_ASSET === $package->get_source()
						? ( $this->release_save_check_confirm ?? $this->requested_package_release_identity_check( $package, $type, $has_repository_identity_conflict ) )
						: ( $branch_replay_superseded ? null : $this->repository_branch_check_confirm );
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
					$edit_return_args = array( 'return_type' => $type );
					foreach ( $return_context as $key => $value ) {
						$edit_return_args[ 'return_' . $key ] = $value;
					}
					$edit_repository_identity_conflict                = $has_repository_identity_conflict
						|| ( null === $package_branch_readiness
							&& current_user_can( 'manage_options' )
							&& $this->provider_settings->has_repository_identity_conflict( $package ) );
					$submitted_package                                = $this->requested_package_submission();
					$edit_data                                        = $package_view->edit(
						$package,
						$package_provider_settings,
						$package_branch_readiness,
						DashboardRequestNormalizer::requested_package_source_view(),
						DashboardRequestNormalizer::requested_advanced_settings_open() || null !== $branch_save_notice || $release_save_check_warning || null !== $this->release_save_check_confirm,
						attempts: $this->deployment_attempts,
						submitted_package: $submitted_package,
						repository_branch_check_outcome: $repository_branch_check_outcome,
						package_return_args: $edit_return_args,
						release_management: $this->release_management,
						repository_identity_conflict: $edit_repository_identity_conflict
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
					$edit_data['package_readopt']                          = DashboardRequestNormalizer::requested_package_readopt( $type, $submitted_package );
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
		} catch ( PackageStorageFailure | \InvalidArgumentException $failure ) {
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

	private function requested_package_release_save_check( Package $package, string $type, bool $has_identity_conflict = false ): ?string {
		$result                           = $this->package_edit_checks()->release_save_check( $package, $type, $has_identity_conflict );
		$this->release_save_check_confirm = $result['confirm'];

		return $result['code'];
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
		$return_args = array( 'return_type' => $type );
		foreach ( DashboardRequestNormalizer::package_list_query_arguments() as $key => $value ) {
			$return_args[ 'return_' . $key ] = $value;
		}
		$data = $package_view->index(
			$packages,
			$providers,
			DashboardRequestNormalizer::requested_package_list_state(),
			$this->deployment_admin,
			$this->package_edit_checks()->package_push_delivery_evidence( $packages, $providers ),
			fn ( Package $package ): ?array => $this->provider_settings->package_repository_branch_evidence( $type, $package ),
			$provider_restore_args,
			$return_args
		);
		if ( array() !== $provider_restore_args ) {
			$data['provider_restore_args'] = $provider_restore_args;
		}

		return $data;
	}

	/** @return array<string, string> */
	private function package_return_context( string $type ): array {
		return DashboardRequestNormalizer::package_return_context( $type );
	}

	private function render_package_create( PackagePagePresenter $package_view ): mixed {
		try {
			$this->db->require_ready();
		} catch ( DatabaseCompatibilityFailure | DatabaseLifecycleFailure ) {
			return $this->database_unavailable_create( $package_view, $package_view->get_type() );
		}
		$success = ( $this->package_admin ?? throw new \Error( 'The package administration controller is unavailable.' ) )->add_success_notice( $this, $package_view->get_type() );

		$connect_choices   = $this->package_install_context()->connect_choices( $package_view );
		$connection        = $this->requested_connection( $package_view->get_type(), $connect_choices['choices'] ?? array() );
		$provider          = $connection['connect_provider'] ?? DashboardRequestNormalizer::requested_provider();
		$return_credential = $this->requested_credential_saved();
		$return_repository = DashboardRequestNormalizer::requested_return_repository();
		$create_extras     = array( 'connect_choices' => $connect_choices ) + $connection;
		if ( '' !== $return_credential ) {
			$create_extras['return_credential_id'] = $return_credential;
		}
		if ( '' !== $return_repository && ! isset( $create_extras['connect_repository'] ) ) {
			$create_extras['return_repository'] = $return_repository;
		}
		return $this->render(
			'packages/create',
			array_merge(
				$create_extras,
				$package_view->create(
					CredentialAuthority::package_choices( $this->provider_settings->build_package_form( $provider ) ),
					DashboardRequestNormalizer::has_requested_provider() || isset( $connection['connect_provider'] ),
					$this->requested_open_picker(),
					DashboardRequestNormalizer::requested_package_source_view(),
					in_array( $success['operation'] ?? null, array( 'install', 'already-managed' ), true ) ? $success['identifier'] : null,
					DashboardRequestNormalizer::requested_advanced_settings_open() || isset( $connection['connect_subdirectory'] )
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
		return DashboardRequestNormalizer::requested_credential_form( $provider, $this->messages );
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
	private function add_message_with_context( $message, array $context ): void {
		$this->record_message( $message, null, $context );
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
				: DashboardRequestNormalizer::package_list_query_arguments(),
			function ( WP_Error|array $message, array $context ): void {
				$this->add_message_with_context( $message, $context );
			}
		);
		if ( is_string( $result ) && in_array( $action, array( 'edit-plugin', 'edit-theme' ), true ) ) {
			$source_view = DashboardRequestNormalizer::requested_package_source_view();
			if ( '' !== $source_view ) {
				return add_query_arg( 'source_view', $source_view, $result );
			}
		}
		return $result;
	}

	private function package_storage_failure_index( PackagePagePresenter $package_view, string $type, PackageStorageFailure|\InvalidArgumentException $failure ): mixed {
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

		return $this->render(
			'packages/create',
			$package_view->unavailable_create(
				CredentialAuthority::package_choices( $this->provider_settings->build_package_form( DashboardRequestNormalizer::requested_provider() ) ),
				DashboardRequestNormalizer::has_requested_provider()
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
		return ( $this->package_admin ?? throw new \Error( 'The package administration controller is unavailable.' ) )->bulk_redirect( $type, $result, DashboardRequestNormalizer::package_list_query_arguments() );
	}

	private function add_bulk_package_notice( string $type ): void {
		( $this->package_admin ?? throw new \Error( 'The package administration controller is unavailable.' ) )->add_bulk_notice(
			$this,
			$type,
			function ( array $message, array $context ): void {
				$this->add_message_with_context( $message, $context );
			}
		);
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
	 * @param list<array{identifier: string, eligible: bool, provider: string, repository: string}> $choices
	 * @return array{connect_identifier?: string, connect_repository?: string, connect_provider?: string, connect_subdirectory?: string}
	 */
	private function requested_connection( string $type = 'plugin', array $choices = array() ): array {
		$capability = 'theme' === $type ? 'install_themes' : 'install_plugins';
		if ( ! \RAN\Runtime\RuntimeSupport::from_multisite( is_multisite() )->allows_managed_operations()
			|| ! \RAN\Runtime\RuntimeSupport::current()->allows_managed_operations()
			|| ! current_user_can( 'manage_options' )
			|| ! current_user_can( $capability ) ) {
			return array();
		}

		return $this->package_install_context()->requested_connection( $type, $choices );
	}

	private function requested_credential_saved(): string {
		return DashboardRequestNormalizer::requested_credential_saved();
	}

	private function requested_open_picker(): bool {
		return DashboardRequestNormalizer::requested_open_picker();
	}

	public static function normalize_tab_key( mixed $requested_tab ): string {
		return DashboardRequestNormalizer::normalize_tab_key( $requested_tab );
	}

	/** @return array{view: string, task: string}|null */
	public static function requested_provider_route(): ?array {
		return DashboardRequestNormalizer::requested_provider_route();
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
			BoosterLogger::log_exception(
				'debug capture snapshot unavailable',
				$failure,
				array(
					'source' => 'admin',
					'step'   => 'debug_capture_snapshot',
				)
			);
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

		$admin_url           = $this->admin_page_url( 'admin.php' );
		$tabs                = array();
		$hidden_provider_key = $this->hidden_provider_tab_key();
		foreach ( $this->admin_tabs->all() as $tab ) {
			if ( null !== $hidden_provider_key && $hidden_provider_key === $tab->get_key() ) {
				continue;
			}
			$tab_key = $tab->get_key();
			$tabs[]  = array(
				'key'      => $tab_key,
				'label'    => $tab->get_label(),
				'url'      => 'portability' === $tab_key
					? $admin_url . '?page=ran-booster-transporter'
					: $admin_url . '?page=ran-booster&tab=' . rawurlencode( $tab_key ),
				'active'   => $selected_key === $tab_key,
				'provider' => $tab->is_provider(),
			);
		}
		if ( null !== $this->admin_add_ons ) {
			foreach ( $this->admin_add_ons->all() as $tab ) {
				if ( null !== $this->admin_tabs->find( $tab->key() ) ) {
					continue;
				}
				$tabs[] = array(
					'key'      => $tab->key(),
					'label'    => $tab->label(),
					'url'      => $admin_url . '?page=ran-booster&tab=' . rawurlencode( $tab->key() ),
					'active'   => $selected_key === $tab->key(),
					'provider' => false,
				);
			}
		}
		return $tabs;
	}

	/**
	 * @param string               $view
	 * @param array<string, mixed> $data
	 * @return mixed The included template result, or an overridden renderer result.
	 */
	protected function render( $view, $data = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'ran-booster' ) );
		}

		$development_environment_detected = DevelopmentEnvironmentDetector::is_likely();

		$data['development_environment_detected']    = $development_environment_detected;
		$data['onboarding_local_development_notice'] = $this->should_show_local_development_notice(
			$this->is_local_development_onboarding( $view, $data ),
			DevelopmentSafetyNoticeController::SURFACE_ONBOARDING
		);
		$data['install_local_development_notice']    = $this->should_show_local_development_notice(
			$this->is_local_development_install( $view ),
			DevelopmentSafetyNoticeController::SURFACE_INSTALL
		);
		if ( isset( $data['package_view'] ) && $data['package_view'] instanceof PackagePagePresenter ) {
			$type                        = $data['package_view']->get_type();
			$data['package_return_list'] = 'packages/index' === $view ? DashboardRequestNormalizer::package_list_query_arguments() : $this->package_return_context( $type );
			$data['package_return_args'] = array( 'return_type' => $type );
			foreach ( $data['package_return_list'] as $key => $value ) {
				$data['package_return_args'][ 'return_' . $key ] = $value;
			}
		}
		$data['messages']                            = $this->messages;
		$data['name']                                = $this->booster->get_name();
		$data['core_self_update_development_notice'] = $this->core_self_update_development_notice;
		$data['updater_lock_owner']                  = $this->updater_lock_owner;
		if ( null !== $this->plugin_headers ) {
			$data['plugin_headers'] = $this->plugin_headers;
		}
		if ( ! isset( $data['tabs'] ) ) {
			$data['tabs'] = $this->tab_navigation( '' );
		}

		// Internal controllers provide a fixed set of view locals; no request keys reach extract().
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Internal controllers supply the fixed view-local keys after the manage_options capability check; request keys are not extracted.
		extract( $data );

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

	private function admin_page_url( string $path ): string {
		return is_multisite() ? network_admin_url( $path ) : admin_url( $path );
	}

	private function general_settings_service(): GeneralSettingsAdminService {
		return new GeneralSettingsAdminService(
			$this->plugins instanceof PluginRepository ? $this->plugins : null,
			$this->themes instanceof ThemeRepository ? $this->themes : null,
			$this->general_preferences,
			$this->github_visibility,
			$this->core_updates,
			$this->secrets_storage
		);
	}

	private function package_install_context(): PackageInstallContextService {
		return new PackageInstallContextService(
			$this->plugins instanceof PluginRepository ? $this->plugins : null,
			$this->themes instanceof ThemeRepository ? $this->themes : null,
			isset( $this->providers ) ? $this->providers : null
		);
	}

	private function package_edit_checks(): PackageEditCheckCoordinator {
		return new PackageEditCheckCoordinator(
			$this->provider_settings,
			$this->plugins instanceof PluginRepository ? $this->plugins : null,
			$this->themes instanceof ThemeRepository ? $this->themes : null,
			$this->deployment_attempts,
			isset( $this->removals ) ? $this->removals : null,
			isset( $this->admin_tabs ) ? $this->tab_links() : null
		);
	}
}
