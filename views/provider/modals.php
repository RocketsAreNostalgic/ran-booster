<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Modal inputs inherited from the Dashboard provider page projection.
 *
 * @var array<string, mixed> $credential_form
 * @var string $credentials_url
 * @var bool $has_credential_settings
 * @var bool $has_webhook_settings
 * @var bool|null $file_mods_disabled
 * @var bool|null $storage_setup_on_save
 * @var list<array{id: string, label: string}>|null $delete_replacement_credentials
 * @var array<string, mixed> $provider
 * @var list<array<string, mixed>> $webhook_profiles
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

$render_validity_indicator = static function ( string $id, string $field_key, string $message = '' ): void {
	$has_error = '' !== $message;
	?>
	<p id="<?php echo esc_attr( $id ); ?>" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="<?php echo esc_attr( $field_key ); ?>"<?php echo $has_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $message ); ?></span></p>
	<?php
};

$credentials_read_only      = isset( $file_mods_disabled ) && true === $file_mods_disabled;
$shows_storage_setup_note   = isset( $storage_setup_on_save ) && true === $storage_setup_on_save;
$delete_replacement_options = isset( $delete_replacement_credentials ) && is_array( $delete_replacement_credentials )
	? $delete_replacement_credentials
	: array();

if ( $has_credential_settings && ! $credentials_read_only ) {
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
	$access_expires_describedby    = '' !== $access_expires_error
		? 'ran-booster-access-expires-on-error ran-booster-expiry-removal-help'
		: 'ran-booster-expiry-removal-help';
	$access_secret_describedby     = '' !== $access_secret_error
		? 'ran-booster-access-secret-error ran-booster-access-secret-help'
		: 'ran-booster-access-secret-help';
	$delete_credential_description =
		/* translators: 1: credential label. */
		__(
			'You are about to delete %1$s from this site. This removes its saved secret and cannot be undone.',
			'ran-booster'
		);
	?>
	<div id="ran-booster-credential-editor" class="ran-booster-credential-editor" data-credential-draft="<?php echo ! empty( $credential_form['draft'] ) ? 'true' : 'false'; ?>" data-credential-modal="access" hx-history="false" data-provider-label="<?php echo esc_attr( $provider['label'] ); ?>" <?php echo $credential_form['open'] ? '' : 'hidden'; ?>>
		<div>
			<div class="ran-booster-dialog__header">
				<h2 id="ran-booster-access-modal-title" class="ran-booster-dialog__title"><?php echo esc_html( '' === $credential_form['id'] ? __( 'Add repository credential', 'ran-booster' ) : __( 'Edit repository credential', 'ran-booster' ) ); ?></h2>
			</div>
			<form id="ran-booster-access-profile-form" method="post" action="#ran-booster-credential-editor" class="ran-booster-credential-modal__form" autocomplete="off" novalidate hx-history="false"<?php echo $has_top_credential_error ? ' aria-describedby="ran-booster-access-profile-error"' : ''; ?> data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-access-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'save-access-profile' ) ); ?>">
				<div id="ran-booster-access-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1"<?php echo $has_top_credential_error ? '' : ' hidden'; ?> data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary><?php echo esc_html( $has_top_credential_error ? $credential_form_error : '' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
				<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-save-secrets' ); ?>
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
						<input type="hidden" name="ran_booster[return_relink]" value="<?php echo esc_attr( $access_return_relink ); ?>">
					<?php } elseif ( '' !== $access_return_connect ) { ?>
						<input type="hidden" name="ran_booster[return_connect]" value="<?php echo esc_attr( $access_return_connect ); ?>">
					<?php } ?>
				<?php } ?>
				<?php if ( '' !== $provider_trust_notice ) { ?>
					<p class="description" data-ran-booster-provider-trust-notice><?php echo esc_html( $provider_trust_notice ); ?></p>
				<?php } ?>
				<div class="ran-booster-credential-modal__field">
					<label><?php esc_html_e( 'Label (required)', 'ran-booster' ); ?> <input id="ran-booster-access-label" type="text" name="ran_booster[label]" value="<?php echo esc_attr( $credential_form['label'] ); ?>" class="regular-text" required placeholder="<?php esc_attr_e( 'e.g. Deployment access', 'ran-booster' ); ?>" data-error-target="ran-booster-access-label-error"<?php echo '' !== $access_label_error ? ' aria-invalid="true" aria-describedby="ran-booster-access-label-error"' : ''; ?><?php echo 'label' === $credential_first_error_field ? ' autofocus' : ''; ?>></label>
					<?php $render_validity_indicator( 'ran-booster-access-label-error', 'label', $access_label_error ); ?>
				</div>
				<p class="description" data-credential-native-help><?php esc_html_e( 'Complete the fields for your chosen credential type. Other credential fields are ignored.', 'ran-booster' ); ?></p>
				<div class="ran-booster-credential-modal__field-row">
					<div class="ran-booster-credential-modal__field">
						<label><?php esc_html_e( 'Credential type', 'ran-booster' ); ?> <select id="ran-booster-access-kind" name="ran_booster[kind]" class="ran-booster-credential-kind" data-error-target="ran-booster-access-kind-error"<?php echo '' !== $access_kind_error ? ' aria-invalid="true" aria-describedby="ran-booster-access-kind-error"' : ''; ?><?php echo 'kind' === $credential_first_error_field ? ' autofocus' : ''; ?>>
							<?php foreach ( $provider['credential_kinds'] as $kind ) { ?>
								<option value="<?php echo esc_attr( $kind['code'] ); ?>" <?php selected( $credential_form['kind'], $kind['code'] ); ?> data-secret-label="<?php echo esc_attr( $kind['secret_label'] ); ?>" data-secret-placeholder="<?php echo esc_attr( $kind['secret_placeholder'] ); ?>"><?php echo esc_html( $kind['short_label'] ?? $kind['label'] ); ?></option>
							<?php } ?>
						</select></label>
						<?php $render_validity_indicator( 'ran-booster-access-kind-error', 'kind', $access_kind_error ); ?>
					</div>
					<div class="ran-booster-credential-modal__field">
						<label><?php esc_html_e( 'Expiry / removal date', 'ran-booster' ); ?> <input id="ran-booster-access-expires-on" type="date" name="ran_booster[expires_on]" value="<?php echo esc_attr( $credential_form['expires_on'] ); ?>" data-provider-max="<?php echo esc_attr( $credential_form['provider_max'] ); ?>" class="regular-text ran-booster-expiry-date" data-error-target="ran-booster-access-expires-on-error" aria-describedby="<?php echo esc_attr( $access_expires_describedby ); ?>"<?php echo '' !== $access_expires_error ? ' aria-invalid="true"' : ''; ?><?php echo 'expires_on' === $credential_first_error_field ? ' autofocus' : ''; ?>></label>
						<?php $render_validity_indicator( 'ran-booster-access-expires-on-error', 'expires_on', $access_expires_error ); ?>
					</div>
				</div>
				<?php
				$field_kinds = array();
				$field_data  = array();
				foreach ( $provider['credential_kinds'] as $kind ) {
					foreach ( $kind['fields'] as $field ) {
						$field_kinds[ $field['key'] ][] = $kind['code'];
						$field_data[ $field['key'] ]    = $field;
					}
				}
				foreach ( $field_data as $field ) {
					$kinds            = implode( ',', $field_kinds[ $field['key'] ] );
					$config_error_key = 'configuration.' . $field['key'];
					$config_error     = is_string( $credential_field_errors[ $config_error_key ] ?? null ) ? $credential_field_errors[ $config_error_key ] : '';
					$config_id        = 'ran-booster-access-config-' . strtolower( (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', $field['key'] ) );
					$config_error_id  = $config_id . '-error';
					$config_help_id   = '' !== $field['description'] ? $config_id . '-help' : '';
					$config_described = trim( ( '' !== $config_error ? $config_error_id . ' ' : '' ) . $config_help_id );
					$config_label     = $field['required']
						? sprintf(
							/* translators: %s: required field label. */
							__( '%s (required)', 'ran-booster' ),
							$field['label']
						)
						: $field['label'];
					?>
					<div class="ran-booster-credential-modal__field ran-booster-credential-config-field" data-kinds="<?php echo esc_attr( $kinds ); ?>" data-required="<?php echo $field['required'] ? '1' : '0'; ?>">
						<label><?php echo esc_html( $config_label ); ?> <input id="<?php echo esc_attr( $config_id ); ?>" type="<?php echo esc_attr( $field['type'] ); ?>" name="ran_booster[configuration][<?php echo esc_attr( $field['key'] ); ?>]" class="regular-text" autocapitalize="none" spellcheck="false" placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>" value="<?php echo esc_attr( $credential_form['configuration'][ $field['key'] ] ?? '' ); ?>" data-error-target="<?php echo esc_attr( $config_error_id ); ?>"<?php echo '' !== $config_described ? ' aria-describedby="' . esc_attr( $config_described ) . '"' : ''; ?><?php echo '' !== $config_error ? ' aria-invalid="true"' : ''; ?><?php echo $config_error_key === $credential_first_error_field ? ' autofocus' : ''; ?>></label>
						<?php $render_validity_indicator( $config_error_id, $config_error_key, $config_error ); ?>
						<?php if ( '' !== $field['description'] ) { ?>
							<span id="<?php echo esc_attr( $config_help_id ); ?>" class="description"><?php echo esc_html( $field['description'] ); ?></span>
						<?php } ?>
					</div>
				<?php } ?>
				<p>
					<label><input type="checkbox" name="ran_booster[self_destruct]" value="1" <?php checked( $credential_form['self_destruct'] ); ?> class="ran-booster-credential-self-destruct" aria-describedby="ran-booster-expiry-removal-help"> <?php esc_html_e( 'Automatically remove this saved credential after this date', 'ran-booster' ); ?></label>
				</p>
				<p id="ran-booster-expiry-removal-help" class="description"><?php esc_html_e( 'Enter the Git provider expiry date, or choose an earlier one. If automatic removal is enabled, Booster removes the saved credential after this date. A known Git provider expiry is the latest date allowed.', 'ran-booster' ); ?></p>
				<div class="ran-booster-credential-modal__field" data-access-secret-tools>
					<label for="ran-booster-access-secret"><span class="ran-booster-secret-label"><?php esc_html_e( 'Credential secret', 'ran-booster' ); ?></span></label>
					<span class="wp-pwd ran-booster-secret-field">
						<input id="ran-booster-access-secret" type="password" name="ran_booster[secret]" class="ran-booster-secret-input" data-saved="<?php echo '' === $credential_form['id'] ? 'false' : 'true'; ?>" <?php echo '' === $credential_form['id'] || $access_require_secret ? 'required' : ''; ?> autocomplete="off" autocapitalize="none" spellcheck="false" data-error-target="ran-booster-access-secret-error" aria-describedby="<?php echo esc_attr( $access_secret_describedby ); ?>"<?php echo '' !== $access_secret_error ? ' aria-invalid="true"' : ''; ?><?php echo 'secret' === $credential_first_error_field ? ' autofocus' : ''; ?>>
						<button type="button" class="wp-hide-pw ran-booster-portability__password-visibility" data-access-secret-visibility data-show-label="<?php esc_attr_e( 'Show credential secret', 'ran-booster' ); ?>" data-hide-label="<?php esc_attr_e( 'Hide credential secret', 'ran-booster' ); ?>" aria-controls="ran-booster-access-secret" aria-label="<?php esc_attr_e( 'Show credential secret', 'ran-booster' ); ?>" aria-pressed="false" title="<?php esc_attr_e( 'Show credential secret', 'ran-booster' ); ?>" hidden disabled><span class="dashicons dashicons-visibility" data-access-secret-visibility-icon aria-hidden="true"></span></button>
					</span>
					<?php $render_validity_indicator( 'ran-booster-access-secret-error', 'secret', $access_secret_error ); ?>
					<span id="ran-booster-access-secret-help" class="description ran-booster-secret-help" data-access-secret-help data-add-message="<?php esc_attr_e( 'Required when adding.', 'ran-booster' ); ?>" data-edit-message="<?php esc_attr_e( 'A credential secret is already saved. Leave this field unchanged to keep it, or enter a replacement.', 'ran-booster' ); ?>" data-replace-message="<?php esc_attr_e( 'Enter a new credential secret to replace the saved one.', 'ran-booster' ); ?>"><?php echo esc_html( $access_secret_help_text ); ?></span>
				</div>
				<?php if ( $shows_storage_setup_note ) { ?>
					<p class="description" data-ran-booster-storage-setup-note<?php echo '' === $credential_form['id'] ? '' : ' hidden'; ?>><?php esc_html_e( 'Booster will create encrypted storage for credentials and add one line to wp-config.php.', 'ran-booster' ); ?></p>
				<?php } ?>
				<div class="ran-booster-credential-modal__actions" data-dialog-footer>
					<a href="<?php echo esc_url( $access_cancel_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline', false, true ) ); ?>" data-credential-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a>
					<button type="submit" form="ran-booster-access-profile-form" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"><?php esc_html_e( 'Save credential', 'ran-booster' ); ?></button>
				</div>
			</form>
		</div>
	</div>

	<div id="ran-booster-delete-access-modal" class="ran-booster-credential-dialog-host" data-credential-delete-modal hidden>
		<h2 id="ran-booster-delete-access-modal-title" class="ran-booster-dialog__title"><?php esc_html_e( 'Delete repository credential?', 'ran-booster' ); ?></h2>
		<form id="ran-booster-delete-access-profile-form" method="post" action="" class="ran-booster-credential-modal__form" novalidate aria-describedby="ran-booster-delete-access-modal-description" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-delete-access-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'delete-access-profile' ) ); ?>">
			<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-save-secrets' ); ?>
			<input type="hidden" name="ran_booster[action]" value="delete-access-profile">
			<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
			<input type="hidden" name="ran_booster[id]" value="">
			<input type="hidden" name="ran_booster[confirmed]" value="1">
			<p id="ran-booster-delete-access-modal-description"><?php printf( esc_html( $delete_credential_description ), '<strong data-delete-credential-label></strong>' ); ?></p>
			<p data-delete-credential-unused><?php esc_html_e( 'Booster has verified that no managed package currently uses this credential.', 'ran-booster' ); ?></p>
			<p data-delete-credential-in-use hidden></p>
			<div class="ran-booster-delete-credential-packages" data-delete-credential-packages aria-labelledby="ran-booster-delete-credential-packages-title" hidden>
				<p id="ran-booster-delete-credential-packages-title" class="ran-booster-delete-credential-packages__title"><strong><?php esc_html_e( 'Connected packages', 'ran-booster' ); ?></strong></p>
				<div data-delete-credential-package-list></div>
			</div>
			<div class="ran-booster-credential-modal__field" data-delete-credential-replacement-field hidden>
				<label for="ran-booster-delete-access-replacement"><?php esc_html_e( 'Replacement credential (required)', 'ran-booster' ); ?>
					<select id="ran-booster-delete-access-replacement" name="ran_booster[replacement_id]" data-delete-credential-replacement data-error-target="ran-booster-delete-access-replacement-error" aria-describedby="ran-booster-delete-access-replacement-help" disabled>
						<option value=""><?php esc_html_e( 'Choose a replacement', 'ran-booster' ); ?></option>
						<option value="<?php echo esc_attr( \RAN\Admin\ProviderProfileAdminController::DEFAULT_PUBLIC_REPLACEMENT ); ?>"><?php esc_html_e( 'Default / public repository', 'ran-booster' ); ?></option>
						<?php foreach ( $delete_replacement_options as $replacement_option ) { ?>
							<option value="<?php echo esc_attr( $replacement_option['id'] ); ?>"><?php echo esc_html( $replacement_option['label'] ); ?></option>
						<?php } ?>
					</select>
				</label>
				<?php $render_validity_indicator( 'ran-booster-delete-access-replacement-error', 'replacement_id' ); ?>
				<span id="ran-booster-delete-access-replacement-help" class="description"><?php esc_html_e( 'All connected packages will switch to this selection before the deleted credential is removed.', 'ran-booster' ); ?></span>
			</div>
			<p data-delete-credential-public-default hidden><?php echo esc_html( sprintf( /* translators: 1: provider label. */ __( 'This credential is the default for public repository lookup. Deleting it returns %1$s public lookup to Anonymous and the Git provider’s public API limits.', 'ran-booster' ), $provider['label'] ) ); ?></p>
			<div id="ran-booster-delete-access-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
			<div class="ran-booster-credential-modal__actions" data-dialog-footer>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" data-delete-credential-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				<button type="submit" form="ran-booster-delete-access-profile-form" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" data-delete-credential-confirm><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>
			</div>
		</form>
	</div>
	<?php
}

if ( $has_webhook_settings && ! $credentials_read_only ) {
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
	?>
	<div id="ran-booster-webhook-editor" class="ran-booster-credential-dialog-host" data-credential-modal="webhook" data-provider-label="<?php echo esc_attr( $provider['label'] ); ?>" hidden>
		<h2 id="ran-booster-webhook-modal-title" class="ran-booster-dialog__title"><?php esc_html_e( 'Add webhook secret', 'ran-booster' ); ?></h2>
		<form id="ran-booster-webhook-profile-form" method="post" action="" class="ran-booster-credential-modal__form" autocomplete="off" novalidate data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-webhook-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'save-webhook-profile' ) ); ?>">
			<div id="ran-booster-webhook-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
			<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-save-secrets' ); ?>
			<input type="hidden" name="ran_booster[action]" value="save-webhook-profile">
			<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
			<input type="hidden" name="ran_booster[id]" value="">
			<div class="ran-booster-credential-modal__field">
				<label><?php esc_html_e( 'Label (required)', 'ran-booster' ); ?> <input id="ran-booster-webhook-label" type="text" name="ran_booster[label]" class="regular-text" required placeholder="<?php esc_attr_e( 'e.g. Organisation webhooks', 'ran-booster' ); ?>" data-error-target="ran-booster-webhook-label-error"></label>
				<?php $render_validity_indicator( 'ran-booster-webhook-label-error', 'label' ); ?>
			</div>
			<div class="ran-booster-credential-modal__field">
				<label><?php esc_html_e( 'Scope', 'ran-booster' ); ?> <select id="ran-booster-webhook-scope" name="ran_booster[scope]" class="ran-booster-webhook-scope" data-error-target="ran-booster-webhook-scope-error">
					<?php foreach ( $provider['webhook_scopes'] as $scope ) { ?>
						<option value="<?php echo esc_attr( $scope['code'] ); ?>" data-requires-target="<?php echo $scope['requires_target'] ? '1' : '0'; ?>" data-target-label="<?php echo esc_attr( $scope['target_label'] ); ?>" data-target-placeholder="<?php echo esc_attr( $scope['target_placeholder'] ); ?>" data-description="<?php echo esc_attr( $scope['description'] ); ?>"><?php echo esc_html( $scope['label'] ); ?></option>
					<?php } ?>
				</select></label>
				<?php $render_validity_indicator( 'ran-booster-webhook-scope-error', 'scope' ); ?>
			</div>
			<div class="ran-booster-credential-modal__field ran-booster-webhook-target-field" hidden>
				<label><span class="ran-booster-webhook-target-label"><?php esc_html_e( 'Target (required)', 'ran-booster' ); ?></span>
					<select id="ran-booster-webhook-target" name="ran_booster[target]" class="regular-text" data-webhook-target data-error-target="ran-booster-webhook-target-error" aria-describedby="ran-booster-webhook-target-help">
						<optgroup label="<?php esc_attr_e( 'Managed owners', 'ran-booster' ); ?>" data-webhook-target-options="owner">
							<option value="" disabled><?php echo esc_html( empty( $managed_repositories['owners'] ) ? __( 'No managed owners available', 'ran-booster' ) : __( 'Choose a managed owner', 'ran-booster' ) ); ?></option>
							<?php
							foreach ( $managed_repositories['owners'] ?? array() as $owner ) {
								$configured_id = $configured_webhook_targets[ 'owner:' . strtolower( trim( $owner, " \t\n\r\0\x0B/" ) ) ] ?? '';
								?>
								<option value="<?php echo esc_attr( $owner ); ?>"<?php echo '' !== $configured_id ? ' data-webhook-profile-id="' . esc_attr( $configured_id ) . '" disabled' : ''; ?>><?php echo esc_html( '' !== $configured_id ? sprintf( /* translators: 1: configured webhook target. */ __( '%1$s — already configured', 'ran-booster' ), $owner ) : $owner ); ?></option>
							<?php } ?>
						</optgroup>
						<optgroup label="<?php esc_attr_e( 'Managed repositories', 'ran-booster' ); ?>" data-webhook-target-options="repository">
							<option value="" disabled><?php echo esc_html( empty( $managed_repositories['repositories'] ) ? __( 'No managed repositories available', 'ran-booster' ) : __( 'Choose a managed repository', 'ran-booster' ) ); ?></option>
							<?php
							foreach ( $managed_repositories['repositories'] ?? array() as $repository ) {
								$repository_target = is_string( $repository['target'] ?? null ) ? $repository['target'] : '';
								$configured_id     = $configured_webhook_targets[ 'repository:' . strtolower( trim( $repository_target, " \t\n\r\0\x0B/" ) ) ] ?? '';
								?>
								<option value="<?php echo esc_attr( $repository_target ); ?>"<?php echo '' !== $configured_id ? ' data-webhook-profile-id="' . esc_attr( $configured_id ) . '" disabled' : ''; ?>><?php echo esc_html( '' !== $configured_id ? sprintf( /* translators: 1: configured webhook target. */ __( '%1$s — already configured', 'ran-booster' ), $repository_target ) : $repository_target ); ?></option>
							<?php } ?>
						</optgroup>
					</select>
				</label>
				<?php $render_validity_indicator( 'ran-booster-webhook-target-error', 'target' ); ?>
				<span id="ran-booster-webhook-target-help" class="description ran-booster-webhook-target-help"></span>
			</div>
			<div class="ran-booster-credential-modal__field ran-booster-portability__password-primary" data-webhook-secret-tools data-copy-value-tools>
				<label for="ran-booster-webhook-secret"><?php esc_html_e( 'Webhook secret', 'ran-booster' ); ?></label>
				<?php
				$secret_field_id              = 'ran-booster-webhook-secret';
				$secret_field_name            = 'ran_booster[secret]';
				$secret_field_error_target    = 'ran-booster-webhook-secret-error';
				$secret_field_describedby     = 'ran-booster-webhook-secret-guidance';
				$secret_field_placeholder     = __( 'Long random secret', 'ran-booster' );
				$secret_field_add_placeholder = $secret_field_placeholder;
				$secret_field_show_generate   = true;
				$secret_field_disabled        = false;
				require __DIR__ . '/secret-field.php';
				?>
				<?php $render_validity_indicator( 'ran-booster-webhook-secret-error', 'secret' ); ?>
				<span id="ran-booster-webhook-secret-guidance" class="description ran-booster-secret-help ran-booster-portability__password-guidance"><strong><?php esc_html_e( 'Copy the secret before saving.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Paste the same value into the Git provider webhook. Booster will not reveal a saved secret again, and saving it here does not create or verify the remote webhook. On edit, leave the field unchanged to retain the saved secret.', 'ran-booster' ); ?></span>
				<span class="ran-booster-portability__password-status" data-copy-value-status data-generated-message="<?php esc_attr_e( 'A secure 64-character webhook secret was generated.', 'ran-booster' ); ?>" data-copied-message="<?php esc_attr_e( 'Webhook secret copied to the clipboard.', 'ran-booster' ); ?>" data-generation-failed-message="<?php esc_attr_e( 'Booster could not generate a webhook secret securely in this browser. Enter one manually.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The webhook secret is selected; use your browser’s copy command.', 'ran-booster' ); ?>" data-copy-masked-failed-message="<?php esc_attr_e( 'Clipboard access failed. Choose Show secret, then use your browser’s copy command.', 'ran-booster' ); ?>" role="status" aria-live="polite" aria-atomic="true"></span>
			</div>
			<?php if ( $shows_storage_setup_note ) { ?>
				<p class="description" data-ran-booster-storage-setup-note><?php esc_html_e( 'Booster will create encrypted storage for credentials and add one line to wp-config.php.', 'ran-booster' ); ?></p>
			<?php } ?>
			<div class="ran-booster-credential-modal__actions" data-dialog-footer>
				<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" data-webhook-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				<button type="submit" form="ran-booster-webhook-profile-form" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"><?php esc_html_e( 'Save webhook secret', 'ran-booster' ); ?></button>
			</div>
		</form>
	</div>
	<?php
}
