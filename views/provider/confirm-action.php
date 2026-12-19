<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Shared server-rendered no-JS confirmation step for credential and webhook actions.
 *
 * @var array{
 *     kind: string,
 *     heading: string,
 *     descriptions: list<string>,
 *     packages: list<array{type: string, identifier: string, display_name?: string, installed: bool, edit_url: ?string}>,
 *     replacement_options?: list<array{id: string, label: string}>,
 *     replacement_error?: string,
 *     replacement_label?: string,
 *     replacement_help?: string,
 *     transfer_public_lookup?: array{label: string, help: string, checked: bool, error?: string},
 *     confirm_intent?: 'danger'|'primary',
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
$replacement_label       = is_string( $confirm_action['replacement_label'] ?? null ) && '' !== $confirm_action['replacement_label']
	? $confirm_action['replacement_label']
	: __( 'Replacement credential (required)', 'ran-booster' );
$replacement_help        = is_string( $confirm_action['replacement_help'] ?? null ) && '' !== $confirm_action['replacement_help']
	? $confirm_action['replacement_help']
	: __( 'All connected packages will switch to this selection before the deleted credential is removed.', 'ran-booster' );
$transfer_public_lookup  = is_array( $confirm_action['transfer_public_lookup'] ?? null ) ? $confirm_action['transfer_public_lookup'] : null;
$transfer_error          = is_array( $transfer_public_lookup ) && is_string( $transfer_public_lookup['error'] ?? null ) ? $transfer_public_lookup['error'] : '';
$transfer_describedby    = '' !== $transfer_error
	? 'ran-booster-confirm-action-transfer-error ran-booster-confirm-action-transfer-help'
	: 'ran-booster-confirm-action-transfer-help';
$confirm_button_classes  = 'primary' === ( $confirm_action['confirm_intent'] ?? 'danger' )
	? \RAN\Admin\Component\ButtonClasses::primary()
	: \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' );
$replacement_describedby = '' !== $replacement_error
	? 'ran-booster-confirm-action-replacement-error ran-booster-confirm-action-replacement-help'
	: 'ran-booster-confirm-action-replacement-help';
?>
<?php if ( ! $provider_is_card ) { ?>
	<div class="ran-booster-card"><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">
<?php } ?>
<section class="ran-booster-confirm-action" data-ran-booster-confirm-action="<?php echo esc_attr( $confirm_action['kind'] ); ?>" aria-labelledby="<?php echo esc_attr( $confirm_heading_id ); ?>">
	<?php if ( $is_repository_detail ) { ?>
		<h2 id="<?php echo esc_attr( $confirm_heading_id ); ?>" class="ran-booster-dialog__title"><?php echo esc_html( $confirm_action['heading'] ); ?></h2>
	<?php } else { ?>
		<h3 id="<?php echo esc_attr( $confirm_heading_id ); ?>" class="ran-booster-dialog__title"><?php echo esc_html( $confirm_action['heading'] ); ?></h3>
	<?php } ?>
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
		if ( 'delete-credential' === $confirm_action['kind'] ) {
			?>
			<p><?php esc_html_e( 'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.', 'ran-booster' ); ?></p>
			<?php
		}
		if ( array() !== $confirm_action['packages'] ) {
			// Append package type and identifier only when normalized rendered display names collide in this list.
			$package_labels = array();
			$package_keys   = array();
			$package_counts = array();
			foreach ( $confirm_action['packages'] as $package_index => $package_usage ) {
				$raw_label = is_string( $package_usage['display_name'] ?? null ) ? $package_usage['display_name'] : '';
				$trimmed   = preg_replace( '/^\s+|\s+$/u', '', $raw_label );
				$label     = is_string( $trimmed ) ? $trimmed : trim( $raw_label );
				if ( '' === $label ) {
					$label = $package_usage['identifier'];
				}
				$rendered  = html_entity_decode( esc_html( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$collapsed = preg_replace( '/\s+/u', ' ', $rendered );
				$key       = is_string( $collapsed ) ? trim( $collapsed ) : trim( $rendered );
				if ( class_exists( \Normalizer::class ) ) {
					$nfc = \Normalizer::normalize( $key, \Normalizer::FORM_C );
					if ( is_string( $nfc ) ) {
						$key = $nfc;
					}
				}
				$key                              = function_exists( 'mb_strtolower' ) ? mb_strtolower( $key, 'UTF-8' ) : strtolower( $key );
				$package_labels[ $package_index ] = $label;
				$package_keys[ $package_index ]   = $key;
				$package_counts[ $key ]           = ( $package_counts[ $key ] ?? 0 ) + 1;
			}
			foreach ( $confirm_action['packages'] as $package_index => $package_usage ) {
				if ( 1 >= $package_counts[ $package_keys[ $package_index ] ] || '' === $package_usage['identifier'] ) {
					continue;
				}
				$package_type                     = is_string( $package_usage['type'] ?? null ) ? trim( $package_usage['type'] ) : '';
				$package_type_label               = $package_type_labels[ $package_type ] ?? ucfirst( $package_type );
				$package_labels[ $package_index ] = '' !== $package_type_label
					? sprintf(
						/* translators: 1: package display name, 2: package type label (e.g. Plugin or Theme), 3: package identifier. */
						__( '%1$s (%2$s: %3$s)', 'ran-booster' ),
						$package_labels[ $package_index ],
						$package_type_label,
						$package_usage['identifier']
					)
					: $package_labels[ $package_index ] . ' (' . $package_usage['identifier'] . ')';
			}
			?>
			<section class="ran-booster-delete-credential-packages" aria-labelledby="ran-booster-confirm-action-packages-title">
				<p id="ran-booster-confirm-action-packages-title" class="ran-booster-delete-credential-packages__title"><strong><?php esc_html_e( 'Connected packages', 'ran-booster' ); ?></strong></p>
				<ul class="ran-booster-delete-credential-package-list">
					<?php foreach ( $confirm_action['packages'] as $package_index => $package_usage ) { ?>
						<?php $package_label = $package_labels[ $package_index ] ?? $package_usage['identifier']; ?>
						<li class="ran-booster-delete-credential-package-list__item">
							<?php if ( null !== $package_usage['edit_url'] ) { ?>
								<a class="ran-booster-delete-credential-package-link" href="<?php echo esc_url( $package_usage['edit_url'] ); ?>"><?php echo esc_html( $package_label ); ?></a>
							<?php } else { ?>
								<span class="ran-booster-delete-credential-package-link ran-booster-delete-credential-package-link--unavailable"><?php echo esc_html( $package_label ); ?><?php echo ! $package_usage['installed'] ? ' ' . esc_html__( '(not installed)', 'ran-booster' ) : ''; ?></span>
							<?php } ?>
						</li>
					<?php } ?>
				</ul>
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
				<p id="ran-booster-confirm-action-replacement-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="replacement_id"<?php echo '' !== $replacement_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $replacement_error ); ?></span></p>
				<span id="ran-booster-confirm-action-replacement-help" class="description"><?php echo esc_html( $replacement_help ); ?></span>
			</div>
			<?php
		}
		if ( null !== $transfer_public_lookup ) {
			?>
			<div class="ran-booster-credential-modal__field" data-ran-booster-confirm-transfer-field>
				<label><input id="ran-booster-confirm-action-transfer" type="checkbox" name="ran_booster[transfer_public_lookup]" value="1" <?php checked( ! empty( $transfer_public_lookup['checked'] ) ); ?> aria-describedby="<?php echo esc_attr( $transfer_describedby ); ?>"<?php echo '' !== $transfer_error ? ' aria-invalid="true"' . ( '' === $replacement_error ? ' autofocus' : '' ) : ''; ?>> <?php echo esc_html( $transfer_public_lookup['label'] ); ?></label>
				<p id="ran-booster-confirm-action-transfer-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="transfer_public_lookup"<?php echo '' !== $transfer_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $transfer_error ); ?></span></p>
				<span id="ran-booster-confirm-action-transfer-help" class="description"><?php echo esc_html( $transfer_public_lookup['help'] ); ?></span>
			</div>
		<?php } ?>
		<div class="ran-booster-confirm-action__actions">
			<a href="<?php echo esc_url( $confirm_action['cancel_url'] ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true ) ); ?>" data-ran-booster-confirm-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
			<button type="submit" class="<?php echo esc_attr( $confirm_button_classes ); ?>" data-ran-booster-confirm-submit<?php disabled( ! $confirm_action['can_confirm'] ); ?>><?php echo esc_html( $confirm_action['confirm_label'] ); ?></button>
		</div>
	</form>
</section>
<?php if ( ! $provider_is_card ) { ?>
	</div></div></div>
<?php } ?>
