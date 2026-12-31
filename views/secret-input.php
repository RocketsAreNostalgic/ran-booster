<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.
/**
 * Shared masked secret/password input partial: empty password input with embedded eye toggle,
 * optional generate button, and optional copy button. Never accepts or prints a value attribute.
 *
 * @var array{
 *     id: string,
 *     name: string,
 *     input_class?: string,
 *     minlength?: int,
 *     maxlength?: int,
 *     autocomplete?: string,
 *     autocapitalize?: string,
 *     spellcheck?: string,
 *     placeholder?: string,
 *     error_target?: string,
 *     describedby?: string,
 *     required?: bool,
 *     disabled?: bool,
 *     invalid?: bool,
 *     autofocus?: bool,
 *     input_attributes?: array<string, string|bool>,
 *     visibility_class?: string,
 *     visibility_attr: string,
 *     visibility_icon_attr: string,
 *     show_label: string,
 *     hide_label: string,
 *     visibility_hidden_when_empty?: bool,
 *     wrap_control?: bool,
 *     generate_button?: array{attr: string, label: string, class: string, format?: string}|null,
 *     copy_label?: ?string
 * } $secret_input
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$secret_id               = (string) ( $secret_input['id'] ?? '' );
$secret_name             = (string) ( $secret_input['name'] ?? '' );
$secret_class            = (string) ( $secret_input['input_class'] ?? '' );
$secret_minlength        = isset( $secret_input['minlength'] ) ? (int) $secret_input['minlength'] : null;
$secret_maxlength        = isset( $secret_input['maxlength'] ) ? (int) $secret_input['maxlength'] : null;
$secret_autocomplete     = (string) ( $secret_input['autocomplete'] ?? 'one-time-code' );
$secret_autocapitalize   = isset( $secret_input['autocapitalize'] ) ? (string) $secret_input['autocapitalize'] : null;
$secret_spellcheck       = isset( $secret_input['spellcheck'] ) ? (string) $secret_input['spellcheck'] : null;
$secret_placeholder      = isset( $secret_input['placeholder'] ) ? (string) $secret_input['placeholder'] : null;
$secret_error_target     = (string) ( $secret_input['error_target'] ?? '' );
$secret_describedby      = (string) ( $secret_input['describedby'] ?? '' );
$secret_required         = ! empty( $secret_input['required'] );
$secret_disabled         = ! empty( $secret_input['disabled'] );
$secret_invalid          = ! empty( $secret_input['invalid'] );
$secret_autofocus        = ! empty( $secret_input['autofocus'] );
$secret_extra_attrs      = is_array( $secret_input['input_attributes'] ?? null ) ? $secret_input['input_attributes'] : array();
$secret_visibility_class = (string) ( $secret_input['visibility_class'] ?? 'wp-hide-pw ran-booster-portability__password-visibility' );
$secret_visibility_attr  = (string) ( $secret_input['visibility_attr'] ?? 'data-webhook-secret-visibility' );
$secret_icon_attr        = (string) ( $secret_input['visibility_icon_attr'] ?? 'data-webhook-secret-visibility-icon' );
$secret_show_label       = (string) ( $secret_input['show_label'] ?? __( 'Show secret', 'ran-booster' ) );
$secret_hide_label       = (string) ( $secret_input['hide_label'] ?? __( 'Hide secret', 'ran-booster' ) );
$secret_hide_when_empty  = array_key_exists( 'visibility_hidden_when_empty', $secret_input ) ? ! empty( $secret_input['visibility_hidden_when_empty'] ) : true;
$secret_wrap_control     = array_key_exists( 'wrap_control', $secret_input ) ? ! empty( $secret_input['wrap_control'] ) : true;
$secret_generate_button  = is_array( $secret_input['generate_button'] ?? null ) ? $secret_input['generate_button'] : null;
$secret_copy_label       = is_string( $secret_input['copy_label'] ?? null ) && '' !== $secret_input['copy_label'] ? $secret_input['copy_label'] : null;
$secret_extra_attr_html  = '';
foreach ( $secret_extra_attrs as $secret_attr_name => $secret_attr_value ) {
	$secret_attr_key = strtolower( trim( (string) $secret_attr_name ) );
	if ( 1 !== preg_match( '/\Adata-[a-z0-9-]+\z/', $secret_attr_key ) ) {
		continue;
	}
	if ( true === $secret_attr_value ) {
		$secret_extra_attr_html .= ' ' . $secret_attr_key;
	} elseif ( is_string( $secret_attr_value ) ) {
		$secret_extra_attr_html .= ' ' . $secret_attr_key . '="' . esc_attr( $secret_attr_value ) . '"';
	}
}
$secret_visibility_attr_out = 1 === preg_match( '/\Adata-[a-z0-9-]+\z/', $secret_visibility_attr ) ? ' ' . $secret_visibility_attr : '';
$secret_icon_attr_out       = 1 === preg_match( '/\Adata-[a-z0-9-]+\z/', $secret_icon_attr ) ? ' ' . $secret_icon_attr : '';
?>
<?php if ( $secret_wrap_control ) { ?>
<span class="ran-booster-portability__password-control">
<?php } ?>
	<span class="wp-pwd ran-booster-secret-field">
		<input id="<?php echo esc_attr( $secret_id ); ?>" type="password" name="<?php echo esc_attr( $secret_name ); ?>"<?php echo '' !== $secret_class ? ' class="' . esc_attr( $secret_class ) . '"' : ''; ?><?php echo null !== $secret_minlength ? ' minlength="' . esc_attr( (string) $secret_minlength ) . '"' : ''; ?><?php echo null !== $secret_maxlength ? ' maxlength="' . esc_attr( (string) $secret_maxlength ) . '"' : ''; ?> autocomplete="<?php echo esc_attr( $secret_autocomplete ); ?>"<?php echo null !== $secret_autocapitalize ? ' autocapitalize="' . esc_attr( $secret_autocapitalize ) . '"' : ''; ?><?php echo null !== $secret_spellcheck ? ' spellcheck="' . esc_attr( $secret_spellcheck ) . '"' : ''; ?><?php echo null !== $secret_placeholder ? ' placeholder="' . esc_attr( $secret_placeholder ) . '"' : ''; ?><?php echo '' !== $secret_error_target ? ' data-error-target="' . esc_attr( $secret_error_target ) . '"' : ''; ?><?php echo '' !== $secret_describedby ? ' aria-describedby="' . esc_attr( $secret_describedby ) . '"' : ''; ?><?php echo $secret_extra_attr_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Allowlisted data-* attribute names with esc_attr()-escaped values. ?><?php echo $secret_required ? ' required' : ''; ?><?php disabled( $secret_disabled ); ?><?php echo $secret_invalid ? ' aria-invalid="true"' : ''; ?><?php echo $secret_autofocus ? ' autofocus' : ''; ?>>
		<button type="button" class="<?php echo esc_attr( $secret_visibility_class ); ?>"<?php echo $secret_visibility_attr_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated static data-* attribute name. ?> data-show-label="<?php echo esc_attr( $secret_show_label ); ?>" data-hide-label="<?php echo esc_attr( $secret_hide_label ); ?>" aria-controls="<?php echo esc_attr( $secret_id ); ?>" aria-label="<?php echo esc_attr( $secret_show_label ); ?>" aria-pressed="false" title="<?php echo esc_attr( $secret_show_label ); ?>"<?php echo $secret_hide_when_empty ? ' hidden disabled' : ''; ?>><span class="ran-booster-secret-visibility-icon"<?php echo $secret_icon_attr_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated static data-* attribute name. ?> data-icon-state="eye" aria-hidden="true"><?php \RAN\Admin\Component\AdminIcon::print( 'eye', '', 16 ); ?></span></button>
	</span>
<?php if ( $secret_wrap_control ) { ?>
	<span class="ran-booster-portability__password-actions">
		<?php
		if ( null !== $secret_generate_button ) {
			$secret_gen_attr   = is_string( $secret_generate_button['attr'] ?? null ) && 1 === preg_match( '/\Adata-[a-z0-9-]+\z/', $secret_generate_button['attr'] )
				? ' ' . $secret_generate_button['attr']
				: '';
			$secret_gen_format = is_string( $secret_generate_button['format'] ?? null )
				&& \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS === $secret_generate_button['format']
				? \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS
				: '';
			?>
			<button type="button" class="<?php echo esc_attr( (string) ( $secret_generate_button['class'] ?? \RAN\Admin\Component\ButtonClasses::secondary() ) ); ?>"<?php echo $secret_gen_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated static data-* attribute name. ?><?php echo '' !== $secret_gen_format ? ' data-ran-booster-secret-format="' . esc_attr( $secret_gen_format ) . '"' : ''; ?>><?php echo esc_html( (string) ( $secret_generate_button['label'] ?? '' ) ); ?></button>
			<?php
		}
		if ( null !== $secret_copy_label ) {
			$copy_label    = $secret_copy_label;
			$copy_disabled = true;
			require __DIR__ . '/copy-button.php';
		}
		?>
	</span>
</span>
<?php } ?>
