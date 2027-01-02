<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.
/**
 * Manual webhook setup steps shared between the Manual setup dialog (JS)
 * and inline fallback (no-JS or providers without automated webhook lifecycle).
 *
 * @var array{
 *   provider_code: string,
 *   provider_label: string,
 *   repository: string,
 *   webhooks_url: ?string,
 *   payload_url: string,
 *   event: string,
 *   profiles: list<array{id: string, label: string, scope: string, scope_label: string, is_repository: bool}>,
 *   selected_profile_id: string,
 *   repository_profile: ?array{id: string, label: string, target?: string},
 *   can_save_secret: bool,
 *   save_disabled_reason: string,
 *   save_disabled_reason_html?: string,
 *   storage_setup_on_save: bool,
 *   interaction_values: string,
 *   field_prefix: string,
 *   secret_error?: string,
 *   form_error?: string,
 *   webhook_verification_scheme?: string
 * } $manual_setup
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$manual_credential_authority = \RAN\Secrets\CredentialAuthority::held();
$manual_provider_code        = $manual_setup['provider_code'];
$manual_provider_label       = $manual_setup['provider_label'];
$manual_repository           = $manual_setup['repository'];
$manual_webhooks_url         = is_string( $manual_setup['webhooks_url'] ) && '' !== $manual_setup['webhooks_url'] ? $manual_setup['webhooks_url'] : null;
$manual_payload_url          = $manual_setup['payload_url'];
$manual_event                = '' !== trim( $manual_setup['event'] ) ? $manual_setup['event'] : __( 'Push events', 'ran-booster' );
$manual_profiles             = $manual_credential_authority ? $manual_setup['profiles'] : array();
$manual_selected_id          = $manual_credential_authority ? $manual_setup['selected_profile_id'] : '';
$manual_repo_profile         = $manual_credential_authority ? $manual_setup['repository_profile'] : null;
$manual_can_save_secret      = $manual_credential_authority && $manual_setup['can_save_secret'];
$manual_disabled_reason      = ! $manual_credential_authority
	? __( 'You do not have sufficient permissions to manage Booster credentials.', 'ran-booster' )
	: $manual_setup['save_disabled_reason'];
$manual_disabled_reason_html = $manual_credential_authority && is_string( $manual_setup['save_disabled_reason_html'] ?? null )
	? $manual_setup['save_disabled_reason_html']
	: '';
$manual_storage_setup        = $manual_credential_authority && $manual_setup['storage_setup_on_save'];
$manual_interaction_values   = $manual_setup['interaction_values'];
$manual_prefix               = $manual_setup['field_prefix'];
$manual_secret_error         = $manual_credential_authority && is_string( $manual_setup['secret_error'] ?? null ) ? trim( $manual_setup['secret_error'] ) : '';
$manual_form_error           = $manual_credential_authority && is_string( $manual_setup['form_error'] ?? null ) ? trim( $manual_setup['form_error'] ) : '';
$manual_secret_format        = is_string( $manual_setup['webhook_verification_scheme'] ?? null )
	&& \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS === $manual_setup['webhook_verification_scheme']
	? \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS
	: '';

$manual_select_id          = $manual_prefix . '-secret-select';
$manual_secret_id          = $manual_prefix . '-secret';
$manual_secret_error_id    = $manual_prefix . '-secret-error';
$manual_secret_guidance_id = $manual_prefix . '-secret-guidance';
$manual_form_id            = $manual_prefix . '-secret-form';
$manual_has_repo_profile   = false;
foreach ( $manual_profiles as $manual_profile ) {
	if ( ! empty( $manual_profile['is_repository'] ) ) {
		$manual_has_repo_profile = true;
		break;
	}
}
$manual_has_new_option      = ! is_array( $manual_repo_profile ) && ! $manual_has_repo_profile;
$manual_has_editable_option = $manual_can_save_secret && ( is_array( $manual_repo_profile ) || $manual_has_new_option );
$manual_has_secret_error    = $manual_has_editable_option && '' !== $manual_secret_error;
$manual_has_form_error      = '' !== $manual_form_error;
$manual_initial_select      = ( $manual_has_secret_error || ( $manual_has_editable_option && $manual_has_form_error ) )
	? ( is_array( $manual_repo_profile ) ? '__replace__' : '__new__' )
	: ( '' !== $manual_selected_id
		? 'saved:' . $manual_selected_id
		: ( $manual_has_editable_option && $manual_has_new_option ? '__new__' : '' ) );
$manual_initial_saved       = str_starts_with( $manual_initial_select, 'saved:' );
$manual_initial_editable    = $manual_has_editable_option && in_array( $manual_initial_select, array( '__new__', '__replace__' ), true );
$manual_default_id          = is_array( $manual_repo_profile ) ? $manual_repo_profile['id'] : '';
$manual_default_label       = is_array( $manual_repo_profile ) ? $manual_repo_profile['label'] : $manual_repository;
$manual_default_target      = is_array( $manual_repo_profile ) && is_string( $manual_repo_profile['target'] ?? null ) && '' !== $manual_repo_profile['target']
	? $manual_repo_profile['target']
	: $manual_repository;
$manual_show_disabled_note  = ! $manual_can_save_secret && '' !== $manual_disabled_reason && ( is_array( $manual_repo_profile ) || $manual_has_new_option );
$manual_provider_markup     = null !== $manual_webhooks_url
	? '<a href="' . esc_url( $manual_webhooks_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $manual_provider_label ) . ' ' . \RAN\Admin\Component\ExternalLinkMarker::markup() . '</a>'
	: esc_html( $manual_provider_label );
?>
<div class="ran-booster-manual-setup__body" data-ran-booster-manual-setup-content>
	<p class="ran-booster-manual-setup__instruction">
		<?php
		echo wp_kses_post(
			sprintf(
				/* translators: %s: repository provider name, linked to the repository's webhook settings when available. */
				esc_html__( 'Add a webhook on %s with these values.', 'ran-booster' ),
				$manual_provider_markup
			)
		);
		?>
	</p>
	<dl class="ran-booster-manual-setup__rows">
		<div class="ran-booster-manual-setup__row">
			<dt><?php esc_html_e( 'Payload URL', 'ran-booster' ); ?></dt>
			<dd>
				<?php
				$copy_value = $manual_payload_url;
				$copy_label = __( 'Copy payload URL', 'ran-booster' );
				require dirname( __DIR__ ) . '/copy-displayed-value.php';
				?>
			</dd>
		</div>
		<div class="ran-booster-manual-setup__row">
			<dt><?php esc_html_e( 'Content type', 'ran-booster' ); ?></dt>
			<dd><code>application/json</code></dd>
		</div>
		<div class="ran-booster-manual-setup__row">
			<?php if ( $manual_credential_authority ) { ?>
				<dt><label for="<?php echo esc_attr( $manual_select_id ); ?>"><?php esc_html_e( 'Secret', 'ran-booster' ); ?></label></dt>
			<?php } else { ?>
				<dt><?php esc_html_e( 'Secret', 'ran-booster' ); ?></dt>
			<?php } ?>
			<dd>
				<?php if ( ! $manual_credential_authority ) { ?>
					<p class="description ran-booster-manual-setup__saved-hint"><?php echo esc_html( $manual_disabled_reason ); ?></p>
				<?php } elseif ( $manual_has_editable_option ) { ?>
				<form id="<?php echo esc_attr( $manual_form_id ); ?>" method="post" action="" class="ran-booster-manual-setup__secret-form" autocomplete="off" novalidate hx-history="false" data-ran-booster-manual-secret-form data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-manual-webhook-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-vals="<?php echo esc_attr( $manual_interaction_values ); ?>">
					<?php
					\RAN\Admin\Component\AdminNotice::print(
						'error',
						'<p data-ran-booster-ui-notice-primary>' . esc_html( $manual_has_form_error ? $manual_form_error : '' ) . '</p>',
						array(
							'id'         => 'ran-booster-manual-webhook-profile-error',
							'global'     => true,
							'attributes' => array(
								'data-ran-booster-admin-mutation-error' => true,
								'tabindex' => '-1',
								'role'     => $manual_has_form_error ? 'alert' : null,
								'hidden'   => ! $manual_has_form_error,
							),
						)
					);
					?>
					<?php
					\RAN\Admin\Component\NonceField::print(
						\RAN\Admin\ProviderProfileAdminController::nonce_action(
							'save-webhook-profile',
							$manual_provider_code,
							'' !== $manual_default_id ? $manual_default_id : null
						)
					);
					?>
					<input type="hidden" name="ran_booster[action]" value="save-webhook-profile">
					<input type="hidden" name="ran_booster[form_source]" value="manual_setup">
					<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $manual_provider_code ); ?>">
					<input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $manual_default_id ); ?>" data-ran-booster-manual-secret-id>
					<input type="hidden" name="ran_booster[label]" value="<?php echo esc_attr( $manual_default_label ); ?>" data-ran-booster-manual-secret-label>
					<input type="hidden" name="ran_booster[scope]" value="repository">
					<input type="hidden" name="ran_booster[target]" value="<?php echo esc_attr( $manual_default_target ); ?>" data-ran-booster-manual-secret-target>
					<select id="<?php echo esc_attr( $manual_select_id ); ?>" class="ran-booster-manual-setup__secret-select" data-ran-booster-manual-secret-select data-initial-value="<?php echo esc_attr( $manual_initial_select ); ?>">
						<?php foreach ( $manual_profiles as $manual_profile ) { ?>
							<option value="<?php echo esc_attr( 'saved:' . $manual_profile['id'] ); ?>"<?php selected( $manual_initial_select, 'saved:' . $manual_profile['id'] ); ?>><?php echo esc_html( $manual_profile['label'] . ' (' . $manual_profile['scope_label'] . ')' ); ?></option>
						<?php } ?>
						<?php if ( is_array( $manual_repo_profile ) ) { ?>
							<?php $manual_replace_nonce = wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-webhook-profile', $manual_provider_code, (string) $manual_repo_profile['id'] ) ); ?>
							<option value="__replace__" data-profile-id="<?php echo esc_attr( $manual_repo_profile['id'] ); ?>" data-profile-nonce="<?php echo esc_attr( $manual_replace_nonce ); ?>" data-profile-label="<?php echo esc_attr( $manual_repo_profile['label'] ); ?>" data-profile-target="<?php echo esc_attr( $manual_default_target ); ?>"<?php selected( $manual_initial_select, '__replace__' ); ?>><?php echo esc_html( sprintf( /* translators: %s: saved webhook secret label. */ __( 'Replace "%s" with a new value', 'ran-booster' ), $manual_repo_profile['label'] ) ); ?></option>
						<?php } elseif ( $manual_has_new_option ) { ?>
							<?php $manual_create_nonce = wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-webhook-profile', $manual_provider_code ) ); ?>
							<option value="__new__" data-profile-id="" data-profile-nonce="<?php echo esc_attr( $manual_create_nonce ); ?>" data-profile-label="<?php echo esc_attr( $manual_repository ); ?>" data-profile-target="<?php echo esc_attr( $manual_repository ); ?>"<?php selected( $manual_initial_select, '__new__' ); ?>><?php esc_html_e( 'New repository secret', 'ran-booster' ); ?></option>
						<?php } ?>
					</select>
					<p class="description ran-booster-manual-setup__saved-hint" data-ran-booster-manual-saved-hint<?php echo $manual_initial_saved ? '' : ' hidden'; ?>><?php esc_html_e( 'Saved secrets can’t be shown again.', 'ran-booster' ); ?></p>
					<div class="ran-booster-manual-setup__secret-field ran-booster-portability__password-primary" data-ran-booster-manual-secret-editor data-webhook-secret-tools data-copy-value-tools<?php echo '' !== $manual_secret_format ? ' data-ran-booster-secret-format="' . esc_attr( $manual_secret_format ) . '"' : ''; ?><?php echo $manual_initial_editable ? '' : ' hidden'; ?>>
						<label for="<?php echo esc_attr( $manual_secret_id ); ?>"><?php esc_html_e( 'Webhook secret (required)', 'ran-booster' ); ?></label>
						<?php
						$manual_placeholder = __( 'Long random secret', 'ran-booster' );
						$secret_input       = array(
							'id'                   => $manual_secret_id,
							'name'                 => 'ran_booster[secret]',
							'input_class'          => 'ran-booster-secret-input',
							'minlength'            => 32,
							'maxlength'            => 512,
							'autocomplete'         => 'one-time-code',
							'autocapitalize'       => 'none',
							'spellcheck'           => 'false',
							'placeholder'          => $manual_placeholder,
							'error_target'         => $manual_secret_error_id,
							'describedby'          => $manual_has_secret_error
								? $manual_secret_error_id . ' ' . $manual_secret_guidance_id
								: $manual_secret_guidance_id,
							'required'             => true,
							'disabled'             => ! $manual_initial_editable,
							'invalid'              => $manual_has_secret_error,
							'autofocus'            => $manual_has_secret_error,
							'input_attributes'     => array(
								'data-add-placeholder' => $manual_placeholder,
								'data-webhook-secret-input' => true,
								'data-copy-value'      => 'trim',
							),
							'visibility_attr'      => 'data-webhook-secret-visibility',
							'visibility_icon_attr' => 'data-webhook-secret-visibility-icon',
							'show_label'           => __( 'Show secret', 'ran-booster' ),
							'hide_label'           => __( 'Hide secret', 'ran-booster' ),
							'copy_label'           => __( 'Copy secret', 'ran-booster' ),
						);
						require dirname( __DIR__ ) . '/secret-input.php';
						unset( $secret_input );
						\RAN\Admin\Component\NoticeIcon::print_validity_error(
							$manual_secret_error_id,
							$manual_has_secret_error ? $manual_secret_error : '',
							'secret',
							! $manual_has_secret_error
						);
						?>
						<span id="<?php echo esc_attr( $manual_secret_guidance_id ); ?>" class="description ran-booster-secret-help ran-booster-portability__password-guidance">
							<strong><?php esc_html_e( 'Copy the secret before saving.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Booster won’t show it again.', 'ran-booster' ); ?>
						</span>
						<span class="ran-booster-portability__password-status" data-copy-value-status data-generated-message="<?php echo esc_attr( '' !== $manual_secret_format ? __( 'A secure webhook secret was generated.', 'ran-booster' ) : __( 'A secure 64-character webhook secret was generated.', 'ran-booster' ) ); ?>" data-copied-message="<?php esc_attr_e( 'Webhook secret copied to the clipboard.', 'ran-booster' ); ?>" data-generation-failed-message="<?php esc_attr_e( 'Booster could not generate a webhook secret securely in this browser. Enter one manually.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The webhook secret is selected; use your browser’s copy command.', 'ran-booster' ); ?>" data-copy-masked-failed-message="<?php esc_attr_e( 'Clipboard access failed. Choose Show secret, then use your browser’s copy command.', 'ran-booster' ); ?>" role="status" aria-live="polite" aria-atomic="true"></span>
						<?php if ( $manual_storage_setup ) { ?>
							<p class="description" data-ran-booster-storage-setup-note><?php esc_html_e( 'Booster will create encrypted storage for credentials and add one line to wp-config.php.', 'ran-booster' ); ?></p>
						<?php } ?>
						<div class="ran-booster-manual-setup__secret-actions" data-ran-booster-manual-secret-actions>
							<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-busy-label="<?php esc_attr_e( 'Saving…', 'ran-booster' ); ?>"><?php esc_html_e( 'Save webhook secret', 'ran-booster' ); ?></button>
						</div>
					</div>
				</form>
				<?php } else { ?>
				<div class="ran-booster-manual-setup__secret-form">
					<?php if ( $manual_has_form_error ) { ?>
						<?php
						\RAN\Admin\Component\AdminNotice::print(
							'error',
							'<p data-ran-booster-ui-notice-primary>' . esc_html( $manual_form_error ) . '</p>',
							array(
								'id'         => 'ran-booster-manual-webhook-profile-error',
								'attributes' => array( 'role' => 'alert' ),
							)
						);
						?>
					<?php } ?>
					<select id="<?php echo esc_attr( $manual_select_id ); ?>" class="ran-booster-manual-setup__secret-select" data-ran-booster-manual-secret-select data-initial-value="<?php echo esc_attr( $manual_initial_select ); ?>">
						<?php if ( array() === $manual_profiles ) { ?>
							<option value="" selected><?php esc_html_e( 'Choose a webhook secret', 'ran-booster' ); ?></option>
						<?php } ?>
						<?php foreach ( $manual_profiles as $manual_profile ) { ?>
							<option value="<?php echo esc_attr( 'saved:' . $manual_profile['id'] ); ?>"<?php selected( $manual_initial_select, 'saved:' . $manual_profile['id'] ); ?>><?php echo esc_html( $manual_profile['label'] . ' (' . $manual_profile['scope_label'] . ')' ); ?></option>
						<?php } ?>
						<?php if ( is_array( $manual_repo_profile ) ) { ?>
							<option value="__replace__" disabled><?php echo esc_html( sprintf( /* translators: %s: saved webhook secret label. */ __( 'Replace "%s" with a new value', 'ran-booster' ), $manual_repo_profile['label'] ) ); ?></option>
						<?php } elseif ( $manual_has_new_option ) { ?>
							<option value="__new__" disabled><?php esc_html_e( 'New repository secret', 'ran-booster' ); ?></option>
						<?php } ?>
					</select>
					<?php if ( $manual_initial_saved ) { ?>
						<p class="description ran-booster-manual-setup__saved-hint" data-ran-booster-manual-saved-hint><?php esc_html_e( 'Saved secrets can’t be shown again.', 'ran-booster' ); ?></p>
					<?php } ?>
					<?php if ( $manual_show_disabled_note ) { ?>
						<p class="description ran-booster-manual-setup__saved-hint">
							<?php
							if ( '' !== $manual_disabled_reason_html ) {
								echo wp_kses( $manual_disabled_reason_html, array( 'a' => array( 'href' => true ) ) );
							} else {
								echo esc_html( $manual_disabled_reason );
							}
							?>
						</p>
					<?php } ?>
				</div>
				<?php } ?>
			</dd>
		</div>
		<div class="ran-booster-manual-setup__row">
			<dt><?php esc_html_e( 'Events', 'ran-booster' ); ?></dt>
			<dd><?php echo esc_html( $manual_event ); ?></dd>
		</div>
	</dl>
	<p class="description ran-booster-manual-setup__closing"><?php esc_html_e( 'Booster verifies the webhook when its first delivery arrives.', 'ran-booster' ); ?></p>
	<?php if ( $manual_has_editable_option ) { ?>
		<div class="ran-booster-manual-setup__footer" data-ran-booster-manual-setup-footer hidden>
			<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'outline' ) ); ?>" data-ran-booster-manual-secret-cancel<?php echo $manual_initial_editable ? '' : ' hidden'; ?>><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
			<button type="submit" form="<?php echo esc_attr( $manual_form_id ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>" data-ran-booster-manual-secret-save data-ran-booster-busy-label="<?php esc_attr_e( 'Saving…', 'ran-booster' ); ?>"<?php echo $manual_initial_editable ? '' : ' hidden'; ?>><?php esc_html_e( 'Save webhook secret', 'ran-booster' ); ?></button>
		</div>
	<?php } ?>
</div>
