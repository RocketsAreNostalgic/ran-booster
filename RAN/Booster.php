<?php
/**
 * Core WordPress hook wiring, admin menus, assets, and fixed extension catalogue.
 *
 * @package RAN\Booster
 */

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentWorker;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Internal\CoreContainer;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;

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

	private const PACKAGE_PAGE_SLUGS = array(
		'ran-booster-plugins-create',
		'ran-booster-plugins',
		'ran-booster-themes-create',
		'ran-booster-themes',
	);

	private const PACKAGE_INDEX_PAGE_SLUGS = array(
		'ran-booster-plugins',
		'ran-booster-themes',
	);

	private const ADMIN_STYLE_COMPONENTS = array(
		'00-foundations.css',
		'10-buttons.css',
		'15-enhanced-mutations.css',
		'20-repository-picker.css',
		'25-admin-primitives.css',
		'30-provider-cards.css',
		'40-tables-and-pills.css',
		'50-troubleshooting-and-activity.css',
		'55-extensions.css',
		'60-packages.css',
		'65-package-settings.css',
		'80-responsive.css',
	);


	/** @var string|null Bootstrap assigns the plugin location before runtime use. */
	public $booster_path;


	/** @var string|null Bootstrap assigns the plugin location before runtime use. */
	public $booster_url;

	/** @var array{managed: array<string, Package>|null, eligibility: \RAN\Admin\PackageConnectionEligibility|null}|null Plugins-screen row state, read on first use. */
	private ?array $plugin_row_state = null;

	/** @var array{managed: array<string, Package>|null, eligibility: \RAN\Admin\PackageConnectionEligibility|null}|null Themes-screen row state, read on first use. */
	private ?array $theme_row_state = null;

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
		if ( $is_admin_request ) {
			add_action( 'admin_init', array( $this, 'register_plugin_action_links' ) );
			add_action( 'admin_init', array( $this, 'register_theme_action_links' ) );
			add_action( 'admin_init', $this->service_callback( 'RAN\Dispatcher', 'dispatch_post_requests' ) );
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
			add_action( 'admin_post_ran_booster_extension_install', array( $this, 'install_extension' ) );
			add_action( 'admin_post_ran_booster_extension_activate', array( $this, 'activate_extension' ) );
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
		$expiry_renderer = $this->service_callback( \RAN\Admin\CredentialExpiryNotice::class, 'render' );
		$expiry_notice   = static function () use ( $expiry_renderer ): void {
			\RAN\Admin\BoosterNoticeScope::render( $expiry_renderer );
		};
		add_action( 'admin_notices', $expiry_notice );
		add_action( 'network_admin_notices', $expiry_notice );
		$failure_renderer = $this->service_callback( \RAN\Admin\DeploymentAdminPresenter::class, 'render' );
		$failure_notice   = static function () use ( $failure_renderer ): void {
			\RAN\Admin\BoosterNoticeScope::render( $failure_renderer );
		};
		add_action( 'admin_notices', $failure_notice );
		add_action( 'network_admin_notices', $failure_notice );
		$runtime_renderer = $this->service_callback( \RAN\Admin\SecretsRuntimeAvailabilityNotice::class, 'render' );
		$runtime_notice   = static function () use ( $runtime_renderer ): void {
			\RAN\Admin\BoosterNoticeScope::render( $runtime_renderer );
		};
		add_action( 'admin_notices', $runtime_notice );
		add_action( 'network_admin_notices', $runtime_notice );
		$database_renderer = $this->service_callback( \RAN\Admin\DatabaseCompatibilityNotice::class, 'render' );
		$database_notice   = static function () use ( $database_renderer ): void {
			\RAN\Admin\BoosterNoticeScope::render( $database_renderer );
		};
		add_action( 'admin_notices', $database_notice );
		add_action( 'network_admin_notices', $database_notice );
		$supplier_renderer = $this->service_callback( \RAN\Admin\GitHubSupplierNotice::class, 'render' );
		$supplier_notice   = static function () use ( $supplier_renderer ): void {
			\RAN\Admin\BoosterNoticeScope::render( $supplier_renderer );
		};
		// Per-site option, so not on network screens.
		add_action( 'admin_notices', $supplier_notice );
		add_action( 'load-plugins.php', $this->service_callback( \RAN\Admin\ManagedPluginFailureRows::class, 'register' ) );
		add_action( 'load-themes.php', $this->service_callback( \RAN\Admin\ManagedPluginFailureRows::class, 'register_themes' ) );
	}

	/** @return null */
	public function activate() {
		if ( ! $this->sodium_available() ) {
			return wp_die(
				esc_html__(
					'Booster requires the PHP Sodium extension for encrypted credential storage. Ask your hosting provider to enable Sodium, then activate the plugin again.',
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
					'Booster could not complete its database setup, so WordPress left the plugin inactive. Confirm that WordPress can create and update plugin tables, then try again or contact your hosting provider.',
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

	/** @return void */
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
		add_submenu_page( 'ran-booster', __( 'Transporter', 'ran-booster' ), __( 'Transporter', 'ran-booster' ), 'manage_options', 'ran-booster-transporter', $this->service_callback( 'RAN\Dashboard', 'get_transporter' ) );
		add_submenu_page( 'ran-booster', __( 'Extensions', 'ran-booster' ), __( 'Extensions', 'ran-booster' ), 'manage_options', 'ran-booster-extensions', array( $this, 'render_extensions_page' ) );
		add_submenu_page( 'ran-booster', __( 'Settings', 'ran-booster' ), __( 'Settings', 'ran-booster' ), 'manage_options', 'ran-booster-settings', $this->service_callback( 'RAN\Dashboard', 'get_settings' ) );
		add_submenu_page( 'ran-booster', __( 'Troubleshooting', 'ran-booster' ), __( 'Troubleshooting', 'ran-booster' ), 'manage_options', 'admin.php?page=ran-booster&tab=troubleshooting' );
		add_filter(
			'submenu_file',
			static function ( $submenu_file ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu selection does not authorize an action.
				$page = $_GET['page'] ?? null;
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Match the existing allowlisted tab normalization for menu selection only.
				$tab = $_GET['tab'] ?? null;
				if ( 'ran-booster' === $page && is_string( $tab ) && 'troubleshooting' === strtolower( trim( wp_unslash( $tab ) ) ) ) {
					return 'admin.php?page=ran-booster&tab=troubleshooting';
				}
				return $submenu_file;
			}
		);
	}

	/**
	 * Render the fixed, release-bundled Extensions catalogue.
	 */
	public function render_extensions_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		try {
			if ( ! function_exists( __NAMESPACE__ . '\\get_plugins' ) && ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$installed_plugins = get_plugins();
			$extensions        = $this->extension_cards( is_array( $installed_plugins ) ? $installed_plugins : array() );
			$plugins_url       = is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
			$this->service( 'RAN\Dashboard' )->get_extensions( $extensions, $plugins_url );
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'Extensions page unavailable',
				$failure,
				array(
					'source' => 'admin',
					'step'   => 'extensions_page',
				)
			);
			?>
			<div class="wrap ran-booster-admin">
				<h1><?php esc_html_e( 'Booster Extensions', 'ran-booster' ); ?></h1>
				<div class="notice notice-error ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p><?php esc_html_e( 'Extensions are temporarily unavailable. Reload the page or check the Booster installation.', 'ran-booster' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
			</div>
			<?php
		}
	}

	/** Install only a selected, fixed-catalogue extension. */
	public function install_extension(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'install_plugins' ) ) {
			wp_die( esc_html__( 'You cannot install plugins.', 'ran-booster' ) );
		}
		$id = isset( $_POST['extension_id'] ) && is_string( $_POST['extension_id'] ) ? sanitize_key( wp_unslash( $_POST['extension_id'] ) ) : '';
		check_admin_referer( 'ran_booster_extension_install_' . $id );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$installer = new \RAN\Admin\ExtensionInstaller(
			$this->service( \RAN\WordPress\WordPressUpdaterLock::class ),
			$this->service( \RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor::class ),
			fn(): array => $this->extension_cards( get_plugins() )
		);
		$result    = $installer->install( $id );
		$url       = add_query_arg(
			array(
				'page'                         => 'ran-booster-extensions',
				'ran_booster_extension_id'     => $id,
				'ran_booster_extension_result' => $result,
			),
			is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}


	/** Activate only an installed catalogue extension using WordPress's native checks. */
	public function activate_extension(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot activate plugins.', 'ran-booster' ) );
		}
		$id = isset( $_POST['extension_id'] ) && is_string( $_POST['extension_id'] ) ? sanitize_key( wp_unslash( $_POST['extension_id'] ) ) : '';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$extension = null;
		foreach ( $this->extension_cards( get_plugins() ) as $candidate ) {
			if ( $candidate['id'] === $id ) {
				$extension = $candidate;
				break;
			}
		}
		if ( null === $extension || ! current_user_can( 'activate_plugin', $extension['plugin'] ) ) {
			wp_die( esc_html__( 'You cannot activate this plugin.', 'ran-booster' ) );
		}
		check_admin_referer( 'activate-plugin_' . $extension['plugin'] );
		$url = add_query_arg(
			array(
				'page'                         => 'ran-booster-extensions',
				'ran_booster_extension_id'     => $id,
				'ran_booster_extension_result' => 'activation_failed',
			),
			is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
		);
		if ( $extension['active'] ) {
			$url = add_query_arg( 'ran_booster_extension_result', 'activated', $url );
		} elseif ( 'Installed, inactive' === $extension['state'] && ! ( is_multisite() && is_network_only_plugin( $extension['plugin'] ) ) ) {
			$result = activate_plugin( $extension['plugin'], $url, false );
			if ( is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'plugin_php_incompatible', 'plugin_wp_incompatible', 'plugin_wp_php_incompatible', 'plugin_missing_dependencies' ), true ) ) {
				$url = add_query_arg( 'ran_booster_extension_result', $result->get_error_code(), $url );
			} elseif ( ! is_wp_error( $result ) && is_plugin_active( $extension['plugin'] ) ) {
				$url = add_query_arg( 'ran_booster_extension_result', 'activated', $url );
			}
		}
		wp_safe_redirect( $url );
		exit;
	}

	/** Register native updates for installed fixed-catalogue extensions under the shared request-local operation guard. */
	public function register_extension_updates(): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		( new \RAN\WordPress\ExtensionUpdates(
			$this->service( \RAN\WordPress\ManagedReleaseUpdaterRegistrar::class ),
			fn ( string $plugin ): bool => null !== $this->service( 'RAN\\Storage\\PluginRepository' )->native_recovery_record( $plugin ),
			// Registers during plugin load, so it must not translate display text.
			fn (): array => $this->extension_cards( get_plugins(), false ),
			$this->service( \RAN\RepositoryProvider\ProviderRegistrationContext::class )->operation_allowed( ... ),
			self::register_extension_updates_unavailable_notice( ... )
		) )->register();
	}

	/** Register the admin-shell warning shown when native extension updates are unavailable in this build. */
	public static function register_extension_updates_unavailable_notice(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action(
			'admin_notices',
			static function (): void {
				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				if ( ! is_object( $screen ) || ! in_array( $screen->id, array( 'plugins', \RAN\Admin\AdminRoutes::submenu_hook( 'ran-booster-extensions' ) ), true ) ) {
					return;
				}
				\RAN\Admin\BoosterNoticeScope::render(
					static function (): void {
						// The Extensions screen always loads the static Notice CSS; Plugins keeps the mounted markup.
						$booster = \RAN\Admin\BoosterNoticeScope::is_booster_screen();
						echo '<div class="' . esc_attr( 'notice notice-warning' . ( $booster ? ' inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning' : '' ) ) . '" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning" data-ran-booster-ui-notice-scope="global"><div' . ( $booster ? ' class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description"' : '' ) . ' data-ran-booster-ui-notice-content><p>' . esc_html__( 'Native extension updates are unavailable in this Booster build. Update Booster, or download the selected ZIP from More Details for manual replacement.', 'ran-booster' ) . '</p></div>' . ( $booster ? \RAN\Admin\Component\NoticeIcon::markup( 'warning' ) : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- NoticeIcon::markup() escapes its path data; every other value is escaped here.
					}
				);
			}
		);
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
					'RAN_BOOSTER_PROVIDER_API_VERSION' => 15,
					'RAN_BOOSTER_ADDON_API_VERSION'    => 17,
				),
				'release_version'         => '0.1.0-beta.21',
				'manual_install_url'      => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/releases/tag/v0.1.0-beta.21',
				'asset_url'               => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/releases/download/v0.1.0-beta.21/ran-booster-bitbucket-0.1.0-beta.21.zip',
				'asset_sha256'            => '5f79fa367afb7a5389f81964c95a1cc8f5d2f9a7d7f314c34d399c9952acdaca',
				'repository'              => 'RocketsAreNostalgic/ran-booster-bitbucket',
				'repository_id'           => '1312284489',
				'canonical_update_uri'    => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket',
				'docs_url'                => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket#readme',
				'support_url'             => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues',
			),
			array(
				'id'                   => 'ran-booster-wp-pusher-migrator',
				'name'                 => 'WP Pusher Migrator',
				'description'          => self::text( $translated, static fn (): string => __( 'Move WP Pusher packages into Booster without reinstalling.', 'ran-booster' ) ),
				'details'              => self::text( $translated, static fn (): string => __( 'Adopted packages start with deployments disabled.', 'ran-booster' ) ),
				'features'             => self::texts(
					$translated,
					static fn (): array => array(
						__( 'Migrator removes each WP Pusher entry only after Booster verifies the adopted package with deployments disabled.', 'ran-booster' ),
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
				'image'                => 'wp-pusher-migrator.svg',
				'availability'         => self::text( $translated, static fn (): string => __( 'Free', 'ran-booster' ) ),
				'required_apis'        => array(
					'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5,
					'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
				),
				'release_version'      => '0.1.0-beta.13',
				'manual_install_url'   => 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/releases/tag/v0.1.0-beta.13',
				'asset_url'            => 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/releases/download/v0.1.0-beta.13/ran-booster-wp-pusher-migrator-0.1.0-beta.13.zip',
				'asset_sha256'         => '85bd03de78d7c7588315302052a0d531f7582ded850350f5378c801fab5cb103',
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

	/** @param array<string, array<string, mixed>> $installed_plugins
	 *  @param bool $translated False when called while the plugin loads, before translations are available;
	 *                          the catalogue facts and state are complete, only display text is left empty.
	 *  @return list<array<string, mixed>>
	 */
	private function extension_cards( array $installed_plugins, bool $translated = true ): array {
		$catalogue = self::extension_declarations( $translated );

		foreach ( $catalogue as &$extension ) {
			$installed                = array_key_exists( $extension['plugin'], $installed_plugins );
			$installed_version        = $installed && is_string( $installed_plugins[ $extension['plugin'] ]['Version'] ?? null ) ? $installed_plugins[ $extension['plugin'] ]['Version'] : '';
			$release_version          = $extension['release_version'];
			$network_active_available = function_exists( __NAMESPACE__ . '\\is_plugin_active_for_network' ) || function_exists( 'is_plugin_active_for_network' );
			$active                   = $installed && ( is_plugin_active( $extension['plugin'] ) || ( $network_active_available && is_plugin_active_for_network( $extension['plugin'] ) ) );
			$compatible               = true;
			foreach ( $extension['required_apis'] as $marker => $version ) {
				if ( ! defined( $marker ) || constant( $marker ) !== $version ) {
					$compatible = false;
					break;
				}
			}

			$installed_release_status = ! $installed
				? 'selected'
				: ( ! class_exists( ReleaseVersion::class, false )
					? 'unknown'
					: match ( ReleaseVersion::relationship( $installed_version, $release_version ) ) {
						ReleaseVersion::RELATIONSHIP_SAME  => 'selected',
						ReleaseVersion::RELATIONSHIP_OLDER => 'older',
						ReleaseVersion::RELATIONSHIP_NEWER => 'newer',
						default                            => 'unknown',
					} );

			$extension['installed_name']                = $installed && is_string( $installed_plugins[ $extension['plugin'] ]['Name'] ?? null ) ? $installed_plugins[ $extension['plugin'] ]['Name'] : $extension['name'];
			$extension['installed']                     = $installed;
			$extension['active']                        = $active;
			$extension['image_url']                     = trailingslashit( $this->booster_url ?? '' ) . 'assets/extensions/' . $extension['image'];
			$extension['banner_url']                    = $this->extension_banner_url( $extension['id'], '772x250' );
			$extension['banner_2x_url']                 = '' === $extension['banner_url'] ? '' : $this->extension_banner_url( $extension['id'], '1544x500' );
			$extension['compatible']                    = $compatible;
			$extension['installed_version']             = $installed_version;
			$extension['installed_release_status']      = $installed_release_status;
			$extension['selected_release_is_installed'] = 'selected' === $installed_release_status;
			$extension['compatibility_label']           = $translated
				? $this->extension_compatibility_label( $compatible, $installed_release_status, $release_version, $installed_version )
				: '';
			$extension['state']                         = ! $installed
				? 'Not installed'
				: ( ! $compatible ? 'Incompatible' : ( $active ? 'Active' : 'Installed, inactive' ) );
			$extension['state_kind']                    = $installed && ! $compatible ? 'error' : ( $active ? 'ok' : 'neutral' );
		}
		unset( $extension );

		return $catalogue;
	}

	private function extension_compatibility_label( bool $compatible, string $installed_release_status, string $release_version, string $installed_version ): string {
		if ( ! $compatible ) {
			return sprintf(
				/* translators: %s: Selected extension release version. */
				__( 'The selected version %s release requires a different version of Booster. Review its documentation before installing or updating.', 'ran-booster' ),
				$release_version
			);
		}
		if ( 'older' === $installed_release_status ) {
			return sprintf(
				/* translators: 1: Selected extension release version, 2: Installed extension version. */
				__( 'The selected version %1$s release is compatible with your version of Booster. Your installed version %2$s is older; update it in Plugins.', 'ran-booster' ),
				$release_version,
				$installed_version
			);
		}
		if ( 'newer' === $installed_release_status ) {
			return sprintf(
				/* translators: 1: Selected extension release version, 2: Installed extension version. */
				__( 'The selected version %1$s release is compatible with your version of Booster. Your installed version %2$s is newer and has not been qualified for this catalogue. Review it in Plugins.', 'ran-booster' ),
				$release_version,
				$installed_version
			);
		}
		if ( 'unknown' === $installed_release_status ) {
			return sprintf(
				/* translators: %s: Selected extension release version. */
				__( 'The selected version %s release is compatible with your version of Booster. The installed extension version could not be verified; review it in Plugins before updating.', 'ran-booster' ),
				$release_version
			);
		}

		return __( 'Compatible with your version of Booster', 'ran-booster' );
	}

	/**
	 * Optional marketing banner shipped at
	 * assets/extensions/<id>/banner-<size>.<webp|png|jpg>; empty when absent.
	 */
	private function extension_banner_url( string $id, string $size ): string {
		$relative = 'assets/extensions/' . $id . '/banner-' . $size . '.';
		foreach ( array( 'webp', 'png', 'jpg' ) as $format ) {
			if ( is_file( trailingslashit( $this->booster_path ?? '' ) . $relative . $format ) ) {
				return trailingslashit( $this->booster_url ?? '' ) . $relative . $format;
			}
		}

		return '';
	}

	/** @return string */
	public function get_name() {
		return 'Booster';
	}

	/**
	 * Filled equivalents of assets/nozzle-sm-menu-three-rings.svg. Each ring uses
	 * its original radius plus/minus half its stroke width; even-odd holes let
	 * WordPress recolor fills without filling the source's transparent centres.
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
		if ( $own_file === $plugin_file || \RAN\Deployment\PackageMutationGuard::is_booster_plugin_file( $plugin_file ) ) {
			if ( ! is_multisite() ) {
				$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=ran-booster-transporter#ran-booster-portability-export' ) ) . '">' . esc_html__( 'Export settings before deleting', 'ran-booster' ) . '</a>';
			}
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
		if ( $own_file === $plugin_file || \RAN\Deployment\PackageMutationGuard::is_booster_plugin_file( $plugin_file ) ) {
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
				&& \RAN\Admin\PackageConnectionEligibility::is_supported_theme_stylesheet( $stylesheet ) ) {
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
	 * @param array{managed: array<string, Package>|null, eligibility: \RAN\Admin\PackageConnectionEligibility|null} $state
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
		$connection  = null !== $eligibility && \RAN\Admin\PackageConnectionEligibility::is_supported_identifier( $type, $identifier )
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
	 * @return array{managed: array<string, Package>|null, eligibility: \RAN\Admin\PackageConnectionEligibility|null}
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
		$eligibility = null;
		$capability  = 'plugin' === $type ? 'install_plugins' : 'install_themes';
		if ( \RAN\Runtime\RuntimeSupport::current()->allows_managed_operations() && current_user_can( $capability ) ) {
			try {
				$providers = array_values( $this->service( ProviderRegistry::class )->metadata() );
			} catch ( \Throwable ) {
				$providers = array();
			}
			$eligibility = new \RAN\Admin\PackageConnectionEligibility(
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
				$evidence ??= $this->service( \RAN\Admin\RepositoryBranchCheckEvidenceStore::class );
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
			$menu_style_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-menu.css';
			wp_register_style(
				'ran-booster-menu',
				trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-menu.css',
				array(),
				$this->asset_version( $menu_style_path )
			);
			wp_enqueue_style( 'ran-booster-menu' );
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

		$script_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster.js';

		$secure_inputs_script_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-secure-inputs.js';

		$portability_script_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-portability.js';

		$enhanced_mutation_script_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-enhanced-mutations.js';

		$package_script_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-packages.js';

		$repository_picker_script_path    = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-repository-picker.js';
		$script_version                   = $this->asset_version( $script_path );
		$secure_inputs_script_version     = $this->asset_version( $secure_inputs_script_path );
		$portability_script_version       = $this->asset_version( $portability_script_path );
		$enhanced_mutation_script_version = $this->asset_version( $enhanced_mutation_script_path );
		$package_script_version           = $this->asset_version( $package_script_path );
		$repository_picker_script_version = $this->asset_version( $repository_picker_script_path );
		$script_dependencies              = array();
		$requested_tab                    = null;
		$is_transporter_page              = 'ran-booster-transporter' === $page_slug;
		$is_package_page                  = in_array( $page_slug, self::PACKAGE_PAGE_SLUGS, true );
		$should_enqueue_portability       = false;
		$should_enqueue_htmx              = $is_transporter_page || 'ran-booster-settings' === $page_slug || $is_package_page;

		if ( 'ran-booster' === $page_slug || $is_transporter_page ) {
			// Read-only allowlisted navigation state; no action is performed from this value.
			if ( $is_transporter_page ) {
				$requested_tab = 'portability';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
			} elseif ( isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ) {
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bounded list/navigation state does not authorize a mutation.
					$requested_tab = sanitize_key( wp_unslash( $_GET['tab'] ) );
			}

			if ( $this->is_provider_admin_tab( $requested_tab ) || in_array( $requested_tab, array( 'portability', 'troubleshooting' ), true ) ) {
				$should_enqueue_htmx = true;
			}
		}

		if ( $should_enqueue_htmx ) {

			$htmx_path    = trailingslashit( $this->booster_path ?? '' ) . 'assets/lib/htmx/htmx.min.js';
			$htmx_version = $this->asset_version( $htmx_path );

			wp_register_script(
				'ran-booster-htmx',
				trailingslashit( $this->booster_url ?? '' ) . 'assets/lib/htmx/htmx.min.js',
				array(),
				$htmx_version,
				true
			);
			wp_enqueue_script( 'ran-booster-htmx' );
			$script_dependencies[] = 'ran-booster-htmx';
		}

		$style_dependencies = array();

		$admin_shell_style_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-admin-shell.css';
		wp_register_style(
			'ran-booster-admin-shell',
			trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-admin-shell.css',
			array(),
			$this->asset_version( $admin_shell_style_path )
		);
		wp_enqueue_style( 'ran-booster-admin-shell' );
		$style_dependencies[] = 'ran-booster-admin-shell';
		foreach ( self::ADMIN_STYLE_COMPONENTS as $style_component ) {

			$style_component_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster/' . $style_component;
			$style_handle         = '80-responsive.css' === $style_component
				? 'ran-booster-styles'
				: 'ran-booster-' . basename( $style_component, '.css' );

			wp_register_style(
				$style_handle,
				trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster/' . $style_component,
				'ran-booster-styles' === $style_handle ? array_merge( $style_dependencies, array( 'ran-booster-wp-ui-static' ) ) : $style_dependencies,
				$this->asset_version( $style_component_path )
			);
			$style_dependencies = array( $style_handle );
		}
		$wp_ui_static_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/lib/ran-booster-wp-ui-static.css';
		wp_register_style(
			'ran-booster-wp-ui-static',
			trailingslashit( $this->booster_url ?? '' ) . 'assets/lib/ran-booster-wp-ui-static.css',
			array( $this->design_tokens_handle() ),
			$this->asset_version( $wp_ui_static_path )
		);
		wp_enqueue_style( 'ran-booster-styles' );
		wp_enqueue_style( 'wp-components' );
		$provider_dialog = 'ran-booster' === $page_slug && $this->is_provider_admin_tab( $requested_tab );
		// Settings, Troubleshooting and Transporter background hints use the shared Popover (#783).
		$popover_screen = $is_transporter_page || 'ran-booster-settings' === $page_slug || ( 'ran-booster' === $page_slug && 'troubleshooting' === $requested_tab );
		$this->load_ui_assets( $provider_dialog || $popover_screen || $is_package_page || 'ran-booster-extensions' === $page_slug );
		if ( $provider_dialog ) {
			wp_enqueue_script( 'ran-booster-dialog' );
		}
		if ( $popover_screen ) {
			$popover_script_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-popover.js';
			wp_enqueue_script( 'ran-booster-popover', trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-popover.js', array( 'wp-element' ), $this->asset_version( $popover_script_path ), true );
		}
		if ( 'ran-booster-settings' === $page_slug ) {
			wp_enqueue_script( 'ran-booster-settings', trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-settings.js', array( 'wp-i18n', 'ran-booster-cards', 'ran-booster-announce' ), $this->asset_version( trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-settings.js' ), true );
			wp_set_script_translations( 'ran-booster-settings', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );
		}

		if ( 'ran-booster-extensions' === $page_slug ) {
			// More Details opens its server-rendered section in the shared Dialog.
			$extensions_script_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-extensions.js';
			$this->register_announce_script();
			$this->register_feedback_script();
			wp_enqueue_script(
				'ran-booster-extensions',
				trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-extensions.js',
				array( 'ran-booster-dialog', 'ran-booster-announce', 'ran-booster-feedback' ),
				$this->asset_version( $extensions_script_path ),
				true
			);
			return;
		}

		$this->register_announce_script();
		$this->register_notice_script();
		$this->register_rate_limit_script();
		wp_register_script( 'ran-booster-js', trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster.js', array_merge( $script_dependencies, array( 'wp-i18n', 'ran-booster-rate-limit' ) ), $script_version, true );

		wp_set_script_translations( 'ran-booster-js', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );
		wp_register_script(
			'ran-booster-secure-inputs',
			trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-secure-inputs.js',
			array( 'ran-booster-js', 'wp-i18n' ),
			$secure_inputs_script_version,
			true
		);

		wp_set_script_translations( 'ran-booster-secure-inputs', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );
		$this->register_feedback_script();
		wp_register_script(
			'ran-booster-enhanced-mutations',
			trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-enhanced-mutations.js',
			array( 'ran-booster-js', 'ran-booster-announce', 'ran-booster-feedback', 'ran-booster-notice', 'wp-i18n' ),
			$enhanced_mutation_script_version,
			true
		);

		wp_set_script_translations( 'ran-booster-enhanced-mutations', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );
		wp_register_script(
			'ran-booster-packages',
			trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-packages.js',
			array( 'ran-booster-enhanced-mutations', 'ran-booster-notice', 'wp-i18n', 'ran-booster-cards' ),
			$package_script_version,
			true
		);

		wp_set_script_translations( 'ran-booster-packages', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );
		wp_register_script(
			'ran-booster-repository-picker',
			trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-repository-picker.js',
			array( 'ran-booster-js', 'ran-booster-announce', 'ran-booster-notice', 'ran-booster-rate-limit', 'wp-i18n' ),
			$repository_picker_script_version,
			true
		);

		wp_set_script_translations( 'ran-booster-repository-picker', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );

		if ( 'ran-booster' === $page_slug || $is_transporter_page || 'ran-booster-settings' === $page_slug ) {

			$onboarding_path    = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-onboarding.css';
			$onboarding_version = $this->asset_version( $onboarding_path );

			wp_register_style( 'ran-booster-onboarding', trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-onboarding.css', array( 'ran-booster-styles' ), $onboarding_version );
			wp_enqueue_style( 'ran-booster-onboarding' );

			if ( 'documentation' === $requested_tab ) {

				$documentation_path    = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-documentation.css';
				$documentation_version = $this->asset_version( $documentation_path );

				wp_register_style( 'ran-booster-documentation', trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-documentation.css', array( 'ran-booster-styles' ), $documentation_version );
				wp_enqueue_style( 'ran-booster-documentation' );
			}

			if ( 'portability' === $requested_tab ) {
				wp_register_script(
					'ran-booster-portability',
					trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-portability.js',
					array( 'ran-booster-secure-inputs', 'ran-booster-enhanced-mutations', 'ran-booster-notice', 'wp-i18n' ),
					$portability_script_version,
					true
				);

				wp_set_script_translations( 'ran-booster-portability', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );
				wp_localize_script(
					'ran-booster-portability',
					'ranBoosterPortability',
					array(
						'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					)
				);
				$should_enqueue_portability = true;
			}
		}

		if ( in_array(
			$page_slug,
			array(
				'ran-booster',
				'ran-booster-plugins-create',
				'ran-booster-themes-create',
			),
			true
		) ) {
			$this->load_notice_preference_script(
				'ranBoosterDevelopmentSafetyNotice',
				\RAN\Admin\DevelopmentSafetyNoticeController::AJAX_ACTION,
				\RAN\Admin\DevelopmentSafetyNoticeController::NONCE_ACTION
			);
		}

		if ( $is_package_page ) {
			// The picker offers only choices the current user can save (#1350).
			$package_settings = \RAN\Admin\CredentialAuthority::package_choices( $this->service( 'RAN\\Admin\\ProviderSettingsPresenter' )->build_package_form() );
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

		if ( in_array( $page_slug, self::PACKAGE_INDEX_PAGE_SLUGS, true ) ) {
			wp_localize_script(
				'ran-booster-packages',
				'ranBoosterPackageProgress',
				array(
					'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
					'action'   => \RAN\Admin\PackageUpdateProgressController::AJAX_ACTION,
					'nonce'    => wp_create_nonce( \RAN\Admin\PackageUpdateProgressController::NONCE_ACTION ),
					'interval' => 3000,
					'maxPolls' => 200,
					'labels'   => array(
						'queued'             => __( 'Queued', 'ran-booster' ),
						'running'            => __( 'Running', 'ran-booster' ),
						'succeeded'          => __( 'Succeeded', 'ran-booster' ),
						'failed'             => __( 'Failed', 'ran-booster' ),
						'skipped'            => __( 'Skipped', 'ran-booster' ),
						'needsAttention'     => __( 'Needs attention', 'ran-booster' ),
						'queuedButton'       => __( 'Reinstall queued', 'ran-booster' ),
						'updatingButton'     => __( 'Reinstall in progress…', 'ran-booster' ),
						'successMessage'     => __( 'Package reinstalled.', 'ran-booster' ),
						'failureMessage'     => __( 'Package reinstall failed. Review deployment activity.', 'ran-booster' ),
						'attentionMessage'   => __( 'Package reinstall needs attention. Review deployment activity before retrying.', 'ran-booster' ),
						'unavailableMessage' => __( 'Live reinstall progress is unavailable. Refresh this page to check the latest state.', 'ran-booster' ),
						'summaryActive'      => __( 'Booster reinstalls are in progress. Queued: {queued}. Reinstalling: {running}. Skipped: {skipped}.', 'ran-booster' ),
						'summaryFinished'    => __( 'Booster reinstalls have finished. Review the package statuses below. Skipped: {skipped}.', 'ran-booster' ),
					),
				)
			);
		}

		wp_enqueue_script( 'ran-booster-js' );
		wp_enqueue_script( 'ran-booster-secure-inputs' );
		wp_enqueue_script( 'ran-booster-enhanced-mutations' );
		if ( $should_enqueue_portability ) {
			wp_enqueue_script( 'ran-booster-portability' );
		}
		if ( $is_package_page ) {
			wp_enqueue_script( 'ran-booster-packages' );
			wp_enqueue_script( 'ran-booster-repository-picker' );
		}
	}

	/** Load only the existing Notice profile and runtime for an eligible owned host. */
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
		// The global notices are static Notices drawn with the public Notice's own CSS.
		$static_path = 'assets/lib/ran-booster-wp-ui-static.css';
		wp_register_style(
			'ran-booster-wp-ui-static',
			trailingslashit( $this->booster_url ?? '' ) . $static_path,
			array(),
			$this->asset_version( trailingslashit( $this->booster_path ?? '' ) . $static_path )
		);
		$path = 'assets/ran-booster/25-admin-primitives.css';
		wp_register_style(
			'ran-booster-25-admin-primitives',
			trailingslashit( $this->booster_url ?? '' ) . $path,
			array( $tokens, 'ran-booster-wp-ui-static' ),
			$this->asset_version( trailingslashit( $this->booster_path ?? '' ) . $path )
		);
		wp_enqueue_style( 'ran-booster-25-admin-primitives' );
		$this->load_ui_assets( false );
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
		$path = 'assets/lib/ran-booster-wpds-tokens.css';
		if ( ! wp_style_is( 'ran-booster-wpds-tokens', 'registered' ) ) {
			wp_register_style(
				'ran-booster-wpds-tokens',
				trailingslashit( $this->booster_url ?? '' ) . $path,
				array(),
				$this->asset_version( trailingslashit( $this->booster_path ?? '' ) . $path )
			);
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
			$ui_url = trailingslashit( $this->booster_url ?? '' ) . 'assets/lib/';
			wp_enqueue_script_module( 'ran-booster-ui', $ui_url . $ui_manifest['foundation'], array(), null );
			if ( $has_ui_overlay ) {
				wp_enqueue_script_module( 'ran-booster-ui-overlay', $ui_url . $ui_manifest['overlay'], array( 'ran-booster-ui' ), null );
			}
		}
		wp_enqueue_script(
			'ran-booster-cards',
			trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-cards.js',
			array( 'wp-element', 'react-jsx-runtime', 'wp-i18n', 'wp-a11y' ),
			$this->asset_version( trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-cards.js' ),
			true
		);
		if ( $has_ui_overlay ) {
			$this->register_dialog_script();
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
		$feedback_script_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-feedback.js';
		wp_register_script(
			'ran-booster-feedback',
			trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-feedback.js',
			array( 'wp-a11y', 'wp-i18n', 'wp-element', 'wp-components' ),
			$this->asset_version( $feedback_script_path ),
			true
		);
		wp_set_script_translations( 'ran-booster-feedback', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );
	}

	/** Register the one announcement path for Booster status and error messages. */
	private function register_announce_script(): void {
		$path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-announce.js';
		wp_register_script( 'ran-booster-announce', trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-announce.js', array( 'wp-a11y' ), $this->asset_version( $path ), true );
	}

	/** Register the helper that changes a static Notice's intent in place. */
	private function register_notice_script(): void {
		$path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-notice.js';
		wp_register_script( 'ran-booster-notice', trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-notice.js', array(), $this->asset_version( $path ), true );
	}

	/** Register the shared rate-limit sentence, which shows a provider's retry time on the visitor's clock. */
	private function register_rate_limit_script(): void {
		$path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-rate-limit.js';
		wp_register_script( 'ran-booster-rate-limit', trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-rate-limit.js', array( 'wp-i18n' ), $this->asset_version( $path ), true );
		wp_set_script_translations( 'ran-booster-rate-limit', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );
	}

	/** Register the shared Dialog helper; it stays inert until the overlay module publishes Dialog. */
	private function register_dialog_script(): void {
		$path = trailingslashit( $this->booster_path ?? '' ) . 'assets/ran-booster-dialog.js';
		wp_register_script( 'ran-booster-dialog', trailingslashit( $this->booster_url ?? '' ) . 'assets/ran-booster-dialog.js', array( 'wp-element' ), $this->asset_version( $path ), true );
	}

	private function load_notice_preference_script( string $object_name, string $action, string $nonce_action ): void {
		// The dismissal script only loads beside a visible Booster notice, so
		// its announcement helper loads only there too.
		$this->register_announce_script();
		$path = trailingslashit( $this->booster_path ?? '' ) . 'assets/notice-preference.js';
		wp_register_script( 'ran-booster-notice-preference', trailingslashit( $this->booster_url ?? '' ) . 'assets/notice-preference.js', array( 'ran-booster-announce' ), $this->asset_version( $path ), true );
		wp_localize_script(
			'ran-booster-notice-preference',
			$object_name,
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'action'       => $action,
				'nonce'        => wp_create_nonce( $nonce_action ),
				'errorMessage' => __( 'Booster could not save this notice preference. Please try again.', 'ran-booster' ),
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

		$script_path = trailingslashit( $this->booster_path ?? '' ) . 'assets/native-update-error.js';
		wp_enqueue_script(
			'ran-booster-native-update-error',
			trailingslashit( $this->booster_url ?? '' ) . 'assets/native-update-error.js',
			array( 'jquery', 'updates', 'wp-i18n', 'wp-a11y' ),
			$this->asset_version( $script_path ),
			true
		);
		wp_set_script_translations( 'ran-booster-native-update-error', 'ran-booster', trailingslashit( $this->booster_path ?? '' ) . 'languages' );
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
