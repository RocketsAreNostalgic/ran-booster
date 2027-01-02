<?php

/**
 * Plugin Name: RAN Booster
 * Plugin URI: https://github.com/RocketsAreNostalgic/ran-booster
 * Description: Repository deployment management for WordPress themes and plugins.
 * x-release-please-start-version
 * Version: 1.0.0-beta.63
 * x-release-please-end
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * Author: Rockets Are Nostalgic
 * Author URI: https://github.com/RocketsAreNostalgic
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ran-booster
 * Domain Path: /languages
 * Update URI: https://github.com/RocketsAreNostalgic/ran-booster
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! function_exists( 'ran_booster_render_unsupported_php_notice' ) ) {
	/** Render an admin error notice when WordPress runs Booster on PHP below 8.3. */
	function ran_booster_render_unsupported_php_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$message = __( 'RAN Booster requires PHP 8.3 or newer and has been paused until PHP is upgraded.', 'ran-booster' );
		if ( function_exists( 'wp_admin_notice' ) ) {
			wp_admin_notice(
				esc_html( $message ),
				array(
					'type'               => 'error',
					'additional_classes' => array( 'ran-booster-unsupported-php-notice' ),
				)
			);
			return;
		}
		echo '<div class="notice notice-error ran-booster-unsupported-php-notice"><p>' . esc_html( $message ) . '</p></div>';
	}
}

if ( version_compare( PHP_VERSION, '8.3.0', '<' ) ) {
	if ( function_exists( 'add_action' ) ) {
		add_action( 'admin_notices', 'ran_booster_render_unsupported_php_notice' );
		add_action( 'network_admin_notices', 'ran_booster_render_unsupported_php_notice' );
	}
	return;
}

if ( ! defined( 'RAN_BOOSTER_VERSION' ) ) {
	define( 'RAN_BOOSTER_VERSION', '1.0.0-beta.63' ); // Release Please: x-release-please-version.
}

if ( ! defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) ) {
	define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 17 );
} elseif ( 17 !== constant( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) ) {
	throw new LogicException( 'RAN Booster Provider API 17 conflicts with an existing API version marker.' );
}

if ( ! defined( 'RAN_BOOSTER_ADDON_API_VERSION' ) ) {
	define( 'RAN_BOOSTER_ADDON_API_VERSION', 18 );
} elseif ( 18 !== constant( 'RAN_BOOSTER_ADDON_API_VERSION' ) ) {
	throw new LogicException( 'RAN Booster Add-on API 18 conflicts with an existing API version marker.' );
}

if ( ! defined( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' ) ) {
	define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );
} elseif ( 3 !== constant( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' ) ) {
	throw new LogicException( 'RAN Booster Admin Interaction API 3 conflicts with an existing API version marker.' );
}

require __DIR__ . '/autoload.php';

use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Admin\ExtensionsController;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Dashboard;
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\PackageArtifactLimit;
use RAN\Runtime\RuntimeSupport;
use RAN\Runtime\UnsupportedMultisiteBootstrap;
use RAN\Storage\Database;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\WordPress\BranchUpdaterBootstrap;
use RAN\WordPress\CoreSelfUpdateNativeTarget;
use RAN\WordPress\CoreSelfUpdatePolicy;
use RAN\WordPress\CoreSelfUpdateCheck;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RAN\WordPress\ReleaseUpdaterBootstrap;
use RAN\WordPress\WordPressOrgUpdateRequestFilter;

if ( ! function_exists( 'ran_booster_table_name' ) ) {
	/** Return the managed packages table name via Core storage. */
	function ran_booster_table_name(): string {
		return Database::packages_table_name();
	}
}

add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'ran-booster', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

$ran_booster_runtime_support = RuntimeSupport::current();
if ( ! defined( 'RAN_BOOSTER_RUNTIME_MODE' ) ) {
	define( 'RAN_BOOSTER_RUNTIME_MODE', $ran_booster_runtime_support->value );
} elseif ( RAN_BOOSTER_RUNTIME_MODE !== $ran_booster_runtime_support->value ) {
	throw new LogicException( 'RAN Booster runtime mode conflicts with an existing runtime marker.' );
}

if ( ! $ran_booster_runtime_support->allows_managed_operations() ) {
	( new UnsupportedMultisiteBootstrap( __FILE__ ) )->register();

	return;
}
$ran_booster_headers            = get_file_data(
	__FILE__,
	array(
		'author'     => 'Author',
		'author_uri' => 'Author URI',
		'version'    => 'Version',
	),
	'plugin'
);
$ran_booster_version            = (string) ( $ran_booster_headers['version'] ?? '' );
$ran_booster_self_update_policy = CoreSelfUpdatePolicy::detect( __FILE__, $ran_booster_version );
BranchUpdaterBootstrap::register();
$ran_booster_release_updater = ReleaseUpdaterBootstrap::register();
if ( ! defined( 'RAN_BOOSTER_PORTABILITY_API_VERSION' ) ) {
	define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', PortabilityFacade::API_VERSION );
} elseif ( PortabilityFacade::API_VERSION !== constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION' ) ) {
	throw new LogicException( sprintf( 'RAN Booster Portability API %d conflicts with an existing API version marker.', (int) PortabilityFacade::API_VERSION ) );
}
$ran_booster_core_development_notice = new CoreSelfUpdateDevelopmentNotice( $ran_booster_self_update_policy );
$ran_booster_core_development_notice->register();

( static function () use ( $ran_booster_core_development_notice, $ran_booster_headers, $ran_booster_self_update_policy, $ran_booster_release_updater, $ran_booster_version ): void {
	$ran_booster_container             = new CoreContainer();
	$ran_booster_runtime               = new Booster( $ran_booster_container );
	$ran_booster_runtime->booster_path = plugin_dir_path( __FILE__ );
	$ran_booster_runtime->booster_url  = plugin_dir_url( __FILE__ );
	( new BoosterServiceProvider() )->register( $ran_booster_container, $ran_booster_runtime, $ran_booster_release_updater, plugin_basename( __FILE__ ), $ran_booster_headers );
	$ran_booster_container->bind( CoreSelfUpdatePolicy::class, $ran_booster_self_update_policy );
	$ran_booster_container->bind( CoreSelfUpdateDevelopmentNotice::class, $ran_booster_core_development_notice );
	register_activation_hook( __FILE__, array( $ran_booster_runtime, 'activate' ) );
	register_deactivation_hook( __FILE__, array( $ran_booster_runtime, 'deactivate' ) );

	add_action(
		'plugins_loaded',
		static function () use ( $ran_booster_container, $ran_booster_headers, $ran_booster_runtime, $ran_booster_self_update_policy, $ran_booster_version ): void {
			// All plugins have now had an opportunity to attach their provider
			// registration callback. No provider consumer is resolved before this
			// extension seam closes and the registry is sealed.
			$provider_registry = $ran_booster_container->make( ProviderRegistry::class );
			$release_seal      = $provider_registry->guard_registration_seal();
			try {
				do_action( 'ran_booster_register_providers', $provider_registry );
			} catch ( Throwable $exception ) {
				\RAN\Logging\BoosterLogger::log_exception(
					'provider registration listener failed',
					$exception,
					array(
						'step'  => 'provider_registration',
						'event' => 'ran_booster_register_providers',
					)
				);
			} finally {
				$release_seal();
				$provider_registry->seal();
			}

			$core_channel        = str_contains( $ran_booster_version, '-' ) ? 'prerelease' : 'stable';
			$core_version        = static fn (): string => (string) ( get_file_data( __FILE__, array( 'version' => 'Version' ), 'plugin' )['version'] ?? '' );
			$core_policy         = static fn (): CoreSelfUpdatePolicy => CoreSelfUpdatePolicy::detect( __FILE__, $core_version(), true );
			$core_release_target = null;
			$core_check          = null;
			try {
				$update_policy = $ran_booster_self_update_policy->allows_native_discovery()
					? 'manual'
					: ( defined( CoreSelfUpdatePolicy::CONFIGURATION ) ? 'forced-off' : 'disabled' );
				$registrar     = $ran_booster_container->make( ManagedReleaseUpdaterRegistrar::class )->with_operation_guard(
					static fn (): bool => $core_policy()->allows_native_discovery()
				)->with_descriptor_admission(
					static function ( $descriptor = null ) use ( $core_policy ): bool {
						if ( ! $core_policy()->allows_native_discovery() || ! is_object( $descriptor ) ) {
							return false;
						}
						$to_array = array( $descriptor, 'to_array' );
						if ( ! is_callable( $to_array ) ) {
							return false;
						}
						try {
							$facts = \Closure::fromCallable( $to_array )();
						} catch ( Throwable $descriptor_error ) {
							unset( $descriptor_error );
							return false;
						}
						if ( ! is_array( $facts ) ) {
							return false;
						}
						$repository_identity = $facts['repository_identity'] ?? null;
						$artifact_sha256     = $facts['artifact_sha256'] ?? null;

						return is_string( $repository_identity )
							&& hash_equals( '1319710173', $repository_identity )
							&& is_string( $artifact_sha256 )
							&& 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $artifact_sha256 );
					}
				);
				if ( null === $registrar ) {
					throw new LogicException( 'The selected release updater cannot enforce Core self-update admission.' );
				}
				$core_updater            = $registrar->plugin(
					__FILE__,
					'RocketsAreNostalgic/ran-booster',
					'1319710173',
					'github',
					$core_channel,
					$update_policy,
					null,
					PackageArtifactLimit::resolve()
				);
					$core_release_target = new CoreSelfUpdateNativeTarget( $core_updater );
				if ( ! $core_release_target->register() ) {
					$core_release_target = null;
				} else {
					$ran_booster_container
						->make( ManagedReleaseTargetRegistrar::class )
						->reserve_core_self_update_target( plugin_basename( __FILE__ ) );
					$core_check = new CoreSelfUpdateCheck( $core_release_target, static fn (): bool => $core_policy()->allows_native_discovery(), plugin_basename( __FILE__ ), $core_channel );
					$ran_booster_container->bind( CoreSelfUpdateCheck::class, $core_check );
				}
			} catch ( Throwable $exception ) {
				\RAN\Logging\BoosterLogger::log_exception(
					'core self-update target registration unavailable',
					$exception,
					array( 'step' => 'core_self_update_target_registration' )
				);
			}
			if ( function_exists( 'add_filter' ) ) {
				$core_unavailable = static fn (): bool => null === $core_release_target || ! $core_release_target->status()->active;
				$core_identifier  = plugin_basename( __FILE__ );
				$matches_core     = static function ( array $hook_extra ) use ( $core_identifier ): bool {
					if ( 'update' !== ( $hook_extra['action'] ?? null ) || 'plugin' !== ( $hook_extra['type'] ?? null ) ) {
						return false;
					}
					return ( $hook_extra['plugin'] ?? null ) === $core_identifier
						|| ( is_array( $hook_extra['plugins'] ?? null ) && in_array( $core_identifier, $hook_extra['plugins'], true ) );
				};
				$denied_update    = static fn (): \WP_Error => new \WP_Error(
					'ran_booster_native_update_core_registration_unavailable',
					__( 'The Core update is unavailable because its updater is not active.', 'ran-booster' )
				);
				add_filter(
					'site_transient_update_plugins',
					static function ( $transient ) use ( $core_identifier, $core_unavailable ) {
						if ( $core_unavailable() && is_object( $transient ) && is_array( $transient->response ?? null ) ) {
							unset( $transient->response[ $core_identifier ] );
						}
						return $transient;
					},
					PHP_INT_MAX
				);
				add_filter(
					'upgrader_pre_download',
					static function ( $reply, string $package, object $upgrader, array $hook_extra ) use ( $matches_core, $denied_update, $core_unavailable ) {
						unset( $package, $upgrader );
						return $matches_core( $hook_extra ) && $core_unavailable() ? $denied_update() : $reply;
					},
					PHP_INT_MIN,
					4
				);
				add_filter(
					'upgrader_pre_install',
					static function ( $reply, array $hook_extra ) use ( $matches_core, $denied_update, $core_unavailable ) {
						return $matches_core( $hook_extra ) && $core_unavailable() ? $denied_update() : $reply;
					},
					PHP_INT_MIN,
					2
				);
			}
			$ran_booster_container->bind(
				CoreSelfUpdateStatus::class,
				new CoreSelfUpdateStatus(
					$core_policy,
					$core_release_target,
					$core_check,
					static fn (): string => ManagedReleaseTargetRegistrar::cached_offer_version( 'plugin', plugin_basename( __FILE__ ), $core_version() )
				)
			);

			// Release targets join the package broker after every provider is
			// available and after the request-local updater selects its runtime.
			try {
				$ran_booster_container->make( ManagedReleaseTargetRegistrar::class )->register();
			} catch ( Throwable $exception ) {
				\RAN\Logging\BoosterLogger::log_exception(
					'managed release target registration unavailable',
					$exception,
					array( 'step' => 'managed_release_target_registration' )
				);
			}
			( new ExtensionsController( $ran_booster_container, (string) $ran_booster_runtime->booster_path, (string) $ran_booster_runtime->booster_url ) )->register_updates();

			$portability       = $ran_booster_container->make( PortabilityFacade::class );
			$admin_interaction = $ran_booster_container->make( AdminInteractionFacade::class );
			if ( Booster::should_register_admin_hooks() ) {
				add_action(
					'plugins_loaded',
					static function () use ( $ran_booster_container ): void {
						// Provider release controls remain available even when native updater activation fails.
						$ran_booster_container->make( ReleaseManagementControls::class )->register();
					},
					PHP_INT_MAX
				);
				$ran_booster_container->make( RepositoryWebhookManagementControls::class )->register();
			}
			$add_on_registry = new AdminAddOnRegistry( RAN_BOOSTER_ADDON_API_VERSION );
			$add_on_registry->dispatch_registration();
			$ran_booster_container->bind( AdminAddOnRegistry::class, $add_on_registry );

			try {
				do_action( 'ran_booster_admin_interaction_ready', $admin_interaction );
			} catch ( Throwable $failure ) {
				\RAN\Logging\BoosterLogger::log_exception(
					'add-on service listener failed',
					$failure,
					array(
						'source' => 'admin',
						'step'   => 'add_on_service_ready',
						'event'  => 'ran_booster_admin_interaction_ready',
					)
				);
			}

			try {
				do_action( 'ran_booster_portability_ready', $portability );
			} catch ( Throwable $failure ) {
				\RAN\Logging\BoosterLogger::log_exception(
					'add-on service listener failed',
					$failure,
					array(
						'source' => 'admin',
						'step'   => 'add_on_service_ready',
						'event'  => 'ran_booster_portability_ready',
					)
				);
			}

			$ran_booster_dashboard_factory = static function ( CoreContainer $container ) use ( $ran_booster_headers, $ran_booster_runtime ): Dashboard {
				$dashboard = new Dashboard(
					$container->make( Database::class ),
					$container->make( \RAN\Storage\PluginRepository::class ),
					$ran_booster_runtime,
					$container->make( \RAN\Storage\ThemeRepository::class ),
					$container->make( \RAN\Admin\ProviderSettingsPresenter::class ),
					$container->make( \RAN\Troubleshooting\TroubleshootingService::class ),
					$container->make( \RAN\Admin\AdminTabRegistry::class ),
					$container->make( \RAN\Admin\ProviderDocumentationPresenter::class ),
					$container->make( \RAN\PackageOperationService::class ),
					$container->make( \RAN\Deployment\DeploymentAttemptRepository::class ),
					$container->make( \RAN\Logging\TemporaryDebugCapture::class ),
					$container->make( \RAN\Secrets\SecretsStorageProvisioner::class ),
					$container->make( AdminAddOnRegistry::class ),
					$container->make( RepositoryWebhookManagementControls::class ),
					$container->make( CoreSelfUpdateDevelopmentNotice::class ),
					$container->make( \RAN\PackageRemoval\PackageRemovalService::class ),
					$container->make( \RAN\Activity\ActivityStore::class ),
					$container->make( \RAN\Settings\GeneralPreferenceStore::class ),
					$container->make( \RAN\Admin\GitHubVisibility::class ),
					$container->make( CoreSelfUpdateStatus::class ),
					$container->make( \RAN\Admin\CredentialExpiryNotice::class ),
					$container->make( ProviderRegistry::class ),
					$container->make( \RAN\Admin\WebhookManagement\WebhookReadiness::class ),
					$container->make( ReleaseManagementControls::class ),
					$container->make( \RAN\Admin\RepositoryPickerController::class ),
					$container->make( \RAN\Admin\DeploymentAdminPresenter::class ),
					$container->make( \RAN\Admin\PackageAdminController::class ),
					$container->make( \RAN\Admin\PortabilityController::class ),
					$container->make( \RAN\Advisories\AdvisoryService::class )
				);
				$dashboard->set_plugin_headers( $ran_booster_headers );

				return $dashboard;
			};
			$ran_booster_container->bind( Dashboard::class, $ran_booster_dashboard_factory, true );
			$ran_booster_runtime->init();
		},
		100
	);

	$ran_booster_update_request_filter = new WordPressOrgUpdateRequestFilter(
		$ran_booster_container->make( Database::class ),
		$ran_booster_container->make( 'RAN\Storage\PluginRepository' ),
		$ran_booster_container->make( 'RAN\Storage\ThemeRepository' ),
		plugin_basename( __FILE__ )
	);
	add_filter( 'http_request_args', array( $ran_booster_update_request_filter, 'plugins' ), 5, 2 );
	add_filter( 'http_request_args', array( $ran_booster_update_request_filter, 'themes' ), 5, 2 );
} )();
