<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Shared server-rendered no-JS confirmation step for package administration actions.
 *
 * @var array{
 *     kind: string,
 *     heading: string,
 *     descriptions: list<string>,
 *     confirm_intent?: 'danger'|'primary',
 *     confirm_label: string,
 *     cancel_url: string,
 *     form_action: string,
 *     hidden_fields: array<string, string>
 * } $package_confirm_action
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$package_confirm_button_classes = 'danger' === ( $package_confirm_action['confirm_intent'] ?? '' )
	|| str_contains( $package_confirm_action['kind'], 'delete' )
	|| str_contains( $package_confirm_action['kind'], 'remove' )
	|| str_contains( $package_confirm_action['kind'], 'stop-managing' )
	|| str_contains( $package_confirm_action['kind'], 'reinstall' )
	? \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' )
	: \RAN\Admin\Component\ButtonClasses::primary();
?>
<div class="ran-booster-card ran-booster-package-confirm-card" data-ran-booster-card="package-confirm"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
<section class="ran-booster-confirm-action" data-ran-booster-confirm-action="<?php echo esc_attr( $package_confirm_action['kind'] ); ?>" aria-labelledby="ran-booster-package-confirm-action-heading">
	<h3 id="ran-booster-package-confirm-action-heading" class="ran-booster-dialog__title"><?php echo esc_html( $package_confirm_action['heading'] ); ?></h3>
	<form method="post" action="<?php echo esc_url( $package_confirm_action['form_action'] ); ?>" class="ran-booster-confirm-action__form">
		<?php foreach ( $package_confirm_action['hidden_fields'] as $field_name => $field_value ) { ?>
			<input type="hidden" name="<?php echo esc_attr( $field_name ); ?>" value="<?php echo htmlspecialchars( $field_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like confirmation fields such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
		<?php } ?>
		<?php foreach ( $package_confirm_action['descriptions'] as $description ) { ?>
			<p><?php echo esc_html( $description ); ?></p>
		<?php } ?>
		<div class="ran-booster-confirm-action__actions">
			<a href="<?php echo esc_url( $package_confirm_action['cancel_url'] ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true ) ); ?>" data-ran-booster-confirm-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
			<button type="submit" class="<?php echo esc_attr( $package_confirm_button_classes ); ?>" data-ran-booster-confirm-submit><?php echo esc_html( $package_confirm_action['confirm_label'] ); ?></button>
		</div>
	</form>
</section>
</div></div></div>
