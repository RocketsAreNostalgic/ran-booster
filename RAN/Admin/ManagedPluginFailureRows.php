<?php
/**
 * Failure notices for managed plugins and themes on the WordPress Plugins and Themes screens.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\WebhookManagementAdminUrl;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\PackageMutationGuard;
use RAN\Package;
use RAN\Secrets\CredentialAuthority;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use Throwable;

/**
 * Adds WordPress-native failure notices for affected managed plugins and themes.
 */
final readonly class ManagedPluginFailureRows {

	/** Outcome codes where replacing the attached credential is the primary recovery action. */
	private const array CREDENTIAL_RECOVERY_CODES = array(
		DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED,
		DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED,
		DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING,
		DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID,
	);

	public function __construct(
		private PluginRepository $plugins,
		private BackgroundDeploymentFailureMonitor $monitor,
		private ?ProviderTabLinks $links = null,
		private ?ThemeRepository $themes = null
	) {
	}

	/** Surface managed-plugin update failures and stuck runs under each plugin's row on the Plugins screen. */
	public function register(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		try {
			$plugins = $this->plugins->all_booster_plugins();
		} catch ( Throwable ) {
			return;
		}

		foreach ( $plugins as $plugin ) {
			if ( ! $plugin instanceof Package ) {
				continue;
			}
			$failure = $this->monitor->for_package( 'plugin', $plugin->get_slug() );
			if ( null === $failure ) {
				continue;
			}
			$file = $plugin->get_identifier();
			add_action(
				'after_plugin_row_' . $file,
				function ( string $plugin_file ) use ( $failure ): void {
					$this->render( $plugin_file, $failure );
				},
				10,
				1
			);
		}
	}

	/** Surface managed-theme update failures and stuck runs on WordPress's Themes screen (#892). */
	public function register_themes(): void {
		if ( null === $this->themes
			|| ! current_user_can( 'update_themes' )
			|| ( new DeploymentAdminPresenter( $this->monitor ) )->should_render() ) {
			return;
		}

		try {
			$themes = $this->themes->all_booster_themes();
		} catch ( Throwable ) {
			return;
		}

		$affected = array();
		foreach ( $themes as $theme ) {
			if ( ! $theme instanceof Package ) {
				continue;
			}
			$failure = $this->monitor->for_package( 'theme', $theme->get_slug() );
			if ( null === $failure ) {
				continue;
			}
			$name       = $theme->get_display_name();
			$affected[] = array(
				'name'    => '' !== $name ? $name : $theme->get_slug(),
				'failure' => $failure,
			);
		}

		if ( array() === $affected ) {
			return;
		}

		$multisite = ( function_exists( __NAMESPACE__ . '\\is_multisite' ) || function_exists( 'is_multisite' ) ) && is_multisite();
		add_action(
			$multisite ? 'network_admin_notices' : 'admin_notices',
			function () use ( $affected ): void {
				$this->render_theme_failures( $affected );
			}
		);
	}

	/** @param list<array{name: string, failure: array<string, int|string|null>}> $affected */
	private function render_theme_failures( array $affected ): void {
		$body = '';
		foreach ( $affected as $item ) {
			$body .= '<p><strong>' . esc_html__( 'RAN Booster update failed', 'ran-booster' ) . '</strong> — '
				. esc_html( $item['name'] ) . ': '
				. $this->failure_body_html( $item['failure'] )
				. '</p>';
		}
		wp_admin_notice(
			$body,
			array(
				'type'           => 'error',
				'attributes'     => array( 'data-ran-booster-background-theme-failure-notice' ),
				'paragraph_wrap' => false,
			)
		);
	}

	/** @param array<string, int|string|null> $failure */
	private function render( string $plugin_file, array $failure ): void {
		global $wp_list_table;

		$columns = is_object( $wp_list_table ) && method_exists( $wp_list_table, 'get_column_count' )
			? max( 1, (int) $wp_list_table->get_column_count() )
			: 4;
		$active  = function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin_file ) ? ' active' : '';
		$message = '<strong>' . esc_html__( 'RAN Booster update failed', 'ran-booster' ) . '</strong> — '
			. $this->failure_body_html( $failure );
		?>
		<tr class="plugin-update-tr<?php echo esc_attr( $active ); ?>" data-plugin="<?php echo esc_attr( $plugin_file ); ?>" data-ran-booster-background-failure-row>
			<td colspan="<?php echo esc_attr( (string) $columns ); ?>" class="plugin-update colspanchange">
				<?php
				wp_admin_notice(
					$message,
					array(
						'type'               => 'error',
						'additional_classes' => array( 'update-message', 'inline', 'notice-alt' ),
					)
				);
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Build escaped HTML for one plugin-row or theme-notice failure body led by its primary recovery link.
	 *
	 * @param array<string, int|string|null> $failure
	 */
	private function failure_body_html( array $failure ): string {
		$can_view_activity = current_user_can( 'manage_options' );
		if ( 'running' === $failure['state'] ) {
			return wp_kses(
				WebhookDisplayModel::link_sentence(
					/* translators: 1: opening link tag to deployment attempt in Activity, or nothing; 2: closing link tag, or nothing. */
					__( 'Still running. Review it in %1$sActivity%2$s.', 'ran-booster' ),
					$can_view_activity ? $this->activity_url( $failure ) : null,
					true,
					false
				),
				array( 'a' => array( 'href' => true ) )
			);
		}

		$outcome_code = (string) $failure['outcome_code'];
		$html         = wp_kses_post( DeploymentOutcomeMessage::for_code_html( $outcome_code ) );
		if ( 1 === preg_match( '/<a(?:\s|>)/i', $html ) ) {
			return $html;
		}

		$can_replace_credential = is_string( $failure['credential_id'] )
			&& '' !== $failure['credential_id']
			&& ! PackageMutationGuard::file_mods_disabled()
			&& CredentialAuthority::held();
		if ( $can_replace_credential && in_array( $outcome_code, self::CREDENTIAL_RECOVERY_CODES, true ) ) {
			return $html . ' <a href="' . esc_url( $this->credential_url( $failure ) ) . '">' . esc_html__( 'Replace credential', 'ran-booster' ) . '</a>';
		}

		if ( $can_view_activity ) {
			$html .= ' <a href="' . esc_url( $this->activity_url( $failure ) ) . '">' . esc_html__( 'Review deployment', 'ran-booster' ) . '</a>';
		}

		return $html;
	}

	/** @param array<string, int|string|null> $failure */
	private function activity_url( array $failure ): string {
		return WebhookManagementAdminUrl::for_path( 'admin.php' )
			. '?page=ran-booster&tab=troubleshooting&panel=activity'
			. '&attempt=' . rawurlencode( (string) $failure['attempt_id'] )
			. '&reference=' . rawurlencode( (string) $failure['correlation_id'] );
	}

	/** @param array<string, int|string|null> $failure */
	private function credential_url( array $failure ): string {
		return ProviderTabLinks::link( $this->links, WebhookManagementAdminUrl::for_path( 'admin.php' ), (string) $failure['provider'], '&view=credentials&replace_credential=' . rawurlencode( (string) $failure['credential_id'] ) );
	}
}
