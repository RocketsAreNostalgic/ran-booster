<?php

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Deployment\PackageMutationGuard;
use RAN\Package;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use Throwable;

/**
 * Adds WordPress-native failure notices for affected managed plugins and themes.
 */
final readonly class ManagedPluginFailureRows {

	public function __construct(
		private PluginRepository $plugins,
		private BackgroundDeploymentFailureMonitor $monitor,
		private ?ProviderTabLinks $links = null,
		private ?ThemeRepository $themes = null
	) {
	}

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
			if ( ! $plugin instanceof Package || ! is_string( $plugin->get_identifier() ) || ! is_string( $plugin->get_slug() ) ) {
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
			if ( ! $theme instanceof Package || ! is_string( $theme->get_identifier() ) || ! is_string( $theme->get_slug() ) ) {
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
		?>
		<div class="notice notice-error" data-ran-booster-background-theme-failure-notice>
			<?php foreach ( $affected as $item ) { ?>
				<?php $failure = $item['failure']; ?>
				<p>
					<strong><?php esc_html_e( 'RAN Booster update failed', 'ran-booster' ); ?></strong> —
					<?php echo esc_html( $item['name'] ); ?>:
					<?php echo wp_kses_post( $this->detail_html( $failure ) ); ?>
					<a href="<?php echo esc_url( $this->activity_url( $failure ) ); ?>"><?php esc_html_e( 'Review deployment', 'ran-booster' ); ?></a>
					<?php if ( is_string( $failure['credential_id'] ) && '' !== $failure['credential_id'] && ! PackageMutationGuard::file_mods_disabled() ) { ?>
						<a href="<?php echo esc_url( $this->credential_url( $failure ) ); ?>"><?php esc_html_e( 'Replace credential', 'ran-booster' ); ?></a>
					<?php } ?>
				</p>
			<?php } ?>
		</div>
		<?php
	}

	/** @param array<string, int|string|null> $failure */
	private function render( string $plugin_file, array $failure ): void {
		global $wp_list_table;

		$columns = is_object( $wp_list_table ) && method_exists( $wp_list_table, 'get_column_count' )
			? max( 1, (int) $wp_list_table->get_column_count() )
			: 4;
		$active  = function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin_file ) ? ' active' : '';
		?>
		<tr class="plugin-update-tr<?php echo esc_attr( $active ); ?>" data-plugin="<?php echo esc_attr( $plugin_file ); ?>" data-ran-booster-background-failure-row>
			<td colspan="<?php echo esc_attr( (string) $columns ); ?>" class="plugin-update colspanchange">
				<div class="update-message notice inline notice-error notice-alt" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global">
					<div data-ran-booster-ui-notice-content>
						<p>
							<strong><?php esc_html_e( 'RAN Booster update failed', 'ran-booster' ); ?></strong> —
							<?php echo wp_kses_post( $this->detail_html( $failure ) ); ?>
							<a href="<?php echo esc_url( $this->activity_url( $failure ) ); ?>"><?php esc_html_e( 'Review deployment', 'ran-booster' ); ?></a>
							<?php if ( is_string( $failure['credential_id'] ) && '' !== $failure['credential_id'] && ! PackageMutationGuard::file_mods_disabled() ) { ?>
								<a href="<?php echo esc_url( $this->credential_url( $failure ) ); ?>"><?php esc_html_e( 'Replace credential', 'ran-booster' ); ?></a>
							<?php } ?>
						</p>
					</div>
				</div>
			</td>
		</tr>
		<?php
	}

	/** @param array<string, int|string|null> $failure */
	private function detail_html( array $failure ): string {
		return 'running' === $failure['state']
			? esc_html__( 'Still running. Review it in Activity.', 'ran-booster' )
			: DeploymentOutcomeMessage::for_code_html( (string) $failure['outcome_code'] );
	}

	/** @param array<string, int|string|null> $failure */
	private function activity_url( array $failure ): string {
		return admin_url(
			'admin.php?page=ran-booster&tab=troubleshooting&panel=activity'
			. '&attempt=' . rawurlencode( (string) $failure['attempt_id'] )
			. '&reference=' . rawurlencode( (string) $failure['correlation_id'] )
		);
	}

	/** @param array<string, int|string|null> $failure */
	private function credential_url( array $failure ): string {
		return ProviderTabLinks::link( $this->links, admin_url( 'admin.php' ), (string) $failure['provider'], '&view=credentials&replace_credential=' . rawurlencode( (string) $failure['credential_id'] ) );
	}
}
