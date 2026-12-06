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
 *   storage_setup_on_save: bool,
 *   interaction_values: string,
 *   field_prefix: string
 * } $manual_setup
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

$manual_provider_code      = $manual_setup['provider_code'];
$manual_provider_label     = $manual_setup['provider_label'];
$manual_repository         = $manual_setup['repository'];
$manual_webhooks_url       = is_string( $manual_setup['webhooks_url'] ) && '' !== $manual_setup['webhooks_url'] ? $manual_setup['webhooks_url'] : null;
$manual_payload_url        = $manual_setup['payload_url'];
$manual_event              = '' !== trim( $manual_setup['event'] ) ? $manual_setup['event'] : __( 'Push events', 'ran-booster' );
$manual_profiles           = $manual_setup['profiles'];
$manual_selected_id        = $manual_setup['selected_profile_id'];
$manual_repo_profile       = $manual_setup['repository_profile'];
$manual_can_save_secret    = $manual_setup['can_save_secret'];
$manual_disabled_reason    = $manual_setup['save_disabled_reason'];
$manual_storage_setup      = $manual_setup['storage_setup_on_save'];
$manual_interaction_values = $manual_setup['interaction_values'];
$manual_prefix             = $manual_setup['field_prefix'];

$manual_select_id          = $manual_prefix . '-secret-select';
$manual_secret_id          = $manual_prefix . '-secret';
$manual_secret_error_id    = $manual_prefix . '-secret-error';
$manual_secret_guidance_id = $manual_prefix . '-secret-guidance';
$manual_form_id            = $manual_prefix . '-secret-form';
$manual_initial_select     = '' !== $manual_selected_id ? 'saved:' . $manual_selected_id : '';
$manual_default_id         = is_array( $manual_repo_profile ) ? $manual_repo_profile['id'] : '';
$manual_default_label      = is_array( $manual_repo_profile ) ? $manual_repo_profile['label'] : $manual_repository;
$manual_default_target     = is_array( $manual_repo_profile ) && is_string( $manual_repo_profile['target'] ?? null ) && '' !== $manual_repo_profile['target']
	? $manual_repo_profile['target']
	: $manual_repository;
$manual_show_guidance      = $manual_can_save_secret || '' !== $manual_disabled_reason;
$manual_provider_markup    = null !== $manual_webhooks_url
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
			<dt><label for="<?php echo esc_attr( $manual_select_id ); ?>"><?php esc_html_e( 'Secret', 'ran-booster' ); ?></label></dt>
			<dd>
				<form id="<?php echo esc_attr( $manual_form_id ); ?>" method="post" action="" class="ran-booster-manual-setup__secret-form" autocomplete="off" novalidate data-ran-booster-manual-secret-form data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-webhook-profile-error" hx-post="" hx-target="#ran-booster-provider-profile-region" hx-select="#ran-booster-provider-profile-region" hx-swap="outerHTML transition:true show:none" hx-sync="this:drop" hx-request='{"timeout":30000}' hx-vals="<?php echo esc_attr( $manual_interaction_values ); ?>">
					<div id="ran-booster-webhook-profile-error" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1" hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary></p></div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?></div>
					<?php \RAN\Admin\Component\NonceField::print( 'ran-booster-save-secrets' ); ?>
					<input type="hidden" name="ran_booster[action]" value="save-webhook-profile">
					<input type="hidden" name="ran_booster[provider]" value="<?php echo esc_attr( $manual_provider_code ); ?>">
					<input type="hidden" name="ran_booster[id]" value="<?php echo esc_attr( $manual_default_id ); ?>" data-ran-booster-manual-secret-id>
					<input type="hidden" name="ran_booster[label]" value="<?php echo esc_attr( $manual_default_label ); ?>" data-ran-booster-manual-secret-label>
					<input type="hidden" name="ran_booster[scope]" value="repository">
					<input type="hidden" name="ran_booster[target]" value="<?php echo esc_attr( $manual_default_target ); ?>" data-ran-booster-manual-secret-target>
					<select id="<?php echo esc_attr( $manual_select_id ); ?>" class="ran-booster-manual-setup__secret-select" data-ran-booster-manual-secret-select data-initial-value="<?php echo esc_attr( $manual_initial_select ); ?>">
						<?php if ( array() === $manual_profiles ) { ?>
							<option value="" selected><?php esc_html_e( 'Choose a webhook secret', 'ran-booster' ); ?></option>
						<?php } ?>
						<?php foreach ( $manual_profiles as $manual_profile ) { ?>
							<option value="<?php echo esc_attr( 'saved:' . $manual_profile['id'] ); ?>"<?php selected( $manual_selected_id, $manual_profile['id'] ); ?>><?php echo esc_html( $manual_profile['label'] . ' (' . $manual_profile['scope_label'] . ')' ); ?></option>
						<?php } ?>
						<?php if ( is_array( $manual_repo_profile ) ) { ?>
							<option value="__replace__" data-profile-id="<?php echo esc_attr( $manual_repo_profile['id'] ); ?>" data-profile-label="<?php echo esc_attr( $manual_repo_profile['label'] ); ?>" data-profile-target="<?php echo esc_attr( $manual_default_target ); ?>"<?php disabled( ! $manual_can_save_secret ); ?>><?php echo esc_html( sprintf( /* translators: %s: saved webhook secret label. */ __( 'Replace "%s" with a new value', 'ran-booster' ), $manual_repo_profile['label'] ) ); ?></option>
						<?php } else { ?>
							<option value="__new__" data-profile-id="" data-profile-label="<?php echo esc_attr( $manual_repository ); ?>" data-profile-target="<?php echo esc_attr( $manual_repository ); ?>"<?php disabled( ! $manual_can_save_secret ); ?>><?php esc_html_e( 'New repository secret', 'ran-booster' ); ?></option>
						<?php } ?>
					</select>
					<div class="ran-booster-manual-setup__secret-field ran-booster-portability__password-primary" data-webhook-secret-tools data-copy-value-tools>
						<label class="screen-reader-text" for="<?php echo esc_attr( $manual_secret_id ); ?>"><?php esc_html_e( 'Webhook secret', 'ran-booster' ); ?></label>
						<?php
						$secret_field_id              = $manual_secret_id;
						$secret_field_name            = 'ran_booster[secret]';
						$secret_field_error_target    = $manual_secret_error_id;
						$secret_field_describedby     = $manual_show_guidance ? $manual_secret_guidance_id : '';
						$secret_field_placeholder     = __( 'Long random secret', 'ran-booster' );
						$secret_field_add_placeholder = $secret_field_placeholder;
						$secret_field_show_generate   = false;
						$secret_field_disabled        = ! $manual_can_save_secret;
						require __DIR__ . '/secret-field.php';
						?>
						<p id="<?php echo esc_attr( $manual_secret_error_id ); ?>" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="secret" hidden><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span></span></p>
						<?php if ( $manual_show_guidance ) { ?>
							<span id="<?php echo esc_attr( $manual_secret_guidance_id ); ?>" class="description ran-booster-secret-help ran-booster-portability__password-guidance">
								<?php if ( ! $manual_can_save_secret ) { ?>
									<?php echo esc_html( $manual_disabled_reason ); ?>
								<?php } else { ?>
									<strong><?php esc_html_e( 'Copy the secret before saving.', 'ran-booster' ); ?></strong> <?php esc_html_e( 'Booster will not reveal a saved secret again.', 'ran-booster' ); ?>
								<?php } ?>
							</span>
						<?php } ?>
						<span class="ran-booster-portability__password-status" data-copy-value-status data-generated-message="<?php esc_attr_e( 'A secure 64-character webhook secret was generated.', 'ran-booster' ); ?>" data-copied-message="<?php esc_attr_e( 'Webhook secret copied to the clipboard.', 'ran-booster' ); ?>" data-generation-failed-message="<?php esc_attr_e( 'Booster could not generate a webhook secret securely in this browser. Enter one manually.', 'ran-booster' ); ?>" data-copy-failed-message="<?php esc_attr_e( 'Clipboard access failed. The webhook secret is selected; use your browser’s copy command.', 'ran-booster' ); ?>" data-copy-masked-failed-message="<?php esc_attr_e( 'Clipboard access failed. Choose Show secret, then use your browser’s copy command.', 'ran-booster' ); ?>" role="status" aria-live="polite" aria-atomic="true"></span>
						<?php if ( $manual_storage_setup && $manual_can_save_secret ) { ?>
							<p class="description" data-ran-booster-storage-setup-note><?php esc_html_e( 'Booster will create encrypted storage for credentials and add one line to wp-config.php.', 'ran-booster' ); ?></p>
						<?php } ?>
						<?php if ( $manual_can_save_secret ) { ?>
							<div class="ran-booster-manual-setup__secret-actions" data-ran-booster-manual-secret-actions>
								<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::for( 'neutral', 'minimal' ) . ' hide-if-no-js' ); ?>" data-ran-booster-manual-secret-cancel><?php esc_html_e( 'Cancel', 'ran-booster' ); ?></button>
								<button type="submit" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::primary() ); ?>"><?php esc_html_e( 'Save webhook secret', 'ran-booster' ); ?></button>
							</div>
						<?php } ?>
					</div>
				</form>
			</dd>
		</div>
		<div class="ran-booster-manual-setup__row">
			<dt><?php esc_html_e( 'Events', 'ran-booster' ); ?></dt>
			<dd><?php echo esc_html( $manual_event ); ?></dd>
		</div>
	</dl>
</div>
