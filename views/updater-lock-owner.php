<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * View locals supplied by views/notices.php.
 *
 * @var array{token: string, operation: string, started_at: int} $updater_lock_owner
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

// The start time is shown as a fact only; it never stands for proof that the operation stopped.
$lock_started_html = \RAN\Admin\PackageStatusProjection::site_time_html( $updater_lock_owner['started_at'] );
ob_start();
?>
	<?php /* translators: %s: date and time the operation started. */ ?>
	<p><?php printf( esc_html__( 'A Booster package operation started at %s didn’t finish.', 'ran-booster' ), $lock_started_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PackageStatusProjection::site_time_html() escapes every value. ?></p>
	<form method="post" action="" data-hx-boost="false">
		<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-release-updater-lock|' . $updater_lock_owner['token'] ); ?>
		<input type="hidden" name="ran_booster[action]" value="release-updater-lock">
		<input type="hidden" name="ran_booster[lock_token]" value="<?php echo esc_attr( $updater_lock_owner['token'] ); ?>">
		<p><label><input type="checkbox" name="ran_booster[confirm_stopped]" value="1" required> <?php esc_html_e( 'I have confirmed that this operation has stopped.', 'ran-booster' ); ?></label></p>
		<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( true ) . ' ran-wp-ui-notice__action-button' ); ?>"><?php echo esc_html( _x( 'Release', 'release updater lock button', 'ran-booster' ) ); ?></button>
	</form>
<?php
\RAN\Admin\Component\AdminNotice::print( 'warning', (string) ob_get_clean(), array( 'id' => 'ran-booster-updater-lock-owner' ) );
