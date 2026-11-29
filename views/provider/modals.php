<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

/**
 * Modal inputs inherited from the Dashboard provider page projection.
 *
 * @var array<string, mixed> $credential_form
 * @var string $credentials_url
 * @var bool $has_credential_settings
 * @var bool $has_webhook_settings
 * @var bool|null $file_mods_disabled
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

$credentials_read_only = isset( $file_mods_disabled ) && true === $file_mods_disabled;

if ( $has_credential_settings && ! $credentials_read_only ) {
	$credential_authorisation_description = sprintf(
		/* translators: 1: provider label, 2: provider code. */
		__( 'Saving this credential authorizes the active %1$s provider to read every credential saved under Git provider code %2$s. Booster does not authenticate a third-party publisher.', 'ran-booster' ),
		$provider['label'],
		$provider['code']
	);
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
			<form method="post" action="#ran-booster-credential-editor" class="ran-booster-credential-modal__form" autocomplete="off" novalidate hx-history="false"<?php echo isset( $credential_form_error ) ? ' aria-describedby="ran-booster-access-profile-error"' : ''; ?> data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-access-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'save-access-profile' ) ); ?>">
				<div id="ran-booster-access-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1"<?php echo isset( $credential_form_error ) ? '' : ' hidden'; ?> data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary><?php echo esc_html( $credential_form_error ?? '' ); ?></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
				<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-save-secrets' ); ?>
					<input type="hidden" name="ran_booster[action]" value="save-access-profile">
					<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
					<input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $credential_form['id'] ); ?>">
					<p class="description"><?php echo esc_html( $credential_authorisation_description ); ?></p>
					<p><label><?php esc_html_e( 'Label', 'ran-booster' ); ?> <input type="text" name="ran_booster[label]" value="<?php echo esc_attr( $credential_form['label'] ); ?>" class="regular-text" required placeholder="<?php esc_attr_e( 'e.g. Deployment access', 'ran-booster' ); ?>"></label></p>
				<p class="description" data-credential-native-help><?php esc_html_e( 'Complete the fields for your chosen credential type. Other credential fields are ignored.', 'ran-booster' ); ?></p>
				<div class="ran-booster-credential-modal__field-row">
					<p><label><?php esc_html_e( 'Credential type', 'ran-booster' ); ?> <select name="ran_booster[kind]" class="ran-booster-credential-kind">
						<?php foreach ( $provider['credential_kinds'] as $kind ) { ?>
							<option value="<?php echo esc_attr( $kind['code'] ); ?>" <?php selected( $credential_form['kind'], $kind['code'] ); ?> data-secret-label="<?php echo esc_attr( $kind['secret_label'] ); ?>" data-secret-placeholder="<?php echo esc_attr( $kind['secret_placeholder'] ); ?>"><?php echo esc_html( $kind['short_label'] ?? $kind['label'] ); ?></option>
						<?php } ?>
					</select></label></p>
					<p>
						<label><?php esc_html_e( 'Expiry / removal date', 'ran-booster' ); ?> <input type="date" name="ran_booster[expires_on]" value="<?php echo esc_attr( $credential_form['expires_on'] ); ?>" data-provider-max="<?php echo esc_attr( $credential_form['provider_max'] ); ?>" class="regular-text ran-booster-expiry-date" aria-describedby="ran-booster-expiry-removal-help"></label>
					</p>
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
					$kinds = implode( ',', $field_kinds[ $field['key'] ] );
					?>
					<p class="ran-booster-credential-config-field" data-kinds="<?php echo esc_attr( $kinds ); ?>" data-required="<?php echo $field['required'] ? '1' : '0'; ?>">
						<label><?php echo esc_html( $field['label'] ); ?> <input type="<?php echo esc_attr( $field['type'] ); ?>" name="ran_booster[configuration][<?php echo esc_attr( $field['key'] ); ?>]" class="regular-text" autocapitalize="none" spellcheck="false" placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>" value="<?php echo esc_attr( $credential_form['configuration'][ $field['key'] ] ?? '' ); ?>"></label>
						<?php if ( '' !== $field['description'] ) { ?>
							<span class="description"><?php echo esc_html( $field['description'] ); ?></span>
						<?php } ?>
					</p>
				<?php } ?>
				<p>
					<label><input type="checkbox" name="ran_booster[self_destruct]" value="1" <?php checked( $credential_form['self_destruct'] ); ?> class="ran-booster-credential-self-destruct" aria-describedby="ran-booster-expiry-removal-help"> <?php esc_html_e( 'Automatically remove this saved credential after this date', 'ran-booster' ); ?></label>
				</p>
				<p id="ran-booster-expiry-removal-help" class="description"><?php esc_html_e( 'Enter the Git provider expiry date, or choose an earlier one. If automatic removal is enabled, Booster removes the saved credential after this date. A known Git provider expiry is the latest date allowed.', 'ran-booster' ); ?></p>
				<p data-access-secret-tools>
					<label for="ran-booster-access-secret"><span class="ran-booster-secret-label"><?php esc_html_e( 'Credential secret', 'ran-booster' ); ?></span></label>
					<span class="ran-booster-portability__password-input">
						<input id="ran-booster-access-secret" type="password" name="ran_booster[secret]" class="regular-text ran-booster-secret-input" data-saved="<?php echo '' === $credential_form['id'] ? 'false' : 'true'; ?>" <?php echo '' === $credential_form['id'] ? 'required' : ''; ?> autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="ran-booster-access-secret-help">
						<button type="button" class="ran-booster-portability__password-visibility" data-access-secret-visibility data-show-label="<?php esc_attr_e( 'Show credential secret', 'ran-booster' ); ?>" data-hide-label="<?php esc_attr_e( 'Hide credential secret', 'ran-booster' ); ?>" aria-controls="ran-booster-access-secret" aria-label="<?php esc_attr_e( 'Show credential secret', 'ran-booster' ); ?>" aria-pressed="false" title="<?php esc_attr_e( 'Show credential secret', 'ran-booster' ); ?>" hidden disabled><span class="dashicons dashicons-visibility" data-access-secret-visibility-icon aria-hidden="true"></span></button>
					</span>
					<span id="ran-booster-access-secret-help" class="screen-reader-text ran-booster-secret-help" data-access-secret-help data-add-message="<?php esc_attr_e( 'Required when adding.', 'ran-booster' ); ?>" data-edit-message="<?php esc_attr_e( 'A credential secret is already saved. Leave this field unchanged to keep it, or enter a replacement.', 'ran-booster' ); ?>"><?php echo esc_html( '' === $credential_form['id'] ? __( 'Required when adding.', 'ran-booster' ) : __( 'A credential secret is already saved. Leave this field unchanged to keep it, or enter a replacement.', 'ran-booster' ) ); ?></span>
				</p>
				<div class="ran-booster-credential-modal__actions"><button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"><?php esc_html_e( 'Save credential', 'ran-booster' ); ?></button><a href="<?php echo esc_url( $credentials_url ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-credential-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></a></div>
			</form>
		</div>
	</div>

	<div class="ran-booster-credential-modal ran-booster-dialog" data-credential-delete-modal hidden>
		<div id="ran-booster-delete-access-modal" class="ran-booster-credential-modal__dialog ran-booster-dialog__surface" role="dialog" aria-modal="true" aria-labelledby="ran-booster-delete-access-modal-title" aria-describedby="ran-booster-delete-access-modal-description">
			<div class="ran-booster-dialog__header">
				<h2 id="ran-booster-delete-access-modal-title" class="ran-booster-dialog__title"><?php esc_html_e( 'Delete repository credential?', 'ran-booster' ); ?></h2>
				<button type="button" class="ran-booster-dialog__close ran-booster-close-credential-modal" aria-label="<?php esc_attr_e( 'Close', 'ran-booster' ); ?>"><span aria-hidden="true">&times;</span></button>
			</div>
			<form method="post" action="" class="ran-booster-credential-modal__form" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-delete-access-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'delete-access-profile' ) ); ?>">
				<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-save-secrets' ); ?>
				<input type="hidden" name="ran_booster[action]" value="delete-access-profile">
				<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
				<input type="hidden" name="ran_booster[id]" value="">
				<p id="ran-booster-delete-access-modal-description"><?php printf( esc_html( $delete_credential_description ), '<strong data-delete-credential-label></strong>' ); ?></p>
				<p data-delete-credential-unused><?php esc_html_e( 'Booster has verified that no managed package currently uses this credential.', 'ran-booster' ); ?></p>
				<p data-delete-credential-in-use hidden></p>
				<div class="ran-booster-delete-credential-packages" data-delete-credential-packages aria-labelledby="ran-booster-delete-credential-packages-title" hidden>
					<p id="ran-booster-delete-credential-packages-title" class="ran-booster-delete-credential-packages__title"><strong><?php esc_html_e( 'Connected packages', 'ran-booster' ); ?></strong></p>
					<div data-delete-credential-package-list></div>
				</div>
				<p data-delete-credential-public-default hidden><?php echo esc_html( sprintf( /* translators: 1: provider label. */ __( 'This credential is the default for public repository lookup. Deleting it returns %1$s public lookup to Anonymous and the Git provider’s public API limits.', 'ran-booster' ), $provider['label'] ) ); ?></p>
				<div id="ran-booster-delete-access-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
				<div class="ran-booster-credential-modal__actions">
					<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ) ); ?>" data-delete-credential-confirm><?php esc_html_e( 'Yes, delete credential', 'ran-booster' ); ?></button>
					<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' ran-booster-close-credential-modal' ); ?>" data-delete-credential-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
				</div>
			</form>
		</div>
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
	<div class="ran-booster-credential-modal ran-booster-dialog" data-credential-modal="webhook" data-provider-label="<?php echo esc_attr( $provider['label'] ); ?>" hidden>
		<div class="ran-booster-credential-modal__dialog ran-booster-dialog__surface" role="dialog" aria-modal="true" aria-labelledby="ran-booster-webhook-modal-title">
			<div class="ran-booster-dialog__header">
				<h2 id="ran-booster-webhook-modal-title" class="ran-booster-dialog__title"><?php esc_html_e( 'Add Push-to-Deploy secret', 'ran-booster' ); ?></h2>
				<button type="button" class="ran-booster-dialog__close ran-booster-close-credential-modal" aria-label="<?php esc_attr_e( 'Close', 'ran-booster' ); ?>"><span aria-hidden="true">&times;</span></button>
			</div>
			<form method="post" action="" class="ran-booster-credential-modal__form" autocomplete="off" data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-webhook-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-vals="<?php echo esc_attr( $provider_profile_interaction_values( 'save-webhook-profile' ) ); ?>">
				<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-save-secrets' ); ?>
				<input type="hidden" name="ran_booster[action]" value="save-webhook-profile">
				<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $provider['code'] ); ?>">
				<input type="hidden" name="ran_booster[id]" value="">
				<p><label><?php esc_html_e( 'Label', 'ran-booster' ); ?> <input type="text" name="ran_booster[label]" class="regular-text" required placeholder="<?php esc_attr_e( 'e.g. Organisation webhooks', 'ran-booster' ); ?>"></label></p>
				<p><label><?php esc_html_e( 'Scope', 'ran-booster' ); ?> <select name="ran_booster[scope]" class="ran-booster-webhook-scope">
					<?php foreach ( $provider['webhook_scopes'] as $scope ) { ?>
						<option value="<?php echo esc_attr( $scope['code'] ); ?>" data-requires-target="<?php echo $scope['requires_target'] ? '1' : '0'; ?>" data-target-label="<?php echo esc_attr( $scope['target_label'] ); ?>" data-target-placeholder="<?php echo esc_attr( $scope['target_placeholder'] ); ?>" data-description="<?php echo esc_attr( $scope['description'] ); ?>"><?php echo esc_html( $scope['label'] ); ?></option>
					<?php } ?>
				</select></label></p>
				<p class="ran-booster-webhook-target-field" hidden>
					<label><span class="ran-booster-webhook-target-label"><?php esc_html_e( 'Target', 'ran-booster' ); ?></span>
						<select name="ran_booster[target]" class="regular-text" data-webhook-target>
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
					<span class="description ran-booster-webhook-target-help"></span>
				</p>
				<p class="ran-booster-portability__password-primary" data-webhook-secret-tools>
					<label for="ran-booster-webhook-secret"><?php esc_html_e( 'Webhook secret', 'ran-booster' ); ?></label>
					<span class="ran-booster-portability__password-control">
						<span class="ran-booster-portability__password-input">
							<input id="ran-booster-webhook-secret" type="password" name="ran_booster[secret]" class="ran-booster-secret-input" minlength="32" maxlength="512" autocomplete="one-time-code" autocapitalize="none" spellcheck="false" placeholder="<?php esc_attr_e( 'Long random secret', 'ran-booster' ); ?>" data-add-placeholder="<?php esc_attr_e( 'Long random secret', 'ran-booster' ); ?>" aria-describedby="ran-booster-webhook-secret-guidance" data-webhook-secret-input>
							<button type="button" class="ran-booster-portability__password-visibility" data-webhook-secret-visibility data-show-label="<?php esc_attr_e( 'Show secret', 'ran-booster' ); ?>" data-hide-label="<?php esc_attr_e( 'Hide secret', 'ran-booster' ); ?>" aria-controls="ran-booster-webhook-secret" aria-label="<?php esc_attr_e( 'Show secret', 'ran-booster' ); ?>" aria-pressed="false" title="<?php esc_attr_e( 'Show secret', 'ran-booster' ); ?>" hidden disabled><span class="dashicons dashicons-visibility" data-webhook-secret-visibility-icon aria-hidden="true"></span></button>
						</span>
						<span class="ran-booster-portability__password-actions">
							<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" data-webhook-secret-generate><?php esc_html_e( 'Generate secret', 'ran-booster' ); ?></button>
							<button type="button" class="button ran-booster-portability__icon-button" data-webhook-secret-copy data-copy-label="<?php esc_attr_e( 'Copy secret', 'ran-booster' ); ?>" data-copied-label="<?php esc_attr_e( 'Secret copied', 'ran-booster' ); ?>" aria-label="<?php esc_attr_e( 'Copy secret', 'ran-booster' ); ?>" title="<?php esc_attr_e( 'Copy secret', 'ran-booster' ); ?>" disabled>
								<svg class="ran-booster-portability__button-icon" data-webhook-secret-copy-icon viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
									<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/>
									<rect x="9" y="3" width="6" height="4" rx="1"/>
								</svg>
								<svg class="ran-booster-portability__button-icon" data-webhook-secret-copy-success-icon viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false" hidden>
									<path d="m5 12 4 4L19 6"/>
								</svg>
								<span class="screen-reader-text"><?php esc_html_e( 'Copy secret', 'ran-booster' ); ?></span>
							</button>
						</span>
					</span>
					<span id="ran-booster-webhook-secret-guidance" class="description ran-booster-secret-help ran-booster-portability__password-guidance"><strong><?php esc_html_e( 'Copy the secret before saving.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Paste the same value into the Git provider webhook. Booster will not reveal a saved secret again, and saving it here does not create or verify the remote webhook. On edit, leave the field unchanged to retain the saved secret.', 'ran-booster' ); ?></span>
					<span class="ran-booster-portability__password-status" data-webhook-secret-status data-generated-message="<?php esc_attr_e( 'A secure 64-character webhook secret was generated.', 'ran-booster' ); ?>" data-copied-message="<?php esc_attr_e( 'Webhook secret copied to the clipboard.', 'ran-booster' ); ?>" data-generation-failed-message="<?php esc_attr_e( 'Booster could not generate a webhook secret securely in this browser. Enter one manually.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The webhook secret is selected; use your browser’s copy command.', 'ran-booster' ); ?>" role="status" aria-live="polite" aria-atomic="true"></span>
				</p>
				<div id="ran-booster-webhook-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
				<div class="ran-booster-credential-modal__actions"><button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"><?php esc_html_e( 'Save webhook secret', 'ran-booster' ); ?></button><button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' ran-booster-close-credential-modal' ); ?>"><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button></div>
			</form>
		</div>
	</div>
	<?php
}
