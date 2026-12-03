<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller.
/**
 * @var string $snippet_value
 * @var string $snippet_label
 * @var string $snippet_copy_label
 * @var int    $snippet_rows Optional textarea rows; defaults to 4 and is reset after each render.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}
$snippet_textarea_rows = isset( $snippet_rows ) && is_int( $snippet_rows ) && $snippet_rows > 0 ? $snippet_rows : 4;
unset( $snippet_rows );
?>
<div class="ran-booster-setup-snippet" data-copy-value-tools>
	<div class="ran-booster-troubleshooting__report-field">
		<textarea class="large-text code" rows="<?php echo esc_attr( (string) $snippet_textarea_rows ); ?>" data-copy-value readonly aria-label="<?php echo esc_attr( $snippet_label ); ?>"><?php echo esc_textarea( $snippet_value ); ?></textarea>
		<?php
		$copy_label    = $snippet_copy_label;
		$copy_disabled = '' === $snippet_value;
		require __DIR__ . '/copy-button.php';
		?>
	</div>
	<span data-copy-value-status role="status" aria-live="polite" aria-atomic="true" data-copied-message="<?php esc_attr_e( 'Copied to the clipboard.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The text is selected; use your browser copy command.', 'ran-booster' ); ?>"></span>
</div>
