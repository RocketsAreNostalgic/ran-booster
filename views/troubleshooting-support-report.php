<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.
/**
 * @var array<string,mixed> $troubleshooting
 * @var string $troubleshooting_base
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}
$report_generated   = ! empty( $troubleshooting['report_generated'] );
$report_json        = $report_generated && is_string( $troubleshooting['report'] ?? null ) ? $troubleshooting['report'] : '';
$plain_text_summary = '' !== $report_json ? \RAN\Troubleshooting\SupportReport::plain_text_summary( $report_json ) : '';
?>
<div class="ran-booster-troubleshooting__panel-header">
	<h3 class="ran-booster-section__title"><?php esc_html_e( 'Diagnostic report', 'ran-booster' ); ?></h3>
	<div class="ran-booster-popover-anchor">
		<p class="ran-booster-section__description description"><?php esc_html_e( 'Generate a local, sanitized report. Never transmitted or logged.', 'ran-booster' ); ?></p>
		<?php \RAN\Admin\Component\Popover::print( __( 'What the diagnostic report includes', 'ran-booster' ), '<p>' . esc_html__( 'Suitably authorized administrators also receive fresh basic diagnostics, which may contact admitted providers without selecting credentials or repositories. Diagnostic runs from the last hour are included automatically.', 'ran-booster' ) . '</p>' ); ?>
	</div>
</div>
<form method="post" action="<?php echo esc_url( $troubleshooting_base . '&panel=support-report' ); ?>" data-copy-value-tools data-ran-booster-submit-busy>
	<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-generate-support-report' ); ?>
	<input type="hidden" name="ran_booster[action]" value="generate-support-report">
	<p><label for="ran-booster-troubleshooting-report"><strong><?php esc_html_e( 'Sanitized JSON preview', 'ran-booster' ); ?></strong></label></p>
	<div class="ran-booster-troubleshooting__report-field">
		<textarea id="ran-booster-troubleshooting-report" class="large-text code" rows="16" data-copy-value readonly placeholder="<?php esc_attr_e( 'No report generated yet.', 'ran-booster' ); ?>"><?php echo esc_textarea( $report_generated ? ( $troubleshooting['report'] ?? '' ) : '' ); ?></textarea>
		<?php
		$copy_label    = __( 'Copy JSON report', 'ran-booster' );
		$copy_disabled = ! $report_generated || '' === ( $troubleshooting['report'] ?? '' );
		require __DIR__ . '/copy-button.php';
		?>
	</div>
	<p data-copy-value-status role="status" aria-live="polite" aria-atomic="true" data-copied-message="<?php esc_attr_e( 'Diagnostic report copied to the clipboard.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The report is selected; use your browser copy command.', 'ran-booster' ); ?>" data-download-failed-message="<?php esc_attr_e( 'Download failed. Select the report and save it manually.', 'ran-booster' ); ?>"></p>
<?php ob_start(); ?>
		<p><?php esc_html_e( 'Diagnostic runs from the last hour are included automatically.', 'ran-booster' ); ?></p>
		<p>
			<?php
			echo wp_kses(
				\RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence(
					/* translators: 1: opening link tag to Logging, or nothing; 2: closing link tag, or nothing. */
					__( 'Logging captures Booster events only. If evidence is missing, start %1$sLogging%2$s, reproduce the problem, then generate another report. Earlier events cannot be recovered.', 'ran-booster' ),
					current_user_can( 'manage_options' ) ? $troubleshooting_base . '&panel=logging' : null,
					true,
					false
				),
				array( 'a' => array( 'href' => true ) )
			);
			?>
		</p>
		<p><?php esc_html_e( 'If administration cannot load, use WordPress recovery mode or inspect the PHP and web-server error logs on the server. External server logs are not collected.', 'ran-booster' ); ?></p>
<?php
\RAN\Admin\Component\AdminDisclosure::print(
	'troubleshooting-evidence',
	__( 'Evidence and recovery guidance', 'ran-booster' ),
	(string) ob_get_clean(),
	array(
		'classes'      => array( 'ran-booster-troubleshooting__support-disclosure' ),
		'body_classes' => array( 'ran-booster-troubleshooting__disclosure-body' ),
	)
);
?>
	<div class="ran-booster-card-footer">
		<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Generating…', 'ran-booster' ); ?>" data-ran-booster-busy-message="<?php esc_attr_e( 'Generating the diagnostic report. This can take a few seconds.', 'ran-booster' ); ?>"><?php esc_html_e( 'Generate diagnostic report', 'ran-booster' ); ?></button>
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' hide-if-no-js' ); ?>" data-support-report-summary-copy data-support-report-summary="<?php echo esc_attr( $plain_text_summary ); ?>" data-copied-message="<?php esc_attr_e( 'Plain-text summary copied to the clipboard.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. Copy the diagnostic report manually.', 'ran-booster' ); ?>"<?php disabled( '' === $plain_text_summary ); ?>><?php \RAN\Admin\Component\AdminIcon::print( 'copy', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Copy plain-text summary', 'ran-booster' ); ?></span></button>
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' hide-if-no-js' ); ?>" data-support-report-download data-support-report-filename="<?php echo esc_attr( $report_generated ? ( $troubleshooting['report_filename'] ?? '' ) : '' ); ?>"<?php disabled( ! $report_generated ); ?>><?php \RAN\Admin\Component\AdminIcon::print( 'download', 'ran-booster-icon--muted', 15 ); ?><span><?php esc_html_e( 'Download JSON report', 'ran-booster' ); ?></span></button>
		<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
	</div>
</form>
