<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Shared server-rendered no-JS confirmation view for package, credential, and webhook actions.
 *
 * Callers own any enclosing `.ran-booster-card` surface wrapper and supply all display and form data
 * in `$confirm_action` (with optional `$package_type_labels` when `packages` is non-empty).
 *
 * @package RAN\Booster
 *
 * @var array{
 *     kind: string,
 *     heading: string,
 *     heading_id?: string,
 *     heading_attributes?: array<string, string|bool|null>,
 *     form_class?: string,
 *     descriptions: list<string>,
 *     packages?: list<array{type: string, identifier: string, display_name?: string, installed: bool, edit_url: ?string}>,
 *     replacement_options?: list<array{id: string, label: string}>,
 *     replacement_error?: string,
 *     replacement_label?: string,
 *     replacement_help?: string,
 *     transfer_public_lookup?: array{label: string, help: string, checked: bool, error?: string},
 *     confirm_intent?: 'danger'|'primary',
 *     can_confirm?: bool,
 *     confirm_label: string,
 *     cancel_url: string,
 *     form_action: string,
 *     nonce_action?: ?string,
 *     hidden_fields: array<string, string>
 * } $confirm_action
 * @var array<string, string>|null $package_type_labels
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$confirm_heading_id    = is_string( $confirm_action['heading_id'] ?? null ) && '' !== trim( $confirm_action['heading_id'] )
	? trim( $confirm_action['heading_id'] )
	: 'ran-booster-confirm-action-heading';
$confirm_heading_attrs = '';
foreach ( is_array( $confirm_action['heading_attributes'] ?? null ) ? $confirm_action['heading_attributes'] : array() as $attr_name => $attr_value ) {
	if ( in_array( strtolower( $attr_name ), array( 'id', 'class' ), true ) || 1 !== preg_match( '/\A[a-z][a-z0-9:-]*\z/i', $attr_name ) ) {
		continue;
	}
	$confirm_heading_attrs .= true === $attr_value
		? ' ' . $attr_name
		: ( is_string( $attr_value ) ? ' ' . $attr_name . '="' . esc_attr( $attr_value ) . '"' : '' );
}
$confirm_form_class      = is_string( $confirm_action['form_class'] ?? null ) && '' !== trim( $confirm_action['form_class'] )
	? trim( $confirm_action['form_class'] )
	: 'ran-booster-confirm-action__form';
$confirm_nonce_action    = is_string( $confirm_action['nonce_action'] ?? null ) ? $confirm_action['nonce_action'] : '';
$confirm_packages        = is_array( $confirm_action['packages'] ?? null ) ? $confirm_action['packages'] : array();
$confirm_type_labels     = isset( $package_type_labels ) && is_array( $package_type_labels ) ? $package_type_labels : array();
$replacement_options     = is_array( $confirm_action['replacement_options'] ?? null ) ? $confirm_action['replacement_options'] : array();
$replacement_error       = is_string( $confirm_action['replacement_error'] ?? null ) ? $confirm_action['replacement_error'] : '';
$replacement_label       = is_string( $confirm_action['replacement_label'] ?? null ) && '' !== $confirm_action['replacement_label']
	? $confirm_action['replacement_label']
	: __( 'Replacement credential (required)', 'ran-booster' );
$replacement_help        = is_string( $confirm_action['replacement_help'] ?? null ) && '' !== $confirm_action['replacement_help']
	? $confirm_action['replacement_help']
	: __( 'All connected packages will switch to this selection before the deleted credential is removed.', 'ran-booster' );
$replacement_describedby = '' !== $replacement_error
	? 'ran-booster-confirm-action-replacement-error ran-booster-confirm-action-replacement-help'
	: 'ran-booster-confirm-action-replacement-help';
$transfer_public_lookup  = is_array( $confirm_action['transfer_public_lookup'] ?? null ) ? $confirm_action['transfer_public_lookup'] : null;
$transfer_error          = is_array( $transfer_public_lookup ) && is_string( $transfer_public_lookup['error'] ?? null ) ? $transfer_public_lookup['error'] : '';
$transfer_describedby    = '' !== $transfer_error
	? 'ran-booster-confirm-action-transfer-error ran-booster-confirm-action-transfer-help'
	: 'ran-booster-confirm-action-transfer-help';
$confirm_intent          = is_string( $confirm_action['confirm_intent'] ?? null ) ? $confirm_action['confirm_intent'] : '';
$confirm_button_classes  = 'danger' === $confirm_intent
	|| ( 'primary' !== $confirm_intent && 1 === preg_match( '/delete|remove|stop-managing|reinstall/', $confirm_action['kind'] ) )
	? \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' )
	: \RAN\Admin\Component\ButtonClasses::primary();
$can_confirm             = ! array_key_exists( 'can_confirm', $confirm_action ) || (bool) $confirm_action['can_confirm'];
?>
<section class="ran-booster-confirm-action" data-ran-booster-confirm-action="<?php echo esc_attr( $confirm_action['kind'] ); ?>" aria-labelledby="<?php echo esc_attr( $confirm_heading_id ); ?>">
	<h3 id="<?php echo esc_attr( $confirm_heading_id ); ?>" class="ran-booster-dialog__title"<?php echo $confirm_heading_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Allowlisted attribute names and esc_attr()-escaped values. ?>><?php echo esc_html( $confirm_action['heading'] ); ?></h3>
	<form method="post" action="<?php echo esc_url( $confirm_action['form_action'] ); ?>" class="<?php echo esc_attr( $confirm_form_class ); ?>"<?php echo array() !== $replacement_options ? ' novalidate' : ''; ?>>
		<?php
		if ( '' !== $confirm_nonce_action ) {
			\RAN\Admin\Component\NonceField::print( $confirm_nonce_action );
		}
		foreach ( $confirm_action['hidden_fields'] as $field_name => $field_value ) {
			?>
			<input type="hidden" name="<?php echo esc_attr( $field_name ); ?>" value="<?php echo htmlspecialchars( $field_value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like confirmation fields such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
			<?php
		}
		foreach ( $confirm_action['descriptions'] as $description ) {
			?>
			<p><?php echo esc_html( $description ); ?></p>
			<?php
		}
		if ( 'delete-credential' === $confirm_action['kind'] ) {
			?>
			<p><?php esc_html_e( 'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.', 'ran-booster' ); ?></p>
			<?php
		}
		if ( array() !== $confirm_packages ) {
			?>
			<section class="ran-booster-delete-credential-packages" aria-labelledby="ran-booster-confirm-action-packages-title">
				<p id="ran-booster-confirm-action-packages-title" class="ran-booster-delete-credential-packages__title"><strong><?php esc_html_e( 'Connected packages', 'ran-booster' ); ?></strong></p>
				<?php \RAN\Admin\ProviderProfileListPresenter::print_confirm_package_list( $confirm_packages, $confirm_type_labels ); ?>
			</section>
			<?php
		}
		if ( array() !== $replacement_options ) {
			?>
			<div class="ran-booster-credential-modal__field" data-ran-booster-confirm-replacement-field>
				<label for="ran-booster-confirm-action-replacement"><?php echo esc_html( $replacement_label ); ?>
					<select id="ran-booster-confirm-action-replacement" name="ran_booster[replacement_id]" required aria-describedby="<?php echo esc_attr( $replacement_describedby ); ?>"<?php echo '' !== $replacement_error ? ' aria-invalid="true" autofocus' : ''; ?>>
						<option value=""><?php esc_html_e( 'Choose a replacement', 'ran-booster' ); ?></option>
						<?php foreach ( $replacement_options as $replacement_option ) { ?>
							<option value="<?php echo esc_attr( $replacement_option['id'] ); ?>"><?php echo esc_html( $replacement_option['label'] ); ?></option>
						<?php } ?>
					</select>
				</label>
				<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-confirm-action-replacement-error', $replacement_error, 'replacement_id', '' === $replacement_error ); ?>
				<span id="ran-booster-confirm-action-replacement-help" class="description"><?php echo esc_html( $replacement_help ); ?></span>
			</div>
			<?php
		}
		if ( null !== $transfer_public_lookup ) {
			?>
			<div class="ran-booster-credential-modal__field" data-ran-booster-confirm-transfer-field>
				<label><input id="ran-booster-confirm-action-transfer" type="checkbox" name="ran_booster[transfer_public_lookup]" value="1" <?php checked( ! empty( $transfer_public_lookup['checked'] ) ); ?> aria-describedby="<?php echo esc_attr( $transfer_describedby ); ?>"<?php echo '' !== $transfer_error ? ' aria-invalid="true"' . ( '' === $replacement_error ? ' autofocus' : '' ) : ''; ?>> <?php echo esc_html( $transfer_public_lookup['label'] ); ?></label>
				<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-confirm-action-transfer-error', $transfer_error, 'transfer_public_lookup', '' === $transfer_error ); ?>
				<span id="ran-booster-confirm-action-transfer-help" class="description"><?php echo esc_html( $transfer_public_lookup['help'] ); ?></span>
			</div>
		<?php } ?>
		<div class="ran-booster-confirm-action__actions">
			<a href="<?php echo esc_url( $confirm_action['cancel_url'] ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true ) ); ?>" data-ran-booster-confirm-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
			<button type="submit" class="<?php echo esc_attr( $confirm_button_classes ); ?>" data-ran-booster-confirm-submit<?php disabled( ! $can_confirm ); ?>><?php echo esc_html( $confirm_action['confirm_label'] ); ?></button>
		</div>
	</form>
</section>
