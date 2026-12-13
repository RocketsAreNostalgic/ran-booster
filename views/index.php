<?php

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
	<?php try { ?>
		<?php $add_on_tab->render( $add_on_context ); ?>
	<?php } catch ( \Throwable $failure ) { ?>
		<?php \RAN\Logging\BoosterLogger::log_exception( 'add-on tab rendering failed', $failure, array( 'step' => 'admin_add_on_render' ) ); ?>
		<?php
		\RAN\Admin\Component\AdminNotice::print_text(
			'error',
			__( 'This Booster add-on could not render its tab. Check the plugin compatibility and error log.', 'ran-booster' ),
			array( 'global' => true )
		);
		?>
	<?php } ?>
<?php } else { ?>
	<?php
	/** @var string $tab_view Built-in tab path supplied by Dashboard::get_index() in this branch. */
	require __DIR__ . '/' . $tab_view;
	?>
	<?php
}
