<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller.
/**
 * Shared "Reconcile stopped worker" form and inline error notice for running deployment attempts.
 *
 * @var int|string                                   $reconcile_attempt_id
 * @var string                                       $reconcile_correlation_id
 * @var array{feedback: string, message: string}|null $reconcile_error
 * @var string                                       $reconcile_error_id
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( is_array( $reconcile_error ?? null ) ) {
	\RAN\Admin\Component\AdminNotice::print_text(
		'error',
		(string) $reconcile_error['message'],
		array(
			'id'         => $reconcile_error_id,
			'attributes' => array(
				'data-feedback-key' => (string) $reconcile_error['feedback'],
				'role'              => 'alert',
				'tabindex'          => '-1',
			),
		)
	);
}
?>
<form method="post" action="" data-ran-booster-submit-busy>
	<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-reconcile-deployment-worker' ); ?>
	<input type="hidden" name="ran_booster[action]" value="reconcile-deployment-worker">
	<input type="hidden" name="ran_booster[attempt_id]" value="<?php echo esc_attr( (string) $reconcile_attempt_id ); ?>">
	<input type="hidden" name="ran_booster[correlation_id]" value="<?php echo esc_attr( $reconcile_correlation_id ); ?>">
	<p><label><input type="checkbox" name="ran_booster[confirm_stopped]" value="1" required> <?php esc_html_e( 'I have confirmed that the deployment worker has stopped.', 'ran-booster' ); ?></label></p>
	<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Reconciling…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Reconciling the stopped deployment worker. This can take a few seconds.', 'ran-booster' ); ?>"><?php esc_html_e( 'Reconcile stopped worker', 'ran-booster' ); ?></button>
	<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
</form>
