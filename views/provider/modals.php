<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Provider credential, delete/swap confirmation, and webhook-secret modal forms.
 * Served on demand via HTMX fragment requests ($provider_modal_fragment) or inline
 * for no-JS/deep-link/draft-error states ($provider_modal_inline_only).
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
 * @var array<string, string>|null $package_type_labels
 * @var array<string, mixed> $provider
 * @var list<array<string, mixed>> $webhook_profiles
 * @var array<string, mixed>|null $managed_repositories
 * @var array<string, mixed>|null $webhook_assistance_readiness
 * @var array{rows: list<array<string, mixed>>, total: int, pages: int, current: int}|null $webhook_list
 * @var bool|null $webhook_modal_only
 * @var bool|null $manual_setup_has_failure
 * @var array{id: string, label: string, scope: string, target: string, error: string, field_errors: array<string, string>}|null $pending_webhook_failure
 * @var string|null $provider_modal_fragment
 * @var bool|null $provider_modal_inline_only
 * @var string|null $provider_modal_return_url
 * @var string|null $provider_modal_webhook_id
 * @var array{
 *     id: string,
 *     label: string,
 *     usage_available: bool,
 *     usage_total: int,
 *     packages: list<array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}>,
 *     replacement_options: list<array{id: string, label: string}>,
 *     public_lookup_default: bool,
 *     dialog_mode: 'alert'|'dialog'
 * }|null $provider_modal_target
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$modal_fragment    = isset( $provider_modal_fragment ) && is_string( $provider_modal_fragment ) ? $provider_modal_fragment : null;
$modal_inline_only = ! empty( $provider_modal_inline_only ) && null === $modal_fragment;
$modal_return_url  = isset( $provider_modal_return_url ) && is_string( $provider_modal_return_url ) ? trim( $provider_modal_return_url ) : '';
$modal_type_labels = isset( $package_type_labels ) && is_array( $package_type_labels )
	? $package_type_labels
	: array(
		'plugin' => __( 'Plugin', 'ran-booster' ),
		'theme'  => __( 'Theme', 'ran-booster' ),
	);

$provider_profile_interaction_values = static function ( string $action ): string {
	$values = wp_json_encode(
		array(
			'ran_booster_interaction[operation]' => 'core:' . $action,
			'ran_booster_interaction[target]'    => \RAN\Admin\ProviderProfileAdminController::TARGET_KEY,
		)
	);

	return is_string( $values ) ? $values : '{}';
};

$form_action_url = static function ( string $fallback_url ) use ( $modal_return_url ): string {
	if ( '' !== $modal_return_url
		&& str_starts_with( $modal_return_url, '/' )
		&& ! str_starts_with( $modal_return_url, '//' )
		&& ! str_starts_with( $modal_return_url, '/\\' ) ) {
		$fragment = strpos( $modal_return_url, '#' );

		return false === $fragment ? $modal_return_url : substr( $modal_return_url, 0, $fragment );
	}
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

$render_modal_error = static function ( string $id, bool $visible = false, string $message = '' ): void {
	\RAN\Admin\Component\AdminNotice::print(
		'error',
		'<p data-ran-booster-ui-notice-primary>' . ( $visible ? wp_kses( \RAN\Admin\ProviderProfileAdminController::storage_error_html( $message ), array( 'a' => array( 'href' => true ) ) ) : '' ) . '</p>',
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

$is_webhook_modal_only  = ! empty( $webhook_modal_only );
$can_render_credentials = ! $is_webhook_modal_only && $has_credential_settings && ! $credentials_read_only && \RAN\Secrets\CredentialAuthority::held();
$render_access_editor   = $can_render_credentials && (
	'access' === $modal_fragment
	|| ( null === $modal_fragment && ( ! $modal_inline_only || ! empty( $credential_form['open'] ) || ( isset( $credential_form_error ) && '' !== $credential_form_error ) ) )
);
$render_action_modals   = $can_render_credentials && (
	in_array( $modal_fragment, array( 'delete-access', 'swap-access' ), true )
	|| ( null === $modal_fragment && ! $modal_inline_only )
);

if ( $render_access_editor ) {
	$provider_trust_notice        = is_string( $provider['trust_notice'] ?? null ) ? $provider['trust_notice'] : '';
	$credential_field_errors      = is_array( $credential_form['field_errors'] ?? null ) ? $credential_form['field_errors'] : array();
	$has_top_credential_error     = isset( $credential_form_error ) && '' !== $credential_form_error
		&& ( 1 !== count( $credential_field_errors ) || reset( $credential_field_errors ) !== $credential_form_error );
	$credential_first_error_field = '' !== (string) array_key_first( $credential_field_errors ) ? (string) array_key_first( $credential_field_errors ) : '';
	$access_label_error           = is_string( $credential_field_errors['label'] ?? null ) ? $credential_field_errors['label'] : '';
	$access_kind_error            = is_string( $credential_field_errors['kind'] ?? null ) ? $credential_field_errors['kind'] : '';
	$access_expires_error         = is_string( $credential_field_errors['expires_on'] ?? null ) ? $credential_field_errors['expires_on'] : '';
	$access_secret_error          = is_string( $credential_field_errors['secret'] ?? null ) ? $credential_field_errors['secret'] : '';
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
	$access_secret_help_text   = '' === $credential_form['id']
		? __( 'Required when adding.', 'ran-booster' )
		: __( 'A credential secret is already saved. Leave this field unchanged to keep it, or enter a replacement.', 'ran-booster' );
	$access_expires_utc_min    = gmdate( 'Y-m-d' );
	$access_secret_describedby = trim(
		( '' !== $access_secret_error ? 'ran-booster-access-secret-error ' : '' )
		. 'ran-booster-access-secret-help'
		. ( null !== $storage_manual_setup_notice && '' === $credential_form['id'] ? ' ran-booster-access-storage-manual-setup' : '' )
	);
	$access_provider_label     = is_string( $provider['label'] ?? null ) ? $provider['label'] : '';
	$access_dialog_title       = '' === $credential_form['id']
		/* translators: %s: Git provider name. */
		? sprintf( __( 'Add %s repository credential', 'ran-booster' ), $access_provider_label )
		/* translators: %s: Git provider name. */
		: sprintf( __( 'Edit %s repository credential', 'ran-booster' ), $access_provider_label );
	$access_modal_title      = 'access' === $modal_fragment
		? $access_dialog_title
		: ( '' === $credential_form['id']
			? __( 'Add repository credential', 'ran-booster' )
			: __( 'Edit repository credential', 'ran-booster' ) );
	$access_secret_autofocus = 'secret' === $credential_first_error_field
		|| ( '' === $credential_first_error_field && '' !== $credential_form['id'] && empty( $credential_form['draft'] ) );
	?>
	<div id="ran-booster-credential-editor" class="ran-booster-credential-editor" data-credential-draft="<?php echo ! empty( $credential_form['draft'] ) ? 'true' : 'false'; ?>" data-credential-modal="access" data-provider-modal="access" data-dialog-title="<?php echo esc_attr( $access_dialog_title ); ?>" hx-history="false" data-provider-label="<?php echo esc_attr( $access_provider_label ); ?>"<?php echo $credential_form['open'] || 'access' === $modal_fragment ? '' : ' hidden'; ?>>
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
					<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-access-label-error', $access_label_error, 'label', '' === $access_label_error ); ?>
				</div>
				<p class="description" data-credential-native-help><?php esc_html_e( 'Complete the fields for your chosen credential type. Other credential fields are ignored.', 'ran-booster' ); ?></p>
				<div class="ran-booster-credential-modal__field-row">
					<div class="ran-booster-credential-modal__field">
						<label for="ran-booster-access-kind"><?php esc_html_e( 'Credential type', 'ran-booster' ); ?> <select id="ran-booster-access-kind" name="ran_booster[kind]" class="ran-booster-credential-kind" data-error-target="ran-booster-access-kind-error"<?php echo '' !== $access_kind_error ? ' aria-invalid="true" aria-describedby="ran-booster-access-kind-error"' : ''; ?><?php echo 'kind' === $credential_first_error_field ? ' autofocus' : ''; ?>>
							<?php foreach ( $provider['credential_kinds'] as $kind ) { ?>
								<option value="<?php echo esc_attr( $kind['code'] ); ?>" <?php selected( $credential_form['kind'], $kind['code'] ); ?> data-secret-label="<?php echo esc_attr( $kind['secret_label'] ); ?>" data-secret-placeholder="<?php echo esc_attr( $kind['secret_placeholder'] ); ?>"><?php echo esc_html( $kind['short_label'] ?? $kind['label'] ); ?></option>
							<?php } ?>
						</select></label>
						<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-access-kind-error', $access_kind_error, 'kind', '' === $access_kind_error ); ?>
					</div>
					<div class="ran-booster-credential-modal__field">
						<label for="ran-booster-access-expires-on"><?php esc_html_e( 'Expiry / removal date', 'ran-booster' ); ?> <input id="ran-booster-access-expires-on" type="date" name="ran_booster[expires_on]" value="<?php echo esc_attr( $credential_form['expires_on'] ); ?>" data-provider-max="<?php echo esc_attr( $credential_form['provider_max'] ); ?>" data-self-destruct-min="<?php echo esc_attr( $access_expires_utc_min ); ?>"<?php echo ! empty( $credential_form['self_destruct'] ) ? ' min="' . esc_attr( $access_expires_utc_min ) . '" required' : ''; ?> class="regular-text ran-booster-expiry-date" data-error-target="ran-booster-access-expires-on-error"<?php echo '' !== $access_expires_error ? ' aria-invalid="true" aria-describedby="ran-booster-access-expires-on-error"' : ''; ?><?php echo 'expires_on' === $credential_first_error_field ? ' autofocus' : ''; ?>></label>
						<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-access-expires-on-error', $access_expires_error, 'expires_on', '' === $access_expires_error ); ?>
					</div>
				</div>
				<?php
				$field_kinds   = array();
				$field_by_kind = array();
				foreach ( $provider['credential_kinds'] as $kind ) {
					foreach ( $kind['fields'] as $field ) {
						$field_kinds[ $field['key'] ][]                  = $kind['code'];
						$field_by_kind[ $field['key'] ][ $kind['code'] ] = $field;
					}
				}
				foreach ( $field_by_kind as $field_key => $kind_fields ) {
					$field              = $kind_fields[ $credential_form['kind'] ] ?? reset( $kind_fields );
					$kinds              = implode( ',', $field_kinds[ $field_key ] );
					$field_type         = in_array( $field['type'] ?? '', array( 'text', 'email', 'url' ), true ) ? (string) $field['type'] : 'text';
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
								'help_label'  => sprintf(
									/* translators: %s: credential field label. */
									__( 'About %s', 'ran-booster' ),
									$kind_field['label']
								),
								'type'        => in_array( $kind_field['type'] ?? '', array( 'text', 'email', 'url' ), true ) ? (string) $kind_field['type'] : 'text',
								'required'    => ! empty( $kind_field['required'] ),
								'placeholder' => (string) ( $kind_field['placeholder'] ?? '' ),
								'description' => $kind_desc,
							);
						}
						$encoded_json      = wp_json_encode( $kind_meta, JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_APOS );
						$encoded_kind_meta = is_string( $encoded_json ) ? $encoded_json : '';
					}
					$config_label = ! empty( $field['required'] )
						? sprintf(
							/* translators: %s: required field label. */
							__( '%s (required)', 'ran-booster' ),
							$field['label']
						)
						: $field['label'];
					$config_help_label = sprintf(
						/* translators: %s: credential field label. */
						__( 'About %s', 'ran-booster' ),
						$field['label']
					);
					?>
					<div class="ran-booster-credential-modal__field ran-booster-credential-config-field" data-kinds="<?php echo esc_attr( $kinds ); ?>" data-required="<?php echo ! empty( $field['required'] ) ? '1' : '0'; ?>"<?php echo '' !== $encoded_kind_meta ? ' data-kind-meta="' . esc_attr( $encoded_kind_meta ) . '"' : ''; ?>>
						<?php if ( $has_any_help ) { ?>
							<div class="ran-booster-popover-anchor">
								<label for="<?php echo esc_attr( $config_id ); ?>"><span data-credential-config-label><?php echo esc_html( $config_label ); ?></span></label>
								<?php
								if ( '' !== $active_description ) {
									\RAN\Admin\Component\Popover::print( $config_help_label, '<p>' . esc_html( $active_description ) . '</p>' );
								} else {
									$hidden_popover = preg_replace(
										'/^<details class="ran-booster-popover" data-ran-booster-popover\b/',
										'<details class="ran-booster-popover" hidden',
										\RAN\Admin\Component\Popover::markup( $config_help_label, '<p></p>' ),
										1
									);
									echo is_string( $hidden_popover ) ? $hidden_popover : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Popover::markup() escapes the label; empty paragraph is populated by JS when a described kind is active.
								}
								?>
							</div>
						<?php } else { ?>
							<label for="<?php echo esc_attr( $config_id ); ?>"><span data-credential-config-label><?php echo esc_html( $config_label ); ?></span></label>
						<?php } ?>
						<input id="<?php echo esc_attr( $config_id ); ?>" type="<?php echo esc_attr( $field_type ); ?>" name="ran_booster[configuration][<?php echo esc_attr( $field_key ); ?>]" class="regular-text" autocapitalize="none" spellcheck="false" placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>" value="<?php echo esc_attr( $credential_form['configuration'][ $field_key ] ?? '' ); ?>" data-error-target="<?php echo esc_attr( $config_error_id ); ?>"<?php echo $config_required ? ' required' : ''; ?><?php echo '' !== $config_error ? ' aria-invalid="true" aria-describedby="' . esc_attr( $config_error_id ) . '"' : ''; ?><?php echo $config_error_key === $credential_first_error_field ? ' autofocus' : ''; ?>>
						<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( $config_error_id, $config_error, $config_error_key, '' === $config_error ); ?>
					</div>
				<?php } ?>
				<div class="ran-booster-credential-modal__field ran-booster-popover-anchor">
					<label for="ran-booster-access-self-destruct"><input id="ran-booster-access-self-destruct" type="checkbox" name="ran_booster[self_destruct]" value="1" <?php checked( $credential_form['self_destruct'] ); ?> class="ran-booster-credential-self-destruct"> <?php esc_html_e( 'Automatically remove this saved credential after this date', 'ran-booster' ); ?></label>
					<?php
					\RAN\Admin\Component\Popover::print(
						__( 'About expiry and automatic removal', 'ran-booster' ),
						'<p>' . wp_kses(
							__( 'Sets an expiry reminder in Booster. If automatic removal is checked, Booster stops using the credential and deletes it after that day (UTC) — Booster does <em>not</em> revoke the token from your Git provider. If your Git provider reports an expiry date, you can choose an earlier date, but not a later one.', 'ran-booster' ),
							array( 'em' => array() )
						) . '</p>'
					);
					?>
				</div>
				<div class="ran-booster-credential-modal__field" data-access-secret-tools>
					<label for="ran-booster-access-secret"><span class="ran-booster-secret-label"><?php esc_html_e( 'Credential secret', 'ran-booster' ); ?></span></label>
					<?php
					$secret_input = array(
						'id'                   => 'ran-booster-access-secret',
						'name'                 => 'ran_booster[secret]',
						'input_class'          => 'ran-booster-secret-input',
						'autocomplete'         => 'off',
						'autocapitalize'       => 'none',
						'spellcheck'           => 'false',
						'error_target'         => 'ran-booster-access-secret-error',
						'describedby'          => $access_secret_describedby,
						'required'             => '' === $credential_form['id'],
						'invalid'              => '' !== $access_secret_error,
						'autofocus'            => $access_secret_autofocus,
						'input_attributes'     => array( 'data-saved' => '' === $credential_form['id'] ? 'false' : 'true' ),
						'visibility_class'     => 'wp-hide-pw ran-booster-secret-field__visibility',
						'visibility_attr'      => 'data-access-secret-visibility',
						'visibility_icon_attr' => 'data-access-secret-visibility-icon',
						'show_label'           => __( 'Show credential secret', 'ran-booster' ),
						'hide_label'           => __( 'Hide credential secret', 'ran-booster' ),
						'wrap_control'         => false,
					);
					require dirname( __DIR__ ) . '/secret-input.php';
					unset( $secret_input );
					\RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-access-secret-error', $access_secret_error, 'secret', '' === $access_secret_error );
					?>
					<span id="ran-booster-access-secret-help" class="description ran-booster-secret-help" data-access-secret-help data-add-message="<?php esc_attr_e( 'Required when adding.', 'ran-booster' ); ?>" data-edit-message="<?php esc_attr_e( 'A credential secret is already saved. Leave this field unchanged to keep it, or enter a replacement.', 'ran-booster' ); ?>"><?php echo esc_html( $access_secret_help_text ); ?></span>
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
	<?php
}

if ( $render_action_modals ) {
	$action_modal_target  = isset( $provider_modal_target ) && is_array( $provider_modal_target ) ? $provider_modal_target : null;
	$modal_provider_label = is_string( $provider['label'] ?? null ) && '' !== $provider['label']
		? $provider['label']
		: __( 'the Git provider', 'ran-booster' );
	$action_modal_configs = array(
		'delete-access' => array(
			'prefix'              => 'delete',
			'action'              => 'delete-access-profile',
			'title'               => __( 'Delete repository credential?', 'ran-booster' ),
			/* translators: 1: credential label, 2: Git provider name. */
			'description'         => __( 'Permanently remove %1$s from this site. Revoke it at %2$s to invalidate it elsewhere.', 'ran-booster' ),
			'replacement_label'   => __( 'Replacement credential (required)', 'ran-booster' ),
			'replacement_help'    => __( 'Connected packages switch before deletion.', 'ran-booster' ),
			/* translators: 1: provider label. */
			'transfer_help'       => sprintf( __( 'Uncheck to return %1$s public lookup to Anonymous instead.', 'ran-booster' ), $modal_provider_label ),
			'include_default_opt' => true,
			'confirm_label'       => __( 'Delete', 'ran-booster' ),
			'confirm_class'       => \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ),
		),
		'swap-access'   => array(
			'prefix'              => 'swap',
			'action'              => 'swap-access-profile',
			'title'               => __( 'Swap credential consumers', 'ran-booster' ),
			/* translators: 1: credential label. */
			'description'         => __( 'Switch connected packages from %1$s to another credential. The existing credential stays saved.', 'ran-booster' ),
			'replacement_label'   => __( 'Target credential (required)', 'ran-booster' ),
			'replacement_help'    => __( 'Connected packages switch to this credential. The current one stays saved.', 'ran-booster' ),
			/* translators: 1: provider label. */
			'transfer_help'       => sprintf( __( 'Uncheck to keep %1$s public lookup assigned to the current credential.', 'ran-booster' ), $modal_provider_label ),
			'include_default_opt' => false,
			'confirm_label'       => __( 'Swap consumers', 'ran-booster' ),
			'confirm_class'       => \RAN\Admin\Component\ButtonClasses::primary(),
		),
	);

	foreach ( $action_modal_configs as $action_modal_key => $action_modal ) {
		if ( null !== $modal_fragment && $action_modal_key !== $modal_fragment ) {
			continue;
		}
		$prefix             = $action_modal['prefix'];
		$is_delete          = 'delete' === $prefix;
		$has_target         = null !== $action_modal_target && $action_modal_key === $modal_fragment;
		$target_id          = $has_target ? $action_modal_target['id'] : '';
		$target_label       = $has_target ? sprintf( /* translators: %s: credential label. */ __( '“%s”', 'ran-booster' ), $action_modal_target['label'] ) : '';
		$usage_known        = $has_target && $action_modal_target['usage_available'];
		$usage_total        = $has_target ? $action_modal_target['usage_total'] : 0;
		$in_use             = $usage_known && $usage_total > 0;
		$is_public_def      = $has_target && $action_modal_target['public_lookup_default'];
		$target_packages    = $has_target ? $action_modal_target['packages'] : array();
		$show_packages      = $in_use && array() !== $target_packages;
		$show_public_impact = $is_delete ? $is_public_def : ( $has_target && ! $in_use && $is_public_def );
		$packages_heading   = $usage_total > 0
			/* translators: %d: number of managed packages using this credential. */
			? sprintf( __( 'Connected packages (%d)', 'ran-booster' ), $usage_total )
			: __( 'Connected packages', 'ran-booster' );
		$replacements     = $has_target ? $action_modal_target['replacement_options'] : $delete_replacement_options;
		$show_replacement = ! $is_delete || ( $has_target && $in_use );
		$replacement_req  = $is_delete ? ( $has_target && $in_use ) : ( ! $has_target || array() !== $replacements );
		$replacement_dis  = $is_delete ? ( ! $has_target || ! $in_use ) : ( $has_target && array() === $replacements );
		$transfer_dis     = $is_delete || ! ( $has_target && $is_public_def && ! $in_use );
		$confirm_disabled = $has_target && ( ! $usage_known || ( ! $is_delete && array() === $replacements ) );
		$dialog_mode      = $has_target ? $action_modal_target['dialog_mode'] : 'dialog';
		$form_id          = 'ran-booster-' . $prefix . '-access-profile-form';
		$error_id         = 'ran-booster-' . $prefix . '-access-profile-error';
		$desc_id          = 'ran-booster-' . $prefix . '-access-modal-description';
		$replace_id       = 'ran-booster-' . $prefix . '-access-replacement';
		$replace_err_id   = $replace_id . '-error';
		$replace_help_id  = $replace_id . '-help';
		$transfer_id      = 'ran-booster-' . $prefix . '-access-transfer-public-lookup';
		$transfer_help_id = $transfer_id . '-help';
		$swap_public_help = __( 'Public lookup switches to this credential. The current one stays saved.', 'ran-booster' );
		?>
		<div id="ran-booster-<?php echo esc_attr( $prefix ); ?>-access-modal" class="ran-booster-credential-dialog-host" data-credential-<?php echo esc_attr( $prefix ); ?>-modal data-provider-modal="<?php echo esc_attr( $action_modal_key ); ?>" data-dialog-mode="<?php echo esc_attr( $dialog_mode ); ?>" data-public-lookup-default="<?php echo $is_public_def ? '1' : '0'; ?>"<?php echo ! $is_delete && $has_target ? ' data-swap-usage-total="' . esc_attr( (string) $usage_total ) . '"' : ''; ?><?php echo $has_target ? '' : ' hidden'; ?>>
			<div class="ran-booster-dialog__header">
				<?php \RAN\Admin\Component\AdminIcon::print( 'key', 'ran-booster-icon--muted', 16 ); ?>
				<h2 id="ran-booster-<?php echo esc_attr( $prefix ); ?>-access-modal-title" class="ran-booster-dialog__title"><?php echo esc_html( $action_modal['title'] ); ?></h2>
			</div>
			<form id="<?php echo esc_attr( $form_id ); ?>" method="post" action="<?php echo esc_url( $has_target ? $form_action_url( $credentials_url ) : '' ); ?>" class="ran-booster-credential-modal__form" novalidate aria-describedby="<?php echo esc_attr( $desc_id ); ?>" data-ran-booster-enhanced-mutation data-ran-booster-credential-action-form="<?php echo esc_attr( $prefix ); ?>" data-ran-booster-error-target="#<?php echo esc_attr( $error_id ); ?>" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( $action_modal['action'] ) ); ?>">
				<?php
				if ( $has_target ) {
					\RAN\Admin\Component\NonceField::print(
						\RAN\Admin\ProviderProfileAdminController::nonce_action( $action_modal['action'], (string) $provider['code'], $target_id )
					);
				} else {
					?>
					<input type="hidden" name="_wpnonce" value="" />
					<?php
					if ( function_exists( 'wp_referer_field' ) ) {
						wp_referer_field();
					}
				}
				?>
				<input type="hidden" name="ran_booster[action]" value="<?php echo esc_attr( $action_modal['action'] ); ?>">
				<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
				<input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $target_id ); ?>">
				<input type="hidden" name="ran_booster[confirmed]" value="1">
				<?php if ( $is_delete ) { ?>
					<div class="ran-booster-popover-anchor ran-booster-delete-credential-lead">
						<p class="ran-booster-dialog__description" id="<?php echo esc_attr( $desc_id ); ?>"><?php printf( esc_html( $action_modal['description'] ), '<strong data-delete-credential-label>' . esc_html( $target_label ) . '</strong>', esc_html( $modal_provider_label ) ); ?></p>
						<?php \RAN\Admin\Component\Popover::print( __( 'About deleting credentials', 'ran-booster' ), '<p>' . esc_html__( 'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.', 'ran-booster' ) . '</p>' ); ?>
					</div>
					<p data-delete-credential-unused<?php echo $has_target && ( ! $usage_known || $in_use ) ? ' hidden' : ''; ?>><?php esc_html_e( 'Booster has verified that no managed package currently uses this credential.', 'ran-booster' ); ?></p>
				<?php } else { ?>
					<p class="ran-booster-dialog__description" id="<?php echo esc_attr( $desc_id ); ?>"><?php printf( esc_html( $action_modal['description'] ), '<strong data-swap-credential-label>' . esc_html( $target_label ) . '</strong>' ); ?></p>
				<?php } ?>
				<div class="ran-booster-delete-credential-impact" data-<?php echo esc_attr( $prefix ); ?>-credential-impact<?php echo $in_use || $show_public_impact ? '' : ' hidden'; ?>>
					<section class="ran-booster-delete-credential-packages" data-<?php echo esc_attr( $prefix ); ?>-credential-packages aria-labelledby="ran-booster-<?php echo esc_attr( $prefix ); ?>-credential-packages-title"<?php echo $in_use ? '' : ' hidden'; ?>>
						<p id="ran-booster-<?php echo esc_attr( $prefix ); ?>-credential-packages-title" class="ran-booster-delete-credential-packages__title"><strong><?php echo esc_html( $packages_heading ); ?></strong></p>
						<?php
						if ( $show_packages ) {
							\RAN\Admin\ProviderProfileListPresenter::print_confirm_package_list( $target_packages, $modal_type_labels );
						}
						?>
					</section>
					<?php if ( $is_delete ) { ?>
						<div class="ran-booster-popover-anchor" data-delete-credential-public-default<?php echo $is_public_def ? '' : ' hidden'; ?>>
							<p class="ran-booster-delete-credential-impact__notice" data-delete-credential-public-default-text><?php \RAN\Admin\Component\NoticeIcon::print_status( 'warning' ); ?><span><?php esc_html_e( 'Public lookup reverts to Anonymous.', 'ran-booster' ); ?></span></p>
							<?php \RAN\Admin\Component\Popover::print( __( 'About public lookup fallback', 'ran-booster' ), '<p>' . esc_html( sprintf( /* translators: 1: provider label. */ __( 'Deleting this credential returns %1$s public repository lookup to Anonymous and the Git provider’s public API limits.', 'ran-booster' ), $modal_provider_label ) ) . '</p>' ); ?>
						</div>
					<?php } else { ?>
						<p class="ran-booster-delete-credential-impact__notice" data-swap-credential-public-only<?php echo $show_public_impact ? '' : ' hidden'; ?>><?php echo esc_html( sprintf( /* translators: 1: provider label. */ __( 'Default for %1$s public lookup. Choosing another saved credential transfers it without removing this one.', 'ran-booster' ), $modal_provider_label ) ); ?></p>
					<?php } ?>
				</div>
				<div class="ran-booster-credential-modal__field" data-<?php echo esc_attr( $prefix ); ?>-credential-replacement-field<?php echo $show_replacement ? '' : ' hidden'; ?>>
					<label for="<?php echo esc_attr( $replace_id ); ?>"><?php echo esc_html( $action_modal['replacement_label'] ); ?>
						<select id="<?php echo esc_attr( $replace_id ); ?>" name="ran_booster[replacement_id]" data-<?php echo esc_attr( $prefix ); ?>-credential-replacement data-error-target="<?php echo esc_attr( $replace_err_id ); ?>" aria-describedby="<?php echo esc_attr( $replace_help_id ); ?>"<?php echo $replacement_req ? ' required' : ''; ?><?php disabled( $replacement_dis ); ?>>
							<option value=""><?php esc_html_e( 'Choose a replacement', 'ran-booster' ); ?></option>
							<?php if ( $action_modal['include_default_opt'] ) { ?>
								<option value="<?php echo esc_attr( \RAN\Admin\CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT ); ?>"><?php esc_html_e( 'Default / public repository', 'ran-booster' ); ?></option>
							<?php } ?>
							<?php foreach ( $replacements as $replacement_option ) { ?>
								<option value="<?php echo esc_attr( $replacement_option['id'] ); ?>"><?php echo esc_html( $replacement_option['label'] ); ?></option>
							<?php } ?>
						</select>
					</label>
					<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( $replace_err_id, '', 'replacement_id', true ); ?>
					<?php if ( $is_delete ) { ?>
						<div class="ran-booster-popover-anchor">
							<span id="<?php echo esc_attr( $replace_help_id ); ?>" class="description"><?php echo esc_html( $action_modal['replacement_help'] ); ?></span>
							<?php \RAN\Admin\Component\Popover::print( __( 'About replacement options', 'ran-booster' ), '<p>' . esc_html__( 'Choosing Default / public repository leaves private packages without an explicit credential; they will not authenticate unless a deployment constant covers them.', 'ran-booster' ) . '</p>' ); ?>
						</div>
					<?php } else { ?>
						<span id="<?php echo esc_attr( $replace_help_id ); ?>" class="description" data-swap-credential-replacement-help data-packages-message="<?php echo esc_attr( $action_modal['replacement_help'] ); ?>" data-public-only-message="<?php echo esc_attr( $swap_public_help ); ?>"><?php echo esc_html( $has_target && ! $in_use ? $swap_public_help : $action_modal['replacement_help'] ); ?></span>
					<?php } ?>
				</div>
				<div class="ran-booster-credential-modal__field" data-<?php echo esc_attr( $prefix ); ?>-credential-public-transfer hidden>
					<label for="<?php echo esc_attr( $transfer_id ); ?>"><input id="<?php echo esc_attr( $transfer_id ); ?>" type="checkbox" name="ran_booster[transfer_public_lookup]" value="1" checked<?php disabled( $transfer_dis ); ?> aria-describedby="<?php echo esc_attr( $transfer_help_id ); ?>" data-<?php echo esc_attr( $prefix ); ?>-credential-public-transfer-input> <?php esc_html_e( 'Transfer default public repository lookup to the replacement credential', 'ran-booster' ); ?></label>
					<span id="<?php echo esc_attr( $transfer_help_id ); ?>" class="description"><?php echo esc_html( $action_modal['transfer_help'] ); ?></span>
				</div>
				<?php $render_modal_error( $error_id ); ?>
				<div class="ran-booster-credential-modal__actions" data-dialog-footer>
					<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" data-<?php echo esc_attr( $prefix ); ?>-credential-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
					<button type="submit" form="<?php echo esc_attr( $form_id ); ?>" class="<?php echo esc_attr( $action_modal['confirm_class'] ); ?>" data-<?php echo esc_attr( $prefix ); ?>-credential-confirm<?php disabled( $confirm_disabled ); ?>><?php echo esc_html( $action_modal['confirm_label'] ); ?></button>
				</div>
			</form>
		</div>
		<?php
	}
}

$can_render_webhook = $has_webhook_settings && ! $credentials_read_only && \RAN\Secrets\CredentialAuthority::held()
	&& ( null === $modal_fragment || 'webhook' === $modal_fragment );

if ( $can_render_webhook ) {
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
		$pending_webhook_failure = ! $is_webhook_modal_only && null === $modal_fragment && '' !== $webhook_provider_code
			? \RAN\Admin\ProviderProfileAdminController::take_webhook_failure( $webhook_provider_code )
			: null;
	}
	if ( 'webhook' === $modal_fragment ) {
		$requested_webhook_id  = isset( $provider_modal_webhook_id ) && is_string( $provider_modal_webhook_id ) ? trim( $provider_modal_webhook_id ) : '';
		$requested_webhook_add = '' === $requested_webhook_id;
	} else {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form selection; saving still requires the existing capability and nonce checks.
		$requested_webhook_add = '1' === ( $_GET['add_webhook_secret'] ?? null );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form selection; saving still requires the existing capability and nonce checks.
		$raw_edit_webhook_id  = isset( $_GET['edit_webhook_secret'] ) && is_string( $_GET['edit_webhook_secret'] ) ? trim( wp_unslash( $_GET['edit_webhook_secret'] ) ) : '';
		$requested_webhook_id = 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $raw_edit_webhook_id ) ? $raw_edit_webhook_id : '';
	}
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

	$should_print_webhook = 'webhook' === $modal_fragment
		? $webhook_form_open
		: ( ! $modal_inline_only || $webhook_form_open );

	if ( $should_print_webhook ) {
		$webhook_managed_provider = ! empty( $provider['capabilities']['webhook_lifecycle'] );
		$webhook_provider_label   = is_string( $provider['label'] ?? null ) && '' !== $provider['label'] ? $provider['label'] : __( 'the Git provider', 'ran-booster' );
		$webhook_in_use_warning   = $webhook_managed_provider
			? sprintf(
				/* translators: %s: Git provider name. */
				__( 'Replacing this secret requires re-running Set up (or updating %s manually) for repositories using it.', 'ran-booster' ),
				$webhook_provider_label
			)
			: sprintf(
				/* translators: %s: Git provider name. */
				__( 'Replacing this secret requires updating the webhook secret on %s for repositories using it.', 'ran-booster' ),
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
		<div id="ran-booster-webhook-editor" class="ran-booster-credential-editor ran-booster-credential-dialog-host" data-credential-modal="webhook" data-provider-modal="webhook" data-webhook-draft="<?php echo $webhook_form_draft ? 'true' : 'false'; ?>" data-provider-label="<?php echo esc_attr( (string) $provider['label'] ); ?>" hx-history="false"<?php echo '' !== $webhook_form_id ? ' data-webhook-profile-id="' . esc_attr( $webhook_form_id ) . '"' : ''; ?><?php echo $webhook_form_open ? '' : ' hidden'; ?>>
			<div class="ran-booster-dialog__header">
				<?php \RAN\Admin\Component\AdminIcon::print( 'broadcast', 'ran-booster-icon--muted', 16 ); ?>
				<h2 id="ran-booster-webhook-modal-title" class="ran-booster-dialog__title"><?php echo esc_html( '' === $webhook_form_id ? __( 'Add webhook secret', 'ran-booster' ) : __( 'Edit webhook secret', 'ran-booster' ) ); ?></h2>
			</div>
			<form id="ran-booster-webhook-profile-form" method="post" action="<?php echo esc_url( $webhook_action_url ); ?>" class="ran-booster-credential-modal__form" autocomplete="off" novalidate hx-history="false"<?php echo $has_top_webhook_error ? ' aria-describedby="ran-booster-webhook-profile-error"' : ''; ?> data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-webhook-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'save-webhook-profile' ) ); ?>">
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
					<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-webhook-label-error', $webhook_label_error, 'label', '' === $webhook_label_error ); ?>
				</div>
				<div class="ran-booster-credential-modal__field">
					<label for="ran-booster-webhook-scope"><?php esc_html_e( 'Scope', 'ran-booster' ); ?> <select id="ran-booster-webhook-scope" name="ran_booster[scope]" class="ran-booster-webhook-scope" data-error-target="ran-booster-webhook-scope-error"<?php echo '' !== $webhook_scope_error ? ' aria-invalid="true" aria-describedby="ran-booster-webhook-scope-error"' : ''; ?><?php echo 'scope' === $webhook_first_error_field ? ' autofocus' : ''; ?>>
						<?php foreach ( $provider['webhook_scopes'] as $scope ) { ?>
							<option value="<?php echo esc_attr( $scope['code'] ); ?>" <?php selected( $webhook_form_scope, $scope['code'] ); ?><?php disabled( '' !== $webhook_form_id && $webhook_form_scope !== $scope['code'] ); ?> data-requires-target="<?php echo $scope['requires_target'] ? '1' : '0'; ?>" data-target-label="<?php echo esc_attr( $scope['target_label'] ); ?>" data-target-placeholder="<?php echo esc_attr( $scope['target_placeholder'] ); ?>" data-description="<?php echo esc_attr( $scope['description'] ); ?>"><?php echo esc_html( $scope['label'] ); ?></option>
						<?php } ?>
					</select></label>
					<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-webhook-scope-error', $webhook_scope_error, 'scope', '' === $webhook_scope_error ); ?>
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
					<?php \RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-webhook-target-error', $webhook_target_error, 'target', '' === $webhook_target_error ); ?>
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
				$webhook_secret_format        = is_string( $provider['webhook_verification_scheme'] ?? null )
					&& \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS === $provider['webhook_verification_scheme']
					? \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS
					: '';
				$webhook_secret_add_guidance  = __( 'Copy before saving — Booster will not reveal it again.', 'ran-booster' );
				$webhook_secret_edit_guidance = __( 'Leave unchanged to keep the saved secret; copy any new value before saving.', 'ran-booster' );
				$webhook_add_placeholder      = __( 'Long random secret', 'ran-booster' );
				?>
				<div class="ran-booster-credential-modal__field ran-booster-portability__password-primary" data-webhook-secret-tools data-copy-value-tools<?php echo '' !== $webhook_secret_format ? ' data-ran-booster-secret-format="' . esc_attr( $webhook_secret_format ) . '"' : ''; ?>>
					<div class="ran-booster-popover-anchor">
						<label for="ran-booster-webhook-secret"><span class="ran-booster-webhook-secret-label" data-add-label="<?php esc_attr_e( 'Webhook secret (required)', 'ran-booster' ); ?>" data-edit-label="<?php esc_attr_e( 'Webhook secret', 'ran-booster' ); ?>"><?php echo esc_html( '' === $webhook_form_id ? __( 'Webhook secret (required)', 'ran-booster' ) : __( 'Webhook secret', 'ran-booster' ) ); ?></span></label>
						<?php
						\RAN\Admin\Component\Popover::print(
							__( 'About webhook secrets', 'ran-booster' ),
							'<p>' . esc_html__( 'Paste the same value into your Git provider if setting up manually. Saving here stores the secret locally and does not create or verify the remote webhook.', 'ran-booster' ) . '</p>'
						);
						?>
					</div>
					<?php
					$secret_input = array(
						'id'                   => 'ran-booster-webhook-secret',
						'name'                 => 'ran_booster[secret]',
						'input_class'          => 'ran-booster-secret-input',
						'minlength'            => 32,
						'maxlength'            => 512,
						'autocomplete'         => 'one-time-code',
						'autocapitalize'       => 'none',
						'spellcheck'           => 'false',
						'placeholder'          => '' !== $webhook_form_id ? '••••••••••' : $webhook_add_placeholder,
						'error_target'         => 'ran-booster-webhook-secret-error',
						'describedby'          => trim(
							( '' !== $webhook_secret_error ? 'ran-booster-webhook-secret-error ' : '' )
							. 'ran-booster-webhook-secret-guidance'
							. ( null !== $storage_manual_setup_notice && '' === $webhook_form_id ? ' ran-booster-webhook-storage-manual-setup' : '' )
						),
						'required'             => '' === $webhook_form_id,
						'invalid'              => '' !== $webhook_secret_error,
						'autofocus'            => '' !== $webhook_secret_error && 'secret' === $webhook_first_error_field,
						'input_attributes'     => array(
							'data-saved'                => '' === $webhook_form_id ? 'false' : 'true',
							'data-add-placeholder'      => $webhook_add_placeholder,
							'data-webhook-secret-input' => true,
							'data-copy-value'           => 'trim',
						),
						'visibility_attr'      => 'data-webhook-secret-visibility',
						'visibility_icon_attr' => 'data-webhook-secret-visibility-icon',
						'show_label'           => __( 'Show secret', 'ran-booster' ),
						'hide_label'           => __( 'Hide secret', 'ran-booster' ),
						'generate_button'      => array(
							'attr'   => 'data-webhook-secret-generate',
							'label'  => __( 'Generate secret', 'ran-booster' ),
							'class'  => \RAN\Admin\Component\ButtonClasses::secondary() . ' hide-if-no-js',
							'format' => $webhook_secret_format,
						),
						'copy_label'           => __( 'Copy secret', 'ran-booster' ),
					);
					require dirname( __DIR__ ) . '/secret-input.php';
					unset( $secret_input );
					\RAN\Admin\Component\NoticeIcon::print_validity_error( 'ran-booster-webhook-secret-error', $webhook_secret_error, 'secret', '' === $webhook_secret_error );
					?>
					<span id="ran-booster-webhook-secret-guidance" class="description ran-booster-secret-help ran-booster-portability__password-guidance" data-add-guidance="<?php echo esc_attr( $webhook_secret_add_guidance ); ?>" data-edit-guidance="<?php echo esc_attr( $webhook_secret_edit_guidance ); ?>"><?php echo esc_html( '' === $webhook_form_id ? $webhook_secret_add_guidance : $webhook_secret_edit_guidance ); ?></span>
					<span class="ran-booster-portability__password-status" data-copy-value-status data-generated-message="<?php echo esc_attr( '' !== $webhook_secret_format ? __( 'A secure webhook secret was generated.', 'ran-booster' ) : __( 'A secure 64-character webhook secret was generated.', 'ran-booster' ) ); ?>" data-copied-message="<?php esc_attr_e( 'Webhook secret copied to the clipboard.', 'ran-booster' ); ?>" data-generation-failed-message="<?php esc_attr_e( 'Booster could not generate a webhook secret securely in this browser. Enter one manually.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The webhook secret is selected; use your browser’s copy command.', 'ran-booster' ); ?>" data-copy-masked-failed-message="<?php esc_attr_e( 'Clipboard access failed. Choose Show secret, then use your browser’s copy command.', 'ran-booster' ); ?>" role="status" aria-live="polite" aria-atomic="true"></span>
				</div>
				<?php if ( $shows_storage_setup_note ) { ?>
					<p class="description" data-ran-booster-storage-setup-note<?php echo '' === $webhook_form_id ? '' : ' hidden'; ?>><?php esc_html_e( 'Booster will create encrypted storage for credentials and add one line to wp-config.php.', 'ran-booster' ); ?></p>
				<?php } ?>
				<div class="ran-booster-credential-modal__actions" data-dialog-footer>
					<?php if ( $webhook_form_open && 'webhook' !== $modal_fragment ) { ?>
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
}
