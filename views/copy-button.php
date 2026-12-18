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
	<?php \RAN\Admin\Component\AdminIcon::print( 'copy', 'ran-booster-copy-value__icon', 16 ); ?>
	<svg class="ran-booster-copy-value__check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m5 12 4 4L19 6"/></svg>
</button>
