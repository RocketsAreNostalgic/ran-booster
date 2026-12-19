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
	<?php \RAN\Admin\Component\AdminIcon::print( 'check', 'ran-booster-copy-value__check', 16 ); ?>
</button>
