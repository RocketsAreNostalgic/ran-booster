<?php
/**
 * Core WordPress admin screen rendering, routing, and request-scoped notice coordination.
 *
 * @package RAN\Booster
 */

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\Admin\CredentialAuthority;
use LogicException;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminRoutes;
use RAN\Admin\AdminTab;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\ProviderTabLinks;
use RAN\Admin\BulkPackageResult;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Admin\DevelopmentEnvironmentDetector;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\PackageConnectionEligibility;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderCode;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\TroubleshootingService;
use Throwable;
use WP_Error;

/**
 * Renders Core WordPress admin screens and coordinates request-scoped admin feedback state.
 *
 * @phpstan-import-type BranchCheckOutcome from RepositoryBranchCheckEvidenceStore
 * @phpstan-import-type PackageProviderSettings from ProviderSettingsPresenter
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

	/**
	 * @var Database
	 */
	private $db;

	/**
	 * @var PluginRepository
	 */
	private $plugins;

	/**
	 * @var ThemeRepository
	 */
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
	private ?\RAN\Activity\ActivityStore $overview_activity = null;
	private PackagePagePresenter $plugin_pages;
	private PackagePagePresenter $theme_pages;
	private ?TemporaryDebugCapture $debug_capture                      = null;
	private ?\RAN\Settings\GeneralPreferenceStore $general_preferences = null;
	private ?\RAN\Admin\GitHubVisibility $github_visibility            = null;
	private ?\RAN\Troubleshooting\CoreSelfUpdateStatus $core_updates   = null;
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
	 * @param Database $db
	 * @param PluginRepository $plugins
	 * @param Booster $booster
	 * @param ThemeRepository               $themes           Theme packages.
	 * @param ProviderSettingsPresenter $provider_settings Provider settings presenter.
	 * @param TroubleshootingService    $troubleshooting Bounded same-request diagnostics.
	 * @param AdminTabRegistry|null      $admin_tabs        Allowlisted admin navigation.
	 * @param ProviderDocumentationPresenter|null $provider_documentation Display-safe provider documentation.
	 * @param PackageOperationService|null      $package_operations Explicit package-operation boundary.
	 * @param DeploymentAttemptRepository|null $deployment_attempts    Bounded operator history reads.
	 * @param TemporaryDebugCapture|null        $debug_capture          Bounded Booster-only event capture.
	 * @param AdminAddOnRegistry|null            $admin_add_ons           Registered public add-on tabs.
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
		private ?\RAN\PackageRemoval\PackageRemovalService $removals = null,
		?\RAN\Activity\ActivityStore $activity = null,
		?\RAN\Settings\GeneralPreferenceStore $general_preferences = null,
		?\RAN\Admin\GitHubVisibility $github_visibility = null,
		?\RAN\Troubleshooting\CoreSelfUpdateStatus $core_updates = null,
		private ?\RAN\Admin\CredentialExpiryNotice $credential_expiry_notice = null,
		private ?\RAN\RepositoryProvider\ProviderRegistry $providers = null,
		private ?\RAN\Admin\WebhookManagement\WebhookReadiness $webhook_readiness = null,
		private ?\RAN\Admin\ReleaseManagement\ReleaseManagementControls $release_management = null,
		?\RAN\Admin\RepositoryPickerController $repository_picker = null,
		?DeploymentAdminPresenter $deployment_admin = null,
		?PackageAdminController $package_admin = null,
		private ?\RAN\Admin\PortabilityController $portability = null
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

		$this->admin_tabs = $admin_tabs;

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

		$this->debug_capture = $debug_capture;

		$this->secrets_storage = $secrets_storage;

		$this->admin_add_ons = $admin_add_ons;

		$this->webhook_management = $webhook_management;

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
	 * Run WordPress's own update check for the install form's package type, as `load-plugins.php` and
	 * `load-themes.php` do, only when an installed, unmanaged package with no `Update URI` is missing
	 * from the record, so Connect can judge it (#1424). WordPress itself skips a subsite outside the
	 * network admin, whose package list would overwrite the network-wide record.
	 */
	public function refresh_install_update_record( string $type ): void {
		$check = 'plugin' === $type ? 'wp_update_plugins' : 'wp_update_themes';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request-method gate; the check changes no Booster state.
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || wp_doing_ajax()
			|| ! current_user_can( 'manage_options' )
			|| ( is_multisite() && ! is_main_site() && ! is_network_admin() ) ) {
			return;
		}
		if ( ! function_exists( $check ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-includes/update.php' ) ) {
			include_once ABSPATH . 'wp-includes/update.php';
		}
		if ( ! function_exists( $check ) ) {
			return;
		}
		$record  = get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' );
		$checked = is_object( $record ) && is_array( $record->checked ?? null ) ? $record->checked : array();
		try {
			$managed = 'plugin' === $type ? $this->plugins->all_booster_plugins() : $this->themes->all_booster_themes();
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
			foreach ( function_exists( 'get_plugins' ) ? get_plugins() : array() as $file => $headers ) {
				$installed[ (string) $file ] = array(
					'name'       => is_string( $headers['Name'] ?? null ) && '' !== $headers['Name'] ? $headers['Name'] : (string) $file,
					'version'    => is_string( $headers['Version'] ?? null ) ? $headers['Version'] : null,
					'update_uri' => is_string( $headers['UpdateURI'] ?? null ) ? $headers['UpdateURI'] : '',
					'uri'        => is_string( $headers['PluginURI'] ?? null ) ? $headers['PluginURI'] : '',
				);
			}
			return $installed;
		}
		foreach ( function_exists( 'wp_get_themes' ) ? wp_get_themes() : array() as $stylesheet => $theme ) {
			$name       = $theme->get( 'Name' );
			$version    = $theme->get( 'Version' );
			$update_uri = $theme->get( 'UpdateURI' );
			$uri        = $theme->get( 'ThemeURI' );

			$installed[ (string) $stylesheet ] = array(
				'name'       => is_string( $name ) && '' !== $name ? $name : (string) $stylesheet,
				'version'    => is_string( $version ) ? $version : null,
				'update_uri' => is_string( $update_uri ) ? $update_uri : '',
				'uri'        => is_string( $uri ) ? $uri : '',
			);
		}

		return $installed;
	}

	/**
	 * The install form's "Connect an installed plugin/theme" choices (#1424) and the managed
	 * repositories its lookup recognises (#1473), or null where Connect is unavailable. Eligibility is
	 * PackageConnectionEligibility's, as on the Plugins and Themes screens; a reason is named only
	 * where Booster already knows it.
	 *
	 * @return array{choices: list<array{identifier: string, name: string, eligible: bool, reason: string, provider: string, repository: string, suggest_provider: string, suggest_repository: string, working_copy: string}>, managed: list<array{provider: string, repository_id: string, repository: string, subdirectory: string, name: string, url: string}>}|null
	 */
	private function connect_choices( PackagePagePresenter $package_view ): ?array {
		$type = $package_view->get_type();
		if ( ! \RAN\Runtime\RuntimeSupport::current()->allows_managed_operations()
			|| ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'theme' === $type ? 'install_themes' : 'install_plugins' ) ) {
			return null;
		}
		try {
			$managed   = ( 'plugin' === $type ? $this->plugins->all_booster_plugins() : $this->themes->all_booster_themes() ) ?? array();
			$providers = null === $this->providers ? array() : array_values( $this->providers->metadata() );
		} catch ( Throwable ) {
			return null;
		}
		$eligibility = new PackageConnectionEligibility( $providers, function_exists( 'get_site_transient' ) ? get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) : false );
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
			$connection = '' === $reason && PackageConnectionEligibility::is_supported_identifier( $type, $identifier )
				? $eligibility->connection( $identifier, $headers['update_uri'], $headers['version'] )
				: null;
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
			// Read-only navigation state; no action is performed from this query value.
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
		$admin_url       = is_multisite()
			? network_admin_url( 'admin.php' )
			: admin_url( 'admin.php' );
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
				$this->paused_counts()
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
			$provider                               = $selected_tab->get_provider();
			$data                                   = array_merge(
				$data,
				$this->provider_settings->build( null === $provider ? null : $provider->value )
			);
			$data['credential_validation_feedback'] = $this->credential_validation_feedback;
			$data['provider_view']                  = $provider_view;
			$data['provider_task']                  = $provider_task;
			$data['provider_list_state']            = $this->requested_provider_list_state();
			$data['replace_credential']             = $this->requested_provider_repository_id( 'replace_credential' );
			$data['credential_form_request']        = $this->requested_credential_form( $data['provider'] );

			$data['requested_repository_id']            = $this->requested_provider_repository_id();
			$data['verified_repository_pushes']         = null === $provider || 'overview' !== $provider_view
				? null
				: $this->verified_repository_pushes(
					$provider,
					$this->repository_ids_from_inventory( $data['provider_repositories'] ?? null )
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
	 * Render the one Core-owned region affected by a public repository lookup
	 * preference mutation. The Dispatcher may return this fragment only after it
	 * has performed the action's ordinary capability and nonce checks.
	 */

	public function render_public_lookup_profile_region( string $provider_code, ?string $error = null ): string {

		$settings                                = $this->provider_settings->build( $provider_code );
		$settings['public_lookup_profile_error'] = $error;

		ob_start();
		// Internal controllers provide the fixed presentation payload. No request
		// input reaches extract().
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed keys from the internal provider-settings builder bind this Core-owned included view; request keys are not extracted.
		extract( $settings );
		require __DIR__ . '/../views/provider-public-lookup-profile.php';

		return (string) ob_get_clean();
	}

	/**
	 * Render the one Core-owned logging region affected by an explicit capture
	 * start or stop. The Dispatcher calls this only after capability and nonce
	 * checks; an error remains in this persistent local region.
	 */
	public function render_debug_capture_region( ?string $error = null ): string {

		$debug_capture = $this->debug_capture_payload();

		$debug_capture_error = $error;

		ob_start();
		require __DIR__ . '/../views/debug-capture.php';

		return (string) ob_get_clean();
	}

	public function set_secrets_storage_provisioning_result( SecretsStorageProvisioningResult $result ): void {
		$this->secrets_storage_result = $result;
		$this->storage_payload        = null;
	}

	private function log_secrets_storage_diagnostic( SecretsStorageProvisioningResult $result ): void {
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

	/**
	 * @return mixed The included template result, or an overridden renderer result.
	 */
	public function get_plugins() {
		return $this->render_package_page( $this->plugin_pages );
	}

	/**
	 * @return mixed The package renderer result.
	 */
	public function get_plugins_create() {
		return $this->render_package_create( $this->plugin_pages );
	}

	/**
	 * @return mixed The included template result, or an overridden renderer result.
	 */
	public function get_themes() {
		return $this->render_package_page( $this->theme_pages );
	}

	/**
	 * @return mixed The package renderer result.
	 */
	public function get_themes_create() {
		return $this->render_package_create( $this->theme_pages );
	}

	/** Render the fixed Settings destination without selecting a horizontal item.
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
			$private = current_user_can( 'activate_plugins' );
			try {
				$recovery = $private && null !== $this->secrets_storage ? $this->secrets_storage->recovery_state( $result ) : null;
			} catch ( Throwable $failure ) {
				$this->log_admin_exception( 'Secrets storage recovery state unavailable.', $failure, 'secrets_storage', 'recovery_state' );
				$recovery = null;
			}
			$storage = ( new SecretsStorageSetupPresenter() )->build(
				$result,
				$this->admin_page_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' ),
				defined( 'ABSPATH' ) ? ABSPATH : '',
				$private,
				$recovery
			);
		}
		$this->storage_payload = $storage;
		return $this->render(
			'settings',
			array_merge(
				$this->general_settings_data(),
				array(
					'general_saved'                        => $this->has_canonical_query_flag( 'general_saved', '1' ),
					'secrets_storage'                      => $storage,
					'credential_storage_documentation_url' => $this->admin_page_url( 'admin.php?page=ran-booster&tab=documentation#ran-booster-credential-storage' ),
				)
			)
		);
	}

	/** Match only the exact canonical query key so PHP key mangling cannot diverge from client URL cleanup. */
	private function has_canonical_query_flag( string $name, string $expected ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Fixed display-only feedback flag conveys no private data and performs no mutation.
		$value = $_GET[ $name ] ?? null;
		if ( $expected !== $value ) {
			return false;
		}
		$query_string = $_SERVER['QUERY_STRING'] ?? null;
		if ( ! is_string( $query_string ) || '' === $query_string ) {
			$request_uri = $_SERVER['REQUEST_URI'] ?? null;
			if ( is_string( $request_uri ) ) {
				$fragment = strpos( $request_uri, '#' );
				if ( false !== $fragment ) {
					$request_uri = substr( $request_uri, 0, $fragment );
				}
				$query_start  = strpos( $request_uri, '?' );
				$query_string = false === $query_start ? '' : substr( $request_uri, $query_start + 1 );
			} else {
				$query_string = '';
			}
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
		try {
			$file   = dirname( __DIR__ ) . '/ran-booster.php';
			$policy = \RAN\WordPress\CoreSelfUpdatePolicy::detect( $file, $this->plugin_version(), true );
		} catch ( Throwable $failure ) {
			$this->log_admin_exception( 'Core self-update policy detection failed.', $failure, 'general_settings', 'self_update_policy' );
			// Keep the existing notice when fresh policy state is unavailable.
			return $html;
		}
		$notice = new CoreSelfUpdateDevelopmentNotice( $policy, AdminRoutes::submenu_hook( 'ran-booster-settings' ) );
		ob_start();
		$notice->render_shell_inline();
		$notice_html = (string) ob_get_clean();
		$html       .= '<div id="ran-booster-core-development-notice-slot" hx-swap-oob="true">' . $notice_html . '</div>';
		return $html;
	}

	/** Record a save-level refusal for a scoped General Settings HTMX response without mutating stored preferences. */
	public function record_general_settings_failure( string $scope, string $message ): void {
		$this->general_failed_scope     = $scope;
		$this->general_save_level_error = true;
		$this->general_feedback         = $message;
	}

	/** @return array<string,mixed> */
	private function general_settings_data(): array {
		$preferences = $this->general_preferences ?? new \RAN\Settings\GeneralPreferenceStore();
		try {
			$snapshot   = $preferences->view_snapshot();
			$projection = $snapshot['fields'];
			$token      = $snapshot['token'];
			$tokens     = $snapshot['tokens'];
			if ( $snapshot['malformed'] ) {
				$this->general_feedback = __( 'The saved Settings document is malformed. Runtime safety defaults remain in effect; no values were repaired.', 'ran-booster' );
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
		$status['installed_version'] = $this->plugin_version();
		$url                         = null;
		if ( 'enabled' === ( $status['effective_mode'] ?? null ) && 'active' === ( $status['updater_state'] ?? null )
			&& is_string( $status['offered_version'] ?? null ) && current_user_can( 'update_plugins' ) ) {
			$url = wp_nonce_url( $this->admin_page_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( plugin_basename( dirname( __DIR__ ) . '/ran-booster.php' ) ) ), 'upgrade-plugin_' . plugin_basename( dirname( __DIR__ ) . '/ran-booster.php' ) );
		}
		return array(
			'general_settings'         => $projection,
			'general_token'            => $token,
			'general_tokens'           => $tokens,
			'general_feedback'         => $this->general_feedback,
			'general_errors'           => $this->general_errors,
			'general_attempted'        => $this->general_attempted,
			'general_failed_scope'     => $this->general_failed_scope,
			'general_save_level_error' => $this->general_save_level_error,
			'github_visibility'        => $visibility,
			'core_update_status'       => $status,
			'check_available'          => null !== $this->core_updates && $this->core_updates->can_check() && current_user_can( 'update_plugins' ),
			'native_update_url'        => $url,
			'development_site'         => \RAN\Deployment\PackageSourceGate::is_development_site(),
			'site_address'             => \RAN\Settings\GeneralPreferenceStore::site_address(),
			'paused_counts'            => $this->paused_counts(),
		);
	}

	/** @return array<string,array{plugin:int,theme:int}> Managed packages each source setting pauses here. */
	private function paused_counts(): array {
		$empty  = array( 'branch_sources' => array_fill_keys( array( 'plugin', 'theme' ), 0 ) );
		$counts = $empty;
		if ( \RAN\Deployment\PackageSourceGate::allows( 'branch_sources' ) ) {
			return $empty; // Nothing can be paused, so no package read.
		}
		try {
			$managed = array(
				'plugin' => $this->plugins->all_booster_plugins(),
				'theme'  => $this->themes->all_booster_themes(),
			);
			foreach ( $managed as $type => $packages ) {
				foreach ( $packages as $package ) {
					if ( \RAN\Deployment\PackageSourceGate::pauses_package( $package ) ) {
						++$counts['branch_sources'][ $type ];
					}
				}
			}
		} catch ( PackageStorageFailure | \InvalidArgumentException $failure ) {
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

	/** @param array<string,mixed> $request */
	public function post_save_general_settings( array $request ): bool {
		$preferences                    = $this->general_preferences ?? new \RAN\Settings\GeneralPreferenceStore();
		$values                         = $request['preferences'] ?? null;
		$token                          = $request['token'] ?? null;
		$scope                          = $request['scope'] ?? 'all';
		$this->general_failed_scope     = is_string( $scope ) ? $scope : 'all';
		$this->general_save_level_error = false;
		if ( ! is_array( $values ) || ! is_string( $token ) || ! is_string( $scope ) || ! in_array( $scope, array( 'all', 'hide_github', 'self_update_discovery', 'numeric', 'branch_sources', 'deployment_failure_emails' ), true ) || null === $this->github_visibility ) {
			$this->general_save_level_error = true;
			$this->general_feedback         = __( 'Settings could not be saved. Reload the page and try again.', 'ran-booster' );
			$this->log_general_save( 'save_settings', 'invalid_request' );
			return false;
		}
		$fields = $preferences->projection();
		foreach ( $fields as $key => $field ) {
			$request_key = 'max_download_bytes' === $key ? 'max_download_mib' : $key;
			if ( ! $field['locked'] && is_string( $values[ $request_key ] ?? null ) ) {
				$this->general_attempted[ $key ] = substr( $values[ $request_key ], 0, 32 );
				if ( null === $preferences->parse_submission( array( $request_key => $values[ $request_key ] ), array( $key ) ) ) {
					$this->general_errors[ $key ] = __( 'Enter a valid value within the displayed limits.', 'ran-booster' );
				}
			}
		}
		$result    = $preferences->save( $token, $values, $this->github_visibility->with_management_admission_lock( ... ), $this->github_visibility->github_hide_eligible( ... ), $scope );
		$saved     = in_array( $result, array( 'saved', 'unchanged' ), true );
		$sources   = 'branch_sources' === $scope;
		$discovery = $saved && in_array( $scope, array( 'all', 'self_update_discovery' ), true )
			? \RAN\WordPress\CoreSelfUpdatePolicy::detect( dirname( __DIR__ ) . '/ran-booster.php', $this->plugin_version(), true )->allows_native_discovery()
			: null;
		$paused    = $sources && ! \RAN\Deployment\PackageSourceGate::allows( $scope );
		$state     = $sources ? ( $paused ? 'paused' : 'allowed' ) : ( null === $discovery ? null : ( $discovery ? 'discovery_allowed' : 'discovery_disabled' ) );
		if ( $saved ) {
			// The live descriptor admission fence remains authoritative even if local offer removal fails.
			if ( false === $discovery ) {
				try {
					delete_site_transient( 'update_plugins' );
				} catch ( Throwable $exception ) {
					$this->general_save_level_error = true;
					$this->general_feedback         = __( 'Settings saved; cached update offers could not be cleared. Discovery remains disabled.', 'ran-booster' );
					$this->log_general_save( 'save_' . $scope, $result, $state, $exception );
					return false;
				}
			}
			if ( $paused ) {
				// Paused downloads stay blocked regardless; this only removes offers made before the pause.
				try {
					delete_site_transient( 'update_plugins' );
					delete_site_transient( 'update_themes' );
				} catch ( Throwable $exception ) {
					$this->general_save_level_error = true;
					$this->general_feedback         = __( 'Settings saved; cached update offers could not be cleared. Updates remain paused.', 'ran-booster' );
					$this->log_general_save( 'save_' . $scope, $result, $state, $exception );
					return false;
				}
			}
			$this->general_attempted        = array();
			$this->general_failed_scope     = null;
			$this->general_save_level_error = false;
			$this->log_general_save( 'save_' . $scope, $result, $state );
			return true;
		}
		$this->general_save_level_error = 'invalid' !== $result || array() === $this->general_errors;
		$this->log_general_save( 'save_' . $scope, $result, $state );
		$this->general_feedback = 'stale' === $result
			? __( 'Settings changed or GitHub eligibility changed. Review the current values and save again.', 'ran-booster' )
			: __( 'Settings were not saved. Check the fields or reload the page and try again.', 'ran-booster' );
		return false;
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

	public function post_check_core_updates(): void {
		$result                 = $this->core_updates?->check() ?? array(
			'outcome' => 'failed',
			'code'    => 'unavailable',
		);
		$this->general_feedback = 'success' === $result['outcome']
			? __( 'The Core updates check completed.', 'ran-booster' )
			: __( 'The Core updates check did not complete successfully. Review the check status below.', 'ran-booster' );
	}

	private function storage_status( bool $log_diagnostics = true ): ?SecretsStorageProvisioningResult {
		if ( null === $this->secrets_storage_result && null !== $this->secrets_storage ) {
			try {
				$this->secrets_storage_result = $this->secrets_storage->status();
				if ( $log_diagnostics ) {
					$this->log_secrets_storage_diagnostic( $this->secrets_storage_result );
				}
			} catch ( Throwable $failure ) {
				$this->log_admin_exception( 'Secrets storage status unavailable.', $failure, 'secrets_storage', 'storage_status', 'storage_status_unavailable' );
				$this->secrets_storage_result = SecretsStorageProvisioningResult::unsupported(
					'storage_status_unavailable',
					__( 'Storage status is unavailable. No setup or recovery action has been performed.', 'ran-booster' )
				);
			}
		}
		return $this->secrets_storage_result;
	}

	/** @return array{status:string,reason_code:string,message:string,url:string,file_mods_disabled:bool}|null */
	public function storage_summary(): ?array {
		$result = $this->storage_status();
		return null === $result ? null : array(
			'status'             => $result->status(),
			'reason_code'        => $result->code(),
			'message'            => $result->message(),
			'url'                => $this->admin_page_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' ),
			'file_mods_disabled' => PackageMutationGuard::file_mods_disabled(),
		);
	}

	/** Read-only configuration projection; never starts authentication or recovery.
	 *
	 * @return array{state:string,message:string,url?:string,details?:array<string,string>}
	 */
	public function storage_installation_projection(): array {
		$result     = $this->secrets_storage_result;
		$projection = array(
			'state'   => 'unknown',
			'message' => __( 'Storage health has not been checked in this request.', 'ran-booster' ),
		);
		if ( null !== $result ) {
			$projection['state'] = match ( $result->status() ) {
				'path_configured' => 'configured', 'storage_healthy' => 'healthy',
				'setup_available', 'storage_needs_attention', 'manual_required' => 'actionable',
				'unsupported' => 'unavailable',
				default => 'unknown',
			};
			$projection['message'] = $result->message();
			if ( 'actionable' === $projection['state'] ) {
				$projection['url'] = $this->admin_page_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' );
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

	/**
	 * @return mixed The included template result, or an overridden renderer result.
	 */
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
				new \RAN\Storage\PackageModel( array( 'package' => $identifier ) );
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
					$branch_check_context             = $this->package_branch_check_credential_context( $package, $package_provider_settings );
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
					// A save that returns with a failed check says so beside the saved notice, linking to the card that shows it.
					$save_check_sentences = null;
					if ( 'edit' === ( $saved['operation'] ?? null ) && ( $saved['identifier'] ?? null ) === $identifier ) {
						$save_check_superseded = null !== $branch_check_evidence_projection
							? $branch_check_evidence_projection['replay_superseded']
							: ( $this->repository_branch_check_replayed
								&& RepositoryBranchCheckEvidenceStore::is_replayed_check_superseded(
									$repository_branch_check_outcome,
									$this->repository_branch_check_replayed_at,
									$repository_branch_check_evidence,
									$branch_check_context['provider_unavailable']
								) );
						if ( ! $save_check_superseded ) {
							$save_check_sentences = PackageAdminController::repository_branch_check_sentences(
								$repository_branch_check_outcome,
								$branch_check_context['branch_check_label'],
								$branch_check_context['branch_check_uses_credential']
							);
						}
					}
					if ( null !== $save_check_sentences ) {
						// The link reuses this check's verified value and nonce, so the card reopens on its cached result without the saved notice.
						$return_args = array( 'return_type' => $type );
						foreach ( $this->package_return_context( $type ) as $key => $value ) {
							$return_args[ 'return_' . $key ] = $value;
						}
						$card_url          = add_query_arg(
							array_map(
								'rawurlencode',
								array(
									'page'        => $package_view->get_page_slug(),
									'package'     => $identifier,
									'source_view' => 'branch',
									'ran_booster_open_advanced' => '1',
									'ran_booster_repository_branch_check' => sanitize_key( wp_unslash( $_GET['ran_booster_repository_branch_check'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified with its nonce by the check above.
									'_ran_booster_repository_branch_nonce' => sanitize_key( wp_unslash( $_GET['_ran_booster_repository_branch_nonce'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by the check above.
								) + $return_args
							),
							$package_view->get_admin_url()
						);
						$save_check_lead   = array_shift( $save_check_sentences );
						$save_check_tail   = implode( ' ', $save_check_sentences );
						$save_check_html   = '<a href="' . esc_url( $card_url . '#ran-booster-branch-readiness' ) . '">' . esc_html( $save_check_lead ) . '</a>';
						$save_check_follow = $this->branch_check_tail_html(
							$repository_branch_check_outcome,
							$save_check_tail,
							$package,
							$package_provider_settings
						);
						if ( '' !== $save_check_follow ) {
							$save_check_html .= ' ' . $save_check_follow;
						}
						$this->add_message(
							array(
								'type'     => 'warning',
								'code'     => 'ran_booster_package_branch_check',
								'feedback' => 'package_branch_check',
								'message'  => $save_check_html,
							)
						);
					}
					$release_save_check_code    = $this->requested_package_release_save_check( $package, $type, $has_repository_identity_conflict );
					$release_save_check_warning = false;
					if ( 'edit' === ( $saved['operation'] ?? null ) && ( $saved['identifier'] ?? null ) === $identifier && is_string( $release_save_check_code ) ) {
						$release_check_notice = \RAN\Admin\Feedback\FeedbackFlash::check_result( $release_save_check_code );
						$release_notice_type  = null;
						$release_notice_lead  = '';
						$release_notice_tail  = '';
						if ( is_array( $release_check_notice )
							&& ( in_array( $release_check_notice[0], array( 'warning', 'error' ), true )
								|| in_array( $release_save_check_code, array( 'refresh_skipped_disabled', 'refresh_skipped_forced_off' ), true ) ) ) {
							$release_notice_type = $release_check_notice[0];
							$release_notice_lead = $release_check_notice[1];
							$release_notice_tail = $release_check_notice[2];
						} elseif ( null === $release_check_notice && ! in_array( $release_save_check_code, array( 'release_current', 'release_update_available' ), true ) ) {
							$release_notice_type = 'warning';
							$release_notice_lead = __( 'Published release status needs attention.', 'ran-booster' );
						}
						if ( null !== $release_notice_type ) {
							$release_save_check_warning = true;
							$return_args                = array( 'return_type' => $type );
							foreach ( $this->package_return_context( $type ) as $key => $value ) {
								$return_args[ 'return_' . $key ] = $value;
							}
							$card_url          = add_query_arg(
								array_map(
									'rawurlencode',
									array(
										'page'        => $package_view->get_page_slug(),
										'package'     => $identifier,
										'source_view' => 'release_asset',
										'ran_booster_open_advanced' => '1',
									) + $return_args
								),
								$package_view->get_admin_url()
							);
							$release_lead_link = '<a href="' . esc_url( $card_url . '#ran-booster-advanced-source-settings' ) . '">' . esc_html( $release_notice_lead ) . '</a>';
							$release_tail_html = '' !== $release_notice_tail
								? \RAN\Admin\Feedback\FeedbackFlash::check_result_detail_html(
									$release_save_check_code,
									(string) ( $package->get_provider_code() ?? '' ),
									$type,
									$identifier
								)
								: '';
							$release_message   = array(
								'type'     => $release_notice_type,
								'code'     => 'ran_booster_package_release_check',
								'feedback' => 'package_release_check',
								'message'  => '' === $release_tail_html ? $release_lead_link : $release_tail_html,
							);
							if ( '' !== $release_tail_html ) {
								$release_message['title'] = $release_lead_link;
							}
							$this->add_message( $release_message );
						}
					}
					$package_branch_readiness = $this->provider_settings->build_package_branch_readiness( $package );
					if ( is_array( $package_branch_readiness ) && PackageSource::BRANCH === $package->get_source() ) {
						$verified_push = $this->package_verified_push_delivery( $package, $package_branch_readiness );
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
					foreach ( $this->package_return_context( $type ) as $key => $value ) {
						$edit_return_args[ 'return_' . $key ] = $value;
					}
					$edit_repository_identity_conflict                = $has_repository_identity_conflict
						|| ( null === $package_branch_readiness
							&& current_user_can( 'manage_options' )
							&& $this->provider_settings->has_repository_identity_conflict( $package ) );
					$edit_data                                        = $package_view->edit(
						$package,
						$package_provider_settings,
						$package_branch_readiness,
						$this->requested_package_source_view(),
						$this->requested_advanced_settings_open() || null !== $save_check_sentences || $release_save_check_warning || null !== $this->release_save_check_confirm,
						submitted_package: $this->requested_package_submission(),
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
					$edit_data['package_readopt']                          = $this->requested_package_readopt( $type );
					return $this->render(
						'packages/edit',
						$edit_data
					);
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
		$name         = $identifier;
		$state        = 'unknown';
		$confirmation = null;
		$reason       = __( 'Open the package from Managed Plugins or Managed Themes. If its saved settings cannot be opened, Booster will explain the problem for that package.', 'ran-booster' );
		$blocker      = null;
		if ( '' !== $identifier ) {
			$state = 'blocked';
			try {
				new \RAN\Storage\PackageModel( array( 'package' => $identifier ) );
				$package = null;
				if ( null === $failure && ! $unregistered ) {
					try {
						$package = 'plugin' === $type ? $this->plugins->booster_plugin_from_file( $identifier ) : $this->themes->booster_theme_from_stylesheet( $identifier );
						if ( ! $package instanceof Package ) {
							throw new LogicException( 'The management record is unavailable.' );
						}
					} catch ( PluginNotFound | ThemeNotFound $missing ) {
						if ( ( 'plugin' === $type ? $this->plugins : $this->themes )->has_management_record( $identifier ) ) {
							$unregistered = true;
						} else {
							throw $missing;
						}
					} catch ( PackageStorageFailure | \InvalidArgumentException $read_failure ) {
						$failure = $read_failure;
					}
				}
				if ( $unregistered && null === $failure ) {
					$slug     = \RAN\UpdaterSupport\V1\PackageDirectory::installed_slug( $type, $identifier );
					$name     = '' !== $slug ? $slug : $identifier;
					$reason   = 'plugin' === $type
						? __( 'WordPress can’t load this managed plugin because its files are missing or damaged. Booster still holds its management record, which blocks reinstalling it.', 'ran-booster' )
						: __( 'WordPress can’t load this managed theme because its files are missing or damaged. Booster still holds its management record, which blocks reinstalling it.', 'ran-booster' );
					$removals = $this->removals ?? throw new LogicException( 'Recovery is unavailable.' );
					try {
						$confirmation = $removals->unregistered_recovery_confirmation( $type, $identifier );
						$state        = 'unregistered';
					} catch ( Throwable $unsafe ) {
						if ( 'Unresolved deployment work prevents recovery.' === $unsafe->getMessage() ) {
							$blocker = __( 'Queued, running or unresolved deployment work prevents disconnection. Review the package’s deployment activity before trying again.', 'ran-booster' );
						} else {
							$blocker = __( 'Booster cannot verify the exact management record or operation state needed for safe disconnection. Resolve this uncertainty before trying again.', 'ran-booster' );
						}
					}
				} elseif ( null === $failure && $package instanceof Package ) {
					$state  = 'healthy';
					$name   = (string) $package->name;
					$reason = __( 'Booster can open this package’s saved management settings. Use its settings page to review its status or stop managing it.', 'ran-booster' );
				} elseif ( null !== $failure ) {
					$reason   = $this->package_settings_failure_reason( $failure );
					$removals = $this->removals ?? throw new LogicException( 'Recovery is unavailable.' );
					$targets  = $removals->recovery_targets( $type );
					if ( ! isset( $targets[ $identifier ] ) ) {
						throw new LogicException( 'The installed package is unavailable.' );
					}
					$name = $targets[ $identifier ];
					if ( $failure instanceof \InvalidArgumentException ) {
						try {
							$confirmation = $removals->recovery_confirmation( $type, $identifier );
							$state        = 'damaged';
						} catch ( Throwable $unsafe ) {
							$blocker = 'Unresolved deployment work prevents recovery.' === $unsafe->getMessage()
								? __( 'Queued, running or unresolved deployment work prevents disconnection. Review the package’s deployment activity before trying again.', 'ran-booster' )
								: __( 'Booster cannot verify the exact management record, installed files or operation state needed for safe disconnection. Resolve this uncertainty before trying again.', 'ran-booster' );
						}
					}
				}
			} catch ( Throwable $unsafe ) {
				$blocker = __( 'Booster cannot verify this installed package and its management record. No management changes have been made.', 'ran-booster' );
				if ( null === $failure ) {
					$reason = $blocker;
				}
			}
		}
		return $this->render(
			'packages/recovery',
			array(
				'package_view'          => $package_view,
				'recovery_identifier'   => $identifier,
				'recovery_name'         => $name,
				'recovery_state'        => $state,
				'recovery_reason'       => $reason,
				'recovery_blocker'      => $blocker,
				'recovery_confirmation' => $confirmation,
			)
		);
	}

	private function package_settings_failure_reason( Throwable $failure ): string {
		if ( $failure instanceof PackageStorageFailure ) {
			return $failure->getMessage();
		}
		return match ( $failure->getMessage() ) {
			'The managed package source revision is invalid.' => __( 'Booster’s saved update revision is invalid. It cannot safely use this package’s management settings.', 'ran-booster' ),
			'The managed package source is invalid.' => __( 'Booster’s saved update source is invalid.', 'ran-booster' ),
			'The deployment policy is not recognised.', 'A deployment policy must be a string.' => __( 'Booster’s saved deployment policy is invalid.', 'ran-booster' ),
			'The repository credential identity is invalid.' => __( 'Booster’s saved repository credential reference is invalid.', 'ran-booster' ),
			'The repository privacy setting is invalid.' => __( 'Booster’s saved repository privacy setting is invalid.', 'ran-booster' ),
			default => __( 'Booster’s saved management configuration for this package is invalid and cannot be opened safely.', 'ran-booster' ),
		};
	}

	/**
	 * Resolve the screened credential labels, credential-use flags, and provider availability for a package's branch check.
	 *
	 * @param PackageProviderSettings $package_provider_settings
	 * @return array{update_label: ?string, branch_check_label: ?string, update_uses_credential: bool, branch_check_uses_credential: bool, provider_unavailable: bool}
	 */
	private function package_branch_check_credential_context( Package $package, array $package_provider_settings ): array {
		$provider_code            = (string) ( $package->get_provider_code() ?? '' );
		$selected_provider_option = null;
		foreach ( $package_provider_settings['providers'] as $provider_option ) {
			if ( $provider_option['code'] === $provider_code ) {
				$selected_provider_option = $provider_option;
				break;
			}
		}

		return PackageStatusProjection::branch_check_credential_context( $package, $selected_provider_option, false );
	}

	/**
	 * Format the follow-up text on a failed post-save branch check, appending a translation-safe
	 * Credentials link only when the current user holds credential authority.
	 *
	 * @param array{providers: list<array<string, mixed>>} $package_provider_settings
	 */
	private function branch_check_tail_html( ?string $outcome, string $tail, Package $package, array $package_provider_settings ): string {
		$tail_html = esc_html( $tail );
		if ( ! in_array( $outcome, array( 'credential_rejected', 'credential_expired', 'credential_unavailable', 'provider_credential_unavailable', 'access_denied' ), true ) ) {
			return $tail_html;
		}
		$provider_code = (string) ( $package->get_provider_code() ?? '' );
		$credential_id = trim( $package->get_credential_id() );
		if ( '' === $credential_id && ! $package->is_private() ) {
			foreach ( $package_provider_settings['providers'] as $provider_option ) {
				if ( ( $provider_option['code'] ?? null ) === $provider_code && is_string( $provider_option['public_lookup']['profile_id'] ?? null ) ) {
					$credential_id = $provider_option['public_lookup']['profile_id'];
					break;
				}
			}
		}
		$credential_link = ProviderTabLinks::credential_link( $this->tab_links(), $provider_code, $credential_id );
		if ( null === $credential_link ) {
			return $tail_html;
		}
		$link_html = '<a href="' . esc_url( $credential_link['url'] ) . '">' . esc_html( $credential_link['label'] ) . '</a>';

		return '' === $tail_html ? $link_html : $tail_html . ' ' . $link_html;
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

	/**
	 * Validate a cached repository confirmation payload before replaying it.
	 *
	 * @return array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null
	 */
	private static function validated_confirm_result( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! is_string( $value['outcome'] ?? null ) ) {
			return null;
		}
		$outcome = $value['outcome'];
		if ( ! in_array( $outcome, array( 'current', 'renamed', 'different', 'unavailable' ), true ) ) {
			return null;
		}
		$result = array( 'outcome' => $outcome );
		if ( is_string( $value['repository'] ?? null ) && '' !== $value['repository'] ) {
			$result['repository'] = $value['repository'];
		}
		if ( is_string( $value['repository_id'] ?? null ) && '' !== $value['repository_id'] ) {
			$result['repository_id'] = $value['repository_id'];
		}

		return $result;
	}

	/** @return BranchCheckOutcome|null */
	private function requested_package_repository_branch_check( Package $package, string $type, bool $has_identity_conflict = false ): ?string {
		$this->repository_branch_check_replayed    = false;
		$this->repository_branch_check_replayed_at = null;
		$this->repository_branch_check_confirm     = null;
		if ( ! isset( $_GET['ran_booster_repository_branch_check'] )
			|| ! is_string( $_GET['ran_booster_repository_branch_check'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This one-time request value is followed by capability and action-specific nonce verification before the provider check.
			|| 1 !== preg_match( '/^[a-f0-9]{1,16}$/D', $_GET['ran_booster_repository_branch_check'] )
			|| ! current_user_can( 'manage_options' )
			|| ! isset( $_GET['_ran_booster_repository_branch_nonce'] )
			|| ! is_string( $_GET['_ran_booster_repository_branch_nonce'] )
		) {
			return null;
		}
		$action = PackageAdminController::repository_branch_check_action( $package, $type );
		$nonce  = wp_unslash( $_GET['_ran_booster_repository_branch_nonce'] );
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			return null;
		}
		// The request's one-time value keys the result, so a reload reuses it and a new request asks again.
		$marker         = 'ran_booster_branch_check_' . hash(
			'sha256',
			get_current_user_id() . "\0" . $action . "\0" . $nonce . "\0" . $_GET['ran_booster_repository_branch_check'] . "\0"
			. $this->provider_settings->package_repository_branch_check_access_fingerprint( $package )
		);
		$completed      = get_transient( $marker );
		$cached_outcome = null;
		$cached_at      = null;
		$cached_confirm = null;
		if ( is_array( $completed )
			&& is_string( $completed['outcome'] ?? null )
			&& ( 'subdirectory_deferred' === $completed['outcome'] || in_array( $completed['outcome'], RepositoryBranchCheckEvidenceStore::OUTCOMES, true ) ) ) {
			$cached_outcome = $completed['outcome'];
			$cached_at      = is_string( $completed['checked_at'] ?? null )
				&& null !== RepositoryBranchCheckEvidenceStore::utc_timestamp( $completed['checked_at'] )
				? $completed['checked_at']
				: null;
			$cached_confirm = self::validated_confirm_result( $completed['confirm'] ?? null );
		} elseif ( is_string( $completed ) && ( 'subdirectory_deferred' === $completed || in_array( $completed, RepositoryBranchCheckEvidenceStore::OUTCOMES, true ) ) ) {
			$cached_outcome = $completed;
		}
		if ( null !== $cached_outcome ) {
			if ( ! in_array( $cached_outcome, array( 'verified', 'subdirectory_deferred' ), true ) || 'verified' === ( $this->provider_settings->package_repository_branch_evidence( $type, $package )['outcome'] ?? null ) ) {
				$this->repository_branch_check_replayed    = true;
				$this->repository_branch_check_replayed_at = $cached_at;
				$this->repository_branch_check_confirm     = $cached_confirm;
				return $cached_outcome;
			}
		}

		// A ran_booster_activity_recorded listener runs once the one-time result is saved and logged.
		return \RAN\Activity\ActivityStore::announce_after(
			function () use ( $type, $package, $marker, $has_identity_conflict ): string {
				\RAN\WordPress\WordPressUpdaterLock::take_refusal();
				$checked_at = null;
				$outcome    = $this->provider_settings->check_package_repository_branch( $type, $package, $checked_at );
				if ( 'unable_to_check' === $outcome ) {
					$this->name_refusing_lock_owner( \RAN\WordPress\WordPressUpdaterLock::take_refusal() );
				}
				// Run the read-only identity lookup only when identity looks wrong, skipping auth/rate-limit/unreachable/404 failures.
				$confirm_skip_outcomes = array(
					'credential_rejected',
					'credential_expired',
					'credential_unavailable',
					'access_denied',
					'rate_limited',
					'provider_unreachable',
					'provider_unavailable',
					'not_found_or_no_access',
					'unable_to_check',
				);
				$confirm               = null;
				if ( '' !== AdminRoutes::repository_id( $package->get_provider_repository_id() )
					&& ( 'repository_changed' === $outcome
						|| ( $has_identity_conflict && ! in_array( $outcome, $confirm_skip_outcomes, true ) ) ) ) {
					$confirm = $this->provider_settings->confirm_package_repository( $package );
				}
				$this->repository_branch_check_confirm = $confirm;
				$cached_payload                        = array(
					'outcome'    => $outcome,
					'checked_at' => $checked_at ?? gmdate( 'Y-m-d\\TH:i:s\\Z' ),
				);
				if ( null !== $confirm ) {
					$cached_payload['confirm'] = $confirm;
				}
				set_transient( $marker, $cached_payload, 3600 );
				BoosterLogger::log(
					'repository branch check completed',
					array(
						'event'        => 'repository_branch_checked',
						'operation'    => 'repository_branch_check',
						'outcome_code' => $outcome,
						'package_slug' => (string) $package->get_slug(),
						'provider'     => (string) $package->get_provider_code(),
						'source'       => $package->get_source()->value,
						'step'         => 'package_branch_check',
					)
				);
				return $outcome;
			}
		);
	}

	/**
	 * Conditional read-only identity confirmation on the GET landing after a Releases Check now POST-Redirect-GET.
	 *
	 * @return array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null
	 */
	private function requested_package_release_identity_check( Package $package, string $type, bool $has_identity_conflict ): ?array {
		if ( ! $has_identity_conflict
			|| PackageSource::RELEASE_ASSET !== $package->get_source()
			|| '' === AdminRoutes::repository_id( $package->get_provider_repository_id() )
			|| ! isset( $_GET['ran_booster_release_identity_check'], $_GET['_ran_booster_release_identity_nonce'] )
			|| ! is_string( $_GET['ran_booster_release_identity_check'] )
			|| ! is_string( $_GET['_ran_booster_release_identity_nonce'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bound into the action-specific nonce verified immediately below.
			|| 1 !== preg_match( '/^[a-f0-9]{1,16}$/D', $_GET['ran_booster_release_identity_check'] )
			|| ! current_user_can( 'manage_options' )
		) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified against the action-specific nonce below.
		$token  = $_GET['ran_booster_release_identity_check'];
		$nonce  = wp_unslash( $_GET['_ran_booster_release_identity_nonce'] );
		$action = \RAN\Admin\ReleaseManagement\ReleaseManagementControls::release_identity_check_nonce_action(
			$type,
			(string) $package->get_identifier(),
			$package->get_source_revision(),
			$token
		);
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			return null;
		}

		$marker = 'ran_booster_release_confirm_' . hash(
			'sha256',
			get_current_user_id() . "\0" . $action . "\0" . $nonce . "\0"
			. $this->provider_settings->package_repository_branch_check_access_fingerprint( $package )
		);
		$cached = self::validated_confirm_result( get_transient( $marker ) );
		if ( null !== $cached ) {
			return $cached;
		}

		$result = $this->provider_settings->confirm_package_repository( $package );
		set_transient( $marker, $result, 3600 );

		return $result;
	}

	private function requested_package_release_save_check( Package $package, string $type, bool $has_identity_conflict = false ): ?string {
		$this->release_save_check_confirm = null;
		if ( PackageSource::RELEASE_ASSET !== $package->get_source()
			|| ! isset( $_GET['ran_booster_release_save_check'] )
			|| ! is_string( $_GET['ran_booster_release_save_check'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This one-time token (or signed failure sentinel) is bound into the action-specific nonce verified below before any release refresh.
			|| 1 !== preg_match( '/^(?:failed|[a-f0-9]{16})$/D', $_GET['ran_booster_release_save_check'] )
			|| ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' )
			|| ! isset( $_GET['_ran_booster_release_save_nonce'] )
			|| ! is_string( $_GET['_ran_booster_release_save_nonce'] )
		) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bound into the action-specific nonce verified immediately below.
		$token  = $_GET['ran_booster_release_save_check'];
		$action = PackageAdminController::release_check_action( $package, $type, $token );
		$nonce  = wp_unslash( $_GET['_ran_booster_release_save_nonce'] );
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			return null;
		}
		if ( 'failed' === $token ) {
			return 'refresh_failed';
		}
		$user_id   = get_current_user_id();
		$marker    = 'ran_booster_rsc_r_' . hash(
			'sha256',
			$user_id . "\0" . $action . "\0" . $nonce . "\0"
			. $this->provider_settings->package_repository_branch_check_access_fingerprint( $package )
		);
		$completed = get_transient( $marker );
		if ( is_array( $completed )
			&& is_string( $completed['code'] ?? null )
			&& 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $completed['code'] ) ) {
			$this->release_save_check_confirm = self::validated_confirm_result( $completed['confirm'] ?? null );
			return $completed['code'];
		}
		if ( is_string( $completed ) && 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $completed ) ) {
			return $completed;
		}

		// Claim the issued save ticket atomically before invoking the provider so concurrent
		// loads and reloads after the result cache expires cannot repeat the refresh.
		$ticket = PackageAdminController::release_check_ticket_key( $user_id, $action );
		if ( 'pending' !== get_transient( $ticket ) || ! delete_transient( $ticket ) ) {
			return 'refresh_unchecked';
		}

		// A ran_booster_activity_recorded listener runs once the one-time result is saved and logged.
		return \RAN\Activity\ActivityStore::announce_after(
			function () use ( $type, $package, $marker, $has_identity_conflict ): ?string {
				$outcome = apply_filters(
					'ran_booster_admin_package_save_release_check',
					null,
					$type,
					(string) $package->get_identifier(),
					$package->get_source_revision()
				);
				if ( ! is_array( $outcome ) || ! is_string( $outcome['code'] ?? null ) || 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $outcome['code'] ) ) {
					return null;
				}

				$code    = $outcome['code'];
				$confirm = null;
				if ( $has_identity_conflict
					&& '' !== AdminRoutes::repository_id( $package->get_provider_repository_id() )
					&& \RAN\Admin\ReleaseManagement\ReleaseManagementControls::is_identity_checkable_refresh_code( $code ) ) {
					$confirm = $this->provider_settings->confirm_package_repository( $package );
				}
				$this->release_save_check_confirm = $confirm;
				set_transient(
					$marker,
					null !== $confirm ? array(
						'code'    => $code,
						'confirm' => $confirm,
					) : $code,
					3600
				);
				BoosterLogger::log(
					'release save check completed',
					array(
						'event'        => 'release_save_checked',
						'operation'    => 'release_save_check',
						'outcome_code' => $code,
						'package_slug' => (string) $package->get_slug(),
						'provider'     => (string) $package->get_provider_code(),
						'source'       => $package->get_source()->value,
						'step'         => 'package_release_check',
					)
				);
				return $code;
			}
		);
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
		foreach ( $this->package_list_query_arguments() as $key => $value ) {
			$return_args[ 'return_' . $key ] = $value;
		}
		$data = $package_view->index(
			$packages,
			$providers,
			$this->requested_package_list_state(),
			$this->deployment_admin,
			$this->package_push_delivery_evidence( $packages, $providers ),
			fn ( Package $package ): ?array => $this->provider_settings->package_repository_branch_evidence( $type, $package ),
			$provider_restore_args,
			$return_args
		);
		if ( array() !== $provider_restore_args ) {
			$data['provider_restore_args'] = $provider_restore_args;
		}

		return $data;
	}

	/**
	 * Read verified signed push timestamps per repository from deployment attempts.
	 *
	 * @param list<string> $repository_ids
	 * @return array<string, string>|null Null when delivery history is unavailable.
	 */
	private function verified_repository_pushes( ProviderCode $provider, array $repository_ids ): ?array {
		if ( null === $this->deployment_attempts ) {
			return null;
		}
		$ids = array();
		foreach ( $repository_ids as $repository_id ) {
			$id = AdminRoutes::repository_id( $repository_id );
			if ( '' !== $id ) {
				$ids[ $id ] = $id;
			}
		}
		$ids = array_values( $ids );
		if ( array() === $ids ) {
			return array();
		}

		try {
			$deliveries = array();
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				$deliveries += $this->deployment_attempts->latest_verified_repository_deliveries( $provider, $chunk );
			}

			return $deliveries;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'verified repository push deliveries unavailable',
				$failure,
				array(
					'source'   => 'admin',
					'step'     => 'verified_repository_pushes',
					'provider' => $provider->value,
				)
			);

			return null;
		}
	}

	/** @return list<string> */
	private function repository_ids_from_inventory( mixed $inventory ): array {
		if ( ! is_array( $inventory ) || ! is_array( $inventory['repositories'] ?? null ) ) {
			return array();
		}
		$ids = array();
		foreach ( $inventory['repositories'] as $repository ) {
			if ( ! is_array( $repository ) || PackageSource::RELEASE_ASSET->value === ( $repository['source'] ?? null ) ) {
				continue;
			}
			$id = AdminRoutes::repository_id( $repository['repository_id'] ?? null );
			if ( '' !== $id ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * @param array<string, mixed> $branch_readiness
	 * @return array{available: bool, received_at: ?string}
	 */
	private function package_verified_push_delivery( Package $package, array $branch_readiness ): array {
		if ( null === $this->deployment_attempts
			|| ! is_array( $branch_readiness['site'] ?? null )
			|| 'ready' !== ( $branch_readiness['site']['status'] ?? null ) ) {
			return array(
				'available'   => false,
				'received_at' => null,
			);
		}
		try {
			$provider = ProviderCode::parse( (string) ( $package->get_provider_code() ?? '' ) );
		} catch ( Throwable ) {
			return array(
				'available'   => false,
				'received_at' => null,
			);
		}
		$repository    = is_array( $branch_readiness['repository'] ?? null ) ? $branch_readiness['repository'] : array();
		$reasons       = is_array( $repository['reason_codes'] ?? null ) ? $repository['reason_codes'] : array();
		$readiness_id  = AdminRoutes::repository_id( $repository['repository_id'] ?? null );
		$repository_id = '' !== $readiness_id
			? $readiness_id
			: ( ! in_array( 'repository_identity_conflict', $reasons, true )
				? AdminRoutes::repository_id( $package->get_provider_repository_id() )
				: '' );
		$deliveries    = $this->verified_repository_pushes( $provider, '' === $repository_id ? array() : array( $repository_id ) );
		if ( null === $deliveries ) {
			return array(
				'available'   => false,
				'received_at' => null,
			);
		}

		return array(
			'available'   => true,
			'received_at' => '' !== $repository_id && is_string( $deliveries[ $repository_id ] ?? null ) ? $deliveries[ $repository_id ] : null,
		);
	}

	/**
	 * @param array<string, Package>|list<Package> $packages
	 * @param list<array<string, mixed>>           $providers
	 * @return array<string, array{receiver_ready: bool, available: bool, deliveries: array<string, string>}>
	 */
	private function package_push_delivery_evidence( array $packages, array $providers ): array {
		if ( null === $this->deployment_attempts ) {
			return array();
		}
		$providers_by_code = array_column( $providers, null, 'code' );
		$representatives   = array();
		$repository_ids    = array();
		foreach ( $packages as $package ) {
			if ( ! $package instanceof Package
				|| PackageSource::BRANCH !== $package->get_source()
				|| DeploymentPolicy::AUTOMATIC !== $package->get_deployment_policy() ) {
				continue;
			}
			$code = (string) ( $package->get_provider_code() ?? '' );
			if ( '' === $code || true !== ( $providers_by_code[ $code ]['webhooks'] ?? false ) ) {
				continue;
			}
			$representatives[ $code ] ??= $package;
			$repository_ids[ $code ]  ??= array();
			$repository_id              = AdminRoutes::repository_id( $package->get_provider_repository_id() );
			if ( '' !== $repository_id ) {
				$repository_ids[ $code ][] = $repository_id;
			}
		}

		$evidence = array();
		foreach ( $representatives as $code => $representative ) {
			$readiness      = $this->provider_settings->build_package_branch_readiness( $representative );
			$receiver_ready = is_array( $readiness )
				&& is_array( $readiness['site'] ?? null )
				&& 'ready' === ( $readiness['site']['status'] ?? null );
			if ( ! $receiver_ready ) {
				$evidence[ $code ] = array(
					'receiver_ready' => false,
					'available'      => false,
					'deliveries'     => array(),
				);
				continue;
			}
			try {
				$deliveries = $this->verified_repository_pushes( ProviderCode::parse( $code ), $repository_ids[ $code ] );
			} catch ( Throwable ) {
				$deliveries = null;
			}
			$evidence[ $code ] = array(
				'receiver_ready' => true,
				'available'      => null !== $deliveries,
				'deliveries'     => $deliveries ?? array(),
			);
		}

		return $evidence;
	}

	/**
	 * Normalize read-only package-list filters without granting mutation authority.
	 *
	 * @param array<string, mixed>|null $input Read-only query values.
	 * @return array{search: string, provider: string, source: string, policy: string, attention: string}
	 */
	private function requested_package_list_state( ?array $input = null ): array {
		$input ??= $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$search = isset( $input['s'] ) && is_string( $input['s'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_text_field( wp_unslash( $input['s'] ) )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$provider = isset( $input['provider'] ) && is_string( $input['provider'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_key( wp_unslash( $input['provider'] ) )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$source = isset( $input['source'] ) && is_string( $input['source'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_key( wp_unslash( $input['source'] ) )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$policy = isset( $input['policy'] ) && is_string( $input['policy'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_key( wp_unslash( $input['policy'] ) )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$attention = isset( $input['attention'] ) && is_string( $input['attention'] ) ? sanitize_key( wp_unslash( $input['attention'] ) ) : '';

		return array(
			'search'    => substr( trim( $search ), 0, 100 ),
			'provider'  => substr( $provider, 0, 64 ),
			'source'    => in_array( $source, array( PackageSource::BRANCH->value, PackageSource::RELEASE_ASSET->value ), true )
				? $source
				: '',
			'policy'    => in_array( $policy, array( DeploymentPolicy::AUTOMATIC->value, DeploymentPolicy::MANUAL->value, DeploymentPolicy::DISABLED->value ), true )
				? $policy
				: '',
			// Failed or needs review (#948), or paused by a source setting (#888); derived at render, never a package list.
			'attention' => in_array( $attention, array( 'failed', 'paused' ), true ) ? $attention : '',
		);
	}

	/**
	 * @param array<string, mixed>|null $input Read-only query values.
	 * @return array<string, string>
	 */
	private function package_list_query_arguments( ?array $input = null ): array {
		$state = $this->requested_package_list_state( $input );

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

	/** @return array<string, string> */
	private function package_return_context( string $type ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation context, never mutation authority.
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ( $_GET['return_type'] ?? null ) !== $type ) {
			return array();
		}
		$input = array();
		foreach ( array( 's', 'provider', 'source', 'policy', 'attention' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded navigation context.
			$input[ $key ] = $_GET[ 'return_' . $key ] ?? '';
		}
		return $this->package_list_query_arguments( $input );
	}

	private function requested_package_source_view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only presentation selector.
		$value = isset( $_GET['source_view'] ) && is_string( $_GET['source_view'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only presentation selector.
			? sanitize_key( wp_unslash( $_GET['source_view'] ) )
			: '';

		return in_array( $value, array( 'branch', 'release_asset' ), true ) ? $value : '';
	}

	private function requested_advanced_settings_open(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only presentation selector.
		$value = isset( $_GET['ran_booster_open_advanced'] ) && is_string( $_GET['ran_booster_open_advanced'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only presentation selector.
			? sanitize_key( wp_unslash( $_GET['ran_booster_open_advanced'] ) )
			: '';

		return '1' === $value || '' !== $this->requested_package_source_view();
	}

	private function requested_package_readopt( string $type ): bool {
		if ( ! PackageStatusProjection::can_readopt( $type ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Danger zone presentation flag; stopping management still requires POST confirmation and nonce.
		if ( isset( $_GET['readopt'] ) && is_string( $_GET['readopt'] ) && '1' === wp_unslash( $_GET['readopt'] ) ) {
			return true;
		}
		$submitted = $this->requested_package_submission();
		return is_array( $submitted )
			&& is_scalar( $submitted['action'] ?? null )
			&& sanitize_key( wp_unslash( (string) $submitted['action'] ) ) === 'unlink-' . $type
			&& is_scalar( $submitted['readopt'] ?? null )
			&& '1' === (string) $submitted['readopt'];
	}

	private function render_package_create( PackagePagePresenter $package_view ): mixed {
		try {
			$this->db->require_ready();
		} catch ( DatabaseCompatibilityFailure | DatabaseLifecycleFailure ) {
			return $this->database_unavailable_create( $package_view, $package_view->get_type() );
		}
		$success = ( $this->package_admin ?? throw new \Error( 'The package administration controller is unavailable.' ) )->add_success_notice( $this, $package_view->get_type() );

		$connect_choices   = $this->connect_choices( $package_view );
		$connection        = $this->requested_connection( $package_view->get_type(), $connect_choices['choices'] ?? array() );
		$provider          = $connection['connect_provider'] ?? $this->requested_provider();
		$return_credential = $this->requested_credential_saved();
		$return_repository = $this->requested_return_repository();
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
					$this->has_requested_provider() || isset( $connection['connect_provider'] ),
					$this->requested_open_picker(),
					$this->requested_package_source_view(),
					in_array( $success['operation'] ?? null, array( 'install', 'already-managed' ), true ) ? $success['identifier'] : null,
					$this->requested_advanced_settings_open() || isset( $connection['connect_subdirectory'] )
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
		$replace_id        = $this->requested_provider_repository_id( 'replace_credential' );
		$return_page       = $this->requested_install_return_page();
		$return_type       = 'ran-booster-themes-create' === $return_page ? 'theme' : 'plugin';
		$return_repository = $this->requested_return_repository();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form return context; adoption validates the target and nonce.
		$raw_return_connect = isset( $_GET['return_connect'] ) && is_string( $_GET['return_connect'] ) ? wp_unslash( $_GET['return_connect'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form return context; adoption validates the target and nonce.
		$raw_return_relink = isset( $_GET['return_relink'] ) && is_string( $_GET['return_relink'] ) ? wp_unslash( $_GET['return_relink'] ) : '';
		$return_connect    = '' !== $return_page && PackageConnectionEligibility::is_supported_identifier( $return_type, $raw_return_connect ) ? $raw_return_connect : '';
		$return_relink     = '' !== $return_page && PackageConnectionEligibility::is_supported_identifier( $return_type, $raw_return_relink ) ? $raw_return_relink : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form selection; saving still requires the existing capability and nonce checks.
		$require_secret = '' !== $replace_id && '1' === ( $_GET['require_secret'] ?? null );
		$form           = array(
			'id'                => $replace_id,
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form selection; saving still requires the existing capability and nonce checks.
			'open'              => '1' === ( $_GET['add_credential'] ?? null ),
			'require_secret'    => $require_secret,
			'return_page'       => $return_page,
			'return_repository' => $return_repository,
			'return_connect'    => '' === $return_relink ? $return_connect : '',
			'return_relink'     => $return_relink,
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only project a failed native save already authorized by ProviderProfileAdminController; never carry its secret or nonce.
		$request = $_POST['ran_booster'] ?? null;
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || 'true' === ( $_SERVER['HTTP_HX_REQUEST'] ?? '' ) || ! is_array( $request )
			|| 'save-access-profile' !== ( $request['action'] ?? null ) || ( $provider['code'] ?? '' ) !== ( $request['provider'] ?? null )
			|| ! in_array( 'ran_booster_credentials_error', array_column( $this->messages, 'code' ), true ) ) {
			return $form;
		}
		if ( ! is_string( $request['id'] ?? null ) || ( '' !== $request['id'] && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $request['id'] ) ) ) {
			return $form;
		}
		$posted_return_page    = is_string( $request['return_page'] ?? null ) ? sanitize_key( wp_unslash( $request['return_page'] ) ) : '';
		$valid_return_page     = in_array( $posted_return_page, array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true ) ? $posted_return_page : '';
		$posted_return_type    = 'ran-booster-themes-create' === $valid_return_page ? 'theme' : 'plugin';
		$posted_return_repo    = is_string( $request['return_repository'] ?? null ) ? trim( wp_unslash( $request['return_repository'] ) ) : '';
		$posted_return_connect = is_string( $request['return_connect'] ?? null ) ? wp_unslash( $request['return_connect'] ) : '';
		$posted_return_relink  = is_string( $request['return_relink'] ?? null ) ? wp_unslash( $request['return_relink'] ) : '';
		$valid_return_relink   = '' !== $valid_return_page && PackageConnectionEligibility::is_supported_identifier( $posted_return_type, $posted_return_relink ) ? $posted_return_relink : '';
		$valid_return_connect  = '' !== $valid_return_page && '' === $valid_return_relink && PackageConnectionEligibility::is_supported_identifier( $posted_return_type, $posted_return_connect ) ? $posted_return_connect : '';
		$form                  = array(
			'open'              => true,
			'draft'             => true,
			'configuration'     => array(),
			'self_destruct'     => '1' === ( $request['self_destruct'] ?? null ),
			'require_secret'    => '1' === ( $request['require_secret'] ?? null ),
			'return_page'       => $valid_return_page,
			'return_repository' => '' !== $posted_return_repo && PackageConnectionEligibility::is_supported_repository( $posted_return_repo ) ? $posted_return_repo : '',
			'return_connect'    => $valid_return_connect,
			'return_relink'     => $valid_return_relink,
		);
		foreach ( array( 'id', 'label', 'kind', 'expires_on' ) as $key ) {
			$form[ $key ] = is_string( $request[ $key ] ?? null ) ? sanitize_text_field( wp_unslash( $request[ $key ] ) ) : '';
		}
		$configuration = is_array( $request['configuration'] ?? null ) ? $request['configuration'] : array();
		foreach ( $provider['credential_kinds'] ?? array() as $kind ) {
			if ( $kind['code'] !== $form['kind'] ) {
				continue;
			}
			foreach ( $kind['fields'] as $field ) {
				$value = $configuration[ $field['key'] ] ?? '';
				if ( 'url' === ( $field['type'] ?? '' ) ) {
					$form['configuration'][ $field['key'] ] = is_string( $value )
						? \RAN\Admin\ProviderProfileAdminController::sanitize_draft_url_field( wp_unslash( $value ) )
						: '';
				} else {
					$form['configuration'][ $field['key'] ] = is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
				}
			}
		}
		return $form;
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
	 * @param mixed $message Notice input is classified defensively before storage.
	 * @param array<string, mixed> $context
	 */
	public function add_failure_message( $message, Throwable $failure, array $context = array() ): void {
		$this->record_message( $message, $failure, $context );
	}

	/** Name the Booster owner of a lock that refused this operator, only while that exact holder still holds it (#1180). */
	public function name_refusing_lock_owner( ?string $holder ): void {
		if ( null === $holder || 1 !== preg_match( \RAN\WordPress\WordPressUpdaterLock::OWNER_TOKEN, $holder ) ) {
			return;
		}
		try {
			$owner = ( new \RAN\WordPress\WordPressUpdaterLock() )->recorded_owner();
		} catch ( Throwable ) {
			$owner = null;
		}
		$this->updater_lock_owner = null !== $owner && hash_equals( $holder, $owner['token'] ) ? $owner : null;
	}

	/**
	 * @param mixed $message Notice input is classified defensively before storage.
	 * @param array<string, mixed> $context
	 */
	private function add_message_with_context( $message, array $context ): void {
		$this->record_message( $message, null, $context );
	}

	/**
	 * @param mixed $message Notice input is classified defensively before storage.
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
			$this->name_refusing_lock_owner( \RAN\WordPress\WordPressUpdaterLock::take_refusal() );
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
				: $this->package_list_query_arguments(),
			function ( WP_Error|array $message, array $context ): void {
				$this->add_message_with_context( $message, $context );
			}
		);
		if ( is_string( $result ) && in_array( $action, array( 'edit-plugin', 'edit-theme' ), true ) ) {
			$source_view = $this->requested_package_source_view();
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
		$packages = array();

		$data                             = $this->package_index_data( $packages, $package_view );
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
				CredentialAuthority::package_choices( $this->provider_settings->build_package_form( $this->requested_provider() ) ),
				$this->has_requested_provider()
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
		return ( $this->package_admin ?? throw new \Error( 'The package administration controller is unavailable.' ) )->bulk_redirect( $type, $result, $this->package_list_query_arguments() );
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
	 * Read the Plugins or Themes screen's "Connect to Booster" preselection (#959, #892), re-adoption
	 * prefill (#1515) and the recovery link, which is now an ordinary Connect link (#1424). The form
	 * preselects only a package that can be connected, and its `Update URI` wins over `&provider=` and
	 * `&repository=`. It only fills the form; connecting checks capability, nonce and eligibility again.
	 *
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
		$requested = isset( $_GET['connect'] ) ? 'connect' : 'relink'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill; connecting validates the target and nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill; connecting validates the target and nonce.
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
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill; adoption validates the repository and nonce.
		$repository = isset( $_GET['repository'] ) && is_string( $_GET['repository'] ) ? wp_unslash( $_GET['repository'] ) : '';

		$connection = array( 'connect_identifier' => $identifier );
		if ( PackageConnectionEligibility::is_supported_repository( $repository ) ) {
			$connection['connect_repository'] = $repository;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill; adoption validates the provider and nonce.
		$raw_provider = isset( $_GET['provider'] ) && is_string( $_GET['provider'] ) ? wp_unslash( $_GET['provider'] ) : '';
		$provider     = null;
		if ( '' !== $raw_provider ) {
			try {
				$provider = ProviderCode::parse( $raw_provider )->value;
			} catch ( \RAN\RepositoryProvider\InvalidProviderCode ) {
				$provider = null;
			}
		}
		if ( null !== $provider ) {
			$connection['connect_provider'] = $provider;
		}
		if ( null !== $choice && '' !== $choice['repository'] ) {
			$connection['connect_provider']   = $choice['provider'];
			$connection['connect_repository'] = $choice['repository'];
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, normalized form prefill; adoption validates the subdirectory and nonce.
		$raw_subdirectory = isset( $_GET['subdirectory'] ) && is_string( $_GET['subdirectory'] ) ? wp_unslash( $_GET['subdirectory'] ) : '';
		$subdirectory     = null;
		if ( '' !== trim( $raw_subdirectory ) ) {
			try {
				$subdirectory = \RAN\UpdaterSupport\V1\PackageDirectory::normalize( $raw_subdirectory );
			} catch ( \InvalidArgumentException ) {
				$subdirectory = null;
			}
		}
		if ( null !== $subdirectory
			&& 1 === preg_match( '//u', $subdirectory )
			&& 0 === preg_match( '/[<>"\'`]/', $subdirectory ) ) {
			$connection['connect_subdirectory'] = $subdirectory;
		}

		return $connection;
	}

	private function requested_install_return_page(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only allowlisted page slug for returning after credential save.
		$page = isset( $_GET['return_page'] ) && is_string( $_GET['return_page'] ) ? sanitize_key( wp_unslash( $_GET['return_page'] ) ) : '';

		return in_array( $page, array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true ) ? $page : '';
	}

	private function requested_credential_saved(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only credential preselect on return; installing still verifies authority and nonce.
		if ( 'replace' === ( $_GET['return_mode'] ?? null ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only credential preselect on return; installing still verifies authority and nonce.
		$id = isset( $_GET['credential_saved'] ) && is_string( $_GET['credential_saved'] ) ? trim( wp_unslash( $_GET['credential_saved'] ) ) : '';

		return 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $id ) ? $id : '';
	}

	private function requested_return_repository(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only repository prefill on return; installing still verifies authority and nonce.
		$repository = isset( $_GET['return_repository'] ) && is_string( $_GET['return_repository'] ) ? trim( wp_unslash( $_GET['return_repository'] ) ) : '';

		return '' !== $repository && PackageConnectionEligibility::is_supported_repository( $repository ) ? $repository : '';
	}

	private function requested_provider(): ?string {
		// Read-only provider selection for package setup.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only provider selection is string-checked and sanitized before building package setup.
		return isset( $_GET['provider'] ) && is_string( $_GET['provider'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Sanitize the read-only provider selector; this value does not authorize package mutation.
			? sanitize_key( wp_unslash( $_GET['provider'] ) )
			: null;
	}

	private function has_requested_provider(): bool {
		// Read-only provider selection for package setup.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test only whether the read-only provider selector is present and nonempty after sanitization.
		return isset( $_GET['provider'] ) && is_string( $_GET['provider'] ) && '' !== sanitize_key( wp_unslash( $_GET['provider'] ) );
	}

	private function requested_open_picker(): bool {
		// Read-only presentation state. Repository mutations still require their POST nonce.
		$posted_package = isset( $_POST['ran_booster'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This only suppresses a presentation flag after any package form submission.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only presentation flag.
		$open_picker = isset( $_GET['open_picker'] ) && is_scalar( $_GET['open_picker'] ) && '1' === (string) wp_unslash( $_GET['open_picker'] );

		return ! $posted_package && $open_picker;
	}

	public static function normalize_tab_key( mixed $requested_tab ): string {
		return is_string( $requested_tab ) ? strtolower( trim( $requested_tab ) ) : '';
	}

	/** @return array{view: string, task: string}|null */
	public static function requested_provider_route(): ?array {
		$provider_view = self::requested_route_slug( 'view', AdminRoutes::PROVIDER_VIEWS, 'overview' );
		$provider_task = self::requested_route_slug( 'panel', AdminRoutes::PROVIDER_TASKS, 'repositories' );
		if ( null === $provider_view || null === $provider_task ) {
			return null;
		}

		return array(
			'view' => $provider_view,
			'task' => $provider_task,
		);
	}

	public static function is_valid_provider_request( string $provider_code ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state suppresses the duplicate global banner on valid provider routes.
		$requested_tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? wp_unslash( $_GET['tab'] ) : null;
		if ( '' === $provider_code || self::normalize_tab_key( $requested_tab ) !== $provider_code ) {
			return false;
		}

		return null !== self::requested_provider_route();
	}

	/**
	 * Read one allowlisted routing slug.
	 *
	 * @param list<string> $allowed Fixed slugs.
	 * @return string|null The default when absent, the slug when allowed, null when unknown.
	 */
	private static function requested_route_slug( string $key, array $allowed, string $fallback ): ?string {
		// Read-only allowlisted routing state.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing selector; no mutation is performed.
		if ( ! isset( $_GET[ $key ] ) ) {
			return $fallback;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Sanitize the selector before the fixed allowlist; no mutation is performed.
		$value = is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';

		return in_array( $value, $allowed, true ) ? $value : null;
	}

	private function requested_provider_repository_id( string $key = 'repository' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$value = $_GET[ $key ] ?? null;
		if ( ! is_string( $value ) ) {
			return '';
		}

		$candidate = wp_unslash( $value );

		return AdminRoutes::repository_id( 'repository' === $key ? $candidate : trim( $candidate ) );
	}

	/**
	 * Normalize the focused provider-list query without granting mutation authority.
	 *
	 * @return array{
	 *   search: string,
	 *   kind: string,
	 *   scope: string,
	 *   status: string,
	 *   orderby: string,
	 *   order: string,
	 *   paged: int,
	 *   per_page: int
	 * }
	 */
	private function requested_provider_list_state(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_text_field( wp_unslash( $_GET['s'] ) )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$kind = isset( $_GET['kind'] ) && is_string( $_GET['kind'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_key( wp_unslash( $_GET['kind'] ) )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$scope = isset( $_GET['scope'] ) && is_string( $_GET['scope'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_key( wp_unslash( $_GET['scope'] ) )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$status = isset( $_GET['status'] ) && is_string( $_GET['status'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_key( wp_unslash( $_GET['status'] ) )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$orderby = isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_key( wp_unslash( $_GET['orderby'] ) )
			: 'name';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$order = isset( $_GET['order'] ) && is_string( $_GET['order'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			? sanitize_key( wp_unslash( $_GET['order'] ) )
			: 'asc';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$paged = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
		$per_page = isset( $_GET['per_page'] ) ? absint( $_GET['per_page'] ) : 20;

		return array(
			'search'   => substr( trim( $search ), 0, 100 ),
			'kind'     => $kind,
			'scope'    => $scope,
			'status'   => $status,
			'orderby'  => in_array( $orderby, array( 'name', 'kind', 'scope', 'usage', 'health' ), true )
				? $orderby
				: 'name',
			'order'    => 'desc' === $order ? 'desc' : 'asc',
			'paged'    => max( 1, $paged ),
			'per_page' => in_array( $per_page, array( 20, 50 ), true ) ? $per_page : 20,
		);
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

	/** Return target after a provider management action. */
	public function provider_tab_url( string $provider_code ): string {
		return $this->tab_links()->url( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ), $provider_code );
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

	/**
	 * @return list<array{key: string, label: string, url: string, active: bool, provider: bool}>
	 */
	private function tab_navigation( string $selected_key ): array {
		if ( null === $this->admin_tabs ) {
			return array();
		}

		$admin_url = is_multisite()
			? network_admin_url( 'admin.php' )
			: admin_url( 'admin.php' );
		$tabs      = array();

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
	 * @param string $view
	 * @param array<string, mixed> $data
	 * @return mixed The included template result, or an overridden renderer result.
	 */
	protected function render( $view, $data = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'ran-booster' ) );
		}

		$development_environment_detected = DevelopmentEnvironmentDetector::is_likely();

		$data['development_environment_detected'] = $development_environment_detected;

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
			$data['package_return_list'] = 'packages/index' === $view ? $this->package_list_query_arguments() : $this->package_return_context( $type );
			$data['package_return_args'] = array( 'return_type' => $type );
			foreach ( $data['package_return_list'] as $key => $value ) {
				$data['package_return_args'][ 'return_' . $key ] = $value;
			}
		}
		$data['messages'] = $this->messages;
		$data['name']     = $this->booster->get_name();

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
			&& \RAN\Deployment\PackageSourceGate::is_development_site();
	}

	private function is_local_development_install( string $view ): bool {
		return 'packages/create' === $view && \RAN\Deployment\PackageSourceGate::is_development_site();
	}

	private function should_show_local_development_notice( bool $eligible, string $surface ): bool {
		return $eligible && ! DevelopmentSafetyNoticeController::is_surface_dismissed( get_current_user_id(), $surface );
	}

	private function admin_page_url( string $path ): string {
		return is_multisite() ? network_admin_url( $path ) : admin_url( $path );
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
