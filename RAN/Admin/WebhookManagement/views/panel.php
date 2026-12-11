<?php // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included view bindings are supplied by the caller; declarations and hooks still require prefixes.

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
$disabled               = true === ( $model['disabled'] ?? false );
$file_mods_disabled     = true === ( $model['file_mods_disabled'] ?? false );
$profile_disabled       = $disabled || true === ( $model['webhook_profile_disabled'] ?? false );
$result_notices         = is_array( $model['result'] ?? null ) ? array( $model['result'] ) : array();
$webhooks_url           = is_string( $model['webhooks_url'] ?? null ) && '' !== $model['webhooks_url'] ? $model['webhooks_url'] : null;
$site_notice_id         = isset( $site_notice_id ) && is_string( $site_notice_id ) ? $site_notice_id : '';
$site_blocked           = '' !== $site_notice_id;
$manual_setup_available = isset( $manual_setup_available ) && true === $manual_setup_available;
$manual_disabled_reason = isset( $manual_disabled_reason ) && is_string( $manual_disabled_reason ) ? $manual_disabled_reason : '';
$credential_error       = isset( $credential_error ) && is_string( $credential_error ) ? $credential_error : '';

$render_result_notices = static function () use ( $result_notices, $webhooks_url ): void {
	?>
		<?php if ( array() !== $result_notices ) : ?>
			<div class="ran-booster-repository-webhook-management__result">
			<?php foreach ( $result_notices as $notice ) : ?>
				<?php
				$intent       = substr( (string) $notice['class'], 7 );
				$listen       = is_array( $notice['listen'] ?? null ) ? $notice['listen'] : null;
				$operation    = is_string( $notice['operation'] ?? null ) && '' !== $notice['operation'] ? $notice['operation'] : 'upsert';
				$role         = 'error' === $intent && 'validate' !== $operation ? 'alert' : 'status';
				$feedback_key = null === $listen && is_string( $notice['key'] ?? null ) && '' !== $notice['key'] ? $notice['key'] : null;
				$summary      = is_string( $notice['summary'] ?? null ) && '' !== $notice['summary'] ? $notice['summary'] : null;
				$notice_title = is_string( $notice['heading'] ?? null ) && '' !== $notice['heading'] ? $notice['heading'] : '';
				?>
				<div class="notice <?php echo esc_attr( $notice['class'] ); ?> inline ran-booster-repository-webhook-management__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-<?php echo esc_attr( $intent ); ?>" role="<?php echo esc_attr( $role ); ?>" aria-live="off" tabindex="-1" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="<?php echo esc_attr( $intent ); ?>"<?php echo null === $feedback_key ? '' : ' data-feedback-key="' . esc_attr( $feedback_key ) . '"'; ?><?php echo null === $summary ? '' : ' data-feedback-summary="' . esc_attr( $summary ) . '"'; ?><?php echo null === $listen ? ' data-ran-booster-webhook-result="' . esc_attr( $operation ) . '"' : ' data-ran-booster-webhook-listen="' . esc_url( $listen['status'] ) . '" data-ran-booster-webhook-settle="' . esc_url( $listen['settle'] ) . '" data-ran-booster-webhook-listen-label="' . esc_attr( $listen['label'] ) . '" data-ran-booster-webhook-operation="' . esc_attr( $operation ) . '"'; ?>>
				<?php if ( '' !== $notice_title ) : ?>
					<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><?php echo esc_html( $notice_title ); ?></div>
				<?php endif; ?>
				<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
					<?php if ( isset( $notice['lines'] ) ) : ?>
						<?php foreach ( $notice['lines'] as $index => $line ) : ?>
							<?php if ( null !== $listen && array_key_last( $notice['lines'] ) === $index ) : ?>
								<p><strong><?php echo esc_html( $line['label'] ); ?>:</strong> <span data-ran-booster-webhook-listen-text><?php echo esc_html( $line['text'] ); ?></span></p>
							<?php else : ?>
								<p><strong><?php echo esc_html( $line['label'] ); ?>:</strong> <?php echo esc_html( $line['text'] ); ?></p>
							<?php endif; ?>
						<?php endforeach; ?>
					<?php elseif ( is_string( $notice['link_sentence'] ?? null ) ) : ?>
						<p><?php echo wp_kses_post( \RAN\Admin\WebhookManagement\Display\WebhookDisplayModel::link_sentence( $notice['link_sentence'], $webhooks_url, true ) ); ?></p>
					<?php else : ?>
						<p<?php echo null !== $listen ? ' data-ran-booster-webhook-listen-text' : ''; ?>><?php echo esc_html( $notice['message'] ); ?></p>
					<?php endif; ?>
					<?php foreach ( $notice['details'] ?? array() as $detail ) : ?>
						<p><?php echo esc_html( $detail ); ?></p>
					<?php endforeach; ?>
				</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( $intent ); ?></div>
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

$render_operation_buttons = static function () use ( $model, $disabled, $form_id, $site_notice_id, $site_blocked ): void {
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
		<?php if ( '' !== $reason ) : ?>
			<span class="screen-reader-text" id="<?php echo esc_attr( $reason_id ); ?>"><?php echo esc_html( $reason ); ?></span>
		<?php endif; ?>
		<?php
	}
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
		<div id="repository-webhook-management-error"></div>
		<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
		<?php $render_result_notices(); ?>
		<div class="ran-booster-repository-webhook-management__cleanup-actions" role="group" aria-label="<?php echo esc_attr( __( 'Webhook cleanup', 'ran-booster' ) ); ?>">
			<?php $render_operation_buttons(); ?>
			<?php if ( null !== $webhooks_url ) : ?>
				<?php /* translators: %s: repository provider name. */ ?>
				<a href="<?php echo esc_url( $webhooks_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( sprintf( __( 'Manage repo webhooks on %s', 'ran-booster' ), $cleanup_provider ) ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a>
			<?php endif; ?>
		</div>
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
		<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() . ' hide-if-no-js' ); ?>" data-ran-booster-manual-setup-open<?php echo '' !== $manual_described ? ' aria-describedby="' . esc_attr( $manual_described ) . '"' : ''; ?><?php disabled( $manual_disabled ); ?> aria-disabled="<?php echo $manual_disabled ? 'true' : 'false'; ?>"><?php esc_html_e( 'Manual setup', 'ran-booster' ); ?></button>
		<?php if ( ! $site_blocked && $manual_disabled && '' !== $manual_disabled_reason ) : ?>
			<span class="screen-reader-text" id="<?php echo esc_attr( $manual_reason_id ); ?>"><?php echo esc_html( $manual_disabled_reason ); ?></span>
		<?php endif; ?>
	</div>
</div>
	<?php
	return;
}

$selected_profile         = is_string( $model['webhook_profile_id'] ?? null ) ? $model['webhook_profile_id'] : '';
$has_webhook_settings     = ! array_key_exists( 'has_webhook_settings', $model ) || true === $model['has_webhook_settings'];
$active_secret            = is_array( $model['active_secret'] ?? null ) ? $model['active_secret'] : null;
$has_credential_error     = '' !== $credential_error;
$credential_error_message = __( 'Select one saved credential, then try again.', 'ran-booster' );
$credential_describedby   = $has_credential_error
	? 'repository-webhook-management-saved-credential-error repository-webhook-management-saved-credential-hint'
	: 'repository-webhook-management-saved-credential-hint';
$selected_credential_id   = $has_credential_error ? '' : ( $model['management_credential_id'] ?? null );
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
				<div id="repository-webhook-management-error"></div>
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
					<span class="description" id="repository-webhook-management-saved-credential-hint"><?php esc_html_e( 'Choose the saved credential used to manage this repository webhook. A current selection does not prove Git provider authority until the operation checks it.', 'ran-booster' ); ?></span>
				</div>

				<div class="ran-booster-repository-webhook-management__field ran-booster-repository-webhook-management__field--wide">
					<label class="ran-booster-public-lookup-profile__label" for="repository-webhook-management-webhook-profile"><?php esc_html_e( 'Webhook secret', 'ran-booster' ); ?></label>
					<?php if ( is_array( $active_secret ) ) : ?>
						<?php
						$active_secret_scope  = is_string( $active_secret['scope_label'] ?? null ) ? $active_secret['scope_label'] : '';
						$active_secret_target = is_string( $active_secret['target'] ?? null ) ? $active_secret['target'] : '';
						$active_secret_detail = '' !== $active_secret_target
							? $active_secret_scope . ' · ' . $active_secret_target
							: $active_secret_scope;
						?>
						<div class="ran-booster-repository-webhook-management__secret-identity" data-ran-booster-repository-webhook-secret>
							<span class="ran-booster-repository-webhook-management__secret-meta">
								<strong><?php echo esc_html( (string) ( $active_secret['label'] ?? '' ) ); ?></strong>
								<span class="description"><?php echo esc_html( $active_secret_detail ); ?></span>
							</span>
							<?php if ( ! empty( $active_secret['can_edit'] ) ) : ?>
								<?php if ( $file_mods_disabled ) : ?>
									<button type="button" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary() ); ?>" disabled aria-disabled="true"><?php esc_html_e( 'Edit secret', 'ran-booster' ); ?></button>
								<?php else : ?>
									<a href="<?php echo esc_url( (string) ( $active_secret['edit_url'] ?? '' ) ); ?>" class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) . ' ran-booster-open-credential-modal' ); ?>" data-modal="webhook" data-id="<?php echo esc_attr( (string) ( $active_secret['id'] ?? '' ) ); ?>" data-label="<?php echo esc_attr( (string) ( $active_secret['label'] ?? '' ) ); ?>" data-scope="<?php echo esc_attr( (string) ( $active_secret['scope'] ?? '' ) ); ?>" data-target="<?php echo esc_attr( $active_secret_target ); ?>" data-webhook-in-use="1"><?php esc_html_e( 'Edit secret', 'ran-booster' ); ?></a>
								<?php endif; ?>
							<?php elseif ( ! empty( $active_secret['config_managed'] ) ) : ?>
								<span class="description"><?php esc_html_e( 'Managed by deployment configuration', 'ran-booster' ); ?></span>
							<?php endif; ?>
						</div>
					<?php endif; ?>
					<div class="ran-booster-repository-webhook-management__select-action">
						<select id="repository-webhook-management-webhook-profile" name="webhook_profile_id" aria-describedby="repository-webhook-management-webhook-profile-hint"<?php disabled( $profile_disabled || $site_blocked ); ?>>
							<option value=""<?php selected( $selected_profile, '' ); ?>><?php echo esc_html( $model['webhook_profile_placeholder'] ); ?></option>
							<option value="create_repository_secret"<?php disabled( $file_mods_disabled ); ?>><?php esc_html_e( 'Create a repository webhook secret', 'ran-booster' ); ?></option>
							<?php foreach ( $model['webhook_profile_choices'] as $choice ) : ?>
								<option value="<?php echo esc_attr( $choice['id'] ); ?>"<?php selected( $selected_profile, $choice['id'] ); ?>><?php echo esc_html( $choice['label'] . ' (' . $choice['scope'] . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ( $has_webhook_settings ) : ?>
							<a class="<?php echo esc_attr( \RAN\Admin\Component\ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $model['secrets_url'] ); ?>"><?php esc_html_e( 'Manage webhook secrets', 'ran-booster' ); ?></a>
						<?php endif; ?>
					</div>
					<span class="description" id="repository-webhook-management-webhook-profile-hint"><?php esc_html_e( 'Choose an applicable saved webhook secret, or create one only for this repository.', 'ran-booster' ); ?></span>
				</div>

				<span class="screen-reader-text" role="status" aria-live="polite" data-ran-booster-submit-busy-status></span>
				<?php $render_result_notices(); ?>
				<?php if ( is_string( $model['action_help'] ) ) : ?>
					<p class="description ran-booster-repository-webhook-management__action-help"><?php echo esc_html( $model['action_help'] ); ?></p>
				<?php endif; ?>
			</form>
		</div>
	</div>
</div>
