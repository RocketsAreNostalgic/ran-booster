<?php
/**
 * Recovery-only bootstrap used in place of Booster's normal runtime on Multisite.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Runtime;

use RAN\Deployment\WordPressWorkerWakeup;

/**
 * Registers only the recovery lifecycle allowed on unsupported Multisite.
 */
final class UnsupportedMultisiteBootstrap {

	private const RECOVERY_DOCUMENT = 'views/multisite-recovery.html';

	private bool $notice_rendered = false;


	public function __construct( private readonly string $plugin_file ) {
	}

	public function register(): void {

		register_activation_hook( $this->plugin_file, array( $this, 'activate' ) );

		register_deactivation_hook( $this->plugin_file, array( $this, 'deactivate' ) );
		add_action( 'network_admin_notices', array( $this, 'render_notice' ) );
	}

	public function activate(): void {
		wp_die(
			esc_html__(
				'Booster does not support WordPress Multisite in this release. Use a single-site WordPress installation.',
				'ran-booster'
			)
		);
	}

	public function deactivate(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( WordPressWorkerWakeup::HOOK, array() );
		}
	}

	/** Prints the recovery notice at most once per request, only for users who can manage network plugins. */
	public function render_notice(): void {
		if ( ! current_user_can( 'manage_network_plugins' ) || $this->notice_rendered ) {
			return;
		}
		$this->notice_rendered = true;
		$body                  = '<p><strong>' . esc_html__( 'Booster does not support WordPress Multisite in this release.', 'ran-booster' ) . '</strong></p>'
			. '<p>' . esc_html__( 'Package management and background deployments are paused. While this Multisite safety mode is active, Booster does not intentionally change shared plugin or theme files.', 'ran-booster' ) . '</p>'
			. '<p>' . esc_html__( 'Back up the database, WordPress configuration and Booster private storage before recovery. Deactivate Booster network-wide before changing or restoring the installation. Do not delete Booster tables, its encryption key or encrypted secrets file as a workaround.', 'ran-booster' ) . '</p>'
			. '<p>' . esc_html__( 'Booster itself may still be updated manually through WordPress Updates. Managed package updates remain paused until the site is restored to single-site WordPress or a future Multisite-compatible Booster release is installed.', 'ran-booster' ) . '</p>'
			. '<p><a href="' . esc_url( $this->recovery_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Read the Multisite recovery guide', 'ran-booster' ) . '<span class="screen-reader-text">' . esc_html__( ' (opens in a new tab)', 'ran-booster' ) . '</span></a></p>';
		wp_admin_notice(
			$body,
			array(
				'type'           => 'warning',
				'dismissible'    => true,
				'attributes'     => array( 'data-ran-booster-unsupported-multisite-notice' ),
				'paragraph_wrap' => false,
			)
		);
	}

	private function recovery_url(): string {

		return plugin_dir_url( $this->plugin_file ) . self::RECOVERY_DOCUMENT;
	}
}
