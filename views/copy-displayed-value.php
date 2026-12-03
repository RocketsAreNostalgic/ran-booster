<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller.
/**
 * @var string $copy_value
 * @var string $copy_label
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}
?>
<span class="ran-booster-copy-value" data-copy-value-tools><code data-copy-value><?php echo esc_html( $copy_value ); ?></code>
<?php
$copy_disabled = '' === $copy_value;
require __DIR__ . '/copy-button.php';
?>
<span class="ran-booster-copy-value__status" data-copy-value-status role="status" aria-live="polite" aria-atomic="true" data-copied-message="<?php esc_attr_e( 'Copied to the clipboard.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The value is selected; use your browser copy command.', 'ran-booster' ); ?>"></span></span>
