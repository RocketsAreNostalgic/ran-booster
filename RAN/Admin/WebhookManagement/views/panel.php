<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.
/**
 * Fixed Core template for the repository webhook management panel (form, actions,
 * cleanup, and result fragments) rendered by RepositoryWebhookManagementControls.
 *
 * All template variables below are caller-bound by the owning controls renderer.
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var array<string, mixed> $model */
/** @var string $form_attributes */
/** @var string $site_notice_id */
/** @var bool $manual_setup_available */
/** @var string $manual_disabled_reason */
/** @var string $credential_error */
/** @var string $webhook_profile_error */
$disabled               = true === ( $model['disabled'] ?? false );
$file_mods_disabled     = true === ( $model['file_mods_disabled'] ?? false );
$profile_disabled       = $disabled || true === ( $model['webhook_profile_disabled'] ?? false );
$result_notices         = is_array( $model['result'] ?? null ) ? array( $model['result'] ) : array();
$webhooks_url           = is_string( $model['webhooks_url'] ?? null ) && '' !== $model['webhooks_url'] ? $model['webhooks_url'] : null;
$secrets_url            = is_string( $model['secrets_url'] ?? null ) && '' !== $model['secrets_url'] ? $model['secrets_url'] : null;
$has_webhook_settings   = ! array_key_exists( 'has_webhook_settings', $model ) || true === $model['has_webhook_settings'];
$site_notice_id         = isset( $site_notice_id ) && is_string( $site_notice_id ) ? $site_notice_id : '';
$site_blocked           = '' !== $site_notice_id;
$manual_setup_available = isset( $manual_setup_available ) && true === $manual_setup_available;
$manual_disabled_reason = isset( $manual_disabled_reason ) && is_string( $manual_disabled_reason ) ? $manual_disabled_reason : '';
$credential_error       = isset( $credential_error ) && is_string( $credential_error ) ? $credential_error : '';
$webhook_profile_error  = isset( $webhook_profile_error ) && is_string( $webhook_profile_error ) ? $webhook_profile_error : '';

$render_result_notices = static function () use ( $result_notices, $webhooks_url, $secrets_url, $has_webhook_settings ): void {
	?>
		<?php if ( array() !== $result_notices ) : ?>
			<?php
			$primary_notice = $result_notices[0];
			$primary_listen = is_array( $primary_notice['listen'] ?? null ) ? $primary_notice['listen'] : null;
			$primary_op     = is_string( $primary_notice['operation'] ?? null ) && '' !== $primary_notice['operation'] ? $primary_notice['operation'] : 'upsert';
			$poll_attrs     = null !== $primary_listen
				? ' data-ran-booster-poll="webhook-delivery"'
					. ' data-ran-booster-webhook-listen-label="' . esc_attr( $primary_listen['label'] ) . '"'
					. ' data-ran-booster-webhook-operation="' . esc_attr( $primary_op ) . '"'
					. ' hx-get="' . esc_url( wp_make_link_relative( $primary_listen['status'] ) ) . '"'
					. ' hx-trigger="every 2s, ran-booster:poll-refresh"'
					. ' hx-target="this"'
					. ' hx-select="unset"'
					. ' hx-vals="unset"'
					. ' hx-swap="outerHTML show:none"'
					. ' hx-sync="this:drop"'
				: '';
			?>
			<div class="ran-booster-repository-webhook-management__result"<?php echo $poll_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every attribute value is escaped above. ?>>
			<?php foreach ( $result_notices as $notice ) : ?>
				<?php
				$intent       = \RAN\Admin\Component\AdminNotice::intent_from_class( (string) $notice['class'] );
				$listen       = is_array( $notice['listen'] ?? null ) ? $notice['listen'] : null;
				$operation    = is_string( $notice['operation'] ?? null ) && '' !== $notice['operation'] ? $notice['operation'] : 'upsert';
				$role         = 'error' === $intent && 'validate' !== $operation ? 'alert' : 'status';
				$feedback_key = null === $listen && is_string( $notice['key'] ?? null ) && '' !== $notice['key'] ? $notice['key'] : null;
				$summary      = is_string( $notice['summary'] ?? null ) && '' !== $notice['summary'] ? $notice['summary'] : null;
				$notice_title = is_string( $notice['heading'] ?? null ) && '' !== $notice['heading'] ? $notice['heading'] : '';
				$attributes   = array(
					'role'      => $role,
					'aria-live' => 'off',
					'tabindex'  => '-1',
				);
				if ( null !== $feedback_key ) {
					$attributes['data-feedback-key'] = $feedback_key;
				}
				if ( null !== $summary ) {
					$attributes['data-feedback-summary'] = $summary;
				}
				if ( null === $listen ) {
					$attributes['data-ran-booster-webhook-result'] = $operation;
				} else {
					$attributes['data-ran-booster-webhook-operation'] = $operation;
				}
				$description = '';
				if ( isset( $notice['lines'] ) ) {
					foreach ( $notice['lines'] as $index => $line ) {
						$line_link_html = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::render_result_link_sentence( $line, $secrets_url, $webhooks_url, $has_webhook_settings );
						$line_content   = null !== $line_link_html
							? wp_kses( $line_link_html, \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::LINK_ALLOWED_HTML )
							: esc_html( $line['text'] );
						if ( null !== $listen && array_key_last( $notice['lines'] ) === $index ) {
							$description .= '<p><strong>' . esc_html( $line['label'] ) . ':</strong> <span data-ran-booster-webhook-listen-text>' . $line_content . '</span></p>';
						} else {
							$description .= '<p><strong>' . esc_html( $line['label'] ) . ':</strong> ' . $line_content . '</p>';
						}
					}
				} else {
					$notice_link_html = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::render_result_link_sentence( $notice, $secrets_url, $webhooks_url, $has_webhook_settings );
					if ( null !== $notice_link_html ) {
						$description .= '<p>' . wp_kses( $notice_link_html, \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::LINK_ALLOWED_HTML ) . '</p>';
					} else {
						$description .= '<p' . ( null !== $listen ? ' data-ran-booster-webhook-listen-text' : '' ) . '>' . esc_html( $notice['message'] ) . '</p>';
					}
				}
				foreach ( $notice['details'] ?? array() as $detail ) {
					$description .= '<p>' . esc_html( $detail ) . '</p>';
				}
				\RAN\Admin\Component\AdminNotice::print(
					$intent,
					$description,
					array(
						'title'      => $notice_title,
						'classes'    => array( 'ran-booster-repository-webhook-management__notice' ),
						'attributes' => $attributes,
					)
				);
				?>
			<?php endforeach; ?>
			</div>
		<?php endif; ?>
	<?php
};

$panel_part = isset( $panel_part ) && in_array( $panel_part, array( 'actions', 'cleanup', 'result' ), true ) ? $panel_part : 'form';
$form_id    = 'repository-webhook-management-form';

if ( 'result' === $panel_part ) {
	$render_result_notices();
	return;
}

/** @return array<string, string> */
$render_operation_buttons = static function ( bool $visible_disabled_reason = false ) use ( $model, $disabled, $form_id, $site_notice_id, $site_blocked ): array {
	$visible_reasons = array();
	foreach ( $model['operations'] as $operation ) {
		$operation_disabled = $disabled || $site_blocked || true === ( $operation['disabled'] ?? false );
		$description_id     = 'repository-webhook-management-description-' . $operation['key'];
		$reason             = ! $site_blocked && $operation_disabled && is_string( $operation['disabled_reason'] ?? null ) ? $operation['disabled_reason'] : '';
		$reason_id          = 'repository-webhook-management-disabled-reason-' . $operation['key'];
		$described_parts    = array( $description_id );
		if ( $site_blocked ) {
			$described_parts[] = $site_notice_id;
		} elseif ( '' !== $reason ) {
			$described_parts[] = $reason_id;
		}
		$describedby = implode( ' ', $described_parts );
		if ( $operation['primary'] ) {
			$button_classes = \RAN\Admin\Component\ButtonClasses::primary();
		} elseif ( $operation['destructive'] ) {
			$button_classes = \RAN\Admin\Component\ButtonClasses::for( 'danger', 'outline' );
		} else {
			$button_classes = \RAN\Admin\Component\ButtonClasses::secondary();
		}
		$button_title = $operation['description'];
		if ( '' !== $reason ) {
			$button_title .= ' ' . $reason;
		}
		?>
		<button type="submit" class="<?php echo esc_attr( $button_classes ); ?>" form="<?php echo esc_attr( $form_id ); ?>" name="repository_webhook_management_operation" value="<?php echo esc_attr( $operation['key'] ); ?>" formaction="<?php echo esc_url( $operation['url'] ); ?>" title="<?php echo esc_attr( $button_title ); ?>" aria-describedby="<?php echo esc_attr( $describedby ); ?>" data-ran-booster-busy-label="<?php echo esc_attr( $operation['busy_label'] ); ?>" data-ran-booster-busy-message="<?php echo esc_attr( $operation['busy_message'] ); ?>"<?php echo is_string( $operation['confirm'] ) ? ' data-confirm="' . esc_attr( $operation['confirm'] ) . '"' : ''; ?><?php echo is_string( $operation['confirm_title'] ?? null ) ? ' data-confirm-title="' . esc_attr( $operation['confirm_title'] ) . '"' : ''; ?><?php echo is_string( $operation['confirm_action'] ?? null ) ? ' data-confirm-action="' . esc_attr( $operation['confirm_action'] ) . '"' : ''; ?><?php echo is_string( $operation['confirm'] ) && $operation['destructive'] ? ' data-confirm-intent="irreversible"' : ''; ?><?php echo true === ( $operation['novalidate'] ?? false ) ? ' formnovalidate' : ''; ?><?php disabled( $operation_disabled ); ?> aria-disabled="<?php echo $operation_disabled ? 'true' : 'false'; ?>"><?php echo esc_html( $operation['label'] ); ?></button>
		<span class="screen-reader-text" id="<?php echo esc_attr( $description_id ); ?>"><?php echo esc_html( $operation['description'] ); ?></span>
		<?php if ( '' !== $reason && $visible_disabled_reason ) : ?>
			<?php $visible_reasons[ $reason_id ] = $reason; ?>
		<?php elseif ( '' !== $reason ) : ?>
			<span class="screen-reader-text" id="<?php echo esc_attr( $reason_id ); ?>"><?php echo esc_html( $reason ); ?></span>
		<?php endif; ?>
		<?php
	}

	return $visible_reasons;
};

if ( 'cleanup' === $panel_part ) {
	$cleanup_credential_id = is_string( $model['management_credential_id'] ?? null ) ? $model['management_credential_id'] : '';
	$cleanup_provider      = is_string( $model['provider_label'] ?? null ) ? $model['provider_label'] : '';
	?>
<div class="ran-booster-repository-webhook-management">
	<form id="<?php echo esc_attr( $form_id ); ?>" method="post" action="<?php echo esc_url( $model['form_action'] ); ?>" class="ran-booster-repository-webhook-management__cleanup-form" data-ran-booster-submit-busy<?php echo $form_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Exact Core Admin Interaction facade owns these form attributes. ?>>
		<input type="hidden" name="action" value="<?php echo esc_attr( $model['admin_action'] ); ?>">
		<input type="hidden" name="provider_code" value="<?php echo esc_attr( $model['provider_code'] ); ?>">
		<input type="hidden" name="repository_id" value="<?php echo htmlspecialchars( (string) $model['repository_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like opaque repository IDs such as repo&amp;id or repo&#65;id survive browser attribute round-trip. ?>">
		<input type="hidden" name="booster_credential_id" value="<?php echo esc_attr( $cleanup_credential_id ); ?>">
		<input type="hidden" name="return_url" value="<?php echo esc_url( $model['return_url'] ); ?>">
		<input type="hidden" name="ran_booster_confirmed" value="0" data-ran-booster-confirm-input>
		<div id="repository-webhook-management-error" class="ran-booster-repository-webhook-management__error"></div>
		<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
		<?php $render_result_notices(); ?>
		<div class="ran-booster-repository-webhook-management__cleanup-actions" role="group" aria-label="<?php echo esc_attr( __( 'Webhook cleanup', 'ran-booster' ) ); ?>">
			<?php $cleanup_reasons = $render_operation_buttons( true ); ?>
			<?php if ( null !== $webhooks_url ) : ?>
				<?php /* translators: %s: repository provider name. */ ?>
				<a href="<?php echo esc_url( $webhooks_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( sprintf( __( 'Manage repo webhooks on %s', 'ran-booster' ), $cleanup_provider ) ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a>
			<?php endif; ?>
		</div>
		<?php foreach ( $cleanup_reasons as $cleanup_reason_id => $cleanup_reason_text ) : ?>
			<p class="description ran-booster-repository-webhook-management__action-help" id="<?php echo esc_attr( $cleanup_reason_id ); ?>"><?php echo esc_html( $cleanup_reason_text ); ?></p>
		<?php endforeach; ?>
	</form>
</div>
	<?php
	return;
}

if ( 'actions' === $panel_part ) {
	$manual_disabled  = $site_blocked || ! $manual_setup_available;
	$manual_reason_id = 'repository-webhook-management-disabled-reason-manual';
	$manual_described = $site_blocked
		? $site_notice_id
		: ( $manual_disabled && '' !== $manual_disabled_reason ? $manual_reason_id : '' );
	?>
<div class="ran-booster-card-footer ran-booster-repository-webhook-management__actions" role="group" aria-label="<?php echo esc_attr( __( 'Webhook', 'ran-booster' ) ); ?>">
	<div class="ran-booster-repository-webhook-management__actions-start">
		<?php $render_operation_buttons(); ?>
	</div>
	<div class="ran-booster-repository-webhook-management__actions-end">
		<?php
		$manual_hx_attrs = ! $manual_disabled && isset( $manual_setup_modal_url ) && is_string( $manual_setup_modal_url ) && '' !== $manual_setup_modal_url
			? ' data-modal="manual-setup" hx-get="' . esc_url( $manual_setup_modal_url ) . '" hx-target="#ran-booster-provider-modal-host" hx-select="unset" hx-swap="innerHTML" hx-sync="#ran-booster-provider-modal-host:replace" hx-push-url="false"'
			: '';
		?>
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' hide-if-no-js' ); ?>" data-ran-booster-manual-setup-open<?php echo $manual_hx_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $manual_hx_attrs escapes its URL and emits constant attribute tokens. ?><?php echo '' !== $manual_described ? ' aria-describedby="' . esc_attr( $manual_described ) . '"' : ''; ?><?php disabled( $manual_disabled ); ?> aria-disabled="<?php echo $manual_disabled ? 'true' : 'false'; ?>"><?php esc_html_e( 'Manual setup', 'ran-booster' ); ?></button>
		<?php if ( ! $site_blocked && $manual_disabled && '' !== $manual_disabled_reason ) : ?>
			<span class="screen-reader-text" id="<?php echo esc_attr( $manual_reason_id ); ?>"><?php echo esc_html( $manual_disabled_reason ); ?></span>
		<?php endif; ?>
	</div>
</div>
	<?php
	return;
}

$active_secret                 = is_array( $model['active_secret'] ?? null ) ? $model['active_secret'] : null;
$has_credential_error          = '' !== $credential_error;
$credential_error_message      = __( 'Select one saved credential, then try again.', 'ran-booster' );
$credential_describedby        = $has_credential_error
	? 'repository-webhook-management-saved-credential-error repository-webhook-management-saved-credential-hint'
	: 'repository-webhook-management-saved-credential-hint';
$selected_credential_id        = $has_credential_error ? '' : ( $model['management_credential_id'] ?? null );
$has_webhook_profile_error     = '' !== $webhook_profile_error;
$webhook_profile_error_message = __( 'Select a webhook secret, then try again.', 'ran-booster' );
$webhook_profile_describedby   = $has_webhook_profile_error
	? 'repository-webhook-management-webhook-profile-error repository-webhook-management-webhook-profile-hint'
	: 'repository-webhook-management-webhook-profile-hint';
$selected_profile              = $has_webhook_profile_error ? '' : ( is_string( $model['webhook_profile_id'] ?? null ) ? $model['webhook_profile_id'] : '' );
$webhook_profile_placeholder   = \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::webhook_profile_placeholder(
	$active_secret,
	( $profile_disabled || $site_blocked ) && '' === $selected_profile,
	is_string( $model['webhook_profile_placeholder'] ?? null ) ? $model['webhook_profile_placeholder'] : null
);
?>
<div class="ran-booster-repository-webhook-management">
	<div class="ran-booster-repository-webhook-management__panel">
		<div class="ran-booster-public-lookup-profile__layout ran-booster-repository-webhook-management__layout">
			<form id="<?php echo esc_attr( $form_id ); ?>" method="post" action="<?php echo esc_url( $model['form_action'] ); ?>" class="ran-booster-public-lookup-profile__form ran-booster-repository-webhook-management__form" novalidate data-ran-booster-submit-busy<?php echo $form_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Exact Core Admin Interaction facade owns these form attributes. ?>>
				<input type="hidden" name="action" value="<?php echo esc_attr( $model['admin_action'] ); ?>">
				<input type="hidden" name="provider_code" value="<?php echo esc_attr( $model['provider_code'] ); ?>">
				<input type="hidden" name="repository_id" value="<?php echo htmlspecialchars( (string) $model['repository_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Double-encoded with htmlspecialchars() so literal entity-like opaque repository IDs such as repo&amp;id or repo&#65;id survive browser attribute round-trip. ?>">
				<input type="hidden" name="return_url" value="<?php echo esc_url( $model['return_url'] ); ?>">
				<input type="hidden" name="ran_booster_confirmed" value="0" data-ran-booster-confirm-input>
				<div id="repository-webhook-management-error" class="ran-booster-repository-webhook-management__error"></div>
				<div class="ran-booster-repository-webhook-management__field ran-booster-repository-webhook-management__field--wide ran-booster-settings-field">
					<label class="ran-booster-public-lookup-profile__label" for="repository-webhook-management-saved-credential"><?php esc_html_e( 'Management credential (required)', 'ran-booster' ); ?></label>
					<div class="ran-booster-repository-webhook-management__select-action">
						<select id="repository-webhook-management-saved-credential" name="booster_credential_id" aria-describedby="<?php echo esc_attr( $credential_describedby ); ?>" data-error-target="repository-webhook-management-saved-credential-error" data-error-message="<?php echo esc_attr( $credential_error_message ); ?>"<?php echo $has_credential_error ? ' aria-invalid="true" autofocus' : ''; ?><?php disabled( $disabled || $site_blocked ); ?><?php echo $disabled || $site_blocked ? '' : ' required'; ?>>
							<option value=""><?php esc_html_e( 'Choose a saved credential', 'ran-booster' ); ?></option>
							<?php foreach ( $model['credential_choices'] as $choice ) : ?>
								<option value="<?php echo esc_attr( $choice['id'] ); ?>"<?php selected( $selected_credential_id, $choice['id'] ); ?>><?php echo esc_html( $choice['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $model['credentials_url'] ); ?>"><?php esc_html_e( 'Manage credentials', 'ran-booster' ); ?></a>
					</div>
					<p id="repository-webhook-management-saved-credential-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="management_credential"<?php echo $has_credential_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $credential_error ); ?></span></p>
					<div class="ran-booster-popover-anchor">
						<p class="description" id="repository-webhook-management-saved-credential-hint"><?php esc_html_e( 'Choose the saved credential used to manage this repository webhook.', 'ran-booster' ); ?></p>
						<?php \RAN\Admin\Component\Popover::print( __( 'About credential verification', 'ran-booster' ), '<p>' . esc_html__( 'Selecting a saved credential does not contact the Git provider or prove webhook authority until Set up, Validate, or Remove runs.', 'ran-booster' ) . '</p>' ); ?>
					</div>
				</div>

				<div class="ran-booster-repository-webhook-management__field ran-booster-repository-webhook-management__field--wide ran-booster-settings-field">
					<label class="ran-booster-public-lookup-profile__label" for="repository-webhook-management-webhook-profile"><?php esc_html_e( 'Webhook secret', 'ran-booster' ); ?></label>
					<div class="ran-booster-repository-webhook-management__select-action">
						<select id="repository-webhook-management-webhook-profile" name="webhook_profile_id" aria-describedby="<?php echo esc_attr( $webhook_profile_describedby ); ?>" data-error-target="repository-webhook-management-webhook-profile-error" data-error-message="<?php echo esc_attr( $webhook_profile_error_message ); ?>"<?php echo $has_webhook_profile_error ? ' aria-invalid="true" autofocus' : ''; ?><?php disabled( $profile_disabled || $site_blocked ); ?>>
							<option value=""<?php selected( $selected_profile, '' ); ?>><?php echo esc_html( $webhook_profile_placeholder ); ?></option>
							<option value="create_repository_secret"<?php disabled( $file_mods_disabled ); ?>><?php esc_html_e( 'Create a repository webhook secret', 'ran-booster' ); ?></option>
							<?php foreach ( $model['webhook_profile_choices'] as $choice ) : ?>
								<option value="<?php echo esc_attr( $choice['id'] ); ?>"<?php selected( $selected_profile, $choice['id'] ); ?>><?php echo esc_html( $choice['label'] . ' (' . $choice['scope'] . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ( $has_webhook_settings ) : ?>
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $model['secrets_url'] ); ?>"><?php esc_html_e( 'Manage webhook secrets', 'ran-booster' ); ?></a>
						<?php endif; ?>
					</div>
					<p id="repository-webhook-management-webhook-profile-error" class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid" data-ran-booster-field-error="webhook_profile"<?php echo $has_webhook_profile_error ? '' : ' hidden'; ?>><?php echo \RAN\Admin\Component\NoticeIcon::validity_error_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup from @wordpress/icons error path. ?><span><?php echo esc_html( $webhook_profile_error ); ?></span></p>
					<span class="description" id="repository-webhook-management-webhook-profile-hint"><?php esc_html_e( 'Choose an applicable saved webhook secret, or create one only for this repository.', 'ran-booster' ); ?></span>
					<?php \RAN\Admin\Component\RepositoryDetailRenderer::render_active_webhook_secret( $active_secret, $file_mods_disabled ); ?>
				</div>

				<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				<?php if ( is_string( $model['action_help'] ) ) : ?>
					<p class="description ran-booster-repository-webhook-management__action-help"><?php echo esc_html( $model['action_help'] ); ?></p>
				<?php endif; ?>
			</form>
			<?php $render_result_notices(); ?>
		</div>
	</div>
</div>
