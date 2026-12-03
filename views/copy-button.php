<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller.
/**
 * @var bool   $copy_disabled
 * @var string $copy_label
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}
?>
<button type="button" class="button ran-booster-copy-value__button hide-if-no-js" data-copy-value-button aria-label="<?php echo esc_attr( $copy_label ); ?>" title="<?php echo esc_attr( $copy_label ); ?>"<?php disabled( $copy_disabled ); ?>>
	<svg class="ran-booster-copy-value__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/></svg>
	<svg class="ran-booster-copy-value__check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m5 12 4 4L19 6"/></svg>
</button>
