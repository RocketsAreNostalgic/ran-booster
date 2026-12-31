<?php
/**
 * Main Booster dashboard tab dispatcher, route-not-found fallback, and isolated add-on tab host.
 *
 * @package RAN\Booster
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! empty( $route_not_found ) && isset( $route_not_found_url ) ) { ?>
	<?php
	\RAN\Admin\Component\AdminNotice::print_text(
		'error',
		__( 'Page not found.', 'ran-booster' ),
		array(
			'actions' => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $route_not_found_url ) . '">' . esc_html__( 'Back to Overview', 'ran-booster' ) . '</a>',
			'global'  => true,
		)
	);
	?>
<?php } elseif ( isset( $add_on_tab, $add_on_context ) && $add_on_tab instanceof \RAN\Admin\AdminAddOnTab && $add_on_context instanceof \RAN\Admin\AdminAddOnContext ) { ?>
	<?php
	$ran_booster_add_on_buffer_level = ob_get_level();
	ob_start();
	try {
		$add_on_tab->render( $add_on_context );
		while ( ob_get_level() > $ran_booster_add_on_buffer_level ) {
			ob_end_flush();
		}
	} catch ( \Throwable $failure ) {
		while ( ob_get_level() > $ran_booster_add_on_buffer_level ) {
			ob_end_clean();
		}
		\RAN\Logging\BoosterLogger::log_exception( 'add-on tab rendering failed', $failure, array( 'step' => 'admin_add_on_render' ) );
		$ran_booster_plugins_url = ( is_multisite() ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' ) ) ? \RAN\Admin\AdminRoutes::admin_url( 'plugins.php' ) : null;
		/* translators: 1: opening link tag to WordPress Plugins, or nothing; 2: closing link tag, or nothing. */
		$ran_booster_add_on_error = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( __( 'This Booster add-on could not render its tab. Check the %1$splugin compatibility%2$s and error log.', 'ran-booster' ), $ran_booster_plugins_url, true, false );
		\RAN\Admin\Component\AdminNotice::print( 'error', '<p>' . wp_kses( $ran_booster_add_on_error, array( 'a' => array( 'href' => true ) ) ) . '</p>', array( 'global' => true ) );
	}
	?>
<?php } else { ?>
	<?php
	/** @var string $tab_view Built-in tab path supplied by Dashboard::get_index() in this branch. */
	require __DIR__ . '/' . $tab_view;
	?>
	<?php
}
