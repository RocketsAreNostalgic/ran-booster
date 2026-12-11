<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Shared server-rendered no-JS confirmation step for destructive provider actions.
 *
 * @var array{
 *     kind: string,
 *     heading: string,
 *     descriptions: list<string>,
 *     packages: list<array{type: string, identifier: string, display_name?: string, installed: bool, edit_url: ?string}>,
 *     replacement_options?: list<array{id: string, label: string}>,
 *     replacement_error?: string,
 *     can_confirm: bool,
 *     confirm_label: string,
 *     cancel_url: string,
 *     form_action: string,
 *     nonce_action: ?string,
 *     hidden_fields: array<string, string>
 * } $confirm_action
 * @var array<string, string> $package_type_labels
 * @var bool $is_repository_detail
 * @var bool $provider_is_card
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$confirm_heading_id      = $is_repository_detail ? 'ran-booster-provider-heading' : 'ran-booster-confirm-action-heading';
$replacement_options     = is_array( $confirm_action['replacement_options'] ?? null ) ? $confirm_action['replacement_options'] : array();
$replacement_error       = is_string( $confirm_action['replacement_error'] ?? null ) ? $confirm_action['replacement_error'] : '';
$replacement_describedby = '' !== $replacement_error
	? 'ran-booster-confirm-action-replacement-error ran-booster-confirm-action-replacement-help'
	: 'ran-booster-confirm-action-replacement-help';
?>
<?php if ( ! $provider_is_card ) { ?>
	<div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
<?php } ?>
<section class="ran-booster-confirm-action" data-ran-booster-confirm-action="<?php echo esc_attr( $confirm_action['kind'] ); ?>" aria-labelledby="<?php echo esc_attr( $confirm_heading_id ); ?>">
	<h2 id="<?php echo esc_attr( $confirm_heading_id ); ?>" class="ran-booster-dialog__title"><?php echo esc_html( $confirm_action['heading'] ); ?></h2>
	<form method="post" action="<?php echo esc_url( $confirm_action['form_action'] ); ?>" class="ran-booster-credential-modal__form"<?php echo array() !== $replacement_options ? ' novalidate' : ''; ?>>
		<?php
		if ( is_string( $confirm_action['nonce_action'] ) && '' !== $confirm_action['nonce_action'] ) {
			\RAN\Admin\Component\NonceField::print( $confirm_action['nonce_action'] );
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
		if ( array() !== $confirm_action['packages'] ) {
			?>
			<div class="ran-booster-delete-credential-packages" aria-labelledby="ran-booster-confirm-action-packages-title">
				<p id="ran-booster-confirm-action-packages-title" class="ran-booster-delete-credential-packages__title"><strong><?php esc_html_e( 'Connected packages', 'ran-booster' ); ?></strong></p>
				<ul class="ran-booster-delete-credential-package-list">
					<?php foreach ( $confirm_action['packages'] as $package_usage ) { ?>
						<li class="ran-booster-delete-credential-package-list__item">
							<?php
							$package_label = is_string( $package_usage['display_name'] ?? null ) && '' !== trim( $package_usage['display_name'] )
								? trim( $package_usage['display_name'] )
								: $package_usage['identifier'];
							if ( null !== $package_usage['edit_url'] ) {
								?>
								<a class="ran-booster-delete-credential-package-link" href="<?php echo esc_url( $package_usage['edit_url'] ); ?>"><?php echo esc_html( $package_label ); ?></a>
							<?php } else { ?>
								<span class="ran-booster-delete-credential-package-link ran-booster-delete-credential-package-link--unavailable"><?php echo esc_html( $package_label ); ?><?php echo ! $package_usage['installed'] ? ' ' . esc_html__( '(not installed)', 'ran-booster' ) : ''; ?></span>
							<?php } ?>
						</li>
					<?php } ?>
				</ul>
			</div>
			<?php
		}
		if ( array() !== $replacement_options ) {
			?>
			<div class="ran-booster-credential-modal__field" data-ran-booster-confirm-replacement-field>
				<label for="ran-booster-confirm-action-replacement"><?php esc_html_e( 'Replacement credential (required)', 'ran-booster' ); ?>
					<select id="ran-booster-confirm-action-replacement" name="ran_booster[replacement_id]" aria-describedby="<?php echo esc_attr( $replacement_describedby ); ?>"<?php echo '' !== $replacement_error ? ' aria-invalid="true" autofocus' : ''; ?>>
						<option value=""><?php esc_html_e( 'Choose a replacement', 'ran-booster' ); ?></option>
						<?php foreach ( $replacement_options as $replacement_option ) { ?>
							<option value="<?php echo esc_attr( $replacement_option['id'] ); ?>"><?php echo esc_html( $replacement_option['label'] ); ?></option>
						<?php } ?>
					</select>
				</label>
				<p id="ran-booster-confirm-action-replacement-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="replacement_id"<?php echo '' !== $replacement_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $replacement_error ); ?></span></p>
				<span id="ran-booster-confirm-action-replacement-help" class="description"><?php esc_html_e( 'All connected packages will switch to this selection before the deleted credential is removed.', 'ran-booster' ); ?></span>
			</div>
		<?php } ?>
		<div class="ran-booster-confirm-action__actions">
			<a href="<?php echo esc_url( $confirm_action['cancel_url'] ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true ) ); ?>" data-ran-booster-confirm-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
			<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" data-ran-booster-confirm-submit<?php disabled( ! $confirm_action['can_confirm'] ); ?>><?php echo esc_html( $confirm_action['confirm_label'] ); ?></button>
		</div>
	</form>
</section>
<?php if ( ! $provider_is_card ) { ?>
	</div></div>
<?php } ?>
