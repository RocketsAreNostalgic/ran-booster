<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Modal inputs inherited from the Dashboard provider page projection.
 *
 * @var array<string, mixed> $credential_form
 * @var string $credentials_url
 * @var string|null $secrets_url
 * @var string|null $provider_return_url
 * @var bool $has_credential_settings
 * @var bool $has_webhook_settings
 * @var bool|null $webhook_at_capacity
 * @var bool|null $file_mods_disabled
 * @var bool|null $storage_setup_on_save
 * @var array{message: string, settings_url: string}|null $storage_manual_setup
 * @var list<array{id: string, label: string}>|null $delete_replacement_credentials
 * @var array<string, mixed> $provider
 * @var list<array<string, mixed>> $webhook_profiles
 * @var array<string, mixed>|null $managed_repositories
 * @var array<string, mixed>|null $webhook_assistance_readiness
 * @var array{rows: list<array<string, mixed>>, total: int, pages: int, current: int}|null $webhook_list
 * @var bool|null $webhook_modal_only
 * @var bool|null $manual_setup_has_failure
 * @var array{id: string, label: string, scope: string, target: string, error: string, field_errors: array<string, string>}|null $pending_webhook_failure
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$provider_profile_interaction_values = static function ( string $action ): string {
	$values = wp_json_encode(
		array(
			'ran_booster_interaction[operation]' => 'core:' . $action,
			'ran_booster_interaction[target]'    => \RAN\Admin\ProviderProfileAdminController::TARGET_KEY,
		)
	);

	return is_string( $values ) ? $values : '{}';
};

$form_action_url = static function ( string $fallback_url ): string {
	$raw_request = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
		? trim( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) )
		: '';
	$candidate   = '' !== $raw_request
		&& str_starts_with( $raw_request, '/' )
		&& ! str_starts_with( $raw_request, '//' )
		&& ! str_starts_with( $raw_request, '/\\' )
		? $raw_request
		: trim( $fallback_url );
	$fragment    = strpos( $candidate, '#' );

	return false === $fragment ? $candidate : substr( $candidate, 0, $fragment );
};

$render_validity_indicator = static function ( string $id, string $field_key, string $message = '' ): void {
	$has_error = '' !== $message;
	?>
	<p id="<?php echo esc_attr( $id ); ?>" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="<?php echo esc_attr( $field_key ); ?>"<?php echo $has_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $message ); ?></span></p>
	<?php
};

$render_modal_error = static function ( string $id, bool $visible = false, string $message = '' ): void {
	\RAN\Admin\Component\AdminNotice::print(
		'error',
		'<p data-ran-booster-ui-notice-primary>' . ( $visible ? wp_kses( \RAN\Admin\Interaction\SignedAdminInteractionFlow::error_message_html( $message ), array( 'a' => array( 'href' => true ) ) ) : '' ) . '</p>',
		array(
			'id'         => $id,
			'global'     => true,
			'attributes' => array(
				'data-ran-booster-admin-mutation-error' => true,
				'tabindex'                              => '-1',
				'role'                                  => $visible ? 'alert' : null,
				'hidden'                                => ! $visible,
			),
		)
	);
};

$credentials_read_only       = isset( $file_mods_disabled ) && true === $file_mods_disabled;
$shows_storage_setup_note    = isset( $storage_setup_on_save ) && true === $storage_setup_on_save;
$storage_manual_setup_notice = ! $shows_storage_setup_note
	&& isset( $storage_manual_setup ) && is_array( $storage_manual_setup )
	&& is_string( $storage_manual_setup['message'] ?? null ) && '' !== trim( $storage_manual_setup['message'] )
	&& is_string( $storage_manual_setup['settings_url'] ?? null ) && '' !== trim( $storage_manual_setup['settings_url'] )
	? array(
		'message'      => trim( $storage_manual_setup['message'] ),
		'settings_url' => trim( $storage_manual_setup['settings_url'] ),
	)
	: null;
$render_storage_manual_setup = static function ( string $id, bool $visible ) use ( $storage_manual_setup_notice ): void {
	if ( null === $storage_manual_setup_notice ) {
		return;
	}
	\RAN\Admin\Component\AdminNotice::print_text(
		'warning',
		$storage_manual_setup_notice['message'],
		array(
			'id'         => $id,
			'title'      => __( 'Manual storage setup required', 'ran-booster' ),
			'actions'    => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="' . esc_url( $storage_manual_setup_notice['settings_url'] ) . '">' . esc_html__( 'Review Secure credential storage in Settings', 'ran-booster' ) . '</a>',
			'attributes' => array(
				'data-ran-booster-storage-manual-setup-notice' => true,
				'hidden' => ! $visible,
			),
		)
	);
};
$delete_replacement_options  = isset( $delete_replacement_credentials ) && is_array( $delete_replacement_credentials )
	? $delete_replacement_credentials
	: array();

$is_webhook_modal_only    = ! empty( $webhook_modal_only );
$render_credential_modals = ! $is_webhook_modal_only;

if ( $render_credential_modals && $has_credential_settings && ! $credentials_read_only && \RAN\Secrets\CredentialAuthority::held() ) {
	$provider_trust_notice        = is_string( $provider['trust_notice'] ?? null ) ? $provider['trust_notice'] : '';
	$credential_field_errors      = is_array( $credential_form['field_errors'] ?? null ) ? $credential_form['field_errors'] : array();
	$has_top_credential_error     = isset( $credential_form_error ) && '' !== $credential_form_error
		&& ( 1 !== count( $credential_field_errors ) || reset( $credential_field_errors ) !== $credential_form_error );
	$credential_first_error_field = '' !== (string) array_key_first( $credential_field_errors ) ? (string) array_key_first( $credential_field_errors ) : '';
	$access_label_error           = is_string( $credential_field_errors['label'] ?? null ) ? $credential_field_errors['label'] : '';
	$access_kind_error            = is_string( $credential_field_errors['kind'] ?? null ) ? $credential_field_errors['kind'] : '';
	$access_expires_error         = is_string( $credential_field_errors['expires_on'] ?? null ) ? $credential_field_errors['expires_on'] : '';
	$access_secret_error          = is_string( $credential_field_errors['secret'] ?? null ) ? $credential_field_errors['secret'] : '';
	$access_require_secret        = ! empty( $credential_form['require_secret'] );
	$access_return_page           = is_string( $credential_form['return_page'] ?? null ) ? $credential_form['return_page'] : '';
	$access_return_repository     = is_string( $credential_form['return_repository'] ?? null ) ? $credential_form['return_repository'] : '';
	$access_return_connect        = is_string( $credential_form['return_connect'] ?? null ) ? $credential_form['return_connect'] : '';
	$access_return_relink         = is_string( $credential_form['return_relink'] ?? null ) ? $credential_form['return_relink'] : '';
	$access_cancel_url            = $credentials_url;
	if ( '' !== $access_return_page ) {
		$access_return_args = array(
			'page'     => $access_return_page,
			'provider' => (string) ( $provider['code'] ?? '' ),
		);
		if ( '' !== $access_return_relink ) {
			$access_return_args['relink'] = $access_return_relink;
		} elseif ( '' !== $access_return_connect ) {
			$access_return_args['connect'] = $access_return_connect;
			if ( '' !== $access_return_repository ) {
				$access_return_args['repository'] = $access_return_repository;
			}
		}
		if ( '' !== $access_return_repository ) {
			$access_return_args['return_repository'] = $access_return_repository;
		}
		$access_cancel_url = add_query_arg(
			array_map( 'rawurlencode', $access_return_args ),
			is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
		);
	}
	$access_secret_help_text       = '' === $credential_form['id']
		? __( 'Required when adding.', 'ran-booster' )
		: ( $access_require_secret
			? __( 'Enter a new credential secret to replace the saved one.', 'ran-booster' )
			: __( 'A credential secret is already saved. Leave this field unchanged to keep it, or enter a replacement.', 'ran-booster' ) );
	$access_expires_utc_min        = gmdate( 'Y-m-d' );
	$access_expires_describedby    = '' !== $access_expires_error
		? 'ran-booster-access-expires-on-error ran-booster-expiry-removal-help'
		: 'ran-booster-expiry-removal-help';
	$access_secret_describedby     = trim(
		( '' !== $access_secret_error ? 'ran-booster-access-secret-error ' : '' )
		. 'ran-booster-access-secret-help'
		. ( null !== $storage_manual_setup_notice && '' === $credential_form['id'] ? ' ran-booster-access-storage-manual-setup' : '' )
	);
	$delete_credential_description =
		/* translators: 1: credential label. */
		__(
			'You are about to delete %1$s from this site. This removes its saved secret and cannot be undone.',
			'ran-booster'
		);
	$delete_credential_revocation_note = __(
		'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.',
		'ran-booster'
	);
	$swap_credential_description       =
		/* translators: 1: credential label. */
		__(
			'Swap connected packages from %1$s to another credential. The existing credential stays saved so you can verify access before removing it.',
			'ran-booster'
		);
	$access_modal_title      = '' === $credential_form['id']
		? __( 'Add repository credential', 'ran-booster' )
		: ( $access_require_secret
			? __( 'Replace repository credential', 'ran-booster' )
			: __( 'Edit repository credential', 'ran-booster' ) );
	$access_secret_autofocus = 'secret' === $credential_first_error_field
		|| ( '' === $credential_first_error_field && $access_require_secret );
	?>
	<div id="ran-booster-credential-editor" class="ran-booster-credential-editor" data-credential-draft="<?php echo ! empty( $credential_form['draft'] ) ? 'true' : 'false'; ?>" data-credential-modal="access" hx-history="false" data-provider-label="<?php echo esc_attr( $provider['label'] ); ?>" <?php echo $credential_form['open'] ? '' : 'hidden'; ?>>
		<div>
			<div class="ran-booster-dialog__header">
				<?php \RAN\Admin\Component\AdminIcon::print( 'key', 'ran-booster-icon--muted', 16 ); ?>
				<h2 id="ran-booster-access-modal-title" class="ran-booster-dialog__title"><?php echo esc_html( $access_modal_title ); ?></h2>
			</div>
			<form id="ran-booster-access-profile-form" method="post" action="<?php echo esc_url( $form_action_url( $credentials_url ) ); ?>" class="ran-booster-credential-modal__form" autocomplete="off" novalidate hx-history="false"<?php echo $has_top_credential_error ? ' aria-describedby="ran-booster-access-profile-error"' : ''; ?> data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-access-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'save-access-profile' ) ); ?>">
				<?php
				$render_modal_error( 'ran-booster-access-profile-error', $has_top_credential_error, $credential_form_error ?? '' );
				\RAN\Admin\Component\NonceField::print(
					\RAN\Admin\ProviderProfileAdminController::nonce_action(
						'save-access-profile',
						(string) $provider['code'],
						'' !== (string) $credential_form['id'] ? (string) $credential_form['id'] : null
					)
				);
				?>
				<input type="hidden" name="ran_booster[action]" value="save-access-profile">
				<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
				<input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $credential_form['id'] ); ?>">
				<input type="hidden" name="ran_booster[require_secret]" value="<?php echo $access_require_secret ? '1' : ''; ?>">
				<?php if ( '' !== $access_return_page ) { ?>
					<input type="hidden" name="ran_booster[return_page]" value="<?php echo esc_attr( $access_return_page ); ?>">
					<?php if ( '' !== $access_return_repository ) { ?>
						<input type="hidden" name="ran_booster[return_repository]" value="<?php echo esc_attr( $access_return_repository ); ?>">
					<?php } ?>
					<?php if ( '' !== $access_return_relink ) { ?>
						<input type="hidden" name="ran_booster[return_relink]" value="<?php echo htmlspecialchars( $access_return_relink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
					<?php } elseif ( '' !== $access_return_connect ) { ?>
						<input type="hidden" name="ran_booster[return_connect]" value="<?php echo htmlspecialchars( $access_return_connect, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like package identifiers such as my-plugin/a&amp;b.php or repo&#65;id survive browser attribute round-trip. ?>">
					<?php } ?>
				<?php } ?>
				<?php if ( '' !== $provider_trust_notice ) { ?>
					<p class="description" data-ran-booster-provider-trust-notice><?php echo esc_html( $provider_trust_notice ); ?></p>
				<?php } ?>
				<p class="ran-booster-dialog__description"><?php esc_html_e( 'Save a provider credential to authenticate repository lookups and package updates.', 'ran-booster' ); ?></p>
				<?php $render_storage_manual_setup( 'ran-booster-access-storage-manual-setup', '' === $credential_form['id'] ); ?>
				<div class="ran-booster-credential-modal__field">
					<label for="ran-booster-access-label"><?php esc_html_e( 'Label (required)', 'ran-booster' ); ?> <input id="ran-booster-access-label" type="text" name="ran_booster[label]" value="<?php echo esc_attr( $credential_form['label'] ); ?>" class="regular-text" required placeholder="<?php esc_attr_e( 'e.g. Deployment access', 'ran-booster' ); ?>" data-error-target="ran-booster-access-label-error"<?php echo '' !== $access_label_error ? ' aria-invalid="true" aria-describedby="ran-booster-access-label-error"' : ''; ?><?php echo 'label' === $credential_first_error_field ? ' autofocus' : ''; ?>></label>
					<?php $render_validity_indicator( 'ran-booster-access-label-error', 'label', $access_label_error ); ?>
				</div>
				<p class="description" data-credential-native-help><?php esc_html_e( 'Complete the fields for your chosen credential type. Other credential fields are ignored.', 'ran-booster' ); ?></p>
				<div class="ran-booster-credential-modal__field-row">
					<div class="ran-booster-credential-modal__field">
						<label for="ran-booster-access-kind"><?php esc_html_e( 'Credential type', 'ran-booster' ); ?> <select id="ran-booster-access-kind" name="ran_booster[kind]" class="ran-booster-credential-kind" data-original-kind="<?php echo esc_attr( is_string( $credential_form['saved_kind'] ?? null ) ? $credential_form['saved_kind'] : '' ); ?>" data-error-target="ran-booster-access-kind-error"<?php echo '' !== $access_kind_error ? ' aria-invalid="true" aria-describedby="ran-booster-access-kind-error"' : ''; ?><?php echo 'kind' === $credential_first_error_field ? ' autofocus' : ''; ?>>
							<?php foreach ( $provider['credential_kinds'] as $kind ) { ?>
								<option value="<?php echo esc_attr( $kind['code'] ); ?>" <?php selected( $credential_form['kind'], $kind['code'] ); ?> data-secret-label="<?php echo esc_attr( $kind['secret_label'] ); ?>" data-secret-placeholder="<?php echo esc_attr( $kind['secret_placeholder'] ); ?>"><?php echo esc_html( $kind['short_label'] ?? $kind['label'] ); ?></option>
							<?php } ?>
						</select></label>
						<?php $render_validity_indicator( 'ran-booster-access-kind-error', 'kind', $access_kind_error ); ?>
					</div>
					<div class="ran-booster-credential-modal__field">
						<label for="ran-booster-access-expires-on"><?php esc_html_e( 'Expiry / removal date', 'ran-booster' ); ?> <input id="ran-booster-access-expires-on" type="date" name="ran_booster[expires_on]" value="<?php echo esc_attr( $credential_form['expires_on'] ); ?>" data-provider-max="<?php echo esc_attr( $credential_form['provider_max'] ); ?>" data-self-destruct-min="<?php echo esc_attr( $access_expires_utc_min ); ?>"<?php echo ! empty( $credential_form['self_destruct'] ) ? ' min="' . esc_attr( $access_expires_utc_min ) . '" required' : ''; ?> class="regular-text ran-booster-expiry-date" data-error-target="ran-booster-access-expires-on-error" aria-describedby="<?php echo esc_attr( $access_expires_describedby ); ?>"<?php echo '' !== $access_expires_error ? ' aria-invalid="true"' : ''; ?><?php echo 'expires_on' === $credential_first_error_field ? ' autofocus' : ''; ?>></label>
						<?php $render_validity_indicator( 'ran-booster-access-expires-on-error', 'expires_on', $access_expires_error ); ?>
					</div>
				</div>
				<?php
				$field_kinds      = array();
				$field_host_kinds = array();
				$field_by_kind    = array();
				foreach ( $provider['credential_kinds'] as $kind ) {
					foreach ( $kind['fields'] as $field ) {
						$field_kinds[ $field['key'] ][] = $kind['code'];
						if ( ! empty( $field['host_determining'] ) ) {
							$field_host_kinds[ $field['key'] ][] = $kind['code'];
						}
						$field_by_kind[ $field['key'] ][ $kind['code'] ] = $field;
					}
				}
				foreach ( $field_by_kind as $field_key => $kind_fields ) {
					$field              = $kind_fields[ $credential_form['kind'] ] ?? reset( $kind_fields );
					$kinds              = implode( ',', $field_kinds[ $field_key ] );
					$host_kinds         = implode( ',', $field_host_kinds[ $field_key ] ?? array() );
					$field_type         = in_array( $field['type'] ?? '', array( 'text', 'email', 'url' ), true ) ? (string) $field['type'] : 'text';
					$saved_value        = is_string( $credential_form['saved_configuration'][ $field_key ] ?? null ) ? $credential_form['saved_configuration'][ $field_key ] : '';
					$config_active      = in_array( $credential_form['kind'], $field_kinds[ $field_key ], true );
					$config_required    = $config_active && ! empty( $field['required'] );
					$config_error_key   = 'configuration.' . $field_key;
					$config_error       = is_string( $credential_field_errors[ $config_error_key ] ?? null ) ? $credential_field_errors[ $config_error_key ] : '';
					$config_id          = 'ran-booster-access-config-' . strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', $field_key ) );
					$config_error_id    = $config_id . '-error';
					$active_description = (string) ( $field['description'] ?? '' );
					$has_any_help       = '' !== $active_description;
					$encoded_kind_meta  = '';
					if ( count( $kind_fields ) > 1 ) {
						$kind_meta = array();
						foreach ( $kind_fields as $kind_code => $kind_field ) {
							$kind_desc = (string) ( $kind_field['description'] ?? '' );
							if ( '' !== $kind_desc ) {
								$has_any_help = true;
							}
							$kind_meta[ $kind_code ] = array(
								'label'       => ! empty( $kind_field['required'] )
									? sprintf(
										/* translators: %s: required field label. */
										__( '%s (required)', 'ran-booster' ),
										$kind_field['label']
									)
									: $kind_field['label'],
								'type'        => in_array( $kind_field['type'] ?? '', array( 'text', 'email', 'url' ), true ) ? (string) $kind_field['type'] : 'text',
								'required'    => ! empty( $kind_field['required'] ),
								'placeholder' => (string) ( $kind_field['placeholder'] ?? '' ),
								'description' => $kind_desc,
							);
						}
						$encoded_json      = wp_json_encode( $kind_meta, JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_APOS );
						$encoded_kind_meta = is_string( $encoded_json ) ? $encoded_json : '';
					}
					$config_help_id   = $has_any_help ? $config_id . '-help' : '';
					$active_help_id   = '' !== $active_description ? $config_help_id : '';
					$config_described = trim( ( '' !== $config_error ? $config_error_id . ' ' : '' ) . $active_help_id );
					$config_label     = ! empty( $field['required'] )
						? sprintf(
							/* translators: %s: required field label. */
							__( '%s (required)', 'ran-booster' ),
							$field['label']
						)
						: $field['label'];
					?>
					<div class="ran-booster-credential-modal__field ran-booster-credential-config-field" data-kinds="<?php echo esc_attr( $kinds ); ?>" data-required="<?php echo ! empty( $field['required'] ) ? '1' : '0'; ?>"<?php echo '' !== $host_kinds ? ' data-host-determining-kinds="' . esc_attr( $host_kinds ) . '"' : ''; ?><?php echo '' !== $encoded_kind_meta ? ' data-kind-meta="' . esc_attr( $encoded_kind_meta ) . '"' : ''; ?>>
						<label for="<?php echo esc_attr( $config_id ); ?>"><?php echo esc_html( $config_label ); ?> <input id="<?php echo esc_attr( $config_id ); ?>" type="<?php echo esc_attr( $field_type ); ?>" name="ran_booster[configuration][<?php echo esc_attr( $field_key ); ?>]" class="regular-text" autocapitalize="none" spellcheck="false" placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>" value="<?php echo esc_attr( $credential_form['configuration'][ $field_key ] ?? '' ); ?>" data-original-value="<?php echo esc_attr( $saved_value ); ?>" data-error-target="<?php echo esc_attr( $config_error_id ); ?>"<?php echo $config_required ? ' required' : ''; ?><?php echo '' !== $config_described ? ' aria-describedby="' . esc_attr( $config_described ) . '"' : ''; ?><?php echo '' !== $config_error ? ' aria-invalid="true"' : ''; ?><?php echo $config_error_key === $credential_first_error_field ? ' autofocus' : ''; ?>></label>
						<?php $render_validity_indicator( $config_error_id, $config_error_key, $config_error ); ?>
						<?php if ( $has_any_help ) { ?>
							<span id="<?php echo esc_attr( $config_help_id ); ?>" class="description"<?php echo '' === $active_description ? ' hidden' : ''; ?>><?php echo esc_html( $active_description ); ?></span>
						<?php } ?>
					</div>
				<?php } ?>
				<p>
					<label for="ran-booster-access-self-destruct"><input id="ran-booster-access-self-destruct" type="checkbox" name="ran_booster[self_destruct]" value="1" <?php checked( $credential_form['self_destruct'] ); ?> class="ran-booster-credential-self-destruct" aria-describedby="ran-booster-expiry-removal-help"> <?php esc_html_e( 'Automatically remove this saved credential after this date', 'ran-booster' ); ?></label>
				</p>
				<p id="ran-booster-expiry-removal-help" class="description"><?php esc_html_e( 'Enter the Git provider expiry date, or choose an earlier one. If automatic removal is enabled, Booster removes the saved credential after this date. A known Git provider expiry is the latest date allowed.', 'ran-booster' ); ?></p>
				<div class="ran-booster-credential-modal__field" data-access-secret-tools>
					<label for="ran-booster-access-secret"><span class="ran-booster-secret-label"><?php esc_html_e( 'Credential secret', 'ran-booster' ); ?></span></label>
					<span class="wp-pwd ran-booster-secret-field">
						<input id="ran-booster-access-secret" type="password" name="ran_booster[secret]" class="ran-booster-secret-input" data-saved="<?php echo '' === $credential_form['id'] ? 'false' : 'true'; ?>" <?php echo '' === $credential_form['id'] || $access_require_secret ? 'required' : ''; ?> autocomplete="off" autocapitalize="none" spellcheck="false" data-error-target="ran-booster-access-secret-error" aria-describedby="<?php echo esc_attr( $access_secret_describedby ); ?>"<?php echo '' !== $access_secret_error ? ' aria-invalid="true"' : ''; ?><?php echo $access_secret_autofocus ? ' autofocus' : ''; ?>>
						<button type="button" class="wp-hide-pw ran-booster-secret-field__visibility" data-access-secret-visibility data-show-label="<?php esc_attr_e( 'Show credential secret', 'ran-booster' ); ?>" data-hide-label="<?php esc_attr_e( 'Hide credential secret', 'ran-booster' ); ?>" aria-controls="ran-booster-access-secret" aria-label="<?php esc_attr_e( 'Show credential secret', 'ran-booster' ); ?>" aria-pressed="false" title="<?php esc_attr_e( 'Show credential secret', 'ran-booster' ); ?>" hidden disabled><span class="ran-booster-secret-visibility-icon" data-access-secret-visibility-icon data-icon-state="eye" aria-hidden="true"><?php \RAN\Admin\Component\AdminIcon::print( 'eye', '', 16 ); ?></span></button>
					</span>
					<?php $render_validity_indicator( 'ran-booster-access-secret-error', 'secret', $access_secret_error ); ?>
					<span id="ran-booster-access-secret-help" class="description ran-booster-secret-help" data-access-secret-help data-add-message="<?php esc_attr_e( 'Required when adding.', 'ran-booster' ); ?>" data-edit-message="<?php esc_attr_e( 'A credential secret is already saved. Leave this field unchanged to keep it, or enter a replacement.', 'ran-booster' ); ?>" data-replace-message="<?php esc_attr_e( 'Enter a new credential secret to replace the saved one.', 'ran-booster' ); ?>"><?php echo esc_html( $access_secret_help_text ); ?></span>
				</div>
				<?php if ( $shows_storage_setup_note ) { ?>
					<p class="description" data-ran-booster-storage-setup-note<?php echo '' === $credential_form['id'] ? '' : ' hidden'; ?>><?php esc_html_e( 'Booster will create encrypted storage for credentials and add one line to wp-config.php.', 'ran-booster' ); ?></p>
				<?php } ?>
				<div class="ran-booster-credential-modal__actions" data-dialog-footer>
					<a href="<?php echo esc_url( $access_cancel_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true ) ); ?>" data-credential-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
					<button type="submit" form="ran-booster-access-profile-form" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Saving…', 'ran-booster' ); ?>"><?php esc_html_e( 'Save credential', 'ran-booster' ); ?></button>
				</div>
			</form>
		</div>
	</div>

	<div id="ran-booster-delete-access-modal" class="ran-booster-credential-dialog-host" data-credential-delete-modal hidden>
		<div class="ran-booster-dialog__header">
			<?php \RAN\Admin\Component\AdminIcon::print( 'key', 'ran-booster-icon--muted', 16 ); ?>
			<h2 id="ran-booster-delete-access-modal-title" class="ran-booster-dialog__title"><?php esc_html_e( 'Delete repository credential?', 'ran-booster' ); ?></h2>
		</div>
		<form id="ran-booster-delete-access-profile-form" method="post" action="" class="ran-booster-credential-modal__form" novalidate aria-describedby="ran-booster-delete-access-modal-description" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-delete-access-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'delete-access-profile' ) ); ?>">
			<input type="hidden" name="_wpnonce" value="" />
			<?php
			if ( function_exists( 'wp_referer_field' ) ) {
				wp_referer_field();
			}
			?>
			<input type="hidden" name="ran_booster[action]" value="delete-access-profile">
			<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
			<input type="hidden" name="ran_booster[id]" value="">
			<input type="hidden" name="ran_booster[confirmed]" value="1">
			<p class="ran-booster-dialog__description" id="ran-booster-delete-access-modal-description"><?php printf( esc_html( $delete_credential_description ), '<strong data-delete-credential-label></strong>' ); ?> <?php echo esc_html( $delete_credential_revocation_note ); ?></p>
			<p data-delete-credential-unused><?php esc_html_e( 'Booster has verified that no managed package currently uses this credential.', 'ran-booster' ); ?></p>
			<p data-delete-credential-in-use hidden></p>
			<section class="ran-booster-delete-credential-packages" data-delete-credential-packages aria-labelledby="ran-booster-delete-credential-packages-title" hidden>
				<p id="ran-booster-delete-credential-packages-title" class="ran-booster-delete-credential-packages__title"><strong><?php esc_html_e( 'Connected packages', 'ran-booster' ); ?></strong></p>
				<div data-delete-credential-package-list></div>
			</section>
			<div class="ran-booster-credential-modal__field" data-delete-credential-replacement-field hidden>
				<label for="ran-booster-delete-access-replacement"><?php esc_html_e( 'Replacement credential (required)', 'ran-booster' ); ?>
					<select id="ran-booster-delete-access-replacement" name="ran_booster[replacement_id]" data-delete-credential-replacement data-error-target="ran-booster-delete-access-replacement-error" aria-describedby="ran-booster-delete-access-replacement-help" disabled>
						<option value=""><?php esc_html_e( 'Choose a replacement', 'ran-booster' ); ?></option>
						<option value="<?php echo esc_attr( \RAN\Admin\CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT ); ?>"><?php esc_html_e( 'Default / public repository', 'ran-booster' ); ?></option>
						<?php foreach ( $delete_replacement_options as $replacement_option ) { ?>
							<option value="<?php echo esc_attr( $replacement_option['id'] ); ?>"><?php echo esc_html( $replacement_option['label'] ); ?></option>
						<?php } ?>
					</select>
				</label>
				<?php $render_validity_indicator( 'ran-booster-delete-access-replacement-error', 'replacement_id' ); ?>
				<span id="ran-booster-delete-access-replacement-help" class="description"><?php esc_html_e( 'All connected packages will switch to this selection before the deleted credential is removed. Choosing Default / public repository leaves private packages without an explicit credential; they will not authenticate unless a deployment constant covers them.', 'ran-booster' ); ?></span>
			</div>
			<div class="ran-booster-credential-modal__field" data-delete-credential-public-transfer hidden>
				<label for="ran-booster-delete-access-transfer-public-lookup"><input id="ran-booster-delete-access-transfer-public-lookup" type="checkbox" name="ran_booster[transfer_public_lookup]" value="1" checked disabled aria-describedby="ran-booster-delete-access-transfer-public-lookup-help" data-delete-credential-public-transfer-input> <?php esc_html_e( 'Transfer default public repository lookup to the replacement credential', 'ran-booster' ); ?></label>
				<span id="ran-booster-delete-access-transfer-public-lookup-help" class="description"><?php echo esc_html( sprintf( /* translators: 1: provider label. */ __( 'Uncheck to return %1$s public lookup to Anonymous instead.', 'ran-booster' ), $provider['label'] ) ); ?></span>
			</div>
			<p data-delete-credential-public-default hidden><?php echo esc_html( sprintf( /* translators: 1: provider label. */ __( 'This credential is the default for public repository lookup. Deleting it returns %1$s public lookup to Anonymous and the Git provider’s public API limits.', 'ran-booster' ), $provider['label'] ) ); ?></p>
			<?php $render_modal_error( 'ran-booster-delete-access-profile-error' ); ?>
			<div class="ran-booster-credential-modal__actions" data-dialog-footer>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" data-delete-credential-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				<button type="submit" form="ran-booster-delete-access-profile-form" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" data-delete-credential-confirm><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
			</div>
		</form>
	</div>

	<div id="ran-booster-swap-access-modal" class="ran-booster-credential-dialog-host" data-credential-swap-modal hidden>
		<div class="ran-booster-dialog__header">
			<?php \RAN\Admin\Component\AdminIcon::print( 'key', 'ran-booster-icon--muted', 16 ); ?>
			<h2 id="ran-booster-swap-access-modal-title" class="ran-booster-dialog__title"><?php esc_html_e( 'Swap credential consumers', 'ran-booster' ); ?></h2>
		</div>
		<form id="ran-booster-swap-access-profile-form" method="post" action="" class="ran-booster-credential-modal__form" novalidate aria-describedby="ran-booster-swap-access-modal-description" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-swap-access-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'swap-access-profile' ) ); ?>">
			<input type="hidden" name="_wpnonce" value="" />
			<?php
			if ( function_exists( 'wp_referer_field' ) ) {
				wp_referer_field();
			}
			?>
			<input type="hidden" name="ran_booster[action]" value="swap-access-profile">
			<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
			<input type="hidden" name="ran_booster[id]" value="">
			<input type="hidden" name="ran_booster[confirmed]" value="1">
			<p class="ran-booster-dialog__description" id="ran-booster-swap-access-modal-description"><?php printf( esc_html( $swap_credential_description ), '<strong data-swap-credential-label></strong>' ); ?></p>
			<p data-swap-credential-in-use hidden></p>
			<section class="ran-booster-delete-credential-packages" data-swap-credential-packages aria-labelledby="ran-booster-swap-credential-packages-title" hidden>
				<p id="ran-booster-swap-credential-packages-title" class="ran-booster-delete-credential-packages__title"><strong><?php esc_html_e( 'Connected packages', 'ran-booster' ); ?></strong></p>
				<div data-swap-credential-package-list></div>
			</section>
			<div class="ran-booster-credential-modal__field" data-swap-credential-replacement-field>
				<label for="ran-booster-swap-access-replacement"><?php esc_html_e( 'Target credential (required)', 'ran-booster' ); ?>
					<select id="ran-booster-swap-access-replacement" name="ran_booster[replacement_id]" data-swap-credential-replacement data-error-target="ran-booster-swap-access-replacement-error" aria-describedby="ran-booster-swap-access-replacement-help" required>
						<option value=""><?php esc_html_e( 'Choose a replacement', 'ran-booster' ); ?></option>
						<?php foreach ( $delete_replacement_options as $replacement_option ) { ?>
							<option value="<?php echo esc_attr( $replacement_option['id'] ); ?>"><?php echo esc_html( $replacement_option['label'] ); ?></option>
						<?php } ?>
					</select>
				</label>
				<?php $render_validity_indicator( 'ran-booster-swap-access-replacement-error', 'replacement_id' ); ?>
				<span id="ran-booster-swap-access-replacement-help" class="description" data-swap-credential-replacement-help data-packages-message="<?php esc_attr_e( 'All connected packages will switch to this selection. The current credential will remain saved.', 'ran-booster' ); ?>" data-public-only-message="<?php esc_attr_e( 'Default public repository lookup will switch to this credential. The current credential will remain saved.', 'ran-booster' ); ?>"><?php esc_html_e( 'All connected packages will switch to this selection. The current credential will remain saved.', 'ran-booster' ); ?></span>
			</div>
			<div class="ran-booster-credential-modal__field" data-swap-credential-public-transfer hidden>
				<label for="ran-booster-swap-access-transfer-public-lookup"><input id="ran-booster-swap-access-transfer-public-lookup" type="checkbox" name="ran_booster[transfer_public_lookup]" value="1" checked disabled aria-describedby="ran-booster-swap-access-transfer-public-lookup-help" data-swap-credential-public-transfer-input> <?php esc_html_e( 'Transfer default public repository lookup to the replacement credential', 'ran-booster' ); ?></label>
				<span id="ran-booster-swap-access-transfer-public-lookup-help" class="description"><?php echo esc_html( sprintf( /* translators: 1: provider label. */ __( 'Uncheck to keep %1$s public lookup assigned to the current credential.', 'ran-booster' ), $provider['label'] ) ); ?></span>
			</div>
			<p data-swap-credential-public-only hidden><?php echo esc_html( sprintf( /* translators: 1: provider label. */ __( 'This credential is currently the default for %1$s public repository lookup. Choosing another saved credential transfers that default without removing this credential.', 'ran-booster' ), $provider['label'] ) ); ?></p>
			<?php $render_modal_error( 'ran-booster-swap-access-profile-error' ); ?>
			<div class="ran-booster-credential-modal__actions" data-dialog-footer>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" data-swap-credential-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				<button type="submit" form="ran-booster-swap-access-profile-form" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-swap-credential-confirm><?php esc_html_e( 'Swap consumers', 'ran-booster' ); ?></button>
			</div>
		</form>
	</div>
	<?php
}

if ( $has_webhook_settings && ! $credentials_read_only && \RAN\Secrets\CredentialAuthority::held() ) {
	$configured_webhook_targets = array();
	foreach ( $webhook_profiles as $webhook_profile ) {
		$scope      = is_string( $webhook_profile['scope'] ?? null ) ? $webhook_profile['scope'] : '';
		$target     = is_string( $webhook_profile['target'] ?? null )
			? strtolower( trim( $webhook_profile['target'], " \t\n\r\0\x0B/" ) )
			: '';
		$profile_id = is_string( $webhook_profile['id'] ?? null ) ? $webhook_profile['id'] : '';
		if ( in_array( $scope, array( 'owner', 'repository' ), true ) && '' !== $target && '' !== $profile_id ) {
			$configured_webhook_targets[ $scope . ':' . $target ] = $profile_id;
		}
	}
	$webhook_provider_code  = is_string( $provider['code'] ?? null ) ? $provider['code'] : '';
	$webhook_offered_scopes = array();
	$webhook_scopes_by_code = array();
	$webhook_any_target     = false;
	foreach ( is_array( $provider['webhook_scopes'] ?? null ) ? $provider['webhook_scopes'] : array() as $scope_meta ) {
		if ( is_array( $scope_meta ) && is_string( $scope_meta['code'] ?? null ) && '' !== $scope_meta['code'] ) {
			$webhook_offered_scopes[]                      = $scope_meta['code'];
			$webhook_scopes_by_code[ $scope_meta['code'] ] = $scope_meta;
			if ( ! empty( $scope_meta['requires_target'] ) ) {
				$webhook_any_target = true;
			}
		}
	}
	$managed_repositories = isset( $managed_repositories ) && is_array( $managed_repositories ) ? $managed_repositories : array();
	$webhook_readiness    = isset( $webhook_assistance_readiness ) && is_array( $webhook_assistance_readiness ) ? $webhook_assistance_readiness : null;
	$webhook_list_rows    = isset( $webhook_list ) && is_array( $webhook_list ) && is_array( $webhook_list['rows'] ?? null ) ? $webhook_list['rows'] : array();
	if ( ! isset( $pending_webhook_failure ) ) {
		$pending_webhook_failure = ! $is_webhook_modal_only && '' !== $webhook_provider_code
			? \RAN\Admin\ProviderProfileAdminController::take_webhook_failure( $webhook_provider_code )
			: null;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form selection; saving still requires the existing capability and nonce checks.
	$requested_webhook_add = '1' === ( $_GET['add_webhook_secret'] ?? null );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form selection; saving still requires the existing capability and nonce checks.
	$raw_edit_webhook_id   = isset( $_GET['edit_webhook_secret'] ) && is_string( $_GET['edit_webhook_secret'] ) ? trim( wp_unslash( $_GET['edit_webhook_secret'] ) ) : '';
	$requested_webhook_id  = 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $raw_edit_webhook_id ) ? $raw_edit_webhook_id : '';
	$webhook_form_open     = false;
	$webhook_form_draft    = false;
	$webhook_form_in_use   = false;
	$webhook_form_id       = '';
	$webhook_form_label    = '';
	$webhook_form_scope    = in_array( 'repository', $webhook_offered_scopes, true )
		? 'repository'
		: ( $webhook_offered_scopes[0] ?? '' );
	$webhook_form_target   = '';
	$webhook_form_error    = '';
	$webhook_field_errors  = array();
	$webhook_at_limit      = isset( $webhook_at_capacity ) && true === $webhook_at_capacity;
	$webhook_is_in_use     = static function ( array $profile ) use ( $webhook_readiness, $webhook_list_rows, $is_webhook_modal_only ): bool {
		if ( $is_webhook_modal_only ) {
			return true;
		}
		if ( is_array( $profile['push_repositories'] ?? null ) ) {
			return array() !== $profile['push_repositories'];
		}
		$profile_id = is_string( $profile['id'] ?? null ) ? $profile['id'] : '';
		if ( '' !== $profile_id ) {
			foreach ( $webhook_list_rows as $listed_row ) {
				if ( is_array( $listed_row ) && ( $listed_row['id'] ?? null ) === $profile_id && is_array( $listed_row['push_repositories'] ?? null ) ) {
					return array() !== $listed_row['push_repositories'];
				}
			}
		}
		if ( is_array( $webhook_readiness['repositories'] ?? null ) ) {
			return array() !== \RAN\Admin\WebhookManagement\WebhookReadiness::covered_repositories(
				$webhook_readiness['repositories'],
				$profile
			);
		}
		$usage = is_array( $profile['usage'] ?? null ) ? $profile['usage'] : array();

		return ! empty( $usage['available'] ) && 0 < (int) ( $usage['total'] ?? 0 );
	};
	$find_editable_webhook = static function ( string $candidate_id ) use ( $webhook_profiles, $webhook_offered_scopes ): ?array {
		if ( '' === $candidate_id ) {
			return null;
		}
		foreach ( $webhook_profiles as $profile ) {
			if ( ( $profile['id'] ?? null ) !== $candidate_id ) {
				continue;
			}
			$scope  = is_string( $profile['scope'] ?? null ) ? $profile['scope'] : '';
			$origin = is_string( $profile['origin'] ?? null ) ? $profile['origin'] : 'manual';
			if ( '' === $scope || ! in_array( $scope, $webhook_offered_scopes, true ) || 'manual' !== $origin ) {
				return null;
			}
			$editable = array_key_exists( 'editable', $profile )
				? ( ! empty( $profile['editable'] ) && empty( $profile['retired'] ) )
				: ( empty( $profile['immutable'] ) && 'file' === ( $profile['source'] ?? null ) );

			return $editable ? $profile : null;
		}

		return null;
	};
	$skip_webhook_query    = ! empty( $manual_setup_has_failure );
	if ( is_array( $pending_webhook_failure ) ) {
		$webhook_form_draft   = true;
		$webhook_form_error   = $pending_webhook_failure['error'];
		$webhook_field_errors = $pending_webhook_failure['field_errors'];
		if ( '' !== $pending_webhook_failure['id'] ) {
			$matched_webhook = $find_editable_webhook( $pending_webhook_failure['id'] );
			if ( null !== $matched_webhook ) {
				$webhook_form_open   = true;
				$webhook_form_in_use = $webhook_is_in_use( $matched_webhook );
				$webhook_form_id     = (string) $matched_webhook['id'];
				$webhook_form_label  = $pending_webhook_failure['label'];
				$webhook_form_scope  = $matched_webhook['scope'];
				$webhook_form_target = is_string( $matched_webhook['target'] ?? null ) ? $matched_webhook['target'] : '';
			}
		} elseif ( array() !== $webhook_offered_scopes ) {
			$webhook_form_open   = true;
			$webhook_form_label  = $pending_webhook_failure['label'];
			$webhook_form_scope  = in_array( $pending_webhook_failure['scope'], $webhook_offered_scopes, true )
				? $pending_webhook_failure['scope']
				: $webhook_form_scope;
			$webhook_form_target = $pending_webhook_failure['target'];
		}
	} elseif ( ! $skip_webhook_query && '' !== $requested_webhook_id ) {
		$matched_webhook = $find_editable_webhook( $requested_webhook_id );
		if ( null !== $matched_webhook ) {
			$webhook_form_open   = true;
			$webhook_form_in_use = $webhook_is_in_use( $matched_webhook );
			$webhook_form_id     = (string) $matched_webhook['id'];
			$webhook_form_label  = is_string( $matched_webhook['label'] ?? null ) ? $matched_webhook['label'] : '';
			$webhook_form_scope  = $matched_webhook['scope'];
			$webhook_form_target = is_string( $matched_webhook['target'] ?? null ) ? $matched_webhook['target'] : '';
		}
	} elseif ( ! $skip_webhook_query && ! $is_webhook_modal_only && $requested_webhook_add && ! $webhook_at_limit && array() !== $webhook_offered_scopes ) {
		$webhook_form_open = true;
	}
	$webhook_managed_provider = ! empty( $provider['capabilities']['webhook_lifecycle'] );
	$webhook_provider_label   = is_string( $provider['label'] ?? null ) && '' !== $provider['label'] ? $provider['label'] : __( 'the Git provider', 'ran-booster' );
	$webhook_in_use_warning   = $webhook_managed_provider
		? sprintf(
			/* translators: %s: Git provider name. */
			__( 'Repositories using this secret will need Set up to send the new value, or an updated webhook secret on %s if set up by hand. Leave the secret field blank to keep the saved value.', 'ran-booster' ),
			$webhook_provider_label
		)
		: sprintf(
			/* translators: %s: Git provider name. */
			__( 'Repositories using this secret will need the new value updated on %s. Leave the secret field blank to keep the saved value.', 'ran-booster' ),
			$webhook_provider_label
		);
	$has_top_webhook_error     = '' !== $webhook_form_error
		&& ( 1 !== count( $webhook_field_errors ) || reset( $webhook_field_errors ) !== $webhook_form_error );
	$webhook_first_error_field = '' !== (string) array_key_first( $webhook_field_errors )
		? (string) array_key_first( $webhook_field_errors )
		: '';
	$webhook_label_error       = is_string( $webhook_field_errors['label'] ?? null ) ? $webhook_field_errors['label'] : '';
	$webhook_scope_error       = is_string( $webhook_field_errors['scope'] ?? null ) ? $webhook_field_errors['scope'] : '';
	$webhook_target_error      = is_string( $webhook_field_errors['target'] ?? null ) ? $webhook_field_errors['target'] : '';
	$webhook_secret_error      = is_string( $webhook_field_errors['secret'] ?? null ) ? $webhook_field_errors['secret'] : '';
	$webhook_active_scope      = $webhook_scopes_by_code[ $webhook_form_scope ] ?? null;
	$webhook_show_target       = $webhook_form_open
		&& ( '' !== $webhook_form_id ? ! empty( $webhook_active_scope['requires_target'] ) : $webhook_any_target );
	$webhook_target_required   = $webhook_show_target && ! empty( $webhook_active_scope['requires_target'] );
	$webhook_target_help       = $webhook_show_target && is_string( $webhook_active_scope['description'] ?? null )
		? $webhook_active_scope['description']
		: '';
	$webhook_target_described  = '' !== $webhook_target_error
		? 'ran-booster-webhook-target-error ran-booster-webhook-target-help'
		: 'ran-booster-webhook-target-help';
	$webhook_normalized_target = strtolower( trim( $webhook_form_target, " \t\n\r\0\x0B/" ) );
	$webhook_owner_matched     = false;
	$webhook_repo_matched      = false;
	$webhook_cancel_url        = $is_webhook_modal_only && isset( $provider_return_url ) && is_string( $provider_return_url ) && '' !== $provider_return_url
		? add_query_arg(
			array(
				'edit_webhook_secret' => false,
				'add_webhook_secret'  => false,
			),
			$provider_return_url
		)
		: ( isset( $secrets_url ) && is_string( $secrets_url ) && '' !== $secrets_url
			? $secrets_url
			: $credentials_url );
	$webhook_action_url        = $form_action_url(
		$is_webhook_modal_only && isset( $provider_return_url ) && is_string( $provider_return_url ) && '' !== $provider_return_url
			? $provider_return_url
			: ( isset( $secrets_url ) && is_string( $secrets_url ) && '' !== $secrets_url
				? $secrets_url
				: $credentials_url )
	);
	?>
	<div id="ran-booster-webhook-editor" class="ran-booster-credential-editor ran-booster-credential-dialog-host" data-credential-modal="webhook" data-webhook-draft="<?php echo $webhook_form_draft ? 'true' : 'false'; ?>" data-provider-label="<?php echo esc_attr( $provider['label'] ); ?>"<?php echo '' !== $webhook_form_id ? ' data-webhook-profile-id="' . esc_attr( $webhook_form_id ) . '"' : ''; ?><?php echo $webhook_form_open ? '' : ' hidden'; ?>>
		<div class="ran-booster-dialog__header">
			<?php \RAN\Admin\Component\AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 16 ); ?>
			<h2 id="ran-booster-webhook-modal-title" class="ran-booster-dialog__title"><?php echo esc_html( '' === $webhook_form_id ? __( 'Add webhook secret', 'ran-booster' ) : __( 'Edit webhook secret', 'ran-booster' ) ); ?></h2>
		</div>
		<form id="ran-booster-webhook-profile-form" method="post" action="<?php echo esc_url( $webhook_action_url ); ?>" class="ran-booster-credential-modal__form" autocomplete="off" novalidate<?php echo $has_top_webhook_error ? ' aria-describedby="ran-booster-webhook-profile-error"' : ''; ?> data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-webhook-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'save-webhook-profile' ) ); ?>">
			<?php
			$render_modal_error( 'ran-booster-webhook-profile-error', $has_top_webhook_error, $webhook_form_error );
			\RAN\Admin\Component\NonceField::print(
				\RAN\Admin\ProviderProfileAdminController::nonce_action(
					'save-webhook-profile',
					$webhook_provider_code,
					'' !== $webhook_form_id ? $webhook_form_id : null
				)
			);
			?>
			<input type="hidden" name="ran_booster[action]" value="save-webhook-profile">
			<input type="hidden" name="ran_booster[form_source]" value="webhook_editor">
			<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
			<input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $webhook_form_id ); ?>">
			<?php $render_storage_manual_setup( 'ran-booster-webhook-storage-manual-setup', '' === $webhook_form_id ); ?>
			<p class="ran-booster-dialog__description"><?php esc_html_e( 'Save a signing secret to verify incoming Push-to-Deploy webhook deliveries.', 'ran-booster' ); ?></p>
			<div class="ran-booster-credential-modal__field">
				<label for="ran-booster-webhook-label"><?php esc_html_e( 'Label (required)', 'ran-booster' ); ?> <input id="ran-booster-webhook-label" type="text" name="ran_booster[label]" value="<?php echo esc_attr( $webhook_form_label ); ?>" class="regular-text" required placeholder="<?php esc_attr_e( 'e.g. Organization webhooks', 'ran-booster' ); ?>" data-error-target="ran-booster-webhook-label-error"<?php echo '' !== $webhook_label_error ? ' aria-invalid="true" aria-describedby="ran-booster-webhook-label-error"' : ''; ?><?php echo 'label' === $webhook_first_error_field ? ' autofocus' : ''; ?>></label>
				<?php $render_validity_indicator( 'ran-booster-webhook-label-error', 'label', $webhook_label_error ); ?>
			</div>
			<div class="ran-booster-credential-modal__field">
				<label for="ran-booster-webhook-scope"><?php esc_html_e( 'Scope', 'ran-booster' ); ?> <select id="ran-booster-webhook-scope" name="ran_booster[scope]" class="ran-booster-webhook-scope" data-error-target="ran-booster-webhook-scope-error"<?php echo '' !== $webhook_scope_error ? ' aria-invalid="true" aria-describedby="ran-booster-webhook-scope-error"' : ''; ?><?php echo 'scope' === $webhook_first_error_field ? ' autofocus' : ''; ?>>
					<?php foreach ( $provider['webhook_scopes'] as $scope ) { ?>
						<option value="<?php echo esc_attr( $scope['code'] ); ?>" <?php selected( $webhook_form_scope, $scope['code'] ); ?><?php disabled( '' !== $webhook_form_id && $webhook_form_scope !== $scope['code'] ); ?> data-requires-target="<?php echo $scope['requires_target'] ? '1' : '0'; ?>" data-target-label="<?php echo esc_attr( $scope['target_label'] ); ?>" data-target-placeholder="<?php echo esc_attr( $scope['target_placeholder'] ); ?>" data-description="<?php echo esc_attr( $scope['description'] ); ?>"><?php echo esc_html( $scope['label'] ); ?></option>
					<?php } ?>
				</select></label>
				<?php $render_validity_indicator( 'ran-booster-webhook-scope-error', 'scope', $webhook_scope_error ); ?>
			</div>
			<div class="ran-booster-credential-modal__field ran-booster-webhook-target-field"<?php echo $webhook_show_target ? '' : ' hidden'; ?>>
				<label for="ran-booster-webhook-target"><span class="ran-booster-webhook-target-label"><?php esc_html_e( 'Target (required)', 'ran-booster' ); ?></span>
					<select id="ran-booster-webhook-target" name="ran_booster[target]" class="regular-text" data-webhook-target data-error-target="ran-booster-webhook-target-error" aria-describedby="<?php echo esc_attr( $webhook_target_described ); ?>"<?php echo $webhook_target_required ? ' required' : ''; ?><?php echo '' !== $webhook_target_error ? ' aria-invalid="true"' : ''; ?><?php echo 'target' === $webhook_first_error_field ? ' autofocus' : ''; ?>>
						<optgroup label="<?php esc_attr_e( 'Managed owners', 'ran-booster' ); ?>" data-webhook-target-options="owner">
							<option value="" disabled<?php selected( '' === $webhook_normalized_target && 'repository' !== $webhook_form_scope ); ?>><?php echo esc_html( empty( $managed_repositories['owners'] ) ? __( 'No managed owners available', 'ran-booster' ) : __( 'Choose a managed owner', 'ran-booster' ) ); ?></option>
							<?php
							foreach ( $managed_repositories['owners'] ?? array() as $owner ) {
								$normalized_owner = strtolower( trim( $owner, " \t\n\r\0\x0B/" ) );
								$configured_id    = $configured_webhook_targets[ 'owner:' . $normalized_owner ] ?? '';
								$is_selected      = '' !== $webhook_normalized_target && $normalized_owner === $webhook_normalized_target && ( '' === $webhook_form_id || 'owner' === $webhook_form_scope );
								if ( $is_selected ) {
									$webhook_owner_matched = true;
								}
								$is_disabled = '' !== $webhook_form_id
									? $configured_id !== $webhook_form_id
									: '' !== $configured_id;
								?>
								<option value="<?php echo esc_attr( $owner ); ?>"<?php echo '' !== $configured_id ? ' data-webhook-profile-id="' . esc_attr( $configured_id ) . '"' : ''; ?><?php selected( $is_selected ); ?><?php disabled( $is_disabled ); ?>><?php echo esc_html( '' !== $configured_id ? sprintf( /* translators: 1: configured webhook target. */ __( '%1$s — already configured', 'ran-booster' ), $owner ) : $owner ); ?></option>
							<?php } ?>
							<?php if ( '' !== $webhook_form_id && 'owner' === $webhook_form_scope && '' !== $webhook_form_target && ! $webhook_owner_matched ) { ?>
								<option value="<?php echo esc_attr( $webhook_form_target ); ?>" data-webhook-profile-id="<?php echo esc_attr( $webhook_form_id ); ?>" selected><?php echo esc_html( sprintf( /* translators: 1: configured webhook target. */ __( '%1$s — already configured', 'ran-booster' ), $webhook_form_target ) ); ?></option>
							<?php } ?>
						</optgroup>
						<optgroup label="<?php esc_attr_e( 'Managed repositories', 'ran-booster' ); ?>" data-webhook-target-options="repository">
							<option value="" disabled<?php selected( '' === $webhook_normalized_target && 'repository' === $webhook_form_scope ); ?>><?php echo esc_html( empty( $managed_repositories['repositories'] ) ? __( 'No managed repositories available', 'ran-booster' ) : __( 'Choose a managed repository', 'ran-booster' ) ); ?></option>
							<?php
							foreach ( $managed_repositories['repositories'] ?? array() as $repository ) {
								$repository_target = is_string( $repository['target'] ?? null ) ? $repository['target'] : '';
								$normalized_repo   = strtolower( trim( $repository_target, " \t\n\r\0\x0B/" ) );
								$configured_id     = $configured_webhook_targets[ 'repository:' . $normalized_repo ] ?? '';
								$is_selected       = '' !== $webhook_normalized_target && $normalized_repo === $webhook_normalized_target && ( '' === $webhook_form_id || 'repository' === $webhook_form_scope );
								if ( $is_selected ) {
									$webhook_repo_matched = true;
								}
								$is_disabled = '' !== $webhook_form_id
									? $configured_id !== $webhook_form_id
									: '' !== $configured_id;
								?>
								<option value="<?php echo esc_attr( $repository_target ); ?>"<?php echo '' !== $configured_id ? ' data-webhook-profile-id="' . esc_attr( $configured_id ) . '"' : ''; ?><?php selected( $is_selected ); ?><?php disabled( $is_disabled ); ?>><?php echo esc_html( '' !== $configured_id ? sprintf( /* translators: 1: configured webhook target. */ __( '%1$s — already configured', 'ran-booster' ), $repository_target ) : $repository_target ); ?></option>
							<?php } ?>
							<?php if ( '' !== $webhook_form_id && 'repository' === $webhook_form_scope && '' !== $webhook_form_target && ! $webhook_repo_matched ) { ?>
								<option value="<?php echo esc_attr( $webhook_form_target ); ?>" data-webhook-profile-id="<?php echo esc_attr( $webhook_form_id ); ?>" selected><?php echo esc_html( sprintf( /* translators: 1: configured webhook target. */ __( '%1$s — already configured', 'ran-booster' ), $webhook_form_target ) ); ?></option>
							<?php } ?>
						</optgroup>
					</select>
				</label>
				<?php $render_validity_indicator( 'ran-booster-webhook-target-error', 'target', $webhook_target_error ); ?>
				<span id="ran-booster-webhook-target-help" class="description ran-booster-webhook-target-help"><?php echo esc_html( $webhook_target_help ); ?></span>
			</div>
			<?php if ( array() !== $webhook_profiles ) { ?>
				<?php
				\RAN\Admin\Component\AdminNotice::print_text(
					'warning',
					$webhook_in_use_warning,
					array(
						'attributes' => array(
							'data-ran-booster-webhook-in-use-warning' => true,
							'hidden' => ! $webhook_form_in_use,
						),
					)
				);
				?>
			<?php } ?>
			<?php
			$webhook_secret_format = is_string( $provider['webhook_verification_scheme'] ?? null )
				&& \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS === $provider['webhook_verification_scheme']
				? \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS
				: '';
			?>
			<div class="ran-booster-credential-modal__field ran-booster-portability__password-primary" data-webhook-secret-tools data-copy-value-tools<?php echo '' !== $webhook_secret_format ? ' data-ran-booster-secret-format="' . esc_attr( $webhook_secret_format ) . '"' : ''; ?>>
				<label for="ran-booster-webhook-secret"><span class="ran-booster-webhook-secret-label" data-add-label="<?php esc_attr_e( 'Webhook secret (required)', 'ran-booster' ); ?>" data-edit-label="<?php esc_attr_e( 'Webhook secret', 'ran-booster' ); ?>"><?php echo esc_html( '' === $webhook_form_id ? __( 'Webhook secret (required)', 'ran-booster' ) : __( 'Webhook secret', 'ran-booster' ) ); ?></span></label>
				<?php
				$secret_field_id              = 'ran-booster-webhook-secret';
				$secret_field_name            = 'ran_booster[secret]';
				$secret_field_error_target    = 'ran-booster-webhook-secret-error';
				$secret_field_describedby     = trim(
					( '' !== $webhook_secret_error ? 'ran-booster-webhook-secret-error ' : '' )
					. 'ran-booster-webhook-secret-guidance'
					. ( null !== $storage_manual_setup_notice && '' === $webhook_form_id ? ' ran-booster-webhook-storage-manual-setup' : '' )
				);
				$secret_field_placeholder     = __( 'Long random secret', 'ran-booster' );
				$secret_field_add_placeholder = $secret_field_placeholder;
				$secret_field_show_generate   = true;
				$secret_field_disabled        = false;
				$secret_field_format          = $webhook_secret_format;
				ob_start();
				require __DIR__ . '/secret-field.php';
				unset( $secret_field_format );
				$webhook_secret_field_html = (string) ob_get_clean();
				$webhook_secret_extra      = ( '' === $webhook_form_id ? ' required' : '' )
					. ( '' !== $webhook_secret_error
						? ' aria-invalid="true"' . ( 'secret' === $webhook_first_error_field ? ' autofocus' : '' )
						: '' );
				if ( '' !== $webhook_secret_extra ) {
					$webhook_secret_field_html = (string) preg_replace(
						'/<input\b([^>]*)>/',
						'<input$1' . $webhook_secret_extra . '>',
						$webhook_secret_field_html,
						1
					);
				}
				echo $webhook_secret_field_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered and escaped by secret-field.php; only static required/ARIA/focus attributes are appended.
				?>
				<?php $render_validity_indicator( 'ran-booster-webhook-secret-error', 'secret', $webhook_secret_error ); ?>
				<span id="ran-booster-webhook-secret-guidance" class="description ran-booster-secret-help ran-booster-portability__password-guidance"><strong><?php esc_html_e( 'Copy the secret before saving.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Paste the same value into the Git provider webhook. Booster will not reveal a saved secret again, and saving it here does not create or verify the remote webhook. On edit, leave the field unchanged to retain the saved secret.', 'ran-booster' ); ?></span>
				<span class="ran-booster-portability__password-status" data-copy-value-status data-generated-message="<?php echo esc_attr( '' !== $webhook_secret_format ? __( 'A secure webhook secret was generated.', 'ran-booster' ) : __( 'A secure 64-character webhook secret was generated.', 'ran-booster' ) ); ?>" data-copied-message="<?php esc_attr_e( 'Webhook secret copied to the clipboard.', 'ran-booster' ); ?>" data-generation-failed-message="<?php esc_attr_e( 'Booster could not generate a webhook secret securely in this browser. Enter one manually.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The webhook secret is selected; use your browser’s copy command.', 'ran-booster' ); ?>" data-copy-masked-failed-message="<?php esc_attr_e( 'Clipboard access failed. Choose Show secret, then use your browser’s copy command.', 'ran-booster' ); ?>" role="status" aria-live="polite" aria-atomic="true"></span>
			</div>
			<?php if ( $shows_storage_setup_note ) { ?>
				<p class="description" data-ran-booster-storage-setup-note<?php echo '' === $webhook_form_id ? '' : ' hidden'; ?>><?php esc_html_e( 'Booster will create encrypted storage for credentials and add one line to wp-config.php.', 'ran-booster' ); ?></p>
			<?php } ?>
			<div class="ran-booster-credential-modal__actions" data-dialog-footer>
				<?php if ( $webhook_form_open ) { ?>
					<a href="<?php echo esc_url( $webhook_cancel_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true ) ); ?>" data-webhook-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
				<?php } else { ?>
					<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" data-webhook-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				<?php } ?>
				<button type="submit" form="ran-booster-webhook-profile-form" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Saving…', 'ran-booster' ); ?>"><?php esc_html_e( 'Save webhook secret', 'ran-booster' ); ?></button>
			</div>
		</form>
	</div>
	<?php
}
