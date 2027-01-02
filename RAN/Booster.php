<?php
/**
 * Core WordPress hook wiring, admin menus, assets, and fixed extension catalogue declarations.
 *
 * @package RAN\Booster
 */

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminTab;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\ExtensionsController;
use RAN\Admin\GitHubVisibility;
use RAN\Admin\ProviderTabLinks;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentWorker;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Internal\CoreContainer;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;

/**
 * Wires Core WordPress hooks, admin menus, assets, and request-scoped service callbacks.
 */
class Booster {
	private CoreContainer $container;

	private const ADMIN_SUBMENU_SLUGS = array(
		'ran-booster-transporter',
		'ran-booster-plugins-create',
		'ran-booster-plugins',
		'ran-booster-themes-create',
		'ran-booster-themes',
		'ran-booster-extensions',
		'ran-booster-settings',
	);

	private const PACKAGE_INDEX_PAGE_SLUGS = array(
		'ran-booster-plugins',
		'ran-booster-themes',
	);

	private const ADMIN_STYLE_COMPONENTS = array(
		'00-foundations.css',
		'10-buttons.css',
		'15-enhanced-mutations.css',
		'25-admin-primitives.css',
		'40-tables-and-pills.css',
		'80-responsive.css',
	);


	/** @var string|null Bootstrap assigns the plugin location before runtime use. */
	public $booster_path;


	/** @var string|null Bootstrap assigns the plugin location before runtime use. */
	public $booster_url;

	/** @var array{managed: array<string, Package>|null, eligibility: \RAN\PackageConnectionEligibility|null}|null Plugins-screen row state, read on first use. */
	private ?array $plugin_row_state = null;

	/** @var array{managed: array<string, Package>|null, eligibility: \RAN\PackageConnectionEligibility|null}|null Themes-screen row state, read on first use. */
	private ?array $theme_row_state = null;

	private bool $coexistence_notice_rendered = false;
	private bool $advisory_notices_rendered   = false;

	/** @internal Core constructs the live runtime with its request-local container. */
	public function __construct( ?CoreContainer $container = null ) {
		$this->container = $container ?? new CoreContainer();
	}

	/**
	 * Whether this request should register WordPress admin hooks and controls.
	 *
	 * Public front-end HTTP requests return false so admin controllers remain deferred,
	 * while admin, AJAX, WP-CLI, and non-WordPress test harnesses return true.
	 */
	public static function should_register_admin_hooks(): bool {
		return ! function_exists( 'is_admin' )
			|| is_admin()
			|| ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
			|| ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Register WordPress hooks for the current request context, keeping admin-only hooks off public front-end requests.
	 *
	 * @return void
	 */
	public function init() {
		$is_admin_request = self::should_register_admin_hooks();

		if ( $is_admin_request ) {
			add_action( 'admin_init', $this->service_callback( \RAN\Admin\CredentialSelfDestructPurger::class, 'purge' ), 1 );
			add_action( 'admin_init', array( $this, 'maybe_upgrade_database' ) );
		}
		add_action( 'wp_scheduled_delete', array( $this, 'prune_activity' ) );
		add_action( 'wp_update_plugins', array( $this, 'refresh_advisories' ), 20, 0 );
		add_filter( 'site_status_tests', array( $this, 'register_site_health_tests' ) );
		if ( $is_admin_request ) {
			add_action( 'admin_init', array( $this, 'register_plugin_action_links' ) );
			add_action( 'admin_init', array( $this, 'register_theme_action_links' ) );
			add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
			add_action( 'admin_init', $this->service_callback( 'RAN\Dispatcher', 'dispatch_post_requests' ) );
			add_action(
				'wp_ajax_' . \RAN\Admin\ProviderProfileAdminController::MODAL_AJAX_ACTION,
				$this->service_callback( 'RAN\Dispatcher', 'handle_provider_modal_fragment' )
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\RepositoryPickerController::AJAX_ACTION,
				$this->service_callback( 'RAN\Admin\RepositoryPickerController', 'handle' )
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\PackageAdminController::BRANCH_LIST_AJAX_ACTION,
				function (): void {
					$this->service( \RAN\Admin\PackageAdminController::class )->handle_list_branches();
				}
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\PackageAdminController::BRANCH_LOOKUP_AJAX_ACTION,
				function (): void {
					$this->service( \RAN\Admin\PackageAdminController::class )->handle_lookup_branch();
				}
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\PackageAdminController::BRANCH_SWITCH_PREFLIGHT_AJAX_ACTION,
				function (): void {
					$this->service( \RAN\Admin\PackageAdminController::class )->handle_branch_switch_preflight();
				}
			);
			\RAN\Admin\ReleaseManagement\ReleaseManagementControls::configure_branch_lister(
				function ( string $provider_code ): bool {
					$registry = $this->service( \RAN\RepositoryProvider\ProviderRegistry::class );
					if ( ! $registry instanceof \RAN\RepositoryProvider\ProviderRegistry ) {
						return false;
					}
					$provider = $registry->all()[ $provider_code ] ?? null;
					return $provider instanceof \RAN\RepositoryProvider\RepositoryBranchLister;
				},
				function ( string $type, string $identifier, int $revision ): array {
					$controller = $this->service( \RAN\Admin\PackageAdminController::class );
					if ( ! $controller instanceof \RAN\Admin\PackageAdminController ) {
						return array(
							'success' => false,
							'status'  => 503,
							'data'    => array(
								'reason'  => 'service_unavailable',
								'message' => __( 'Booster could not list branches right now. Try again later.', 'ran-booster' ),
							),
						);
					}
					return $controller->list_package_branches( $type, $identifier, $revision );
				}
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\DevelopmentSafetyNoticeController::AJAX_ACTION,
				$this->service_callback( \RAN\Admin\DevelopmentSafetyNoticeController::class, 'handle' )
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\CredentialExpiryNoticeController::AJAX_ACTION,
				$this->service_callback( \RAN\Admin\CredentialExpiryNoticeController::class, 'handle' )
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\DeploymentAdminController::AJAX_ACTION,
				$this->service_callback( \RAN\Admin\DeploymentAdminController::class, 'handle' )
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\PackageUpdateProgressController::AJAX_ACTION,
				$this->service_callback( \RAN\Admin\PackageUpdateProgressController::class, 'handle' )
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\PortabilityController::EXPORT_ACTION,
				$this->service_callback( \RAN\Admin\PortabilityController::class, 'handle_export' )
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\PortabilityController::PREVIEW_ACTION,
				$this->service_callback( \RAN\Admin\PortabilityController::class, 'handle_preview' )
			);
			add_action(
				'wp_ajax_' . \RAN\Admin\PortabilityController::APPLY_ACTION,
				$this->service_callback( \RAN\Admin\PortabilityController::class, 'handle_apply' )
			);
			add_action( 'admin_post_ran_booster_extension_install', fn () => $this->extensions_controller()->install() );
			add_action( 'admin_post_ran_booster_extension_activate', fn () => $this->extensions_controller()->activate() );
		}
		add_action( 'activate_plugin', array( WpPusherCoexistencePolicy::class, 'block_wp_pusher_activation' ) );
		add_action( 'rest_api_init', array( $this, 'register_webhook_routes' ) );
		add_action( WordPressWorkerWakeup::HOOK, array( $this, 'run_deployment_worker' ), 10, 0 );

		if ( ! $is_admin_request ) {
			return;
		}

		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( $this, 'admin_menu' ) );
		} else {
			add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		}

		// Add styles and scripts
		add_action( 'admin_enqueue_scripts', array( $this, 'load_scripts' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'load_credential_expiry_notice_script' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'load_background_deployment_failure_notice_script' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'load_core_development_notice_script' ) );
		add_action(
			'admin_enqueue_scripts',
			function ( $hook ): void {
				$this->load_native_update_error_script( $hook );
			}
		);
		foreach ( array(
			\RAN\Admin\CredentialExpiryNotice::class      => true,
			\RAN\Admin\DeploymentAdminPresenter::class    => true,
			\RAN\Admin\SecretsRuntimeAvailabilityNotice::class => true,
			\RAN\Admin\DatabaseCompatibilityNotice::class => true,
			// Per-site option, so not on network screens.
			\RAN\Admin\GitHubSupplierNotice::class        => false,
		) as $notice_class => $network ) {
			$renderer = $this->service_callback( $notice_class, 'render' );
			$notice   = static function () use ( $renderer ): void {
				\RAN\Admin\BoosterNoticeScope::render( $renderer );
			};
			add_action( 'admin_notices', $notice );
			if ( $network ) {
				add_action( 'network_admin_notices', $notice );
			}
		}
		$advisory_notices = function (): void {
			\RAN\Admin\BoosterNoticeScope::render( array( $this, 'render_advisory_notices' ) );
		};
		add_action( 'admin_notices', $advisory_notices );
		add_action( 'network_admin_notices', $advisory_notices );
		$coexistence_notice = function (): void {
			\RAN\Admin\BoosterNoticeScope::render( array( $this, 'render_coexistence_notice' ) );
		};
		add_action( 'admin_notices', $coexistence_notice );
		add_action( 'network_admin_notices', $coexistence_notice );
		add_action( 'load-plugins.php', $this->service_callback( \RAN\Admin\ManagedPluginFailureRows::class, 'register' ) );
		add_action( 'load-themes.php', $this->service_callback( \RAN\Admin\ManagedPluginFailureRows::class, 'register_themes' ) );
	}

	/** @return null */
	public function activate() {
		if ( ! $this->sodium_available() ) {
			return wp_die(
				esc_html__(
					'Booster requires the PHP Sodium extension for encrypted credential storage. Enable the PHP sodium extension in your PHP configuration, then activate the plugin again.',
					'ran-booster'
				)
			);
		}
		if ( $this->is_multisite_installation() ) {
			return wp_die(
				esc_html__(
					'Booster encrypted credential storage is not available on multisite in this Beta release. Use a single-site WordPress installation.',
					'ran-booster'
				)
			);
		}
		try {
			WpPusherCoexistencePolicy::assert_package_mutation_allowed();
		} catch ( \RuntimeException $failure ) {
			return wp_die( esc_html( $failure->getMessage() ) );
		}

		try {
			$this->service( 'RAN\Storage\Database' )->install();
		} catch ( DatabaseCompatibilityFailure | DatabaseLifecycleFailure $exception ) {
			BoosterLogger::log_exception( 'plugin activation database unsupported', $exception, array( 'step' => 'plugin_activation' ) );
			return wp_die( esc_html( $exception->getMessage() ) );
		} catch ( \Throwable $exception ) {
			BoosterLogger::log_exception( 'plugin activation failed', $exception, array( 'step' => 'plugin_activation' ) );
			return wp_die(
				esc_html__(
					'Booster could not complete its database setup, so WordPress left the plugin inactive. Confirm that the WordPress database user can create and update InnoDB plugin tables and review the PHP error log, then activate the plugin again.',
					'ran-booster'
				)
			);
		}

		$this->upgrade_activity();
		$this->service( WordPressWorkerWakeup::class )->request();

		return null;
	}

	protected function sodium_available(): bool {
		return extension_loaded( 'sodium' )
			&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' );
	}

	protected function is_multisite_installation(): bool {
		return function_exists( 'is_multisite' ) && is_multisite();
	}

	public function deactivate(): void {
		try {
			$this->service( TemporaryDebugCapture::class )->stop();
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Deactivation must continue when the optional capture is unavailable.
		} catch ( \Throwable ) {
			// Deactivation must continue when an optional capture is unavailable.
		}

		( new \RAN\Troubleshooting\DiagnosticRunStore() )->clear();
		$this->service( WordPressWorkerWakeup::class )->clear();
	}

	public function run_deployment_worker(): void {
		try {
			$this->service( 'RAN\Storage\Database' )->maybe_upgrade();
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- An active incompatible site must remain bootable without running the worker.
		} catch ( DatabaseCompatibilityFailure | DatabaseLifecycleFailure ) {
			return;
		}
		$this->service( DeploymentWorker::class )->run_once();
	}

	public function register_webhook_routes(): void {
		$this->service( 'RAN\Webhook\WebhookController' )->register_routes();
	}

	/** Refresh signed security advisories during background WordPress update cron without throwing. */
	public function refresh_advisories(): void {
		$service = $this->optional_service( \RAN\Advisories\AdvisoryService::class );
		if ( ! $service instanceof \RAN\Advisories\AdvisoryService ) {
			return;
		}
		try {
			$service->refresh_if_due();
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Advisory refresh degrades silently on background cron runs.
		} catch ( \Throwable ) {
			// Advisory refresh degrades silently and never disrupts WordPress cron.
		}
	}

	/** Render critical and warning security advisories across Booster admin screens outside Overview. */
	public function render_advisory_notices( ?string $screen_id = null ): void {
		if ( $this->advisory_notices_rendered
			|| ! current_user_can( 'manage_options' )
			|| ! \RAN\Admin\BoosterNoticeScope::is_booster_screen( $screen_id )
			|| $this->is_overview_screen( $screen_id )
		) {
			return;
		}
		$service = $this->optional_service( \RAN\Advisories\AdvisoryService::class );
		if ( ! $service instanceof \RAN\Advisories\AdvisoryService ) {
			return;
		}
		$this->advisory_notices_rendered = true;
		try {
			$advisories = $service->active_advisories( 'booster_wide' );
		} catch ( \Throwable ) {
			return;
		}
		foreach ( $advisories as $advisory ) {
			self::render_advisory_notice( $advisory );
		}
	}

	/**
	 * Render one verified security or compatibility advisory using Core's shared AdminNotice markup.
	 *
	 * @param array{id: string, severity: 'critical'|'warning'|'notice', title: string, summary: string, action_label: ?string, action_url: ?string, targets: array{booster?: string, php?: string, wp?: string}} $advisory
	 */
	public static function render_advisory_notice( array $advisory ): void {
		$severity = \RAN\Advisories\AdvisorySeverity::tryFrom( $advisory['severity'] );
		if ( null === $severity ) {
			return;
		}
		$actions    = '';
		$action_url = is_string( $advisory['action_url'] ) && \RAN\Advisories\AdvisoryVerifier::is_valid_action_url( $advisory['action_url'] )
			? $advisory['action_url']
			: null;
		if ( null !== $action_url ) {
			$label   = is_string( $advisory['action_label'] ) && '' !== trim( $advisory['action_label'] )
				? $advisory['action_label']
				: __( 'Read advisory', 'ran-booster' );
			$actions = '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $action_url ) . '" target="_blank" rel="noopener noreferrer">'
				. esc_html( $label ) . ' ' . \RAN\Admin\Component\ExternalLinkMarker::markup()
				. '</a>';
		}

		\RAN\Admin\Component\AdminNotice::print(
			$severity->notice_intent(),
			'<p>' . esc_html( $advisory['summary'] ) . '</p>',
			array(
				'title'      => $advisory['title'],
				'actions'    => $actions,
				'attributes' => array(
					'data-ran-booster-advisory-notice'   => true,
					'data-ran-booster-advisory-id'       => $advisory['id'],
					'data-ran-booster-advisory-severity' => $severity->value,
					'role'                               => \RAN\Advisories\AdvisorySeverity::Critical === $severity ? 'alert' : 'status',
				),
			)
		);
	}

	private function is_overview_screen( ?string $screen_id = null ): bool {
		if ( null === $screen_id ) {
			$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			$screen_id = $screen instanceof \WP_Screen ? $screen->id : '';
		}
		if ( 'toplevel_page_ran-booster' !== $screen_id && 'toplevel_page_ran-booster-network' !== $screen_id ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen selection suppresses duplicate Overview banners.
		$raw_tab = $_GET['tab'] ?? null;
		if ( ! is_string( $raw_tab ) ) {
			return true;
		}
		$tab = strtolower( trim( wp_unslash( $raw_tab ) ) );

		return '' === $tab || 'overview' === $tab;
	}

	/** Render one persistent warning on Booster screens while a conflicting deployment plugin is active. */
	public function render_coexistence_notice( ?string $screen_id = null ): void {
		if ( $this->coexistence_notice_rendered
			|| ! current_user_can( 'manage_options' )
			|| ! \RAN\Admin\BoosterNoticeScope::is_booster_screen( $screen_id )
			|| ! WpPusherCoexistencePolicy::conflict_active() ) {
			return;
		}
		$this->coexistence_notice_rendered = true;
		$active                            = WpPusherCoexistencePolicy::active_conflicts();
		$is_multisite                      = function_exists( 'is_multisite' ) && is_multisite();
		$can_manage_plugins                = $is_multisite
			? current_user_can( 'manage_network_plugins' )
			: current_user_can( 'activate_plugins' );
		$plugins_url                       = $can_manage_plugins
			? ( $is_multisite
				? ( function_exists( 'network_admin_url' ) ? network_admin_url( 'plugins.php' ) : '' )
				: ( function_exists( 'admin_url' ) ? admin_url( 'plugins.php' ) : '' ) )
			: '';
		$plugins_open                      = '' !== $plugins_url ? '<a href="' . esc_url( $plugins_url ) . '">' : '';
		$plugins_close                     = '' !== $plugins_url ? '</a>' : '';
		$message_html                      = match ( count( $active ) ) {
			0 => \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
				/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
				__( 'Booster could not verify the list of active WordPress plugins, so package changes and deployments are paused. Repair the site active plugins option or %1$sdeactivate%2$s Booster to continue.', 'ran-booster' ),
				'' !== $plugins_url ? $plugins_url : null,
				true,
				false
			),
			1 => sprintf(
				/* translators: 1: conflicting plugin name; 2: opening link tag to WordPress Plugins, or nothing; 3: closing link tag, or nothing. */
				esc_html__( '%1$s and Booster are both active. Booster has paused package changes and deployments while %1$s is active. %2$sDeactivate%3$s either %1$s or Booster to continue.', 'ran-booster' ),
				esc_html( array_values( $active )[0] ),
				$plugins_open,
				$plugins_close
			),
			default => sprintf(
				/* translators: 1: comma-separated list of active conflicting plugin names; 2: opening link tag to WordPress Plugins, or nothing; 3: closing link tag, or nothing. */
				esc_html__( 'Conflicting deployment plugins (%1$s) are active alongside Booster. Booster has paused package changes and deployments while they remain active. %2$sDeactivate%3$s the conflicting plugins or deactivate Booster to continue.', 'ran-booster' ),
				esc_html( implode( ', ', array_values( $active ) ) ),
				$plugins_open,
				$plugins_close
			),
		};

		\RAN\Admin\Component\AdminNotice::print(
			'warning',
			'<p>' . wp_kses( $message_html, array( 'a' => array( 'href' => true ) ) ) . '</p>',
			array(
				'title'      => __( 'Booster package changes and deployments are paused', 'ran-booster' ),
				'attributes' => array( 'data-ran-booster-coexistence-notice' => true ),
			)
		);
	}

	/**
	 * Register Booster's WordPress Admin menu, active visible provider submenus, and tab-backed submenu highlighting.
	 *
	 * @return void
	 */
	public function admin_menu() {
		add_menu_page( $this->get_name(), $this->get_name(), 'manage_options', 'ran-booster', '', $this->get_menu_icon() );
		add_submenu_page( 'ran-booster', $this->get_name(), __( 'Overview', 'ran-booster' ), 'manage_options', 'ran-booster', $this->service_callback( 'RAN\Dashboard', 'get_index' ) );
		$plugins_create_hook = add_submenu_page( 'ran-booster', __( 'Install Plugin', 'ran-booster' ), __( 'Install Plugin', 'ran-booster' ), 'manage_options', 'ran-booster-plugins-create', $this->service_callback( 'RAN\Dashboard', 'get_plugins_create' ) );
		if ( is_string( $plugins_create_hook ) && '' !== $plugins_create_hook ) {
			add_action(
				'load-' . $plugins_create_hook,
				function (): void {
					$this->service( 'RAN\Dashboard' )->refresh_install_update_record( 'plugin' );
				}
			);
		}
		add_submenu_page( 'ran-booster', __( 'Managed Plugins', 'ran-booster' ), __( 'Plugins', 'ran-booster' ), 'manage_options', 'ran-booster-plugins', $this->service_callback( 'RAN\Dashboard', 'get_plugins' ) );
		$themes_create_hook = add_submenu_page( 'ran-booster', __( 'Install Theme', 'ran-booster' ), __( 'Install Theme', 'ran-booster' ), 'manage_options', 'ran-booster-themes-create', $this->service_callback( 'RAN\Dashboard', 'get_themes_create' ) );
		if ( is_string( $themes_create_hook ) && '' !== $themes_create_hook ) {
			add_action(
				'load-' . $themes_create_hook,
				function (): void {
					$this->service( 'RAN\Dashboard' )->refresh_install_update_record( 'theme' );
				}
			);
		}
		add_submenu_page( 'ran-booster', __( 'Managed Themes', 'ran-booster' ), __( 'Themes', 'ran-booster' ), 'manage_options', 'ran-booster-themes', $this->service_callback( 'RAN\Dashboard', 'get_themes' ) );
		$tab_submenus = array(
			'troubleshooting' => 'admin.php?page=ran-booster&tab=troubleshooting',
		);
		foreach ( $this->visible_provider_tabs() as $tab ) {
			$tab_key                  = $tab->get_key();
			$tab_label                = $tab->get_label();
			$menu_slug                = 'admin.php?page=ran-booster&tab=' . rawurlencode( $tab_key );
			$tab_submenus[ $tab_key ] = $menu_slug;
			add_submenu_page( 'ran-booster', $tab_label, esc_html( $tab_label ), 'manage_options', $menu_slug );
		}
		add_submenu_page( 'ran-booster', __( 'Transporter', 'ran-booster' ), __( 'Transporter', 'ran-booster' ), 'manage_options', 'ran-booster-transporter', $this->service_callback( 'RAN\Dashboard', 'get_transporter' ) );
		add_submenu_page( 'ran-booster', __( 'Extensions', 'ran-booster' ), __( 'Extensions', 'ran-booster' ), 'manage_options', 'ran-booster-extensions', fn () => $this->extensions_controller()->render_page() );
		add_submenu_page( 'ran-booster', __( 'Settings', 'ran-booster' ), __( 'Settings', 'ran-booster' ), 'manage_options', 'ran-booster-settings', $this->service_callback( 'RAN\Dashboard', 'get_settings' ) );
		add_submenu_page( 'ran-booster', __( 'Troubleshooting', 'ran-booster' ), __( 'Troubleshooting', 'ran-booster' ), 'manage_options', $tab_submenus['troubleshooting'] );
		add_filter(
			'submenu_file',
			static function ( $submenu_file ) use ( $tab_submenus ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu selection does not authorize an action.
				$page = $_GET['page'] ?? null;
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Match the existing allowlisted tab normalization for menu selection only.
				$tab = $_GET['tab'] ?? null;
				if ( 'ran-booster' !== $page || ! is_string( $tab ) ) {
					return $submenu_file;
				}
				return $tab_submenus[ strtolower( trim( wp_unslash( $tab ) ) ) ] ?? $submenu_file;
			}
		);
	}

	/**
	 * Resolve active, visible provider tabs using the same registry and GitHub visibility policy as Dashboard::tab_navigation().
	 *
	 * @return list<AdminTab>
	 */
	private function visible_provider_tabs(): array {
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			return array();
		}

		$admin_tabs = $this->optional_service( AdminTabRegistry::class );
		if ( ! $admin_tabs instanceof AdminTabRegistry ) {
			return array();
		}

		$visibility = $this->optional_service( GitHubVisibility::class );
		try {
			$hidden_key = $visibility instanceof GitHubVisibility ? $visibility->hidden_navigation_key() : null;
		} catch ( \Throwable ) {
			$hidden_key = null;
		}

		return array_values(
			array_filter(
				$admin_tabs->all(),
				static fn ( AdminTab $tab ): bool => $tab->is_provider() && $hidden_key !== $tab->get_key()
			)
		);
	}

	private function extensions_controller(): ExtensionsController {
		return new ExtensionsController( $this->container, $this->booster_path ?? '', $this->booster_url ?? '' );
	}

	/**
	 * Fixed first-party extension catalogue declarations, optionally skipping translation before init.
	 *
	 * @internal
	 * @return list<array<string, mixed>>
	 */
	public static function extension_declarations( bool $translated = true ): array {
		// Plugin load must not translate: the textdomain is only available from init.
		return array(
			array(
				'id'                      => 'ran-booster-bitbucket',
				'provider_code'           => 'bb',
				'provider_implementation' => 'RAN\\Booster\\Bitbucket\\BitbucketProvider',
				'name'                    => 'Bitbucket Cloud',
				'title'                   => 'RAN Booster for Bitbucket Cloud',
				'description'             => self::text( $translated, static fn (): string => __( 'Deploy from Bitbucket Cloud repositories.', 'ran-booster' ) ),
				'details'                 => '',
				'features'                => array(),
				'requirements'            => self::texts(
					$translated,
					static fn (): array => array(
						__( 'WordPress 7.0 or later and PHP 8.3 or later.', 'ran-booster' ),
						__( 'Manual Bitbucket webhook setup for Push-to-Deploy.', 'ran-booster' ),
					)
				),
				'plugin'                  => 'ran-booster-bitbucket/ran-booster-bitbucket.php',
				'image'                   => 'bitbucket-cloud.svg',
				'availability'            => self::text( $translated, static fn (): string => __( 'Free', 'ran-booster' ) ),
				'required_apis'           => array(
					'RAN_BOOSTER_PROVIDER_API_VERSION' => 17,
					'RAN_BOOSTER_ADDON_API_VERSION'    => 18,
				),
				'release_version'         => '0.1.0-beta.24',
				'manual_install_url'      => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/releases/tag/v0.1.0-beta.24',
				'asset_url'               => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/releases/download/v0.1.0-beta.24/ran-booster-bitbucket-0.1.0-beta.24.zip',
				'asset_sha256'            => 'dcf0621e7299d1a05738a01a28fe62830bae877cc0d61b1def9443640ea71626',
				'changelog'               => array(
					array(
						'version' => '0.1.0-beta.24',
						'date'    => '2026-12-30',
						'changes' => self::texts(
							$translated,
							static fn (): array => array(
								__( 'Adopt Provider API 17, the Bitbucket SDK, token authentication, and Bitbucket Cloud releases.', 'ran-booster' ),
								__( 'Link the paused compatibility notice directly to Booster help.', 'ran-booster' ),
							)
						),
					),
				),
				'changelog_url'           => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/blob/main/CHANGELOG.md',
				'repository'              => 'RocketsAreNostalgic/ran-booster-bitbucket',
				'repository_id'           => '1312284489',
				'canonical_update_uri'    => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket',
				'docs_url'                => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket#readme',
				'support_url'             => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues',
			),
			array(
				'id'                   => 'ran-booster-wp-pusher-migrator',
				'name'                 => 'WP Pusher Migrator',
				'title'                => 'RAN Booster Migrator for WP Pusher',
				'description'          => self::text( $translated, static fn (): string => __( 'Move WP Pusher packages into Booster without reinstalling.', 'ran-booster' ) ),
				'details'              => self::text( $translated, static fn (): string => __( 'Connected packages start with deployments disabled.', 'ran-booster' ) ),
				'features'             => self::texts(
					$translated,
					static fn (): array => array(
						__( 'Migrator reads retained WP Pusher entries without modifying or deleting them, so switching back remains safe until you uninstall WP Pusher through WordPress.', 'ran-booster' ),
					)
				),
				'requirements'         => self::texts(
					$translated,
					static fn (): array => array(
						__( 'WordPress 7.0 or later and PHP 8.3 or later.', 'ran-booster' ),
						__( 'A single site with a supported WP Pusher installation that is inactive.', 'ran-booster' ),
						__( 'Existing Booster credentials for private repositories; GitLab packages are not supported.', 'ran-booster' ),
					)
				),
				'plugin'               => 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php',
				'settings_path'        => 'admin.php?page=ran-booster-transporter#ran-booster-portability-wp-pusher',
				'image'                => 'wp-pusher-migrator.svg',
				'availability'         => self::text( $translated, static fn (): string => __( 'Free', 'ran-booster' ) ),
				'required_apis'        => array(
					'RAN_BOOSTER_PORTABILITY_API_VERSION' => 6,
					'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
				),
				'release_version'      => '0.1.0-beta.15',
				'manual_install_url'   => 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/releases/tag/v0.1.0-beta.15',
				'asset_url'            => 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/releases/download/v0.1.0-beta.15/ran-booster-wp-pusher-migrator-0.1.0-beta.15.zip',
				'asset_sha256'         => '7b409c634b33edc7fd9cada320cdb1aaf7142607fcb987c33511fbbfc0664dc1',
				'changelog'            => array(
					array(
						'version' => '0.1.0-beta.15',
						'date'    => '2026-12-28',
						'changes' => self::texts(
							$translated,
							static fn (): array => array(
								__( 'Breaking: adopt Portability API 6 with the read-only migration flow and compatibility guards.', 'ran-booster' ),
								__( 'Link the paused compatibility notice directly to Booster help.', 'ran-booster' ),
							)
						),
					),
				),
				'changelog_url'        => 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/blob/main/CHANGELOG.md',
				'repository'           => 'RocketsAreNostalgic/ran-booster-wp-pusher-migrator',
				'repository_id'        => '1316639618',
				'canonical_update_uri' => 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator',
				'docs_url'             => 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator#readme',
				'support_url'          => 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/issues',
			),
		);
	}

	/** @param \Closure(): string $translate */
	private static function text( bool $translated, \Closure $translate ): string {
		return $translated ? $translate() : '';
	}

	/**
	 * @param \Closure(): list<string> $translate
	 * @return list<string>
	 */
	private static function texts( bool $translated, \Closure $translate ): array {
		return $translated ? $translate() : array();
	}

	/** @return string */
	public function get_name() {
		return __( 'Booster', 'ran-booster' );
	}

	/**
	 * Filled three-ring menu mark; even-odd holes let WordPress recolor fills
	 * without filling the transparent centres.
	 */
	private function get_menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="36 36 440 440" width="20" height="20">'
			. '<path fill="#F2EFE5" fill-rule="evenodd" d="M42 256a214 214 0 1 0 428 0a214 214 0 1 0 -428 0M70 256a186 186 0 1 0 372 0a186 186 0 1 0 -372 0"/>'
			. '<path fill="#F2EFE5" fill-rule="evenodd" d="M112.833333 242.666667a156.5 156.5 0 1 0 313 0a156.5 156.5 0 1 0 -313 0M133.833333 242.666667a135.5 135.5 0 1 0 271 0a135.5 135.5 0 1 0 -271 0"/>'
			. '<path fill="#F2EFE5" fill-rule="evenodd" d="M183.666667 229.333333a99 99 0 1 0 198 0a99 99 0 1 0 -198 0M197.666667 229.333333a85 85 0 1 0 170 0a85 85 0 1 0 -170 0"/>'
			. '<circle cx="296" cy="216" r="42" fill="#F2EFE5"/></svg>';

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64 is required for this SVG data URI.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * Register the minimal read-only WordPress Dashboard status widget for administrators only (#2104).
	 */
	public function register_dashboard_widget(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! $this->add_dashboard_widget( 'ran_booster_dashboard_widget', __( 'RAN Booster', 'ran-booster' ), array( $this, 'render_dashboard_widget' ) ) ) {
			return;
		}
		if ( function_exists( 'wp_add_inline_style' ) ) {
			wp_add_inline_style( 'dashboard', $this->dashboard_widget_css() );
		}
	}

	/** Host seam for WordPress's `wp_add_dashboard_widget()` registration helper. */
	protected function add_dashboard_widget( string $widget_id, string $widget_name, callable $callback ): bool {
		if ( ! function_exists( 'wp_add_dashboard_widget' ) ) {
			return false;
		}
		wp_add_dashboard_widget( $widget_id, $widget_name, $callback );

		return true;
	}

	/**
	 * Render the strictly read-only WordPress Dashboard status widget from local state only.
	 */
	public function render_dashboard_widget(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$plugins            = $this->optional_service( \RAN\Storage\PluginRepository::class );
		$themes             = $this->optional_service( \RAN\Storage\ThemeRepository::class );
		$activity           = $this->optional_service( \RAN\Activity\ActivityStore::class );
		$webhook_state      = $this->optional_service( \RAN\Webhook\WebhookStateStore::class );
		$provider_tab_links = $this->optional_service( \RAN\Admin\ProviderTabLinks::class );
		$presenter          = new \RAN\Admin\OnboardingPresenter(
			provider_tab_links: $provider_tab_links instanceof \RAN\Admin\ProviderTabLinks ? $provider_tab_links : null
		);

		$payload    = $presenter->build_dashboard_widget(
			$plugins instanceof \RAN\Storage\PluginRepository ? $plugins : null,
			$themes instanceof \RAN\Storage\ThemeRepository ? $themes : null,
			$activity instanceof \RAN\Activity\ActivityStore ? $activity : null,
			$this->dashboard_widget_storage_summary(),
			$this->dashboard_widget_credential_expiry(),
			$webhook_state instanceof \RAN\Webhook\WebhookStateStore ? $webhook_state : null,
			$this->dashboard_widget_version()
		);
		$advisories = $this->dashboard_widget_advisories();
		if ( array() !== $advisories ) {
			foreach ( $advisories as $advisory ) {
				$severity            = \RAN\Advisories\AdvisorySeverity::from( $advisory['severity'] );
				$action_url          = is_string( $advisory['action_url'] ) && \RAN\Advisories\AdvisoryVerifier::is_valid_action_url( $advisory['action_url'] )
					? $advisory['action_url']
					: null;
				$action_label        = is_string( $advisory['action_label'] ) && '' !== trim( $advisory['action_label'] )
					? $advisory['action_label']
					: __( 'Read advisory', 'ran-booster' );
				$payload['alerts'][] = array(
					'id'             => 'advisory_' . $severity->value . '_' . $advisory['id'],
					'severity'       => \RAN\Advisories\AdvisorySeverity::Critical === $severity ? 'error' : 'warning',
					'message'        => $advisory['title'],
					'action_label'   => null !== $action_url ? $action_label : __( 'Review', 'ran-booster' ),
					'action_context' => null !== $action_url ? '' : __( 'security advisory in Booster Overview', 'ran-booster' ),
					'url'            => $action_url ?? $payload['overview_url'],
				);
			}
		}

		$presenter->render_dashboard_widget( $payload );
	}

	/**
	 * Scoped inline CSS for `#ran_booster_dashboard_widget`, keeping Booster's admin bundle off `index.php`.
	 */
	private function dashboard_widget_css(): string {
		return '#ran_booster_dashboard_widget{'
			. '.ran-booster-dash{container-type:inline-size;display:grid;gap:12px;color:#1d2327;&,*{box-sizing:border-box}ul,li{margin:0}ul{padding:0;list-style:none}h3{display:flex;align-items:center;gap:6px;margin:0 0 6px;font-size:13px;font-weight:600;color:#1d2327;svg{flex-shrink:0;color:#50575e}}.rbd-th,.rbd-at,.rbd-ao,.ran-booster-dash__empty,.rbd-ver{color:#50575e}.rbd-c.is-muted,.rbd-c.is-unknown,.rbd-ar,.rbd-sep{color:#646970}a:focus-visible{outline:2px solid var(--wp-admin-theme-color,#2271b1);outline-offset:2px;border-radius:2px;box-shadow:none}}'
			. '.ran-booster-dash__alert a,a.rbd-ap,.ran-booster-dash__footer a{display:inline-flex;align-items:center;min-block-size:24px;color:#135e96}'
			. '.ran-booster-dash__alerts ul{display:grid;gap:6px}'
			. '.ran-booster-dash__alert{display:flex;align-items:flex-start;gap:8px;padding:7px 10px;border:1px solid transparent;border-inline-start-width:4px;border-radius:4px;svg{flex-shrink:0;margin-block-start:3px}.rbd-ab{flex:1;min-inline-size:0;display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:baseline;gap:2px 10px;font-size:12.5px;line-height:1.4;&>span{min-inline-size:0;overflow-wrap:anywhere}}a{gap:3px;white-space:nowrap;flex-shrink:0;font-weight:600;&:hover{color:#0a4b78}}}'
			. '.ran-booster-dash__alert--warning{border-color:#e6d59b;border-inline-start-color:#dba617;background:#fcf9e8;svg{color:#8a5c00}}'
			. '.ran-booster-dash__alert--error{border-color:#e6b3b3;border-inline-start-color:#b32d2e;background:#fcf0f1;svg{color:#b32d2e}}'
			. '.ran-booster-dash__alert--info{border-color:#c5d9ed;border-inline-start-color:#2271b1;background:#f0f6fc;svg{color:#135e96}}'
			. '@container (max-width:260px){.ran-booster-dash__alert .rbd-ab{display:flex;flex-wrap:wrap;justify-content:space-between}.ran-booster-dash__alert a{white-space:normal}}'
			. '.ran-booster-dash__tiles{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;a{display:flex;flex-direction:column;justify-content:space-between;gap:6px;min-block-size:44px;padding:9px 11px;border:1px solid #dbdbdb;border-radius:4px;background:#fff;color:#1d2327;text-decoration:none;&:hover{border-color:#2271b1;background:#f6f7f7}}.rbd-th{display:flex;align-items:center;gap:6px;font-size:12.5px;font-weight:600;svg{flex-shrink:0;color:#10364e}}.rbd-tf{display:flex;align-items:baseline;justify-content:space-between;gap:6px}.rbd-c{font-size:22px;font-weight:600;line-height:1.15;font-variant-numeric:tabular-nums;color:#10364e;&.is-unknown{font-size:14px}}.rbd-ar:dir(rtl){transform:scaleX(-1)}}'
			. '@container (max-width:240px){.ran-booster-dash__tiles{grid-template-columns:1fr}}'
			. '.ran-booster-dash__activity{display:grid;gap:6px;li{display:flex;flex-direction:column;gap:4px;padding:7px 9px;border:1px solid #dbdbdb;border-inline-start:4px solid #c3c4c7;border-radius:4px;background:#fff;&[data-ran-booster-activity-tone="ok"]{border-inline-start-color:#007c1d}&[data-ran-booster-activity-tone="error"]{border-inline-start-color:#b32d2e}&[data-ran-booster-activity-tone="warning"]{border-inline-start-color:#8a5c00}}.rbd-ah{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:8px}.rbd-at{font-size:11.5px}.rbd-am{display:flex;flex-wrap:wrap;align-items:center;gap:2px 8px;font-size:12.5px;line-height:1.35}.rbd-at,.rbd-am,.rbd-ap,.rbd-ao{min-inline-size:0;overflow-wrap:anywhere}.rbd-ap{font-weight:600}.rbd-ao{display:inline-flex;align-items:center;gap:4px;svg{flex-shrink:0;color:#50575e}}}'
			. '.ran-wp-ui-badge{display:inline-block;max-inline-size:100%;padding:2px 7px;border-radius:8px;font-size:11.5px;font-weight:500;line-height:1.35;white-space:nowrap;&.is-stable-intent{background:#c2f8ca;color:#002900}&.is-high-intent{background:#fae5e1;color:#470000}&.is-medium-intent{background:#fde6be;color:#2e1900}&.is-informational-intent{background:#deebfa;color:#001b4f}&.is-none-intent{background:#fff;border:1px solid #c3c4c7;color:#1e1e1e}}'
			. '.ran-booster-dash__empty{margin:0;padding:10px 12px;border:1px dashed #c3c4c7;border-radius:4px;background:#f6f7f7;font-size:12.5px;line-height:1.45;a{color:#135e96;font-weight:600}}'
			. '.ran-booster-dash__footer{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px 12px;margin:0 -12px -12px;padding:8px 12px;background:#f6f7f7;border-top:1px solid #dbdbdb;font-size:12px;nav{display:inline-flex;flex-wrap:wrap;align-items:center;gap:6px}a{text-decoration:none;&:hover,&:focus-visible{color:#0a4b78;text-decoration:underline}}.rbd-ver{font-variant-numeric:tabular-nums}}'
			. '.inside,.ran-booster-dash,.ran-booster-dash__footer{border-end-start-radius:inherit;border-end-end-radius:inherit}'
			. '@media (forced-colors:active){.ran-booster-dash__tiles .rbd-th svg{color:LinkText}.ran-booster-dash h3 svg,.ran-booster-dash__alert svg,.ran-booster-dash__activity .rbd-ao svg{color:CanvasText}.ran-wp-ui-badge{border:1px solid CanvasText}.ran-booster-dash__alert{border-color:CanvasText;border-inline-start-color:Highlight;background:Canvas;color:CanvasText}.ran-booster-dash__activity li[data-ran-booster-activity-tone]:not([data-ran-booster-activity-tone="neutral"]){border-inline-start-color:Highlight}}'
			. '}';
	}

	/**
	 * Register Booster's exception-only direct Site Health checks independently.
	 *
	 * Strictly read-only: registers credential storage site-origin mismatch and unavailable managed package
	 * checks only when their respective conditions are active so healthy sites see zero Site Health noise.
	 *
	 * @param mixed $tests WordPress Site Health test registry.
	 * @return mixed
	 */
	public function register_site_health_tests( mixed $tests ): mixed {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$provisioner = $this->optional_service( \RAN\Secrets\SecretsStorageProvisioner::class );
		if ( $provisioner instanceof \RAN\Secrets\SecretsStorageProvisioner && $provisioner->has_site_origin_mismatch() ) {
			$tests['direct']                                    = is_array( $tests['direct'] ?? null ) ? $tests['direct'] : array();
			$tests['direct']['ran_booster_storage_site_origin'] = array(
				'label' => __( 'RAN Booster credential storage', 'ran-booster' ),
				'test'  => array( $this, 'site_health_storage_site_origin_test' ),
			);
		}
		$unavailable = $this->unavailable_managed_package_counts();
		if ( $unavailable['plugins'] > 0 || $unavailable['themes'] > 0 ) {
			$tests['direct']                                     = is_array( $tests['direct'] ?? null ) ? $tests['direct'] : array();
			$tests['direct']['ran_booster_unavailable_packages'] = array(
				'label' => __( 'RAN Booster managed packages', 'ran-booster' ),
				'test'  => array( $this, 'site_health_unavailable_packages_test' ),
			);
		}

		return $tests;
	}

	/**
	 * Run Booster's direct Site Health check for credential storage initialized by another site address.
	 *
	 * @return array{label: string, status: 'good'|'recommended', badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	public function site_health_storage_site_origin_test(): array {
		$provisioner = $this->optional_service( \RAN\Secrets\SecretsStorageProvisioner::class );
		$mismatch    = $provisioner instanceof \RAN\Secrets\SecretsStorageProvisioner && $provisioner->has_site_origin_mismatch();
		$copy        = \RAN\Admin\SecretsStorageSetupPresenter::site_origin_warning_copy();
		$actions     = $mismatch && current_user_can( 'manage_options' )
			? '<p><a href="' . esc_url( \RAN\Admin\AdminRoutes::admin_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' ) ) . '">' . esc_html__( 'Review secure credential storage', 'ran-booster' ) . '</a></p>'
			: '';

		return array(
			'label'       => $mismatch ? __( 'RAN Booster credential storage is recorded for another site address', 'ran-booster' ) : __( 'RAN Booster credential storage matches this site address', 'ran-booster' ),
			'status'      => $mismatch ? 'recommended' : 'good',
			'badge'       => array(
				'label' => __( 'Security', 'ran-booster' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $mismatch ? $copy['title'] . '. ' . $copy['body'] : __( 'Credential storage is associated with this site address.', 'ran-booster' ) ) . '</p>',
			'actions'     => $actions,
			'test'        => 'ran_booster_storage_site_origin',
		);
	}

	/**
	 * Run Booster's direct Site Health check for managed plugins or themes that WordPress cannot load.
	 *
	 * @return array{label: string, status: 'good'|'recommended', badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	public function site_health_unavailable_packages_test(): array {
		$counts      = $this->unavailable_managed_package_counts();
		$has_plugins = $counts['plugins'] > 0;
		$has_themes  = $counts['themes'] > 0;
		$has_issues  = $has_plugins || $has_themes;
		$links       = array();
		if ( current_user_can( 'manage_options' ) ) {
			if ( $has_plugins && current_user_can( 'update_plugins' ) ) {
				$links[] = '<p><a href="' . esc_url( \RAN\Admin\AdminRoutes::admin_url( 'admin.php?page=ran-booster-plugins' ) ) . '">' . esc_html__( 'Review managed plugins in RAN Booster', 'ran-booster' ) . '</a></p>';
			}
			if ( $has_themes && current_user_can( 'update_themes' ) ) {
				$links[] = '<p><a href="' . esc_url( \RAN\Admin\AdminRoutes::admin_url( 'admin.php?page=ran-booster-themes' ) ) . '">' . esc_html__( 'Review managed themes in RAN Booster', 'ran-booster' ) . '</a></p>';
			}
		}
		if ( $has_plugins && $has_themes ) {
			/* translators: %d: number of recorded managed plugins. */
			$plugin_phrase = sprintf( _n( '%d managed plugin', '%d managed plugins', $counts['plugins'], 'ran-booster' ), $counts['plugins'] );
			/* translators: %d: number of recorded managed themes. */
			$theme_phrase = sprintf( _n( '%d managed theme', '%d managed themes', $counts['themes'], 'ran-booster' ), $counts['themes'] );
			/* translators: 1: unavailable plugin count phrase, 2: unavailable theme count phrase. */
			$label = sprintf( __( 'RAN Booster cannot load %1$s and %2$s', 'ran-booster' ), $plugin_phrase, $theme_phrase );
		} elseif ( $has_plugins ) {
			/* translators: %d: number of missing or unreadable managed plugins. */
			$label = sprintf( _n( '%d RAN Booster managed plugin is missing or unreadable', '%d RAN Booster managed plugins are missing or unreadable', $counts['plugins'], 'ran-booster' ), $counts['plugins'] );
		} elseif ( $has_themes ) {
			/* translators: %d: number of missing or unreadable managed themes. */
			$label = sprintf( _n( '%d RAN Booster managed theme is missing or unreadable', '%d RAN Booster managed themes are missing or unreadable', $counts['themes'], 'ran-booster' ), $counts['themes'] );
		} else {
			$label = __( 'All RAN Booster managed packages are readable', 'ran-booster' );
		}

		return array(
			'label'       => $label,
			'status'      => $has_issues ? 'recommended' : 'good',
			'badge'       => array(
				'label' => __( 'Security', 'ran-booster' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $has_issues ? __( 'One or more managed packages tracked by RAN Booster are missing or unreadable and cannot receive updates until reviewed or recovered.', 'ran-booster' ) : __( 'All managed plugins and themes tracked by RAN Booster are present and readable by WordPress.', 'ran-booster' ) ) . '</p>',
			'actions'     => implode( '', $links ),
			'test'        => 'ran_booster_unavailable_packages',
		);
	}

	/**
	 * Count managed plugin and theme records whose WordPress targets are missing or unreadable.
	 *
	 * @return array{plugins: int, themes: int}
	 */
	private function unavailable_managed_package_counts(): array {
		$counts = array(
			'plugins' => 0,
			'themes'  => 0,
		);
		foreach ( array( array( 'plugins', \RAN\Storage\PluginRepository::class ), array( 'themes', \RAN\Storage\ThemeRepository::class ) ) as list( $key, $service_class ) ) {
			$repo = $this->optional_service( $service_class );
			if ( ! $repo instanceof \RAN\Storage\AbstractPackageRepository ) {
				continue;
			}
			try {
				$counts[ $key ] = count( $repo->unavailable_managed_records() );
			} catch ( \Throwable ) {
				$counts[ $key ] = 0;
			}
		}

		return $counts;
	}

	/**
	 * Read local secure-storage availability codes without filesystem write probes or path disclosure.
	 *
	 * @return array{status: string, reason_code: string}|null
	 */
	private function dashboard_widget_storage_summary(): ?array {
		$provisioner = $this->optional_service( \RAN\Secrets\SecretsStorageProvisioner::class );
		if ( ! $provisioner instanceof \RAN\Secrets\SecretsStorageProvisioner ) {
			return null;
		}
		try {
			$result = $provisioner->status();

			return array(
				'status'      => $result->status(),
				'reason_code' => $result->code(),
			);
		} catch ( \Throwable ) {
			return array(
				'status'      => 'unavailable',
				'reason_code' => 'storage_status_unavailable',
			);
		}
	}

	/**
	 * Read local credential expiry reminders captured for this request without contacting providers.
	 *
	 * @return array{status:string,total:?int,items:list<array{provider:string,provider_label:string,label:string,badge_label:string,stage:string,effective_expires_at:string,source:string,observed_at:?string,url:string}>}|null
	 */
	private function dashboard_widget_credential_expiry(): ?array {
		$notice = $this->optional_service( \RAN\Admin\CredentialExpiryNotice::class );
		if ( ! $notice instanceof \RAN\Admin\CredentialExpiryNotice ) {
			return null;
		}
		try {
			$summary = $notice->overview_summary();
			if ( 'unknown' === $summary['status'] ) {
				$notice->should_render();
				$summary = $notice->overview_summary();
			}

			return $summary;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Read cached local security advisories for the Dashboard status widget without network calls.
	 *
	 * @return list<array{id: string, severity: 'critical'|'warning'|'notice', title: string, summary: string, action_label: ?string, action_url: ?string, targets: array{booster?: string, php?: string, wp?: string}}>
	 */
	private function dashboard_widget_advisories(): array {
		$service = $this->optional_service( \RAN\Advisories\AdvisoryService::class );
		if ( ! $service instanceof \RAN\Advisories\AdvisoryService ) {
			return array();
		}
		try {
			return $service->active_advisories( 'dashboard_widget' );
		} catch ( \Throwable ) {
			return array();
		}
	}

	/** Read Booster's declared Version header for the dashboard widget footer strip. */
	private function dashboard_widget_version(): string {
		if ( ! function_exists( 'get_file_data' ) ) {
			return '';
		}
		$plugin_file = trailingslashit( $this->booster_path ?? dirname( __DIR__ ) ) . 'ran-booster.php';
		if ( ! is_readable( $plugin_file ) ) {
			return '';
		}
		$headers = get_file_data( $plugin_file, array( 'version' => 'Version' ), 'plugin' );

		return is_string( $headers['version'] ?? null ) ? trim( $headers['version'] ) : '';
	}

	private function optional_service( string $alias ): ?object {
		try {
			$resolved = $this->service( $alias );

			return is_object( $resolved ) ? $resolved : null;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Register row links for the native Plugins screen only, so other admin
	 * screens and AJAX requests read no inventory or plugin headers (#959).
	 * Its live installed-plugin search renders the same rows over AJAX.
	 *
	 * @return void
	 */
	public function register_plugin_action_links() {
		add_action( 'load-plugins.php', array( $this, 'prepare_plugin_action_links' ) );
		add_action( 'wp_ajax_search-plugins', array( $this, 'prepare_plugin_action_links' ), 0 );
	}

	/** @return void */
	public function prepare_plugin_action_links() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$this->plugin_row_state = null;
		add_filter( is_multisite() ? 'network_admin_plugin_action_links' : 'plugin_action_links', array( $this, 'filter_plugin_action_links' ), 10, 4 );
		add_filter( 'plugin_auto_update_setting_html', array( $this, 'filter_plugin_auto_update_setting_html' ), 10, 2 );
	}

	/**
	 * Register action links for the native Themes screen only, so other admin
	 * screens and AJAX requests read no inventory or theme headers (#892).
	 */
	public function register_theme_action_links(): void {
		add_action( 'load-themes.php', array( $this, 'prepare_theme_action_links' ) );
	}

	public function prepare_theme_action_links(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$this->theme_row_state = null;
		if ( is_multisite() ) {
			add_filter( 'theme_action_links', array( $this, 'filter_theme_action_links' ), 10, 3 );
			add_filter( 'theme_auto_update_setting_html', array( $this, 'filter_theme_auto_update_setting_html' ), 10, 2 );
			return;
		}
		add_filter( 'wp_prepare_themes_for_js', array( $this, 'filter_prepared_themes_for_js' ) );
		add_filter( 'theme_auto_update_setting_template', array( $this, 'filter_theme_auto_update_setting_template' ) );
	}

	/**
	 * Add native Plugins row links for Booster Core, active listed extensions, and managed/connectable plugins.
	 *
	 * @param mixed $links       Row links from WordPress or other plugins.
	 * @param mixed $plugin_file Plugin basename.
	 * @param mixed $plugin_data Installed plugin headers.
	 * @param mixed $context     Plugins screen status view.
	 * @return mixed
	 */
	public function filter_plugin_action_links( $links, $plugin_file = '', $plugin_data = array(), $context = '' ) {
		if ( ! is_array( $links ) || ! is_string( $plugin_file ) || in_array( $context, array( 'mustuse', 'dropins' ), true ) ) {
			return $links;
		}
		$own_file = plugin_basename( $this->booster_path . 'ran-booster.php' );
		if ( $own_file === $plugin_file || PackageMutationGuard::is_booster_plugin_file( $plugin_file ) ) {
			if ( ! is_multisite() ) {
				$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=ran-booster-transporter#ran-booster-portability-export' ) ) . '">' . esc_html__( 'Export settings before deleting', 'ran-booster' ) . '</a>';
			}
			return $links;
		}
		$extension = self::listed_extension_for_plugin( $plugin_file );
		if ( null !== $extension ) {
			$canonical_file = is_string( $extension['plugin'] ?? null ) ? $extension['plugin'] : $plugin_file;
			$settings_link  = $this->extension_settings_action_link( $extension, $canonical_file );
			if ( null !== $settings_link && ! isset( $links['settings'] ) ) {
				$links = array( 'settings' => $settings_link ) + $links;
			}
			return $links;
		}
		if ( PackageMutationGuard::is_protected_plugin_identifier( $plugin_file ) ) {
			return $links;
		}
		$this->plugin_row_state ??= $this->package_row_state( 'plugin' );
		$update_uri               = is_array( $plugin_data ) && is_string( $plugin_data['UpdateURI'] ?? null ) ? $plugin_data['UpdateURI'] : '';
		$installed_version        = is_array( $plugin_data ) && is_string( $plugin_data['Version'] ?? null ) ? $plugin_data['Version'] : null;
		$link                     = $this->package_action_link( 'plugin', $plugin_file, $update_uri, $installed_version, $this->plugin_row_state );
		if ( null !== $link ) {
			$links[] = $link;
		}

		return $links;
	}

	/**
	 * Match one plugin basename against Core's authoritative fixed extension catalogue.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function listed_extension_for_plugin( string $plugin_file ): ?array {
		$normalized = trim( str_replace( '\\', '/', $plugin_file ) );
		foreach ( self::extension_declarations( false ) as $extension ) {
			$declared = $extension['plugin'] ?? null;
			if ( is_string( $declared ) && trim( str_replace( '\\', '/', $declared ) ) === $normalized ) {
				return $extension;
			}
		}

		return null;
	}

	/**
	 * Build a capability- and activation-gated Settings row action link for a listed Booster extension.
	 *
	 * @param array<string, mixed> $extension
	 */
	private function extension_settings_action_link( array $extension, string $plugin_file ): ?string {
		$is_multisite = is_multisite();
		if ( ! current_user_can( 'manage_options' )
			|| ( $is_multisite && ! current_user_can( 'manage_network_options' ) )
			|| ! self::is_extension_plugin_active( $plugin_file ) ) {
			return null;
		}
		$path = $this->extension_settings_path( $extension );
		if ( null === $path ) {
			return null;
		}
		$url        = $is_multisite ? network_admin_url( $path ) : admin_url( $path );
		$title      = is_string( $extension['title'] ?? null ) && '' !== trim( $extension['title'] )
			? trim( $extension['title'] )
			: ( is_string( $extension['name'] ?? null ) ? trim( $extension['name'] ) : '' );
		$label_attr = '' !== $title
			/* translators: %s: Booster extension plugin name. */
			? ' aria-label="' . esc_attr( sprintf( __( 'Settings for %s', 'ran-booster' ), $title ) ) . '"'
			: '';

		return '<a href="' . esc_url( $url ) . '"' . $label_attr . '>' . esc_html__( 'Settings', 'ran-booster' ) . '</a>';
	}

	/**
	 * Resolve the relative wp-admin path for a listed Booster extension's owning Booster page.
	 *
	 * @param array<string, mixed> $extension
	 */
	private function extension_settings_path( array $extension ): ?string {
		$provider_code = is_string( $extension['provider_code'] ?? null ) ? trim( $extension['provider_code'] ) : '';
		if ( '' !== $provider_code ) {
			return $this->provider_tab_available( $provider_code )
				? 'admin.php?page=ran-booster&tab=' . rawurlencode( $provider_code )
				: null;
		}
		$settings_path = is_string( $extension['settings_path'] ?? null ) ? trim( $extension['settings_path'] ) : '';
		if ( '' !== $settings_path ) {
			return $settings_path;
		}
		$extension_id = is_string( $extension['id'] ?? null ) ? trim( $extension['id'] ) : '';
		$add_ons      = '' !== $extension_id ? $this->optional_service( AdminAddOnRegistry::class ) : null;
		if ( $add_ons instanceof AdminAddOnRegistry ) {
			foreach ( $add_ons->all() as $tab ) {
				if ( $tab->add_on_slug() === $extension_id ) {
					return 'admin.php?page=ran-booster&tab=' . rawurlencode( $tab->key() );
				}
			}
		}

		return null;
	}

	/** Report whether a provider extension's Booster tab is registered and reachable without storage reads. */
	private function provider_tab_available( string $provider_code ): bool {
		$links = $this->optional_service( ProviderTabLinks::class );
		if ( $links instanceof ProviderTabLinks ) {
			return $links->available( $provider_code );
		}
		$tabs = $this->optional_service( AdminTabRegistry::class );

		return $tabs instanceof AdminTabRegistry && null !== $tabs->find( $provider_code );
	}

	/** Report whether a listed extension plugin is active in the current single-site or network Plugins scope. */
	private static function is_extension_plugin_active( string $plugin_file ): bool {
		if ( is_multisite() ) {
			return ( function_exists( __NAMESPACE__ . '\\is_plugin_active_for_network' ) || function_exists( 'is_plugin_active_for_network' ) )
				&& is_plugin_active_for_network( $plugin_file );
		}

		return ( function_exists( __NAMESPACE__ . '\\is_plugin_active' ) || function_exists( 'is_plugin_active' ) )
			&& is_plugin_active( $plugin_file );
	}

	/**
	 * Replace WordPress's auto-update column for Booster-managed plugins with
	 * Booster's own updates mode linked to the package settings page (#1507).
	 *
	 * @param mixed $html        Auto-update column HTML from WordPress or other plugins.
	 * @param mixed $plugin_file Plugin basename.
	 * @return mixed
	 */
	public function filter_plugin_auto_update_setting_html( mixed $html, mixed $plugin_file = '' ): mixed {
		if ( ! is_string( $plugin_file ) || '' === $plugin_file ) {
			return $html;
		}
		$own_file = plugin_basename( ( $this->booster_path ?? '' ) . 'ran-booster.php' );
		if ( $own_file === $plugin_file || PackageMutationGuard::is_protected_plugin_identifier( $plugin_file ) ) {
			return $html;
		}
		$this->plugin_row_state ??= $this->package_row_state( 'plugin' );
		if ( null === $this->plugin_row_state['managed'] || ! isset( $this->plugin_row_state['managed'][ $plugin_file ] ) ) {
			return $html;
		}

		return $this->managed_package_auto_update_link( 'plugin', $plugin_file, $this->plugin_row_state['managed'][ $plugin_file ] );
	}

	/**
	 * Add "Manage with Booster" or "Connect to Booster" links inside WordPress's
	 * single-site Themes screen details payload (#892).
	 *
	 * @param mixed $prepared_themes Themes prepared for themes.php JavaScript.
	 * @return mixed
	 */
	public function filter_prepared_themes_for_js( $prepared_themes ) {
		if ( ! is_array( $prepared_themes ) || array() === $prepared_themes ) {
			return $prepared_themes;
		}
		$this->theme_row_state ??= $this->package_row_state( 'theme' );
		if ( null === $this->theme_row_state['managed'] ) {
			return $prepared_themes;
		}
		$installed_themes = null;
		foreach ( $prepared_themes as $key => $theme_data ) {
			if ( ! is_array( $theme_data ) ) {
				continue;
			}
			$stylesheet = is_string( $theme_data['id'] ?? null )
				? $theme_data['id']
				: ( is_string( $key ) ? $key : '' );
			if ( '' === $stylesheet ) {
				continue;
			}
			$link = null;
			if ( isset( $this->theme_row_state['managed'][ $stylesheet ] ) ) {
				$package = $this->theme_row_state['managed'][ $stylesheet ];
				$link    = $this->package_action_link( 'theme', $stylesheet, '', null, $this->theme_row_state );

				$prepared_themes[ $key ]['ranBoosterAutoUpdate'] = array(
					'url'   => esc_url_raw( $this->managed_package_settings_url( 'theme', $stylesheet, $package ) ),
					'label' => $this->managed_package_auto_update_label( $package ),
				);
			} elseif ( null !== $this->theme_row_state['eligibility']
				&& \RAN\PackageConnectionEligibility::is_supported_theme_stylesheet( $stylesheet ) ) {
				$installed_themes ??= wp_get_themes();
				$wp_theme           = $installed_themes[ $stylesheet ] ?? null;
				if ( $wp_theme instanceof \WP_Theme && $wp_theme->exists() && false === $wp_theme->errors() ) {
					$raw_update_uri    = $wp_theme->get( 'UpdateURI' );
					$raw_version       = $wp_theme->get( 'Version' );
					$update_uri        = is_string( $raw_update_uri ) ? $raw_update_uri : '';
					$installed_version = is_string( $raw_version ) ? $raw_version : null;
					$link              = $this->package_action_link( 'theme', $stylesheet, $update_uri, $installed_version, $this->theme_row_state );
				}
			}
			if ( null !== $link ) {
				$description                            = is_string( $theme_data['description'] ?? null ) ? $theme_data['description'] : '';
				$prefix                                 = '' !== trim( $description ) ? $description . '<br>' : '';
				$prepared_themes[ $key ]['description'] = $prefix . '<span class="ran-booster-theme-action">' . $link . '</span>';
			}
		}

		return $prepared_themes;
	}

	/**
	 * Replace WordPress's single-site Theme Details auto-update template for
	 * Booster-managed themes using HTML-escaped Backbone interpolation (#1507).
	 *
	 * @param mixed $template JavaScript template from WordPress.
	 * @return mixed
	 */
	public function filter_theme_auto_update_setting_template( mixed $template ): mixed {
		if ( ! is_string( $template ) ) {
			return $template;
		}

		return '<# if ( data.ranBoosterAutoUpdate ) { #>'
			. '<div class="theme-autoupdate"><a href="{{ data.ranBoosterAutoUpdate.url }}">{{ data.ranBoosterAutoUpdate.label }}</a></div>'
			. '<# } else { #>'
			. $template
			. '<# } #>';
	}

	/**
	 * Add "Manage with Booster" or "Connect to Booster" row links on Multisite's
	 * Themes list table (#892).
	 *
	 * @param mixed $links   Row links from WordPress or other plugins.
	 * @param mixed $theme   WP_Theme object for the current row.
	 * @param mixed $context Themes screen status view.
	 * @return mixed
	 */
	public function filter_theme_action_links( $links, $theme = null, $context = '' ) {
		if ( ! is_array( $links ) || ! $theme instanceof \WP_Theme || 'broken' === $context ) {
			return $links;
		}
		$stylesheet              = $theme->get_stylesheet();
		$this->theme_row_state ??= $this->package_row_state( 'theme' );
		if ( null === $this->theme_row_state['managed'] ) {
			return $links;
		}
		if ( ! isset( $this->theme_row_state['managed'][ $stylesheet ] ) && ( ! $theme->exists() || false !== $theme->errors() ) ) {
			return $links;
		}
		$raw_update_uri    = $theme->get( 'UpdateURI' );
		$raw_version       = $theme->get( 'Version' );
		$update_uri        = is_string( $raw_update_uri ) ? $raw_update_uri : '';
		$installed_version = is_string( $raw_version ) ? $raw_version : null;
		$link              = $this->package_action_link( 'theme', $stylesheet, $update_uri, $installed_version, $this->theme_row_state );
		if ( null !== $link ) {
			$links[] = $link;
		}

		return $links;
	}

	/**
	 * Replace WordPress's auto-update column for Booster-managed themes on
	 * Multisite's Network Themes list table (#1507).
	 *
	 * @param mixed $html       Auto-update column HTML from WordPress or other plugins.
	 * @param mixed $stylesheet Theme stylesheet directory name.
	 * @return mixed
	 */
	public function filter_theme_auto_update_setting_html( mixed $html, mixed $stylesheet = '' ): mixed {
		if ( ! is_string( $stylesheet ) || '' === $stylesheet ) {
			return $html;
		}
		$this->theme_row_state ??= $this->package_row_state( 'theme' );
		if ( null === $this->theme_row_state['managed'] || ! isset( $this->theme_row_state['managed'][ $stylesheet ] ) ) {
			return $html;
		}

		return $this->managed_package_auto_update_link( 'theme', $stylesheet, $this->theme_row_state['managed'][ $stylesheet ] );
	}

	/**
	 * Build a single "Manage with Booster" or "Connect to Booster" link shared by
	 * the native Plugins and Themes screens (#959, #1416, #892).
	 *
	 * @param 'plugin'|'theme'                                                                                  $type
	 * @param array{managed: array<string, Package>|null, eligibility: \RAN\PackageConnectionEligibility|null} $state
	 */
	private function package_action_link( string $type, string $identifier, string $update_uri, ?string $installed_version, array $state ): ?string {
		if ( null === $state['managed'] ) {
			return null;
		}
		if ( isset( $state['managed'][ $identifier ] ) ) {
			return '<a href="' . esc_url( $this->managed_package_settings_url( $type, $identifier, $state['managed'][ $identifier ] ) ) . '">' . esc_html__( 'Manage with Booster', 'ran-booster' ) . '</a>';
		}
		$base        = is_multisite() ? network_admin_url( 'admin.php' ) : get_admin_url( null, 'admin.php' );
		$page_slug   = 'plugin' === $type ? 'ran-booster-plugins' : 'ran-booster-themes';
		$eligibility = $state['eligibility'];
		$connection  = null !== $eligibility && \RAN\PackageConnectionEligibility::is_supported_identifier( $type, $identifier )
			? $eligibility->connection( $identifier, $update_uri, $installed_version )
			: null;
		if ( null === $connection ) {
			return null;
		}
		$args = array_map(
			'rawurlencode',
			array_filter(
				array(
					'page'       => $page_slug . '-create',
					'connect'    => $identifier,
					'provider'   => $connection['provider'],
					'repository' => $connection['repository'],
				)
			)
		);

		return '<a href="' . esc_url( add_query_arg( $args, $base ) ) . '">' . esc_html__( 'Connect to Booster', 'ran-booster' ) . '</a>';
	}

	/**
	 * Build the network-aware Booster settings URL for a managed package,
	 * falling back to its managed list when its stored identity mismatches.
	 *
	 * @param 'plugin'|'theme' $type
	 */
	private function managed_package_settings_url( string $type, string $identifier, Package $package ): string {
		$base      = is_multisite() ? network_admin_url( 'admin.php' ) : get_admin_url( null, 'admin.php' );
		$page_slug = 'plugin' === $type ? 'ran-booster-plugins' : 'ran-booster-themes';
		$args      = array( 'page' => $page_slug ) + ( $package->get_identifier() === $identifier ? array( 'package' => rawurlencode( $identifier ) ) : array() );

		return add_query_arg( $args, $base );
	}

	/**
	 * Build the Booster auto-update column link for a managed package (#1507).
	 *
	 * @param 'plugin'|'theme' $type
	 */
	private function managed_package_auto_update_link( string $type, string $identifier, Package $package ): string {
		return '<a href="' . esc_url( $this->managed_package_settings_url( $type, $identifier, $package ) ) . '">'
			. esc_html( $this->managed_package_auto_update_label( $package ) )
			. '</a>';
	}

	private function managed_package_auto_update_label( Package $package ): string {
		return match ( $package->get_deployment_policy() ) {
			DeploymentPolicy::AUTOMATIC => __( 'Automatic in Booster', 'ran-booster' ),
			DeploymentPolicy::MANUAL    => __( 'Manual in Booster', 'ran-booster' ),
			DeploymentPolicy::DISABLED  => __( 'Disabled in Booster', 'ran-booster' ),
		};
	}

	/**
	 * Read the managed inventory once per native Plugins or Themes screen. Optional
	 * links must not prevent access to damaged-settings review and removal, so a
	 * storage failure offers neither link: an unknown inventory cannot prove a
	 * package unmanaged.
	 *
	 * @param 'plugin'|'theme' $type
	 * @return array{managed: array<string, Package>|null, eligibility: \RAN\PackageConnectionEligibility|null}
	 */
	private function package_row_state( string $type ): array {
		$unavailable = array(
			'managed'     => null,
			'eligibility' => null,
		);
		try {
			$this->service( 'RAN\Storage\Database' )->require_ready();
			$managed = 'plugin' === $type
				? $this->service( 'RAN\Storage\PluginRepository' )->all_booster_plugins()
				: $this->service( 'RAN\Storage\ThemeRepository' )->all_booster_themes();
		} catch ( DatabaseCompatibilityFailure | DatabaseLifecycleFailure | \RAN\Storage\PackageStorageFailure | \InvalidArgumentException ) {
			return $unavailable;
		}
		$eligibility        = null;
		$install_capability = 'plugin' === $type ? 'install_plugins' : 'install_themes';
		$update_capability  = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		if ( \RAN\Runtime\RuntimeSupport::current()->allows_managed_operations()
			&& current_user_can( 'manage_options' )
			&& current_user_can( $install_capability )
			&& current_user_can( $update_capability ) ) {
			try {
				$providers = array_values( $this->service( ProviderRegistry::class )->metadata() );
			} catch ( \Throwable ) {
				$providers = array();
			}
			$eligibility = new \RAN\PackageConnectionEligibility(
				$providers,
				get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' )
			);
		}

		return array(
			'managed'     => $managed,
			'eligibility' => $eligibility,
		);
	}

	/**
	 * Keep the passive Troubleshooting GET free of database-backed bootstrap work.
	 *
	 * @return void
	 */
	public function maybe_upgrade_database() {
		if ( $this->is_passive_troubleshooting_request() ) {
			return;
		}

		try {
			$this->service( 'RAN\Storage\Database' )->maybe_upgrade();
		} catch ( DatabaseCompatibilityFailure | DatabaseLifecycleFailure ) {
			// An active plugin stays active but enters the storage-safe state.
			return;
		}
		$this->upgrade_activity();
	}

	/** Optional history has its own schema version and cannot poison Core readiness. */
	private function upgrade_activity(): void {
		$activity = $this->service( \RAN\Activity\ActivityStore::class );
		if ( ! $activity->available() && ! $activity->install() ) {
			BoosterLogger::log(
				'Activity storage could not be installed.',
				array(
					'step'  => 'activity.install',
					'event' => 'failed',
				)
			);
		}
	}

	/** Reuse WordPress's daily maintenance hook; never prune from a rendered history. */
	public function prune_activity(): void {
		( new \RAN\Troubleshooting\DiagnosticRunStore() )->cleanup();
		$activity = $this->service( \RAN\Activity\ActivityStore::class );
		if ( ! $activity->available() ) {
			return;
		}
		$plugin_repo = $this->service( \RAN\Storage\PluginRepository::class );
		$theme_repo  = $this->service( \RAN\Storage\ThemeRepository::class );
		$plugins     = $plugin_repo->all_deployment_plugins();
		$themes      = $theme_repo->all_deployment_themes();
		if ( ! is_array( $plugins ) || ! is_array( $themes ) ) {
			return;
		}
		$contexts = array();
		$evidence = null;
		$seen     = array();
		foreach ( array(
			'plugin' => array( $plugins, $plugin_repo ),
			'theme'  => array( $themes, $theme_repo ),
		) as $type => list( $packages, $repository ) ) {
			foreach ( $packages as $package ) {
				if ( ! $package instanceof Package || null === AdoptionIdentity::of( $package ) ) {
					return;
				}
				$seen[ $type . "\0" . (string) $package->get_identifier() ] = true;
				$evidence ??= $this->service( \RAN\Deployment\RepositoryBranchCheckEvidenceStore::class );
				foreach ( array( 'branch.check', 'release.check', 'workflow.assessment' ) as $purpose ) {
					$contexts[] = $evidence->activity_context( $type, $package, $purpose );
				}
				// Deployments record no purpose or context; this keeps the package's deciding update outcome.
				$contexts[] = array_replace(
					end( $contexts ),
					array(
						'context' => '',
						'purpose' => null,
					)
				);
			}
			foreach ( $repository->unavailable_managed_adoption_records() as $record ) {
				$key = $type . "\0" . $record['identifier'];
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				// Retain the deciding deployment outcome for managed targets missing or unreadable on disk.
				$contexts[] = array(
					'subject_type'     => $type,
					'subject_identity' => $record['identifier'],
					'adoption_token'   => $record['adoption_token'],
					'context'          => '',
					'purpose'          => null,
					'provenance'       => 'core',
					'actor'            => 0,
				);
			}
		}
		for ( $batch = 0; $batch < 20; ++$batch ) {
			$removed = $activity->prune( $contexts );
			if ( false === $removed || $removed < 100 ) {
				break;
			}
		}
	}

	/**
	 * Whether this fixed passive admin route defers storage/schema bootstrap.
	 */
	public function is_passive_troubleshooting_request(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( $_SERVER['REQUEST_METHOD'] )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Exact route classification only; Dispatcher retains authorization.
		$fixed_page = $_GET['page'] ?? null;
		if ( 'GET' === $method && 'ran-booster-settings' === $fixed_page ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Classification prevents side effects even for a denied report; it authorizes no action.
		$report = $_POST['ran_booster']['action'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Fixed report destination only; authority is checked by Dispatcher.
		if ( 'POST' === $method && in_array( $report, array( 'generate-support-report', 'save-general-settings' ), true ) ) {
			return true;
		}
		if ( 'GET' !== $method ) {
			return false;
		}

		// Read-only routing state; this guard prevents state access and performs no action.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing defers database/sidecar bootstrap; it does not authorize an action.
		$page_input = $_GET['page'] ?? '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab routing defers database/sidecar bootstrap; it does not authorize an action.
		$tab_input = $_GET['tab'] ?? '';
		if ( ! is_string( $page_input ) || ! is_string( $tab_input ) ) {
			return false;
		}

		if ( 'ran-booster' !== sanitize_key( wp_unslash( $page_input ) )
			|| 'troubleshooting' !== sanitize_key( wp_unslash( $tab_input ) ) ) {
			return false;
		}

		// Activity reads durable journals. Diagnostics and Logging
		// defer sidecar validation during bootstrap; Logging reads
		// only its bounded file when rendered.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The allowlisted panel decides whether bootstrap may read durable journals, not whether a mutation is authorized.
		$panel_input = $_GET['panel'] ?? 'diagnostics';
		$panel       = is_string( $panel_input )
			? sanitize_key( wp_unslash( $panel_input ) )
			: 'diagnostics';

		return ! in_array( $panel, array( 'activity' ), true );
	}

	/**
	 * @param mixed $hook Screen identifier, validated before loading assets.
	 * @return void
	 */
	public function load_scripts( $hook ) {
		if ( ! is_string( $hook ) ) {
			return;
		}

		if ( current_user_can( 'manage_options' ) ) {
			$this->register_style( 'ran-booster-menu', 'assets/ran-booster-menu.css', enqueue: true );
		}

		$page_slug = 'toplevel_page_ran-booster' === $hook ? 'ran-booster' : null;
		if ( null === $page_slug ) {
			foreach ( self::ADMIN_SUBMENU_SLUGS as $submenu_slug ) {
				if ( \RAN\Admin\AdminRoutes::submenu_hook( $submenu_slug ) === $hook ) {
					$page_slug = $submenu_slug;
					break;
				}
			}
		}

		if ( null === $page_slug ) {
			$this->load_global_notice_assets();
			return;
		}

		$script_dependencies = array();
		$requested_tab       = null;
		$is_transporter_page = 'ran-booster-transporter' === $page_slug;
		$is_settings_page    = 'ran-booster-settings' === $page_slug;
		$is_extensions_page  = 'ran-booster-extensions' === $page_slug;
		$is_package_create   = in_array( $page_slug, array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true );
		$is_package_index    = in_array( $page_slug, self::PACKAGE_INDEX_PAGE_SLUGS, true );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route inspection selects screen-scoped assets.
		$is_package_edit = $is_package_index && isset( $_GET['package'] ) && is_string( $_GET['package'] ) && '' !== trim( wp_unslash( $_GET['package'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route inspection selects screen-scoped assets.
		$is_package_recovery = $is_package_index && ! $is_package_edit && '1' === ( $_GET['recovery'] ?? null );
		$is_package_form     = $is_package_create || $is_package_edit;
		$is_package_page     = $is_package_create || $is_package_index;

		if ( 'ran-booster' === $page_slug || $is_transporter_page ) {
			// Read-only allowlisted navigation state; no action is performed from this value.
			if ( $is_transporter_page ) {
				$requested_tab = 'portability';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			} elseif ( isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
				$requested_tab = sanitize_key( wp_unslash( $_GET['tab'] ) );
			}
		}

		$is_provider_tab        = 'ran-booster' === $page_slug && $this->is_provider_admin_tab( $requested_tab );
		$is_troubleshooting_tab = 'ran-booster' === $page_slug && 'troubleshooting' === $requested_tab;
		$is_documentation_tab   = 'ran-booster' === $page_slug && 'documentation' === $requested_tab;
		$is_portability_screen  = $is_transporter_page || ( 'ran-booster' === $page_slug && 'portability' === $requested_tab );
		$is_addon_tab           = 'ran-booster' === $page_slug && ! $is_provider_tab && ! $is_troubleshooting_tab && ! $is_documentation_tab && ! $is_portability_screen && $this->is_addon_admin_tab( $requested_tab );
		$is_overview_screen     = 'ran-booster' === $page_slug && ! $is_provider_tab && ! $is_troubleshooting_tab && ! $is_documentation_tab && ! $is_portability_screen && ! $is_addon_tab;

		if ( $is_portability_screen || $is_settings_page || $is_package_page || $is_provider_tab || $is_troubleshooting_tab || $is_addon_tab ) {
			$this->register_script( 'ran-booster-htmx', 'assets/lib/htmx/htmx.min.js', enqueue: true );
			$script_dependencies[] = 'ran-booster-htmx';
		}

		$this->register_style( 'ran-booster-admin-shell', 'assets/ran-admin-shell.css', enqueue: true );
		if ( ! $this->is_shell_breadcrumb_screen( $page_slug, $requested_tab ) ) {
			$this->register_style( 'ran-booster-admin-shell-transitions', 'assets/ran-admin-shell-transitions.css', array( 'ran-booster-admin-shell' ), enqueue: true );
		}
		$this->register_style( 'ran-booster-wp-ui-static', 'assets/lib/ran-booster-wp-ui-static.css', array( $this->design_tokens_handle() ) );
		$style_dependencies = array( 'ran-booster-admin-shell', 'ran-booster-wp-ui-static' );
		foreach ( self::ADMIN_STYLE_COMPONENTS as $style_component ) {
			$style_handle = 'ran-booster-' . basename( $style_component, '.css' );
			$this->register_style( $style_handle, 'assets/ran-booster/' . $style_component, $style_dependencies );
			$style_dependencies = array( $style_handle );
		}

		foreach (
			array(
				array( $is_package_form, 'ran-booster-20-repository-picker', 'assets/ran-booster/20-repository-picker.css' ),
				array( $is_provider_tab || $is_troubleshooting_tab || $is_package_edit || $is_addon_tab, 'ran-booster-30-provider-cards', 'assets/ran-booster/30-provider-cards.css' ),
				array( $is_troubleshooting_tab, 'ran-booster-50-troubleshooting-and-activity', 'assets/ran-booster/50-troubleshooting-and-activity.css' ),
				array( $is_extensions_page, 'ran-booster-55-extensions', 'assets/ran-booster/55-extensions.css' ),
				array( $is_package_page || $is_troubleshooting_tab, 'ran-booster-60-packages', 'assets/ran-booster/60-packages.css' ),
				array( $is_settings_page || $is_package_form || $is_package_recovery || $is_provider_tab || $is_addon_tab, 'ran-booster-65-package-settings', 'assets/ran-booster/65-package-settings.css' ),
			) as list( $enqueue_style, $handle, $relative_path )
		) {
			if ( $enqueue_style ) {
				$this->register_style( $handle, $relative_path, $style_dependencies, enqueue: true );
				$style_dependencies = array( $handle );
			}
		}
		$this->register_style( 'ran-booster-styles', null, $style_dependencies, enqueue: true );

		if ( $is_overview_screen ) {
			$this->register_style( 'ran-booster-onboarding', 'assets/ran-booster-onboarding.css', array( 'ran-booster-styles' ), enqueue: true );
		} elseif ( $is_portability_screen || $is_addon_tab ) {
			$this->register_style( 'ran-booster-portability', 'assets/ran-booster-portability.css', array( 'ran-booster-styles' ), enqueue: true );
			$this->register_style( 'ran-booster-onboarding', null, array( 'ran-booster-portability' ) );
		} elseif ( $is_documentation_tab ) {
			$this->register_style( 'ran-booster-documentation', 'assets/ran-booster-documentation.css', array( 'ran-booster-styles' ), enqueue: true );
		}

		// Settings, Troubleshooting, Transporter, Provider, Package, and Add-on hints use the shared Popover.
		$popover_screen = $is_transporter_page || $is_settings_page || $is_troubleshooting_tab || $is_provider_tab || $is_package_page || $is_addon_tab;
		$this->load_ui_assets( $popover_screen || $is_extensions_page );
		if ( $is_provider_tab || $is_troubleshooting_tab || $is_package_edit || $is_addon_tab ) {
			wp_enqueue_script( 'ran-booster-dialog' );
		}
		if ( $popover_screen ) {
			$this->register_script( 'ran-booster-popover', 'assets/ran-booster-popover.js', array( 'wp-element', 'wp-dom-ready', 'ran-booster-cards' ), enqueue: true );
		}
		if ( $is_settings_page ) {
			$this->register_script( 'ran-booster-settings', 'assets/ran-booster-settings.js', array( 'wp-i18n', 'ran-booster-cards', 'ran-booster-announce' ), translated: true, enqueue: true );
		}

		if ( $is_extensions_page ) {
			// More Details opens its server-rendered section in the shared Dialog.
			$this->register_announce_script();
			$this->register_feedback_script();
			$this->register_script( 'ran-booster-extensions', 'assets/ran-booster-extensions.js', array( 'ran-booster-dialog', 'ran-booster-announce', 'ran-booster-feedback' ), enqueue: true );
			return;
		}

		$this->register_script( 'ran-booster-js', 'assets/ran-booster.js', array_merge( $script_dependencies, array( 'wp-dom-ready', 'ran-booster-cards' ) ), enqueue: true );

		$notice_preference_object = match ( true ) {
			( 'ran-booster' === $page_slug && ! $is_provider_tab ) || $is_package_create => 'ranBoosterDevelopmentSafetyNotice',
			$is_provider_tab && is_string( $requested_tab ) && $this->should_load_provider_trust_notice_script( $requested_tab ) => 'ranBoosterProviderTrustNotice',
			default => null,
		};
		if ( null !== $notice_preference_object ) {
			$this->load_notice_preference_script( $notice_preference_object, \RAN\Admin\DevelopmentSafetyNoticeController::AJAX_ACTION, \RAN\Admin\DevelopmentSafetyNoticeController::NONCE_ACTION );
		}

		if ( $is_overview_screen ) {
			return;
		}
		if ( $is_documentation_tab ) {
			$this->register_script( 'ran-booster-documentation', 'assets/ran-booster-documentation.js', array( 'ran-booster-js', 'wp-dom-ready' ), enqueue: true );
			return;
		}

		$this->register_announce_script();
		$this->register_script( 'ran-booster-notice', 'assets/ran-booster-notice.js' );
		$this->register_feedback_script();
		$this->register_script( 'ran-booster-utilities', 'assets/ran-booster-utilities.js', array( 'ran-booster-js', 'ran-booster-announce', 'ran-booster-notice', 'wp-dom-ready', 'wp-i18n' ), translated: true, enqueue: true );
		$this->register_script( 'ran-booster-enhanced-mutations', 'assets/ran-booster-enhanced-mutations.js', array( 'ran-booster-js', 'ran-booster-announce', 'ran-booster-feedback', 'ran-booster-notice', 'wp-dom-ready', 'wp-i18n' ), translated: true, enqueue: true );

		if ( $is_provider_tab || $is_troubleshooting_tab || $is_package_page ) {
			$this->register_rate_limit_script();
		}
		if ( $is_provider_tab || $is_troubleshooting_tab ) {
			$this->register_script( 'ran-booster-section-tabs', 'assets/ran-booster-section-tabs.js', array( 'ran-booster-js', 'ran-booster-rate-limit', 'ran-booster-cards', 'wp-dom-ready', 'wp-i18n' ), translated: true, enqueue: true );
		}
		if ( $is_provider_tab || $is_package_edit || $is_addon_tab ) {
			$this->register_script( 'ran-booster-secure-inputs', 'assets/ran-booster-secure-inputs.js', array( 'ran-booster-utilities', 'ran-booster-announce', 'ran-booster-notice', 'wp-dom-ready', 'wp-i18n' ), translated: true, enqueue: true );
		}
		if ( $is_portability_screen ) {
			$this->register_script( 'ran-booster-portability', 'assets/ran-booster-portability.js', array( 'ran-booster-utilities', 'ran-booster-enhanced-mutations', 'ran-booster-notice', 'wp-dom-ready', 'wp-i18n' ), translated: true, enqueue: true );
			wp_localize_script(
				'ran-booster-portability',
				'ranBoosterPortability',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				)
			);
		}
		if ( $is_package_page ) {
			$this->register_script( 'ran-booster-packages', 'assets/ran-booster-packages.js', array( 'ran-booster-enhanced-mutations', 'ran-booster-notice', 'wp-dom-ready', 'wp-i18n', 'ran-booster-cards' ), translated: true, enqueue: true );
		}
		if ( $is_package_form ) {
			$this->register_script( 'ran-booster-repository-picker', 'assets/ran-booster-repository-picker.js', array( 'ran-booster-js', 'ran-booster-announce', 'ran-booster-notice', 'ran-booster-rate-limit', 'wp-dom-ready', 'wp-i18n' ), translated: true, enqueue: true );
			// The picker offers only choices the current user can save (#1350).
			$package_settings = \RAN\Admin\ProviderSettingsPresenter::package_choices( $this->service( 'RAN\\Admin\\ProviderSettingsPresenter' )->build_package_form() );
			if ( array() === $package_settings['providers'] ) {
				BoosterLogger::log(
					'package page loaded without a Git provider',
					array(
						'event'        => 'package_form_no_provider',
						'outcome_code' => 'no_provider',
						'step'         => 'package_form',
					)
				);
			}
			wp_localize_script(
				'ran-booster-repository-picker',
				'ranBoosterRepoPicker',
				array(
					'ajaxUrl'                     => admin_url( 'admin-ajax.php' ),
					'action'                      => \RAN\Admin\RepositoryPickerController::AJAX_ACTION,
					'nonce'                       => wp_create_nonce( \RAN\Admin\RepositoryPickerController::NONCE_ACTION ),
					'branchListAction'            => \RAN\Admin\PackageAdminController::BRANCH_LIST_AJAX_ACTION,
					'branchLookupAction'          => \RAN\Admin\PackageAdminController::BRANCH_LOOKUP_AJAX_ACTION,
					'branchSwitchPreflightAction' => \RAN\Admin\PackageAdminController::BRANCH_SWITCH_PREFLIGHT_AJAX_ACTION,
					'branchNonce'                 => wp_create_nonce( \RAN\Admin\PackageAdminController::BRANCH_NONCE_ACTION ),
					'defaultProvider'             => $package_settings['default_provider'],
					'providers'                   => $package_settings['providers'],
				)
			);
		}
	}

	/** Load only the static Notice stylesheets and design tokens for an eligible owned off-page notice. */
	private function load_global_notice_assets(): void {
		if ( ! $this->service( \RAN\Admin\CredentialExpiryNotice::class )->should_render()
			&& ! $this->service( \RAN\Admin\DeploymentAdminPresenter::class )->should_render()
			&& ! $this->service( \RAN\Admin\SecretsRuntimeAvailabilityNotice::class )->should_render()
			&& ! $this->service( \RAN\Admin\DatabaseCompatibilityNotice::class )->should_render()
			&& ! $this->service( \RAN\Admin\CoreSelfUpdateDevelopmentNotice::class )->should_render()
			&& ! $this->service( \RAN\Admin\GitHubSupplierNotice::class )->should_render()
		) {
			return;
		}

		$tokens = $this->design_tokens_handle();
		wp_enqueue_style( $tokens );
		// The global notices are static Notices drawn with the public Notice's own CSS,
		// paired with 00-foundations.css so --ran-booster-* tokens resolve on non-Booster screens.
		$this->register_style( 'ran-booster-wp-ui-static', 'assets/lib/ran-booster-wp-ui-static.css', array( $tokens ) );
		$this->register_style( 'ran-booster-00-foundations', 'assets/ran-booster/00-foundations.css', array( $tokens, 'ran-booster-wp-ui-static' ) );
		$this->register_style( 'ran-booster-25-admin-primitives', 'assets/ran-booster/25-admin-primitives.css', array( $tokens, 'ran-booster-wp-ui-static', 'ran-booster-00-foundations' ), enqueue: true );
	}

	/**
	 * The style handle that supplies the --wpds-* design tokens the public component
	 * styles read: WordPress's own `wp-theme` from 7.1, otherwise a bundled copy of the
	 * same tokens. Without either, type scale, colour and spacing are all undefined.
	 */
	private function design_tokens_handle(): string {
		if ( wp_style_is( 'wp-theme', 'registered' ) ) {
			return 'wp-theme';
		}
		if ( ! wp_style_is( 'ran-booster-wpds-tokens', 'registered' ) ) {
			$this->register_style( 'ran-booster-wpds-tokens', 'assets/lib/ran-booster-wpds-tokens.css' );
		}

		return 'ran-booster-wpds-tokens';
	}

	/** Reuse one public component foundation and the existing footer adapter. */
	private function load_ui_assets( bool $has_ui_overlay ): void {
		$ui_manifest_path = trailingslashit( $this->booster_path ?? dirname( __DIR__ ) ) . 'assets/lib/ran-booster-ui-manifest.json';
		$ui_manifest      = is_file( $ui_manifest_path ) && is_readable( $ui_manifest_path ) ? wp_json_file_decode( $ui_manifest_path, array( 'associative' => true ) ) : null;
		if ( is_array( $ui_manifest ) && isset( $ui_manifest['foundation'], $ui_manifest['overlay'] )
			&& is_string( $ui_manifest['foundation'] ) && is_string( $ui_manifest['overlay'] )
			&& 1 === preg_match( '/\Aran-booster-ui-foundation-[A-Za-z0-9_-]+\.js\z/', $ui_manifest['foundation'] )
			&& 1 === preg_match( '/\Aran-booster-ui-overlay-[A-Za-z0-9_-]+\.js\z/', $ui_manifest['overlay'] )
		) {
			wp_enqueue_script( 'wp-element' );
			wp_enqueue_script( 'react-jsx-runtime' );
			wp_enqueue_script( 'wp-i18n' );
			wp_enqueue_script( 'wp-a11y' );
			$ui_url = $this->asset_url( 'assets/lib/' );
			wp_enqueue_script_module( 'ran-booster-ui', $ui_url . $ui_manifest['foundation'], array(), null );
			if ( $has_ui_overlay ) {
				wp_enqueue_script_module( 'ran-booster-ui-overlay', $ui_url . $ui_manifest['overlay'], array( 'ran-booster-ui' ), null );
			}
		}
		$this->register_script( 'ran-booster-cards', 'assets/ran-booster-cards.js', array( 'wp-element', 'react-jsx-runtime', 'wp-dom-ready', 'wp-i18n', 'wp-a11y' ), enqueue: true );
		if ( $has_ui_overlay ) {
			$this->register_script( 'ran-booster-dialog', 'assets/ran-booster-dialog.js', array( 'wp-element', 'wp-i18n', 'ran-booster-cards' ), translated: true );
		}
	}

	/**
	 * Whether a top-level tab is owned by a registered repository provider.
	 */
	protected function is_provider_admin_tab( ?string $tab ): bool {
		if ( null === $tab || '' === $tab ) {
			return false;
		}

		try {
			$code = ProviderCode::parse( $tab );
		} catch ( \InvalidArgumentException ) {
			return false;
		}

		try {
			foreach ( $this->service( ProviderRegistry::class )->administration_metadata() as $metadata ) {
				if ( $metadata->code->equals( $code ) ) {
					return true;
				}
			}
		} catch ( \Throwable ) {
			return false;
		}

		return false;
	}

	/** Whether a top-level tab is owned by a registered public add-on tab. */
	protected function is_addon_admin_tab( ?string $tab ): bool {
		if ( null === $tab || '' === $tab ) {
			return false;
		}
		$add_ons = $this->optional_service( AdminAddOnRegistry::class );

		return $add_ons instanceof AdminAddOnRegistry && null !== $add_ons->get( $tab );
	}

	/**
	 * Load the dedicated dismissal asset on any administration screen where
	 * the current administrator will receive an expiry notice.
	 *
	 * @param mixed $hook Unused screen identifier supplied by WordPress.
	 */
	public function load_credential_expiry_notice_script( $hook ): void {
		unset( $hook );

		$notice = $this->service( \RAN\Admin\CredentialExpiryNotice::class );
		if ( ! $notice->should_load_dismissal_script() ) {
			return;
		}

		$this->load_notice_preference_script(
			'ranBoosterCredentialExpiryNotice',
			\RAN\Admin\CredentialExpiryNoticeController::AJAX_ACTION,
			\RAN\Admin\CredentialExpiryNoticeController::NONCE_ACTION
		);
	}

	/**
	 * Load the dismissal asset when a background failure notice is visible, plus
	 * the shared rate-limit `<time>` script when the notice shows a live retry time.
	 *
	 * @param mixed $hook Unused screen identifier supplied by WordPress.
	 */
	public function load_background_deployment_failure_notice_script( $hook ): void {
		unset( $hook );

		$notice = $this->service( \RAN\Admin\DeploymentAdminPresenter::class );
		if ( ! $notice->should_render() ) {
			return;
		}

		$this->load_notice_preference_script(
			'ranBoosterBackgroundFailureNotice',
			\RAN\Admin\DeploymentAdminController::AJAX_ACTION,
			\RAN\Admin\DeploymentAdminController::NONCE_ACTION
		);
		if ( $notice->shows_rate_limit_retry_time() ) {
			$this->register_rate_limit_script();
			wp_enqueue_script( 'ran-booster-rate-limit' );
		}
	}

	/**
	 * Load the dismissal asset beside a visible source-checkout notice, and on
	 * General Settings of a source checkout, where a save can reveal the notice.
	 *
	 * @param mixed $hook Admin screen identifier supplied by WordPress.
	 */
	public function load_core_development_notice_script( $hook ): void {
		// General Settings can introduce the notice out of band when the Core
		// updates preference is switched on, so a source checkout loads the
		// support there whatever the current preference.
		$may_appear = \RAN\Admin\AdminRoutes::submenu_hook( 'ran-booster-settings' ) === $hook
			&& current_user_can( 'manage_options' )
			&& \RAN\WordPress\CoreSelfUpdatePolicy::has_source_tree_indicator( rtrim( $this->booster_path ?? '', '/' ) );
		if ( ! $may_appear && ! $this->service( \RAN\Admin\CoreSelfUpdateDevelopmentNotice::class )->should_show() ) {
			return;
		}

		$this->load_notice_preference_script(
			'ranBoosterCoreDevelopmentNotice',
			\RAN\Admin\DevelopmentSafetyNoticeController::AJAX_ACTION,
			\RAN\Admin\DevelopmentSafetyNoticeController::NONCE_ACTION
		);
	}

	/** The one snackbar host, shared by the package screens and the Extensions result. */
	private function register_feedback_script(): void {
		$this->register_script( 'ran-booster-feedback', 'assets/ran-booster-feedback.js', array( 'wp-a11y', 'wp-dom-ready', 'wp-i18n' ), translated: true );
	}

	/** Register the one announcement path for Booster status and error messages. */
	private function register_announce_script(): void {
		$this->register_script( 'ran-booster-announce', 'assets/ran-booster-announce.js', array( 'wp-a11y' ) );
	}

	/** Register the shared rate-limit sentence, which shows a provider's retry time on the visitor's clock. */
	private function register_rate_limit_script(): void {
		$this->register_script( 'ran-booster-rate-limit', 'assets/ran-booster-rate-limit.js', array( 'wp-dom-ready', 'wp-i18n' ), translated: true );
	}

	/** Whether the current provider tab renders a dismissible non-bundled trust banner. */
	private function should_load_provider_trust_notice_script( string $provider_code ): bool {
		$route = Dashboard::requested_provider_route();
		if ( null === $route ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route inspection avoids loading dismissal assets on repository detail views.
		if ( 'overview' === $route['view'] && 'repositories' === $route['task'] && isset( $_GET['repository'] ) && is_string( $_GET['repository'] ) && '' !== \RAN\Admin\AdminRoutes::repository_id( wp_unslash( $_GET['repository'] ) ) ) {
			return false;
		}

		try {
			$presenter = $this->service( \RAN\Admin\ProviderSettingsPresenter::class );
		} catch ( \Throwable ) {
			return false;
		}

		return $presenter instanceof \RAN\Admin\ProviderSettingsPresenter && $presenter->should_show_provider_trust_banner( $provider_code );
	}

	private function load_notice_preference_script( string $object_name, string $action, string $nonce_action ): void {
		// The dismissal script only loads beside a visible Booster notice, so
		// its announcement helper loads only there too.
		$this->register_announce_script();
		$this->register_script( 'ran-booster-notice-preference', 'assets/notice-preference.js', array( 'ran-booster-announce' ) );
		wp_localize_script(
			'ran-booster-notice-preference',
			$object_name,
			array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'action'           => $action,
				'nonce'            => wp_create_nonce( $nonce_action ),
				'dismissedMessage' => __( 'Notice dismissed.', 'ran-booster' ),
				'errorMessage'     => __( 'Booster could not save this notice preference. Please try again.', 'ran-booster' ),
			)
		);
		wp_enqueue_script( 'ran-booster-notice-preference' );
	}

	/**
	 * Keep WordPress's Plugins-table update queue going after a failed native update.
	 *
	 * @param mixed $hook Screen identifier supplied by WordPress.
	 */
	private function load_native_update_error_script( $hook ): void {
		if ( 'plugins.php' !== $hook || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		$this->register_script( 'ran-booster-native-update-error', 'assets/native-update-error.js', array( 'jquery', 'updates', 'wp-i18n', 'wp-a11y' ), translated: true, enqueue: true );
	}

	/**
	 * @param non-empty-string       $handle
	 * @param non-empty-string       $relative
	 * @param list<non-empty-string> $dependencies
	 */
	private function register_script( string $handle, string $relative, array $dependencies = array(), bool $translated = false, bool $enqueue = false ): void {
		wp_register_script( $handle, $this->asset_url( $relative ), $dependencies, $this->asset_version( $this->asset_path( $relative ) ), true );
		if ( $translated ) {
			wp_set_script_translations( $handle, 'ran-booster', $this->asset_path( 'languages' ) );
		}
		if ( $enqueue ) {
			wp_enqueue_script( $handle );
		}
	}

	/**
	 * Report whether the current Booster admin screen renders breadcrumbs instead of section navigation.
	 */
	private function is_shell_breadcrumb_screen( string $page_slug, ?string $requested_tab ): bool {
		if ( in_array( $page_slug, array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true ) ) {
			return true;
		}

		if ( in_array( $page_slug, self::PACKAGE_INDEX_PAGE_SLUGS, true ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route inspection selects conditional shell transitions stylesheet.
			if ( '1' === ( $_GET['recovery'] ?? null ) ) {
				return true;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route inspection selects conditional shell transitions stylesheet.
			return isset( $_GET['package'] ) && is_string( $_GET['package'] ) && '' !== trim( wp_unslash( $_GET['package'] ) );
		}

		if ( 'ran-booster' !== $page_slug || ! $this->is_provider_admin_tab( $requested_tab ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route inspection selects conditional shell transitions stylesheet.
		$provider_view = isset( $_GET['view'] ) && is_string( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'overview';
		if ( in_array( $provider_view, \RAN\Admin\AdminRoutes::PROVIDER_MANAGEMENT_VIEWS, true ) ) {
			return true;
		}

		if ( 'overview' !== $provider_view ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route inspection selects conditional shell transitions stylesheet.
		return isset( $_GET['repository'] ) && is_string( $_GET['repository'] ) && '' !== \RAN\Admin\AdminRoutes::repository_id( wp_unslash( $_GET['repository'] ) );
	}

	/**
	 * @param non-empty-string  $handle
	 * @param ?non-empty-string $relative
	 * @param list<string>      $dependencies
	 */
	private function register_style( string $handle, ?string $relative, array $dependencies = array(), bool $enqueue = false ): void {
		$source  = null === $relative ? false : $this->asset_url( $relative );
		$version = null === $relative ? ( defined( 'RAN_BOOSTER_VERSION' ) ? RAN_BOOSTER_VERSION : '1' ) : $this->asset_version( $this->asset_path( $relative ) );
		wp_register_style( $handle, $source, $dependencies, $version );
		if ( $enqueue ) {
			wp_enqueue_style( $handle );
		}
	}

	/**
	 * @param non-empty-string $relative
	 * @return non-empty-string
	 */
	private function asset_path( string $relative ): string {
		return trailingslashit( $this->booster_path ?? '' ) . $relative;
	}

	/**
	 * @param non-empty-string $relative
	 * @return non-empty-string
	 */
	private function asset_url( string $relative ): string {
		return trailingslashit( $this->booster_url ?? '' ) . $relative;
	}

	/** Preserve WordPress's false/null fallbacks while supplying string cache tokens. */
	private function asset_version( string $path ): string|false|null {
		if ( ! file_exists( $path ) ) {
			return null;
		}

		$modified = filemtime( $path );
		return false === $modified ? false : (string) $modified;
	}

	/**
	 * @param string $alias Internal service alias or class name.
	 * @return mixed The registered factory result or resolved instance.
	 */
	private function service( $alias ) {
		return $this->container->make( $alias );
	}

	private function service_callback( string $alias, string $method ): callable {
		/** @var ?\Closure $callback */
		$callback = null;

		return function ( mixed ...$arguments ) use ( $alias, $method, &$callback ): mixed {
			if ( null === $callback ) {
				$resolved = array( $this->service( $alias ), $method );
				if ( ! is_callable( $resolved ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal diagnostic; escaping belongs at the output boundary.
					throw new \LogicException( 'Core service does not provide a callable hook.' );
				}
				$callback = \Closure::fromCallable( $resolved );
			}

			return $callback( ...$arguments );
		};
	}
}
