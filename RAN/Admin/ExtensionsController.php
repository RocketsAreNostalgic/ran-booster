<?php
/**
 * Admin controller for Booster's fixed Extensions catalogue, install/activate handlers, and native extension updates.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Component\AdminNotice;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\WordPress\ExtensionUpdates;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;

/**
 * Renders the fixed Extensions catalogue, handles capability- and nonce-checked install/activate requests,
 * and registers native WordPress updates for installed catalogued extensions.
 *
 * @internal Extensions admin surface and update wiring owned by Core.
 */
final readonly class ExtensionsController {

	public function __construct(
		private CoreContainer $container,
		private string $booster_path = '',
		private string $booster_url = ''
	) {}

	/** Render the fixed, release-bundled Extensions catalogue. */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		try {
			if ( ! function_exists( __NAMESPACE__ . '\\get_plugins' ) && ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}

			$installed_plugins = get_plugins();
			$extensions        = $this->cards( is_array( $installed_plugins ) ? $installed_plugins : array() );
			$plugins_url       = is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
			$this->container->make( 'RAN\\Dashboard' )->get_extensions( $extensions, $plugins_url );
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
				<?php
				$installation_url = ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) )
					. '?page=ran-booster&tab=troubleshooting&panel=installation';
				AdminNotice::print(
					'error',
					'<p>' . wp_kses(
						WebhookDisplayModel::link_sentence(
							/* translators: 1: opening link tag to Installation; 2: closing link tag. */
							__( 'Extensions are temporarily unavailable. Reload the page or check the %1$sBooster installation%2$s.', 'ran-booster' ),
							$installation_url,
							true,
							false
						),
						array( 'a' => array( 'href' => true ) )
					) . '</p>',
					array(
						'inline' => false,
						'global' => true,
					)
				);
				?>
			</div>
			<?php
		}
	}

	/** Install only a selected, fixed-catalogue extension. */
	public function install(): void {
		if ( ! AdminHttpTransport::is_post_request() || ! current_user_can( 'manage_options' ) || ! current_user_can( 'install_plugins' ) ) {
			wp_die( esc_html__( 'You cannot install plugins.', 'ran-booster' ) );
		}
		$id = isset( $_POST['extension_id'] ) && is_string( $_POST['extension_id'] ) ? sanitize_key( wp_unslash( $_POST['extension_id'] ) ) : '';
		check_admin_referer( 'ran_booster_extension_install_' . $id );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$installer = new ExtensionInstaller(
			$this->container->make( WordPressUpdaterLock::class ),
			$this->container->make( WordPressCorePackageExecutor::class ),
			fn (): array => $this->cards( get_plugins() )
		);
		wp_safe_redirect( self::extensions_redirect_url( $id, $installer->install( $id ) ) );
		exit;
	}

	/** Activate only an installed catalogue extension using WordPress's native checks. */
	public function activate(): void {
		if ( ! AdminHttpTransport::is_post_request() || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot activate plugins.', 'ran-booster' ) );
		}
		$id = isset( $_POST['extension_id'] ) && is_string( $_POST['extension_id'] ) ? sanitize_key( wp_unslash( $_POST['extension_id'] ) ) : '';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$extension = null;
		foreach ( $this->cards( get_plugins() ) as $candidate ) {
			if ( $candidate['id'] === $id ) {
				$extension = $candidate;
				break;
			}
		}
		if ( null === $extension || ! current_user_can( 'activate_plugin', $extension['plugin'] ) ) {
			wp_die( esc_html__( 'You cannot activate this plugin.', 'ran-booster' ) );
		}
		check_admin_referer( 'activate-plugin_' . $extension['plugin'] );
		$url = self::extensions_redirect_url( $id, 'activation_failed' );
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
	public function register_updates(): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		( new ExtensionUpdates(
			$this->container->make( ManagedReleaseUpdaterRegistrar::class ),
			fn ( string $plugin ): bool => null !== $this->container->make( 'RAN\\Storage\\PluginRepository' )->native_recovery_record( $plugin ),
			// Registers during plugin load, so it must not translate display text.
			fn (): array => $this->cards( get_plugins(), false ),
			$this->container->make( ProviderRegistrationContext::class )->operation_allowed( ... ),
			self::register_updates_unavailable_notice( ... )
		) )->register();
	}

	/** Register the admin-shell warning shown when native extension updates are unavailable in this build. */
	public static function register_updates_unavailable_notice(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action(
			'admin_notices',
			static function (): void {
				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				if ( ! is_object( $screen ) || ! in_array( $screen->id, array( 'plugins', AdminRoutes::submenu_hook( 'ran-booster-extensions' ) ), true ) ) {
					return;
				}
				BoosterNoticeScope::render(
					static function (): void {
						$is_booster = BoosterNoticeScope::is_booster_screen();
						$sentence   = $is_booster
							/* translators: 1: opening link tag to WordPress Updates, or nothing; 2: closing link tag, or nothing. */
							? __( 'Native extension updates are unavailable in this Booster build. %1$sUpdate Booster%2$s, or download the selected ZIP from More Details for manual replacement.', 'ran-booster' )
							/* translators: 1: opening link tag to Booster Extensions, or nothing; 2: closing link tag, or nothing. */
							: __( 'Native extension updates are unavailable in this Booster build. Update Booster, or download the selected ZIP from %1$sBooster Extensions%2$s for manual replacement.', 'ran-booster' );
						$url  = $is_booster
							? ( current_user_can( 'update_plugins' ) ? AdminRoutes::admin_url( 'update-core.php' ) : null )
							: ( current_user_can( 'manage_options' ) ? AdminRoutes::admin_url( 'admin.php?page=ran-booster-extensions' ) : null );
						$html = wp_kses( WebhookDisplayModel::link_sentence( $sentence, $url, true, false ), array( 'a' => array( 'href' => true ) ) );
						// The Extensions screen loads static Notice CSS; Plugins uses a native WordPress admin notice.
						if ( $is_booster ) {
							AdminNotice::print( 'warning', '<p>' . $html . '</p>', array( 'global' => true ) );
						} else {
							wp_admin_notice( $html, array( 'type' => 'warning' ) );
						}
					}
				);
			}
		);
	}

	/**
	 * Build runtime card projections for the fixed extension catalogue.
	 *
	 * @param array<string, array<string, mixed>> $installed_plugins
	 * @param bool                                $translated False while the plugin loads before translations are available;
	 *                                                        catalogue facts and state remain complete while display text stays empty.
	 * @return list<array<string, mixed>>
	 */
	public function cards( array $installed_plugins, bool $translated = true ): array {
		$catalogue                = Booster::extension_declarations( $translated );
		$network_active_available = function_exists( __NAMESPACE__ . '\\is_plugin_active_for_network' ) || function_exists( 'is_plugin_active_for_network' );

		foreach ( $catalogue as &$extension ) {
			$installed         = array_key_exists( $extension['plugin'], $installed_plugins );
			$installed_version = $installed && is_string( $installed_plugins[ $extension['plugin'] ]['Version'] ?? null ) ? $installed_plugins[ $extension['plugin'] ]['Version'] : '';
			$release_version   = $extension['release_version'];
			$active            = $installed && ( is_plugin_active( $extension['plugin'] ) || ( $network_active_available && is_plugin_active_for_network( $extension['plugin'] ) ) );
			$compatible        = true;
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
			$extension['image_url']                     = trailingslashit( $this->booster_url ) . 'assets/extensions/' . $extension['image'];
			$extension['banner_url']                    = $this->banner_url( $extension['id'], '772x250' );
			$extension['banner_2x_url']                 = '' === $extension['banner_url'] ? '' : $this->banner_url( $extension['id'], '1544x500' );
			$extension['compatible']                    = $compatible;
			$extension['installed_version']             = $installed_version;
			$extension['installed_release_status']      = $installed_release_status;
			$extension['selected_release_is_installed'] = 'selected' === $installed_release_status;
			$extension_title                            = is_string( $extension['title'] ?? null ) && '' !== $extension['title'] ? $extension['title'] : (string) $extension['name'];
			$extension['compatibility_label']           = $translated
				? $this->format_compatibility_label( $compatible, $installed_release_status, $release_version, $installed_version )
				: '';
			$extension['compatibility_label_html']      = $translated && $compatible && in_array( $installed_release_status, array( 'older', 'newer', 'unknown' ), true ) && function_exists( 'esc_html' )
				? $this->format_compatibility_label( $compatible, $installed_release_status, $release_version, $installed_version, $extension['installed_name'], $extension_title, true )
				: '';
			$extension['state']                         = ! $installed
				? 'Not installed'
				: ( ! $compatible ? 'Incompatible' : ( $active ? 'Active' : 'Installed, inactive' ) );
			$extension['state_kind']                    = $installed && ! $compatible ? 'error' : ( $active ? 'ok' : 'neutral' );
		}
		unset( $extension );

		return $catalogue;
	}

	/**
	 * Single copy source for extension compatibility text, optionally rendering an escaped inline Plugins link.
	 */
	private function format_compatibility_label(
		bool $compatible,
		string $installed_release_status,
		string $release_version,
		string $installed_version,
		string $installed_name = '',
		string $extension_title = '',
		bool $as_html = false
	): string {
		$format = static fn ( string $text ): string => $as_html ? esc_html( $text ) : $text;
		if ( ! $compatible ) {
			return sprintf(
				/* translators: %s: Selected extension release version. */
				$format( __( 'The selected version %s release requires a different version of Booster. Review its documentation before installing or updating.', 'ran-booster' ) ),
				$format( $release_version )
			);
		}

		$link_open  = '';
		$link_close = '';
		if ( $as_html && in_array( $installed_release_status, array( 'older', 'newer', 'unknown' ), true ) ) {
			$is_multisite       = is_multisite();
			$can_manage_plugins = $is_multisite ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' );
			if ( $can_manage_plugins ) {
				$plugins_url = add_query_arg(
					's',
					rawurlencode( $installed_name ),
					$is_multisite ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' )
				);
				$link_open   = '<a href="' . esc_url( $plugins_url ) . '">';
				$link_close  = '' !== $extension_title
					? '<span class="screen-reader-text">: ' . esc_html( $extension_title ) . '</span></a>'
					: '</a>';
			}
		}

		return match ( $installed_release_status ) {
			'older'   => sprintf(
				/* translators: 1: Selected extension release version; 2: Installed extension version; 3: opening link tag to Plugins, or nothing; 4: closing link tag, or nothing. */
				$format( __( 'The selected version %1$s release is compatible with your version of Booster. Your installed version %2$s is older; update it in %3$sPlugins%4$s.', 'ran-booster' ) ),
				$format( $release_version ),
				$format( $installed_version ),
				$link_open,
				$link_close
			),
			'newer'   => sprintf(
				/* translators: 1: Selected extension release version; 2: Installed extension version; 3: opening link tag to Plugins, or nothing; 4: closing link tag, or nothing. */
				$format( __( 'The selected version %1$s release is compatible with your version of Booster. Your installed version %2$s is newer and has not been qualified for this catalogue. Review it in %3$sPlugins%4$s.', 'ran-booster' ) ),
				$format( $release_version ),
				$format( $installed_version ),
				$link_open,
				$link_close
			),
			'unknown' => sprintf(
				/* translators: 1: Selected extension release version; 2: opening link tag to Plugins, or nothing; 3: closing link tag, or nothing. */
				$format( __( 'The selected version %1$s release is compatible with your version of Booster. The installed extension version could not be verified; review it in %2$sPlugins%3$s before updating.', 'ran-booster' ) ),
				$format( $release_version ),
				$link_open,
				$link_close
			),
			default   => $format( __( 'Compatible with your version of Booster', 'ran-booster' ) ),
		};
	}

	/** Optional marketing banner shipped at assets/extensions/<id>/banner-<size>.<webp|png|jpg>; empty when absent. */
	private function banner_url( string $id, string $size ): string {
		$relative = 'assets/extensions/' . $id . '/banner-' . $size . '.';
		foreach ( array( 'webp', 'png', 'jpg' ) as $format ) {
			if ( is_file( trailingslashit( $this->booster_path ) . $relative . $format ) ) {
				return trailingslashit( $this->booster_url ) . $relative . $format;
			}
		}

		return '';
	}

	private static function extensions_redirect_url( string $id, string $result ): string {
		return add_query_arg(
			array(
				'page'                         => 'ran-booster-extensions',
				'ran_booster_extension_id'     => $id,
				'ran_booster_extension_result' => $result,
			),
			is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
		);
	}
}
