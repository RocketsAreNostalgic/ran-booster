<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.
/**
 * Shared masked webhook secret field: password input with embedded eye toggle,
 * optional generate button, and copy icon button. Eye stays hidden and copy
 * stays disabled while empty so a saved secret is never shown or copied.
 *
 * @var string      $secret_field_id
 * @var string      $secret_field_name
 * @var string      $secret_field_error_target
 * @var string      $secret_field_describedby
 * @var string      $secret_field_placeholder
 * @var string|null $secret_field_add_placeholder
 * @var bool|null   $secret_field_show_generate
 * @var bool|null   $secret_field_disabled
 * @var bool|null   $secret_field_required
 * @var string|null $secret_field_format
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$secret_add_placeholder = isset( $secret_field_add_placeholder ) && is_string( $secret_field_add_placeholder )
	? $secret_field_add_placeholder
	: $secret_field_placeholder;
$secret_show_generate   = isset( $secret_field_show_generate ) && true === $secret_field_show_generate;
$secret_input_disabled  = isset( $secret_field_disabled ) && true === $secret_field_disabled;
$secret_input_required  = isset( $secret_field_required ) && true === $secret_field_required;
$secret_generate_format = isset( $secret_field_format ) && \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS === $secret_field_format
	? \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS
	: '';
?>
<span class="ran-booster-portability__password-control">
	<span class="wp-pwd ran-booster-secret-field">
		<input id="<?php echo esc_attr( $secret_field_id ); ?>" type="password" name="<?php echo esc_attr( $secret_field_name ); ?>" class="ran-booster-secret-input" minlength="32" maxlength="512" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" placeholder="<?php echo esc_attr( $secret_field_placeholder ); ?>" data-add-placeholder="<?php echo esc_attr( $secret_add_placeholder ); ?>" data-error-target="<?php echo esc_attr( $secret_field_error_target ); ?>"<?php echo '' !== $secret_field_describedby ? ' aria-describedby="' . esc_attr( $secret_field_describedby ) . '"' : ''; ?> data-webhook-secret-input data-copy-value="trim"<?php echo $secret_input_required ? ' required' : ''; ?><?php disabled( $secret_input_disabled ); ?>>
		<button type="button" class="wp-hide-pw ran-booster-portability__password-visibility" data-webhook-secret-visibility data-show-label="<?php esc_attr_e( 'Show secret', 'ran-booster' ); ?>" data-hide-label="<?php esc_attr_e( 'Hide secret', 'ran-booster' ); ?>" aria-controls="<?php echo esc_attr( $secret_field_id ); ?>" aria-label="<?php esc_attr_e( 'Show secret', 'ran-booster' ); ?>" aria-pressed="false" title="<?php esc_attr_e( 'Show secret', 'ran-booster' ); ?>" hidden disabled><span class="ran-booster-secret-visibility-icon" data-webhook-secret-visibility-icon data-icon-state="eye" aria-hidden="true"><?php \RAN\Admin\Component\AdminIcon::print( 'eye', '', 16 ); ?></span></button>
	</span>
	<span class="ran-booster-portability__password-actions">
		<?php if ( $secret_show_generate ) { ?>
			<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' hide-if-no-js' ); ?>" data-webhook-secret-generate<?php echo '' !== $secret_generate_format ? ' data-ran-booster-secret-format="' . esc_attr( $secret_generate_format ) . '"' : ''; ?>><?php esc_html_e( 'Generate secret', 'ran-booster' ); ?></button>
		<?php } ?>
		<?php
		$copy_label    = __( 'Copy secret', 'ran-booster' );
		$copy_disabled = true;
		require dirname( __DIR__ ) . '/copy-button.php';
		?>
	</span>
</span>
